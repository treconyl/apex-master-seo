<?php

namespace Treconyl\ApexMasterSeo\Support;

use Illuminate\Support\Facades\Storage;

/**
 * The shared image library folder (`media.path` on `media.disk`) and every guard that keeps a caller-supplied path inside it.
 * The sibling private disk folders hold secrets and are never reachable.
 */
class MediaLibrary
{
    // Extensions the library lists and operates on. SVG is listed (read, rename, move, delete) but never accepted by upload.
    public const LISTED = ['jpg' => 'image/jpeg', 'jpeg' => 'image/jpeg', 'png' => 'image/png', 'webp' => 'image/webp', 'gif' => 'image/gif', 'avif' => 'image/avif', 'svg' => 'image/svg+xml'];

    public function diskName(): string
    {
        return (string) config('apexseo.media.disk', 'public');
    }

    public function root(): string
    {
        return trim((string) config('apexseo.media.path', 'images'), '/\\');
    }

    /** Real path of the library root, or null when it does not exist yet. */
    public function base(): ?string
    {
        $real = realpath(Storage::disk($this->diskName())->path($this->root()));

        return $real === false ? null : $real;
    }

    public function inside(string $real, string $base): bool
    {
        return $real === $base || str_starts_with($real, $base.DIRECTORY_SEPARATOR);
    }

    public function url(string $rel): string
    {
        return Storage::disk($this->diskName())->url($this->root().'/'.$rel);
    }

    /** Normalise a caller-supplied relative folder; reject anything that could leave the root. */
    public function clean(mixed $raw): string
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
    public function ensureFolder(string $rel): void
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

    /**
     * An existing file or folder of the library, never the root itself: [relative path, real path, is_dir].
     * Symlinks anywhere on the way are refused (the resolved path must equal the written one), and only listed image types are touched.
     *
     * @return array{0: string, 1: string, 2: bool}
     */
    public function entry(mixed $raw, ?string $type = null): array
    {
        $rel = $this->clean($raw);
        abort_if($rel === '' || in_array('_thumbs', explode('/', $rel), true), 422, 'Đường dẫn không hợp lệ.');
        $base = $this->base();
        $real = $base === null ? false : realpath($base.DIRECTORY_SEPARATOR.str_replace('/', DIRECTORY_SEPARATOR, $rel));
        abort_if($real === false, 422, 'Không tìm thấy ảnh hoặc thư mục trong kho ảnh.');
        // Equal to the written path = inside the root (clean() bans '..') and no symlink on the way.
        abort_unless($real === $base.DIRECTORY_SEPARATOR.str_replace('/', DIRECTORY_SEPARATOR, $rel), 422, 'Đường dẫn nằm ngoài kho ảnh.');
        $dir = is_dir($real);
        abort_if($type === 'dir' && ! $dir, 422, 'Đường dẫn này không phải thư mục.');
        abort_if(! $dir && ! isset(self::LISTED[strtolower(pathinfo($real, PATHINFO_EXTENSION))]), 422, 'Chỉ thao tác được với tệp ảnh.');

        return [$rel, $real, $dir];
    }

    /** An existing folder to put things in; '' is the library root (created when missing). Returns [relative path, real path]. */
    public function destination(mixed $raw): array
    {
        $rel = $this->clean($raw);
        if ($rel === '') {
            $this->ensureFolder('');

            return ['', (string) $this->base()];
        }
        [$rel, $real] = $this->entry($rel, 'dir');

        return [$rel, $real];
    }

    /** $name in $dir, or name-1, name-2, ... when taken. */
    public function unique(string $dir, string $name): string
    {
        $ext = pathinfo($name, PATHINFO_EXTENSION);
        $stem = $ext === '' ? $name : substr($name, 0, -strlen($ext) - 1);
        $candidate = $name;
        for ($i = 1; file_exists($dir.DIRECTORY_SEPARATOR.$candidate); $i++) {
            $candidate = $stem.'-'.$i.($ext === '' ? '' : '.'.$ext);
        }

        return $candidate;
    }
}
