<?php

use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\ApiClient;
use Tests\Support\Tenants;
use Tests\TestCase;

/*
| Feature tests run inside a transaction on real PostgreSQL (RefreshDatabase).
| Concurrency tests commit real data across connections and clean up after themselves.
*/
pest()->extend(TestCase::class)->use(RefreshDatabase::class)->in('Feature');
pest()->extend(TestCase::class)->in('Concurrency');

/**
 * A fresh browser-like API client for the current test.
 */
function api(): ApiClient
{
    return new ApiClient(currentTest());
}

function currentTest(): TestCase
{
    /** @var TestCase $test */
    $test = test()->target;

    return $test;
}

/**
 * Seeds the two demo tenants (Acme, Globex) and returns their fixture IDs.
 */
function tenants(): Tenants
{
    currentTest()->seed();

    return new Tenants;
}

/**
 * Logged-in client for a seeded user, e.g. as('acme', 'admin').
 */
function as_(string $tenant, string $role): ApiClient
{
    $client = api();
    $client->login(Tenants::email($tenant, $role))->assertOk();

    return $client;
}
