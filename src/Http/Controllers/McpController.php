<?php

namespace Treconyl\ApexMasterSeo\Http\Controllers;

use Treconyl\ApexMasterSeo\Support\Authorizer;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;

class McpController extends Controller
{
    public function __construct(
        private readonly Authorizer $auth,
        private readonly PostController $posts,
        private readonly CategoryController $categories,
        private readonly UserController $users,
        private readonly SettingController $settings,
        private readonly MediaController $media,
    ) {}

    public function handle(Request $request)
    {
        $this->auth->requireToken($request);
        abort_unless(config('apexseo.mcp.enabled', true), 404, 'MCP endpoint is disabled.');

        $body = $request->json()->all();
        $rawId = $body['id'] ?? null;
        $id = (is_string($rawId) || is_int($rawId) || is_float($rawId)) ? $rawId : null;
        $method = $body['method'] ?? null;

        if (($body['jsonrpc'] ?? null) !== '2.0' || ! is_string($method) || $method === '') {
            return $this->rpcError($id, -32600, 'Invalid JSON-RPC 2.0 request.');
        }

        if ($method === 'notifications/initialized') {
            return response()->noContent(202);
        }

        $params = is_array($body['params'] ?? null) ? $body['params'] : [];

        return match ($method) {
            'initialize' => $this->rpcResult($id, [
                'protocolVersion' => '2025-03-26',
                'capabilities' => ['tools' => ['listChanged' => false]],
                'serverInfo' => [
                    'name' => 'apexseo-laravel-connector',
                    'version' => '2.5.0',
                ],
            ]),
            'ping' => $this->rpcResult($id, (object) []),
            'tools/list' => $this->rpcResult($id, ['tools' => $this->permittedTools($request)]),
            'tools/call' => $this->callTool($request, $id, $params),
            default => $this->rpcError($id, -32601, 'Method not found: '.Str::limit($method, 64, '...')),
        };
    }

    private function callTool(Request $request, mixed $id, array $params): JsonResponse
    {
        $name = $params['name'] ?? null;
        $args = isset($params['arguments']) && is_array($params['arguments']) ? $params['arguments'] : [];
        $tools = $this->enabledTools();

        if (! is_string($name) || ! isset($tools[$name])) {
            return $this->rpcError($id, -32602, 'Unknown tool.');
        }

        try {
            $this->auth->can($request, $tools[$name]['ability']);
            $raw = $this->dispatchTool($request, $name, $args);

            if ($raw instanceof JsonResponse) {
                $data = $raw->getData(true);
                if ($raw->getStatusCode() >= 400) {
                    $msg = is_array($data) && is_string($data['message'] ?? null) ? $data['message'] : 'Request failed.';
                    if ($raw->getStatusCode() === 403) {
                        return $this->rpcError($id, -32003, $msg);
                    }
                    $errPayload = ['error' => $msg];
                    if (is_array($data)) {
                        foreach (['errors', 'rejected_keys'] as $k) {
                            if (array_key_exists($k, $data)) {
                                $errPayload[$k] = $data[$k];
                            }
                        }
                    }

                    return $this->rpcResult($id, [
                        'content' => [['type' => 'text', 'text' => $this->encodeJson($errPayload, false) ?: $msg]],
                        'isError' => true,
                    ]);
                }
                $result = is_array($data) ? $data : ['data' => $data];
            } else {
                $result = is_array($raw) ? $raw : ['data' => $raw];
            }

            return $this->rpcResult($id, [
                'content' => [
                    ['type' => 'text', 'text' => $this->encodeJson($result, true)],
                ],
                'structuredContent' => $result,
            ]);
        } catch (ValidationException $e) {
            return $this->rpcResult($id, [
                'content' => [['type' => 'text', 'text' => $this->encodeJson(['error' => $e->getMessage(), 'errors' => $e->errors()], false)]],
                'isError' => true,
            ]);
        } catch (HttpExceptionInterface $e) {
            if ($e->getStatusCode() === 403) {
                return $this->rpcError($id, -32003, $e->getMessage() ?: 'Forbidden.');
            }

            return $this->rpcResult($id, [
                'content' => [['type' => 'text', 'text' => $e->getMessage() ?: 'Request failed.']],
                'isError' => true,
            ]);
        } catch (\Throwable $e) {
            report($e);

            return $this->rpcError($id, -32603, 'Internal server error.');
        }
    }

