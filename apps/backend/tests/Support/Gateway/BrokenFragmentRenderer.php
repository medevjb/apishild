<?php

declare(strict_types=1);

namespace Tests\Support\Gateway;

use App\Domain\Gateway\FragmentRenderer;
use App\Domain\Gateway\Rendering\CanonicalJson;
use App\Domain\Gateway\Rendering\EnvoyFragmentRenderer;
use App\Domain\Gateway\Rendering\RenderedFragment;
use InvalidArgumentException;

/**
 * Test-only renderer substitution (GATEWAY_CONTRACT §10). Decorates the real renderer and
 * corrupts its canonical output in one named way, so an Envoy-invalid document travels the
 * real digest, composition, lock, write, observe and LKG-restore path. Lives under
 * autoload-dev only: `composer install --no-dev` does not ship it.
 *
 *   rds_invalid_regex   first route's :method matcher becomes safe_regex "^(GET$" (RE2 compile error)
 *   cds_invalid_cluster first cluster's connect_timeout becomes "-1s" (proto validation error)
 *   jwt_invalid_provider first JWT provider's clock_skew_seconds becomes -1 (not a uint32), so
 *                        jwt.json (ECDS, §13.3) is rejected while CDS and RDS stay valid
 */
final class BrokenFragmentRenderer implements FragmentRenderer
{
    public const RDS_INVALID_REGEX = 'rds_invalid_regex';

    public const CDS_INVALID_CLUSTER = 'cds_invalid_cluster';

    public const JWT_INVALID_PROVIDER = 'jwt_invalid_provider';

    public const INVALID_CLOCK_SKEW = -1;

    public const INVALID_REGEX = '^(GET$';

    public const INVALID_DURATION = '-1s';

    public function __construct(
        private readonly string $mode,
        private readonly FragmentRenderer $inner = new EnvoyFragmentRenderer,
    ) {
        if (! in_array($mode, [self::RDS_INVALID_REGEX, self::CDS_INVALID_CLUSTER, self::JWT_INVALID_PROVIDER], true)) {
            throw new InvalidArgumentException("Unknown broken-renderer mode [{$mode}].");
        }
    }

    public function render(array $spec): RenderedFragment
    {
        $fragment = $this->inner->render($spec)->decode();

        if ($this->mode === self::RDS_INVALID_REGEX) {
            /** @var array{routes: list<array{match: array<string, mixed>}>}|null $host */
            $host = $fragment['virtual_host'] ?? null;

            if ($host === null || $host['routes'] === []) {
                throw new InvalidArgumentException('rds_invalid_regex needs at least one route.');
            }

            $host['routes'][0]['match']['headers'] = [[
                'name' => ':method',
                'string_match' => ['safe_regex' => ['regex' => self::INVALID_REGEX]],
            ]];
            $fragment['virtual_host'] = $host;
        } elseif ($this->mode === self::JWT_INVALID_PROVIDER) {
            /** @var list<array{name: string, provider: array<string, mixed>}> $providers */
            $providers = $fragment['jwt_providers'] ?? [];

            if ($providers === []) {
                throw new InvalidArgumentException('jwt_invalid_provider needs at least one jwt route.');
            }

            $providers[0]['provider']['clock_skew_seconds'] = self::INVALID_CLOCK_SKEW;
            $fragment['jwt_providers'] = $providers;
        } else {
            /** @var list<array<string, mixed>> $clusters */
            $clusters = $fragment['clusters'] ?? [];

            if ($clusters === []) {
                throw new InvalidArgumentException('cds_invalid_cluster needs at least one cluster.');
            }

            $clusters[0]['connect_timeout'] = self::INVALID_DURATION;
            $fragment['clusters'] = $clusters;
        }

        return new RenderedFragment(CanonicalJson::encode($fragment));
    }

    public function version(): int
    {
        return $this->inner->version();
    }
}
