<?php

namespace Database\Factories;

use App\Models\Environment;
use App\Models\Project;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<Environment>
 */
class EnvironmentFactory extends Factory
{
    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'project_id' => Project::factory(),
            'organization_id' => fn (array $attributes): mixed => Project::query()->whereKey($attributes['project_id'])->value('organization_id'),
            'name' => fake()->word(),
            'slug' => 'env-'.fake()->unique()->numerify('########'),
            'description' => null,
        ];
    }
}
