<?php

namespace Treconyl\ApexMasterSeo\Http\Controllers;

use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use Treconyl\ApexMasterSeo\Support\Authorizer;

class TokenController extends Controller
{
    private const ABILITIES = ['posts:draft', 'posts:publish'];

    public function __construct(private readonly Authorizer $auth) {}

    public function store(Request $request): array
    {
        $this->auth->can($request, 'posts:publish');
        abort_if($this->auth->isCloudToken($request), 403, 'Token đăng khi tắt máy không được tạo thêm token.');

        $user = $request->user();
        $user->tokens()->where('name', Authorizer::CLOUD_TOKEN)->delete();

        return [
            'token' => $user->createToken(Authorizer::CLOUD_TOKEN, self::ABILITIES)->plainTextToken,
            'abilities' => self::ABILITIES,
        ];
    }

    public function destroy(Request $request): array
    {
        $this->auth->requireToken($request);

        return ['revoked' => $request->user()->tokens()->where('name', Authorizer::CLOUD_TOKEN)->delete()];
    }
}
