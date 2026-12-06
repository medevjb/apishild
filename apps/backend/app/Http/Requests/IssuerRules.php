<?php

declare(strict_types=1);

namespace App\Http\Requests;

use App\Domain\JwtIssuers\JwksFetcher;
use Closure;
use Illuminate\Validation\Rule;

/**
 * Field rules for JWT issuer requests (openapi `CreateJwtIssuerRequest`,
 * `UpdateJwtIssuerRequest`). URL policy (https, port, public addresses) is a fetch failure
 * (`jwks_fetch_failed`), not a validation error; only a malformed URL is rejected here.
 */
final class IssuerRules
{
    public const ALGORITHMS = ['RS256', 'RS384', 'RS512', 'ES256', 'ES384', 'PS256'];

    /**
     * @return array<string, mixed>
     */
    public static function fields(bool $creating): array
    {
        $req = $creating ? 'required' : 'sometimes';

        return [
            'name' => ResourceRules::name($creating),
            'description' => ResourceRules::description(),
            'issuer' => [$req, 'string', 'regex:/\A[\x21-\x7E]{1,512}\z/'],
            'audiences' => [$req, 'array', 'list', 'min:1', 'max:5'],
            'audiences.*' => ['required', 'string', 'distinct:strict', 'regex:/\A[\x21-\x7E]{1,256}\z/'],
            'algorithms' => [$req, 'array', 'list', 'min:1', 'max:6'],
            'algorithms.*' => ['required', 'string', 'distinct:strict', Rule::in(self::ALGORITHMS)],
            'clock_skew_seconds' => ['sometimes', 'integer', 'min:0', 'max:300'],
            'jwks_source' => [$req, 'string', Rule::in(['inline', 'url'])],
            'jwks_url' => ['sometimes', 'nullable', 'string', 'max:2048', self::url()],
            'jwks' => ['sometimes', 'array'],
        ];
    }

    private static function url(): Closure
    {
        return static function (string $attribute, mixed $value, Closure $fail): void {
            if (is_string($value) && JwksFetcher::inspect($value) === 'syntax') {
                $fail('The :attribute field must be a valid https URL without credentials or a fragment.');
            }
        };
    }

    /**
     * @param  array<string, mixed>  $validated
     * @return array<string, mixed>
     */
    public static function normalize(array $validated): array
    {
        if (isset($validated['clock_skew_seconds'])) {
            $validated['clock_skew_seconds'] = (int) $validated['clock_skew_seconds'];
        }

        foreach (['audiences', 'algorithms'] as $list) {
            if (isset($validated[$list]) && is_array($validated[$list])) {
                $validated[$list] = array_values(array_map('strval', $validated[$list]));
            }
        }

        return $validated;
    }
}
