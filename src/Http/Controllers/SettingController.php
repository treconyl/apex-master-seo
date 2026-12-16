<?php

namespace Treconyl\ApexMasterSeo\Http\Controllers;

use Treconyl\ApexMasterSeo\Support\Authorizer;
use Treconyl\ApexMasterSeo\Support\ModelSchema;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

class SettingController extends Controller
{
    private const BLOCKED_TYPES = ['password', 'secret', 'encrypted', 'token', 'script', 'code'];

    private const URL_KEYS = ['site_website', 'site_logo', 'site_logo_dark', 'favicon', 'default_og_image'];

    public function __construct(private readonly Authorizer $auth) {}

    public function index(Request $request): array
    {
        $this->auth->can($request, 'settings:read');

        return $this->readWhitelistedSettings();
    }

    public function update(Request $request)
    {
        $this->auth->can($request, 'settings:write');

        $incoming = is_array($request->input('settings')) ? $request->input('settings') : $request->all();
        if ($incoming === []) {
            return response()->json(['message' => 'No settings provided.'], 422);
        }

        $allowed = $this->allowedKeys();
        $rejected = array_values(array_diff(array_keys($incoming), $allowed));
        if ($rejected !== []) {
            return response()->json([
                'message' => 'One or more setting keys are not allowed.',
                'rejected_keys' => $rejected,
            ], 422);
        }

        $normalized = [];
        $errors = [];
        foreach ($incoming as $key => $value) {
            $normalized[$key] = $this->normalizeAndValidate((string) $key, $value, $errors);
        }
        if ($errors !== []) {
            return response()->json([
                'message' => 'One or more setting values are invalid.',
                'errors' => $errors,
            ], 422);
        }

        $table = (string) config('apexseo.settings.table', 'setting_fields');
        $keyCol = (string) config('apexseo.settings.key_column', 'slug');
        $valCol = (string) config('apexseo.settings.value_column', 'value');

        abort_unless(Schema::hasTable($table), 501, "Settings table '{$table}' does not exist.");

        $hasType = Schema::hasColumn($table, 'type');
        $hasUpdatedAt = Schema::hasColumn($table, 'updated_at');

        $existing = DB::table($table)
            ->whereIn($keyCol, array_keys($normalized))
            ->get(array_values(array_filter([$keyCol, $hasType ? 'type' : null])))
            ->keyBy($keyCol);

        foreach ($existing as $slug => $row) {
            $type = $hasType && is_string($row->type ?? null) ? Str::lower(trim($row->type)) : null;
            if ($type !== null && in_array($type, self::BLOCKED_TYPES, true)) {
                return response()->json(['message' => "Setting '{$slug}' is protected and cannot be modified."], 403);
            }
        }

        $updated = [];
        $skipped = [];

        DB::transaction(function () use ($normalized, $existing, $table, $keyCol, $valCol, $hasUpdatedAt, &$updated, &$skipped) {
            foreach ($normalized as $key => $value) {
                if (! $existing->has($key)) {
                    $skipped[] = $key;

                    continue;
                }

                $update = [$valCol => $value];
                if ($hasUpdatedAt) {
                    $update['updated_at'] = now();
                }

                DB::table($table)->where($keyCol, $key)->update($update);
                $updated[] = $key;
            }
        });

        $this->flushSettingsCache();

        return $this->readWhitelistedSettings() + [
            'updated' => $updated,
            'skipped' => $skipped,
        ];
    }

    public function health(Request $request): array
    {
        $this->auth->can($request, 'seo:read');

        $out = [
            'connector' => [
                'version' => 2,
                'name' => config('apexseo.name'),
            ],
            'posts' => $this->postHealth(),
            'categories' => $this->categoryHealth(),
        ];

        if ($this->auth->hasAbility($request, 'users:read')) {
            $out['users'] = $this->userHealth();
        }

        return $out;
    }

