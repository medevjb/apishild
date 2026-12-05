<?php

declare(strict_types=1);

namespace App\Domain\Gateway\Destinations;

use RuntimeException;

final class DnsResolutionFailed extends RuntimeException {}
