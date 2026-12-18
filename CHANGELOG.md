# Changelog

## 2.5.0

- Image library file manager (`media:write`, the ability uploads already use; no config change, tokens that can upload can manage). All under `media.path`, throttled `apexseo-media-write` (30/min per user), names re-made as URL-friendly slugs, a file keeps its extension: `POST /api/seo/media/folders` (`name`, optional `folder`), `PATCH /api/seo/media` (`path`, `name`; images and folders), `POST /api/seo/media/move` and `/copy` (`paths` <= 50 images, `to` = folder, '' = root; a taken name gets `-1`, `-2`), `POST /api/seo/media/delete` (`paths` <= 50 images or empty folders; a folder that is not empty is refused with 422). Every path is validated before anything is changed, so a bad entry in `paths` changes nothing. Root, hidden entries, `_thumbs`, non-image files and symlinks are never touched; a missing entry answers 422 (404 stays "route missing").
- In-use check: before deleting, renaming or moving an image (or renaming a folder that holds one), the connector looks for its path in the image, body and gallery columns of posts, categories and every configured content type (not trashed rows). If any is found it answers **409** `{message, used:[{path, name, used_by:[{type, id, title}] (<= 5), more}]}` and changes nothing; repeat with `force: true` to go ahead. Copy and new folder never ask.
- Internal: the library guards moved to `Support\MediaLibrary`; `ContentController::DEFAULT_COLUMNS` is public. Existing routes and responses are unchanged.
- Content API carries product spec sheets and galleries. `GET /content/{type}/{id}` now also returns `image_alt`, `specifications` (`[{label, value}]`) and `gallery` (public image URLs); `PATCH` accepts `specifications` (<= 500 rows, `label` <= 255, `value` <= 2000, tags stripped), `gallery` (<= 30 URLs of this site, stored as root-relative `/storage/...` paths like the host admin), `image_alt` (<= 255) and `category_id` (must exist; `null` clears). Each is optional per type: config `content.<type>.columns` keys `specifications` (default `specifications`), `gallery` (default `multiple_image`), `image_alt`, `category_id`; `null` or a missing table column = unsupported, and sending an unsupported field answers 422 naming the field (never ignored). A gallery URL on another host answers 422.
- New `POST /api/seo/content/{type}` (`content:write`) creates a draft (default) or published item: title, slug (made unique), content, meta, image, `image_alt`, `specifications`, `gallery`, `category_id`, `status`, optional `client_ref` (a retry returns the same item with 200). Sets `user_id` from the token's user when the column exists and records an `apexseo_refs` row (`post_key` = `{type}:{id}`). Needs a `title` and a `status` column; answers 201 with the GET-one payload.
- `publish_only_owned` now lets `PATCH /content/{type}/{id}` through for items ApexSEO created (a row in `apexseo_refs`) and still refuses all others.
- `GET /connector` (and `site` in `GET /me`) lists `content_types`: per type `label`, `create`, writable `fields` and `limits`, so the app can feature-detect.
- Gallery paths are hardened: a backslash, `//`, control character, `..` or percent-encoded slash/backslash (decoded in layers) in the stored path answers 422. Entries already on the item are kept in their stored form (CDN URL, bare path) when the app re-sends them as GET showed them; only new entries must be on this site.
- `GET /connector` is throttled (`apexseo-connector`, 30/min per IP) and its `content_types` is cached 10 minutes per content config (a table change shows after the cache expires or `php artisan cache:clear`).
- Unchanged: every existing route, ability and response field, and the MCP tools (content is not exposed there). No config change needed; no new migration.

## 2.4.0

- Scoped "cloud publish" token for the app's cloud publisher: `POST /api/seo/tokens/cloud` (current token needs `posts:publish`) revokes the user's previous tokens named `ApexSEO Cloud`, creates one with abilities `posts:draft` and `posts:publish` only, and returns `{token, abilities}`. `DELETE /api/seo/tokens/cloud` revokes them and returns `{revoked: n}`. `GET /connector` lists the new module `cloud_token`.
- The cloud token cannot mint tokens, read posts, edit (`PATCH`, MCP `update_post`), unpublish or delete posts, and cannot touch media, settings, users or categories. It publishes only posts ApexSEO created (a row in `apexseo_refs`).
- Unchanged: every existing route, ability and config key. No config change needed.

## 2.3.0

- Generic content API for models other than posts (products, static pages, projects…): `GET /api/seo/content` lists the configured types with totals; `GET /api/seo/content/{type}` lists items (`status`, `category_id`, `q` on title and slug, `page`, `per_page` ≤ 100, newest update first); `GET /api/seo/content/{type}/{id}` returns one with `content_html`; `PATCH /api/seo/content/{type}/{id}` updates title, slug, content, meta and image. Status never changes through this route, slugs stay unique, HTML is sanitized, `publish_only_owned` refuses it.
- New config `content`: one entry per type with `model`, `label`, `url` pattern and optional `columns` overrides (`null` = the table lacks that field). Defaults ship `product` (`App\Models\Product`, `/san-pham/{slug}`, title in `name`) and `page` (`App\Models\Page`, `/page/{slug}`); a type whose model class is missing is skipped.
- New abilities `content:read` (writer, editor, admin) and `content:write` (editor, admin). Hosts with a published `config/apexseo.php` must add them; existing tokens lack them, so sign the site account in again in the app.
- Categories now return their public `url` from the new `category_url` key (string, or array keyed by type plus `default`; `null` = no url).
- Unchanged: every existing route and response field.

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
