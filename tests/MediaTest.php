<?php

namespace Treconyl\ApexMasterSeo\Tests;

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
        Storage::fake('public');
        $r = $this->post('/api/seo/media', ['file' => $this->png(), 'alt' => 'x'], $this->bearer('ed@x.test'));
        $r->assertCreated()->assertJsonPath('mime', 'image/png')->assertJsonPath('width', 1);
        $this->assertMatchesRegularExpression('#^[a-z0-9]{40}\.png$#', $r->json('path'));
        $this->assertTrue(Storage::disk('public')->exists('images/'.$r->json('path')));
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

    private const PNG = 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mP8z8BQDwAEhQGAhKmMIQAAAABJRU5ErkJggg==';

    private function library(): void
    {
        Storage::fake('public');
        $d = Storage::disk('public');
        $png = base64_decode(self::PNG);
        foreach (['images/hero.png' => 200, 'images/logo-dark.png' => 300, 'images/blog/post.png' => 100, 'images/blog/2024/deep.png' => 50] as $p => $age) {
            $d->put($p, $png);
            touch($d->path($p), time() - $age);
        }
        $d->put('images/notes.txt', 'not an image');
        $d->put('secret/google-key.json', '{"private_key":"x"}');
        $d->put('images-evil/trap.png', $png); // shares the "images" prefix but is outside the root
    }

    private function list(string $query, string $who = 'ed@x.test')
    {
        return $this->getJson('/api/seo/media'.$query, $this->bearer($who));
    }

    public function test_lists_root_files_and_subfolders(): void
    {
        $this->library();
        $r = $this->list('')->assertOk();
        $this->assertSame(['hero.png', 'logo-dark.png'], array_column($r->json('data'), 'name')); // newest first, txt skipped
        $this->assertSame([['name' => 'blog', 'path' => 'blog']], $r->json('folders'));
        $r->assertJsonPath('data.0.path', 'hero.png')->assertJsonPath('data.0.mime', 'image/png')
            ->assertJsonPath('data.0.width', 1)->assertJsonPath('data.0.height', 1)
            ->assertJsonPath('meta.total', 2);
        $this->assertStringEndsWith('/images/hero.png', $r->json('data.0.url'));
    }

    public function test_lists_a_subfolder(): void
    {
        $this->library();
        $r = $this->list('?folder='.urlencode('blog/./'))->assertOk()->assertJsonPath('folder', 'blog');
        $this->assertSame(['blog/post.png'], array_column($r->json('data'), 'path'));
        $this->assertSame([['name' => '2024', 'path' => 'blog/2024']], $r->json('folders'));
    }

    public function test_paginates_and_filters_by_name(): void
    {
        $this->library();
        $p1 = $this->list('?per_page=1&page=1')->assertOk();
        $p2 = $this->list('?per_page=1&page=2')->assertOk();
        $this->assertSame('hero.png', $p1->json('data.0.name'));
        $this->assertSame('logo-dark.png', $p2->json('data.0.name'));
        $p1->assertJsonPath('meta.last_page', 2)->assertJsonPath('meta.total', 2);
        $this->list('?q=DARK')->assertOk()->assertJsonPath('meta.total', 1)->assertJsonPath('data.0.name', 'logo-dark.png');
        $this->list('?q=zzz')->assertOk()->assertJsonPath('data', []);
    }

    public function test_missing_root_lists_empty(): void
    {
        Storage::fake('public');
        $this->list('')->assertOk()->assertJsonPath('data', [])->assertJsonPath('folders', []);
        $this->list('?folder=nope')->assertStatus(422);
    }

    public function test_list_requires_media_read(): void
    {
        $this->library();
        $this->list('', 'wr@x.test')->assertForbidden();
        $u = TestUser::firstOrCreate(['email' => 'ed@x.test'], ['name' => 'e', 'password' => 'x']);
        $tok = $u->createToken('t', ['media:write'])->plainTextToken;
        $this->getJson('/api/seo/media', ['Authorization' => 'Bearer '.$tok])->assertForbidden();
    }

    public static function traversal(): array
    {
        return [
            'dotdot' => ['..'],
            'dotdot sibling' => ['../secret'],
            'nested dotdot' => ['blog/../../secret'],
            'prefix sibling' => ['../images-evil'],
            'dot-only segment' => ['...'],
            'absolute' => ['/etc'],
            'absolute secret' => ['/secret'],
            'backslash' => ['blog\\..\\..\\secret'],
            'backslash dotdot' => ['..\\secret'],
            'null byte' => ["blog\0../../secret"],
            'drive letter' => ['C:/Windows'],
            'drive letter bare' => ['C:'],
            'array' => [['..', 'secret']],
        ];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('traversal')]
    public function test_list_rejects_traversal(mixed $folder): void
    {
        $this->library();
        $r = $this->getJson('/api/seo/media?'.http_build_query(['folder' => $folder]), $this->bearer('ed@x.test'));
        $r->assertStatus(422);
        $this->assertStringNotContainsString('google-key', $r->getContent());
        $this->assertStringNotContainsString('trap.png', $r->getContent());
    }

    public function test_list_does_not_follow_symlinks_out_of_the_root(): void
    {
        $this->library();
        $d = Storage::disk('public');
        if (! @symlink($d->path('secret'), $d->path('images/leak'))) {
            $this->markTestSkipped('symlinks unavailable');
        }
        // The linked folder is hidden from the listing and refused when named directly.
        $this->assertSame([['name' => 'blog', 'path' => 'blog']], $this->list('')->assertOk()->json('folders'));
        $this->list('?folder=leak')->assertStatus(422);
        $this->post('/api/seo/media', ['file' => $this->png(), 'folder' => 'leak'], $this->bearer('ed@x.test'))->assertStatus(422);
        $this->assertSame(['secret/google-key.json'], $d->files('secret'));
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('traversal')]
    public function test_upload_rejects_traversal(mixed $folder): void
    {
        $this->library();
        $before = Storage::disk('public')->allFiles();
        $this->post('/api/seo/media', ['file' => $this->png(), 'folder' => $folder], $this->bearer('ed@x.test'))->assertStatus(422);
        $this->assertSame($before, Storage::disk('public')->allFiles());
    }

    public function test_upload_into_new_and_existing_subfolder(): void
    {
        $this->library();
        $r = $this->post('/api/seo/media', ['file' => $this->png(), 'folder' => 'blog/2025'], $this->bearer('ed@x.test'))->assertCreated();
        $this->assertMatchesRegularExpression('#^blog/2025/[a-z0-9]{40}\.png$#', $r->json('path'));
        $this->assertTrue(Storage::disk('public')->exists('images/'.$r->json('path')));
        $this->assertStringEndsWith('/images/'.$r->json('path'), $r->json('url'));
        $this->list('?folder=blog/2025')->assertJsonPath('data.0.path', $r->json('path'));
    }

    public function test_upload_without_folder_lands_in_root(): void
    {
        Storage::fake('public');
        $r = $this->post('/api/seo/media', ['file' => $this->png()], $this->bearer('ed@x.test'))->assertCreated();
        $this->assertMatchesRegularExpression('#^[a-z0-9]{40}\.png$#', $r->json('path'));
        $this->assertTrue(Storage::disk('public')->exists('images/'.$r->json('path')));
    }

    public function test_mcp_list_media_is_gated_and_works(): void
    {
        $this->library();
        $rpc = fn (string $who, array $body) => $this->postJson('/api/seo/mcp', $body + ['jsonrpc' => '2.0', 'id' => 1], $this->bearer($who));
        $names = fn ($r) => array_column($r->json('result.tools'), 'name');
        $this->assertContains('list_media', $names($rpc('ed@x.test', ['method' => 'tools/list'])));
        $this->assertNotContains('list_media', $names($rpc('wr@x.test', ['method' => 'tools/list'])));
        $this->assertNotContains('upload_media', $names($rpc('ed@x.test', ['method' => 'tools/list'])));

        $ok = $rpc('ed@x.test', ['method' => 'tools/call', 'params' => ['name' => 'list_media', 'arguments' => ['folder' => 'blog']]]);
        $this->assertSame('blog/post.png', $ok->json('result.structuredContent.data.0.path'));
        $bad = $rpc('ed@x.test', ['method' => 'tools/call', 'params' => ['name' => 'list_media', 'arguments' => ['folder' => '../secret']]]);
        $this->assertTrue($bad->json('result.isError'));
        $this->assertStringNotContainsString('google-key', $bad->getContent());
        $this->assertNotNull($rpc('wr@x.test', ['method' => 'tools/call', 'params' => ['name' => 'list_media', 'arguments' => []]])->json('error'));
    }

    public static function nastyFolders(): array
    {
        return [
            'double-encoded dotdot' => ['%2e%2e/secret'],
            'double-encoded slash' => ['..%2fsecret'],
            'hidden folder' => ['.hidden'],
            'hidden nested' => ['blog/.git'],
            'trailing space dotdot' => ['.. /secret'],
            'dot space dot' => ['. ./secret'],
            'dotdot trailing dot' => ['.../secret'],
            'question mark' => ['a?b'],
            'hash' => ['a#b'],
            'too long' => [str_repeat('a/', 200)],
        ];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('nastyFolders')]
    public function test_upload_rejects_nasty_folder(string $folder): void
    {
        $this->library();
        $before = Storage::disk('public')->allDirectories();
        $r = $this->post('/api/seo/media', ['file' => $this->png(), 'folder' => $folder], $this->bearer('ed@x.test'))->assertStatus(422);
        $this->assertSame($before, Storage::disk('public')->allDirectories());
        $this->assertStringNotContainsString(Storage::disk('public')->path(''), $r->getContent());
        $this->getJson('/api/seo/media?'.http_build_query(['folder' => $folder]), $this->bearer('ed@x.test'))->assertStatus(422);
    }

    public function test_unicode_lookalikes_stay_inside_the_root(): void
    {
        $this->library();
        $d = Storage::disk('public');
        foreach (["\u{FF0E}\u{FF0E}/secret", "..\u{FF0F}secret", "\u{2024}\u{2024}/secret"] as $folder) {
            $this->getJson('/api/seo/media?'.http_build_query(['folder' => $folder]), $this->bearer('ed@x.test'))->assertStatus(422);
            $r = $this->post('/api/seo/media', ['file' => $this->png(), 'folder' => $folder], $this->bearer('ed@x.test'));
            if ($r->status() === 201) { // a literal unicode folder name is fine as long as it lands under images/
                $this->assertTrue($d->exists('images/'.$r->json('path')));
            }
        }
        $this->assertSame(['secret/google-key.json'], $d->allFiles('secret'));
        $this->assertSame(['images-evil/trap.png'], $d->allFiles('images-evil'));
    }

    public function test_symlinked_root_is_contained(): void
    {
        $this->library();
        $d = Storage::disk('public');
        $d->makeDirectory('real-lib');
        $d->put('real-lib/a.png', base64_decode(self::PNG));
        $d->deleteDirectory('images');
        if (! @symlink($d->path('real-lib'), $d->path('images')) || ! @symlink($d->path('secret'), $d->path('real-lib/leak'))) {
            $this->markTestSkipped('symlinks unavailable');
        }
        $r = $this->list('')->assertOk();
        $this->assertSame(['a.png'], array_column($r->json('data'), 'name'));
        $this->assertSame([], $r->json('folders')); // the inner link to secret/ is hidden
        $this->list('?folder=leak')->assertStatus(422);
        $this->list('?folder=..')->assertStatus(422);
        $this->post('/api/seo/media', ['file' => $this->png(), 'folder' => 'leak'], $this->bearer('ed@x.test'))->assertStatus(422);
        $this->assertSame(['secret/google-key.json'], $d->allFiles('secret'));
    }

    public function test_query_params_are_clamped_and_never_leak_paths(): void
    {
        $this->library();
        $root = Storage::disk('public')->path('');
        foreach (['?per_page=100000', '?per_page=-5&page=-9', '?page=99999', '?page[]=1&per_page[]=2', '?q[]=x', '?q='.urlencode('../secret')] as $qs) {
            $r = $this->list($qs)->assertOk();
            $this->assertLessThanOrEqual(100, $r->json('meta.per_page'));
            $this->assertGreaterThanOrEqual(1, $r->json('meta.per_page'));
            $this->assertGreaterThanOrEqual(1, $r->json('meta.current_page'));
            $this->assertStringNotContainsString($root, $r->getContent());
            $this->assertStringNotContainsString('google-key', $r->getContent());
        }
    }

    public function test_mcp_list_media_needs_media_read_on_the_token(): void
    {
        $this->library();
        $u = TestUser::firstOrCreate(['email' => 'ed@x.test'], ['name' => 'e', 'password' => 'x']);
        $h = ['Authorization' => 'Bearer '.$u->createToken('t', ['posts:read', 'media:write'])->plainTextToken, 'Accept' => 'application/json'];
        $list = $this->postJson('/api/seo/mcp', ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/list'], $h);
        $this->assertNotContains('list_media', array_column($list->json('result.tools') ?? [], 'name'));
        $call = $this->postJson('/api/seo/mcp', ['jsonrpc' => '2.0', 'id' => 2, 'method' => 'tools/call', 'params' => ['name' => 'list_media', 'arguments' => []]], $h);
        $this->assertNotNull($call->json('error'));
        $this->assertNull($call->json('result'));
        $this->assertStringNotContainsString('hero.png', $call->getContent());
    }
}
