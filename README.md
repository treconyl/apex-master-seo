# Bộ kết nối ApexSEO cho Laravel

Gói `apexseo/laravel-connector` cho app ApexSEO đăng nhập bằng tài khoản của website (Sanctum) rồi đọc, tạo bản nháp và đăng bài. App không lưu mật khẩu, chỉ giữ mã đăng nhập do website cấp.

Cần: Laravel 10.20 trở lên (10, 11, 12, 13), PHP 8.1+, Sanctum đã cài (Laravel 11 trở lên: `php artisan install:api`), model `User` dùng trait `Laravel\Sanctum\HasApiTokens`.

## Cài

1. Chép thư mục `connector/laravel` vào dự án (ví dụ `packages/apexseo-connector`) hoặc đẩy lên một kho Git riêng.
2. Thêm vào `composer.json` của website:

   ```json
   "repositories": [
       { "type": "path", "url": "packages/apexseo-connector" }
   ]
   ```

   Dùng kho Git thì thay bằng `{ "type": "vcs", "url": "git@github.com:ten-ban/apexseo-connector.git" }`.
3. `composer require apexseo/laravel-connector:@dev`
4. `php artisan vendor:publish --tag=apexseo-config` rồi sửa `config/apexseo.php`: đặt `post_model` đúng model bài viết, và **phải chỉ rõ ai được đăng nhập** (xem dưới). Chưa chỉ thì mọi lần đăng nhập đều bị từ chối (403).
5. `php artisan migrate` (tạo bảng `apexseo_refs` ghi các bài do app tạo, trên cùng kết nối CSDL với `post_model`).
6. Mở `https://ten-mien/api/seo/connector`, thấy `{"apexseo":1,...}` là xong.

## Ai được đăng nhập

Mặc định không ai được. Chọn **một** trong ba cách; cách đặt trước trong danh sách này quyết định:

1. `users`: liệt kê email và vai trò, ví dụ `'users' => ['chu@ten-mien.vn' => 'admin', 'bientap@ten-mien.vn' => 'writer']`.
2. `role_resolver`: một class có `__invoke($user)` trả về vai trò (chuỗi hoặc enum) hoặc `null` để từ chối.
3. Gate `apexseo-login` trong `AppServiceProvider`: `Gate::define('apexseo-login', fn ($user) => $user->is_admin ? 'admin' : null);` (Gate trả `true`, kể cả qua `Gate::before` cho super-admin, được tính là `admin`).

Vai trò rỗng, `null` hay không có trong `abilities` thì bị từ chối. User chưa xác minh email (model có `MustVerifyEmail`) cũng bị từ chối. Vai trò được kiểm tra lại ở mỗi lần gọi, nên đổi hoặc gỡ vai trò có hiệu lực ngay.

## Cấu hình (`config/apexseo.php`)

| Khoá | Ý nghĩa |
|---|---|
| `name` | Tên website hiện trong app (mặc định `APP_NAME`). |
| `user_model` | Model đăng nhập, mặc định `App\Models\User`. |
| `users`, `role_resolver` | Ai được đăng nhập, xem trên. |
| `abilities` | Quyền theo vai trò: `writer` đọc và gửi nháp; `editor`, `admin` thêm quyền đăng. |
| `post_model` | Model bài viết, mặc định `App\Models\Post`. |
| `columns` | Cột tương ứng: `title`, `slug`, `meta_description`, `content_html`, `keyword`, `status`, `published_at`, `author`. Bảng không có cột nào thì đặt `null`. |
| `status` | Giá trị cột trạng thái cho bản nháp và bài đã đăng. |
| `url` | Đường dẫn công khai của bài, `{slug}` và `{id}` được thay. |

## Endpoint

| Endpoint | Quyền |
|---|---|
| `GET /api/seo/connector` | công khai |
| `POST /api/seo/login` `{email, password, device_name}` | công khai; tối đa 5 lần/phút cho mỗi email và IP, 20 lần/phút cho mỗi IP |
| `POST /api/seo/logout` | token |
| `GET /api/seo/ping` | token |
| `POST /api/seo/posts` `{client_ref, title, slug, meta_description, content_html, keyword}` | `posts:draft`; gửi lại cùng `client_ref` thì trả bài đã tạo, không tạo trùng |
| `POST /api/seo/posts/{id}/publish` | `posts:publish`; chỉ bài do app tạo |

Bản nháp tạo bằng bộ kết nối phiên bản trước (chưa có `client_ref`) không đăng được; xoá và tạo lại từ app.

Chỉ token do `login` cấp mới gọi được các endpoint bài viết (cookie đăng nhập web không được). Thu hồi quyền của app: xoá token tên `ApexSEO` trong bảng `personal_access_tokens`.
