<?php

declare(strict_types=1);

namespace App\Domain\Gateway\Publishing;

use App\Http\Errors\ApiException;
use App\Models\Environment;
use App\Models\IdempotencyKey;
use App\Models\User;
use App\Support\RequestId;
use Carbon\CarbonImmutable;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\JsonResponse;

/**
 * Idempotency-Key semantics for publish and rollback (API.md §9, DOMAIN_MODEL §5.9).
 * Scope (user, environment, endpoint, key); the key row is claimed as `processing` in its
 * own transaction before any work; responses < 500 are stored and replayed; a 5xx
 * releases the key.
 */
final class Idempotency
{
    public const KEY_PATTERN = '/^[A-Za-z0-9_-]{1,128}$/D';

    public const RETENTION_HOURS = 24;

    public function __construct(private readonly ConnectionInterface $db) {}

    public static function assertValidKey(?string $key): string
    {
        if ($key === null || preg_match(self::KEY_PATTERN, $key) !== 1) {
            throw ApiException::idempotencyKeyRequired();
        }

        return $key;
    }

    /**
     * Claims the key, or returns the replayed response of a completed request.
     *
     * @param  array<mixed>  $body  the decoded request body (absent body = [])
     */
    public function claim(User $user, Environment $environment, string $endpoint, string $key, array $body): IdempotencyKey|JsonResponse
    {
        $hash = self::requestHash($body);

        for ($attempt = 0; $attempt < 2; $attempt++) {
            try {
                /** @var IdempotencyKey */
                return $this->db->transaction(fn (): IdempotencyKey => IdempotencyKey::query()->create([
                    'organization_id' => $environment->organization_id,
                    'environment_id' => $environment->id,
                    'user_id' => $user->id,
                    'endpoint' => $endpoint,
                    'key' => $key,
                    'request_hash' => $hash,
                    'status' => 'processing',
                    'expires_at' => CarbonImmutable::now('UTC')->addHours(self::RETENTION_HOURS),
                ]));
            } catch (UniqueConstraintViolationException) {
                $existing = IdempotencyKey::query()
                    ->where('user_id', $user->id)
                    ->where('environment_id', $environment->id)
                    ->where('endpoint', $endpoint)
                    ->where('key', $key)
                    ->first();

                if ($existing === null) {
                    continue;
                }

                if ($existing->expires_at->isPast()) {
                    $existing->delete();

                    continue;
                }

                if ($existing->status === 'processing') {
                    throw ApiException::idempotencyKeyInFlight();
                }

                if (! hash_equals($existing->request_hash, $hash)) {
                    throw ApiException::idempotencyKeyReused();
                }

                return self::replay($existing);
            }
        }

        throw ApiException::idempotencyKeyInFlight();
    }

    /**
     * @param  array<string, mixed>  $body
     */
    public function complete(IdempotencyKey $claim, int $status, array $body): void
    {
        IdempotencyKey::query()->whereKey($claim->id)->update([
            'status' => 'completed',
            'response_status' => $status,
            'response_body' => json_encode($body, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES),
        ]);
    }

    public function release(IdempotencyKey $claim): void
    {
        IdempotencyKey::query()->whereKey($claim->id)->delete();
    }

    /**
     * SHA-256 of the canonical JSON body (keys sorted recursively; absent body = `{}`).
     *
     * @param  array<mixed>  $body
     */
    public static function requestHash(array $body): string
    {
        $canonical = $body === [] ? '{}' : json_encode(self::sortKeys($body), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION);

        return hash('sha256', $canonical);
    }

    private static function sortKeys(mixed $value): mixed
    {
        if (! is_array($value)) {
            return $value;
        }

        if (! array_is_list($value)) {
            ksort($value, SORT_STRING);
        }

        return array_map(self::sortKeys(...), $value);
    }

    private static function replay(IdempotencyKey $row): JsonResponse
    {
        $status = $row->response_status ?? 200;
        $body = $row->response_body ?? [];

        // Error envelopes carry the current request's ID (API-02: body equals header).
        if (isset($body['error']) && is_array($body['error'])) {
            $body['error']['request_id'] = RequestId::current() ?? $body['error']['request_id'] ?? null;
        }

        $response = new JsonResponse($body, $status);

        if ($status === 202 && is_array($body['data'] ?? null) && is_string($body['data']['id'] ?? null)) {
            $response->headers->set('Location', '/api/v1/deployments/'.$body['data']['id']);
            $response->headers->set('Retry-After', '1');
        }

        return $response;
    }
}
