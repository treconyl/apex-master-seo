<?php

namespace Treconyl\ApexMasterSeo\Http\Controllers;

use Treconyl\ApexMasterSeo\Support\Authorizer;
use Treconyl\ApexMasterSeo\Support\ModelSchema;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use Illuminate\Support\Str;

class CategoryController extends Controller
{
    public function __construct(private readonly Authorizer $auth) {}

    public function index(Request $request): array
    {
        $this->auth->can($request, 'categories:read');

        $category = $this->model();
        $query = ModelSchema::withoutTrashed($category->newQueryWithoutScopes(), $category);

        $typeCol = ModelSchema::col('category_columns', 'type');
        if ($typeCol && ModelSchema::hasColumn($category, $typeCol) && ($type = ModelSchema::queryString($request, 'type')) !== null) {
            $query->where($typeCol, $type);
        }

        $statusCol = ModelSchema::col('category_columns', 'status');
        if ($statusCol && ModelSchema::hasColumn($category, $statusCol) && ($status = ModelSchema::queryString($request, 'status')) !== null) {
            $query->where($statusCol, $status);
        }

        $parentCol = ModelSchema::col('category_columns', 'parent_id');
        if ($parentCol && ModelSchema::hasColumn($category, $parentCol) && $request->query->has('parent_id')) {
            $rawParent = $request->query('parent_id');
            if (! is_scalar($rawParent) && $rawParent !== null) {
                abort(422, 'Invalid parent_id.');
            }
            $parentId = trim((string) ($rawParent ?? ''));
            if ($parentId === '' || Str::lower($parentId) === 'null') {
                $query->whereNull($parentCol);
            } else {
                abort_unless(ModelSchema::isValidKey($category, $parentId), 422, 'Invalid parent_id.');
                $query->where($parentCol, $parentId);
            }
        }

        if (($q = ModelSchema::queryString($request, 'q')) !== null) {
            ModelSchema::whereLike($query, $category, [
                ModelSchema::col('category_columns', 'name'),
                ModelSchema::col('category_columns', 'slug'),
            ], $q);
        }

        if (method_exists($category, 'posts')) {
            $postModel = ModelSchema::optionalModel('post_model');
            $query->withCount(['posts' => function ($sub) use ($postModel) {
                if ($postModel instanceof Model) {
                    ModelSchema::withoutTrashed($sub, $postModel);
                }
            }]);
        }

        $nameCol = ModelSchema::col('category_columns', 'name');
        $query->orderBy(($nameCol && ModelSchema::hasColumn($category, $nameCol)) ? $nameCol : $category->getKeyName());

        return [
            'data' => $query->limit(500)->get()->map(fn (Model $c) => $this->serialize($c))->values()->all(),
        ];
    }

    public function store(Request $request)
    {
        $this->auth->can($request, 'categories:write');

        $data = $request->validate([
            'name' => 'required|string|max:255',
            'slug' => 'nullable|string|max:255',
            'type' => 'nullable|string|max:32',
            'parent_id' => 'nullable|integer',
            'description' => 'nullable|string|max:2000',
            'image' => ['nullable', 'string', 'max:2048', ModelSchema::safeUrlRule()],
            'content' => 'nullable|string|max:500000',
            'meta_title' => 'nullable|string|max:255',
            'meta_keywords' => 'nullable|string|max:500',
            'meta_description' => 'nullable|string|max:1000',
            'status' => 'nullable|string|max:32',
        ]);

        $status = $data['status'] ?? (string) config('apexseo.status.published', 'published');
        if ($err = $this->invalidStatusResponse($status)) {
            return $err;
        }

        $category = $this->model();
        if (($data['parent_id'] ?? null) !== null) {
            abort_unless(ModelSchema::findLive($category, (string) $data['parent_id']) !== null, 422, 'Parent category not found.');
        }

        $slug = ModelSchema::uniqueSlug($category, ModelSchema::col('category_columns', 'slug'), ($data['slug'] ?? null) ?: $data['name'], 'danh-muc');

        ModelSchema::fillMapped($category, 'category_columns', [
            'name' => $data['name'],
            'slug' => $slug,
            'type' => $data['type'] ?? 'post',
            'parent_id' => $data['parent_id'] ?? null,
            'description' => $data['description'] ?? null,
            'image' => $data['image'] ?? null,
            'content' => ModelSchema::sanitizeHtml($data['content'] ?? null),
            'meta_title' => $data['meta_title'] ?? null,
            'meta_keywords' => $data['meta_keywords'] ?? null,
            'meta_description' => $data['meta_description'] ?? null,
            'status' => $status,
            'author' => $request->user()->getKey(),
        ]);

        try {
            $category->save();
        } catch (UniqueConstraintViolationException) {
            return response()->json(['message' => 'Category slug already exists.', 'errors' => ['slug' => ['Slug already exists.']]], 422);
        }

        return response()->json($this->serialize($category), 201);
    }

