<?php

declare(strict_types=1);

namespace App\Http\Requests;

use App\Models\Project;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

final class CreateEnvironmentRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->can('createEnvironment', $this->project()) ?? false;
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
                Rule::unique('environments', 'slug')
                    ->where('project_id', $this->project()->id)
                    ->whereNull('deleted_at'),
            ],
            'description' => ResourceRules::description(),
        ];
    }

    public function project(): Project
    {
        /** @var Project */
        return $this->route('project');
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
