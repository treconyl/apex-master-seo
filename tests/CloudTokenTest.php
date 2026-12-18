<?php

namespace Treconyl\ApexMasterSeo\Tests;

use Illuminate\Http\UploadedFile;

class CloudTokenTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->artisan('migrate', ['--path' => dirname(__DIR__).'/database/migrations', '--realpath' => true]);
    }

    private function mint(string $who = 'ed@x.test'): array
    {
        $r = $this->postJson('/api/seo/tokens/cloud', [], $this->bearer($who))->assertOk();
        $this->app['auth']->forgetGuards(); // the next request must resolve the new token, not the cached editor

        return ['Authorization' => 'Bearer '.$r->json('token'), 'Accept' => 'application/json'];
    }

    private function cloudTokens(): int
    {
        return TestUser::where('email', 'ed@x.test')->first()->tokens()->where('name', 'ApexSEO Cloud')->count();
    }

    public function test_mint_returns_only_create_and_publish(): void
    {
        $r = $this->postJson('/api/seo/tokens/cloud', [], $this->bearer('ed@x.test'))->assertOk();
        $this->assertSame(['posts:draft', 'posts:publish'], $r->json('abilities'));
        $this->assertSame(['posts:draft', 'posts:publish'], TestUser::first()->tokens()->where('name', 'ApexSEO Cloud')->first()->abilities);
        $this->assertNotEmpty($r->json('token'));
    }

    public function test_minting_again_revokes_the_previous_one(): void
    {
        $old = $this->mint();
        $this->mint();
        $this->assertSame(1, $this->cloudTokens());
        $this->app['auth']->forgetGuards();
        $this->getJson('/api/seo/ping', $old)->assertUnauthorized();
    }

    public function test_cloud_token_creates_and_publishes_but_nothing_else(): void
    {
        $cloud = $this->mint();
        $id = $this->postJson('/api/seo/posts', ['title' => 'A', 'content_html' => '<p>x</p>', 'client_ref' => 'r1'], $cloud)
            ->assertCreated()->json('id');
        $this->postJson("/api/seo/posts/{$id}/publish", [], $cloud)->assertOk()->assertJsonPath('status', 'published');

        $this->getJson('/api/seo/posts', $cloud)->assertForbidden();
        $this->getJson("/api/seo/posts/{$id}", $cloud)->assertForbidden();
        $this->patchJson("/api/seo/posts/{$id}", ['title' => 'B'], $cloud)->assertForbidden();
        $this->postJson("/api/seo/posts/{$id}/unpublish", [], $cloud)->assertForbidden();
        $this->deleteJson("/api/seo/posts/{$id}", [], $cloud)->assertForbidden();
        $this->postJson('/api/seo/media', ['file' => UploadedFile::fake()->image('a.png')], $cloud)->assertForbidden();
        $this->getJson('/api/seo/settings', $cloud)->assertForbidden();
        $this->getJson('/api/seo/users', $cloud)->assertForbidden();
        $this->getJson('/api/seo/categories', $cloud)->assertForbidden();
        $this->assertSame('A', TestPost::find($id)->title);
    }

    public function test_cloud_token_cannot_publish_a_post_apexseo_did_not_create(): void
    {
        $cloud = $this->mint();
        $foreign = TestPost::create(['title' => 'Theirs', 'status' => 'draft']);
        $this->postJson("/api/seo/posts/{$foreign->id}/publish", [], $cloud)->assertForbidden();
        $this->assertSame('draft', $foreign->fresh()->status);
    }

    public function test_cloud_token_cannot_edit_through_mcp(): void
    {
        $cloud = $this->mint();
        $id = $this->postJson('/api/seo/posts', ['title' => 'A', 'content_html' => '<p>x</p>', 'client_ref' => 'r2'], $cloud)->json('id');
        $r = $this->postJson('/api/seo/mcp', [
            'jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/call',
            'params' => ['name' => 'update_post', 'arguments' => ['id' => (string) $id, 'title' => 'Hacked']],
        ], $cloud);
        $this->assertSame('A', TestPost::find($id)->title, $r->getContent());
    }

    public function test_cloud_token_cannot_mint_more(): void
    {
        $this->postJson('/api/seo/tokens/cloud', [], $this->mint())->assertForbidden();
        $this->assertSame(1, $this->cloudTokens());
    }

    public function test_writer_cannot_mint(): void
    {
        $this->postJson('/api/seo/tokens/cloud', [], $this->bearer('wr@x.test'))->assertForbidden();
    }

    public function test_delete_revokes(): void
    {
        $cloud = $this->mint();
        $this->deleteJson('/api/seo/tokens/cloud', [], $this->bearer('ed@x.test'))->assertOk()->assertJsonPath('revoked', 1);
        $this->assertSame(0, $this->cloudTokens());
        $this->app['auth']->forgetGuards();
        $this->getJson('/api/seo/ping', $cloud)->assertUnauthorized();
        $this->deleteJson('/api/seo/tokens/cloud', [], $this->bearer('ed@x.test'))->assertOk()->assertJsonPath('revoked', 0);
    }

    public function test_unauthenticated_is_401_and_connector_advertises_module(): void
    {
        $this->postJson('/api/seo/tokens/cloud')->assertUnauthorized();
        $this->deleteJson('/api/seo/tokens/cloud')->assertUnauthorized();
        $this->getJson('/api/seo/connector')->assertOk();
        $this->assertContains('cloud_token', $this->getJson('/api/seo/connector')->json('modules'));
    }
}
