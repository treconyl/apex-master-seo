<?php

namespace Treconyl\ApexMasterSeo\Http\Controllers;

use Treconyl\ApexMasterSeo\Support\Authorizer;
use Treconyl\ApexMasterSeo\Support\ModelSchema;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use Illuminate\Support\Str;

class PostController extends Controller
{
    public function __construct(private readonly Authorizer $auth) {}

    public function index(Request $request): array
    {
        $this->auth->can($request, 'posts:read');

        $post = $this->model();
        $query = ModelSchema::withoutTrashed($post->newQueryWithoutScopes(), $post);

        $statusCol = ModelSchema::col('columns', 'status');
        if ($statusCol && ModelSchema::hasColumn($post, $statusCol) && ($status = ModelSchema::queryString($request, 'status')) !== null) {
            $query->where($statusCol, $status);
        }

        $catCol = ModelSchema::col('columns', 'category_id');
        if ($catCol && ModelSchema::hasColumn($post, $catCol) && $request->query->has('category_id')) {
            $rawCat = $request->query('category_id');
            if (! is_scalar($rawCat) && $rawCat !== null) {
                abort(422, 'Invalid category_id.');
            }
            $catId = trim((string) ($rawCat ?? ''));
            if ($catId !== '') {
                $catModel = ModelSchema::optionalModel('category_model');
                $valid = $catModel ? ModelSchema::isValidKey($catModel, $catId) : (ctype_digit($catId) && strlen($catId) <= 19);
                abort_unless($valid, 422, 'Invalid category_id.');
                $query->where($catCol, $catId);
            }
        }

        if (($q = ModelSchema::queryString($request, 'q')) !== null) {
            ModelSchema::whereLike($query, $post, [
                ModelSchema::col('columns', 'title'),
                ModelSchema::col('columns', 'slug'),
                $this->keywordsCol(),
            ], $q);
        }

        $with = $this->postRelations($post);
        if ($with !== []) {
            $query->with($with);
        }

        $orderCol = ModelSchema::hasColumn($post, 'updated_at') ? 'updated_at' : $post->getKeyName();
        $perPage = ModelSchema::queryInt($request, 'per_page', 20, 1, 100);
        $page = ModelSchema::queryInt($request, 'page', 1, 1, 100000);

        $paginator = $query->orderByDesc($orderCol)->orderByDesc($post->getKeyName())->paginate($perPage, ['*'], 'page', $page);
        $canReadUsers = $this->auth->hasAbility($request, 'users:read');

        return [
            'data' => collect($this->warmTypes($paginator->items()))->map(fn (Model $p) => $this->serialize($p, false, $canReadUsers))->values()->all(),
            'meta' => [
                'current_page' => $paginator->currentPage(),
                'per_page' => $paginator->perPage(),
                'total' => $paginator->total(),
                'last_page' => $paginator->lastPage(),
            ],
        ];
    }

    public function show(Request $request, string $id): array
    {
        $this->auth->can($request, 'posts:read');
        $post = $this->liveOrFail($id);
        $this->loadRelations($post);

        return $this->serialize($post, true, $this->auth->hasAbility($request, 'users:read'));
    }

