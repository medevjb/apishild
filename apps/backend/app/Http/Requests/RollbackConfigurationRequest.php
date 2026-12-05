<?php

declare(strict_types=1);

namespace App\Http\Requests;

use App\Domain\Gateway\Publishing\Idempotency;
use App\Models\Environment;
use Illuminate\Foundation\Http\FormRequest;

final class RollbackConfigurationRequest extends FormRequest
{
    public function authorize(): bool
    {
        if (! ($this->user()?->can('editGateway', $this->environment()) ?? false)) {
            return false;
        }

        // 403 before 400 before 422: the key is checked after authorization, before the body.
        Idempotency::assertValidKey($this->header('Idempotency-Key'));

        return true;
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'configuration_version_id' => ['required', 'string', 'max:64'],
            'note' => ['sometimes', 'nullable', 'string', 'max:500'],
        ];
    }

    public function environment(): Environment
    {
        /** @var Environment */
        return $this->route('environment');
    }

    public function versionId(): string
    {
        return (string) $this->validated('configuration_version_id');
    }

    public function note(): ?string
    {
        $note = $this->validated('note');

        return is_string($note) ? $note : null;
    }

    /**
     * @return array<mixed>
     */
    public function body(): array
    {
        $decoded = json_decode($this->getContent(), true);

        return is_array($decoded) ? $decoded : [];
    }
}
