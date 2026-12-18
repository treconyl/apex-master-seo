<?php

namespace Treconyl\ApexMasterSeo\Http\Controllers;

use Treconyl\ApexMasterSeo\Support\Authorizer;
use Treconyl\ApexMasterSeo\Support\MediaLibrary;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

/**
 * Shared image library: the site's existing public-disk folder (default `images`), read and written through the API only.
 * Every path stays under {disk root}/{media.path}; the sibling private disk folders hold secrets and are never reachable.
 */
class MediaController extends Controller
{
    // SVG is deliberately absent (script carrier). REST-only: MCP JSON-RPC cannot carry multipart files.
    private const TYPES = ['image/jpeg' => 'jpg', 'image/png' => 'png', 'image/webp' => 'webp', 'image/gif' => 'gif'];

    public function __construct(private readonly Authorizer $auth, private readonly MediaLibrary $lib) {}

    public function index(Request $request): array
    {
        $this->auth->can($request, 'media:read');

        $rel = $this->lib->clean($request->query('folder'));
        $base = $this->lib->base();
        $dir = $base === null ? null : realpath($base.'/'.$rel);
        if ($dir === null || $dir === false) {
            // A library root that does not exist yet is simply empty; a missing subfolder is a caller error.
            abort_if($rel !== '', 422, 'Thư mục không tồn tại trong thư viện ảnh.');
            $dir = null;
        } else {
            abort_unless(is_dir($dir) && $this->lib->inside($dir, $base), 422, 'Thư mục không hợp lệ hoặc nằm ngoài thư viện ảnh.');
        }

        $q = Str::lower(trim((string) (is_scalar($request->query('q')) ? $request->query('q') : '')));
        $folders = [];
        $files = [];
        foreach ($dir === null ? [] : new \FilesystemIterator($dir, \FilesystemIterator::SKIP_DOTS) as $f) {
            $name = $f->getFilename();
            $real = $f->getRealPath();
            // Skip hidden entries, CKFinder thumbnails and symlinks that resolve outside the root.
            if (! $real || $name[0] === '.' || $name === '_thumbs' || ! $this->lib->inside($real, $base)) {
                continue;
            }
            if (is_dir($real)) {
                $folders[] = ['name' => $name, 'path' => ltrim($rel.'/'.$name, '/')];
            } elseif (isset(MediaLibrary::LISTED[$ext = Str::lower($f->getExtension())]) && ($q === '' || str_contains(Str::lower($name), $q))) {
                $files[] = ['name' => $name, 'real' => $real, 'ext' => $ext, 'size' => $f->getSize(), 'modified' => $f->getMTime()];
            }
        }
        usort($folders, fn ($a, $b) => strcasecmp($a['name'], $b['name']));
        usort($files, fn ($a, $b) => [$b['modified'], $a['name']] <=> [$a['modified'], $b['name']]);

        $perPage = max(1, min(100, (int) $request->query('per_page', 50)));
        $total = count($files);
        $last = max(1, (int) ceil($total / $perPage));
        $page = max(1, min($last, (int) $request->query('page', 1)));
        $disk = Storage::disk($this->lib->diskName());

        $data = array_map(function (array $f) use ($rel, $disk) {
            $path = ltrim($rel.'/'.$f['name'], '/');
            // getimagesize reads only the header, and only for the files on this page.
            $dim = $f['ext'] === 'svg' ? false : @getimagesize($f['real']);

            return [
                'name' => $f['name'],
                'path' => $path,
                'url' => $disk->url($this->lib->root().'/'.$path),
                'size' => $f['size'],
                'mime' => MediaLibrary::LISTED[$f['ext']],
                'modified_at' => gmdate('c', $f['modified']),
                'width' => $dim ? $dim[0] : null,
                'height' => $dim ? $dim[1] : null,
            ];
        }, array_slice($files, ($page - 1) * $perPage, $perPage));

        return [
            'folder' => $rel,
            'folders' => $folders,
            'data' => $data,
            'meta' => ['current_page' => $page, 'per_page' => $perPage, 'total' => $total, 'last_page' => $last],
        ];
    }

    public function store(Request $request)
    {
        $this->auth->can($request, 'media:write');

        $maxKb = max(1, (int) config('apexseo.media.max_kb', 5120));
        $data = $request->validate([
            'file' => ['required', 'file', "max:{$maxKb}"],
            'alt' => ['nullable', 'string', 'max:255'],
        ], [
            'file.required' => 'Vui lòng chọn một tệp ảnh.',
            'file.file' => 'Tệp tải lên không hợp lệ.',
            'file.max' => "Ảnh vượt quá dung lượng cho phép ({$maxKb} KB).",
            'alt.max' => 'Văn bản thay thế (alt) tối đa 255 ký tự.',
        ]);
        $rel = $this->lib->clean($request->input('folder'));

        $file = $request->file('file');
        $real = $file->getRealPath();
        // Never trust the client MIME or extension: sniff the bytes, and require a decodable raster image.
        $mime = $real ? (new \finfo(FILEINFO_MIME_TYPE))->file($real) : false;
        $info = $real ? @getimagesize($real) : false;
        if (! is_string($mime) || ! isset(self::TYPES[$mime]) || ! $info) {
            return response()->json([
                'message' => 'Chỉ chấp nhận ảnh JPEG, PNG, WebP hoặc GIF (không hỗ trợ SVG).',
                'errors' => ['file' => ['Định dạng ảnh không được hỗ trợ.']],
            ], 422);
        }

        $this->lib->ensureFolder($rel);
        $disk = Storage::disk($this->lib->diskName());
        $name = Str::lower(Str::random(40)).'.'.self::TYPES[$mime];
        abort_unless($disk->putFileAs(trim($this->lib->root().'/'.$rel, '/'), $file, $name), 500, 'Không lưu được tệp lên ổ đĩa của website.');
        $path = ltrim($rel.'/'.$name, '/');

        return response()->json([
            'url' => $disk->url($this->lib->root().'/'.$path),
            'path' => $path, // relative to the library root, same as the listing
            'width' => $info[0],
            'height' => $info[1],
            'mime' => $mime,
            'size' => $file->getSize(),
            'alt' => $data['alt'] ?? null,
        ], 201);
    }
}
