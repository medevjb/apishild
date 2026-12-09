<?php

declare(strict_types=1);

namespace App\Domain\Webhooks;

use App\Http\Errors\ApiException;
use SensitiveParameter;

/**
 * Per-provider secret rules (openapi createWebhookSecret, GATEWAY_CONTRACT §16.4):
 * `github`, `stripe`, `slack` take 16–512 printable ASCII characters without whitespace
 * (`stripe` must start with `whsec_`); `standard_webhooks` takes `whsec_` + standard
 * padded base64 decoding to 24–64 bytes. Only `github` (64 hex) and `standard_webhooks`
 * (`whsec_` + base64 of 32 random bytes) can be generated: Stripe and Slack issue the
 * secret themselves. Messages never contain the value.
 */
final class WebhookSecretFormat
{
    public const PROVIDERS = ['github', 'stripe', 'slack', 'standard_webhooks'];

    public const GENERATABLE = ['github', 'standard_webhooks'];

    private const PRINTABLE = '/\A[\x21-\x7E]{16,512}\z/';

    private const BASE64 = '/\A(?:[A-Za-z0-9+\/]{4})*(?:[A-Za-z0-9+\/]{2}==|[A-Za-z0-9+\/]{3}=)?\z/';

    /**
     * @throws ApiException 422 validation_failed on `secret`
     */
    public static function assertValid(string $provider, #[SensitiveParameter] string $secret): void
    {
        $valid = match ($provider) {
            'github', 'slack' => preg_match(self::PRINTABLE, $secret) === 1,
            'stripe' => preg_match(self::PRINTABLE, $secret) === 1 && str_starts_with($secret, 'whsec_'),
            'standard_webhooks' => self::standardWebhooks($secret),
            default => false,
        };

        if (! $valid) {
            throw ApiException::fieldInvalid('secret', self::message($provider));
        }
    }

    /**
     * @throws ApiException 422 validation_failed on `generate` for stripe and slack
     */
    public static function generate(string $provider): string
    {
        return match ($provider) {
            'github' => bin2hex(random_bytes(32)),
            'standard_webhooks' => 'whsec_'.base64_encode(random_bytes(32)),
            default => throw ApiException::fieldInvalid('generate', 'This provider issues its own signing secret: paste it in "secret" instead.'),
        };
    }

    private static function standardWebhooks(#[SensitiveParameter] string $secret): bool
    {
        if (! str_starts_with($secret, 'whsec_')) {
            return false;
        }

        $encoded = substr($secret, 6);

        if (preg_match(self::BASE64, $encoded) !== 1) {
            return false;
        }

        $decoded = base64_decode($encoded, true);

        return $decoded !== false && strlen($decoded) >= 24 && strlen($decoded) <= 64 && base64_encode($decoded) === $encoded;
    }

    private static function message(string $provider): string
    {
        return match ($provider) {
            'stripe' => 'A Stripe signing secret starts with "whsec_" and has 16 to 512 printable characters without spaces.',
            'standard_webhooks' => 'A Standard Webhooks secret is "whsec_" followed by standard base64 that decodes to 24 to 64 bytes.',
            default => 'The secret must be 16 to 512 printable ASCII characters without spaces.',
        };
    }
}
