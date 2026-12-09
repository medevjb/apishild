<?php

declare(strict_types=1);

namespace App\Domain\Webhooks;

use RuntimeException;

final class InvalidWebhookSecretKey extends RuntimeException {}
