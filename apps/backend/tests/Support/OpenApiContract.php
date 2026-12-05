<?php

declare(strict_types=1);

namespace Tests\Support;

use Illuminate\Testing\TestResponse;
use Opis\JsonSchema\Errors\ErrorFormatter;
use Opis\JsonSchema\Validator;
use PHPUnit\Framework\Assert;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Yaml\Yaml;

/**
 * API-06 contract check: validates real responses against docs/openapi.yaml with a
 * JSON Schema 2020-12 validator (opis/json-schema). Checks that the status code is
 * documented for the operation, the body matches the documented schema, and that the
 * documented headers (X-Request-Id, Location, Retry-After) are present and well-formed.
 */
final class OpenApiContract
{
    private const BASE_URI = 'https://contract.apishield.test/openapi.json';

    /** @var array<string, mixed>|null */
    private static ?array $document = null;

    private static ?Validator $validator = null;

    public static function path(): string
    {
        return dirname(__DIR__, 4).'/docs/openapi.yaml';
    }

    /**
     * @return array<string, mixed>
     */
    public static function document(): array
    {
        if (self::$document === null) {
            /** @var array<string, mixed> $doc */
            $doc = Yaml::parseFile(self::path());
            self::$document = $doc;
        }

        return self::$document;
    }

    /**
     * Finds the operation for a concrete request path, or null when the path is not part
     * of the contract.
     *
     * @return array{template: string, operation: array<string, mixed>}|null
     */
    public static function operation(string $method, string $path): ?array
    {
        /** @var array<string, array<string, mixed>> $paths */
        $paths = self::document()['paths'];
        $method = strtolower($method);

        foreach ($paths as $template => $item) {
            $regex = '#^'.preg_replace('#\\\\\{[^/]+?\\\\\}#', '[^/]+', preg_quote($template, '#')).'$#';

            if (preg_match($regex, $path) === 1 && isset($item[$method]) && is_array($item[$method])) {
                /** @var array<string, mixed> $operation */
                $operation = $item[$method];

                return ['template' => $template, 'operation' => $operation];
            }
        }

        return null;
    }

    /**
     * @param  TestResponse<Response>  $response
     */
    public static function assertResponse(string $method, string $path, TestResponse $response): void
    {
        $match = self::operation($method, $path);

        Assert::assertNotNull($match, "{$method} {$path} is not in docs/openapi.yaml.");

        $status = (string) $response->getStatusCode();
        /** @var array<string, mixed> $responses */
        $responses = $match['operation']['responses'] ?? [];

        Assert::assertArrayHasKey(
            $status,
            $responses,
            sprintf('%s %s returned undocumented status %s. Body: %s', strtoupper($method), $match['template'], $status, (string) $response->getContent()),
        );

        $definition = self::deref($responses[$status]);

        /** @var array<string, mixed> $headers */
        $headers = $definition['headers'] ?? [];

        foreach (array_keys($headers) as $header) {
            if ($header === 'Set-Cookie') {
                continue;
            }

            // Conditional on 200 (getDeployment: only while the deployment is active).
            if ($header === 'Retry-After' && $status === '200') {
                continue;
            }

            Assert::assertTrue($response->headers->has($header), "Documented header {$header} missing on {$status} {$match['template']}.");
        }

        if (isset($headers['X-Request-Id'])) {
            Assert::assertMatchesRegularExpression('/^[A-Za-z0-9._-]{8,64}$/', (string) $response->headers->get('X-Request-Id'));
        }

        if (isset($headers['Retry-After']) && $response->headers->has('Retry-After')) {
            Assert::assertGreaterThanOrEqual(1, (int) $response->headers->get('Retry-After'));
        }

        $schema = $definition['content']['application/json']['schema'] ?? null;

        if ($schema === null) {
            Assert::assertSame('', (string) $response->getContent(), "{$status} {$match['template']} must have no body.");

            return;
        }

        self::assertMatchesSchema(json_decode((string) $response->getContent()), $schema, "{$status} {$method} {$match['template']}");
    }

    /**
     * @param  array<string, mixed>|string  $schema  A schema array or a component name.
     */
    public static function assertMatchesSchema(mixed $data, array|string $schema, string $context = ''): void
    {
        if (is_string($schema)) {
            $schema = ['$ref' => '#/components/schemas/'.$schema];
        }

        $schemaObject = json_decode((string) json_encode(self::absolutiseRefs($schema)));
        $result = self::validator()->validate($data, $schemaObject);

        if (! $result->isValid()) {
            $error = $result->error();
            $messages = $error === null ? [] : (new ErrorFormatter)->formatFlat($error);

            Assert::fail(sprintf(
                "Response does not match the OpenAPI schema (%s):\n%s\nBody: %s",
                $context,
                implode("\n", $messages),
                json_encode($data),
            ));
        }

        Assert::assertTrue(true);
    }

    private static function validator(): Validator
    {
        if (self::$validator === null) {
            $validator = new Validator;
            $validator->setMaxErrors(20);
            $validator->parser()->setDefaultDraftVersion('2020-12');
            $validator->resolver()?->registerRaw(
                (string) json_encode(self::absolutiseRefs(self::document()), JSON_UNESCAPED_SLASHES),
                self::BASE_URI,
            );
            self::$validator = $validator;
        }

        return self::$validator;
    }

    /**
     * @param  array<string, mixed>  $node
     * @return array<string, mixed>
     */
    private static function deref(array $node): array
    {
        while (isset($node['$ref']) && is_string($node['$ref'])) {
            $node = self::pointer($node['$ref']);
        }

        return $node;
    }

    /**
     * @return array<string, mixed>
     */
    private static function pointer(string $ref): array
    {
        $node = self::document();

        foreach (explode('/', substr($ref, 2)) as $segment) {
            $segment = str_replace(['~1', '~0'], ['/', '~'], $segment);
            /** @var array<string, mixed> $node */
            $node = $node[$segment];
        }

        return $node;
    }

    private static function absolutiseRefs(mixed $node): mixed
    {
        if (! is_array($node)) {
            return $node;
        }

        foreach ($node as $key => $value) {
            if ($key === '$ref' && is_string($value) && str_starts_with($value, '#/')) {
                $node[$key] = self::BASE_URI.$value;
            } else {
                $node[$key] = self::absolutiseRefs($value);
            }
        }

        return $node;
    }
}
