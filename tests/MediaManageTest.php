<?php

namespace Treconyl\ApexMasterSeo\Tests;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;

class MediaProduct extends Model
{
    protected $table = 'media_products';
    protected $guarded = [];
    protected $casts = ['multiple_image' => 'array'];
}

class MediaManageTest extends TestCase
{
    private const PNG = 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mP8z8BQDwAEhQGAhKmMIQAAAABJRU5ErkJggg==';

    protected function setUp(): void
    {
        parent::setUp();
        config(['apexseo.content' => ['product' => ['model' => MediaProduct::class, 'columns' => ['title' => 'name']]]]);
        Schema::create('media_products', function ($t) {
            $t->id();
            $t->string('name');
            $t->string('image')->nullable();
            $t->longText('content')->nullable();
            $t->json('multiple_image')->nullable();
            $t->softDeletes();
            $t->timestamps();
        });
        Storage::fake('public');
        $d = Storage::disk('public');
        $png = base64_decode(self::PNG);
        foreach (['images/hero.png', 'images/logo.png', 'images/blog/post.png', 'images/blog/2024/deep.png', 'images/blog/2024/deep-2.png', 'images/empty-keep/x.png'] as $p) {
            $d->put($p, $png);
        }
        $d->delete('images/empty-keep/x.png');
        $d->makeDirectory('images/archive');
        $d->put('images/notes.txt', 'not an image');
        $d->put('secret/google-key.json', '{"private_key":"x"}');
    }

    private function api(string $method, string $uri, array $body = [], string $who = 'ed@x.test')
    {
        return $this->json($method, '/api/seo/media'.$uri, $body, $this->bearer($who));
    }

    private function files(): array
    {
        return Storage::disk('public')->allFiles();
    }

    private function dirs(): array
    {
        return Storage::disk('public')->allDirectories();
    }

    private function addPost(string $content = '', ?string $image = null, string $title = 'Bài A'): void
    {
        DB::table('posts')->insert(['title' => $title, 'slug' => str()->slug($title).rand(), 'content' => $content, 'image' => $image]);
    }

    public function test_creates_a_folder_with_a_clean_name(): void
    {
        $r = $this->api('POST', '/folders', ['name' => 'Sản phẩm mới'])->assertCreated();
        $r->assertJsonPath('path', 'san-pham-moi')->assertJsonPath('kind', 'folder');
        $this->assertTrue(is_dir(Storage::disk('public')->path('images/san-pham-moi')));
        $this->api('POST', '/folders', ['name' => 'con', 'folder' => 'san-pham-moi'])->assertCreated()->assertJsonPath('path', 'san-pham-moi/con');
        $this->api('POST', '/folders', ['name' => 'Sản phẩm mới'])->assertStatus(422); // exists
        foreach ([[], ['name' => ''], ['name' => '...'], ['name' => '../..'], ['name' => ['a']], ['name' => str_repeat('a', 300)]] as $bad) {
            $this->api('POST', '/folders', $bad)->assertStatus(422);
        }
        $this->api('POST', '/folders', ['name' => '../../evil'])->assertCreated()->assertJsonPath('path', 'evil'); // the name is a slug, never a path
        $this->assertFalse(is_dir(Storage::disk('public')->path('evil')));
    }

    public function test_creates_the_folder_even_when_the_library_root_is_missing(): void
    {
        Storage::disk('public')->deleteDirectory('images');
        $this->api('POST', '/folders', ['name' => 'first'])->assertCreated();
        $this->assertTrue(is_dir(Storage::disk('public')->path('images/first')));
    }

    public function test_needs_media_write_and_throttles(): void
    {
        $before = $this->files();
        foreach ([['POST', '/folders', ['name' => 'x']], ['PATCH', '', ['path' => 'hero.png', 'name' => 'y']], ['POST', '/move', ['paths' => ['hero.png'], 'to' => 'blog']],
            ['POST', '/copy', ['paths' => ['hero.png'], 'to' => 'blog']], ['POST', '/delete', ['paths' => ['hero.png']]]] as [$m, $u, $b]) {
            $this->api($m, $u, $b, 'wr@x.test')->assertForbidden();
            $u2 = TestUser::firstOrCreate(['email' => 'ed@x.test'], ['name' => 'e', 'password' => 'x']);
            $this->app['auth']->forgetGuards();
            $h = ['Authorization' => 'Bearer '.$u2->createToken('t', ['media:read'])->plainTextToken, 'Accept' => 'application/json'];
            $this->json($m, '/api/seo/media'.$u, $b, $h)->assertForbidden(); // reading is not enough
        }
        $this->assertSame($before, $this->files());
        $h = $this->bearer('ed@x.test');
        $last = null;
        for ($i = 0; $i < 31; $i++) {
            $last = $this->json('POST', '/api/seo/media/folders', ['name' => ''], $h)->status();
        }
        $this->assertSame(429, $last);
    }

