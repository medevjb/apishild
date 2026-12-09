<?php

declare(strict_types=1);

namespace App\Http\Requests;

use App\Models\GatewayPolicy;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Validator;

/**
 * openapi `CreateWebhookSecretRequest`: exactly one of `secret` and `generate: true`, an
 * optional `previous_expires_at` (> now + 60 s, ≤ now + 7 days), no other member. The
 * per-provider secret format is checked by WebhookSecretFormat; the value is never echoed
 * in an error.
 */
final class CreateWebhookSecretRequest extends FormRequest
{
    private const MEMBERS = ['secret', 'generate', 'previous_expires_at'];

    public function authorize(): bool
    {
        // A policy of another type is not a secret container: 404 before any role check.
        if ($this->policy()->type !== 'webhook_signature') {
            abort(404);
        }

        return $this->user()?->can('update', $this->policy()) ?? false;
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'secret' => ['sometimes', 'string', 'min:16', 'max:512'],
            'generate' => ['sometimes'],
            'previous_expires_at' => KeyRules::grace(),
        ];
    }

    /**
     * @return array<int, callable(Validator): void>
     */
    public function after(): array
    {
        return [
            function (Validator $validator): void {
                $body = $this->isJson() ? $this->json()->all() : $this->request->all();

                foreach (array_keys($body) as $member) {
                    if (! in_array($member, self::MEMBERS, true)) {
                        $validator->errors()->add((string) $member, 'Unknown member.');
                    }
                }

                $hasSecret = array_key_exists('secret', $body);
                $hasGenerate = array_key_exists('generate', $body);

                if ($hasGenerate && $body['generate'] !== true) {
                    $validator->errors()->add('generate', 'The generate field must be true when present.');
                } elseif ($hasSecret === $hasGenerate) {
                    $validator->errors()->add($hasSecret ? 'generate' : 'secret', 'Provide exactly one of "secret" or "generate": true.');
                }
            },
        ];
    }

    public function policy(): GatewayPolicy
    {
        /** @var GatewayPolicy */
        return $this->route('policy');
    }

    /**
     * The pasted secret, or null when the server generates one.
     */
    public function secret(): ?string
    {
        $secret = $this->validated('secret');

        return is_string($secret) ? $secret : null;
    }

    public function previousExpiresAt(): ?CarbonImmutable
    {
        return KeyRules::parse($this->validated('previous_expires_at'));
    }
}
