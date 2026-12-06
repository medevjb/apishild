<?php

declare(strict_types=1);

namespace App\Domain\Gateway\Rendering;

use LogicException;

/**
 * The renderer produced output that breaks a GATEWAY_CONTRACT §13.4.5 invariant (CFG-16).
 * This is a renderer bug: validate answers 500 and publish fails; nothing is written.
 */
final class RendererInvariantViolated extends LogicException {}
