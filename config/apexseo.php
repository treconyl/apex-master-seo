<?php

return [
    // Name the app shows for this site.
    'name' => env('APEXSEO_NAME', env('APP_NAME', 'Laravel')),

    // The model people sign in with; it must use Laravel\Sanctum\HasApiTokens.
    'user_model' => App\Models\User::class,

    // Who may sign in, deny by default. The first one set decides: `users`, else `role_resolver`, else Gate `apexseo-login`.
    // With none set, or a role missing from `abilities`, sign-in answers 403.
    'users' => [
        // 'owner@example.com' => 'admin',
    ],
    // Class with __invoke($user) returning a role (string or backed enum), or null to refuse.
    'role_resolver' => null,

    // Token abilities per role.
    'abilities' => [
        'writer' => ['posts:read', 'posts:draft'],
        'editor' => ['posts:read', 'posts:draft', 'posts:publish'],
        'admin' => ['posts:read', 'posts:draft', 'posts:publish'],
    ],

    // The post model and which of its columns hold each field; set a column to null when the table has none.
    'post_model' => App\Models\Post::class,
    'columns' => [
        'title' => 'title',
        'slug' => 'slug',
        'meta_description' => 'meta_description',
        'content_html' => 'content',
        'keyword' => 'keyword',
        'status' => 'status',
        'published_at' => 'published_at',
        'author' => 'user_id',
    ],
    'status' => ['draft' => 'draft', 'published' => 'published'],

    // Public post URL; {slug} and {id} are replaced.
    'url' => '/{slug}',
];
