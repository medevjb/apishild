<?php

declare(strict_types=1);

namespace App\Domain\Gateway;

use App\Domain\Gateway\Rendering\RenderedFragment;
use App\Domain\Gateway\Spec\Spec;

/**
 * Renders a validated domain spec into the canonical Envoy environment fragment
 * (GATEWAY_CONTRACT §5.2). Bound to EnvoyFragmentRenderer in GatewayServiceProvider; the
 * only substitute is the test-only BrokenFragmentRenderer (contract §10).
 *
 * @phpstan-import-type SpecArray from Spec
 */
interface FragmentRenderer
{
    /**
     * @param  SpecArray  $spec
     */
    public function render(array $spec): RenderedFragment;

    public function version(): int;
}
