<?php

namespace Treconyl\ApexMasterSeo\Http\Controllers;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\QueryException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Treconyl\ApexMasterSeo\Support\Authorizer;
use Treconyl\ApexMasterSeo\Support\ModelSchema;

/** Other content models (products, pages…) configured in `apexseo.content`: list, show, edit and create. Never publishes an existing item, unpublishes or deletes. */
class ContentController extends Controller
{
    public const DEFAULT_COLUMNS = [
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
        'specifications' => 'specifications',
        'gallery' => 'multiple_image',
        'image_alt' => 'image_alt',
        'author' => 'user_id',
    ];

    /** Optional per-type fields: writable only when the type's table has the column. */
    private const OPTIONAL = ['specifications', 'gallery', 'image_alt', 'category_id'];

    private const MAX_SPECS = 500;

    private const MAX_GALLERY = 30;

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
        abort_if(config('apexseo.publish_only_owned', false) && ! $this->refs()->where('post_key', "{$type}:{$item->getKey()}")->exists(),
            404, 'Only posts made by ApexSEO can be modified here.');
        $this->refuseUnsupported($type, $item, $request);

        $data = $request->validate([
            'title' => 'sometimes|required|string|max:255',
            'slug' => 'sometimes|nullable|string|max:255',
            'content_html' => 'sometimes|nullable|string|max:500000',
            'content' => 'sometimes|nullable|string|max:500000',
            'meta_title' => 'sometimes|nullable|string|max:255',
            'meta_description' => 'sometimes|nullable|string|max:1000',
            'meta_keywords' => 'sometimes|nullable|string|max:500',
            'image' => ['sometimes', 'nullable', 'string', 'max:2048', ModelSchema::safeUrlRule()],
        ] + $this->optionalRules('sometimes'));

        $payload = array_intersect_key($data, array_flip(['title', 'meta_title', 'meta_description', 'meta_keywords', 'image']))
            + $this->optionalPayload($data, $this->storedGallery($type, $item));
        if (array_key_exists('content_html', $data) || array_key_exists('content', $data)) {
            $payload['content_html'] = ModelSchema::sanitizeHtml($data['content_html'] ?? $data['content'] ?? null);
        }
        $slugCol = $this->col($type, 'slug');
        if (($data['slug'] ?? '') !== '' && Str::slug($data['slug']) !== (string) ModelSchema::scalarAttr($item, $slugCol)) {
            $payload['slug'] = ModelSchema::uniqueSlug($item, $slugCol, $data['slug'], $type, $item->getKey());
        }
        $this->assign($type, $item, $payload);
        try {
            $item->save();
        } catch (UniqueConstraintViolationException) {
            return response()->json(['message' => 'Slug already exists.', 'errors' => ['slug' => ['Slug already exists.']]], 422);
        }

