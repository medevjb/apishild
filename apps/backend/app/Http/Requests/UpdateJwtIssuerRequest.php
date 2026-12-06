<?php

declare(strict_types=1);

namespace App\Http\Requests;

use App\Models\JwtIssuer;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Validator;

final class UpdateJwtIssuerRequest extends FormRequest
{
    private const FIELDS = ['name', 'description', 'issuer', 'audiences', 'algorithms', 'clock_skew_seconds', 'jwks_source', 'jwks_url', 'jwks'];

    public function authorize(): bool
    {
        return $this->user()?->can('update', $this->issuer()) ?? false;
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return IssuerRules::fields(false) + ['version' => ResourceRules::version()];
    }

    /**
     * @return array<int, callable(Validator): void>
     */
    public function after(): array
    {
        return [
            function (Validator $validator): void {
                foreach (self::FIELDS as $field) {
                    if ($this->exists($field)) {
                        return;
                    }
                }

                $validator->errors()->add('name', 'Provide at least one field to change.');
            },
        ];
    }

    public function issuer(): JwtIssuer
    {
        /** @var JwtIssuer */
        return $this->route('issuer');
    }

    /**
     * @return array{name?: string, description?: string|null, issuer?: string, audiences?: list<string>, algorithms?: list<string>, clock_skew_seconds?: int, jwks_source?: string, jwks_url?: string|null, jwks?: mixed}
     */
    public function changes(): array
    {
        $data = IssuerRules::normalize($this->safe()->only(['name', 'description', 'issuer', 'audiences', 'algorithms', 'clock_skew_seconds', 'jwks_source', 'jwks_url']));

        if ($this->exists('jwks')) {
            $data['jwks'] = $this->input('jwks');
        }

        /** @var array{name?: string, description?: string|null, issuer?: string, audiences?: list<string>, algorithms?: list<string>, clock_skew_seconds?: int, jwks_source?: string, jwks_url?: string|null, jwks?: mixed} */
        return $data;
    }

    public function expectedVersion(): int
    {
        return $this->integer('version');
    }
}
