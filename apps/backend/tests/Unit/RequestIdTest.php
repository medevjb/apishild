<?php

use App\Support\RequestId;

it('accepts ids matching ^[A-Za-z0-9._-]{8,64}$', function (string $id) {
    expect(RequestId::fromHeader($id))->toBe($id);
})->with(['abcdefgh', 'A.b_c-1234', str_repeat('z', 64), '0193a6b2-7c1e-7a3b-9f10-2b6f4b8e2d11']);

it('generates a UUIDv7 for missing or malformed ids', function (?string $id) {
    expect(RequestId::fromHeader($id))->toMatch('/^[0-9a-f]{8}-[0-9a-f]{4}-7[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/');
})->with([null, '', 'short', str_repeat('a', 65), 'has space ok', "new\nline1234", 'semi;colon1']);
