<?php

namespace Treconyl\ApexMasterSeo\Http\Controllers;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use Illuminate\Support\Str;
use Treconyl\ApexMasterSeo\Support\Authorizer;
use Treconyl\ApexMasterSeo\Support\MediaLibrary;
use Treconyl\ApexMasterSeo\Support\MediaUsage;

/**
 * File-manager writes on the image library: new folder, rename, move, copy, delete. All inside `media.path` (MediaLibrary guards),
 * names re-made as slugs like the owner's admin does, and an image that posts/products still use is refused with 409 unless `force`.
 */
class MediaManageController extends Controller
{
    private const BULK_MAX = 50;

    public function __construct(private readonly Authorizer $auth, private readonly MediaLibrary $lib, private readonly MediaUsage $usage) {}

    public function folder(Request $request): JsonResponse
    {
        $this->auth->can($request, 'media:write');
        $name = $this->slug($this->text($request, 'name'), 100);
        [$parent, $dir] = $this->lib->destination($request->input('folder'));
        abort_if(file_exists($dir.DIRECTORY_SEPARATOR.$name), 422, 'Đã có thư mục hoặc ảnh tên này ở đây. Hãy chọn tên khác.');
        abort_unless(@mkdir($dir.DIRECTORY_SEPARATOR.$name, 0755), 500, 'Không tạo được thư mục trên ổ đĩa của website.');

        return response()->json($this->dto(ltrim($parent.'/'.$name, '/'), true), 201);
    }

    public function rename(Request $request): JsonResponse
    {
        $this->auth->can($request, 'media:write');
        $text = $this->text($request, 'name');
        [$rel, $real, $isDir] = $this->lib->entry($request->input('path'));
        // A file keeps its own extension: renaming can never turn an image into another type.
        $name = $isDir ? $this->slug($text, 100) : $this->slug(preg_replace('/\.[A-Za-z0-9]{1,5}$/', '', $text) ?? $text, 120).'.'.strtolower(pathinfo($real, PATHINFO_EXTENSION));
        $dir = dirname($real);
        $newRel = ltrim(dirname($rel) === '.' ? $name : dirname($rel).'/'.$name, '/');
        if ($name !== basename($real)) {
            // Exact-name scan: on a case-insensitive disk "Logo.png" -> "logo.png" must not count as taken by itself.
            $taken = in_array($name, scandir($dir) ?: [], true) || (file_exists($dir.DIRECTORY_SEPARATOR.$name) && strcasecmp($name, basename($real)) !== 0);
            abort_if($taken, 422, 'Đã có ảnh hoặc thư mục tên này ở đây. Hãy chọn tên khác.');
            if ($busy = $this->usedResponse($request, [[$rel, $isDir]])) {
                return $busy;
            }
            abort_unless(@rename($real, $dir.DIRECTORY_SEPARATOR.$name), 500, 'Không đổi được tên trên ổ đĩa của website.');
        }

        return response()->json($this->dto($newRel, $isDir));
    }

    public function move(Request $request): JsonResponse
    {
        $this->auth->can($request, 'media:write');
        $items = $this->files($request);
        [, $dest] = $this->lib->destination($request->input('to'));
        $todo = array_values(array_filter($items, fn ($i) => dirname($i[1]) !== $dest)); // already there: nothing to do
        if ($busy = $this->usedResponse($request, array_map(fn ($i) => [$i[0], false], $todo))) {
            return $busy;
        }
        $moved = [];
        foreach ($todo as [, $real]) {
            $name = $this->lib->unique($dest, basename($real));
            abort_unless(@rename($real, $dest.DIRECTORY_SEPARATOR.$name), 500, 'Không di chuyển được ảnh trên ổ đĩa của website.');
            $moved[] = $this->dto($this->relOf($dest, $name), false);
        }

        return response()->json(['moved' => $moved]);
    }

    public function copy(Request $request): JsonResponse
    {
        $this->auth->can($request, 'media:write');
        $items = $this->files($request);
        [, $dest] = $this->lib->destination($request->input('to'));
        $copied = [];
        foreach ($items as [, $real]) {
            $name = $this->lib->unique($dest, basename($real));
            abort_unless(@copy($real, $dest.DIRECTORY_SEPARATOR.$name), 500, 'Không sao chép được ảnh trên ổ đĩa của website.');
            $copied[] = $this->dto($this->relOf($dest, $name), false);
        }

        return response()->json(['copied' => $copied], 201);
    }

