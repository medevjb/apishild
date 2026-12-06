<?php

declare(strict_types=1);

namespace App\Http\Requests;

use App\Models\Environment;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Validator;

final class CreateJwtIssuerRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->can('editGateway', $this->environment()) ?? false;
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return IssuerRules::fields(true);
    }

    /**
     * @return array<int, callable(Validator): void>
     */
    public function after(): array
    {
        return [
            function (Validator $validator): void {
                $source = $this->input('jwks_source');
                $url = $this->input('jwks_url');

                if ($source === 'url') {
                    if (! is_string($url) || $url === '') {
                        $validator->errors()->add('jwks_url', 'The jwks_url field is required when jwks_source is url.');
                    }

                    if ($this->exists('jwks')) {
                        $validator->errors()->add('jwks', 'The jwks field is only allowed when jwks_source is inline.');
                    }
                } elseif ($source === 'inline') {
                    if (! $this->exists('jwks')) {
                        $validator->errors()->add('jwks', 'The jwks field is required when jwks_source is inline.');
                    }

                    if ($url !== null) {
                        $validator->errors()->add('jwks_url', 'The jwks_url field is only allowed when jwks_source is url.');
                    }
                }
            },
        ];
    }

    public function environment(): Environment
    {
        /** @var Environment */
        return $this->route('environment');
    }

    /**
     * @return array{name: string, description?: string|null, issuer: string, audiences: list<string>, algorithms: list<string>, clock_skew_seconds?: int, jwks_source: string, jwks_url?: string|null, jwks?: mixed}
     */
    public function payload(): array
    {
        $data = IssuerRules::normalize($this->safe()->only(['name', 'description', 'issuer', 'audiences', 'algorithms', 'clock_skew_seconds', 'jwks_source', 'jwks_url']));

        if ($this->exists('jwks')) {
            $data['jwks'] = $this->input('jwks');
        }

        /** @var array{name: string, description?: string|null, issuer: string, audiences: list<string>, algorithms: list<string>, clock_skew_seconds?: int, jwks_source: string, jwks_url?: string|null, jwks?: mixed} */
        return $data;
    }
}
