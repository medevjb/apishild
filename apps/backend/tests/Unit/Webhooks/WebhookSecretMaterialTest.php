<?php

use App\Domain\Webhooks\InvalidWebhookSecretKey;
use App\Domain\Webhooks\WebhookSecretFormat;
use App\Domain\Webhooks\WebhookSecretKey;
use App\Http\Errors\ApiException;
use Symfony\Component\Process\Process;

/*
| GATEWAY_CONTRACT §16.5 (sealing, cross-language vector), §16.6 (key), DOMAIN_MODEL §8.2
| (fingerprint) and the per-provider secret rules of openapi createWebhookSecret (WH-10).
*/

const VECTOR_KEY = '000102030405060708090a0b0c0d0e0f101112131415161718191a1b1c1d1e1f';
const VECTOR_SECRET = "It's a Secret to Everybody";

it('§16.5 seals the cross-language test vector byte for byte (nonce injected) and fingerprints it as 98f9487c', function () {
    $key = WebhookSecretKey::fromConfig(VECTOR_KEY);
    $aad = WebhookSecretKey::aad('0190a1b2-0000-7000-8000-000000000001', '0190a1b2-0000-7000-8000-000000000002', '0190a1b2-0000-7000-8000-000000000003');

    expect($aad)->toBe('apishield:whsec:v1:0190a1b2-0000-7000-8000-000000000001:0190a1b2-0000-7000-8000-000000000002:0190a1b2-0000-7000-8000-000000000003')
        ->and($key->seal(VECTOR_SECRET, $aad, (string) hex2bin('a0a1a2a3a4a5a6a7a8a9aaab')))->toBe('oKGio6Slpqeoqaqrr2xbXmWqIuwHBvW2c1q0sVDpL3XgziAD+Hc4ZCAh+t3G8vXr6Yok56g9')
        ->and($key->fingerprint(VECTOR_SECRET))->toBe('98f9487c')
        // GitHub's published vector for the same secret (what the policy service verifies).
        ->and('sha256='.hash_hmac('sha256', 'Hello, World!', VECTOR_SECRET))->toBe('sha256=757107ea0eb2509fc211221cce984b8a37570b6d7586c22c46f4379c8b043e17');
});

it('§16.5 uses a fresh nonce per seal, binds the AAD and round-trips with AES-256-GCM', function () {
    $key = WebhookSecretKey::fromConfig(VECTOR_KEY);
    $aad = WebhookSecretKey::aad('0190A1B2-0000-7000-8000-000000000001', '0190a1b2-0000-7000-8000-000000000002', '0190a1b2-0000-7000-8000-000000000003');
    $a = $key->seal(VECTOR_SECRET, $aad);
    $b = $key->seal(VECTOR_SECRET, $aad);

    expect($a)->not->toBe($b)
        ->and($aad)->toContain(':0190a1b2-0000-7000-8000-000000000001:')
        ->and(strlen((string) base64_decode($a, true)))->toBe(12 + strlen(VECTOR_SECRET) + 16)
        ->and($a)->not->toContain(base64_encode(VECTOR_SECRET));

    $open = static function (string $sealed, string $aad): string|false {
        $raw = (string) base64_decode($sealed, true);

        return openssl_decrypt(substr($raw, 12, -16), 'aes-256-gcm', (string) hex2bin(VECTOR_KEY), OPENSSL_RAW_DATA, substr($raw, 0, 12), substr($raw, -16), $aad);
    };

    expect($open($a, $aad))->toBe(VECTOR_SECRET)
        // A record copied to another policy's key does not open (WH-08 relies on this).
        ->and($open($a, WebhookSecretKey::aad('0190a1b2-0000-7000-8000-000000000001', '0190a1b2-0000-7000-8000-000000000009', '0190a1b2-0000-7000-8000-000000000003')))->toBeFalse();

    expect(print_r($key, true))->not->toContain((string) hex2bin(VECTOR_KEY))
        ->and(fn () => serialize($key))->toThrow(LogicException::class)
        ->and(fn () => $key->seal('x', $aad, 'short'))->toThrow(LogicException::class);
});

it('§16.6 the webhook secret key must be exactly 64 lower-case hex characters and is never echoed', function (mixed $value) {
    try {
        WebhookSecretKey::fromConfig($value);
        $this->fail('Invalid webhook secret key accepted.');
    } catch (InvalidWebhookSecretKey $e) {
        expect($e->getMessage())->toContain('APISHIELD_WEBHOOK_SECRET_KEY');

        if (is_string($value) && $value !== '') {
            expect($e->getMessage())->not->toContain($value);
        }
    }
})->with([
    'missing' => [null],
    'empty' => [''],
    '63 hex' => [substr(VECTOR_KEY, 1)],
    '65 hex' => [VECTOR_KEY.'0'],
    'upper case' => [strtoupper(VECTOR_KEY)],
    'base64' => ['AAECAwQFBgcICQoLDA0ODxAREhMUFRYXGBkaGxwdHh8='],
    'non-hex' => [str_repeat('z', 64)],
]);

