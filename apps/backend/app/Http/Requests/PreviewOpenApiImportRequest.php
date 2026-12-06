<?php

declare(strict_types=1);

namespace App\Http\Requests;

use App\Domain\Gateway\Spec\RouteGrammar;
use App\Models\Environment;
use Illuminate\Foundation\Http\FormRequest;

/**
 * `POST /environments/{id}/openapi-imports/preview` (owner, admin, editor; API.md §15.7).
 * The document's size is checked by the parser before parsing (413), not here, so the
 * limit and its code are the same for preview and apply.
 */
class PreviewOpenApiImportRequest extends FormRequest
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
        return [
            'document' => ['required', 'string', 'min:1'],
            'format' => ['sometimes', 'string', 'in:auto,json,yaml'],
            'path_prefix' => ['sometimes', 'nullable', 'string', 'max:512', 'regex:'.RouteGrammar::PATH_PATTERN, 'not_regex:#(^|/)\.\.?(/|$)#', 'not_regex:#.+/$#'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'path_prefix.regex' => 'path_prefix must be a route path: "/" or segments of A-Z a-z 0-9 . _ ~ -.',
            'path_prefix.not_regex' => 'path_prefix must not end in "/" (unless it is exactly "/") or contain "." or ".." segments.',
        ];
    }

    public function environment(): Environment
    {
        /** @var Environment */
        return $this->route('environment');
    }

    public function document(): string
    {
        return (string) $this->validated('document');
    }

    /**
     * @return 'auto'|'json'|'yaml'
     */
    public function documentFormat(): string
    {
        $format = $this->validated('format', 'auto');

        return match ($format) {
            'json' => 'json',
            'yaml' => 'yaml',
            default => 'auto',
        };
    }

    public function pathPrefix(): ?string
    {
        $prefix = $this->validated('path_prefix');

        return is_string($prefix) ? $prefix : null;
    }
}
