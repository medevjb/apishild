<?php

declare(strict_types=1);

namespace Tests\Support\Gateway;

use App\Domain\Gateway\FragmentRenderer;
use App\Domain\Gateway\Rendering\CanonicalJson;
use App\Domain\Gateway\Rendering\EnvoyFragmentRenderer;
use App\Domain\Gateway\Rendering\RenderedFragment;

/**
 * Stand-in for the Phase 2 renderer (renderer_version 1) to build pre-upgrade history for
 * UPG-01: the renderer-2 output of a Phase 2 spec without the per-route
 * `typed_per_filter_config`, which is exactly the §6 renderer-1 output (see CFG-04).
 */
final class RendererV1 implements FragmentRenderer
{
    public function render(array $spec): RenderedFragment
    {
        $doc = (new EnvoyFragmentRenderer)->render($spec)->decode();

        foreach (array_keys($doc['virtual_host']['routes'] ?? []) as $i) {
            unset($doc['virtual_host']['routes'][$i]['typed_per_filter_config']);
        }

        return new RenderedFragment(CanonicalJson::encode($doc));
    }

    public function version(): int
    {
        return 1;
    }
}
