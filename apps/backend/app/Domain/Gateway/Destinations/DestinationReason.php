<?php

declare(strict_types=1);

namespace App\Domain\Gateway\Destinations;

/**
 * Why an upstream target is refused (GATEWAY_CONTRACT §9). `Syntax` is reported as a
 * plain field validation error, not as destination_not_allowed.
 */
enum DestinationReason: string
{
    case Syntax = 'syntax';
    case PortDenied = 'port_denied';
    case InternalName = 'internal_name';
    case NotOnAllowlist = 'not_on_allowlist';
    case IpDeniedRange = 'ip_denied_range';
    case ResolvesToDeniedRange = 'resolves_to_denied_range';
    case Unresolvable = 'unresolvable';

    /**
     * The target field the failure belongs to.
     */
    public function field(): string
    {
        return $this === self::PortDenied ? 'port' : 'host';
    }

    /**
     * Safe message; never contains resolved addresses.
     */
    public function message(): string
    {
        return match ($this) {
            self::Syntax => 'The host must be a lower-case hostname or a canonical dotted-quad IPv4 address.',
            self::PortDenied => 'This destination port is not allowed.',
            self::InternalName => 'This destination is not allowed (internal or reserved name).',
            self::NotOnAllowlist => 'This destination is not allowed (not on the allowlist).',
            self::IpDeniedRange => 'This destination is not allowed (non-public address).',
            self::ResolvesToDeniedRange => 'This destination is not allowed (resolves to a non-public address).',
            self::Unresolvable => 'This destination is not allowed (the hostname could not be resolved).',
        };
    }
}
