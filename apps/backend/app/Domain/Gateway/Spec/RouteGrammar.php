<?php

declare(strict_types=1);

namespace App\Domain\Gateway\Spec;

/**
 * Route field grammar (openapi `RoutePath`, `PrefixRewrite`, `RouteMethods`;
 * DOMAIN_MODEL §5.3 CHECKs). This grammar is the defence against config injection
 * (CFG-01): the character set excludes `%`, `?`, `#`, `;`, `\`, whitespace and `//`.
 */
final class RouteGrammar
{
    public const PATH_PATTERN = '#^(/|(/[A-Za-z0-9._~-]+)+/?)$#D';

    public const REWRITE_PATTERN = '#^(/|(/[A-Za-z0-9._~-]+)+)$#D';

    private const DOT_SEGMENT = '#(^|/)\.\.?(/|$)#';

    public const METHODS = ['DELETE', 'GET', 'HEAD', 'OPTIONS', 'PATCH', 'POST', 'PUT'];

    public static function pathError(string $path, string $pathMatch): ?string
    {
        if (strlen($path) > 512 || preg_match(self::PATH_PATTERN, $path) !== 1 || preg_match(self::DOT_SEGMENT, $path) === 1) {
            return 'The path must start with "/" and contain only A-Z a-z 0-9 . _ ~ - and single "/" separators, without "." or ".." segments.';
        }

        if ($pathMatch === 'prefix' && $path !== '/' && str_ends_with($path, '/')) {
            return 'A prefix path must not end in "/" unless it is exactly "/".';
        }

        return null;
    }

    public static function rewriteError(?string $rewrite, string $pathMatch, string $path): ?string
    {
        if ($rewrite === null) {
            return null;
        }

        if ($pathMatch !== 'prefix') {
            return 'prefix_rewrite is only allowed with path_match "prefix".';
        }

        if (strlen($rewrite) > 512 || preg_match(self::REWRITE_PATTERN, $rewrite) !== 1 || preg_match(self::DOT_SEGMENT, $rewrite) === 1) {
            return 'prefix_rewrite must be "/" or a path without a trailing "/", "." or ".." segments.';
        }

        if ($rewrite === $path) {
            return 'prefix_rewrite must differ from the path.';
        }

        return null;
    }

    /**
     * @param  array<mixed>  $methods
     */
    public static function methodsError(array $methods): ?string
    {
        if ($methods === [] || count($methods) > 7 || ! array_is_list($methods)) {
            return 'Provide 1 to 7 methods, or ["*"].';
        }

        foreach ($methods as $method) {
            if (! is_string($method) || ($method !== '*' && ! in_array($method, self::METHODS, true))) {
                return 'Methods must be GET, HEAD, POST, PUT, PATCH, DELETE, OPTIONS or "*".';
            }
        }

        if (count(array_unique($methods)) !== count($methods)) {
            return 'Methods must not contain duplicates.';
        }

        if (in_array('*', $methods, true) && count($methods) > 1) {
            return '"*" cannot be combined with other methods.';
        }

        return null;
    }

    /**
     * Methods two routes both match (`*` overlaps everything), sorted.
     *
     * @param  list<string>  $a
     * @param  list<string>  $b
     * @return list<string>
     */
    public static function overlap(array $a, array $b): array
    {
        if ($a === ['*']) {
            return Spec::canonicalMethods($b);
        }

        if ($b === ['*']) {
            return Spec::canonicalMethods($a);
        }

        return Spec::canonicalMethods(array_values(array_intersect($a, $b)));
    }
}