    private function normalizeAndValidate(string $key, mixed $value, array &$errors): ?string
    {
        if ($value === null) {
            return null;
        }

        if ($key === 'site_is_public') {
            if (is_bool($value)) {
                return $value ? '1' : '0';
            }
            if (is_int($value) && ($value === 0 || $value === 1)) {
                return (string) $value;
            }
            if (is_string($value)) {
                $norm = Str::lower(trim($value));
                if (in_array($norm, ['1', 'true'], true)) {
                    return '1';
                }
                if (in_array($norm, ['0', 'false'], true)) {
                    return '0';
                }
            }
            $errors[$key] = ['Must be a boolean (true/false or 0/1).'];

            return null;
        }

        if (is_array($value) || is_object($value)) {
            $encoded = json_encode($value, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
            if ($encoded === false) {
                $errors[$key] = ['Invalid JSON value.'];

                return null;
            }
            $str = $encoded;
        } elseif (is_bool($value)) {
            $str = $value ? '1' : '0';
        } else {
            $str = (string) $value;
        }

        if (mb_strlen($str, 'UTF-8') > 2000) {
            $errors[$key] = ['Value exceeds maximum length of 2000 characters.'];

            return null;
        }

        $isUrlKey = in_array($key, self::URL_KEYS, true) || str_starts_with($key, 'social_');
        if ($isUrlKey && (! is_scalar($value) || ! ModelSchema::validateSafeUrl($str))) {
            $errors[$key] = ['Must be a valid http(s) URL or relative path.'];

            return null;
        }

        if ($key === 'gsc_site_url' && trim($str) !== '') {
            $trimmed = trim($str);
            $validGsc = (preg_match('#^https?://#i', $trimmed) && ModelSchema::validateSafeUrl($trimmed))
                || (bool) preg_match('/^sc-domain:[a-z0-9.-]+$/i', $trimmed);
            if (! is_scalar($value) || ! $validGsc) {
                $errors[$key] = ['Must be a valid http(s) URL or sc-domain: property.'];

                return null;
            }
        }

        if ($key === 'ga_property_id' && trim($str) !== '' && (! is_scalar($value) || ! ctype_digit(trim($str)))) {
            $errors[$key] = ['GA4 property ID must contain digits only.'];

            return null;
        }

        return $str;
    }

    private function readWhitelistedSettings(): array
    {
        $allowed = $this->allowedKeys();
        $table = (string) config('apexseo.settings.table', 'setting_fields');
        $keyCol = (string) config('apexseo.settings.key_column', 'slug');
        $valCol = (string) config('apexseo.settings.value_column', 'value');

        if ($allowed === [] || ! Schema::hasTable($table)) {
            return ['data' => [], 'fields' => []];
        }

        $hasName = Schema::hasColumn($table, 'name');
        $hasType = Schema::hasColumn($table, 'type');

        $query = DB::table($table)->whereIn($keyCol, $allowed);
        if ($hasType) {
            $query->where(fn ($q) => $q->whereNull('type')->orWhereNotIn(DB::raw('LOWER(type)'), self::BLOCKED_TYPES));
        }

        $select = array_values(array_filter([$keyCol, $valCol, $hasName ? 'name' : null, $hasType ? 'type' : null]));
        $rows = $query->orderBy($keyCol)->get($select);

        $data = [];
        $fields = [];
        foreach ($rows as $row) {
            $k = (string) $row->{$keyCol};
            $v = $row->{$valCol};
            $data[$k] = $v;
            $fields[] = [
                'key' => $k,
                'name' => $hasName ? $row->name : $k,
                'type' => $hasType ? $row->type : 'text',
                'value' => $v,
            ];
        }

        return ['data' => $data, 'fields' => $fields];
    }

    /** @return list<string> */
    private function allowedKeys(): array
    {
        return array_values(array_unique(array_filter(
            (array) config('apexseo.settings.allowed_keys', []),
            fn ($k) => is_string($k) && $k !== ''
        )));
    }

    private function flushSettingsCache(): void
    {
        if (function_exists('forget_settings_cache')) {
            forget_settings_cache();
        }
        foreach ((array) config('apexseo.settings.cache_keys', ['settings', 'settings.flat', 'site-info']) as $cacheKey) {
            if (is_string($cacheKey) && $cacheKey !== '') {
                Cache::forget($cacheKey);
            }
        }
    }

    private function postHealth(): array
    {
        $post = ModelSchema::optionalModel('post_model');
        if (! $post) {
            return ['total' => 0, 'published' => 0, 'draft' => 0, 'missing_meta_description' => 0, 'missing_meta_title' => 0, 'duplicate_slugs' => 0, 'duplicate_slug_list' => []];
        }

        $base = fn () => ModelSchema::withoutTrashed($post->newQueryWithoutScopes(), $post);

        $statusCol = ModelSchema::col('columns', 'status');
        $metaDescCol = ModelSchema::col('columns', 'meta_description');
        $metaTitleCol = ModelSchema::col('columns', 'meta_title');
        $slugCol = ModelSchema::col('columns', 'slug');

        $total = $base()->count();
        $published = ($statusCol && ModelSchema::hasColumn($post, $statusCol))
            ? $base()->where($statusCol, config('apexseo.status.published', 'published'))->count()
            : 0;
        $draft = ($statusCol && ModelSchema::hasColumn($post, $statusCol))
            ? $base()->where($statusCol, config('apexseo.status.draft', 'draft'))->count()
            : 0;

        $grammar = $post->getConnection()->getQueryGrammar();
        $missingMetaDesc = ($metaDescCol && ModelSchema::hasColumn($post, $metaDescCol))
            ? $base()->where(fn ($q) => $q->whereNull($metaDescCol)->orWhereRaw("TRIM({$grammar->wrap($metaDescCol)}) = ''"))->count()
            : 0;
        $missingMetaTitle = ($metaTitleCol && ModelSchema::hasColumn($post, $metaTitleCol))
            ? $base()->where(fn ($q) => $q->whereNull($metaTitleCol)->orWhereRaw("TRIM({$grammar->wrap($metaTitleCol)}) = ''"))->count()
            : 0;

        $dupSlugs = [];
        if ($slugCol && ModelSchema::hasColumn($post, $slugCol)) {
            $dupSlugs = $base()
                ->whereNotNull($slugCol)
                ->where($slugCol, '!=', '')
                ->select($slugCol)
                ->groupBy($slugCol)
                ->havingRaw('COUNT(*) > 1')
                ->limit(20)
                ->pluck($slugCol)
                ->values()
                ->all();
        }

        return [
            'total' => $total,
            'published' => $published,
            'draft' => $draft,
            'missing_meta_description' => $missingMetaDesc,
            'missing_meta_title' => $missingMetaTitle,
            'duplicate_slugs' => count($dupSlugs),
            'duplicate_slug_list' => $dupSlugs,
        ];
    }

    private function categoryHealth(): array
    {
        $cat = ModelSchema::optionalModel('category_model');
        if (! $cat) {
            return ['total' => 0, 'by_type' => []];
        }

        $base = fn () => ModelSchema::withoutTrashed($cat->newQueryWithoutScopes(), $cat);
        $total = $base()->count();

        $byType = [];
        $typeCol = ModelSchema::col('category_columns', 'type');
        if ($typeCol && ModelSchema::hasColumn($cat, $typeCol)) {
            $wrappedType = $cat->getConnection()->getQueryGrammar()->wrap($typeCol);
            $byType = $base()
                ->selectRaw("{$wrappedType}, COUNT(*) as cnt")
                ->groupBy($typeCol)
                ->pluck('cnt', $typeCol)
                ->map(fn ($v) => (int) $v)
                ->all();
        }

        return ['total' => $total, 'by_type' => $byType];
    }

    private function userHealth(): array
    {
        $user = ModelSchema::optionalModel('user_model');
        if (! $user) {
            return ['total' => 0, 'staff' => 0, 'users' => 0, 'active' => 0];
        }

        $base = fn () => ModelSchema::withoutTrashed($user->newQueryWithoutScopes(), $user);
        $total = $base()->count();

        $staff = 0;
        $staffQuery = $base();
        if ($this->auth->applyStaffQuery($staffQuery, $user, true)) {
            $staff = $staffQuery->count();
        }

        $statusCol = ModelSchema::col('user_columns', 'status');
        $active = ($statusCol && ModelSchema::hasColumn($user, $statusCol))
            ? $base()->where($statusCol, config('apexseo.user_values.active', 'active'))->count()
            : $total;

        return [
            'total' => $total,
            'staff' => $staff,
            'users' => max(0, $total - $staff),
            'active' => $active,
        ];
    }
}
