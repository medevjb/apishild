<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api;

use App\Domain\Gateway\GatewayState;
use App\Domain\Gateway\Publishing\Idempotency;
use App\Domain\Gateway\Publishing\PublishConfiguration;
use App\Domain\Gateway\Publishing\RollbackConfiguration;
use App\Domain\Gateway\Publishing\ValidateConfiguration;
use App\Http\Controllers\Controller;
use App\Http\Errors\ApiErrorRenderer;
use App\Http\Errors\ApiException;
use App\Http\Requests\ListConfigurationsRequest;
use App\Http\Requests\PublishConfigurationRequest;
use App\Http\Requests\RollbackConfigurationRequest;
use App\Http\Resources\ConfigurationVersionResource;
use App\Http\Resources\DeploymentResource;
use App\Http\Resources\PageResponse;
use App\Http\Resources\UserRef;
use App\Models\ConfigurationDeployment;
use App\Models\ConfigurationVersion;
use App\Models\Environment;
use App\Models\IdempotencyKey;
use App\Models\User;
use App\Support\Pagination\KeysetPaginator;
use Closure;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Throwable;

final class ConfigurationController extends Controller
{
    public function index(ListConfigurationsRequest $request, Environment $environment, KeysetPaginator $paginator, GatewayState $state): JsonResponse
    {
        Gate::authorize('view', $environment);

        $query = ConfigurationVersion::query()
            ->where('configuration_versions.environment_id', $environment->id)
            ->with(['createdBy' => UserRef::visibleIn($environment->organization_id)]);

        $page = $paginator->paginate($query, $request->sort(), $request->limit(), $request->cursor(), $request->filters());
        $applied = $state->currentAppliedVersion($environment->id)?->id;

        return PageResponse::map($page, static fn (ConfigurationVersion $v): array => ConfigurationVersionResource::summary($v, $applied));
    }

    public function validate(Environment $environment, ValidateConfiguration $action): JsonResponse
    {
        Gate::authorize('view', $environment);

        return new JsonResponse(['data' => $action->handle($environment)]);
    }

    public function publish(PublishConfigurationRequest $request, PublishConfiguration $action, Idempotency $idempotency): JsonResponse
    {
        $environment = $request->environment();
        $note = $request->note();

        return $this->idempotent(
            $request,
            $environment,
            'configurations.publish',
            $request->body(),
            $idempotency,
            fn (User $user, Closure $inTransaction): ConfigurationDeployment => $action->handle($user, $environment, $note, $inTransaction),
        );
    }

    public function rollback(RollbackConfigurationRequest $request, RollbackConfiguration $action, Idempotency $idempotency): JsonResponse
    {
        $environment = $request->environment();
        $versionId = $request->versionId();
        $note = $request->note();

        return $this->idempotent(
            $request,
            $environment,
            'configurations.rollback',
            $request->body(),
            $idempotency,
            fn (User $user, Closure $inTransaction): ConfigurationDeployment => $action->handle($user, $environment, $versionId, $note, $inTransaction),
        );
    }

    public function show(ConfigurationVersion $configuration, GatewayState $state): JsonResponse
    {
        Gate::authorize('view', $configuration);

        $configuration->load(['createdBy' => UserRef::visibleIn($configuration->organization_id)]);
        $applied = $state->currentAppliedVersion($configuration->environment_id)?->id;

        return new JsonResponse(['data' => ConfigurationVersionResource::detail($configuration, $applied)]);
    }

    /**
     * Idempotency-Key flow (API.md §9): key checked before the body, claimed in its own
     * transaction, completed inside the publish transaction; errors < 500 are stored and
     * replayed, anything else releases the key.
     *
     * @param  array<mixed>  $body
     * @param  Closure(User, Closure(ConfigurationDeployment): void): ConfigurationDeployment  $work
     */
    private function idempotent(Request $request, Environment $environment, string $endpoint, array $body, Idempotency $idempotency, Closure $work): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();
        $key = Idempotency::assertValidKey($request->header('Idempotency-Key'));

        $claim = $idempotency->claim($user, $environment, $endpoint, $key, $body);

        if ($claim instanceof JsonResponse) {
            return $claim;
        }

        try {
            $deployment = $work($user, static function (ConfigurationDeployment $deployment) use ($idempotency, $claim, $request): void {
                $idempotency->complete($claim, 202, self::accepted($deployment, $request)->getData(true));
            });
        } catch (ApiException $e) {
            $this->finish($idempotency, $claim, $e, $request);

            throw $e;
        } catch (Throwable $e) {
            $idempotency->release($claim);

            throw $e;
        }

        return self::accepted($deployment, $request);
    }

    private function finish(Idempotency $idempotency, IdempotencyKey $claim, ApiException $e, Request $request): void
    {
        $response = app(ApiErrorRenderer::class)->render($e, $request);

        if ($response->getStatusCode() >= 500) {
            $idempotency->release($claim);

            return;
        }

        /** @var array<string, mixed> $data */
        $data = $response->getData(true);
        $idempotency->complete($claim, $response->getStatusCode(), $data);
    }

    private static function accepted(ConfigurationDeployment $deployment, Request $request): JsonResponse
    {
        return (new DeploymentResource(DeploymentResource::load($deployment)))
            ->response($request)
            ->setStatusCode(202)
            ->header('Location', '/api/v1/deployments/'.$deployment->id)
            ->header('Retry-After', '1');
    }
}
