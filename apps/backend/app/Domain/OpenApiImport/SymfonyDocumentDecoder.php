<?php

declare(strict_types=1);

namespace App\Domain\OpenApiImport;

use App\Http\Errors\ApiException;
use Symfony\Component\Yaml\Exception\ParseException;
use Symfony\Component\Yaml\Yaml;

/**
 * JSON via a depth-limited json_decode; YAML via symfony/yaml (ADR-0017 §34) with aliases
 * and every tag (custom, `!php/*`, constants, enums) turned into exceptions, and the
 * parser's own nesting limit. Parser messages are never returned: only a stable code and
 * the line number (OAS-09: no stack trace or internal path).
 */
final class SymfonyDocumentDecoder implements DocumentDecoder
{
    /**
     * json_decode's depth counts one more level than containers: depth d accepts d-1 nested
     * containers.
     */
    private const JSON_DEPTH = self::MAX_DEPTH + 1;

    /**
     * symfony/yaml's limit L accepts L+1 nested blocks.
     */
    private const YAML_NESTING = self::MAX_DEPTH - 1;

    private const YAML_FLAGS = Yaml::PARSE_EXCEPTION_ON_ALIAS | Yaml::PARSE_EXCEPTION_ON_INVALID_TYPE;

    /**
     * Fragments of symfony/yaml 8.2 messages that mean "a tag was used". Matched against
     * the message only to pick the code; the message itself is discarded.
     */
    private const TAG_MESSAGES = [
        'Tags support is not enabled',
        'Object support',
        'could not be parsed as a constant',
        'could not be parsed as an enum',
        'unsupported built-in tag',
        'The built-in tag',
    ];

    public function decode(string $document, string $format): mixed
    {
        return $format === 'json' ? $this->json($document) : $this->yaml($document);
    }

    private function json(string $document): mixed
    {
        $value = json_decode($document, true, self::JSON_DEPTH);
        $error = json_last_error();

        if ($error === JSON_ERROR_NONE) {
            return $value;
        }

        if ($error === JSON_ERROR_DEPTH) {
            throw self::tooDeep();
        }

        if ($error === JSON_ERROR_UTF8 || $error === JSON_ERROR_UTF16) {
            throw self::invalid('invalid_utf8', 'The document contains invalid UTF-8.');
        }

        throw self::invalid('parse_error', 'The document is not valid JSON.');
    }

    private function yaml(string $document): mixed
    {
        try {
            return Yaml::parse($document, self::YAML_FLAGS, self::YAML_NESTING);
        } catch (ParseException $e) {
            $message = $e->getMessage();
            $line = $e->getParsedLine();
            $details = $line > 0 ? ['line' => $line] : [];

            if (str_contains($message, 'Aliases are disabled')) {
                throw ApiException::document('yaml_alias_not_allowed', 'The document uses a YAML alias.', $details);
            }

            foreach (self::TAG_MESSAGES as $fragment) {
                if (str_contains($message, $fragment)) {
                    throw ApiException::document('yaml_tag_not_allowed', 'The document uses a YAML tag.', $details);
                }
            }

            if (str_contains($message, 'Maximum nesting depth')) {
                throw self::tooDeep();
            }

            throw self::invalid('parse_error', 'The document is not valid YAML.', $details);
        }
    }

    public static function tooDeep(): ApiException
    {
        return ApiException::document('document_too_deep', 'The document is nested more than '.self::MAX_DEPTH.' levels deep.', ['max_depth' => self::MAX_DEPTH]);
    }

    /**
     * @param  array<string, mixed>  $details
     */
    public static function invalid(string $reason, string $message, array $details = []): ApiException
    {
        return ApiException::document('invalid_openapi', $message, ['reason' => $reason] + $details);
    }
}
