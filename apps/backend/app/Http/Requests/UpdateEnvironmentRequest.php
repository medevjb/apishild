<?php

declare(strict_types=1);

namespace App\Http\Requests;

use App\Models\Environment;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Validator;

/**
 * Slug is immutable and other unknown fields are ignored (API.md §1); at least one of
 * name/description must be present (`minProperties: 2` with `version`).
 */
final class UpdateEnvironmentRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->can('update', $this->environment()) ?? false;
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'name' => ResourceRules::name(false),
            'description' => ResourceRules::description(),
            'version' => ResourceRules::version(),
        ];
    }

    /**
     * @return array<int, callable(Validator): void>
     */
    public function after(): array
    {
        return [
            function (Validator $validator): void {
                if (! $this->exists('name') && ! $this->exists('description')) {
                    $validator->errors()->add('name', 'Provide at least one of name or description.');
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
     * @return array{name?: string, description?: string|null}
     */
    public function changes(): array
    {
        /** @var array{name?: string, description?: string|null} */
        return $this->safe()->only(['name', 'description']);
    }

    public function expectedVersion(): int
    {
        return $this->integer('version');
    }
}