    public function store(Request $request)
    {
        $this->auth->can($request, 'posts:draft');

        $data = $request->validate([
            'client_ref' => 'nullable|string|max:100',
            'title' => 'required|string|max:255',
            'slug' => 'nullable|string|max:255',
            'content_html' => 'required_without:content|nullable|string|max:500000',
            'content' => 'required_without:content_html|nullable|string|max:500000',
            'meta_title' => 'nullable|string|max:255',
            'meta_description' => 'nullable|string|max:1000',
            'meta_keywords' => 'nullable|string|max:500',
            'keyword' => 'nullable|string|max:500',
            'category_id' => 'nullable|integer',
            'image' => ['nullable', 'string', 'max:2048', ModelSchema::safeUrlRule()],
            'status' => 'nullable|string|max:32',
        ]);

        $draftStatus = (string) config('apexseo.status.draft', 'draft');
        $pubStatus = (string) config('apexseo.status.published', 'published');
        $status = $data['status'] ?? $draftStatus;

        if (! in_array($status, [$draftStatus, $pubStatus], true)) {
            return response()->json(['message' => 'Invalid post status.', 'errors' => ['status' => ['Invalid status.']]], 422);
        }
        if ($status === $pubStatus) {
            $this->auth->can($request, 'posts:publish');
        }

        $defaultCat = config('apexseo.default_category_id');
        if (is_string($defaultCat)) {
            $defaultCat = trim($defaultCat);
        }
        $defaultCat = ($defaultCat === '' || $defaultCat === null) ? null : $defaultCat;
        $categoryId = $data['category_id'] ?? $defaultCat;
        if ($categoryId === null && ModelSchema::hasColumn($this->model(), ModelSchema::col('columns', 'category_id'))) {
            $categoryId = $this->defaultCategoryId();
        }
        if ($categoryId !== null) {
            $this->assertCategoryExists($categoryId);
        }

        $ref = ($data['client_ref'] ?? null) ?: 'api-'.Str::ulid();
        $fields = $this->extractWritableFields($data, $status, $categoryId, $request->user()->getKey());
        $canReadUsers = $this->auth->hasAbility($request, 'users:read');

        for ($try = 1; ; $try++) {
            if ($existing = $this->byRef($ref)) {
                $this->loadRelations($existing);

                return response()->json($this->serialize($existing, true, $canReadUsers), 200);
            }
            try {
                $post = $this->model()->getConnection()->transaction(function () use ($fields, $data, $ref, $status, $pubStatus) {
                    $post = $this->model();
                    $slug = ModelSchema::uniqueSlug($post, ModelSchema::col('columns', 'slug'), ($data['slug'] ?? null) ?: $data['title'], 'bai-viet');
                    $payload = $fields + ['slug' => $slug];
                    if ($status === $pubStatus) {
                        $payload['published_at'] = now();
                    }
                    $this->fillPost($post, $payload);
                    $post->save();
                    $this->refs()->insert([
                        'client_ref' => $ref,
                        'post_key' => (string) $post->getKey(),
                        'created_at' => now(),
                        'updated_at' => now(),
                    ]);

                    return $post;
                });

                $this->loadRelations($post);

                return response()->json($this->serialize($post, true, $canReadUsers), 201);
            } catch (UniqueConstraintViolationException $e) {
                if ($try >= 5) { // racing slug or duplicate ref from a parallel request; retry re-reads both
                    throw $e;
                }
            }
        }
    }

