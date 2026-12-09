<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api;

use App\Domain\Webhooks\WebhookSecretWriter;
use App\Http\Controllers\Controller;
use App\Http\Requests\CreateWebhookSecretRequest;
use App\Http\Requests\ListWebhookSecretsRequest;
use App\Http\Resources\PageResponse;
use App\Http\Resources\WebhookSecretResource;
use App\Http\Responses\NoStoreHeaders;
use App\Models\GatewayPolicy;
use App\Models\User;
use App\Models\WebhookSecret;
use App\Support\Pagination\KeysetPaginator;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;

/**
 * Webhook signing secrets (API.md §16, openapi `Webhook secrets`). Write-only: a value is
 * returned only when the server generated it, in that 201 (`Cache-Control: no-store`).
 * A policy of another type is a 404 on every endpoint.
 */
final class WebhookSecretController extends Controller
{
    public function index(ListWebhookSecretsRequest $request, GatewayPolicy $policy, KeysetPaginator $paginator): JsonResponse
    {
        self::assertWebhookPolicy($policy);
        Gate::authorize('view', $policy);

        $query = WebhookSecretResource::withRelations(
            WebhookSecret::query()->where('webhook_secrets.policy_id', $policy->id),
            $policy->organization_id,
        );

        if (($status = $request->status()) !== null) {
            $query->withStatus($status);
        }

        $page = $paginator->paginate($query, $request->sort(), $request->limit(), $request->cursor(), $request->filters());

        return PageResponse::make($page, WebhookSecretResource::class, $request);
    }

    public function store(CreateWebhookSecretRequest $request, WebhookSecretWriter $writer): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();
        $policy = $request->policy();

        $issued = $writer->create($user, $policy, $request->secret(), $request->previousExpiresAt());

        $data = WebhookSecretResource::fields(WebhookSecretResource::prepare($issued->secret));

        if ($issued->generated !== null) {
            $data['secret'] = $issued->generated;
        }

        $response = new JsonResponse(['data' => $data, 'meta' => ['propagation' => $issued->propagation->status]], 201);
        NoStoreHeaders::apply($response);

        // There is no single-secret GET: the secret is listed under its policy.
        return $response->header('Location', '/api/v1/policies/'.$policy->id.'/webhook-secrets');
    }

    public function revoke(Request $request, WebhookSecret $secret, WebhookSecretWriter $writer): JsonResponse
    {
        Gate::authorize('revoke', $secret);

        /** @var User $user */
        $user = $request->user();

        [$revoked, $propagation] = $writer->revoke($user, $secret);

        $response = new JsonResponse([
            'data' => WebhookSecretResource::fields(WebhookSecretResource::prepare($revoked)),
            'meta' => ['propagation' => $propagation->status],
        ]);

        NoStoreHeaders::apply($response);

        return $response;
    }

    private static function assertWebhookPolicy(GatewayPolicy $policy): void
    {
        if ($policy->type !== 'webhook_signature') {
            abort(404);
        }
    }
}
