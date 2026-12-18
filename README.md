# Apex SEO Master — Laravel connector

![PHP](https://img.shields.io/badge/PHP-%5E8.1-777BB4?logo=php&logoColor=white)
![Laravel](https://img.shields.io/badge/Laravel-10.20%E2%80%9313-FF2D20?logo=laravel&logoColor=white)
![Version](https://img.shields.io/badge/version-2.5.0-blue)
![License](https://img.shields.io/badge/license-proprietary-lightgrey)

**Tiếng Việt** · [English](#english)

Gói `treconyl/apex-master-seo` cho phép ứng dụng Apex SEO Master quản lý một website Laravel qua Laravel Sanctum: bài viết, danh mục, thư viện ảnh, xem trước bản nháp, người dùng, cài đặt an toàn, kiểm tra SEO và điểm cuối MCP.

## Tính năng

- **Bài viết**: liệt kê, xem, tạo (idempotent qua `client_ref`), sửa, đăng, gỡ, xoá mềm.
- **Danh mục**: liệt kê kèm `posts_count`, tạo, sửa (chặn vòng lặp cha-con), xoá (chặn khi còn con/bài).
- **Thư viện ảnh**: duyệt thư mục ảnh có sẵn của website, tải ảnh lên (jpeg/png/webp/gif).
- **Xem trước có chữ ký**: bản nháp hiển thị bằng giao diện của chính website, `noindex`, hết hạn, không ghi DB.
- **MCP**: JSON-RPC 2.0 (Streamable HTTP) với 13 tool, chỉ lộ tool mà token có quyền.
- **Người dùng & vai trò**: liệt kê, tạo, sửa, đặt lại mật khẩu; `super-admin` chỉ do `super-admin` quản lý.
- **Cài đặt & SEO**: đọc/ghi cài đặt trong whitelist, báo cáo sức khoẻ SEO.
- **Sanctum abilities**: mỗi vai trò (`writer`, `editor`, `admin`) nhận một bộ quyền, kiểm tra lại ở mọi request.

## Yêu cầu

| | Phiên bản |
|---|---|
| PHP | `^8.1` |
| Laravel (`illuminate/*`) | `^10.20 \| ^11 \| ^12 \| ^13` |
| `laravel/sanctum` | `^3.2 \| ^4.0` (`php artisan install:api`) |
| Model `User` | dùng trait `Laravel\Sanctum\HasApiTokens` |

## Cài đặt

1. Thêm kho Git vào `composer.json` của website:

   ```json
   "repositories": [
       { "type": "vcs", "url": "git@github.com:treconyl/apex-master-seo.git", "no-api": true }
   ]
   ```

2. Cài gói (service provider tự đăng ký):

   ```bash
   composer require treconyl/apex-master-seo
   ```

3. Xuất cấu hình, chạy migration (bảng `apexseo_refs`) và liên kết storage cho ảnh:

   ```bash
   php artisan vendor:publish --tag=apexseo-config
   php artisan migrate
   php artisan storage:link
   ```

4. Trong `config/apexseo.php`, khai báo **ai được đăng nhập** (mặc định từ chối tất cả, trả 403). Cách cấu hình đầu tiên được đặt sẽ quyết định:
   - `users`: `'admin@ten-mien.vn' => 'admin'`, `'bientap@ten-mien.vn' => 'editor'`, …
   - `role_resolver`: class có `__invoke($user)` trả `'admin' | 'editor' | 'writer'` hoặc `null`.
   - Gate `apexseo-login`: `Gate::define('apexseo-login', fn ($user) => $user->isSuperAdmin() ? 'admin' : null);`

5. Mở `GET https://ten-mien/api/seo/connector`: thấy `{"apexseo":2,"name":…,"modules":[…]}` là xong.

### Token cho ứng dụng Apex SEO Master

Trong ứng dụng, thêm website và đăng nhập bằng tài khoản đã khai báo ở bước 4. `POST /api/seo/login` cấp một Sanctum token mang đúng ability của vai trò; ứng dụng chỉ giữ token, không lưu mật khẩu. Thời hạn token theo `token_ttl_days`.

Token tạo tay (ví dụ qua `php artisan tinker`) cũng dùng được:

```php
$user->createToken('Apex SEO Master', ['posts:read', 'posts:draft', 'seo:read'])->plainTextToken;
```

Token `['*']` chỉ được chấp nhận khi `allow_wildcard_tokens = true` (mặc định).

### Thông số và bộ ảnh cho sản phẩm (2.5)

`GET /content/{type}/{id}` trả thêm `specifications` (`[{label, value}]`), `gallery` (danh sách URL ảnh), `image_alt`, `category_id`. `PATCH` và `POST /content/{type}` nhận cùng các trường: `specifications` tối đa 500 dòng (`label` ≤ 255, `value` ≤ 2000, bỏ thẻ HTML), `gallery` tối đa 30 ảnh của chính website (lưu dạng `/storage/...` như trang quản trị), `image_alt` ≤ 255, `category_id` phải tồn tại. Cột nằm trong `content.<loại>.columns` (`specifications`, `gallery` mặc định `multiple_image`, `image_alt`, `category_id`; `null` = loại này không có). Gửi trường không hỗ trợ trả 422 nêu tên trường; ảnh ở website khác trả 422. `GET /connector` có `content_types` liệt kê trường ghi được của từng loại. Không cần migration mới.

### Token đăng bài khi tắt máy (2.4)

Khi chủ website bật "Đăng khi tắt máy", ứng dụng gọi `POST /api/seo/tokens/cloud` (bằng token `editor`/`admin` đang đăng nhập) để lấy một token riêng tên `ApexSEO Cloud`, chỉ có `posts:draft` và `posts:publish`: tạo bài mới và đăng bài do Apex SEO Master tạo. Token này **không** đọc, sửa, gỡ hay xoá bài, không đụng tới ảnh, cài đặt, người dùng, danh mục và không tạo thêm token. Mỗi lần gọi lại sẽ thu hồi token `ApexSEO Cloud` cũ.

Thu hồi: tắt "Đăng khi tắt máy" trong ứng dụng (gọi `DELETE /api/seo/tokens/cloud`), hoặc xoá tay:

```php
$user->tokens()->where('name', 'ApexSEO Cloud')->delete();
```

## Cấu hình

`config/apexseo.php` (biến môi trường ghi trong ngoặc):

| Khoá | Mặc định | Ý nghĩa |
|---|---|---|
| `name` (`APEXSEO_NAME`) | `APP_NAME` | Tên website hiển thị trong ứng dụng |
| `user_model`, `role_model`, `post_model`, `category_model` | `App\Models\…` | Model của website |
| `users`, `role_resolver` | `[]`, `null` | Ai được đăng nhập (xem Cài đặt, bước 4) |
| `require_staff` | `true` | Bắt buộc là nhân viên khi model có `isStaff()`, `canAccessAdmin()`, `is_staff` hoặc `role` |
| `allow_wildcard_tokens` | `true` | Chấp nhận token thủ công `['*']` |
| `token_ttl_days` | `null` | Số ngày hết hạn token đăng nhập (`null` = không hết hạn) |
| `allow_null_status` | `false` | Coi `users.status = NULL` là đang hoạt động |
| `sanitize_html` | `true` | Lọc HTML bài viết/danh mục |
| `allow_hard_delete` | `false` | Cho xoá vĩnh viễn khi model không có `SoftDeletes` |
| `mcp.enabled`, `mcp.allowed_tools` | `true`, `null` | Bật/tắt `/mcp`, giới hạn danh sách tool |
| `media.disk` (`APEXSEO_MEDIA_DISK`) | `public` | Đĩa lưu ảnh |
| `media.path` (`APEXSEO_MEDIA_PATH`) | `images` | Thư mục gốc thư viện ảnh trên đĩa |
| `media.max_kb` | `5120` | Dung lượng ảnh tối đa (KB) |
| `preview_view` | `null` | View Blade nhận `$post`; `null` = tự dò `posts.show`, `post.show`, `blog.show`, `frontend.post.detail`, nếu không có thì dùng view có sẵn |
| `preview_layout`, `preview_section` | `null`, `content` | Layout và section cho view có sẵn |
| `preview_ttl_minutes` | `30` | Thời hạn link xem trước |
| `abilities` | xem Bảo mật | Quyền theo vai trò |
| `columns`, `status`, `category_columns`, `user_columns`, `user_values` | | Ánh xạ cột và giá trị của website |
| `default_category_id` (`APEXSEO_DEFAULT_CATEGORY_ID`) | `null` | Danh mục mặc định khi `category_id` là NOT NULL mà client không gửi |
| `publish_only_owned` | `false` | Chỉ cho sửa/đăng/gỡ/xoá bài do Apex SEO Master tạo |
| `url` | `/{slug}` | Mẫu URL công khai (`{slug}`, `{id}`); hoặc mảng theo `type` danh mục kèm `default` |
| `category_url` | `/chuyen-muc/{slug}` | Mẫu URL công khai của danh mục (chuỗi, hoặc mảng theo `type` kèm `default`; `null` = không trả url) |
| `content` | `product`, `page` | Các loại nội dung khác bài viết: mỗi loại có `model`, `label`, `url`, `columns` (ánh xạ cột, `null` = bảng không có cột đó). Loại có model không tồn tại sẽ bị bỏ qua |
| `settings.allowed_keys` | danh sách an toàn | Whitelist cài đặt; không bao giờ thêm khoá bí mật hay mã nhúng |

## API

Tiền tố `/api/seo`. Mọi route trừ `connector` và `login` cần Sanctum token.

| Method | Đường dẫn | Ability | Mục đích |
|---|---|---|---|
| GET | `/connector` | công khai | Nhận diện gói, tên site, danh sách module |
| POST | `/login` | công khai | Đăng nhập, nhận token |
| POST | `/logout` | token | Thu hồi token hiện tại |
| GET | `/ping`, `/me` | token | Kiểm tra token, thông tin tài khoản và vai trò |
| POST, DELETE | `/tokens/cloud` | `posts:publish` (POST) / token | Cấp / thu hồi token đăng khi tắt máy (`{token, abilities}` / `{revoked}`) |
| GET | `/posts` | `posts:read` | Danh sách bài (`status`, `category_id`, `q`, `page`, `per_page`) |
| GET | `/posts/{id}` | `posts:read` | Chi tiết bài |
| POST | `/posts` | `posts:draft` (+ `posts:publish` nếu `status=published`) | Tạo bài |
| PATCH | `/posts/{id}` | `posts:draft` (+ `posts:publish` với bài đã đăng hoặc đổi trạng thái) | Sửa bài |
| POST | `/posts/{id}/publish`, `/posts/{id}/unpublish` | `posts:publish` | Đăng / gỡ bài |
| DELETE | `/posts/{id}` | `posts:delete` | Xoá mềm |
| GET | `/media` | `media:read` | Thư mục con và ảnh của một thư mục (`folder`, `q`, `page`, `per_page` ≤ 100) |
| POST | `/media` | `media:write` | Tải ảnh lên (multipart `file`, `alt`, `folder`) |
| POST | `/media/folders` | `media:write` | Tạo thư mục (`name`, `folder` cha; tên được viết không dấu) (2.5) |
| PATCH | `/media` | `media:write` | Đổi tên ảnh hoặc thư mục (`path`, `name`, `force`); ảnh giữ đuôi tệp (2.5) |
| POST | `/media/move`, `/media/copy` | `media:write` | Di chuyển / sao chép tối đa 50 ảnh (`paths`, `to`, `force` khi di chuyển); tên trùng thêm `-1`, `-2` (2.5) |
| POST | `/media/delete` | `media:write` | Xoá tối đa 50 ảnh hoặc thư mục rỗng (`paths`, `force`). Ảnh đang dùng trong bài viết, sản phẩm, trang hay danh mục: trả 409 kèm danh sách, không đổi gì cho tới khi gửi lại với `force: true` (2.5) |
| POST | `/preview` | `posts:preview` | Tạo link xem trước bản nháp, trả `{url, expires_at}` |
| GET | `/seo-preview/{id}` | URL có chữ ký | Trang xem trước (ngoài tiền tố `/api/seo`) |
| GET | `/content` | `content:read` | Các loại nội dung đã cấu hình (sản phẩm, trang…) kèm số lượng |
| GET | `/content/{type}`, `/content/{type}/{id}` | `content:read` | Danh sách (`status`, `category_id`, `q`, `page`, `per_page` ≤ 100) / chi tiết kèm `content_html` |
| PATCH | `/content/{type}/{id}` | `content:write` | Sửa tiêu đề, slug, nội dung, meta, ảnh, `image_alt`, `specifications`, `gallery`, `category_id`; không bao giờ đổi trạng thái (2.5) |
| POST | `/content/{type}` | `content:write` | Tạo mới (nháp hoặc đã đăng) kèm thông số, bộ ảnh, danh mục (2.5) |
| GET | `/categories` | `categories:read` | Danh sách danh mục (`type`, `status`, `parent_id`, `q`) |
| POST, PATCH, DELETE | `/categories`, `/categories/{id}` | `categories:write` | Tạo / sửa / xoá danh mục |
| GET | `/roles`, `/users` | `users:read` | Vai trò, người dùng (`type`, `status`, `q`) |
| POST, PATCH | `/users`, `/users/{id}`, `/users/{id}/reset-password` | `users:write` (khách hàng) / `admins:manage` (nhân viên) | Tạo, sửa, đặt lại mật khẩu |
| GET | `/settings` | `settings:read` | Cài đặt trong whitelist |
| PATCH | `/settings` | `settings:write` | Ghi cài đặt trong whitelist, tự xoá cache |
| GET | `/health` | `seo:read` | Sức khoẻ SEO |
| POST | `/mcp` | token + ability của từng tool | MCP JSON-RPC 2.0 |

Tool MCP: `list_posts`, `get_post`, `create_post`, `update_post`, `publish_post`, `list_categories`, `create_category`, `list_users`, `create_user`, `get_settings`, `update_settings`, `seo_health`, `list_media`. Tải ảnh chỉ qua REST (MCP không truyền được tệp).

## Bảo mật

**Ability theo vai trò** (mặc định trong `abilities`):

| Vai trò | Ability |
|---|---|
| `writer` | `posts:read`, `posts:draft`, `categories:read`, `content:read`, `seo:read` |
| `editor` | `writer` + `posts:publish`, `posts:delete`, `posts:preview`, `media:read`, `media:write`, `categories:write`, `content:write`, `settings:read` |
| `admin` | `editor` + `users:read`, `users:write`, `admins:manage`, `settings:write` |

**Giới hạn tần suất**

| Limiter | Giới hạn |
|---|---|
| `apexseo-login` | 5/phút theo email + IP, 20/phút theo IP |
| `apexseo-api` | 120/phút theo tài khoản |
| `apexseo-mcp` | 60/phút theo tài khoản |
| `apexseo-upload` (`POST /media`, `POST /preview`) | 20/phút theo tài khoản |

**Kiểm tra ở mọi request**: chỉ nhận Sanctum `PersonalAccessToken` (không nhận cookie phiên web); tài khoản phải đang hoạt động, chưa xoá mềm, đã xác minh email (nếu dùng `MustVerifyEmail`) và là nhân viên khi `require_staff`. Vai trò được tính lại mỗi request; gỡ quyền, hạ cấp, khoá hoặc đặt lại mật khẩu thu hồi token ngay.

**Thư viện ảnh bị giới hạn trong `media.path`**:
- Từ chối (422) `..`, đoạn ẩn `.x`, đường dẫn tuyệt đối, `\`, NUL và ký tự điều khiển, ký tự ổ đĩa `:`, `%`, `?`, `#`, thư mục dài quá 255 ký tự.
- Symlink trỏ ra ngoài thư mục gốc bị bỏ qua khi liệt kê và bị từ chối khi tải lên.
- Tên tệp ngẫu nhiên; MIME đọc từ nội dung tệp, không tin phần mở rộng hay MIME do client gửi.
- **Không nhận SVG** khi tải lên (SVG có thể chứa script).

**Nội dung**: HTML được lọc (`sanitize_html`); trang xem trước luôn lọc HTML, gửi `noindex` và `no-store`. Trường URL/ảnh chỉ nhận `http://`, `https://` hoặc `/…`. Cài đặt có `type` là `password`, `secret`, `encrypted`, `token`, `script`, `code` luôn bị chặn.

## Nâng cấp

Website đang dùng tên gói cũ `apexseo/laravel-connector`:

```bash
composer remove apexseo/laravel-connector && composer require treconyl/apex-master-seo:^2.2
php artisan optimize:clear
```

`optimize:clear` xoá tên class provider cũ đã cache. Cấu hình, biến môi trường, route, ability và API không đổi; không cần sửa gì khác trên website. Gói mới khai báo `replace` cho tên cũ nên ràng buộc `apexseo/laravel-connector` hiện có vẫn được thoả.

Nếu website đã xuất `config/apexseo.php` từ trước, thêm `posts:preview`, `media:read`, `media:write`, `content:write` cho `editor` và `admin`, `content:read` cho cả ba vai trò, rồi đặt `media.path` và khai báo `content`, `category_url` nếu cần. Token cũ thiếu ability mới: đăng nhập lại tài khoản website trong ứng dụng.

## Kiểm thử

```bash
composer install
vendor/bin/phpunit
```

Cần extension `pdo_sqlite`, `fileinfo`, `gd`.

## Changelog & License

Lịch sử thay đổi: [CHANGELOG.md](CHANGELOG.md). Giấy phép: proprietary.

---

<a id="english"></a>

# Apex SEO Master — Laravel connector (English)

The `treconyl/apex-master-seo` package lets the Apex SEO Master app manage a Laravel site over Laravel Sanctum: posts, categories, image library, draft preview, users, whitelisted settings, SEO health and an MCP endpoint.

## Features

- **Posts**: list, show, create (idempotent via `client_ref`), update, publish, unpublish, soft delete.
- **Categories**: list with `posts_count`, create, update (parent cycles blocked), delete (blocked while children or posts remain).
- **Media library**: browse the site's existing image folder, upload jpeg/png/webp/gif.
- **Signed preview**: drafts rendered with the site's own theme, `noindex`, expiring, never written to the DB.
- **MCP**: JSON-RPC 2.0 (Streamable HTTP) with 13 tools; only tools the token may call are listed.
- **Users & roles**: list, create, update, reset password; `super-admin` accounts are managed only by a `super-admin`.
- **Settings & SEO**: read/write whitelisted settings, SEO health report.
- **Sanctum abilities**: each role (`writer`, `editor`, `admin`) maps to an ability set, re-checked on every request.

## Requirements

| | Version |
|---|---|
| PHP | `^8.1` |
| Laravel (`illuminate/*`) | `^10.20 \| ^11 \| ^12 \| ^13` |
| `laravel/sanctum` | `^3.2 \| ^4.0` (`php artisan install:api`) |
| `User` model | uses `Laravel\Sanctum\HasApiTokens` |

## Installation

1. Add the repository to the site's `composer.json`:

   ```json
   "repositories": [
       { "type": "vcs", "url": "git@github.com:treconyl/apex-master-seo.git", "no-api": true }
   ]
   ```

2. Require the package (the service provider is auto-discovered):

   ```bash
   composer require treconyl/apex-master-seo
   ```

3. Publish the config, run the migration (`apexseo_refs` table) and link storage for images:

   ```bash
   php artisan vendor:publish --tag=apexseo-config
   php artisan migrate
   php artisan storage:link
   ```

4. In `config/apexseo.php`, declare **who may sign in** (deny by default, 403). The first configured source decides: `users` (email => role), `role_resolver` (invokable returning `'admin' | 'editor' | 'writer'` or `null`), or the `apexseo-login` Gate.

5. `GET https://your-site/api/seo/connector` returns `{"apexseo":2,"name":…,"modules":[…]}` when it works.

### Token for the Apex SEO Master app

Add the site in the app and sign in with an account allowed in step 4. `POST /api/seo/login` issues a Sanctum token carrying the role's abilities; the app keeps the token, never the password. Lifetime follows `token_ttl_days`. A manual token also works:

```php
$user->createToken('Apex SEO Master', ['posts:read', 'posts:draft', 'seo:read'])->plainTextToken;
```

`['*']` tokens are accepted only while `allow_wildcard_tokens = true` (default).

### Cloud publish token (2.4)

With "publish while the app is closed" on, the app calls `POST /api/seo/tokens/cloud` (using the signed-in `editor`/`admin` token) to get a separate token named `ApexSEO Cloud` holding only `posts:draft` and `posts:publish`: it creates new posts and publishes posts ApexSEO created. It cannot read, edit, unpublish or delete posts, touch media, settings, users or categories, or mint further tokens. Calling again revokes the previous `ApexSEO Cloud` token.

Revoke it by turning the setting off in the app (`DELETE /api/seo/tokens/cloud`) or by hand: `$user->tokens()->where('name', 'ApexSEO Cloud')->delete();`

## Configuration

See the Vietnamese table above: keys, defaults and env vars (`APEXSEO_NAME`, `APEXSEO_MEDIA_DISK`, `APEXSEO_MEDIA_PATH`, `APEXSEO_DEFAULT_CATEGORY_ID`) are the same. Highlights: `media.path` (default `images`) is the library root, `media.max_kb` (5120) caps uploads, `preview_ttl_minutes` (30) bounds preview links, `url` maps public post URLs (string or array keyed by category type plus `default`), `category_url` does the same for categories, `content` declares other content types (products, pages…: `model`, `label`, `url`, `columns`), and `settings.allowed_keys` must never hold secrets or raw embeds.

## API

Prefix `/api/seo`; every route except `connector` and `login` needs a Sanctum token. Endpoints, abilities and purposes are listed in the Vietnamese API table above; `/content/{type}` reads, updates and (2.5, `POST`) creates items of configured non-post models (`content:read`, `content:write`; PATCH never changes status; POST makes a draft or published item) and carries `specifications`, `gallery`, `image_alt`, `category_id` where the table has the columns; `GET /connector` lists `content_types` for feature detection. MCP tools: `list_posts`, `get_post`, `create_post`, `update_post`, `publish_post`, `list_categories`, `create_category`, `list_users`, `create_user`, `get_settings`, `update_settings`, `seo_health`, `list_media`. Uploads are REST-only (MCP cannot carry files).

## Security

- **Abilities**: `writer` < `editor` < `admin` as in the table above.
- **Rate limits**: login 5/min per email+IP and 20/min per IP; API 120/min, MCP 60/min, upload and preview 20/min per account.
- **Every request**: Sanctum personal access tokens only (no web session cookies); account must be active, not soft-deleted, email-verified (with `MustVerifyEmail`) and staff when `require_staff`. Role is recomputed per request; demotion, deactivation or password reset revokes tokens at once.
- **Media confinement** to `media.path`: `..`, hidden `.x` segments, absolute paths, backslashes, NUL/control chars, drive letters, `%`, `?`, `#` and folders over 255 chars answer 422; symlinks leaving the root are skipped or refused; random filenames; MIME sniffed from the bytes.
- **No SVG** uploads.
- **Content**: HTML sanitized (`sanitize_html`); previews are always sanitized, `noindex`, `no-store`. URL fields accept only `http://`, `https://` or `/…`. Settings typed `password`, `secret`, `encrypted`, `token`, `script`, `code` are always blocked.

## Upgrading

Sites on the old package name `apexseo/laravel-connector`:

```bash
composer remove apexseo/laravel-connector && composer require treconyl/apex-master-seo:^2.2
php artisan optimize:clear
```

`optimize:clear` drops the cached provider class name. Config, env vars, routes, abilities and the API are unchanged; nothing else changes on the site. The package `replace`s the old name, so existing `apexseo/laravel-connector` constraints stay satisfied.

If the site published `config/apexseo.php` earlier, add `posts:preview`, `media:read`, `media:write` and `content:write` to `editor` and `admin`, `content:read` to all three roles, set `media.path`, and declare `content` and `category_url` where needed. Old tokens lack the new abilities: sign the site account in again in the app.

## Testing

```bash
composer install
vendor/bin/phpunit
```

Needs the `pdo_sqlite`, `fileinfo` and `gd` extensions.

## Changelog & License

See [CHANGELOG.md](CHANGELOG.md). License: proprietary.
