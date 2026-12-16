<?php

namespace Treconyl\ApexMasterSeo\Tests;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

class TestCategory extends Model
{
    protected $table = 'categories';
    protected $guarded = [];
}

class PostUrlTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->loadMigrationsFrom(__DIR__.'/../database/migrations'); // show() reads the refs table
        $this->artisan('migrate');
        config(['apexseo.category_model' => TestCategory::class]);
        Schema::create('categories', function ($t) {
            $t->id();
            $t->string('name')->nullable();
            $t->string('slug')->nullable();
            $t->string('type')->nullable();
            $t->timestamps();
        });
        DB::table('categories')->insert([['name' => 'a', 'type' => 'post'], ['name' => 'b', 'type' => 'product'], ['name' => 'c', 'type' => 'project'], ['name' => 'd', 'type' => 'weird']]);
        foreach ([1, 2, 3, 4, null, 99] as $i => $cat) {
            DB::table('posts')->insert(['title' => "t$i", 'slug' => "s$i", 'category_id' => $cat, 'status' => 'published']);
        }
    }

    private function urls(): array
    {
        $r = $this->getJson('/api/seo/posts', $this->bearer('ed@x.test'))->assertOk();

        return collect($r->json('data'))->pluck('url', 'slug')->all();
    }

    public function test_string_pattern_keeps_working(): void
    {
        config(['apexseo.url' => '/p/{id}-{slug}']);
        $this->assertSame(url('/p/1-s0'), $this->urls()['s0']);
    }

    public function test_array_pattern_per_type_with_default_fallback(): void
    {
        config(['apexseo.url' => ['post' => '/bai-viet/{slug}', 'product' => '/san-pham/{slug}', 'project' => '/du-an/{slug}', 'default' => '/{slug}']]);
        $u = $this->urls();
        $this->assertSame(url('/bai-viet/s0'), $u['s0']);
        $this->assertSame(url('/san-pham/s1'), $u['s1']);
        $this->assertSame(url('/du-an/s2'), $u['s2']);
        $this->assertSame(url('/s3'), $u['s3']); // unknown type
        $this->assertSame(url('/s4'), $u['s4']); // no category
        $this->assertSame(url('/s5'), $u['s5']); // dangling category id
        $r = $this->getJson('/api/seo/posts/2', $this->bearer('ed@x.test'));
        $this->assertSame(url('/san-pham/s1'), $r->json('url'));
    }

    public function test_list_runs_one_type_query_not_one_per_post(): void
    {
        config(['apexseo.url' => ['post' => '/bai-viet/{slug}', 'default' => '/{slug}']]);
        $this->bearer('ed@x.test'); // warm user + token rows
        DB::enableQueryLog();
        $this->urls();
        $cat = collect(DB::getQueryLog())->filter(fn ($q) => str_contains($q['query'], 'categories'))->count();
        $this->assertSame(1, $cat);
    }
}
