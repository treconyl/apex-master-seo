<?php

namespace Treconyl\ApexMasterSeo\Http\Controllers;

use Treconyl\ApexMasterSeo\Support\Authorizer;
use Treconyl\ApexMasterSeo\Support\ModelSchema;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Laravel\Sanctum\PersonalAccessToken;
use RuntimeException;

class AuthController extends Controller
{
    // Cost 12 sets the timing; the checksum is not one bcrypt can output, so no password ever matches it.
    // shortcut: matches bcrypt cost 12 (Laravel 11+ default) only, change the cost digits on a site with other rounds or Argon
    private const DUMMY_HASH = '$2y$12$ApexSeoDummySaltNevereThisHashNeverMatchesAnyPassword';

    public function __construct(private readonly Authorizer $auth) {}

    public function connector(): array
    {
        $modules = Authorizer::MODULES;
        if (! config('apexseo.mcp.enabled', true)) {
            $modules = array_values(array_diff($modules, ['mcp']));
        }

        try {
            // Cached 10 min per content config: the public probe must not list table schemas on every hit.
            $types = Cache::remember('apexseo.content_types.'.md5((string) json_encode(config('apexseo.content'))), 600, fn () => ContentController::capabilities());
        } catch (\Throwable) { // unreachable database must not break the public probe
            $types = [];
        }

        return [
            'apexseo' => 2,
            'name' => config('apexseo.name'),
            'modules' => $modules,
            'content_types' => $types === [] ? (object) [] : $types,
        ];
    }

    public function login(Request $request)
    {
        $data = $request->validate([
            'email' => 'required|email|max:255',
            'password' => 'required|string|max:255',
            'device_name' => 'sometimes|required|string|max:100',
        ]);

        $email = trim($data['email']);
        $userModel = ModelSchema::modelInstance('user_model', 'User');
        $emailCol = ModelSchema::col('user_columns', 'email') ?? 'email';
        $user = $userModel->newQuery()->where($emailCol, $email)->first()
            ?? ($email !== Str::lower($email) ? $userModel->newQuery()->where($emailCol, Str::lower($email))->first() : null);

        $hashed = $this->passwordHash($user);
        try {
            $validPassword = Hash::check($data['password'], $hashed ?? self::DUMMY_HASH);
        } catch (RuntimeException) {
            password_verify($data['password'], self::DUMMY_HASH);
            $validPassword = false;
        }

        if (! $user || $hashed === null || ! $validPassword) {
            return response()->json(['message' => 'Invalid credentials.'], 401);
        }

        $role = $this->auth->role($user);
        if (! $role || ! $this->auth->eligible($user)) {
            return response()->json(['message' => 'This account cannot use ApexSEO.'], 403);
        }

        $abilities = array_values((array) config("apexseo.abilities.{$role}", []));
        $deviceName = $data['device_name'] ?? 'ApexSEO';
        $ttlDays = config('apexseo.token_ttl_days');
        $expiresAt = (is_numeric($ttlDays) && (int) $ttlDays > 0) ? now()->addDays((int) $ttlDays) : null;

        return [
            'token' => $user->createToken($deviceName, $abilities, $expiresAt)->plainTextToken,
            'abilities' => $abilities,
            'user' => [
                'id' => $user->getKey(),
                'name' => $this->userAttr($user, 'name', ''),
                'email' => $this->userAttr($user, 'email', $email),
                'role' => $role,
            ],
        ];
    }

    public function logout(Request $request)
    {
        $token = $request->user()?->currentAccessToken();
        if ($token instanceof PersonalAccessToken) {
            $token->delete();
        }

        return response()->noContent();
    }

    public function ping(Request $request): array
    {
        $role = $this->auth->requireToken($request);

        return [
            'ok' => true,
            'apexseo' => 2,
            'name' => config('apexseo.name'),
            'role' => $role,
            'abilities' => $this->auth->effectiveAbilities($request, $role),
        ];
    }

    public function me(Request $request): array
    {
        $role = $this->auth->requireToken($request);
        $user = $request->user();
        $statusCol = ModelSchema::col('user_columns', 'status');

        return [
            'user' => [
                'id' => $user->getKey(),
                'name' => $this->userAttr($user, 'name', ''),
                'email' => $this->userAttr($user, 'email', ''),
                'role' => $role,
                'is_staff' => $this->auth->isStaff($user),
                'status' => ($user instanceof Model && $statusCol) ? ModelSchema::scalarAttr($user, $statusCol) : null,
                'roles' => $this->auth->userRoleSlugs($user),
            ],
            'abilities' => $this->auth->effectiveAbilities($request, $role),
            'site' => $this->connector(),
        ];
    }

    private function passwordHash(?Model $user): ?string
    {
        if (! $user) {
            return null;
        }
        $pwCol = ModelSchema::col('user_columns', 'password');
        $raw = ($pwCol && $pwCol !== 'password' && ModelSchema::hasColumn($user, $pwCol))
            ? $user->getAttribute($pwCol)
            : $user->getAuthPassword();

        return is_string($raw) && $raw !== '' ? $raw : null;
    }

    private function userAttr(mixed $user, string $field, mixed $fallback): mixed
    {
        $col = ModelSchema::col('user_columns', $field) ?? $field;
        if ($user instanceof Model && ModelSchema::hasColumn($user, $col)) {
            return ModelSchema::scalarAttr($user, $col) ?? $fallback;
        }

        return $user->{$field} ?? $fallback;
    }
}
