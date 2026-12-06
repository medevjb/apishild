<?php

declare(strict_types=1);

namespace App\Domain\JwtIssuers;

use App\Domain\Audit\AuditLogger;
use App\Domain\Audit\Snapshot;
use App\Domain\Gateway\Spec\Limits;
use App\Http\Errors\ApiException;
use App\Models\Environment;
use App\Models\GatewayRoute;
use App\Models\JwtIssuer;
use App\Models\User;
use App\Support\Database\AdvisoryLock;
use App\Support\Database\OptimisticLock;
use App\Support\Database\UniqueName;
use Carbon\CarbonImmutable;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;

/**
 * JWT issuer create, update, delete and key refresh (FR-06, DOMAIN_MODEL §6.3). JWKS are
 * normalised before storage (GATEWAY_CONTRACT §13.4.6.1); URL fetches go through the
 * SSRF-safe fetcher outside any transaction. Changes reach the gateway on the next publish.
 */
final class JwtIssuerWriter
{
    private const DUPLICATE_NAME = 'A JWT issuer with this name already exists in the environment.';

    private const DUPLICATE_ISSUER = 'Another JWT issuer of this environment already uses this issuer value.';

    public function __construct(
        private readonly ConnectionInterface $db,
        private readonly AuditLogger $audit,
        private readonly JwksFetcher $fetcher,
    ) {}

    /**
     * @param  array{name: string, description?: string|null, issuer: string, audiences: list<string>, algorithms: list<string>, clock_skew_seconds?: int, jwks_source: string, jwks_url?: string|null, jwks?: mixed}  $data
     */
    public function create(User $actor, Environment $environment, array $data): JwtIssuer
    {
        $now = CarbonImmutable::now();
        $keys = $data['jwks_source'] === 'url'
            ? $this->fetch((string) ($data['jwks_url'] ?? ''))
            : self::normalizeInline($data['jwks'] ?? null);

        try {
            /** @var JwtIssuer */
            return $this->db->transaction(function () use ($actor, $environment, $data, $keys, $now): JwtIssuer {
                AdvisoryLock::environmentRoutes($this->db, $environment->id);
                /** @var Environment $parent */
                $parent = Environment::query()->whereKey($environment->id)->sharedLock()->firstOrFail();

                if (JwtIssuer::query()->where('environment_id', $parent->id)->count() >= Limits::JWT_ISSUERS) {
                    throw ApiException::limitExceeded('jwt_issuers', Limits::JWT_ISSUERS);
                }

                UniqueName::assertAvailable(JwtIssuer::class, $parent->id, $data['name'], null, self::DUPLICATE_NAME);
                self::assertIssuerAvailable($parent->id, $data['issuer'], null);

                $isUrl = $data['jwks_source'] === 'url';

                $issuer = JwtIssuer::query()->create([
                    'organization_id' => $parent->organization_id,
                    'environment_id' => $parent->id,
                    'name' => $data['name'],
                    'description' => $data['description'] ?? null,
                    'issuer' => $data['issuer'],
                    'audiences' => self::sorted($data['audiences']),
                    'algorithms' => self::sorted($data['algorithms']),
                    'clock_skew_seconds' => $data['clock_skew_seconds'] ?? 60,
                    'jwks_source' => $data['jwks_source'],
                    'jwks_url' => $isUrl ? ($data['jwks_url'] ?? null) : null,
                    'jwks' => $keys['jwks'],
                    'jwks_digest' => $keys['digest'],
                    'jwks_key_count' => $keys['count'],
                    'jwks_fetched_at' => $isUrl ? $now : null,
                    'jwks_last_attempt_at' => $isUrl ? $now : null,
                    'jwks_last_error' => null,
                ]);
                $issuer->refresh();

                $this->audit->record(
                    action: 'jwt_issuer.created',
                    resourceType: 'jwt_issuer',
                    resourceId: $issuer->id,
                    actor: $actor,
                    organizationId: $issuer->organization_id,
                    environmentId: $issuer->environment_id,
                    after: Snapshot::of($issuer),
                );

                return $issuer;
            });
        } catch (UniqueConstraintViolationException) {
            throw ApiException::conflict('A JWT issuer with this name or issuer value already exists in the environment.');
        }
    }

