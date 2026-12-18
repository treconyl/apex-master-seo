<?php

namespace Treconyl\ApexMasterSeo\Tests;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

class TestProduct extends Model
{
    use SoftDeletes;

    protected $table = 'products';
    protected $guarded = [];
    protected $casts = ['specifications' => 'array', 'multiple_image' => 'array'];

    public function category()
    {
        return $this->belongsTo(ContentCategory::class, 'category_id');
    }
}

class ContentCategory extends Model
{
    protected $table = 'categories';
    protected $guarded = [];
}

class ContentTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        config([
            'apexseo.category_model' => ContentCategory::class,
            'apexseo.content' => [
                'product' => ['model' => TestProduct::class, 'label' => 'Sản phẩm', 'url' => '/san-pham/{slug}', 'columns' => ['title' => 'name']],
                'page' => ['model' => 'App\\Models\\MissingPage', 'url' => '/page/{slug}'], // class missing: skipped
                'post' => ['model' => TestPost::class], // posts stay on /posts
            ],
        ]);
        Schema::create('apexseo_refs', function ($t) {
            $t->id();
            $t->string('client_ref', 100)->unique();
            $t->string('post_key', 100)->index();
            $t->timestamps();
        });
        Schema::create('categories', function ($t) {
            $t->id();
            $t->string('name')->nullable();
            $t->string('slug')->nullable();
            $t->string('type')->nullable();
            $t->timestamps();
        });
        Schema::create('products', function ($t) {
            $t->id();
            $t->string('name');
            $t->string('slug')->unique();
            $t->longText('content')->nullable();
            $t->string('meta_title')->nullable();
            $t->text('meta_description')->nullable();
            $t->string('meta_keywords')->nullable();
            $t->unsignedBigInteger('category_id')->nullable();
            $t->string('image')->nullable();
            $t->string('status')->default('published');
            $t->timestamp('published_at')->nullable();
            $t->string('image_alt')->nullable();
            $t->json('specifications')->nullable();
            $t->json('multiple_image')->nullable();
            $t->unsignedBigInteger('user_id')->nullable();
            $t->softDeletes();
            $t->timestamps();
        });
        DB::table('categories')->insert([['name' => 'Cáp', 'slug' => 'cap', 'type' => 'product'], ['name' => 'Kẹp', 'slug' => 'kep', 'type' => 'product']]);
        for ($i = 1; $i <= 25; $i++) {
            DB::table('products')->insert([
                'name' => "Sản phẩm $i", 'slug' => "sp-$i", 'content' => "<p>$i</p>", 'category_id' => $i % 2 ? 1 : 2,
                'status' => $i === 3 ? 'draft' : 'published', 'updated_at' => now()->subMinutes($i),
            ]);
        }
        DB::table('products')->insert(['name' => 'Đã xoá', 'slug' => 'gone', 'deleted_at' => now()]);
    }

    public function test_types_lists_configured_models_with_live_totals(): void
    {
        $r = $this->getJson('/api/seo/content', $this->bearer('ed@x.test'))->assertOk();
        $this->assertSame([['type' => 'product', 'label' => 'Sản phẩm', 'total' => 25]], $r->json('data'));
    }

    public function test_index_pages_filters_and_maps_columns(): void
    {
        $h = $this->bearer('ed@x.test');
        $r = $this->getJson('/api/seo/content/product?per_page=10&page=3', $h)->assertOk();
        $this->assertSame(['current_page' => 3, 'per_page' => 10, 'total' => 25, 'last_page' => 3], $r->json('meta'));
        $this->assertCount(5, $r->json('data'));

        $first = $this->getJson('/api/seo/content/product?per_page=1', $h)->json('data.0');
        $this->assertSame('product', $first['type']);
        $this->assertSame('Sản phẩm 1', $first['title']);
        $this->assertSame(url('/san-pham/sp-1'), $first['url']);
        $this->assertSame(['id' => 1, 'name' => 'Cáp', 'slug' => 'cap'], $first['category']);
        $this->assertArrayNotHasKey('content_html', $first);

        $this->assertSame(1, $this->getJson('/api/seo/content/product?status=draft', $h)->json('meta.total'));
        $this->assertSame(12, $this->getJson('/api/seo/content/product?category_id=2', $h)->json('meta.total'));
        $this->assertSame(['sp-12'], collect($this->getJson('/api/seo/content/product?q=sp-12', $h)->json('data'))->pluck('slug')->all());
        $this->getJson('/api/seo/content/product?category_id=x', $h)->assertStatus(422);
    }

    public function test_unknown_missing_or_post_type_is_422_not_404(): void
    {
        $h = $this->bearer('ed@x.test');
        foreach (['nope', 'page', 'post'] as $type) {
            $this->getJson("/api/seo/content/$type", $h)->assertStatus(422);
        }
    }

    public function test_show_returns_body_and_hides_trashed(): void
    {
        $h = $this->bearer('ed@x.test');
        $this->assertSame('<p>2</p>', $this->getJson('/api/seo/content/product/2', $h)->assertOk()->json('content_html'));
        $this->getJson('/api/seo/content/product/26', $h)->assertNotFound();
    }

    public function test_update_writes_mapped_columns_sanitizes_and_keeps_status(): void
    {
        $h = $this->bearer('ed@x.test');
        $r = $this->patchJson('/api/seo/content/product/2', [
            'title' => 'Cáp mới', 'meta_title' => 'Cáp | HSC', 'meta_description' => 'Mô tả', 'slug' => 'sp-1',
            'content_html' => '<p>ok</p><script>alert(1)</script>', 'status' => 'draft',
        ], $h)->assertOk();
        $row = DB::table('products')->find(2);
        $this->assertSame(['Cáp mới', 'Cáp | HSC', 'Mô tả', 'published'], [$row->name, $row->meta_title, $row->meta_description, $row->status]);
        $this->assertStringNotContainsString('script', $row->content);
        $this->assertNotSame('sp-1', $row->slug, 'a taken slug gets a unique suffix');
        $this->assertSame($row->slug, $r->json('slug'));
        $this->patchJson('/api/seo/content/product/2', ['image' => 'javascript:alert(1)'], $h)->assertStatus(422);
    }

    public function test_update_refused_in_strict_mode_unless_apexseo_made_it(): void
    {
        config(['apexseo.publish_only_owned' => true]);
        $h = $this->bearer('ed@x.test');
        $this->patchJson('/api/seo/content/product/2', ['title' => 'x'], $h)->assertNotFound();
        $this->assertSame('Sản phẩm 2', DB::table('products')->find(2)->name);
        $id = $this->postJson('/api/seo/content/product', ['title' => 'Mới'], $h)->assertCreated()->json('id');
        $this->patchJson("/api/seo/content/product/$id", ['title' => 'Sửa'], $h)->assertOk();
    }

    public function test_abilities_gate_reads_and_writes(): void
    {
        $w = $this->bearer('wr@x.test');
        $this->getJson('/api/seo/content/product', $w)->assertOk(); // writer reads
        $this->patchJson('/api/seo/content/product/2', ['title' => 'x'], $w)->assertForbidden();

        config(['apexseo.abilities.editor' => array_values(array_diff(config('apexseo.abilities.editor'), ['content:read']))]);
        $this->getJson('/api/seo/content', $this->bearer('ed@x.test'))->assertForbidden();
    }

    public function test_categories_expose_url_from_config(): void
    {
        $h = $this->bearer('ed@x.test');
        $urls = fn () => collect($this->getJson('/api/seo/categories', $h)->json('data'))->pluck('url', 'slug')->all();
        $this->assertSame(['cap' => url('/chuyen-muc/cap'), 'kep' => url('/chuyen-muc/kep')], $urls());
        config(['apexseo.category_url' => ['product' => '/danh-muc/{slug}', 'default' => null]]);
        $this->assertSame(url('/danh-muc/cap'), $urls()['cap']);
        config(['apexseo.category_url' => null]);
        $this->assertNull($urls()['cap']);
    }

    public function test_mass_assignment_ignored(): void
    {
        DB::table('products')->where('id', 2)->update(['user_id' => 7]);
        $before = DB::table('products')->find(2);
        $this->patchJson('/api/seo/content/product/2', [
            'title' => 'T', 'status' => 'draft', 'user_id' => 99, 'id' => 500, 'created_at' => '2001-01-01 00:00:00',
            'deleted_at' => '2001-01-01 00:00:00', 'published_at' => '2001-01-01', 'name' => 'via-name',
        ], $this->bearer('ed@x.test'))->assertOk();
        $row = DB::table('products')->find(2);
        $this->assertNotNull($row);
        $this->assertSame(['T', 'published', 7, null, (int) $before->category_id, $before->created_at, null],
            [$row->name, $row->status, (int) $row->user_id, $row->deleted_at, (int) $row->category_id, $row->created_at, $row->published_at]);
        $this->assertNull(DB::table('products')->find(500));
    }

    public function test_sanitize_vectors(): void
    {
        $h = $this->bearer('ed@x.test');
        $html = '<p>a</p><img src="x" onerror="alert(1)"><a href="javascript:alert(1)">x</a><a href=" JaVa&#x09;script:alert(1)">y</a>'
            .'<svg onload="alert(1)"><script>1</script></svg><iframe src="https://e.x"></iframe><math><mi>x</mi></math>'
            .'<p style="background:url(javascript:x)">s</p><form action="x"><button formaction="javascript:x">b</button></form>';
        $this->patchJson('/api/seo/content/product/2', ['content' => $html], $h)->assertOk();
        $c = strtolower(DB::table('products')->find(2)->content);
        foreach (['onerror', 'javascript', '<svg', '<script', '<iframe', 'onload', 'url(', '<form', 'formaction', '<math'] as $bad) {
            $this->assertStringNotContainsString($bad, $c, $bad);
        }
        $this->assertStringContainsString('<p>a</p>', $c);
    }

    public function test_slug_unique_only_within_type_and_counts_trashed(): void
    {
        $h = $this->bearer('ed@x.test');
        DB::table('posts')->insert(['title' => 'p', 'slug' => 'post-slug']);
        $this->assertSame('post-slug', $this->patchJson('/api/seo/content/product/2', ['slug' => 'post-slug'], $h)->assertOk()->json('slug'));
        $this->assertSame('gone-2', $this->patchJson('/api/seo/content/product/4', ['slug' => 'gone'], $h)->assertOk()->json('slug'));
        $this->assertSame('sp-5', $this->patchJson('/api/seo/content/product/5', ['slug' => 'SP 5'], $h)->assertOk()->json('slug'), 'same slug keeps');
    }

    public function test_per_page_cap_and_n_plus_one(): void
    {
        $h = $this->bearer('ed@x.test');
        for ($i = 0; $i < 150; $i++) {
            DB::table('products')->insert(['name' => "x$i", 'slug' => "x-$i", 'category_id' => 1]);
        }
        DB::enableQueryLog();
        DB::flushQueryLog();
        $r = $this->getJson('/api/seo/content/product?per_page=1000', $h)->assertOk();
        $this->assertSame(100, $r->json('meta.per_page'));
        $this->assertCount(100, $r->json('data'));
        $n = count(array_filter(DB::getQueryLog(), fn ($q) => str_contains($q['query'], 'categories')));
        $this->assertSame(1, $n, 'category eager loaded once');
    }

    public function test_unknown_type_on_show_patch_and_writer(): void
    {
        $h = $this->bearer('ed@x.test');
        $this->getJson('/api/seo/content/nope/1', $h)->assertStatus(422);
        $this->patchJson('/api/seo/content/page/1', ['title' => 'x'], $h)->assertStatus(422);
        $this->patchJson('/api/seo/content/product/abc', ['title' => 'x'], $h)->assertNotFound();
        $this->patchJson('/api/seo/content/product/26', ['title' => 'x'], $h)->assertNotFound(); // trashed
        $w = $this->bearer('wr@x.test');
        $this->getJson('/api/seo/content/product/2', $w)->assertOk();
        $this->app['auth']->forgetGuards();
        $this->getJson('/api/seo/content/product/2', ['Accept' => 'application/json'])->assertUnauthorized();
        config(['apexseo.content.zz' => ['model' => 'stdClass']]);
        $this->getJson('/api/seo/content', $h)->assertOk()->assertJsonCount(1, 'data');
    }

    private const IMG = '/storage/images/a b.webp';

    public function test_specs_and_gallery_round_trip_in_hosts_format(): void
    {
        $h = $this->bearer('ed@x.test');
        $specs = [['label' => '<b>Màu</b>', 'value' => 'Đen <i>nhám</i>'], ['label' => 'Công suất', 'value' => '20W']];
        $r = $this->patchJson('/api/seo/content/product/2', [
            'specifications' => $specs, 'image_alt' => ' Cáp <b>HDMI</b> ', 'category_id' => 1,
            'gallery' => [url('/storage/images/a.webp?x=1'), '/storage/images/b.webp'],
        ], $h)->assertOk();
        $row = DB::table('products')->find(2);
        $this->assertSame([['label' => 'Màu', 'value' => 'Đen nhám'], ['label' => 'Công suất', 'value' => '20W']], json_decode($row->specifications, true));
        $this->assertSame(['/storage/images/a.webp', '/storage/images/b.webp'], json_decode($row->multiple_image, true), 'stored root-relative like the admin upload');
        $this->assertSame(['Cáp HDMI', 1], [$row->image_alt, (int) $row->category_id]);
        $get = $this->getJson('/api/seo/content/product/2', $h)->assertOk();
        $this->assertSame([['label' => 'Màu', 'value' => 'Đen nhám'], ['label' => 'Công suất', 'value' => '20W']], $get->json('specifications'));
        $this->assertSame([url('/storage/images/a.webp'), url('/storage/images/b.webp')], $get->json('gallery'));
        $this->assertSame([$r->json('gallery'), 'Cáp HDMI', 1], [$get->json('gallery'), $get->json('image_alt'), $get->json('category_id')]);
        $this->patchJson('/api/seo/content/product/2', ['specifications' => [], 'gallery' => null], $h)->assertOk();
        $this->assertSame([[], []], [$this->getJson('/api/seo/content/product/2', $h)->json('specifications'), $this->getJson('/api/seo/content/product/2', $h)->json('gallery')]);
    }

    public function test_specs_normalise_whatever_the_host_stored(): void
    {
        $h = $this->bearer('ed@x.test');
        DB::table('products')->where('id', 2)->update(['specifications' => json_encode(['Màu' => 'Đen', 'Cân nặng' => 2]), 'multiple_image' => json_encode(['product/x.webp', '', 'https://cdn.e.x/y.jpg'])]);
        $r = $this->getJson('/api/seo/content/product/2', $h)->assertOk();
        $this->assertSame([['label' => 'Màu', 'value' => 'Đen'], ['label' => 'Cân nặng', 'value' => '2']], $r->json('specifications'));
        $this->assertSame([url('/storage/product/x.webp'), 'https://cdn.e.x/y.jpg'], $r->json('gallery'));
    }

    public function test_spec_and_gallery_limits_and_shape(): void
    {
        $h = $this->bearer('ed@x.test');
        $row = fn (int $n) => array_map(fn ($i) => ['label' => "l$i", 'value' => 'v'], range(1, $n));
        $this->patchJson('/api/seo/content/product/2', ['specifications' => $row(500)], $h)->assertOk();
        $this->patchJson('/api/seo/content/product/2', ['specifications' => $row(501)], $h)->assertStatus(422)->assertJsonValidationErrors('specifications');
        $this->patchJson('/api/seo/content/product/2', ['specifications' => [['value' => 'x']]], $h)->assertStatus(422);
        $this->patchJson('/api/seo/content/product/2', ['specifications' => [['label' => '<i></i>', 'value' => 'x']]], $h)->assertStatus(422);
        $this->patchJson('/api/seo/content/product/2', ['specifications' => [['label' => 'a', 'value' => str_repeat('x', 2001)]]], $h)->assertStatus(422);
        $this->patchJson('/api/seo/content/product/2', ['gallery' => array_fill(0, 31, '/storage/a.webp')], $h)->assertStatus(422);
        $this->patchJson('/api/seo/content/product/2', ['gallery' => ['javascript:alert(1)']], $h)->assertStatus(422);
        $this->patchJson('/api/seo/content/product/2', ['gallery' => ['/storage/../.env']], $h)->assertStatus(422);
        $this->patchJson('/api/seo/content/product/2', ['category_id' => 999], $h)->assertStatus(422)->assertJsonValidationErrors('category_id');
    }

    public function test_foreign_host_gallery_url_is_422(): void
    {
        $r = $this->patchJson('/api/seo/content/product/2', ['gallery' => ['/storage/ok.webp', 'https://evil.example/x.jpg']], $this->bearer('ed@x.test'))
            ->assertStatus(422)->assertJsonValidationErrors('gallery.1');
        $this->assertNull(DB::table('products')->find(2)->multiple_image);
    }

    public function test_unsupported_field_is_422_naming_the_field(): void
    {
        $h = $this->bearer('ed@x.test');
        config(['apexseo.content.product.columns.gallery' => null, 'apexseo.content.product.columns.specifications' => 'no_such_col']);
        foreach (['gallery' => ['/a.webp'], 'specifications' => [['label' => 'a', 'value' => 'b']]] as $field => $value) {
            $this->patchJson('/api/seo/content/product/2', [$field => $value, 'title' => 'khong-luu'], $h)->assertStatus(422)->assertJsonValidationErrors($field);
            $this->postJson('/api/seo/content/product', ['title' => 'T', $field => $value], $h)->assertStatus(422)->assertJsonValidationErrors($field);
        }
        $this->assertSame('Sản phẩm 2', DB::table('products')->find(2)->name);
        $this->assertNull($this->getJson('/api/seo/content/product/2', $h)->json('gallery'));
        $this->assertNull($this->getJson('/api/seo/content/product/2', $h)->json('specifications'));
    }

    public function test_create_draft_and_published_with_everything(): void
    {
        $h = $this->bearer('ed@x.test');
        $body = [
            'title' => 'Cáp mới', 'content_html' => '<p>ok</p><script>x</script>', 'meta_title' => 'MT', 'image' => '/storage/images/m.webp', 'image_alt' => 'alt',
            'specifications' => [['label' => 'Màu', 'value' => 'Đen']], 'gallery' => ['/storage/images/m.webp'], 'category_id' => 2,
        ];
        $d = $this->postJson('/api/seo/content/product', $body, $h)->assertCreated();
        $this->assertSame(['draft', 'cap-moi', null, [['label' => 'Màu', 'value' => 'Đen']], [url('/storage/images/m.webp')], 2, 'alt'],
            [$d->json('status'), $d->json('slug'), $d->json('published_at'), $d->json('specifications'), $d->json('gallery'), $d->json('category_id'), $d->json('image_alt')]);
        $this->assertStringNotContainsString('script', $d->json('content_html'));
        $user = TestUser::where('email', 'ed@x.test')->first();
        $row = DB::table('products')->find($d->json('id'));
        $this->assertSame([$user->id, 'Cáp mới'], [(int) $row->user_id, $row->name]);
        $this->assertSame(1, DB::table('apexseo_refs')->where('post_key', 'product:'.$d->json('id'))->count());
        $this->assertSame($d->json('id'), $this->getJson('/api/seo/content/product/'.$d->json('id'), $h)->json('id'));

        $p = $this->postJson('/api/seo/content/product', ['title' => 'Cáp live', 'status' => 'published'], $h)->assertCreated();
        $this->assertSame('published', $p->json('status'));
        $this->assertNotNull($p->json('published_at'));
        $this->postJson('/api/seo/content/product', ['title' => 'x', 'status' => 'archived'], $h)->assertStatus(422)->assertJsonValidationErrors('status');
        $this->postJson('/api/seo/content/product', ['slug' => 'x'], $h)->assertStatus(422)->assertJsonValidationErrors('title');
    }

    public function test_create_makes_slug_unique_and_client_ref_is_idempotent(): void
    {
        $h = $this->bearer('ed@x.test');
        $a = $this->postJson('/api/seo/content/product', ['title' => 'Z', 'slug' => 'sp-1'], $h)->assertCreated();
        $b = $this->postJson('/api/seo/content/product', ['title' => 'Sản phẩm 1'], $h)->assertCreated();
        $c = $this->postJson('/api/seo/content/product', ['title' => 'Y', 'slug' => 'gone'], $h)->assertCreated();
        $this->assertSame(['sp-1-2', 'san-pham-1', 'gone-2'], [$a->json('slug'), $b->json('slug'), $c->json('slug')]);
        $r1 = $this->postJson('/api/seo/content/product', ['title' => 'R', 'client_ref' => 'abc'], $h)->assertCreated();
        $r2 = $this->postJson('/api/seo/content/product', ['title' => 'R', 'client_ref' => 'abc'], $h)->assertOk();
        $this->assertSame($r1->json('id'), $r2->json('id'));
        $this->assertSame(1, DB::table('products')->where('name', 'R')->count());
    }

    public function test_create_needs_content_write(): void
    {
        $w = $this->bearer('wr@x.test'); // writer: content:read only
        $this->getJson('/api/seo/content/product', $w)->assertOk();
        $this->postJson('/api/seo/content/product', ['title' => 'x'], $w)->assertForbidden();
        $this->assertSame(0, DB::table('products')->where('name', 'x')->count());
        $this->postJson('/api/seo/content/nope', ['title' => 'x'], $this->bearer('ed@x.test'))->assertStatus(422);
    }

    public function test_connector_lists_writable_fields_per_type(): void
    {
        $r = $this->getJson('/api/seo/connector')->assertOk();
        $p = $r->json('content_types.product');
        $this->assertTrue($p['create']);
        foreach (['title', 'content_html', 'image', 'specifications', 'gallery', 'image_alt', 'category_id'] as $f) {
            $this->assertContains($f, $p['fields']);
        }
        $this->assertSame(['specifications' => 500, 'gallery' => 30], $p['limits']);
        config(['apexseo.content.product.columns.gallery' => null]);
        $this->assertNotContains('gallery', $this->getJson('/api/seo/connector')->json('content_types.product.fields'));
    }

    public function test_gallery_path_cannot_become_a_protocol_relative_or_encoded_escape(): void
    {
        $h = $this->bearer('ed@x.test');
        $host = parse_url(url('/'), PHP_URL_HOST);
        foreach (["http://$host/\\evil.example/x.jpg", "http://$host//evil.example/x.jpg", "http://$host/%5Cevil.example/x.jpg", "http://$host/a%2F..%2Fb.jpg",
            "http://$host/%252e%252e/x.jpg", "http://$host/a%255Cb.jpg", '/%2e%2e/x.jpg', "http://$host/a%0Ab.jpg", "http://$host/a%2fb.jpg"] as $bad) {
            $this->patchJson('/api/seo/content/product/2', ['gallery' => [$bad]], $h)->assertStatus(422);
        }
        $this->assertNull(DB::table('products')->find(2)->multiple_image);
        $this->patchJson('/api/seo/content/product/2', ['gallery' => ["http://$host/storage/a%20b.webp"]], $h)->assertOk();
        $this->assertSame(['/storage/a%20b.webp'], json_decode(DB::table('products')->find(2)->multiple_image, true));
    }

    public function test_existing_gallery_entries_keep_their_stored_form_when_resent(): void
    {
        $h = $this->bearer('ed@x.test');
        DB::table('products')->where('id', 2)->update(['multiple_image' => json_encode(['product/x.webp', 'https://cdn.e.x/y.jpg', '/storage/z.webp'])]);
        $get = $this->getJson('/api/seo/content/product/2', $h)->json('gallery');
        $this->assertSame([url('/storage/product/x.webp'), 'https://cdn.e.x/y.jpg', url('/storage/z.webp')], $get);
        $this->patchJson('/api/seo/content/product/2', ['gallery' => [...$get, '/storage/new.webp']], $h)->assertOk();
        $this->assertSame(['product/x.webp', 'https://cdn.e.x/y.jpg', '/storage/z.webp', '/storage/new.webp'], json_decode(DB::table('products')->find(2)->multiple_image, true));
        $this->patchJson('/api/seo/content/product/2', ['gallery' => ['https://cdn.e.x/other.jpg']], $h)->assertStatus(422); // new foreign entries still refused
    }

    public function test_client_ref_of_a_post_or_other_type_never_returns_a_content_item(): void
    {
        $h = $this->bearer('ed@x.test');
        DB::table('apexseo_refs')->insert([
            ['client_ref' => 'post-ref', 'post_key' => '7', 'created_at' => now(), 'updated_at' => now()], // a post's row: bare id
            ['client_ref' => 'other-ref', 'post_key' => 'service:7', 'created_at' => now(), 'updated_at' => now()],
        ]);
        foreach (['post-ref', 'other-ref'] as $ref) {
            $r = $this->postJson('/api/seo/content/product', ['title' => 'Mới', 'client_ref' => $ref], $h);
            $r->assertStatus(422);
            $this->assertNotSame(7, $r->json('id'));
        }
        $this->assertSame(0, DB::table('products')->where('name', 'Mới')->count());
    }

    public function test_connector_probe_is_throttled_and_capabilities_cached(): void
    {
        $this->getJson('/api/seo/connector')->assertOk()->assertJsonPath('content_types.product.create', true);
        $this->assertTrue(\Illuminate\Support\Facades\Cache::has('apexseo.content_types.'.md5((string) json_encode(config('apexseo.content')))), 'capabilities cached per content config');
        for ($i = 0; $i < 29; $i++) {
            $this->getJson('/api/seo/connector')->assertOk();
        }
        $this->getJson('/api/seo/connector')->assertStatus(429);
    }
}
