<?php

namespace Treconyl\ApexMasterSeo\Http\Controllers;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use Illuminate\Support\Str;
use Treconyl\ApexMasterSeo\Support\Authorizer;
use Treconyl\ApexMasterSeo\Support\ModelSchema;

/** Other content models (products, pages…) configured in `apexseo.content`: list, show and SEO edits. Never creates, publishes or deletes. */
class ContentController extends Controller
{
    private const DEFAULT_COLUMNS = [
        'title' => 'title',
        'slug' => 'slug',
        'content_html' => 'content',
        'meta_title' => 'meta_title',
        'meta_description' => 'meta_description',
        'meta_keywords' => 'meta_keywords',
        'category_id' => 'category_id',
        'image' => 'image',
        'status' => 'status',
        'published_at' => 'published_at',
    ];

    public function __construct(private readonly Authorizer $auth) {}

    public function types(Request $request): array
    {
        $this->auth->can($request, 'content:read');

        $out = [];
        foreach (self::configured() as $type => $cfg) {
            $model = new $cfg['model'];
            $out[] = [
                'type' => $type,
                'label' => (string) ($cfg['label'] ?? Str::headline($type)),
                'total' => ModelSchema::withoutTrashed($model->newQueryWithoutScopes(), $model)->count(),
            ];
        }

        return ['data' => $out];
    }

    public function index(Request $request, string $type): array
    {
        $this->auth->can($request, 'content:read');
        $model = $this->model($type);
        $query = ModelSchema::withoutTrashed($model->newQueryWithoutScopes(), $model);

        $statusCol = $this->col($type, 'status');
        if (ModelSchema::hasColumn($model, $statusCol) && ($status = ModelSchema::queryString($request, 'status')) !== null) {
            $query->where($statusCol, $status);
        }
        $catCol = $this->col($type, 'category_id');
        if (ModelSchema::hasColumn($model, $catCol) && ($cat = ModelSchema::queryString($request, 'category_id')) !== null) {
            abort_unless(ctype_digit($cat) && strlen($cat) <= 19, 422, 'Invalid category_id.');
            $query->where($catCol, $cat);
        }
        if (($q = ModelSchema::queryString($request, 'q')) !== null) {
            ModelSchema::whereLike($query, $model, [$this->col($type, 'title'), $this->col($type, 'slug')], $q);
        }
        if ($this->hasCategory($model)) {
            $query->with('category');
        }

        $orderCol = ModelSchema::hasColumn($model, 'updated_at') ? 'updated_at' : $model->getKeyName();
        $paginator = $query->orderByDesc($orderCol)->orderByDesc($model->getKeyName())->paginate(
            ModelSchema::queryInt($request, 'per_page', 20, 1, 100),
            ['*'],
            'page',
            ModelSchema::queryInt($request, 'page', 1, 1, 100000),
        );

        return [
            'data' => collect($paginator->items())->map(fn (Model $m) => $this->serialize($type, $m, false))->values()->all(),
            'meta' => [
                'current_page' => $paginator->currentPage(),
                'per_page' => $paginator->perPage(),
                'total' => $paginator->total(),
                'last_page' => $paginator->lastPage(),
            ],
        ];
    }

    public function show(Request $request, string $type, string $id): array
    {
        $this->auth->can($request, 'content:read');

        return $this->serialize($type, $this->liveOrFail($type, $id), true);
    }