    /**
     * @param  array{name?: string, description?: string|null, issuer?: string, audiences?: list<string>, algorithms?: list<string>, clock_skew_seconds?: int, jwks_source?: string, jwks_url?: string|null, jwks?: mixed}  $changes
     */
    public function update(User $actor, JwtIssuer $issuer, array $changes, int $expectedVersion): JwtIssuer
    {
        $now = CarbonImmutable::now();
        $columns = self::plainChanges($changes);
        $source = $changes['jwks_source'] ?? $issuer->jwks_source;

        if ($source === 'inline') {
            if (array_key_exists('jwks_url', $changes) && $changes['jwks_url'] !== null) {
                throw ApiException::fieldInvalid('jwks_url', 'jwks_url is only allowed when jwks_source is url.');
            }

            if ($issuer->jwks_source === 'url' && ! array_key_exists('jwks', $changes)) {
                throw ApiException::fieldInvalid('jwks', 'Switching to an inline JWKS requires jwks.');
            }

            if (array_key_exists('jwks', $changes)) {
                $keys = self::normalizeInline($changes['jwks']);
                $columns += ['jwks' => $keys['jwks'], 'jwks_digest' => $keys['digest'], 'jwks_key_count' => $keys['count']];
            }

            $columns += ['jwks_source' => 'inline', 'jwks_url' => null, 'jwks_fetched_at' => null, 'jwks_last_attempt_at' => null, 'jwks_last_error' => null];
        } else {
            if (array_key_exists('jwks', $changes)) {
                throw ApiException::fieldInvalid('jwks', 'jwks is only allowed when jwks_source is inline.');
            }

            $url = array_key_exists('jwks_url', $changes) ? $changes['jwks_url'] : $issuer->jwks_url;

            if (! is_string($url) || $url === '') {
                throw ApiException::fieldInvalid('jwks_url', 'A JWKS URL is required when jwks_source is url.');
            }

            // Switching to url or changing the URL fetches synchronously; nothing is saved on failure.
            if ($issuer->jwks_source !== 'url' || $url !== $issuer->jwks_url) {
                $keys = $this->fetch($url);
                $columns += [
                    'jwks_source' => 'url', 'jwks_url' => $url, 'jwks' => $keys['jwks'], 'jwks_digest' => $keys['digest'],
                    'jwks_key_count' => $keys['count'], 'jwks_fetched_at' => $now, 'jwks_last_attempt_at' => $now, 'jwks_last_error' => null,
                ];
            }
        }

        try {
            /** @var JwtIssuer */
            return $this->db->transaction(function () use ($actor, $issuer, $columns, $expectedVersion): JwtIssuer {
                AdvisoryLock::environmentRoutes($this->db, $issuer->environment_id);
                /** @var JwtIssuer $locked */
                $locked = JwtIssuer::query()->whereKey($issuer->id)->lockForUpdate()->firstOrFail();
                $before = Snapshot::of($locked);

                if ($locked->version === $expectedVersion) {
                    if (isset($columns['name'])) {
                        UniqueName::assertAvailable(JwtIssuer::class, $locked->environment_id, (string) $columns['name'], $locked->id, self::DUPLICATE_NAME);
                    }

                    if (isset($columns['issuer'])) {
                        self::assertIssuerAvailable($locked->environment_id, (string) $columns['issuer'], $locked->id);
                    }
                }

                // jsonb and text[] go through the model casts (the update is a raw builder call).
                $dirty = array_intersect_key((new JwtIssuer)->forceFill($columns)->getAttributes(), $columns);
                OptimisticLock::update($locked, $expectedVersion, $dirty);
                $locked->refresh();

                $this->audit->record(
                    action: 'jwt_issuer.updated',
                    resourceType: 'jwt_issuer',
                    resourceId: $locked->id,
                    actor: $actor,
                    organizationId: $locked->organization_id,
                    environmentId: $locked->environment_id,
                    before: $before,
                    after: Snapshot::of($locked),
                );

                return $locked;
            });
        } catch (UniqueConstraintViolationException) {
            throw ApiException::conflict('A JWT issuer with this name or issuer value already exists in the environment.');
        }
    }

    public function delete(User $actor, JwtIssuer $issuer): void
    {
        $this->db->transaction(function () use ($actor, $issuer): void {
            AdvisoryLock::environmentRoutes($this->db, $issuer->environment_id);
            /** @var JwtIssuer $locked */
            $locked = JwtIssuer::query()->whereKey($issuer->id)->lockForUpdate()->firstOrFail();

            /** @var list<string> $routeIds */
            $routeIds = GatewayRoute::query()->where('jwt_issuer_id', $locked->id)->orderBy('id')->pluck('id')->all();

            if ($routeIds !== []) {
                throw ApiException::resourceInUse($routeIds);
            }

            $before = Snapshot::of($locked);
            $locked->delete();
            $locked->refresh();

            $this->audit->record(
                action: 'jwt_issuer.deleted',
                resourceType: 'jwt_issuer',
                resourceId: $locked->id,
                actor: $actor,
                organizationId: $locked->organization_id,
                environmentId: $locked->environment_id,
                before: $before,
                after: Snapshot::of($locked),
            );
        });
    }