    public function test_renames_a_file_keeping_its_extension(): void
    {
        $r = $this->api('PATCH', '', ['path' => 'blog/post.png', 'name' => 'Ảnh Đẹp.JPG'])->assertOk();
        $r->assertJsonPath('path', 'blog/anh-dep.png')->assertJsonPath('name', 'anh-dep.png')->assertJsonPath('kind', 'file');
        $this->assertStringEndsWith('/images/blog/anh-dep.png', $r->json('url'));
        $this->assertTrue(Storage::disk('public')->exists('images/blog/anh-dep.png'));
        $this->assertFalse(Storage::disk('public')->exists('images/blog/post.png'));
        $this->api('PATCH', '', ['path' => 'logo.png', 'name' => 'hero'])->assertStatus(422); // taken
        $this->api('PATCH', '', ['path' => 'logo.png', 'name' => '../../x'])->assertOk()->assertJsonPath('path', 'x.png');
        foreach (['', '...', '/', '!!!'] as $bad) {
            $this->api('PATCH', '', ['path' => 'hero.png', 'name' => $bad])->assertStatus(422);
        }
        $this->assertTrue(Storage::disk('public')->exists('images/hero.png'));
    }

    public function test_renames_a_folder(): void
    {
        $this->api('PATCH', '', ['path' => 'blog/2024', 'name' => 'Năm 2025'])->assertOk()->assertJsonPath('path', 'blog/nam-2025')->assertJsonPath('kind', 'folder');
        $this->assertTrue(Storage::disk('public')->exists('images/blog/nam-2025/deep.png'));
    }

    public function test_moves_many_files_and_never_overwrites(): void
    {
        Storage::disk('public')->put('images/blog/hero.png', 'other'); // same name already in the target
        $r = $this->api('POST', '/move', ['paths' => ['hero.png', 'logo.png'], 'to' => 'blog'])->assertOk();
        $this->assertSame(['blog/hero-1.png', 'blog/logo.png'], array_column($r->json('moved'), 'path'));
        $d = Storage::disk('public');
        $this->assertSame('other', $d->get('images/blog/hero.png'));
        $this->assertTrue($d->exists('images/blog/hero-1.png') && ! $d->exists('images/hero.png') && ! $d->exists('images/logo.png'));
        $this->api('POST', '/move', ['paths' => ['blog/logo.png'], 'to' => ''])->assertOk()->assertJsonPath('moved.0.path', 'logo.png');
        $this->api('POST', '/move', ['paths' => ['logo.png'], 'to' => ''])->assertOk()->assertJsonPath('moved', []); // already there
    }

    public function test_move_and_copy_refuse_folders_and_missing_targets(): void
    {
        $before = $this->files();
        $this->api('POST', '/move', ['paths' => ['blog'], 'to' => 'archive'])->assertStatus(422);
        $this->api('POST', '/copy', ['paths' => ['blog'], 'to' => 'archive'])->assertStatus(422);
        $this->api('POST', '/move', ['paths' => ['hero.png'], 'to' => 'nope'])->assertStatus(422);
        $this->api('POST', '/move', ['paths' => ['hero.png'], 'to' => 'logo.png'])->assertStatus(422); // a file is not a folder
        $this->assertSame($before, $this->files());
    }

    public function test_copies_files_and_keeps_the_originals(): void
    {
        $r = $this->api('POST', '/copy', ['paths' => ['hero.png', 'logo.png'], 'to' => 'archive'])->assertCreated();
        $this->assertSame(['archive/hero.png', 'archive/logo.png'], array_column($r->json('copied'), 'path'));
        $this->api('POST', '/copy', ['paths' => ['hero.png'], 'to' => ''])->assertCreated()->assertJsonPath('copied.0.path', 'hero-1.png');
        $d = Storage::disk('public');
        $this->assertTrue($d->exists('images/hero.png') && $d->exists('images/archive/hero.png') && $d->exists('images/hero-1.png'));
    }

    public function test_deletes_files_and_empty_folders_only(): void
    {
        $d = Storage::disk('public');
        $this->api('POST', '/delete', ['paths' => ['hero.png', 'archive']])->assertOk()->assertJsonPath('deleted', ['hero.png', 'archive']);
        $this->assertFalse($d->exists('images/hero.png'));
        $this->assertFalse(is_dir($d->path('images/archive')));
        $before = $this->files();
        $this->api('POST', '/delete', ['paths' => ['logo.png', 'blog']])->assertStatus(422); // blog is not empty: nothing is deleted
        $this->assertSame($before, $this->files());
        $this->api('POST', '/delete', ['paths' => ['nope.png']])->assertStatus(422);
    }