        return $this->serialize($type, $item->fresh() ?? $item, true);
    }

    public function store(Request $request, string $type): JsonResponse
    {
        $this->auth->can($request, 'content:write');
        $model = $this->model($type);
        abort_unless(ModelSchema::hasColumn($model, $this->col($type, 'title')) && ModelSchema::hasColumn($model, $this->col($type, 'status')),
            422, 'Loại nội dung này không có cột tiêu đề hoặc trạng thái nên không tạo mới qua API được.');
        $this->refuseUnsupported($type, $model, $request);

        $draft = (string) config('apexseo.status.draft', 'draft');
        $published = (string) config('apexseo.status.published', 'published');
        $data = $request->validate([
            'client_ref' => 'nullable|string|max:100',
            'title' => 'required|string|max:255',
            'slug' => 'nullable|string|max:255',
            'content_html' => 'nullable|string|max:500000',
            'content' => 'nullable|string|max:500000',
            'meta_title' => 'nullable|string|max:255',
            'meta_description' => 'nullable|string|max:1000',
            'meta_keywords' => 'nullable|string|max:500',
            'image' => ['nullable', 'string', 'max:2048', ModelSchema::safeUrlRule()],
            'status' => ['nullable', 'string', Rule::in([$draft, $published])],
        ] + $this->optionalRules('nullable'));

        $status = $data['status'] ?? $draft;
        $fields = array_intersect_key($data, array_flip(['title', 'meta_title', 'meta_description', 'meta_keywords', 'image']))
            + $this->optionalPayload($data)
            + ['content_html' => ModelSchema::sanitizeHtml($data['content_html'] ?? $data['content'] ?? null) ?? '', 'status' => $status];
        if ($status === $published) {
            $fields['published_at'] = now();
        }
        $fields['author'] = $request->user()->getKey();
        $ref = ($data['client_ref'] ?? null) ?: 'api-'.Str::ulid();

        for ($try = 1; ; $try++) {
            if ($key = $this->refs()->where('client_ref', $ref)->value('post_key')) {
                $existing = str_starts_with($key, "{$type}:") ? ModelSchema::findLive($model, substr($key, strlen($type) + 1)) : null;
                abort_unless($existing || str_starts_with($key, "{$type}:"), 422, 'client_ref đã dùng cho nội dung khác.');
                if ($existing) {
                    return response()->json($this->serialize($type, $existing, true), 200);
                }
                $this->refs()->where('client_ref', $ref)->delete(); // the item it pointed to is gone
            }
            try {
                $item = $model->getConnection()->transaction(function () use ($type, $model, $fields, $data, $ref) {
                    $item = new $model;
                    $this->assign($type, $item, $fields);
                    $slugCol = $this->col($type, 'slug');
                    $slug = ModelSchema::uniqueSlug($item, $slugCol, ($data['slug'] ?? null) ?: $data['title'], $type);
                    $this->assign($type, $item, ['slug' => $slug]);
                    $item->save();
                    $this->refs()->insert(['client_ref' => $ref, 'post_key' => "{$type}:{$item->getKey()}", 'created_at' => now(), 'updated_at' => now()]);

                    return $item;
                });

                return response()->json($this->serialize($type, $item->fresh() ?? $item, true), 201);
            } catch (UniqueConstraintViolationException $e) {
                if ($try >= 5) { // racing slug or duplicate ref from a parallel request; the retry re-reads both
                    throw $e;
                }
            } catch (QueryException $e) {
                report($e);

                return response()->json(['message' => 'Website không nhận nội dung này (bảng có cột bắt buộc mà API chưa điền được).', 'errors' => ['title' => ['Không tạo được.']]], 422);
            }
        }
    }

    /** @return array<string, array{label: string, create: bool, fields: list<string>, limits: array<string,int>}> what the app can write per type (feature detection). */
    public static function capabilities(): array
    {
        $self = app(self::class);
        $out = [];
        foreach (self::configured() as $type => $cfg) {
            $model = new $cfg['model'];
            $has = fn (string $f) => ModelSchema::hasColumn($model, $self->col($type, $f));
            $fields = ['title', 'slug', 'content_html', 'meta_title', 'meta_description', 'meta_keywords', 'image', ...self::OPTIONAL];
            $out[$type] = [
                'label' => (string) ($cfg['label'] ?? Str::headline($type)),
                'create' => $has('title') && $has('status'),
                'fields' => array_values(array_filter($fields, $has)),
                'limits' => ['specifications' => self::MAX_SPECS, 'gallery' => self::MAX_GALLERY],
            ];
        }

        return $out;
    }

    /** 422 naming the field when the request carries an optional field this type's table cannot hold (never silently ignored). */
    private function refuseUnsupported(string $type, Model $m, Request $request): void
    {
        foreach (self::OPTIONAL as $field) {
            if ($request->has($field) && ! ModelSchema::hasColumn($m, $this->col($type, $field))) {
                throw ValidationException::withMessages([$field => "Loại nội dung '{$type}' của website này không hỗ trợ trường {$field}."]);
            }
        }
    }

    private function optionalRules(string $lead): array
    {
        $lead = $lead === 'sometimes' ? ['sometimes', 'nullable'] : ['nullable'];

        return [
            'specifications' => [...$lead, 'array', 'max:'.self::MAX_SPECS],
            'specifications.*' => ['array'],
            'specifications.*.label' => ['required', 'string', 'max:255'],
            'specifications.*.value' => ['nullable', 'string', 'max:2000'],
            'gallery' => [...$lead, 'array', 'max:'.self::MAX_GALLERY],
            'gallery.*' => ['required', 'string', 'max:2048', ModelSchema::safeUrlRule()],
            'image_alt' => [...$lead, 'string', 'max:255'],
            'category_id' => [...$lead, 'integer'],
        ];
    }

    /** Validated optional fields in storable shape (specs stripped, gallery as same-site paths, category checked). */
    private function optionalPayload(array $data, ?array $known = null): array
    {
        $out = [];
        if (array_key_exists('specifications', $data)) {
            $out['specifications'] = [];
            foreach ((array) $data['specifications'] as $i => $row) {
                $label = trim(strip_tags((string) $row['label']));
                if ($label === '') {
                    throw ValidationException::withMessages(["specifications.{$i}.label" => 'Tên thông số không được để trống.']);
                }
                $out['specifications'][] = ['label' => $label, 'value' => trim(strip_tags((string) ($row['value'] ?? '')))];
            }
        }
        if (array_key_exists('gallery', $data)) {
            $out['gallery'] = array_map(fn ($u, $i) => ($known[trim((string) $u)] ?? null) ?? $this->galleryPath((string) $u, $i), (array) $data['gallery'], array_keys((array) $data['gallery']));
        }
        if (array_key_exists('image_alt', $data)) {
            $out['image_alt'] = $data['image_alt'] === null ? null : trim(strip_tags($data['image_alt']));
        }
        if (array_key_exists('category_id', $data)) {
            if ($data['category_id'] !== null && ($cat = ModelSchema::optionalModel('category_model'))) {
                if (ModelSchema::findLive($cat, (string) $data['category_id']) === null) {
                    throw ValidationException::withMessages(['category_id' => 'Danh mục không tồn tại.']);
                }
            }
            $out['category_id'] = $data['category_id'];
        }

        return $out;
    }

    /** The host stores gallery entries as root-relative paths (`/storage/...`, what its theme prints with url()): turn a URL of this site into that, refuse other hosts. */
    private function galleryPath(string $url, int|string $i): string
    {
        $url = trim($url);
        if (! str_starts_with($url, '/')) {
            $host = strtolower((string) parse_url($url, PHP_URL_HOST));
            $own = array_filter([strtolower((string) parse_url(url('/'), PHP_URL_HOST)), strtolower((string) parse_url((string) config('app.url'), PHP_URL_HOST))]);
            if (! in_array($host, $own, true)) {
                throw ValidationException::withMessages(["gallery.{$i}" => 'Ảnh phải nằm trên chính website này (tải lên thư viện ảnh trước, rồi dùng đường dẫn của nó).']);
            }
            $url = (string) parse_url($url, PHP_URL_PATH);
        }
        $path = explode('#', explode('?', $url)[0])[0];
        $decoded = $path;
        for ($n = 0; $n < 5 && ($next = rawurldecode($decoded)) !== $decoded; $n++) { // %252e%252e decodes in layers
            $decoded = $next;
        }
        // `/\host` reads as `//host` in browsers, so no backslash, empty segment, dot-dot, control char or encoded slash may survive.
        if (! str_starts_with($path, '/') || $path === '/' || preg_match('#\\\\|//|[\x00-\x1F\x7F]#', $decoded) || str_contains($decoded, '..') || preg_match('/%(2f|5c)/i', $path)) {
            throw ValidationException::withMessages(["gallery.{$i}" => 'Đường dẫn ảnh không hợp lệ.']);
        }

        return $path;
    }

    /** Write logical fields to their mapped columns; list fields go in the host's own format (array when cast, else a JSON string). */
    private function assign(string $type, Model $m, array $fields): void
    {
        foreach ($fields as $field => $value) {
            $col = $this->col($type, $field);
            if (! ModelSchema::hasColumn($m, $col)) {
                continue;
            }
            if (in_array($field, ['specifications', 'gallery'], true) && ! $m->hasCast($col)) {
                $value = json_encode($value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
            }
            $m->forceFill([$col => $value]);
        }
    }

    /** @return list<array{label: string, value: string}> */
    private function readSpecs(mixed $raw): array
    {
        $rows = is_string($raw) ? json_decode($raw, true) : $raw;
        $out = [];
        foreach (is_array($rows) ? $rows : [] as $k => $row) {
            if (is_array($row)) {
                [$label, $value] = [$row['label'] ?? $row['name'] ?? null, $row['value'] ?? null];
            } elseif (is_string($k)) { // {label: value} map
                [$label, $value] = [$k, $row];
            } else {
                continue;
            }
            $label = is_scalar($label) ? trim((string) $label) : '';
            $value = is_scalar($value) ? trim((string) $value) : '';
            if ($label !== '' || $value !== '') {
                $out[] = ['label' => $label, 'value' => $value];
            }
        }

        return $out;
    }

    /** @return list<string> public image URLs */
    private function readGallery(mixed $raw): array
    {
        return array_keys($this->galleryMap($raw));
    }

    /** @return array<string, string> public URL (what GET shows) => entry exactly as stored */
    private function galleryMap(mixed $raw): array
    {
        $items = is_string($raw) ? json_decode($raw, true) : $raw;
        $out = [];
        foreach (is_array($items) ? $items : [] as $v) {
            $v = is_string($v) ? trim($v) : '';
            if ($v === '') {
                continue;
            }
            $url = $v;
            if (! preg_match('#^https?://#i', $url) && ! str_starts_with($url, '/')) { // bare path on the media disk
                $url = Storage::disk((string) config('apexseo.media.disk', 'public'))->url($url);
            }
            $out[str_starts_with($url, '/') ? url($url) : $url] ??= $v;
        }

        return $out;
    }

    /** Entries already on the item, so an edit that re-sends them keeps the host's own format (CDN URL, bare path). */
    private function storedGallery(string $type, Model $m): ?array
    {
        $col = $this->col($type, 'gallery');

        return ModelSchema::hasColumn($m, $col) ? $this->galleryMap($m->getAttribute($col)) : null;
    }

    private function refs()
    {
        return ModelSchema::modelInstance('post_model', 'Post')->getConnection()->table('apexseo_refs');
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
            $out['image_alt'] = $get('image_alt');
            $out['specifications'] = ModelSchema::hasColumn($m, $this->col($type, 'specifications')) ? $this->readSpecs($get('specifications')) : null;
            $out['gallery'] = ModelSchema::hasColumn($m, $this->col($type, 'gallery')) ? $this->readGallery($get('gallery')) : null;
        }

        return $out;
    }
}
