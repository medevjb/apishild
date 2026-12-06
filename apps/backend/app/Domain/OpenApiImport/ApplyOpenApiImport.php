<?php

declare(strict_types=1);

namespace App\Domain\OpenApiImport;

use App\Domain\Audit\AuditLogger;
use App\Domain\Gateway\Routing\CreateRoute;
use App\Domain\Gateway\Routing\RouteRules;
use App\Domain\Gateway\Spec\Limits;
use App\Http\Errors\ApiException;
use App\Http\Errors\ErrorCatalog;
use App\Models\Environment;
use App\Models\GatewayRoute;
use App\Models\User;
use App\Support\Database\AdvisoryLock;
use Illuminate\Database\ConnectionInterface;

/**
 * Creates the selected proposals as draft routes (API.md §15.6, ADR-0017 §33, §37): one
 * transaction under the environment routes lock, proposals recomputed against the current
 * routes, every route through CreateRoute (grammar, collision, limit, `route.created` with
 * `source: "openapi_import"`), then one `openapi_import.applied` row. Atomic: any failure
 * creates nothing. Nothing is published.
 *
 * @phpstan-import-type Conflict from ImportPlanner
 */
final class ApplyOpenApiImport
{
    public function __construct(
        private readonly ConnectionInterface $db,
        private readonly ImportPlanner $planner,
        private readonly CreateRoute $createRoute,
        private readonly AuditLogger $audit,
    ) {}

    /**
     * @param  list<array{key: string, name: string|null}>  $selection
     * @return list<GatewayRoute> in the order of $selection
     */
    public function handle(User $actor, Environment $environment, ParsedDocument $document, ?string $pathPrefix, string $serviceId, array $selection): array
    {
        /** @var list<GatewayRoute> */
        return $this->db->transaction(function () use ($actor, $environment, $document, $pathPrefix, $serviceId, $selection): array {
            AdvisoryLock::environmentRoutes($this->db, $environment->id);
            /** @var Environment $parent */
            $parent = Environment::query()->whereKey($environment->id)->sharedLock()->firstOrFail();

            RouteRules::assertServiceInEnvironment($parent->id, $serviceId);

            $plan = $this->planner->plan($parent->id, $document, $pathPrefix);
            $proposals = [];

            foreach ($plan['routes'] as $proposal) {
                $proposals[$proposal['key']] = $proposal;
            }

            $fields = [];
            /** @var array<string, Conflict> $conflicts */
            $conflicts = [];
            $selected = [];

            foreach ($selection as $index => $choice) {
                $proposal = $proposals[$choice['key']] ?? null;

                if ($proposal === null) {
                    $fields["routes.{$index}.key"][] = 'No proposal of this document has this key.';

                    continue;
                }

                if ($proposal['status'] === 'invalid' || $proposal['status'] === 'unsupported') {
                    $fields["routes.{$index}.key"][] = "This proposal is {$proposal['status']} and cannot be applied.";

                    continue;
                }

                foreach ($proposal['conflicts'] as $conflict) {
                    $conflicts[$conflict['route_id']] = $conflict;
                }

                $selected[$index] = ['proposal' => $proposal, 'name' => $choice['name'] ?? $proposal['name']];
            }

            $this->checkNames($parent->id, $selected, $fields);

            if ($fields !== []) {
                throw new ApiException(422, 'validation_failed', ErrorCatalog::message('validation_failed'), fields: $fields);
            }

            if ($conflicts !== []) {
                ksort($conflicts, SORT_STRING);

                throw ApiException::routeConflict(array_values($conflicts));
            }

            if (GatewayRoute::query()->where('environment_id', $parent->id)->count() + count($selected) > Limits::ROUTES) {
                throw ApiException::limitExceeded('routes', Limits::ROUTES);
            }

            $context = ['source' => 'openapi_import', 'document_sha256' => $document->sha256];
            $created = [];

            foreach ($selected as ['proposal' => $proposal, 'name' => $name]) {
                $created[] = $this->createRoute->handle($actor, $parent, [
                    'name' => $name,
                    'description' => $proposal['description'],
                    'service_id' => $serviceId,
                    'methods' => $proposal['methods'],
                    'path_match' => $proposal['path_match'],
                    'path' => $proposal['path'],
                    'priority' => 0,
                    'prefix_rewrite' => null,
                    'auth' => 'none',
                    'jwt_issuer_id' => null,
                    'retries' => null,
                    'policy_ids' => [],
                ], $context);
            }

            $routeIds = array_map(static fn (GatewayRoute $r): string => $r->id, $created);
            sort($routeIds, SORT_STRING);

            $this->audit->record(
                action: 'openapi_import.applied',
                resourceType: 'environment',
                resourceId: $parent->id,
                actor: $actor,
                organizationId: $parent->organization_id,
                environmentId: $parent->id,
                after: [
                    'document_sha256' => $document->sha256,
                    'openapi_version' => $document->openapiVersion,
                    'title' => $document->title,
                    'path_prefix' => $pathPrefix,
                    'service_id' => $serviceId,
                    'route_ids' => $routeIds,
                ],
            );

            return $created;
        });
    }

    /**
     * Final names (overrides or proposed) must be unique among the selection and against the
     * environment's routes, case-insensitively.
     *
     * @param  array<int, array{proposal: array<string, mixed>, name: string}>  $selected
     * @param  array<string, list<string>>  $fields
     */
    private function checkNames(string $environmentId, array $selected, array &$fields): void
    {
        $existing = [];

        foreach (GatewayRoute::query()->where('environment_id', $environmentId)->pluck('name') as $name) {
            $existing[mb_strtolower((string) $name)] = true;
        }

        $seen = [];

        foreach ($selected as $index => ['name' => $name]) {
            $lower = mb_strtolower($name);

            if (isset($existing[$lower])) {
                $fields["routes.{$index}.name"][] = 'A route with this name already exists in the environment.';
            } elseif (isset($seen[$lower])) {
                $fields["routes.{$index}.name"][] = 'Two selected routes have the same name.';
            }

            $seen[$lower] = true;
        }
    }
}
