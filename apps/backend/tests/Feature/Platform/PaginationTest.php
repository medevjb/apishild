<?php

use App\Models\Project;
use Tests\Support\ApiClient;
use Tests\Support\Tenants;

beforeEach(function () {
    tenants();
    // 7 projects; several share a name so ordering must fall back to the id tie-breaker.
    foreach (['Bravo', 'Alpha', 'Bravo', 'Charlie', 'Bravo', 'Alpha'] as $i => $name) {
        Project::query()->create(['organization_id' => Tenants::org('acme'), 'name' => $name, 'slug' => 'p'.$i]);
    }
});

function projectsUrl(): string
{
    return '/api/v1/organizations/'.Tenants::org('acme').'/projects';
}

/**
 * @return list<string>
 */
function walkPages(ApiClient $client, array $query): array
{
    $ids = [];
    $cursor = null;
    $guard = 0;

    do {
        $response = $client->get(projectsUrl(), $query + ($cursor ? ['cursor' => $cursor] : []))->assertOk();
        expect(count($response->json('data')))->toBeLessThanOrEqual($query['limit']);
        $ids = array_merge($ids, array_column($response->json('data'), 'id'));
        $cursor = $response->json('meta.next_cursor');
    } while ($cursor !== null && ++$guard < 20);

    return $ids;
}

it('API-04 walks every page in a stable, total order with the id tie-breaker', function (string $sort) {
    $client = as_('acme', 'viewer');
    $expected = Project::query()
        ->where('organization_id', Tenants::org('acme'))
        ->orderBy(ltrim($sort, '-'), str_starts_with($sort, '-') ? 'desc' : 'asc')
        ->orderBy('id', str_starts_with($sort, '-') ? 'desc' : 'asc')
        ->pluck('id')
        ->all();

    $ids = walkPages($client, ['limit' => 2, 'sort' => $sort]);

    expect($ids)->toBe($expected)->and($ids)->toHaveCount(7);
    // Repeating the walk yields the same order.
    expect(walkPages($client, ['limit' => 2, 'sort' => $sort]))->toBe($ids);
})->with(['name', '-name', 'created_at', '-created_at']);

it('API-04 prev_cursor returns the previous page', function () {
    $client = as_('acme', 'viewer');

    $first = $client->get(projectsUrl(), ['limit' => 3])->assertOk();
    expect($first->json('meta.prev_cursor'))->toBeNull()->and($first->json('meta.next_cursor'))->not->toBeNull();

    $second = $client->get(projectsUrl(), ['limit' => 3, 'cursor' => $first->json('meta.next_cursor')])->assertOk();
    expect($second->json('meta.prev_cursor'))->not->toBeNull();

    $back = $client->get(projectsUrl(), ['limit' => 3, 'cursor' => $second->json('meta.prev_cursor')])->assertOk();
    expect(array_column($back->json('data'), 'id'))->toBe(array_column($first->json('data'), 'id'))
        ->and($back->json('meta.prev_cursor'))->toBeNull();

    $last = $client->get(projectsUrl(), ['limit' => 3, 'cursor' => $second->json('meta.next_cursor')])->assertOk();
    expect($last->json('data'))->toHaveCount(1)->and($last->json('meta.next_cursor'))->toBeNull();
});

it('API-04 page size outside 1..100 or non-integer is 422; default is 25', function () {
    $client = as_('acme', 'viewer');

    foreach ([0, 101, -1, 'abc', '1.5'] as $limit) {
        $client->get(projectsUrl(), ['limit' => $limit])
            ->assertStatus(422)
            ->assertJsonStructure(['error' => ['fields' => ['limit']]]);
    }

    expect($client->get(projectsUrl())->json('meta.limit'))->toBe(25)
        ->and($client->get(projectsUrl(), ['limit' => 100])->json('meta.limit'))->toBe(100);
});

it('API-04 a cursor is bound to its sort and filters', function () {
    $client = as_('acme', 'viewer');
    $cursor = $client->get(projectsUrl(), ['limit' => 2, 'sort' => 'name'])->json('meta.next_cursor');

    $client->get(projectsUrl(), ['limit' => 2, 'sort' => '-name', 'cursor' => $cursor])
        ->assertStatus(422)
        ->assertJsonStructure(['error' => ['fields' => ['cursor']]]);
    $client->get(projectsUrl(), ['limit' => 2, 'sort' => 'name', 'q' => 'a', 'cursor' => $cursor])->assertStatus(422);
    // Limit is not part of the binding.
    $client->get(projectsUrl(), ['limit' => 3, 'sort' => 'name', 'cursor' => $cursor])->assertOk();
});

it('API-04 malformed cursors are 422', function (string $cursor) {
    as_('acme', 'viewer')->get(projectsUrl(), ['cursor' => $cursor])
        ->assertStatus(422)
        ->assertJsonPath('error.fields.cursor.0', 'The cursor is invalid.');
})->with([
    'garbage' => '!!!not-base64!!!',
    'json not object' => rtrim(strtr(base64_encode('"x"'), '+/', '-_'), '='),
    'bad id' => rtrim(strtr(base64_encode('{"n":true,"v":"a","i":"1 OR 1=1","f":"x"}'), '+/', '-_'), '='),
]);

it('API-05 unknown sort fields are 422; SQL metacharacters in q are bound literally', function () {
    $client = as_('acme', 'viewer');

    $client->get(projectsUrl(), ['sort' => 'password'])->assertStatus(422)->assertJsonStructure(['error' => ['fields' => ['sort']]]);
    $client->get(projectsUrl(), ['sort' => 'name; DROP TABLE projects'])->assertStatus(422);
    $client->get(projectsUrl(), ['q' => str_repeat('x', 101)])->assertStatus(422);

    expect($client->get(projectsUrl(), ['q' => "' OR 1=1 --"])->assertOk()->json('data'))->toBe([])
        ->and($client->get(projectsUrl(), ['q' => '%'])->assertOk()->json('data'))->toBe([])
        ->and($client->get(projectsUrl(), ['q' => '_'])->assertOk()->json('data'))->toBe([])
        ->and(count($client->get(projectsUrl(), ['q' => 'BRAVO'])->assertOk()->json('data')))->toBe(3)
        ->and(Project::query()->count())->toBeGreaterThan(0);
});

it('unknown filter parameters are ignored', function () {
    expect(count(as_('acme', 'viewer')->get(projectsUrl(), ['color' => 'red'])->assertOk()->json('data')))->toBe(7);
});
