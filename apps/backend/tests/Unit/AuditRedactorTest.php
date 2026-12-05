<?php

use App\Domain\Audit\AuditRedactor;

it('AUD-02 keeps only allow-listed fields per resource type', function () {
    $redactor = new AuditRedactor;

    expect($redactor->redact('project', ['id' => '1', 'name' => 'n', 'password' => 'x', 'api_key' => 'y']))
        ->toBe(['id' => '1', 'name' => 'n'])
        ->and($redactor->redact('user', ['id' => '1', 'email' => 'e', 'password' => 'x', 'remember_token' => 't']))
        ->toBe(['id' => '1', 'email' => 'e'])
        ->and($redactor->redact('membership', ['role' => 'owner', 'token' => 't']))->toBe(['role' => 'owner']);
});

it('AUD-02 drops everything for unknown resource types and passes null through', function () {
    $redactor = new AuditRedactor;

    expect($redactor->redact('mystery', ['secret' => 'CANARY7f3a']))->toBe([])
        ->and($redactor->redact('project', null))->toBeNull();
});
