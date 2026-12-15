# Bộ kết nối ApexSEO v2 cho Laravel

Gói `apexseo/laravel-connector` kết nối ứng dụng ApexSEO với mọi website Laravel (bao gồm `laravel-base` và `laravel-base-api`) qua Laravel Sanctum: quản lý bài viết, danh mục, người dùng/vai trò, cài đặt an toàn (whitelist), kiểm tra sức khoẻ SEO và điểm cuối MCP (JSON-RPC 2.0).

Yêu cầu: Laravel 10.20–13, PHP 8.1+, Laravel Sanctum 3.2/4 (`php artisan install:api`), model `User` dùng trait `Laravel\Sanctum\HasApiTokens`.

## Cài đặt nhanh

1. Chép thư mục `connector/laravel` vào dự án (ví dụ `packages/apexseo-connector`) hoặc trỏ tới kho Git riêng.
2. Thêm repository vào `composer.json` của website:

   ```json
   "repositories": [
       { "type": "path", "url": "packages/apexseo-connector" }
   ]
   ```

3. Cài gói:

   ```bash
   composer require apexseo/laravel-connector:@dev
   ```

4. Xuất cấu hình và chạy migration:

   ```bash
   php artisan vendor:publish --tag=apexseo-config
   php artisan migrate
   ```

5. Mở `config/apexseo.php` và **chỉ rõ ai được phép đăng nhập** (mặc định từ chối tất cả — trả 403).
6. Kiểm tra `GET https://ten-mien/api/seo/connector` trả `{"apexseo":2,"name":...,"modules":[...]}` là hoàn tất.

## Phân quyền đăng nhập (Deny-by-default)

Chọn **một** trong ba cách (cách đầu tiên được cấu hình sẽ quyết định):

1. `users`: khai báo trực tiếp email → vai trò:
   ```php
   'users' => [
       'admin@ten-mien.vn' => 'admin',
       'bientap@ten-mien.vn' => 'editor',
       'ctv@ten-mien.vn' => 'writer',
   ],
   ```
2. `role_resolver`: trỏ tới class có `__invoke($user)` trả về `'admin' | 'editor' | 'writer'` (hoặc BackedEnum) hay `null` để từ chối. Phù hợp với `laravel-base` / `laravel-base-api` dùng `isStaff()`, `isSuperAdmin()`, `canAccessAdmin()`, `roles()`.
3. Gate `apexseo-login` trong `AppServiceProvider`:
   ```php
   Gate::define('apexseo-login', fn ($user) => $user->isSuperAdmin() ? 'admin' : null);
   ```

Kiểm tra bảo mật bắt buộc ở mọi request:
- Chỉ chấp nhận Sanctum `PersonalAccessToken` (từ chối cookie phiên web). Đặt `'allow_wildcard_tokens' => false` nếu muốn từ chối token thủ công có ability `['*']`.
- Tài khoản phải đang `active` (cột `status` NULL bị từ chối mặc định trừ khi bật `allow_null_status`), chưa bị xoá mềm, đã xác minh email (nếu dùng `MustVerifyEmail`) và là `staff` (hỗ trợ cả cột `is_staff` dạng enum/boolean lẫn cột `role` khi `require_staff => true`).
- Vai trò và ability được kiểm tra lại trực tiếp ở mỗi request; gỡ quyền, hạ cấp, vô hiệu hoá hoặc đặt lại mật khẩu sẽ thu hồi Sanctum token và xoay `remember_token` ngay.
- Tài khoản `super-admin` chỉ có thể bị chỉnh sửa hoặc đặt lại mật khẩu bởi một `super-admin` khác.
- Nội dung HTML bài viết/danh mục được làm sạch mặc định (`sanitize_html => true`) và các trường URL/ảnh chỉ chấp nhận `http://`, `https://` hoặc đường dẫn tương đối `/...`.

## Vai trò & Quyền (`abilities`)

| Vai trò | Quyền mặc định |
|---|---|
| `writer` | `posts:read`, `posts:draft`, `categories:read`, `seo:read` |
| `editor` | Toàn bộ quyền `writer` + `posts:publish`, `posts:delete`, `categories:write`, `settings:read` |
| `admin` | Toàn bộ quyền `editor` + `users:read`, `users:write`, `admins:manage`, `settings:write` |

## Danh sách Endpoint (`/api/seo/...`)