    public function update(Request $request, string $type, string $id): array|\Illuminate\Http\JsonResponse
    {
        $this->auth->can($request, 'content:write');
        $item = $this->liveOrFail($type, $id);
        abort_if(config('apexseo.publish_only_owned', false), 404, 'Only posts made by ApexSEO can be modified here.');

        $data = $request->validate([
            'title' => 'sometimes|required|string|max:255',
            'slug' => 'sometimes|nullable|string|max:255',
            'content_html' => 'sometimes|nullable|string|max:500000',
            'content' => 'sometimes|nullable|string|max:500000',
            'meta_title' => 'sometimes|nullable|string|max:255',
            'meta_description' => 'sometimes|nullable|string|max:1000',
            'meta_keywords' => 'sometimes|nullable|string|max:500',
            'image' => ['sometimes', 'nullable', 'string', 'max:2048', ModelSchema::safeUrlRule()],
        ]);

        $payload = array_intersect_key($data, array_flip(['title', 'meta_title', 'meta_description', 'meta_keywords', 'image']));
        if (array_key_exists('content_html', $data) || array_key_exists('content', $data)) {
            $payload['content_html'] = ModelSchema::sanitizeHtml($data['content_html'] ?? $data['content'] ?? null);
        }
        $slugCol = $this->col($type, 'slug');
        if (($data['slug'] ?? '') !== '' && Str::slug($data['slug']) !== (string) ModelSchema::scalarAttr($item, $slugCol)) {
            $payload['slug'] = ModelSchema::uniqueSlug($item, $slugCol, $data['slug'], $type, $item->getKey());
        }
        foreach ($payload as $field => $value) {
            $col = $this->col($type, $field);
            if (ModelSchema::hasColumn($item, $col)) {
                $item->forceFill([$col => $value]);
            }
        }
        try {
            $item->save();
        } catch (UniqueConstraintViolationException) {
            return response()->json(['message' => 'Slug already exists.', 'errors' => ['slug' => ['Slug already exists.']]], 422);
        }

        return $this->serialize($type, $item->fresh() ?? $item, true);
    }

    /** @return array<string, array> configured types whose model class exists; `post` stays on /posts. */
    public static function configured(): array
    {
        $out = [];
        foreach ((array) config('apexseo.content', []) as $type => $cfg) {
            $class = is_array($cfg) ? ($cfg['model'] ?? null) : null;
            if (is_string($type) && preg_match('/^[a-z][a-z0-9_-]{0,31}$/', $type) && $type !== 'post'
                && is_string($class) && class_exists($class) && is_subclass_of($class, Model::class)) {
                $out[$type] = $cfg;
            }
        }

        return $out;
    }

    private function model(string $type): Model
    {
        $cfg = self::configured()[$type] ?? null;
        abort_unless($cfg !== null, 422, 'Unknown content type.'); // 404 stays reserved for "route missing" (old connector)

        return new $cfg['model'];
    }

    private function col(string $type, string $field): ?string
    {
        $cols = (array) (config("apexseo.content.{$type}.columns") ?? []);
        $col = array_key_exists($field, $cols) ? $cols[$field] : (self::DEFAULT_COLUMNS[$field] ?? null);

        return is_string($col) && $col !== '' ? $col : null;
    }

    private function liveOrFail(string $type, string $id): Model
    {
        $item = ModelSchema::findLive($this->model($type), $id);
        abort_unless($item, 404, 'Item not found.');

        return $item;
    }

    private function hasCategory(Model $model): bool
    {
        return method_exists($model, 'category') && ModelSchema::optionalModel('category_model') !== null;
    }

    private function serialize(string $type, Model $m, bool $full): array
    {
        $get = fn (string $field) => ModelSchema::scalarAttr($m, $this->col($type, $field));
        $slug = (string) $get('slug');
        $pattern = (string) (config("apexseo.content.{$type}.url") ?? '/{slug}');

        $out = [
            'type' => $type,
            'id' => $m->getKey(),
            'title' => $get('title'),
            'slug' => $get('slug'),
            'url' => url(strtr($pattern, ['{slug}' => $slug, '{id}' => (string) $m->getKey()])),
            'status' => $get('status'),
            'category_id' => $get('category_id'),
            'image' => $get('image'),
            'meta_title' => $get('meta_title'),
            'meta_description' => $get('meta_description'),
            'meta_keywords' => $get('meta_keywords'),
            'published_at' => ModelSchema::formatDate($get('published_at')),
            'created_at' => ModelSchema::formatDate($m->created_at),
            'updated_at' => ModelSchema::formatDate($m->updated_at),
        ];
        if ($this->hasCategory($m)) {
            $cat = $m->relationLoaded('category') ? $m->category : $m->category()->first();
            if ($cat instanceof Model) {
                $out['category'] = [
                    'id' => $cat->getKey(),
                    'name' => ModelSchema::scalarAttr($cat, ModelSchema::col('category_columns', 'name')),
                    'slug' => ModelSchema::scalarAttr($cat, ModelSchema::col('category_columns', 'slug')),
                ];
            }
        }
        if ($full) {
            $out['content_html'] = $get('content_html');
        }

        return $out;
    }
}
