<?php

declare(strict_types=1);

namespace App\Http\Requests;

use App\Models\Organization;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

final class CreateProjectRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->can('createProject', $this->organization()) ?? false;
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'name' => ResourceRules::name(true),
            'slug' => [
                'required', 'string', 'max:40', 'regex:'.ResourceRules::SLUG_REGEX,
                Rule::unique('projects', 'slug')
                    ->where('organization_id', $this->organization()->id)
                    ->whereNull('deleted_at'),
            ],
            'description' => ResourceRules::description(),
        ];
    }

    public function organization(): Organization
    {
        /** @var Organization */
        return $this->route('organization');
    }

    /**
     * @return array{name: string, slug: string, description?: string|null}
     */
    public function payload(): array
    {
        /** @var array{name: string, slug: string, description?: string|null} */
        return $this->safe()->only(['name', 'slug', 'description']);
    }
}
