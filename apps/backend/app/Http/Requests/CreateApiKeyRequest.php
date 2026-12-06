<?php

declare(strict_types=1);

namespace App\Http\Requests;

use App\Models\Consumer;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Http\FormRequest;

final class CreateApiKeyRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->can('update', $this->consumer()) ?? false;
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return ['name' => ResourceRules::name(true), 'expires_at' => KeyRules::expiry()];
    }

    public function consumer(): Consumer
    {
        /** @var Consumer */
        return $this->route('consumer');
    }

    public function keyName(): string
    {
        return (string) $this->validated('name');
    }

    public function expiresAt(): ?CarbonImmutable
    {
        return KeyRules::parse($this->validated('expires_at'));
    }
}
