# Changelog

## 2.2.1

- Package renamed to `treconyl/apex-master-seo`, namespace `Treconyl\ApexMasterSeo` (provider `Treconyl\ApexMasterSeo\ConnectorServiceProvider`). It `replace`s `apexseo/laravel-connector`, so existing constraints stay satisfied.
- Unchanged: config file and keys, env vars, routes and names, publish tags, abilities, API contract.
- Move a site: `composer remove apexseo/laravel-connector && composer require treconyl/apex-master-seo:^2.2`, then `php artisan optimize:clear` (cached provider class name).

## 2.2.0

- Shared image library: `GET /api/seo/media?folder=&page=&per_page=&q=` lists subfolders and image files under `media.path` (default now `images`, env `APEXSEO_MEDIA_PATH`); new ability `media:read` (editor, admin) and MCP tool `list_media`. Hosts with a published `config/apexseo.php` must add `media:read` and set `media.path`. Existing tokens lack `media:read`: sign the site account in again in the app to list media.
- `POST /api/seo/media` takes an optional `folder` (relative, created inside the root) and returns `path` relative to the root. Uploads no longer go to `apexseo/Y/m`.
- Path safety: `..`, hidden `.x` segments, absolute paths, backslashes, NUL, drive letters, `%`/`?`/`#`, folders over 255 chars and symlinks leaving the root answer 422.
- `url` config may be an array keyed by category type plus a `default` key, for sites whose public route depends on the category type; a string still works. Types are fetched once per page (no N+1).

## 2.1.0

- `POST /api/seo/media`: image upload (jpeg/png/webp/gif by real MIME, SVG rejected, size cap, random filename). REST-only (MCP cannot carry multipart).
- `POST /api/seo/preview` + signed `GET /seo-preview/{id}`: draft preview rendered with the host theme, noindex, never writes the DB.
- New abilities `media:write` and `posts:preview` (editor, admin). Hosts with a published `config/apexseo.php` must add them.
- New config keys: `media.*`, `preview_view`, `preview_layout`, `preview_section`, `preview_ttl_minutes`.

## 2.0.0

Initial v2 connector.
