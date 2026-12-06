<?php

declare(strict_types=1);

namespace App\Http\Requests;

use App\Domain\Gateway\Destinations\UpstreamHost;
use App\Domain\Gateway\Spec\RouteGrammar;
use Closure;

/**
 * Field rules for services and routes (openapi Phase 2 schemas).
 */
final class GatewayRules
{
    /**
     * @return array<string, mixed>
     */
    public static function serviceFields(bool $create): array
    {
        $rules = [
            'name' => ResourceRules::name($create),
            'description' => ResourceRules::description(),
            'connect_timeout_ms' => ['sometimes', 'integer', 'min:100', 'max:10000'],
            'request_timeout_ms' => ['sometimes', 'integer', 'min:100', 'max:300000'],
            'targets' => [$create ? 'required' : 'sometimes', 'array', 'list', 'min:1'],
            'targets.*' => ['array'],
            'targets.*.host' => ['required', 'string', 'max:253', self::host()],
            'targets.*.port' => ['required', 'integer', 'min:1', 'max:65535'],
            'targets.*.weight' => ['sometimes', 'integer', 'min:1', 'max:100'],
            'health_check' => ['sometimes', 'nullable', 'array:path,interval_seconds,timeout_ms,healthy_threshold,unhealthy_threshold'],
            'health_check.path' => ['required_with:health_check', 'string', 'max:512', 'regex:'.RouteGrammar::PATH_PATTERN, 'not_regex:#(^|/)\.\.?(/|$)#'],
            'health_check.interval_seconds' => ['required_with:health_check', 'integer', 'min:5', 'max:300'],
            'health_check.timeout_ms' => ['required_with:health_check', 'integer', 'min:100', 'max:10000'],
            'health_check.healthy_threshold' => ['required_with:health_check', 'integer', 'min:1', 'max:10'],
            'health_check.unhealthy_threshold' => ['required_with:health_check', 'integer', 'min:1', 'max:10'],
        ];

        if ($create) {
            $rules['protocol'] = ['sometimes', 'string', 'in:http1'];
        }

        return $rules;
    }

    /**
     * @return array<string, mixed>
     */
    public static function routeFields(bool $create): array
    {
        $req = $create ? 'required' : 'sometimes';

        return [
            'name' => ResourceRules::name($create),
            'description' => ResourceRules::description(),
            'service_id' => [$req, 'string', 'max:64'],
            'methods' => [$req, 'array', 'list', self::methods()],
            'path_match' => [$req, 'string', 'in:prefix,exact'],
            'path' => [$req, 'string', 'max:512', 'regex:'.RouteGrammar::PATH_PATTERN, 'not_regex:#(^|/)\.\.?(/|$)#'],
            'priority' => ['sometimes', 'integer', 'min:0', 'max:1000'],
            'prefix_rewrite' => ['sometimes', 'nullable', 'string', 'max:512', 'regex:'.RouteGrammar::REWRITE_PATTERN, 'not_regex:#(^|/)\.\.?(/|$)#'],
            'auth' => ['sometimes', 'string', 'in:none,api_key,jwt'],
            'jwt_issuer_id' => ['sometimes', 'nullable', 'string', 'max:64'],
            'policy_ids' => ['sometimes', 'array', 'list', 'max:3'],
            'policy_ids.*' => ['string', 'max:64', 'distinct'],
            'retries' => ['sometimes', 'nullable', 'array:num_retries,per_try_timeout_ms'],
            'retries.num_retries' => ['required_with:retries', 'integer', 'min:1', 'max:3'],
            'retries.per_try_timeout_ms' => ['required_with:retries', 'integer', 'min:100', 'max:60000'],
        ];
    }

    /**
     * @return array{path: string, interval_seconds: int, timeout_ms: int, healthy_threshold: int, unhealthy_threshold: int}|null
     */
    public static function healthCheck(mixed $value): ?array
    {
        if (! is_array($value)) {
            return null;
        }

        return [
            'path' => (string) $value['path'],
            'interval_seconds' => (int) $value['interval_seconds'],
            'timeout_ms' => (int) $value['timeout_ms'],
            'healthy_threshold' => (int) $value['healthy_threshold'],
            'unhealthy_threshold' => (int) $value['unhealthy_threshold'],
        ];
    }

    /**
     * @return array{num_retries: int, per_try_timeout_ms: int}|null
     */
    public static function retries(mixed $value): ?array
    {
        if (! is_array($value)) {
            return null;
        }

        return ['num_retries' => (int) $value['num_retries'], 'per_try_timeout_ms' => (int) $value['per_try_timeout_ms']];
    }

    /**
     * @return list<string>
     */
    public static function policyIds(mixed $value): array
    {
        $ids = array_values(array_map('strval', is_array($value) ? $value : []));
        $ids = array_map('strtolower', $ids);
        sort($ids, SORT_STRING);

        return $ids;
    }

    private static function host(): Closure
    {
        return static function (string $attribute, mixed $value, Closure $fail): void {
            if (! is_string($value) || ! UpstreamHost::isValid($value)) {
                $fail('The host must be a lower-case hostname or a canonical dotted-quad IPv4 address.');
            }
        };
    }

    private static function methods(): Closure
    {
        return static function (string $attribute, mixed $value, Closure $fail): void {
            if (is_array($value) && ($error = RouteGrammar::methodsError($value)) !== null) {
                $fail($error);
            }
        };
    }
}