    public function update(Request $request, string $id)
    {
        $this->auth->can($request, 'posts:draft');
        $this->refuseCloudToken($request);
        $post = $this->liveOrFail($id);
        $this->assertOwnedIfStrict((string) $post->getKey());

        $draftStatus = (string) config('apexseo.status.draft', 'draft');
        $pubStatus = (string) config('apexseo.status.published', 'published');
        $currentStatus = ModelSchema::scalarAttr($post, ModelSchema::col('columns', 'status'));
        // Editing or unpublishing an already-published post requires posts:publish.
        if ($currentStatus !== null && (string) $currentStatus === $pubStatus) {
            $this->auth->can($request, 'posts:publish');
        }

        $data = $request->validate([
            'title' => 'sometimes|required|string|max:255',
            'slug' => 'sometimes|nullable|string|max:255',
            'content_html' => 'sometimes|nullable|string|max:500000',
            'content' => 'sometimes|nullable|string|max:500000',
            'meta_title' => 'sometimes|nullable|string|max:255',
            'meta_description' => 'sometimes|nullable|string|max:1000',
            'meta_keywords' => 'sometimes|nullable|string|max:500',
            'keyword' => 'sometimes|nullable|string|max:500',
            'category_id' => 'sometimes|nullable|integer',
            'image' => ['sometimes', 'nullable', 'string', 'max:2048', ModelSchema::safeUrlRule()],
            'status' => 'sometimes|required|string|max:32',
        ]);

        $newStatus = $data['status'] ?? null;
        if ($newStatus !== null && ! in_array($newStatus, [$draftStatus, $pubStatus], true)) {
            return response()->json(['message' => 'Invalid post status.', 'errors' => ['status' => ['Invalid status.']]], 422);
        }
        if ($newStatus === $pubStatus) {
            $this->auth->can($request, 'posts:publish');
        }

        if (array_key_exists('category_id', $data) && $data['category_id'] !== null) {
            $this->assertCategoryExists($data['category_id']);
        }

        $payload = [];
        foreach (['title', 'meta_title', 'meta_description', 'category_id', 'image'] as $field) {
            if (array_key_exists($field, $data)) {
                $payload[$field] = $data[$field];
            }
        }
        if (array_key_exists('slug', $data) && $data['slug'] !== null && $data['slug'] !== '') {
            $slugCol = ModelSchema::col('columns', 'slug');
            $desired = Str::slug($data['slug']);
            if (! $slugCol || $desired !== (string) ModelSchema::scalarAttr($post, $slugCol)) {
                $payload['slug'] = ModelSchema::uniqueSlug($post, $slugCol, $data['slug'], 'bai-viet', $post->getKey());
            }
        }
        if (array_key_exists('content_html', $data) || array_key_exists('content', $data)) {
            $payload['content_html'] = ModelSchema::sanitizeHtml($data['content_html'] ?? $data['content'] ?? null);
        }
        if (array_key_exists('meta_keywords', $data) || array_key_exists('keyword', $data)) {
            $payload['meta_keywords'] = $data['meta_keywords'] ?? $data['keyword'] ?? null;
        }
        if ($newStatus !== null) {
            $payload['status'] = $newStatus;
            $pubAtCol = ModelSchema::col('columns', 'published_at');
            if ($newStatus === $pubStatus && $pubAtCol && ! ModelSchema::scalarAttr($post, $pubAtCol)) {
                $payload['published_at'] = now();
            }
        }

        $this->fillPost($post, $payload);
        try {
            $post->save();
        } catch (UniqueConstraintViolationException) {
            return response()->json(['message' => 'Post slug already exists.', 'errors' => ['slug' => ['Slug already exists.']]], 422);
        }

        $fresh = $post->fresh() ?? $post;
        $this->loadRelations($fresh);

        return $this->serialize($fresh, true, $this->auth->hasAbility($request, 'users:read'));
    }

    public function publish(Request $request, string $id): array
    {
        $this->auth->can($request, 'posts:publish');
        $post = $this->liveOrFail($id);
        $this->assertOwnedIfStrict((string) $post->getKey());
        // The cloud token publishes only posts ApexSEO created, never someone else's draft.
        abort_if(
            $this->auth->isCloudToken($request) && ! $this->refs()->where('post_key', (string) $post->getKey())->exists(),
            403,
            'Token đăng khi tắt máy chỉ đăng được bài do Apex SEO Master tạo.'
        );

        $pubAtCol = ModelSchema::col('columns', 'published_at');
        $payload = ['status' => config('apexseo.status.published', 'published')];
        if ($pubAtCol && ! ModelSchema::scalarAttr($post, $pubAtCol)) {
            $payload['published_at'] = now();
        }
        $this->fillPost($post, $payload);
        $post->save();
        $this->loadRelations($post);

        return $this->serialize($post, true, $this->auth->hasAbility($request, 'users:read'));
    }

    public function unpublish(Request $request, string $id): array
    {
        $this->auth->can($request, 'posts:publish');
        $this->refuseCloudToken($request);
        $post = $this->liveOrFail($id);
        $this->assertOwnedIfStrict((string) $post->getKey());

        $this->fillPost($post, ['status' => config('apexseo.status.draft', 'draft')]);
        $post->save();
        $this->loadRelations($post);

        return $this->serialize($post, true, $this->auth->hasAbility($request, 'users:read'));
    }

    public function destroy(Request $request, string $id): array
    {
        $this->auth->can($request, 'posts:delete');
        $post = $this->liveOrFail($id);
        $this->assertOwnedIfStrict((string) $post->getKey());

        ModelSchema::softDelete($post);

        return ['deleted' => true, 'id' => $post->getKey()];
    }

