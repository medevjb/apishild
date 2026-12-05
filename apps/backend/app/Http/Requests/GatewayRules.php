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
        ];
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
