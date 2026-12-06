<?php

declare(strict_types=1);

namespace App\Http\Requests;

use App\Models\ApiKey;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Http\FormRequest;

final class RotateApiKeyRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->can('rotate', $this->apiKey()) ?? false;
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'old_key_expires_at' => KeyRules::grace(),
            'expires_at' => KeyRules::expiry(),
            'name' => ResourceRules::name(false),
        ];
    }

    public function apiKey(): ApiKey
    {
        /** @var ApiKey */
        return $this->route('key');
    }

    public function oldKeyExpiresAt(): ?CarbonImmutable
    {
        return KeyRules::parse($this->validated('old_key_expires_at'));
    }

    public function expiresAt(): ?CarbonImmutable
    {
        return KeyRules::parse($this->validated('expires_at'));
    }

    public function newName(): ?string
    {
        $name = $this->validated('name');

        return is_string($name) ? $name : null;
    }
}