    private function refuseCloudToken(Request $request): void
    {
        abort_if($this->auth->isCloudToken($request), 403, 'Token đăng khi tắt máy chỉ được tạo và đăng bài mới.');
    }

    private function assertOwnedIfStrict(string $id): void
    {
        if (config('apexseo.publish_only_owned', false)) {
            abort_unless($this->refs()->where('post_key', $id)->exists(), 404, 'Only posts made by ApexSEO can be modified here.');
        }
    }

    private function extractWritableFields(array $data, string $status, mixed $categoryId, mixed $authorId): array
    {
        $rawHtml = $data['content_html'] ?? $data['content'] ?? '';
        $fields = [
            'title' => $data['title'],
            'content_html' => ModelSchema::sanitizeHtml($rawHtml) ?? '',
            'meta_title' => $data['meta_title'] ?? null,
            'meta_description' => $data['meta_description'] ?? null,
            'meta_keywords' => $data['meta_keywords'] ?? $data['keyword'] ?? null,
            'image' => $data['image'] ?? null,
            'status' => $status,
            'author' => $authorId,
        ];
        if ($categoryId !== null) {
            $fields['category_id'] = $categoryId;
        }

        return $fields;
    }

    private function defaultCategoryId(): mixed
    {
        $cat = ModelSchema::optionalModel('category_model');
        if (! $cat) {
            return null;
        }
        $query = ModelSchema::withoutTrashed($cat->newQueryWithoutScopes(), $cat);
        $typeCol = ModelSchema::col('category_columns', 'type');
        if ($typeCol && ModelSchema::hasColumn($cat, $typeCol)) {
            $postId = (clone $query)->where($typeCol, 'post')->orderBy($cat->getKeyName())->value($cat->getKeyName());
            if ($postId !== null) {
                return $postId;
            }
        }

        return $query->orderBy($cat->getKeyName())->value($cat->getKeyName());
    }

    private function assertCategoryExists(mixed $categoryId): void
    {
        $cat = ModelSchema::optionalModel('category_model');
        if (! $cat) {
            return;
        }
        abort_unless(ModelSchema::findLive($cat, (string) $categoryId) !== null, 422, 'Category not found.');
    }

    private function byRef(string $ref): ?Model
    {
        $key = $this->refs()->where('client_ref', $ref)->value('post_key');
        if ($key === null) {
            return null;
        }
        $post = ModelSchema::findLive($this->model(), (string) $key);
        if (! $post) {
            $this->refs()->where('client_ref', $ref)->delete();
        }

        return $post;
    }

    private function liveOrFail(string $key): Model
    {
        $post = ModelSchema::findLive($this->model(), $key);
        abort_unless($post, 404, 'Post not found.');

        return $post;
    }

    private function refs()
    {
        return $this->model()->getConnection()->table('apexseo_refs');
    }

    private function model(): Model
    {
        return ModelSchema::modelInstance('post_model', 'Post');
    }

    private function keywordsCol(): ?string
    {
        return ModelSchema::col('columns', 'meta_keywords') ?? ModelSchema::col('columns', 'keyword');
    }

    private function fillPost(Model $post, array $fields): void
    {
        foreach ($fields as $field => $value) {
            $col = $field === 'meta_keywords' ? $this->keywordsCol() : ModelSchema::col('columns', $field);
            if (ModelSchema::hasColumn($post, $col)) {
                $post->forceFill([$col => $value]);
            }
        }
    }

    /** @return list<string> */
    private function postRelations(Model $post): array
    {
        return array_values(array_filter(['category', 'user'], fn (string $rel) => method_exists($post, $rel)));
    }

    private function loadRelations(Model $post): void
    {
        $with = $this->postRelations($post);
        if ($with !== []) {
            $post->loadMissing($with);
        }
    }

    /** @var array<string,?string> category id => type, filled once per page */
    private array $catTypes = [];