    private function dispatchTool(Request $origin, string $name, array $args): mixed
    {
        $sub = fn (string $method, array $query = [], array $payload = []): Request => $this->subRequest($origin, $method, $query, $payload);

        return match ($name) {
            'list_posts' => $this->posts->index($sub('GET', $args)),
            'get_post' => $this->posts->show($sub('GET'), $this->requireArg($args, 'id')),
            'create_post' => $this->posts->store($sub('POST', [], $args)),
            'update_post' => $this->posts->update($sub('PATCH', [], $args), $this->requireArg($args, 'id')),
            'publish_post' => $this->posts->publish($sub('POST'), $this->requireArg($args, 'id')),
            'list_categories' => $this->categories->index($sub('GET', $args)),
            'create_category' => $this->categories->store($sub('POST', [], $args)),
            'list_users' => $this->users->index($sub('GET', $args)),
            'create_user' => $this->users->store($sub('POST', [], $args)),
            'get_settings' => $this->settings->index($sub('GET')),
            'update_settings' => $this->settings->update($sub('PATCH', [], $args)),
            'seo_health' => $this->settings->health($sub('GET')),
            'list_media' => $this->media->index($sub('GET', $args)),
        };
    }

    private function requireArg(array $args, string $key): string
    {
        $val = $args[$key] ?? null;
        if (is_int($val)) {
            return (string) $val;
        }
        if (is_string($val) && trim($val) !== '') {
            return trim($val);
        }
        abort(422, "Missing or invalid required argument '{$key}'.");
    }

    /** Clone auth context (user + Sanctum PersonalAccessToken) onto an isolated sub-request so ability checks are identical. */
    private function subRequest(Request $origin, string $method, array $query = [], array $payload = []): Request
    {
        $req = Request::create('/api/seo/mcp', $method, $method === 'GET' ? $query : $payload);
        $req->headers->set('Accept', 'application/json');
        $req->setUserResolver(fn () => $origin->user());

        return $req;
    }

    private function encodeJson(mixed $value, bool $pretty): string
    {
        $flags = JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE | ($pretty ? JSON_PRETTY_PRINT : 0);

        return json_encode($value, $flags) ?: '{}';
    }

    /** @return array<string, array{ability: string, description: string, schema: array<string, mixed>}> */
    private function enabledTools(): array
    {
        $all = $this->toolRegistry();
        $allowed = config('apexseo.mcp.allowed_tools');
        if (! is_array($allowed)) {
            return $all;
        }

        return array_intersect_key($all, array_flip(array_filter($allowed, 'is_string')));
    }

    /** @return list<array<string, mixed>> */
    private function permittedTools(Request $request): array
    {
        $tools = [];
        foreach ($this->enabledTools() as $name => $def) {
            if (! $this->auth->hasAbility($request, $def['ability'])) {
                continue;
            }
            $tools[] = [
                'name' => $name,
                'description' => $def['description'],
                'inputSchema' => $def['schema'],
            ];
        }

        return $tools;
    }

