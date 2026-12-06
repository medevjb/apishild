<?php

declare(strict_types=1);

namespace App\Domain\Telemetry;

use RuntimeException;

/**
 * Invalid telemetry retention configuration: the application refuses to boot
 * (DOMAIN_MODEL §7.6). The message names the variable, never a secret.
 */
final class InvalidRetention extends RuntimeException {}