    /** @param iterable<Model> $posts */
    private function warmTypes(iterable $posts): iterable
    {
        $col = ModelSchema::col('columns', 'category_id');
        $ids = [];
        foreach ($posts as $p) {
            $id = $col ? ModelSchema::scalarAttr($p, $col) : null;
            if ($id !== null && ! array_key_exists((string) $id, $this->catTypes)) {
                $ids[(string) $id] = $id;
            }
        }
        $cat = is_array(config('apexseo.url')) && $ids !== [] ? ModelSchema::optionalModel('category_model') : null;
        $typeCol = ModelSchema::col('category_columns', 'type');
        $found = [];
        if ($cat && $typeCol && ModelSchema::hasColumn($cat, $typeCol)) {
            $key = $cat->getKeyName();
            $found = $cat->newQueryWithoutScopes()->whereIn($key, array_values($ids))->pluck($typeCol, $key)->all();
        }
        foreach ($ids as $k => $_) {
            $this->catTypes[$k] = isset($found[$k]) ? (string) $found[$k] : null;
        }

        return $posts;
    }

    /** `apexseo.url` is a string pattern, or an array keyed by category type with a `default` key. */
    private function postUrl(Model $p, string $slug): string
    {
        $pattern = config('apexseo.url', '/{slug}');
        if (is_array($pattern)) {
            $col = ModelSchema::col('columns', 'category_id');
            $id = $col ? ModelSchema::scalarAttr($p, $col) : null;
            if ($id !== null && ! array_key_exists((string) $id, $this->catTypes)) {
                $this->warmTypes([$p]);
            }
            $type = $id !== null ? ($this->catTypes[(string) $id] ?? null) : null;
            $pattern = $pattern[$type] ?? $pattern['default'] ?? '/{slug}';
        }

        return url(strtr((string) $pattern, ['{slug}' => $slug, '{id}' => (string) $p->getKey()]));
    }

    private function serialize(Model $p, bool $includeContent, bool $includeAuthorEmail): array
    {
        $get = fn (?string $col) => ModelSchema::scalarAttr($p, $col);
        $slug = $get(ModelSchema::col('columns', 'slug'));

        $out = [
            'id' => $p->getKey(),
            'title' => $get(ModelSchema::col('columns', 'title')),
            'slug' => $slug,
            'url' => $this->postUrl($p, (string) $slug),
            'status' => $get(ModelSchema::col('columns', 'status')),
            'category_id' => $get(ModelSchema::col('columns', 'category_id')),
            'author_id' => $get(ModelSchema::col('columns', 'author')),
            'image' => $get(ModelSchema::col('columns', 'image')),
            'meta_title' => $get(ModelSchema::col('columns', 'meta_title')),
            'meta_description' => $get(ModelSchema::col('columns', 'meta_description')),
            'meta_keywords' => $get($this->keywordsCol()),
            'published_at' => ModelSchema::formatDate($get(ModelSchema::col('columns', 'published_at'))),
            'created_at' => ModelSchema::formatDate($p->created_at),
            'updated_at' => ModelSchema::formatDate($p->updated_at),
        ];

        if ($p->relationLoaded('category') && $p->category instanceof Model) {
            $out['category'] = [
                'id' => $p->category->getKey(),
                'name' => ModelSchema::scalarAttr($p->category, ModelSchema::col('category_columns', 'name') ?? 'name') ?? $p->category->name ?? null,
                'slug' => ModelSchema::scalarAttr($p->category, ModelSchema::col('category_columns', 'slug') ?? 'slug') ?? $p->category->slug ?? null,
            ];
        }
        if ($p->relationLoaded('user') && $p->user instanceof Model) {
            $author = [
                'id' => $p->user->getKey(),
                'name' => ModelSchema::scalarAttr($p->user, ModelSchema::col('user_columns', 'name') ?? 'name') ?? $p->user->name ?? null,
            ];
            if ($includeAuthorEmail) {
                $author['email'] = ModelSchema::scalarAttr($p->user, ModelSchema::col('user_columns', 'email') ?? 'email') ?? $p->user->email ?? null;
            }
            $out['author'] = $author;
        }
        if ($includeContent) {
            $out['content_html'] = $get(ModelSchema::col('columns', 'content_html'));
            $out['managed_by_apexseo'] = $this->refs()->where('post_key', (string) $p->getKey())->exists();
        }

        return $out;
    }
}
