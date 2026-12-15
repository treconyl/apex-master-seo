# Changelog

## 2.1.0

- `POST /api/seo/media`: image upload (jpeg/png/webp/gif by real MIME, SVG rejected, size cap, random filename). REST-only (MCP cannot carry multipart).
- `POST /api/seo/preview` + signed `GET /seo-preview/{id}`: draft preview rendered with the host theme, noindex, never writes the DB.
- New abilities `media:write` and `posts:preview` (editor, admin). Hosts with a published `config/apexseo.php` must add them.
- New config keys: `media.*`, `preview_view`, `preview_layout`, `preview_section`, `preview_ttl_minutes`.

## 2.0.0

Initial v2 connector.
