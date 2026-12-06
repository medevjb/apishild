<?php

declare(strict_types=1);

namespace App\Domain\ApiKeys;

use App\Jobs\SyncApiKeyRecord;
use App\Models\ApiKey;
use App\Models\Environment;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Brings Redis in line with the database for API keys (GATEWAY_CONTRACT §13.5.4). The
 * database is the source of truth: every write is idempotent (re-reads the row, then
 * SET or DEL). Nothing here ever sees a raw key.
 */
final class ApiKeySync
{
    public const SYNCED = 'synced';

    public const PENDING = 'pending';

    public function __construct(private readonly RuntimeKeyStore $store) {}

    /**
     * Registers an after-commit propagation of these keys and returns the holder that
     * receives the outcome. A rolled-back transaction never runs it (KEY-05), so the
     * holder then keeps `pending` and nothing reaches Redis.
     *
     * @param  list<string>  $keyIds
     */
    public function afterCommit(array $keyIds): Propagation
    {
        $propagation = new Propagation;

        DB::afterCommit(function () use ($keyIds, $propagation): void {
            $propagation->status = $this->propagate($keyIds);
        });

        return $propagation;
    }

    /**
     * Synchronous attempt for each key; any failure dispatches the retrying job for that
     * key and reports `pending`.
     *
     * @param  list<string>  $keyIds
     */
    public function propagate(array $keyIds): string
    {
        $status = self::SYNCED;

        foreach ($keyIds as $keyId) {
            try {
                $this->syncById($keyId);
            } catch (Throwable $e) {
                $status = self::PENDING;
                Log::warning('api key runtime sync deferred', ['api_key_id' => $keyId, 'error' => $e::class]);
                SyncApiKeyRecord::dispatch($keyId);
            }
        }

        return $status;
    }

    /**
     * Re-reads the key and writes or deletes its record. Throws on a Redis failure.
     */
    public function syncById(string $keyId): void
    {
        /** @var ApiKey|null $key */
        $key = ApiKey::query()->with('consumer')->find($keyId);

        if ($key === null) {
            return;
        }

        $this->sync($key);
    }

    public function sync(ApiKey $key, ?CarbonImmutable $now = null): void
    {
        $record = ApiKeyRecord::desired(
            $key,
            $key->consumer === null || $key->consumer->deleted_at !== null,
            ! Environment::query()->whereKey($key->environment_id)->exists(),
            $now,
        );

        if ($record === null) {
            $this->store->delete(ApiKeyRecord::keyFor($key->environment_id, $key->prefix));

            return;
        }

        $this->store->put($record);
    }

    /**
     * Full resync (`api-keys:resync`): SET every desired record, then DEL every
     * `apikey:*` key that is not desired.
     *
     * @return array{written: int, deleted: int}
     */
    public function resync(?CarbonImmutable $now = null): array
    {
        $now ??= CarbonImmutable::now();
        $desired = [];
        $written = 0;

        ApiKey::query()
            ->whereNull('api_keys.revoked_at')
            ->where(static fn ($q) => $q->whereNull('api_keys.expires_at')->orWhere('api_keys.expires_at', '>', $now))
            ->whereIn('api_keys.consumer_id', fn ($q) => $q->select('id')->from('consumers')->whereNull('deleted_at'))
            ->whereIn('api_keys.environment_id', fn ($q) => $q->select('id')->from('environments')->whereNull('deleted_at'))
            ->orderBy('api_keys.id')
            ->chunkById(500, function ($keys) use (&$desired, &$written, $now): void {
                foreach ($keys as $key) {
                    /** @var ApiKey $key */
                    $record = ApiKeyRecord::desired($key, false, false, $now);

                    if ($record === null) {
                        continue;
                    }

                    $this->store->put($record);
                    $desired[$record->key] = true;
                    $written++;
                }
            }, 'api_keys.id', 'id');

        $stale = [];

        foreach ($this->store->keys() as $key) {
            if (! isset($desired[$key])) {
                $stale[] = $key;
            }
        }

        foreach ($stale as $key) {
            $this->store->delete($key);
        }

        return ['written' => $written, 'deleted' => count($stale)];
    }
}
