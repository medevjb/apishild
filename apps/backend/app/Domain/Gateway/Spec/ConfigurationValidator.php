<?php

declare(strict_types=1);

namespace App\Domain\Gateway\Spec;

use App\Domain\Gateway\Destinations\DestinationReason;
use App\Domain\Gateway\Destinations\DestinationValidator;
use App\Domain\Gateway\Destinations\UpstreamHost;

/**
 * Full domain validation of a spec (draft or rolled-back snapshot): structure, field
 * grammar, references, route collisions, limits and destination rules with live DNS.
 * Returns problems; an empty list means the spec can be rendered safely.
 *
 * @phpstan-import-type SpecArray from Spec
 */
final class ConfigurationValidator
{
    public function __construct(private readonly DestinationValidator $destinations) {}

    /**
     * @param  array<mixed>  $spec
     * @return list<ConfigurationProblem>
     */
    public function validate(array $spec): array
    {
        $environmentId = is_array($spec['environment'] ?? null) && is_string($spec['environment']['id'] ?? null)
            ? $spec['environment']['id'] : '00000000-0000-0000-0000-000000000000';

        if (! SpecShape::isValid($spec)) {
            return [new ConfigurationProblem('validation_failed', 'The configuration snapshot is malformed.', 'environment', $environmentId, null)];
        }

        /** @var SpecArray $spec */
        $problems = [];

        if (count($spec['services']) > Limits::SERVICES) {
            $problems[] = new ConfigurationProblem('limit_exceeded', 'An environment can have at most '.Limits::SERVICES.' services.', 'environment', $environmentId, 'services');
        }

        if (count($spec['routes']) > Limits::ROUTES) {
            $problems[] = new ConfigurationProblem('limit_exceeded', 'An environment can have at most '.Limits::ROUTES.' routes.', 'environment', $environmentId, 'routes');
        }

        $serviceIds = [];

        foreach ($spec['services'] as $service) {
            $serviceIds[$service['id']] = true;
            array_push($problems, ...$this->serviceProblems($service));
        }

        foreach ($spec['routes'] as $route) {
            $id = $route['id'];
            $add = static function (string $code, string $message, ?string $field) use (&$problems, $id): void {
                $problems[] = new ConfigurationProblem($code, $message, 'route', $id, $field);
            };

            if (! isset($serviceIds[$route['service_id']])) {
                $add('reference_invalid', 'The route targets a service that is not part of this environment.', 'service_id');
            }

            if (($error = RouteGrammar::methodsError($route['methods'])) !== null) {
                $add('validation_failed', $error, 'methods');
            }

            if (! in_array($route['path_match'], ['prefix', 'exact'], true)) {
                $add('validation_failed', 'path_match must be "prefix" or "exact".', 'path_match');
            } elseif (($error = RouteGrammar::pathError($route['path'], $route['path_match'])) !== null) {
                $add('validation_failed', $error, 'path');
            } elseif (($error = RouteGrammar::rewriteError($route['prefix_rewrite'], $route['path_match'], $route['path'])) !== null) {
                $add('validation_failed', $error, 'prefix_rewrite');
            }

            if ($route['priority'] < 0 || $route['priority'] > 1000) {
                $add('validation_failed', 'priority must be between 0 and 1000.', 'priority');
            }

            if (! self::validName($route['name'])) {
                $add('validation_failed', 'The name must be 1 to 120 characters.', 'name');
            }
        }

        array_push($problems, ...self::collisions($spec['routes']));

        return ConfigurationProblem::sort($problems);
    }

    /**
     * @param  array{id: string, name: string, protocol: string, connect_timeout_ms: int, request_timeout_ms: int, targets: list<array{host: string, port: int, weight: int}>}  $service
     * @return list<ConfigurationProblem>
     */
    private function serviceProblems(array $service): array
    {
        $problems = [];
        $id = $service['id'];
        $add = static function (string $code, string $message, ?string $field, ?DestinationReason $reason = null) use (&$problems, $id): void {
            $problems[] = new ConfigurationProblem($code, $message, 'service', $id, $field, $reason);
        };

        if (! self::validName($service['name'])) {
            $add('validation_failed', 'The name must be 1 to 120 characters.', 'name');
        }

        if ($service['protocol'] !== 'http1') {
            $add('validation_failed', 'protocol must be "http1".', 'protocol');
        }

        if ($service['connect_timeout_ms'] < 100 || $service['connect_timeout_ms'] > 10000) {
            $add('validation_failed', 'connect_timeout_ms must be between 100 and 10000.', 'connect_timeout_ms');
        }

        if ($service['request_timeout_ms'] < 100 || $service['request_timeout_ms'] > 300000) {
            $add('validation_failed', 'request_timeout_ms must be between 100 and 300000.', 'request_timeout_ms');
        }

        $targets = $service['targets'];

        if ($targets === []) {
            $add('validation_failed', 'A service needs at least one target.', 'targets');
        } elseif (count($targets) > Limits::TARGETS) {
            $add('limit_exceeded', 'A service can have at most '.Limits::TARGETS.' targets.', 'targets');
        }

        $seen = [];

        foreach ($targets as $i => $target) {
            $key = $target['host'].':'.$target['port'];

            if (isset($seen[$key])) {
                $add('validation_failed', 'Targets must be unique by host and port.', "targets.{$i}.host");
            }

            $seen[$key] = true;

            if ($target['weight'] < 1 || $target['weight'] > 100) {
                $add('validation_failed', 'weight must be between 1 and 100.', "targets.{$i}.weight");
            }

            if (! UpstreamHost::isValid($target['host'])) {
                $add('validation_failed', DestinationReason::Syntax->message(), "targets.{$i}.host");

                continue;
            }

            $reason = $this->destinations->check($target['host'], $target['port']);

            if ($reason !== null) {
                $add('destination_not_allowed', $reason->message(), "targets.{$i}.".$reason->field(), $reason);
            }
        }

        return $problems;
    }

    /**
     * Route collision rule (DOMAIN_MODEL §5.3), applied to the whole snapshot.
     *
     * @param  list<array{id: string, name: string, service_id: string, methods: list<string>, path_match: string, path: string, priority: int, prefix_rewrite: string|null}>  $routes
     * @return list<ConfigurationProblem>
     */
    private static function collisions(array $routes): array
    {
        $problems = [];

        foreach ($routes as $i => $a) {
            foreach ($routes as $j => $b) {
                if ($i === $j || $a['priority'] !== $b['priority'] || $a['path_match'] !== $b['path_match'] || $a['path'] !== $b['path']) {
                    continue;
                }

                if (RouteGrammar::overlap($a['methods'], $b['methods']) !== []) {
                    $problems[] = new ConfigurationProblem('route_conflict', "Matches the same requests as route {$b['id']}.", 'route', $a['id'], 'path');
                }
            }
        }

        return $problems;
    }

    private static function validName(string $name): bool
    {
        return trim($name) !== '' && mb_strlen($name) <= 120;
    }
}
