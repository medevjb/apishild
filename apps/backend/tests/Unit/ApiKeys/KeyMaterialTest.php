<?php

use App\Domain\ApiKeys\ApiKeyGenerator;
use App\Domain\ApiKeys\ApiKeyPepper;
use App\Domain\ApiKeys\InvalidPepper;
use Symfony\Component\Process\Process;

/*
| KEY-01, KEY-09, KEY-10 (GATEWAY_CONTRACT §13.5.1–13.5.2).
*/

const TEST_PEPPER = '0123456789abcdef0123456789abcdef0123456789abcdef0123456789abcdef';

it('KEY-01 generates 100,000 keys with ≥ 256 bits of secret and no collision', function () {
    $generator = new ApiKeyGenerator(ApiKeyPepper::fromConfig(TEST_PEPPER));
    $seen = [];

    for ($i = 0; $i < 100000; $i++) {
        $key = $generator->generate('01938f4e-1a00-7000-8000-00000000a003', ApiKeyGenerator::base62(8));
        $seen[substr($key->raw, 22)] = true;
    }

    expect($seen)->toHaveCount(100000)
        // 43 symbols of a 62-symbol alphabet.
        ->and(43 * log(62, 2))->toBeGreaterThan(256.0);
});

it('KEY-10 every key matches the documented format and env_tag is the last 8 hex of the environment id', function () {
    $generator = new ApiKeyGenerator(ApiKeyPepper::fromConfig(TEST_PEPPER));

    for ($i = 0; $i < 1000; $i++) {
        $prefix = $generator->prefix();
        $key = $generator->generate('01938F4E-1A00-7000-8000-0000ABCDEF12', $prefix);

        expect($key->raw)->toMatch(ApiKeyGenerator::FORMAT)
            ->and($key->envTag)->toBe('abcdef12')
            ->and($key->prefix)->toBe($prefix)
            ->and($key->digest)->toBe(hash_hmac('sha256', $key->raw, (string) hex2bin(TEST_PEPPER)));
    }

    // The raw key never shows up in a dump of the value object.
    expect(print_r($key, true))->not->toContain($key->raw)
        ->and(fn () => serialize($key))->toThrow(LogicException::class);
});

it('KEY-10 base62 sampling is unbiased (chi-square over 1,000,000 symbols, p > 0.001)', function () {
    $symbols = ApiKeyGenerator::base62(1000000);
    $counts = count_chars($symbols, 1);
    $expected = 1000000 / 62;

    expect($counts)->toHaveCount(62);

    $chi = 0.0;
    foreach ($counts as $count) {
        $chi += ($count - $expected) ** 2 / $expected;
    }

    // Critical value of chi-square with 61 degrees of freedom at p = 0.001 is 100.9.
    expect($chi)->toBeLessThan(100.9);
});

it('KEY-09 the pepper must be exactly 64 lower-case hex characters and is never echoed', function (mixed $value) {
    try {
        ApiKeyPepper::fromConfig($value);
        $this->fail('Invalid pepper accepted.');
    } catch (InvalidPepper $e) {
        expect($e->getMessage())->toContain('APISHIELD_API_KEY_PEPPER');

        if (is_string($value) && $value !== '') {
            expect($e->getMessage())->not->toContain($value);
        }
    }
})->with([
    'missing' => [null],
    'empty' => [''],
    '63 hex' => [substr(TEST_PEPPER, 1)],
    '65 hex' => [TEST_PEPPER.'0'],
    'upper case' => [strtoupper(TEST_PEPPER)],
    'base64 (openssl rand -base64 32)' => ['q0Qm4bq9P3F6Cw3gq0f1Cz7eQ4bG2v7cX8yH5t1QJxY='],
    'non-hex' => [str_repeat('g', 64)],
]);

it('KEY-09 key-issuing processes refuse to start without a valid pepper', function () {
    $process = new Process(
        [PHP_BINARY, 'artisan', 'api-keys:resync'],
        dirname(__DIR__, 3),
        ['APISHIELD_API_KEY_PEPPER' => 'not-a-pepper', 'APP_ENV' => 'local'],
    );
    $process->run();

    expect($process->getExitCode())->not->toBe(0)
        ->and($process->getOutput().$process->getErrorOutput())->toContain('APISHIELD_API_KEY_PEPPER')
        ->and($process->getOutput().$process->getErrorOutput())->not->toContain('not-a-pepper');

    // Commands that never touch key material still run (migrations, gateway-init).
    $list = new Process([PHP_BINARY, 'artisan', 'list', '--raw'], dirname(__DIR__, 3), ['APISHIELD_API_KEY_PEPPER' => '', 'APP_ENV' => 'local']);
    $list->run();
    expect($list->getExitCode())->toBe(0)->and($list->getOutput())->toContain('gateway:upgrade-renderer');
});
