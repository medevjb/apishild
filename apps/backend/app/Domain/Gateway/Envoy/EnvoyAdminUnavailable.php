<?php

declare(strict_types=1);

namespace App\Domain\Gateway\Envoy;

use RuntimeException;

/**
 * The admin socket could not answer. `kind` is the gateway_nodes.last_error code.
 */
final class EnvoyAdminUnavailable extends RuntimeException
{
    public const SOCKET_UNREACHABLE = 'socket_unreachable';

    public const TIMEOUT = 'timeout';

    public const BAD_RESPONSE = 'bad_response';

    public function __construct(public readonly string $kind, string $message = '')
    {
        parent::__construct($message === '' ? "Envoy admin: {$kind}" : $message);
    }
}