    public function destroy(Request $request): JsonResponse
    {
        $this->auth->can($request, 'media:write');
        $items = $this->items($request);
        foreach ($items as [$rel, $real, $isDir]) {
            abort_if($isDir && array_diff(scandir($real) ?: [], ['.', '..']) !== [], 422, 'Thư mục “'.basename($rel).'” chưa trống. Hãy xoá hoặc chuyển hết ảnh bên trong trước.');
        }
        // An empty folder holds no image, so only files can be "in use".
        if ($busy = $this->usedResponse($request, array_map(fn ($i) => [$i[0], false], array_filter($items, fn ($i) => ! $i[2])))) {
            return $busy;
        }
        $deleted = [];
        foreach ($items as [$rel, $real, $isDir]) {
            abort_unless($isDir ? @rmdir($real) : @unlink($real), 500, 'Không xoá được trên ổ đĩa của website.');
            $deleted[] = $rel;
        }

        return response()->json(['deleted' => $deleted]);
    }

    /** @return list<array{0: string, 1: string, 2: bool}> the `paths` of a bulk request, each an existing entry, no repeats */
    private function items(Request $request): array
    {
        $raw = $request->input('paths');
        abort_unless(is_array($raw) && $raw !== [] && count($raw) <= self::BULK_MAX, 422, 'Chưa chọn ảnh nào, hoặc chọn quá '.self::BULK_MAX.' mục một lần.');
        $out = [];
        foreach ($raw as $p) {
            $e = $this->lib->entry($p);
            $out[$e[0]] = $e;
        }

        return array_values($out);
    }

    /** Like items(), but only image files (move and copy leave folders alone). */
    private function files(Request $request): array
    {
        $items = $this->items($request);
        abort_if(array_filter($items, fn ($i) => $i[2]) !== [], 422, 'Chỉ di chuyển hoặc sao chép được ảnh, không áp dụng cho thư mục.');

        return $items;
    }

    /**
     * 409 listing the entries still used by content, or null when none is (or the caller sent `force`).
     *
     * @param  list<array{0: string, 1: bool}>  $entries  relative path, is folder
     */
    private function usedResponse(Request $request, array $entries): ?JsonResponse
    {
        if ($request->boolean('force')) {
            return null;
        }
        $used = [];
        foreach ($entries as [$rel, $isDir]) {
            $u = $this->usage->find($rel, $isDir);
            if ($u['items'] !== []) {
                $used[] = ['path' => $rel, 'name' => basename($rel), 'used_by' => $u['items'], 'more' => $u['more']];
            }
        }
        if ($used === []) {
            return null;
        }

        return response()->json([
            'message' => count($used).' ảnh đang được dùng trong bài viết, sản phẩm hoặc trang của website.',
            'used' => $used,
        ], 409);
    }

    private function text(Request $request, string $key): string
    {
        $v = $request->input($key);
        abort_unless(is_string($v) && trim($v) !== '' && strlen($v) <= 255, 422, 'Hãy nhập tên (tối đa 255 ký tự).');

        return $v;
    }

    /** A URL-friendly name ("Sản phẩm mới" -> "san-pham-moi"); a name with no letters or digits is refused. */
    private function slug(string $raw, int $max): string
    {
        $name = Str::limit(Str::slug(str_replace('.', ' ', $raw)), $max, '');
        abort_if($name === '', 422, 'Tên không hợp lệ. Hãy dùng chữ hoặc số.');

        return $name;
    }

    private function relOf(string $dir, string $name): string
    {
        return ltrim(str_replace(DIRECTORY_SEPARATOR, '/', substr($dir, strlen((string) $this->lib->base()))).'/'.$name, '/');
    }

    private function dto(string $rel, bool $isDir): array
    {
        return ['name' => basename($rel), 'path' => $rel, 'kind' => $isDir ? 'folder' : 'file'] + ($isDir ? [] : ['url' => $this->lib->url($rel)]);
    }
}
