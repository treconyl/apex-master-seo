<?php

namespace Treconyl\ApexMasterSeo\Tests;

use Treconyl\ApexMasterSeo\ConnectorServiceProvider;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Support\Facades\Schema;
use Laravel\Sanctum\HasApiTokens;
use Laravel\Sanctum\SanctumServiceProvider;
use Orchestra\Testbench\TestCase as Base;

class TestUser extends Authenticatable
{
    use HasApiTokens;

    protected $table = 'users';
    protected $guarded = [];
}

class TestPost extends Model
{
    protected $table = 'posts';
    protected $guarded = [];
}

abstract class TestCase extends Base
{
    protected function getPackageProviders($app): array
    {
        return [SanctumServiceProvider::class, ConnectorServiceProvider::class];
    }

    protected function defineEnvironment($app): void
    {
        $app['config']->set('database.default', 'testing');
        $app['config']->set('app.key', 'base64:'.base64_encode(str_repeat('k', 32)));
        $app['config']->set('apexseo.user_model', TestUser::class);
        $app['config']->set('apexseo.post_model', TestPost::class);
        $app['config']->set('apexseo.users', ['ed@x.test' => 'editor', 'wr@x.test' => 'writer']);
        $app['config']->set('filesystems.disks.public.root', sys_get_temp_dir().'/apexseo-test-public');
    }

    protected function setUp(): void
    {
        parent::setUp();
        Schema::create('users', function ($t) {
            $t->id();
            $t->string('name');
            $t->string('email')->unique();
            $t->string('password');
            $t->timestamps();
        });
        Schema::create('personal_access_tokens', function ($t) {
            $t->id();
            $t->morphs('tokenable');
            $t->string('name');
            $t->string('token', 64)->unique();
            $t->text('abilities')->nullable();
            $t->timestamp('last_used_at')->nullable();
            $t->timestamp('expires_at')->nullable();
            $t->timestamps();
        });
        Schema::create('posts', function ($t) {
            $t->id();
            $t->string('title')->nullable();
            $t->string('slug')->nullable();
            $t->text('content')->nullable();
            $t->string('meta_title')->nullable();
            $t->string('meta_description')->nullable();
            $t->string('meta_keywords')->nullable();
            $t->unsignedBigInteger('category_id')->nullable();
            $t->string('image')->nullable();
            $t->string('status')->nullable();
            $t->timestamp('published_at')->nullable();
            $t->unsignedBigInteger('user_id')->nullable();
            $t->timestamps();
        });
    }

    protected function bearer(string $email): array
    {
        $u = TestUser::firstOrCreate(['email' => $email], ['name' => $email, 'password' => 'x']);
        $this->app['auth']->forgetGuards(); // a second user in one test must not reuse the first request's guard user

        return ['Authorization' => 'Bearer '.$u->createToken('t', ['*'])->plainTextToken, 'Accept' => 'application/json'];
    }
}