    /**
     * Fetches the issuer's URL and stores the keys (manual `refresh-keys` with a user actor,
     * the scheduler with none). A changed digest bumps `version` and is audited as
     * `jwt_issuer.keys_refreshed`; an unchanged one only records the fetch time. A failure
     * keeps the stored keys, records `jwks_last_error` (committed) and then throws.
     *
     * @throws JwksFetchFailed
     */
    public function refresh(?User $actor, JwtIssuer $issuer): JwtIssuer
    {
        if ($issuer->jwks_source !== 'url' || $issuer->jwks_url === null) {
            throw ApiException::rule(409, 'jwks_source_inline', null);
        }

        $url = $issuer->jwks_url;
        $now = CarbonImmutable::now();

        try {
            $keys = $this->fetcher->fetchNormalized($url);
        } catch (JwksFetchFailed $e) {
            $this->db->transaction(function () use ($issuer, $url, $now, $e): void {
                AdvisoryLock::environmentRoutes($this->db, $issuer->environment_id);
                // Only if the issuer still fetches from the same URL (no concurrent switch).
                JwtIssuer::query()->whereKey($issuer->id)->where('jwks_source', 'url')->where('jwks_url', $url)
                    ->update(['jwks_last_attempt_at' => $now, 'jwks_last_error' => $e->reason]);
            });

            throw $e;
        }

        /** @var JwtIssuer */
        return $this->db->transaction(function () use ($actor, $issuer, $url, $keys, $now): JwtIssuer {
            AdvisoryLock::environmentRoutes($this->db, $issuer->environment_id);
            /** @var JwtIssuer $locked */
            $locked = JwtIssuer::query()->whereKey($issuer->id)->lockForUpdate()->firstOrFail();

            if ($locked->jwks_source !== 'url' || $locked->jwks_url !== $url) {
                // Switched concurrently: the fetched keys belong to another source.
                return $locked;
            }

            if ($locked->jwks_digest === $keys['digest']) {
                $locked->newQuery()->whereKey($locked->id)->update([
                    'jwks_fetched_at' => $now, 'jwks_last_attempt_at' => $now, 'jwks_last_error' => null,
                ]);

                return $locked->refresh();
            }

            $before = Snapshot::of($locked);
            $columns = [
                'jwks' => $keys['jwks'], 'jwks_digest' => $keys['digest'], 'jwks_key_count' => $keys['count'],
                'jwks_fetched_at' => $now, 'jwks_last_attempt_at' => $now, 'jwks_last_error' => null,
            ];
            $dirty = array_intersect_key((new JwtIssuer)->forceFill($columns)->getAttributes(), $columns);
            $locked->newQuery()->whereKey($locked->id)->update($dirty + ['version' => DB::raw('version + 1'), 'updated_at' => $now]);
            $locked->refresh();

            $this->audit->record(
                action: 'jwt_issuer.keys_refreshed',
                resourceType: 'jwt_issuer',
                resourceId: $locked->id,
                actor: $actor,
                organizationId: $locked->organization_id,
                environmentId: $locked->environment_id,
                before: $before,
                after: Snapshot::of($locked),
            );

            return $locked;
        });
    }

    /**
     * @return array{jwks: array{keys: list<array<string, string>>}, digest: string, count: int, dropped: int}
     */
    private function fetch(string $url): array
    {
        try {
            return $this->fetcher->fetchNormalized($url);
        } catch (JwksFetchFailed $e) {
            throw ApiException::rule(422, 'jwks_fetch_failed', 'jwks_url', ['reason' => $e->reason]);
        }
    }

    /**
     * @return array{jwks: array{keys: list<array<string, string>>}, digest: string, count: int, dropped: int}
     */
    private static function normalizeInline(mixed $jwks): array
    {
        if ($jwks === null) {
            throw ApiException::fieldInvalid('jwks', 'An inline JWKS is required when jwks_source is inline.');
        }

        try {
            return JwksNormalizer::normalize($jwks);
        } catch (JwksInvalid $e) {
            throw ApiException::rule(422, 'jwks_invalid', 'jwks', ['reason' => $e->reason, 'dropped' => $e->dropped]);
        }
    }

    private static function assertIssuerAvailable(string $environmentId, string $issuer, ?string $exceptId): void
    {
        $taken = JwtIssuer::query()
            ->where('environment_id', $environmentId)
            ->where('issuer', $issuer)
            ->when($exceptId !== null, static fn ($q) => $q->whereKeyNot($exceptId))
            ->exists();

        if ($taken) {
            throw ApiException::fieldInvalid('issuer', self::DUPLICATE_ISSUER);
        }
    }

    /**
     * @param  array<string, mixed>  $changes
     * @return array<string, mixed>
     */
    private static function plainChanges(array $changes): array
    {
        $columns = array_intersect_key($changes, array_flip(['name', 'description', 'issuer', 'clock_skew_seconds']));

        foreach (['audiences', 'algorithms'] as $list) {
            if (isset($changes[$list]) && is_array($changes[$list])) {
                $columns[$list] = self::sorted(array_values(array_map('strval', $changes[$list])));
            }
        }

        return $columns;
    }

    /**
     * @param  list<string>  $values
     * @return list<string>
     */
    private static function sorted(array $values): array
    {
        $values = array_values(array_unique($values));
        sort($values, SORT_STRING);

        return $values;
    }
}
