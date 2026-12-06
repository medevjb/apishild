<?php

declare(strict_types=1);

namespace App\Http\Requests;

use App\Models\Consumer;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Validator;

final class UpdateConsumerRequest extends FormRequest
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
                    $validator->errors()->add('name', 'Provide at least one field to change.');
                }
            },
        ];
    }

    public function consumer(): Consumer
    {
        /** @var Consumer */
        return $this->route('consumer');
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