    public function update(Request $request, string $id)
    {
        $this->auth->can($request, 'categories:write');
        $category = $this->liveOrFail($id);

        $data = $request->validate([
            'name' => 'sometimes|required|string|max:255',
            'slug' => 'sometimes|nullable|string|max:255',
            'type' => 'sometimes|nullable|string|max:32',
            'parent_id' => 'sometimes|nullable|integer',
            'description' => 'sometimes|nullable|string|max:2000',
            'image' => ['sometimes', 'nullable', 'string', 'max:2048', ModelSchema::safeUrlRule()],
            'content' => 'sometimes|nullable|string|max:500000',
            'meta_title' => 'sometimes|nullable|string|max:255',
            'meta_keywords' => 'sometimes|nullable|string|max:500',
            'meta_description' => 'sometimes|nullable|string|max:1000',
            'status' => 'sometimes|required|string|max:32',
        ]);

        if (array_key_exists('status', $data) && ($err = $this->invalidStatusResponse($data['status']))) {
            return $err;
        }

        if (array_key_exists('parent_id', $data) && $data['parent_id'] !== null) {
            $this->assertNoParentCycle($category, $data['parent_id']);
        }

        $payload = [];
        foreach (['name', 'type', 'parent_id', 'description', 'image', 'meta_title', 'meta_keywords', 'meta_description', 'status'] as $key) {
            if (array_key_exists($key, $data)) {
                $payload[$key] = $data[$key];
            }
        }
        if (array_key_exists('content', $data)) {
            $payload['content'] = ModelSchema::sanitizeHtml($data['content']);
        }
        if (array_key_exists('slug', $data) && $data['slug'] !== null && $data['slug'] !== '') {
            $slugCol = ModelSchema::col('category_columns', 'slug');
            if (! $slugCol || Str::slug($data['slug']) !== (string) ModelSchema::scalarAttr($category, $slugCol)) {
                $payload['slug'] = ModelSchema::uniqueSlug($category, $slugCol, $data['slug'], 'danh-muc', $category->getKey());
            }
        }

        ModelSchema::fillMapped($category, 'category_columns', $payload);
        try {
            $category->save();
        } catch (UniqueConstraintViolationException) {
            return response()->json(['message' => 'Category slug already exists.', 'errors' => ['slug' => ['Slug already exists.']]], 422);
        }

        return $this->serialize($category->fresh() ?? $category);
    }

