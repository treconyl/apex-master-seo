<?php

namespace ApexSeo\Connector\Http\Controllers;

use ApexSeo\Connector\Support\Authorizer;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

class MediaController extends Controller
{
    // SVG is deliberately absent (script carrier). REST-only: MCP JSON-RPC cannot carry multipart files.
    private const TYPES = ['image/jpeg' => 'jpg', 'image/png' => 'png', 'image/webp' => 'webp', 'image/gif' => 'gif'];

    public function __construct(private readonly Authorizer $auth) {}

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

        $disk = (string) config('apexseo.media.disk', 'public');
        $dir = trim((string) config('apexseo.media.path', 'apexseo'), '/').'/'.date('Y').'/'.date('m');
        $path = Storage::disk($disk)->putFileAs($dir, $file, Str::lower(Str::random(40)).'.'.self::TYPES[$mime]);
        abort_unless($path, 500, 'Không lưu được tệp lên ổ đĩa của website.');

        return response()->json([
            'url' => Storage::disk($disk)->url($path),
            'path' => $path,
            'width' => $info[0],
            'height' => $info[1],
            'mime' => $mime,
            'size' => $file->getSize(),
            'alt' => $data['alt'] ?? null,
        ], 201);
    }
}