    public function test_bulk_input_is_validated_before_anything_is_touched(): void
    {
        $before = $this->files();
        $beforeDirs = $this->dirs();
        foreach ([[], ['paths' => []], ['paths' => 'hero.png'], ['paths' => ['hero.png', '../secret/google-key.json']], ['paths' => ['hero.png', '']],
            ['paths' => array_map(fn ($i) => "a$i.png", range(1, 51))]] as $body) {
            $this->api('POST', '/delete', $body)->assertStatus(422);
            $this->api('POST', '/move', $body + ['to' => 'blog'])->assertStatus(422);
        }
        $this->assertSame($before, $this->files());
        $this->assertSame($beforeDirs, $this->dirs());
    }

    public function test_the_library_root_notes_and_thumbs_are_untouchable(): void
    {
        Storage::disk('public')->put('images/_thumbs/hero.png', 'x');
        $before = $this->files();
        foreach (['', '.', '/', 'notes.txt', '_thumbs', '_thumbs/hero.png'] as $p) {
            $this->api('POST', '/delete', ['paths' => [$p]])->assertStatus(422);
            $this->api('PATCH', '', ['path' => $p, 'name' => 'x'])->assertStatus(422);
            $this->api('POST', '/copy', ['paths' => [$p], 'to' => 'blog'])->assertStatus(422);
        }
        $this->assertSame($before, $this->files());
        $this->assertDirectoryExists(Storage::disk('public')->path('images'));
    }

    public static function nasty(): array
    {
        return MediaTest::traversal() + MediaTest::nastyFolders() + ['encoded dot' => ['%2e%2e'], 'sibling' => ['../images-evil/trap.png'], 'secret file' => ['../secret/google-key.json']];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('nasty')]
    public function test_every_write_rejects_traversal(mixed $bad): void
    {
        Storage::disk('public')->put('images-evil/trap.png', base64_decode(self::PNG));
        $before = $this->files();
        $beforeDirs = $this->dirs();
        $this->api('POST', '/delete', ['paths' => [$bad]])->assertStatus(422);
        $this->api('PATCH', '', ['path' => $bad, 'name' => 'x'])->assertStatus(422);
        $this->api('POST', '/move', ['paths' => [$bad], 'to' => 'blog'])->assertStatus(422);
        $this->api('POST', '/copy', ['paths' => [$bad], 'to' => 'blog'])->assertStatus(422);
        $this->api('POST', '/move', ['paths' => ['hero.png'], 'to' => $bad])->assertStatus(422);
        $this->api('POST', '/copy', ['paths' => ['hero.png'], 'to' => $bad])->assertStatus(422);
        $this->api('POST', '/folders', ['name' => 'x', 'folder' => $bad])->assertStatus(422);
        $this->assertSame($before, $this->files());
        $this->assertSame($beforeDirs, $this->dirs());
    }

    public function test_links_out_of_the_library_are_never_followed(): void
    {
        $d = Storage::disk('public');
        if (! @symlink($d->path('secret'), $d->path('images/leak')) || ! @symlink($d->path('secret/google-key.json'), $d->path('images/key.png'))) {
            $this->markTestSkipped('symlinks unavailable');
        }
        $before = $d->allFiles('secret');
        foreach (['leak', 'leak/google-key.json', 'key.png'] as $p) {
            $this->api('POST', '/delete', ['paths' => [$p]])->assertStatus(422);
            $this->api('PATCH', '', ['path' => $p, 'name' => 'x'])->assertStatus(422);
            $this->api('POST', '/copy', ['paths' => [$p], 'to' => ''])->assertStatus(422);
            $this->api('POST', '/move', ['paths' => [$p], 'to' => 'blog'])->assertStatus(422);
        }
        $this->api('POST', '/move', ['paths' => ['hero.png'], 'to' => 'leak'])->assertStatus(422);
        $this->api('POST', '/folders', ['name' => 'x', 'folder' => 'leak'])->assertStatus(422);
        $this->assertSame($before, $d->allFiles('secret'));
        $this->assertSame('{"private_key":"x"}', $d->get('secret/google-key.json'));
    }