| Nhóm | Endpoint | Quyền |
|---|---|---|
| Xác thực | `GET /connector` | Công khai (`apexseo: 2`, `modules`) |
| | `POST /login` | Công khai; giới hạn 5/phút theo email+IP, 20/phút theo IP |
| | `POST /logout`, `GET /ping`, `GET /me` | Sanctum token hợp lệ (REST giới hạn 120/phút) |
| Bài viết | `GET /posts` (`status`, `category_id`, `q`, `page`, `per_page`) | `posts:read` (chỉ kèm `author.email` khi có `users:read`) |
| | `GET /posts/{id}` | `posts:read` |
| | `POST /posts` (hỗ trợ `client_ref` idempotent) | `posts:draft` (+ `posts:publish` nếu `status=published`) |
| | `PATCH /posts/{id}` | `posts:draft` (+ `posts:publish` khi sửa bài đã đăng hoặc đăng/gỡ bài) |
| | `POST /posts/{id}/publish`, `POST /posts/{id}/unpublish` | `posts:publish` |
| | `DELETE /posts/{id}` (xoá mềm; từ chối xoá cứng nếu thiếu `deleted_at`) | `posts:delete` |
| Danh mục | `GET /categories` (`type`, `status`, `parent_id`, `q`, tối đa 500, kèm `posts_count`) | `categories:read` |
| | `POST /categories`, `PATCH /categories/{id}` (chặn vòng lặp cha-con), `DELETE /categories/{id}` (chặn xoá nếu còn danh mục con/bài viết) | `categories:write` |
| Người dùng | `GET /roles` (tối đa 200), `GET /users` (`type=staff\|user`, `status`, `q`) | `users:read` |
| | `POST /users`, `PATCH /users/{id}`, `POST /users/{id}/reset-password` | `users:write` (khách hàng) hoặc `admins:manage` (nhân viên / gán vai trò); `super-admin` chỉ do `super-admin` quản lý |
| Cài đặt & SEO | `GET /settings` | `settings:read` (chỉ trả key trong `settings.allowed_keys`, chặn các type nhạy cảm) |
| | `PATCH /settings` | `settings:write` (từ chối key ngoài whitelist, type nhạy cảm & giá trị/URL không hợp lệ; tự xoá cache) |
| | `GET /health` | `seo:read` (chỉ trả mục `users` khi có thêm `users:read`) |
| Media | `GET /media` (`folder`, `q`, `page`, `per_page` tối đa 100): thư mục con + ảnh của một thư mục trong thư viện chung (`media.path`, mặc định `images`) | `media:read` (editor trở lên; MCP tool `list_media`) |
| | `POST /media` (multipart `file`, `alt`, `folder` tuỳ chọn; jpeg/png/webp/gif, mặc định tối đa 5 MB, từ chối SVG; 20/phút); `path` trả về tính từ thư mục gốc thư viện | `media:write` (editor trở lên). Chỉ REST: MCP không truyền được tệp nên không có tool `upload_media` |
| Xem trước | `POST /preview` (`title`, `content`, `image`, `category_id`, `meta_title`, `meta_description`) trả `{url, expires_at}`; `GET /seo-preview/{id}` (URL ký, hết hạn 30 phút, `noindex`, `no-store`, không ghi DB) | `posts:preview` (editor trở lên) |
| MCP | `POST /mcp` (JSON-RPC 2.0 Streamable HTTP, giới hạn 60/phút) | Sanctum token + ability tương ứng từng tool (`mcp.enabled` / `mcp.allowed_tools`) |

## MCP Tools (`POST /api/seo/mcp`)

Hỗ trợ `initialize`, `notifications/initialized`, `ping`, `tools/list` (chỉ liệt kê tool mà token có quyền gọi), `tools/call` cho 12 tool:
`list_posts`, `get_post`, `create_post`, `update_post`, `publish_post`, `list_categories`, `create_category`, `list_users`, `create_user`, `get_settings`, `update_settings`, `seo_health`.

## Ghi chú cấu hình quan trọng

- `url`: mẫu URL công khai của bài (`{slug}`, `{id}`). Có thể là chuỗi, hoặc mảng theo `type` của danh mục, `default` dùng khi không rõ loại: `'url' => ['post' => '/bai-viet/{slug}', 'product' => '/san-pham/{slug}', 'default' => '/{slug}']`.
- `default_category_id`: đặt ID danh mục mặc định nếu bảng `posts` yêu cầu `category_id NOT NULL` mà client cũ (v1) không gửi `category_id`.
- `publish_only_owned`: mặc định `false` ở v2 để quản lý mọi bài viết; đặt `true` nếu chỉ muốn cho phép cập nhật/đăng/gỡ/xoá các bài tạo từ ApexSEO.
- `allow_wildcard_tokens`: mặc định `true` để tương thích token Sanctum thủ công (`['*']`); đặt `false` để buộc token phải khai báo ability tường minh.
- `token_ttl_days`: số ngày hết hạn token khi đăng nhập qua `/login` (`null` = không tự hết hạn).
- `sanitize_html`: mặc định `true` để lọc thẻ/thuộc tính/URI nguy hiểm khỏi HTML; đặt `false` nếu website đã chạy bộ lọc HTML riêng.
- `allow_hard_delete`: mặc định `false` (từ chối xoá vĩnh viễn nếu model không có `SoftDeletes` hoặc cột `deleted_at`).
- `mcp.enabled` / `mcp.allowed_tools`: bật/tắt điểm cuối `/mcp` hoặc giới hạn danh sách tool được phép gọi.
- `settings.allowed_keys`: tuyệt đối không thêm khoá bí mật (`secret`, `token`, `password`, `credentials`) hoặc trường nhúng HTML/script thô (như `google_maps`) vào whitelist. Các dòng có `type` thuộc `password`, `secret`, `encrypted`, `token`, `script`, `code` luôn bị chặn.

## Media & xem trước (v2.1)

- Chạy `php artisan storage:link` để ảnh trên đĩa `public` truy cập được. Đổi đĩa/đường dẫn/dung lượng ở `media.disk`, `media.path`, `media.max_kb`.
- Nếu đã publish `config/apexseo.php` từ v2.0, hãy thêm ability `posts:preview` và `media:write` cho `editor` và `admin`.
- Xem trước dùng view của website: `preview_view` (hoặc tự dò `posts.show`, `post.show`, `blog.show`, `frontend.post.detail`) nhận biến `$post` (model chưa lưu) và `$category`. View lỗi thì dùng view tối giản có sẵn, có thể `extends` layout qua `preview_layout` + `preview_section`.
- Route `/seo-preview/{id}` cần cache hoạt động giữa các request (không dùng driver `array`). Nội dung luôn được lọc HTML kể cả khi `sanitize_html=false`.
- Chạy test: `composer install && vendor/bin/phpunit`.