    /** @return array<string, array{ability: string, description: string, schema: array<string, mixed>}> */
    private function toolRegistry(): array
    {
        $emptyProps = (object) [];

        return [
            'list_posts' => [
                'ability' => 'posts:read',
                'description' => 'List paginated posts with optional status, category_id, and search filters.',
                'schema' => [
                    'type' => 'object',
                    'properties' => [
                        'status' => ['type' => 'string'],
                        'category_id' => ['type' => 'integer'],
                        'q' => ['type' => 'string'],
                        'page' => ['type' => 'integer'],
                        'per_page' => ['type' => 'integer'],
                    ],
                ],
            ],
            'get_post' => [
                'ability' => 'posts:read',
                'description' => 'Get full details and HTML content of a post by ID.',
                'schema' => [
                    'type' => 'object',
                    'required' => ['id'],
                    'properties' => ['id' => ['type' => 'integer']],
                ],
            ],
            'create_post' => [
                'ability' => 'posts:draft',
                'description' => 'Create a post (idempotent when client_ref is provided; status=published requires posts:publish).',
                'schema' => [
                    'type' => 'object',
                    'required' => ['title', 'content_html'],
                    'properties' => [
                        'client_ref' => ['type' => 'string'],
                        'title' => ['type' => 'string'],
                        'slug' => ['type' => 'string'],
                        'content_html' => ['type' => 'string'],
                        'meta_title' => ['type' => 'string'],
                        'meta_description' => ['type' => 'string'],
                        'meta_keywords' => ['type' => 'string'],
                        'category_id' => ['type' => 'integer'],
                        'image' => ['type' => 'string'],
                        'status' => ['type' => 'string', 'enum' => ['draft', 'published']],
                    ],
                ],
            ],
            'update_post' => [
                'ability' => 'posts:draft',
                'description' => 'Update an existing post by ID (editing published posts or changing status to/from published requires posts:publish).',
                'schema' => [
                    'type' => 'object',
                    'required' => ['id'],
                    'properties' => [
                        'id' => ['type' => 'integer'],
                        'title' => ['type' => 'string'],
                        'slug' => ['type' => 'string'],
                        'content_html' => ['type' => 'string'],
                        'meta_title' => ['type' => 'string'],
                        'meta_description' => ['type' => 'string'],
                        'meta_keywords' => ['type' => 'string'],
                        'category_id' => ['type' => 'integer'],
                        'image' => ['type' => 'string'],
                        'status' => ['type' => 'string', 'enum' => ['draft', 'published']],
                    ],
                ],
            ],
            'publish_post' => [
                'ability' => 'posts:publish',
                'description' => 'Publish a post by ID.',
                'schema' => [
                    'type' => 'object',
                    'required' => ['id'],
                    'properties' => ['id' => ['type' => 'integer']],
                ],
            ],
            'list_categories' => [
                'ability' => 'categories:read',
                'description' => 'List categories with posts_count and optional type/status/search filters.',
                'schema' => [
                    'type' => 'object',
                    'properties' => [
                        'type' => ['type' => 'string'],
                        'status' => ['type' => 'string'],
                        'q' => ['type' => 'string'],
                    ],
                ],
            ],
            'create_category' => [
                'ability' => 'categories:write',
                'description' => 'Create a new category.',
                'schema' => [
                    'type' => 'object',
                    'required' => ['name'],
                    'properties' => [
                        'name' => ['type' => 'string'],
                        'slug' => ['type' => 'string'],
                        'type' => ['type' => 'string'],
                        'parent_id' => ['type' => 'integer'],
                        'description' => ['type' => 'string'],
                        'image' => ['type' => 'string'],
                        'content' => ['type' => 'string'],
                        'meta_title' => ['type' => 'string'],
                        'meta_description' => ['type' => 'string'],
                        'meta_keywords' => ['type' => 'string'],
                        'status' => ['type' => 'string', 'enum' => ['draft', 'published']],
                    ],
                ],
            ],
            'list_users' => [
                'ability' => 'users:read',
                'description' => 'List users with optional type (staff|user), status, and search filters.',
                'schema' => [
                    'type' => 'object',
                    'properties' => [
                        'type' => ['type' => 'string', 'enum' => ['staff', 'user']],
                        'status' => ['type' => 'string'],
                        'q' => ['type' => 'string'],
                        'page' => ['type' => 'integer'],
                        'per_page' => ['type' => 'integer'],
                    ],
                ],
            ],
            'create_user' => [
                'ability' => 'users:write',
                'description' => 'Create a customer user (users:write) or staff/role-assigned user (requires admins:manage).',
                'schema' => [
                    'type' => 'object',
                    'required' => ['name', 'email', 'password'],
                    'properties' => [
                        'name' => ['type' => 'string'],
                        'email' => ['type' => 'string'],
                        'password' => ['type' => 'string'],
                        'username' => ['type' => 'string'],
                        'phone' => ['type' => 'string'],
                        'type' => ['type' => 'string', 'enum' => ['staff', 'user']],
                        'roles' => ['type' => 'array', 'items' => ['type' => 'string']],
                        'role_ids' => ['type' => 'array', 'items' => ['type' => 'integer']],
                    ],
                ],
            ],
            'get_settings' => [
                'ability' => 'settings:read',
                'description' => 'Read strictly whitelisted non-secret site settings.',
                'schema' => ['type' => 'object', 'properties' => $emptyProps],
            ],
            'update_settings' => [
                'ability' => 'settings:write',
                'description' => 'Update whitelisted site settings and flush settings cache.',
                'schema' => [
                    'type' => 'object',
                    'required' => ['settings'],
                    'properties' => [
                        'settings' => ['type' => 'object', 'additionalProperties' => ['type' => 'string']],
                    ],
                ],
            ],
            'seo_health' => [
                'ability' => 'seo:read',
                'description' => 'Get SEO health summary: post counts, missing meta, duplicate slugs, categories, and user counts (when authorized).',
                'schema' => ['type' => 'object', 'properties' => $emptyProps],
            ],
            'list_media' => [
                'ability' => 'media:read',
                'description' => 'List the shared image library: subfolders and image files of one folder, with optional filename search (read only).',
                'schema' => [
                    'type' => 'object',
                    'properties' => [
                        'folder' => ['type' => 'string', 'description' => 'Relative subfolder of the library root; empty = root.'],
                        'q' => ['type' => 'string'],
                        'page' => ['type' => 'integer'],
                        'per_page' => ['type' => 'integer'],
                    ],
                ],
            ],
        ];
    }

    private function rpcResult(mixed $id, mixed $result): JsonResponse
    {
        return response()->json([
            'jsonrpc' => '2.0',
            'id' => $id,
            'result' => $result,
        ]);
    }

    private function rpcError(mixed $id, int $code, string $message): JsonResponse
    {
        return response()->json([
            'jsonrpc' => '2.0',
            'id' => $id,
            'error' => ['code' => $code, 'message' => $message],
        ]);
    }
}