    public function test_an_image_in_use_is_refused_with_the_titles_and_force_overrides(): void
    {
        $this->addPost('<p><img src="/storage/images/blog/post.png"></p>', null, 'Bài dùng ảnh');
        DB::table('media_products')->insert(['name' => 'Cáp HDMI', 'multiple_image' => json_encode(['/storage/images/logo.png'])]); // JSON escapes the slashes
        DB::table('media_products')->insert(['name' => 'Cáp đã xoá', 'multiple_image' => json_encode(['/storage/images/hero.png']), 'deleted_at' => now()]);
        $d = Storage::disk('public');

        $r = $this->api('POST', '/delete', ['paths' => ['hero.png', 'logo.png', 'blog/post.png']])->assertStatus(409);
        $used = collect($r->json('used'))->keyBy('path');
        $this->assertSame(['logo.png', 'blog/post.png'], $used->keys()->all()); // hero.png is only in a trashed row
        $this->assertSame([['type' => 'post', 'id' => 1, 'title' => 'Bài dùng ảnh']], $used['blog/post.png']['used_by']);
        $this->assertSame('product', $used['logo.png']['used_by'][0]['type']);
        $this->assertSame('Cáp HDMI', $used['logo.png']['used_by'][0]['title']);
        $this->assertCount(3, $d->allFiles('images/blog'));
        $this->assertTrue($d->exists('images/hero.png') && $d->exists('images/logo.png'), 'a refused delete removes nothing, not even the unused file');

        $this->api('POST', '/delete', ['paths' => ['logo.png', 'blog/post.png'], 'force' => true])->assertOk();
        $this->assertFalse($d->exists('images/logo.png') || $d->exists('images/blog/post.png'));
    }

    public function test_usage_covers_image_columns_encoded_names_and_caps_at_five(): void
    {
        $d = Storage::disk('public');
        $d->put('images/my photo.png', base64_decode(self::PNG));
        $this->addPost('<img src="https://x.test/storage/images/my%20photo.png">', null, 'Mã hoá');
        $this->addPost('', 'images/hero.png', 'Ảnh đại diện');
        $this->api('POST', '/delete', ['paths' => ['my photo.png']])->assertStatus(409)->assertJsonPath('used.0.used_by.0.title', 'Mã hoá');
        $this->api('POST', '/delete', ['paths' => ['hero.png']])->assertStatus(409)->assertJsonPath('used.0.used_by.0.title', 'Ảnh đại diện');
        $this->api('POST', '/delete', ['paths' => ['archive']])->assertOk(); // an empty folder is never "in use"
        for ($i = 1; $i <= 7; $i++) {
            $this->addPost('<img src="/storage/images/logo.png">', null, "Bài $i");
        }
        $r = $this->api('POST', '/delete', ['paths' => ['logo.png']])->assertStatus(409);
        $this->assertCount(5, $r->json('used.0.used_by'));
        $this->assertTrue($r->json('used.0.more'));
        $this->assertTrue($d->exists('images/logo.png'));
    }

    public function test_underscore_and_percent_in_names_are_not_wildcards(): void
    {
        $d = Storage::disk('public');
        $d->put('images/a_b.png', base64_decode(self::PNG));
        $this->addPost('<img src="/storage/images/aXb.png">', null, 'Bài khác'); // "_" must not match any character
        $this->api('POST', '/delete', ['paths' => ['a_b.png']])->assertOk();
    }

    public function test_rename_and_move_of_a_used_image_also_warn(): void
    {
        $this->addPost('<img src="/storage/images/hero.png">', null, 'Bài hero');
        $this->addPost('<img src="/storage/images/blog/2024/deep.png">', null, 'Bài sâu');
        $d = Storage::disk('public');
        $this->api('PATCH', '', ['path' => 'hero.png', 'name' => 'new'])->assertStatus(409)->assertJsonPath('used.0.used_by.0.title', 'Bài hero');
        $this->api('POST', '/move', ['paths' => ['hero.png'], 'to' => 'blog'])->assertStatus(409);
        $this->api('PATCH', '', ['path' => 'blog/2024', 'name' => 'moi'])->assertStatus(409)->assertJsonPath('used.0.used_by.0.title', 'Bài sâu'); // a file inside the folder
        $this->assertTrue($d->exists('images/hero.png') && $d->exists('images/blog/2024/deep.png'));
        $this->api('PATCH', '', ['path' => 'hero.png', 'name' => 'new', 'force' => true])->assertOk();
        $this->api('POST', '/copy', ['paths' => ['logo.png'], 'to' => 'blog'])->assertCreated(); // copying breaks nothing
    }

    public function test_a_folder_rename_ignores_a_sibling_with_the_same_prefix(): void
    {
        Storage::disk('public')->put('images/blog-extra/y.png', base64_decode(self::PNG));
        $this->addPost('<img src="/storage/images/blog-extra/y.png">', null, 'Bài anh em');
        $this->api('PATCH', '', ['path' => 'blog', 'name' => 'tin-tuc'])->assertOk();
    }
}
