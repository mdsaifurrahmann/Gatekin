<?php

use App\Enums\PolicyMatcher;
use App\Enums\PolicyScope;
use App\Enums\Role;
use App\Models\ApprovalRequest;
use App\Models\Computer;
use App\Models\Policy;
use App\Models\User;
use App\Support\Catalog;

it('ships a valid catalog with unique slugs', function () {
    $apps = Catalog::all();

    expect($apps)->not->toBeEmpty()
        ->and(collect($apps)->pluck('slug')->duplicates())->toBeEmpty();
    foreach ($apps as $app) {
        expect($app['publishers'])->not->toBeEmpty();
    }
});

it('matches requests to catalog apps by team id or publisher name', function () {
    expect(Catalog::match('Figma, Inc. (T8RA8NE3B7)'))->toBe(['Figma'])
        ->and(Catalog::match('Figma, Inc.'))->toBe(['Figma'])
        ->and(Catalog::match('Unknown Corp'))->toBe([])
        ->and(Catalog::match(null))->toBe([])
        ->and(Catalog::ruleValue('Figma, Inc. (T8RA8NE3B7)'))->toBe('T8RA8NE3B7')
        ->and(Catalog::ruleValue('CN=Zoom Video Communications, Inc.'))->toBe('Zoom Video Communications, Inc.');
});

it('allows and removes a catalog app as global publisher rules', function () {
    $this->actingAs(User::factory()->create());

    $this->put(route('applications.update', 'figma'), ['allowed' => true])->assertRedirect();
    expect(Policy::where('matcher', PolicyMatcher::Publisher)->where('scope', PolicyScope::Global)->pluck('value')->sort()->values()->all())
        ->toBe(['Figma, Inc.', 'T8RA8NE3B7']);

    $this->get(route('applications.index'))->assertInertia(fn ($page) => $page->where('apps.'.collect(Catalog::all())->search(fn ($a) => $a['slug'] === 'figma').'.allowed', true));

    $this->put(route('applications.update', 'figma'), ['allowed' => false]);
    expect(Policy::count())->toBe(0);
});

it('keeps catalog changes away from auditors', function () {
    $this->actingAs(User::factory()->role(Role::Auditor)->create())
        ->put(route('applications.update', 'figma'), ['allowed' => true])->assertForbidden();
});

it('approves every app from a publisher and closes matching requests', function () {
    $computer = Computer::factory()->create();
    $first = ApprovalRequest::factory()->for($computer)->create(['publisher' => 'Figma, Inc. (T8RA8NE3B7)', 'file_name' => 'Figma.app']);
    $other = ApprovalRequest::factory()->for($computer)->create(['publisher' => 'Figma, Inc. (T8RA8NE3B7)', 'file_name' => 'Figma Agent.app']);

    $this->actingAs(User::factory()->create())
        ->post(route('requests.approve', $first), ['scope' => 'computer', 'duration' => 'always', 'match' => 'publisher'])
        ->assertRedirect();

    $policy = Policy::sole();
    expect($policy->matcher)->toBe(PolicyMatcher::Publisher)
        ->and($policy->value)->toBe('T8RA8NE3B7')
        ->and($policy->name)->toBe('Figma')
        ->and($other->fresh()->status->value)->toBe('approved');
});

it('refuses a publisher approval for an unsigned file', function () {
    $request = ApprovalRequest::factory()->create(['publisher' => null]);

    $this->actingAs(User::factory()->create())
        ->post(route('requests.approve', $request), ['scope' => 'computer', 'duration' => 'always', 'match' => 'publisher'])
        ->assertStatus(422);
});

it('suggests the catalog app on the request', function () {
    ApprovalRequest::factory()->create(['publisher' => 'Slack Technologies, Inc. (BQR82RBBHL)']);

    $this->actingAs(User::factory()->create())
        ->get(route('requests.index'))
        ->assertInertia(fn ($page) => $page->where('requests.0.catalog', ['Slack']));
});
