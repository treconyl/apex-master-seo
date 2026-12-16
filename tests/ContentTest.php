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

    public function test_update_refused_in_strict_mode(): void
    {
        config(['apexseo.publish_only_owned' => true]);
        $this->patchJson('/api/seo/content/product/2', ['title' => 'x'], $this->bearer('ed@x.test'))->assertNotFound();
        $this->assertSame('Sản phẩm 2', DB::table('products')->find(2)->name);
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
        Schema::table('products', fn ($t) => $t->unsignedBigInteger('user_id')->nullable());
        DB::table('products')->where('id', 2)->update(['user_id' => 7]);
        $before = DB::table('products')->find(2);
        $this->patchJson('/api/seo/content/product/2', [
            'title' => 'T', 'status' => 'draft', 'user_id' => 99, 'id' => 500, 'created_at' => '2001-01-01 00:00:00',
            'deleted_at' => '2001-01-01 00:00:00', 'category_id' => 2, 'published_at' => '2001-01-01', 'name' => 'via-name',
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
}
