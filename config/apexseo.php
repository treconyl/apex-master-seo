<?php

return [
    // Name the ApexSEO desktop app shows for this site.
    'name' => env('APEXSEO_NAME', env('APP_NAME', 'Laravel')),

    // Models used by this site. User model must use Laravel\Sanctum\HasApiTokens.
    'user_model' => App\Models\User::class,
    'role_model' => App\Models\Role::class,
    'post_model' => App\Models\Post::class,
    'category_model' => App\Models\Category::class,

    /*
    |--------------------------------------------------------------------------
    | Who may sign in (deny by default)
    |--------------------------------------------------------------------------
    | The first configured source decides: `users`, else `role_resolver`, else Gate `apexseo-login`.
    | With none set, or a role missing from `abilities`, sign-in answers 403.
    |
    | Example `role_resolver` for laravel-base / laravel-base-api:
    |   class ApexSeoRoleResolver {
    |       public function __invoke($user): ?string {
    |           if (method_exists($user, 'isStaff') && ! $user->isStaff()) return null;
    |           if (method_exists($user, 'isSuperAdmin') && $user->isSuperAdmin()) return 'admin';
    |           if (method_exists($user, 'hasRole') && $user->hasRole('admin')) return 'admin';
    |           if (method_exists($user, 'canAccessAdmin') && $user->canAccessAdmin()) return 'editor';
    |           return null;
    |       }
    |   }
    */
    'users' => [
        // 'owner@example.com' => 'admin',
    ],
    'role_resolver' => null,

    // When the User model defines isStaff(), canAccessAdmin(), or an is_staff/role column, require staff status.
    'require_staff' => true,

    // Keep legacy manual Sanctum ['*'] tokens working by default; set false to require explicit token abilities.
    'allow_wildcard_tokens' => true,

    // Optional login token lifetime in days (null = never expires).
    'token_ttl_days' => null,

    // Fail closed when users.status is NULL; set true only if your schema treats NULL status as active.
    'allow_null_status' => false,

    // Sanitize incoming post/category HTML content; set false only if the host runs its own HTML purifier.
    'sanitize_html' => true,

    // Refuse permanent deletion when a model lacks SoftDeletes and deleted_at; set true to allow hard deletes.
    'allow_hard_delete' => false,

    // MCP JSON-RPC endpoint controls (set allowed_tools to an array of tool names to restrict exposed tools).
    'mcp' => [
        'enabled' => true,
        'allowed_tools' => null,
    ],

    // GET/POST /api/seo/media: images only (real MIME via finfo; SVG is always rejected).
    'media' => [
        'disk' => env('APEXSEO_MEDIA_DISK', 'public'),
        // Library root on the disk: the folder the site's admin already uses. Uploads land in {path}/{folder}/{random}.{ext}.
        'path' => env('APEXSEO_MEDIA_PATH', 'images'),
        'max_kb' => 5120,
    ],

    // Draft preview (POST /api/seo/preview -> signed GET /seo-preview/{id}).
    // preview_view: host Blade view receiving $post (unsaved model); null = auto-detect posts.show, post.show, blog.show, frontend.post.detail, else built-in.
    'preview_view' => null,
    // Built-in view only: layout to extend (e.g. 'layouts.app') and the section name that holds page content.
    'preview_layout' => null,
    'preview_section' => 'content',
    'preview_ttl_minutes' => 30,

    // Token abilities granted per connector role.
    'abilities' => [
        'writer' => [
            'posts:read',
            'posts:draft',
            'categories:read',
            'content:read',
            'seo:read',
        ],
        'editor' => [
            'posts:read',
            'posts:draft',
            'posts:publish',
            'posts:delete',
            'posts:preview',
            'media:read',
            'media:write',
            'categories:read',
            'categories:write',
            'content:read',
            'content:write',
            'settings:read',
            'seo:read',
        ],
        'admin' => [
            'posts:read',
            'posts:draft',
            'posts:publish',
            'posts:delete',
            'posts:preview',
            'media:read',
            'media:write',
            'categories:read',
            'categories:write',
            'content:read',
            'content:write',
            'users:read',
            'users:write',
            'admins:manage',
            'settings:read',
            'settings:write',
            'seo:read',
        ],
    ],

    // Post column mapping (set any missing column to null).
    'columns' => [
        'title' => 'title',
        'slug' => 'slug',
        'content_html' => 'content',
        'meta_title' => 'meta_title',
        'meta_description' => 'meta_description',
        'meta_keywords' => 'meta_keywords',
        'keyword' => 'meta_keywords',
        'category_id' => 'category_id',
        'image' => 'image',
        'status' => 'status',
        'published_at' => 'published_at',
        'author' => 'user_id',
    ],
    'status' => [
        'draft' => 'draft',
        'published' => 'published',
    ],
    // Optional fallback category ID when posts.category_id is NOT NULL and caller omits category_id.
    'default_category_id' => env('APEXSEO_DEFAULT_CATEGORY_ID'),
    // Set true to restrict update/publish/unpublish/delete to posts originally created via ApexSEO (v1 strict mode).
    'publish_only_owned' => false,
    // Public post URL template; {slug} and {id} are replaced. Use an array keyed by category type
    // when routes differ per type: ['post' => '/bai-viet/{slug}', 'product' => '/san-pham/{slug}', 'default' => '/{slug}'].
    'url' => '/{slug}',

    // Public category URL; {slug} and {id} are replaced. A string, or an array keyed by category type with a `default` key.
    // null = the connector returns no category URL. Default matches the laravel-base route `chuyen-muc/{slug}`.
    'category_url' => '/chuyen-muc/{slug}',

    // Other content models listed by GET /api/seo/content, edited by PATCH and created by POST /api/seo/content/{type}.
    // A type whose model class does not exist is skipped. `columns` overrides only the fields that differ from:
    // title, slug, content_html=>content, meta_title, meta_description, meta_keywords, category_id, image, status, published_at,
    // specifications, gallery=>multiple_image, image_alt, author=>user_id
    // (specifications and gallery use the model's own array cast, or a JSON string column when it has none)
    // (set a field to null when the table lacks it). Defaults match the laravel-base template.
    'content' => [
        'product' => [
            'model' => 'App\Models\Product',
            'label' => 'Sản phẩm',
            'url' => '/san-pham/{slug}',
            'columns' => ['title' => 'name'],
        ],
        'page' => [
            'model' => 'App\Models\Page',
            'label' => 'Trang',
            'url' => '/page/{slug}',
            'columns' => ['category_id' => null],
        ],
    ],

    // Category column mapping.
    'category_columns' => [
        'name' => 'name',
        'slug' => 'slug',
        'type' => 'type',
        'parent_id' => 'parent_id',
        'description' => 'description',
        'image' => 'image',
        'content' => 'content',
        'meta_title' => 'meta_title',
        'meta_keywords' => 'meta_keywords',
        'meta_description' => 'meta_description',
        'status' => 'status',
        'author' => 'user_id',
    ],

    // User column & value mapping (supports both is_staff and role-column schemas).
    'user_columns' => [
        'name' => 'name',
        'username' => 'username',
        'email' => 'email',
        'password' => 'password',
        'phone' => 'phone',
        'status' => 'status',
        'is_staff' => 'is_staff',
        'role' => 'role',
    ],
    'user_values' => [
        'active' => 'active',
        'staff' => 'staff',
        'user' => 'user',
        'admin_roles' => ['super-admin', 'superadmin', 'admin', 'editor'],
        'default_customer_role' => 'user',
        'default_staff_role' => 'admin',
        'super_admin_roles' => ['super-admin', 'superadmin'],
    ],

    // Whitelisted site settings in `setting_fields`. NEVER add secrets, tokens, passwords, or raw scripts here.
    'settings' => [
        'table' => 'setting_fields',
        'key_column' => 'slug',
        'value_column' => 'value',
        'cache_keys' => ['settings', 'settings.flat', 'site-info'],
        'allowed_keys' => [
            'site_name',
            'site_description',
            'site_keywords',
            'site_logo',
            'site_logo_dark',
            'favicon',
            'site_address',
            'address',
            'site_phone',
            'contact_phone',
            'site_email',
            'contact_email',
            'site_website',
            'language',
            'business_hours',
            // 'google_maps' intentionally omitted (raw embed HTML / stored XSS risk).
            'site_is_public',
            'store_status',
            'social_facebook',
            'social_instagram',
            'social_twitter',
            'social_linkedin',
            'social_youtube',
            'social_tiktok',
            'social_zalo',
            'social_pinterest',
            'social_reddit',
            'ga_property_id',
            'gsc_site_url',
            'google_site_verification',
        ],
    ],
];
