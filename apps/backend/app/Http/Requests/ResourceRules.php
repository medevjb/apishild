<?php

declare(strict_types=1);

namespace App\Http\Requests;

/**
 * Field rules shared by project and environment requests (DOMAIN_MODEL §2-3).
 */
final class ResourceRules
{
    public const SLUG_REGEX = '/^[a-z0-9]([a-z0-9-]{0,38}[a-z0-9])?$/';

    /**
     * @return list<string>
     */
    public static function name(bool $required): array
    {
        return [$required ? 'required' : 'sometimes', 'string', 'min:1', 'max:120'];
    }

    /**
     * @return list<string>
     */
    public static function description(): array
    {
        return ['sometimes', 'nullable', 'string', 'max:1000'];
    }

    /**
     * @return list<string>
     */
    public static function version(): array
    {
        return ['required', 'integer', 'min:1'];
    }
}
