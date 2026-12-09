<?php

namespace ApexSeo\Connector;

use BackedEnum;
use Illuminate\Contracts\Auth\MustVerifyEmail;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Laravel\Sanctum\PersonalAccessToken;

class ConnectorController extends Controller
{
    // Cost 12 sets the timing; the checksum is not one bcrypt can output, so no password ever matches it.
    // shortcut: matches bcrypt cost 12 (Laravel 11+ default) only, change the cost digits on a site with other rounds or Argon
    private const DUMMY_HASH = '$2y$12$ApexSeoDummySaltNevereThisHashNeverMatchesAnyPassword';

    public function connector()
    {
        return ['apexseo' => 1, 'name' => config('apexseo.name')];
    }

    public function login(Request $request)
    {
        $data = $request->validate([
            'email' => 'required|email',
            'password' => 'required|string',
            'device_name' => 'required|string|max:100',
        ]);
        $user = config('apexseo.user_model')::where('email', $data['email'])->first();
        if (! $user) {
            password_verify($data['password'], self::DUMMY_HASH); // a missing user costs the same, so timing does not reveal which emails exist
        }
        if (! $user || ! Hash::check($data['password'], $user->getAuthPassword())) {
            return response()->json(['message' => 'Invalid credentials.'], 401);
        }
        $role = $this->role($user);
        if (! $role || ! $this->verified($user)) {
            return response()->json(['message' => 'This account cannot use ApexSEO.'], 403);
        }
        $abilities = config("apexseo.abilities.{$role}");

        return [
            'token' => $user->createToken($data['device_name'], $abilities)->plainTextToken,
            'abilities' => $abilities,
            'user' => ['name' => $user->name ?? '', 'email' => $user->email, 'role' => $role],
        ];
    }

    public function logout(Request $request)
    {
        $token = $request->user()->currentAccessToken();
        if ($token instanceof PersonalAccessToken) {
            $token->delete();
        }

        return response()->noContent();
    }

    public function ping(Request $request)
    {
        return ['ok' => true, 'name' => config('apexseo.name'), 'abilities' => $request->user()->currentAccessToken()->abilities ?? []];
    }

    public function store(Request $request)
    {
        $this->can($request, 'posts:draft');
        $data = $request->validate([
            'client_ref' => 'required|string|max:100',
            'title' => 'required|string|max:255',
            'slug' => 'nullable|string|max:255',
            'meta_description' => 'nullable|string|max:500',
            'content_html' => 'required|string',
            'keyword' => 'nullable|string|max:255',
        ]);
        $ref = $data['client_ref'];
        unset($data['client_ref']);
        for ($try = 1; ; $try++) {
            if ($post = $this->byRef($ref)) {
                return response()->json($this->show($post), 200); // the app's earlier attempt already made it
            }
            try {
                $post = $this->model()->getConnection()->transaction(function () use ($data, $ref, $request) {
                    $post = $this->model();
                    $data['slug'] = $this->uniqueSlug($post, Str::slug(($data['slug'] ?? null) ?: $data['title']));
                    $this->fill($post, $data + ['status' => config('apexseo.status.draft'), 'author' => $request->user()->getKey()]);
                    $post->save();
                    $this->refs()->insert(['client_ref' => $ref, 'post_key' => (string) $post->getKey(), 'created_at' => now(), 'updated_at' => now()]);

                    return $post;
                });

                return response()->json($this->show($post), 201);
            } catch (UniqueConstraintViolationException $e) {
                if ($try >= 5) { // a racing slug or the same ref from a parallel request; the loop re-reads both
                    throw $e;
                }
            }
        }
    }

    public function publish(Request $request, string $id)
    {
        $this->can($request, 'posts:publish');
        abort_unless($this->refs()->where('post_key', $id)->exists(), 404, 'Only posts made by ApexSEO can be published here.');
        $post = $this->live($id);
        abort_unless($post, 404, 'This post was deleted on the site.');
        $col = config('apexseo.columns.published_at');
        $this->fill($post, ['status' => config('apexseo.status.published')] + ($col && ! $post->{$col} ? ['published_at' => now()] : []));
        $post->save();

        return $this->show($post);
    }

