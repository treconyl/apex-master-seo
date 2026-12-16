<?php

namespace Treconyl\ApexMasterSeo\Tests;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

class PreviewTest extends TestCase
{
    private function make(array $over = []): string
    {
        $r = $this->postJson('/api/seo/preview', $over + [
            'title' => 'Tiêu đề thử',
            'content' => '<p>Xin chào</p><script>alert(1)</script><figure style="float:left"><img src="/a.png" onerror="x()"></figure>',
        ], $this->bearer('ed@x.test'));
        $r->assertCreated();

        return $r->json('url');
    }

    public function test_writer_forbidden(): void
    {
        $this->postJson('/api/seo/preview', ['title' => 't', 'content' => 'c'], $this->bearer('wr@x.test'))->assertForbidden();
    }

    public function test_renders_noindex_sanitised_and_writes_no_post(): void
    {
        $r = $this->get($this->make());
        $r->assertOk()->assertSee('Xin chào', false)->assertDontSee('<script>', false)->assertDontSee('onerror', false);
        $this->assertStringContainsString('noindex', $r->headers->get('X-Robots-Tag'));
        $this->assertStringContainsString('no-store', $r->headers->get('Cache-Control'));
        $this->assertSame(0, DB::table('posts')->count());
    }

    public function test_title_is_escaped(): void
    {
        $this->get($this->make(['title' => '<script>alert(2)</script>']))->assertDontSee('<script>alert(2)', false);
    }

    public function test_requires_valid_signature(): void
    {
        $url = $this->make();
        $this->get(preg_replace('/signature=[a-f0-9]+/', 'signature=bad', $url))->assertForbidden();
    }

    public function test_expires(): void
    {
        $url = $this->make();
        $this->travel(31)->minutes();
        $this->get($url)->assertForbidden();
    }

    public function test_missing_cache_entry_is_404(): void
    {
        $url = $this->make();
        Cache::flush();
        $this->get($url)->assertNotFound();
    }

    public function test_style_filter_keeps_only_allow_listed_properties(): void
    {
        $out = \Treconyl\ApexMasterSeo\Support\ModelSchema::sanitizeHtml(
            '<p style="float:left; color:red; position:fixed; margin-left: 4px; width:url(x); height:expression(1); display:javascript:x; text-align:center">a</p>'
            .'<p style="background:url(http://x/y.png)">b</p>'
        , true);
        $this->assertStringContainsString('style="float: left; margin-left: 4px; text-align: center"', $out);
        $this->assertStringNotContainsString('color', $out);
        $this->assertStringNotContainsString('position', $out);
        $this->assertStringNotContainsString('url(', $out);
        $this->assertStringNotContainsString('expression', $out);
        $this->assertStringNotContainsString('javascript', $out);
        $this->assertStringContainsString('<p>b</p>', $out);
    }
}
