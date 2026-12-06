<?php

declare(strict_types=1);

namespace App\Http\Requests;

use App\Models\Environment;
use Illuminate\Foundation\Http\FormRequest;

final class CreateConsumerRequest extends FormRequest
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
        return ['name' => ResourceRules::name(true), 'description' => ResourceRules::description()];
    }

    public function environment(): Environment
    {
        /** @var Environment */
        return $this->route('environment');
    }

    /**
     * @return array{name: string, description?: string|null}
     */
    public function payload(): array
    {
        /** @var array{name: string, description?: string|null} */
        return $this->safe()->only(['name', 'description']);
    }
}
