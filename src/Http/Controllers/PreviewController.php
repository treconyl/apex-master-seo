<?php

namespace Treconyl\ApexMasterSeo\Http\Controllers;

use Treconyl\ApexMasterSeo\Support\Authorizer;
use Treconyl\ApexMasterSeo\Support\ModelSchema;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\Str;

class PreviewController extends Controller
{
    private const CANDIDATES = ['posts.show', 'post.show', 'blog.show', 'frontend.post.detail'];

    public function __construct(private readonly Authorizer $auth) {}

    public function store(Request $request)
    {
        $this->auth->can($request, 'posts:preview');

        $data = $request->validate([
            'title' => 'required|string|max:255',
            'content' => 'required|string|max:500000',
            'image' => ['nullable', 'string', 'max:2048', ModelSchema::safeUrlRule()],
            'category_id' => 'nullable|integer',
            'meta_title' => 'nullable|string|max:255',
            'meta_description' => 'nullable|string|max:1000',
        ], [
            'title.required' => 'Bài xem trước cần có tiêu đề.',
            'content.required' => 'Bài xem trước cần có nội dung.',
        ]);
        // Always sanitise, even when sanitize_html=false: this HTML is rendered raw and was never purified by the host.
        $data['content'] = ModelSchema::sanitizeHtml($data['content'], true) ?? '';

        $id = Str::random(40);
        $expires = now()->addMinutes(max(1, (int) config('apexseo.preview_ttl_minutes', 30)));
        Cache::put("apexseo.preview.{$id}", $data, $expires);

        return response()->json([
            'url' => URL::temporarySignedRoute('apexseo.preview', $expires, ['id' => $id]),
            'expires_at' => $expires->toIso8601String(),
        ], 201);
    }

    public function show(string $id)
    {
        $data = Cache::get("apexseo.preview.{$id}");
        abort_unless(is_array($data), 404, 'Bản xem trước đã hết hạn.');

        $post = $this->unsavedPost($data);
        $vars = ['post' => $post, 'category' => $post->category ?? null, 'previewData' => $data];

        try {
            $html = view($this->hostView() ?? $this->fallbackView(), $vars)->render();
        } catch (\Throwable $e) {
            // Host view may need data an unsaved post lacks (routes, relations); fall back to the minimal view.
            report($e);
            $html = view('apexseo::preview', $vars)->render();
        }

        return response($html)->withHeaders([
            'X-Robots-Tag' => 'noindex, nofollow',
            'Cache-Control' => 'no-store, private',
            'Content-Type' => 'text/html; charset=UTF-8',
        ]);
    }

    /** Host layout wrapper when configured and present, else the standalone page. */
    private function fallbackView(): string
    {
        $layout = config('apexseo.preview_layout');

        return is_string($layout) && $layout !== '' && view()->exists($layout) ? 'apexseo::preview-layout' : 'apexseo::preview';
    }

    private function hostView(): ?string
    {
        $configured = config('apexseo.preview_view');
        if (is_string($configured) && $configured !== '') {
            return view()->exists($configured) ? $configured : null;
        }
        foreach (self::CANDIDATES as $name) {
            if (view()->exists($name)) {
                return $name;
            }
        }

        return null;
    }

    /** Built with forceFill and never saved: no DB write. */
    private function unsavedPost(array $d): \Illuminate\Database\Eloquent\Model
    {
        $post = ModelSchema::modelInstance('post_model', 'Post');
        ModelSchema::fillMapped($post, 'columns', [
            'title' => $d['title'],
            'slug' => 'xem-truoc',
            'content_html' => $d['content'],
            'meta_title' => $d['meta_title'] ?? null,
            'meta_description' => $d['meta_description'] ?? null,
            'image' => $d['image'] ?? null,
            'category_id' => $d['category_id'] ?? null,
            'status' => config('apexseo.status.published', 'published'),
            'published_at' => now(),
        ]);
        $post->forceFill(['created_at' => now(), 'updated_at' => now()]);

        if (! empty($d['category_id']) && ($cat = ModelSchema::optionalModel('category_model'))) {
            $found = $cat->newQuery()->find($d['category_id']);
            if ($found) {
                $post->setRelation('category', $found);
            }
        }

        return $post;
    }
}
