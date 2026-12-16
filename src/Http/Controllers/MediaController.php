<?php

namespace Treconyl\ApexMasterSeo\Http\Controllers;

use Treconyl\ApexMasterSeo\Support\Authorizer;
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

    // Extensions the library listing shows (read only, so SVG/AVIF are fine here).
    private const LISTED = ['jpg' => 'image/jpeg', 'jpeg' => 'image/jpeg', 'png' => 'image/png', 'webp' => 'image/webp', 'gif' => 'image/gif', 'avif' => 'image/avif', 'svg' => 'image/svg+xml'];

    public function __construct(private readonly Authorizer $auth) {}

    public function index(Request $request): array
    {
        $this->auth->can($request, 'media:read');

        $rel = $this->cleanFolder($request->query('folder'));
        $base = $this->base();
        $dir = $base === null ? null : realpath($base.'/'.$rel);
        if ($dir === null || $dir === false) {
            // A library root that does not exist yet is simply empty; a missing subfolder is a caller error.
            abort_if($rel !== '', 422, 'Thư mục không tồn tại trong thư viện ảnh.');
            $dir = null;
        } else {
            abort_unless(is_dir($dir) && $this->inside($dir, $base), 422, 'Thư mục không hợp lệ hoặc nằm ngoài thư viện ảnh.');
        }

        $q = Str::lower(trim((string) (is_scalar($request->query('q')) ? $request->query('q') : '')));
        $folders = [];
        $files = [];
        foreach ($dir === null ? [] : new \FilesystemIterator($dir, \FilesystemIterator::SKIP_DOTS) as $f) {
            $name = $f->getFilename();
            $real = $f->getRealPath();
            // Skip hidden entries, CKFinder thumbnails and symlinks that resolve outside the root.
            if (! $real || $name[0] === '.' || $name === '_thumbs' || ! $this->inside($real, $base)) {
                continue;
            }
            if (is_dir($real)) {
                $folders[] = ['name' => $name, 'path' => ltrim($rel.'/'.$name, '/')];
            } elseif (isset(self::LISTED[$ext = Str::lower($f->getExtension())]) && ($q === '' || str_contains(Str::lower($name), $q))) {
                $files[] = ['name' => $name, 'real' => $real, 'ext' => $ext, 'size' => $f->getSize(), 'modified' => $f->getMTime()];
            }
        }
        usort($folders, fn ($a, $b) => strcasecmp($a['name'], $b['name']));
        usort($files, fn ($a, $b) => [$b['modified'], $a['name']] <=> [$a['modified'], $b['name']]);

        $perPage = max(1, min(100, (int) $request->query('per_page', 50)));
        $total = count($files);
        $last = max(1, (int) ceil($total / $perPage));
        $page = max(1, min($last, (int) $request->query('page', 1)));
        $disk = Storage::disk($this->diskName());

        $data = array_map(function (array $f) use ($rel, $disk) {
            $path = ltrim($rel.'/'.$f['name'], '/');
            // getimagesize reads only the header, and only for the files on this page.
            $dim = $f['ext'] === 'svg' ? false : @getimagesize($f['real']);

            return [
                'name' => $f['name'],
                'path' => $path,
                'url' => $disk->url($this->root().'/'.$path),
                'size' => $f['size'],
                'mime' => self::LISTED[$f['ext']],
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
        $rel = $this->cleanFolder($request->input('folder'));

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

        $this->ensureFolder($rel);
        $disk = Storage::disk($this->diskName());
        $name = Str::lower(Str::random(40)).'.'.self::TYPES[$mime];
        abort_unless($disk->putFileAs(trim($this->root().'/'.$rel, '/'), $file, $name), 500, 'Không lưu được tệp lên ổ đĩa của website.');
        $path = ltrim($rel.'/'.$name, '/');

        return response()->json([
            'url' => $disk->url($this->root().'/'.$path),
            'path' => $path, // relative to the library root, same as the listing
            'width' => $info[0],
            'height' => $info[1],
            'mime' => $mime,
            'size' => $file->getSize(),
            'alt' => $data['alt'] ?? null,
        ], 201);
    }

    private function diskName(): string
    {
        return (string) config('apexseo.media.disk', 'public');
    }

    private function root(): string
    {
        return trim((string) config('apexseo.media.path', 'images'), '/\\');
    }

    /** Real path of the library root, or null when it does not exist yet. */
    private function base(): ?string
    {
        $real = realpath(Storage::disk($this->diskName())->path($this->root()));

        return $real === false ? null : $real;
    }

    private function inside(string $real, string $base): bool
    {
        return $real === $base || str_starts_with($real, $base.DIRECTORY_SEPARATOR);
    }

    /** Normalise a caller-supplied relative folder; reject anything that could leave the root. */
    private function cleanFolder(mixed $raw): string
    {
        if ($raw === null || $raw === '') {
            return '';
        }
        $segments = is_string($raw) ? explode('/', $raw) : [];
        // Reject arrays, over-long paths, control chars/NUL, backslashes, drive letters (':'), URL-breaking chars ('%' decodes to '..' in the
        // returned URL, '?', '#'), absolute paths, hidden/dot segments ('.git', '..', '...') and dot/space-only segments ('. .').
        $bad = ! is_string($raw) || strlen($raw) > 255 || preg_match('#[\x00-\x1f\\\\:%?\#]#', $raw) || str_starts_with($raw, '/')
            || array_filter($segments, fn ($s) => $s !== '.' && (str_starts_with($s, '.') || ($s !== '' && trim($s, " .\t") === '')));
        abort_if($bad, 422, 'Đường dẫn thư mục không hợp lệ.');

        return implode('/', array_filter($segments, fn ($s) => $s !== '' && $s !== '.'));
    }

    /** Create the folder one segment at a time, re-checking the resolved path (symlinks) after each step. */
    private function ensureFolder(string $rel): void
    {
        Storage::disk($this->diskName())->makeDirectory($this->root());
        $base = $this->base();
        abort_unless($base !== null, 500, 'Không tạo được thư viện ảnh trên website.');
        $cur = $base;
        foreach ($rel === '' ? [] : explode('/', $rel) as $seg) {
            $next = $cur.DIRECTORY_SEPARATOR.$seg;
            if (! file_exists($next)) {
                @mkdir($next, 0755);
            }
            $real = realpath($next);
            abort_unless($real !== false && is_dir($real) && $this->inside($real, $base), 422, 'Thư mục nằm ngoài thư viện ảnh.');
            $cur = $real;
        }
    }
}
