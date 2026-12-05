<?php

declare(strict_types=1);

namespace App\Http\Requests;

use App\Domain\Tenancy\Role;
use App\Models\Membership;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

final class UpdateMembershipRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->can('update', $this->membership()) ?? false;
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'role' => ['required', 'string', Rule::enum(Role::class)],
            'version' => ResourceRules::version(),
        ];
    }

    public function membership(): Membership
    {
        /** @var Membership */
        return $this->route('membership');
    }

    public function role(): Role
    {
        return Role::from((string) $this->validated('role'));
    }

    public function expectedVersion(): int
    {
        return $this->integer('version');
    }
}
