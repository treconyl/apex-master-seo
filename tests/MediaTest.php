<?php

namespace ApexSeo\Connector\Tests;

use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;

class MediaTest extends TestCase
{
    private function png(int $kb = 0): UploadedFile
    {
        $bin = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mP8z8BQDwAEhQGAhKmMIQAAAABJRU5ErkJggg==');
        $f = tempnam(sys_get_temp_dir(), 'img');
        file_put_contents($f, $bin.str_repeat("\0", $kb * 1024)); // trailing bytes keep it a valid PNG

        return new UploadedFile($f, 'a.png', 'image/png', null, true);
    }

    public function test_editor_uploads_valid_png(): void
    {
        $r = $this->post('/api/seo/media', ['file' => $this->png(), 'alt' => 'x'], $this->bearer('ed@x.test'));
        $r->assertCreated()->assertJsonPath('mime', 'image/png')->assertJsonPath('width', 1);
        $this->assertMatchesRegularExpression('#^apexseo/\d{4}/\d{2}/[a-z0-9]{40}\.png$#', $r->json('path'));
        $this->assertTrue(Storage::disk('public')->exists($r->json('path')));
    }

    public function test_rejects_svg_even_with_png_name(): void
    {
        $f = tempnam(sys_get_temp_dir(), 'svg');
        file_put_contents($f, '<svg xmlns="http://www.w3.org/2000/svg"><script>alert(1)</script></svg>');
        $file = new UploadedFile($f, 'a.png', 'image/png', null, true);
        $this->post('/api/seo/media', ['file' => $file], $this->bearer('ed@x.test'))->assertStatus(422);
    }

    public function test_rejects_oversize(): void
    {
        config(['apexseo.media.max_kb' => 1]);
        $this->post('/api/seo/media', ['file' => $this->png(5)], $this->bearer('ed@x.test'))->assertStatus(422);
    }

    public function test_writer_forbidden(): void
    {
        $this->post('/api/seo/media', ['file' => $this->png()], $this->bearer('wr@x.test'))->assertForbidden();
    }
}
