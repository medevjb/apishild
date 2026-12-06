<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api;

use App\Domain\ApiKeys\ApiKeyWriter;
use App\Domain\ApiKeys\IssuedKey;
use App\Http\Controllers\Controller;
use App\Http\Requests\CreateApiKeyRequest;
use App\Http\Requests\ListApiKeysRequest;
use App\Http\Requests\RotateApiKeyRequest;
use App\Http\Resources\ApiKeyResource;
use App\Http\Resources\PageResponse;
use App\Http\Responses\NoStoreHeaders;
use App\Models\ApiKey;
use App\Models\Consumer;
use App\Models\User;
use App\Support\Pagination\KeysetPaginator;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;

/**
 * API keys (API.md §14). The secret appears only in the 201 bodies of create and rotate,
 * which, like revoke, are sent with `Cache-Control: no-store`.
 */
final class ApiKeyController extends Controller
{
    public function index(ListApiKeysRequest $request, Consumer $consumer, KeysetPaginator $paginator): JsonResponse
    {
        Gate::authorize('view', $consumer);

        $query = ApiKeyResource::withRelations(
            ApiKey::query()->where('api_keys.consumer_id', $consumer->id),
            $consumer->organization_id,
        );

        if (($status = $request->status()) !== null) {
            $query->withStatus($status);
        }

        $page = $paginator->paginate($query, $request->sort(), $request->limit(), $request->cursor(), $request->filters());

        return PageResponse::make($page, ApiKeyResource::class, $request);
    }

    public function store(CreateApiKeyRequest $request, ApiKeyWriter $writer): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();

        $issued = $writer->create($user, $request->consumer(), $request->keyName(), $request->expiresAt());

        return self::noStore(new JsonResponse([
            'data' => self::withSecret($issued),
            'meta' => ['propagation' => $issued->propagation->status],
        ], 201))->header('Location', '/api/v1/keys/'.$issued->key->id);
    }

    public function show(ApiKey $key): JsonResponse
    {
        Gate::authorize('view', $key);

        return (new ApiKeyResource(ApiKeyResource::prepare($key)))->response();
    }

    public function rotate(RotateApiKeyRequest $request, ApiKeyWriter $writer): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();

        $issued = $writer->rotate($user, $request->apiKey(), $request->oldKeyExpiresAt(), $request->expiresAt(), $request->newName());

        /** @var ApiKey $previous */
        $previous = $issued->previous;

        return self::noStore(new JsonResponse([
            'data' => [
                'key' => self::withSecret($issued),
                'previous_key' => ApiKeyResource::fields(ApiKeyResource::prepare($previous)),
            ],
            'meta' => ['propagation' => $issued->propagation->status],
        ], 201))->header('Location', '/api/v1/keys/'.$issued->key->id);
    }

    public function revoke(Request $request, ApiKey $key, ApiKeyWriter $writer): JsonResponse
    {
        Gate::authorize('revoke', $key);

        /** @var User $user */
        $user = $request->user();

        [$revoked, $propagation] = $writer->revoke($user, $key);

        return self::noStore(new JsonResponse([
            'data' => ApiKeyResource::fields(ApiKeyResource::prepare($revoked)),
            'meta' => ['propagation' => $propagation->status],
        ]));
    }

    /**
     * @return array<string, mixed>
     */
    private static function withSecret(IssuedKey $issued): array
    {
        return ApiKeyResource::fields(ApiKeyResource::prepare($issued->key)) + ['secret' => $issued->secret->raw];
    }

    private static function noStore(JsonResponse $response): JsonResponse
    {
        NoStoreHeaders::apply($response);

        return $response;
    }
}