    public function destroy(Request $request, string $id): array
    {
        $this->auth->can($request, 'categories:write');
        $category = $this->liveOrFail($id);

        $parentCol = ModelSchema::col('category_columns', 'parent_id');
        if ($parentCol && ModelSchema::hasColumn($category, $parentCol)) {
            $hasChildren = ModelSchema::withoutTrashed($category->newQueryWithoutScopes(), $category)
                ->where($parentCol, $category->getKey())
                ->exists();
            abort_if($hasChildren, 422, 'Cannot delete a category that has child categories.');
        }

        $postModel = ModelSchema::optionalModel('post_model');
        $postCatCol = ModelSchema::col('columns', 'category_id');
        if ($postModel && $postCatCol && ModelSchema::hasColumn($postModel, $postCatCol)) {
            $hasPosts = ModelSchema::withoutTrashed($postModel->newQueryWithoutScopes(), $postModel)
                ->where($postCatCol, $category->getKey())
                ->exists();
            abort_if($hasPosts, 422, 'Cannot delete a category that still has posts.');
        } elseif (method_exists($category, 'posts')) {
            $rel = $category->posts();
            if ($postModel) {
                ModelSchema::withoutTrashed($rel->getQuery(), $postModel);
            }
            abort_if($rel->exists(), 422, 'Cannot delete a category that still has posts.');
        }

        ModelSchema::softDelete($category);

        return ['deleted' => true, 'id' => $category->getKey()];
    }

    private function assertNoParentCycle(Model $category, mixed $parentId): void
    {
        $parentCol = ModelSchema::col('category_columns', 'parent_id');
        $seen = [(string) $category->getKey() => true];
        $cursor = (string) $parentId;

        for ($hop = 0; $hop < 50 && $cursor !== ''; $hop++) {
            if (isset($seen[$cursor])) {
                abort(422, 'Category parent would create a cycle.');
            }
            $seen[$cursor] = true;
            $node = ModelSchema::findLive($category, $cursor);
            if ($hop === 0) {
                abort_unless($node !== null, 422, 'Parent category not found.');
            }
            if (! $node || ! $parentCol || ! ModelSchema::hasColumn($node, $parentCol)) {
                return;
            }
            $next = ModelSchema::scalarAttr($node, $parentCol);
            $cursor = $next !== null ? (string) $next : '';
        }

        if ($cursor !== '') {
            abort(422, 'Category hierarchy exceeds maximum nesting depth.');
        }
    }

    private function invalidStatusResponse(string $status)
    {
        $allowed = [(string) config('apexseo.status.draft', 'draft'), (string) config('apexseo.status.published', 'published')];

        return in_array($status, $allowed, true)
            ? null
            : response()->json(['message' => 'Invalid category status.', 'errors' => ['status' => ['Invalid status.']]], 422);
    }

    private function model(): Model
    {
        return ModelSchema::modelInstance('category_model', 'Category');
    }

    private function liveOrFail(string $id): Model
    {
        $cat = ModelSchema::findLive($this->model(), $id);
        abort_unless($cat, 404, 'Category not found.');

        return $cat;
    }

    private function serialize(Model $c): array
    {
        $get = fn (string $field) => ModelSchema::scalarAttr($c, ModelSchema::col('category_columns', $field));

        return [
            'id' => $c->getKey(),
            'parent_id' => $get('parent_id'),
            'name' => $get('name'),
            'slug' => $get('slug'),
            'url' => $this->url($c, (string) $get('slug'), $get('type')),
            'type' => $get('type'),
            'description' => $get('description'),
            'image' => $get('image'),
            'content' => $get('content'),
            'meta_title' => $get('meta_title'),
            'meta_keywords' => $get('meta_keywords'),
            'meta_description' => $get('meta_description'),
            'status' => $get('status'),
            'posts_count' => isset($c->posts_count) ? (int) $c->posts_count : 0,
            'created_at' => ModelSchema::formatDate($c->created_at),
            'updated_at' => ModelSchema::formatDate($c->updated_at),
        ];
    }

    /** `apexseo.category_url`: a string pattern, an array keyed by category type with a `default`, or null for none. */
    private function url(Model $c, string $slug, mixed $type): ?string
    {
        $pattern = config('apexseo.category_url');
        if (is_array($pattern)) {
            $pattern = $pattern[(string) $type] ?? $pattern['default'] ?? null;
        }

        return is_string($pattern) && $pattern !== '' && $slug !== '' ? url(strtr($pattern, ['{slug}' => $slug, '{id}' => (string) $c->getKey()])) : null;
    }
}