it('§16.6 secret-handling processes refuse to start without a valid webhook secret key', function () {
    $process = new Process(
        [PHP_BINARY, 'artisan', 'webhook-secrets:resync'],
        dirname(__DIR__, 3),
        ['APISHIELD_WEBHOOK_SECRET_KEY' => 'not-a-key', 'APISHIELD_API_KEY_PEPPER' => str_repeat('ab', 32), 'APP_ENV' => 'local'],
    );
    $process->run();

    expect($process->getExitCode())->not->toBe(0)
        ->and($process->getOutput().$process->getErrorOutput())->toContain('APISHIELD_WEBHOOK_SECRET_KEY')
        ->and($process->getOutput().$process->getErrorOutput())->not->toContain('not-a-key');

    // Commands that never touch secrets still run without it (migrations, gateway-init).
    $list = new Process([PHP_BINARY, 'artisan', 'list', '--raw'], dirname(__DIR__, 3), ['APISHIELD_WEBHOOK_SECRET_KEY' => '', 'APP_ENV' => 'local']);
    $list->run();
    expect($list->getExitCode())->toBe(0)->and($list->getOutput())->toContain('webhook-secrets:resync');
});

it('WH-10 generates only github (64 hex) and standard_webhooks (whsec_ + base64 of 32 bytes) secrets', function () {
    $github = WebhookSecretFormat::generate('github');
    $standard = WebhookSecretFormat::generate('standard_webhooks');

    expect($github)->toMatch('/\A[0-9a-f]{64}\z/')
        ->and($github)->not->toBe(WebhookSecretFormat::generate('github'))
        ->and($standard)->toStartWith('whsec_')
        ->and(strlen((string) base64_decode(substr($standard, 6), true)))->toBe(32);

    // Generated values pass their own provider's format rules.
    WebhookSecretFormat::assertValid('github', $github);
    WebhookSecretFormat::assertValid('standard_webhooks', $standard);

    foreach (['stripe', 'slack'] as $provider) {
        expect(fn () => WebhookSecretFormat::generate($provider))
            ->toThrow(fn (ApiException $e) => expect([$e->status, $e->errorCode, array_keys($e->fields)])->toBe([422, 'validation_failed', ['generate']]));
    }
});

it('WH-10 per-provider secret formats', function (string $provider, string $secret, bool $valid) {
    $check = fn () => WebhookSecretFormat::assertValid($provider, $secret);

    if ($valid) {
        $check();
        expect(true)->toBeTrue();

        return;
    }

    expect($check)->toThrow(function (ApiException $e) use ($secret) {
        expect([$e->status, $e->errorCode, array_keys($e->fields)])->toBe([422, 'validation_failed', ['secret']])
            ->and(json_encode($e->fields).$e->getMessage())->not->toContain($secret);
    });
})->with([
    'github printable' => ['github', "It's a Secret to Everybody", false],
    'github 16 chars' => ['github', str_repeat('a', 16), true],
    'github 15 chars' => ['github', str_repeat('a', 15), false],
    'github 512 chars' => ['github', str_repeat('a', 512), true],
    'github 513 chars' => ['github', str_repeat('a', 513), false],
    'github tab' => ['github', "abcdefgh\tabcdefgh", false],
    'github trailing newline' => ['github', str_repeat('a', 20)."\n", false],
    'github non-ascii' => ['github', str_repeat('a', 16).'é', false],
    'slack hex' => ['slack', '8f742231b10e8888abcd99yyyzzz85a5', true],
    'stripe whsec' => ['stripe', 'whsec_'.str_repeat('Ab3', 10), true],
    'stripe without prefix' => ['stripe', str_repeat('Ab3', 10), false],
    'standard 24 bytes' => ['standard_webhooks', 'whsec_'.base64_encode(str_repeat("\x01", 24)), true],
    'standard 64 bytes' => ['standard_webhooks', 'whsec_'.base64_encode(str_repeat("\x02", 64)), true],
    'standard 23 bytes' => ['standard_webhooks', 'whsec_'.base64_encode(str_repeat("\x03", 23)), false],
    'standard 65 bytes' => ['standard_webhooks', 'whsec_'.base64_encode(str_repeat("\x04", 65)), false],
    'standard unpadded' => ['standard_webhooks', 'whsec_'.rtrim(base64_encode(str_repeat("\x05", 25)), '='), false],
    'standard url alphabet' => ['standard_webhooks', 'whsec_'.strtr(base64_encode(str_repeat("\xfb\xff", 16)), '+/', '-_'), false],
    'standard no prefix' => ['standard_webhooks', base64_encode(str_repeat("\x06", 32)), false],
    'unknown provider' => ['generic', str_repeat('a', 32), false],
]);