    /** The role this site grants the user, or null; the first source configured decides. */
    private function role($user): ?string
    {
        if ($users = config('apexseo.users')) {
            $role = array_change_key_case($users, CASE_LOWER)[Str::lower((string) $user->email)] ?? null;
        } elseif ($resolver = config('apexseo.role_resolver')) {
            $role = app($resolver)($user);
        } elseif (Gate::has('apexseo-login')) {
            $role = Gate::forUser($user)->raw('apexseo-login');
            $role = $role === true ? 'admin' : $role; // a Gate::before super-admin answers true for every ability
        } else {
            return null;
        }
        $role = $role instanceof BackedEnum ? $role->value : $role;

        return is_string($role) && $role !== '' && config("apexseo.abilities.{$role}") ? $role : null;
    }

    private function verified($user): bool
    {
        return ! $user instanceof MustVerifyEmail || $user->hasVerifiedEmail();
    }

    /** A token made by login (never a session cookie), with the ability, for a user whose current role still grants it. */
    private function can(Request $request, string $ability): void
    {
        $user = $request->user();
        $role = $this->role($user);
        abort_unless(
            $user->currentAccessToken() instanceof PersonalAccessToken && $user->tokenCan($ability)
                && $role && in_array($ability, config("apexseo.abilities.{$role}"), true) && $this->verified($user),
            403,
            "This account lacks {$ability}."
        );
    }

    /** The post with this client_ref; the ref is dropped only when its post is really gone, so the app can recreate it. */
    private function byRef(string $ref): ?Model
    {
        $key = $this->refs()->where('client_ref', $ref)->value('post_key');
        if ($key === null) {
            return null;
        }
        $post = $this->live($key);
        if (! $post) {
            $this->refs()->where('client_ref', $ref)->delete();
        }

        return $post;
    }

    /** The post by key, ignoring the site's own scopes (one may hide drafts); null when it is force- or soft-deleted. */
    private function live(string $key): ?Model
    {
        $post = $this->model()->newQueryWithoutScopes()->find($key);

        return $post && ! (method_exists($post, 'trashed') && $post->trashed()) ? $post : null;
    }

    /** Refs live on the post model's connection, so post and ref commit together. */
    private function refs()
    {
        return $this->model()->getConnection()->table('apexseo_refs');
    }

    private function model(): Model
    {
        $class = config('apexseo.post_model');

        return new $class;
    }

    /** Writes each field to its configured column; a field whose column is null is skipped. */
    private function fill(Model $post, array $fields): void
    {
        foreach ($fields as $field => $value) {
            if ($col = config("apexseo.columns.{$field}")) {
                $post->forceFill([$col => $value]);
            }
        }
    }

    private function uniqueSlug(Model $post, string $slug): string
    {
        $col = config('apexseo.columns.slug');
        $base = $slug ?: 'bai-viet';
        // Without global scopes, so soft-deleted posts (SoftDeletes) still hold their slug.
        for ($n = 2, $slug = $base; $col && $post->newQueryWithoutScopes()->where($col, $slug)->exists(); $n++) {
            $slug = "{$base}-{$n}";
        }

        return $slug;
    }

    private function show(Model $p): array
    {
        $c = fn (string $field) => ($col = config("apexseo.columns.{$field}")) ? $p->{$col} : null;
        $slug = $c('slug');

        return [
            'id' => $p->getKey(),
            'title' => $c('title'),
            'slug' => $slug,
            'url' => url(strtr(config('apexseo.url'), ['{slug}' => (string) $slug, '{id}' => (string) $p->getKey()])),
            'status' => $c('status'),
            'published_at' => optional($c('published_at'))->toIso8601String() ?? $c('published_at'),
            'updated_at' => optional($p->updated_at)->toIso8601String(),
        ];
    }
}
