<?php

use App\Enums\Role;
use App\Models\Computer;
use App\Models\Group;
use App\Models\User;
use App\Models\WebCategory;
use App\Models\WebRule;
use App\Support\WebControl;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia as Assert;

function webBlock(Computer $computer): array
{
    $response = agentCall($computer, 'POST', route('agent.sync'), [])->assertOk();

    return decodeBundle($response->json('policy'))['web']['block'];
}

it('sends an empty block list by default', function () {
    expect(webBlock(Computer::factory()->create()))->toBe([]);
});

it('blocks a category for everyone or for one group', function () {
    $this->actingAs(User::factory()->create());
    $sales = Group::factory()->create();
    $dev = Group::factory()->create();
    $inSales = Computer::factory()->for($sales)->create();
    $inDev = Computer::factory()->for($dev)->create();

    $this->put(route('web.categories.update', 'social'), ['group_id' => $sales->id, 'enabled' => true])->assertRedirect();
    $this->put(route('web.categories.update', 'warez'), ['group_id' => null, 'enabled' => true])->assertRedirect();

    expect(webBlock($inSales))->toContain('facebook.com', 'thepiratebay.org')
        ->and(webBlock($inDev))->toContain('thepiratebay.org')->not->toContain('facebook.com');

    $this->put(route('web.categories.update', 'social'), ['group_id' => $sales->id, 'enabled' => false]);
    expect(webBlock($inSales))->not->toContain('facebook.com')
        ->and(WebCategory::count())->toBe(1);
});

it('adds custom domains and lets an allow rule punch a hole in a category', function () {
    $this->actingAs(User::factory()->create());
    $computer = Computer::factory()->create();
    $this->put(route('web.categories.update', 'social'), ['enabled' => true]);

    $this->post(route('web.rules.store'), ['domain' => 'https://www.Example.com/path', 'effect' => 'deny'])->assertRedirect();
    $this->post(route('web.rules.store'), ['domain' => 'linkedin.com', 'effect' => 'allow', 'group_id' => $computer->group_id]);

    $block = webBlock($computer);
    expect($block)->toContain('example.com', 'facebook.com')->not->toContain('linkedin.com')
        ->and(WebRule::where('domain', 'example.com')->exists())->toBeTrue();

    $this->delete(route('web.rules.destroy', WebRule::where('domain', 'linkedin.com')->first()));
    expect(webBlock($computer))->toContain('linkedin.com');
});

it('rejects anything that is not a plain domain', function (string $input) {
    $this->actingAs(User::factory()->create());

    $this->post(route('web.rules.store'), ['domain' => $input, 'effect' => 'deny'])->assertSessionHasErrors('domain');
    expect(WebRule::count())->toBe(0);
})->with(['localhost', "evil.com\n1.2.3.4 bank.com", 'exa mple.com', '1.2.3.4', '-bad.com', '*.example.com']);

it('normalizes domains', function () {
    expect(WebControl::normalize(' HTTP://WWW.Example.COM./x?y '))->toBe('example.com')
        ->and(WebControl::normalize('sub.example.co.uk'))->toBe('sub.example.co.uk');
});

it('keeps web settings away from auditors and unknown categories', function () {
    $this->actingAs(User::factory()->role(Role::Auditor)->create());
    $this->put(route('web.categories.update', 'social'), ['enabled' => true])->assertForbidden();
    $this->post(route('web.rules.store'), ['domain' => 'x.com', 'effect' => 'deny'])->assertForbidden();

    $this->actingAs(User::factory()->create())
        ->put(route('web.categories.update', 'nope'), ['enabled' => true])->assertNotFound();
});

it('raises a tamper alert when the agent restores the hosts file', function () {
    $computer = Computer::factory()->create();

    agentCall($computer, 'POST', route('agent.events'), ['events' => [blockedEvent(['type' => 'web.hosts_restored', 'action' => null, 'severity' => 'warning'])]])->assertOk();

    expect($computer->fresh()->status())->toBe('tamper');
});

it('lists blocked lookups and flags DNS tampering', function () {
    $computer = Computer::factory()->create(['hostname' => 'mac-07']);

    agentCall($computer, 'POST', route('agent.events'), ['events' => [
        ['uuid' => (string) Str::uuid(), 'type' => 'web.blocked', 'action' => 'blocked', 'occurred_at' => now()->toIso8601String(), 'data' => ['domain' => 'facebook.com', 'query' => 'www.facebook.com']],
        ['uuid' => (string) Str::uuid(), 'type' => 'web.dns_restored', 'severity' => 'warning', 'occurred_at' => now()->toIso8601String()],
    ]])->assertOk();

    expect($computer->fresh()->tamper_detected_at)->not->toBeNull();
    $this->actingAs(User::factory()->create())->get(route('web.index'))
        ->assertInertia(fn (Assert $page) => $page
            ->has('blocks', 1)
            ->where('blocks.0.domain', 'facebook.com')
            ->where('blocks.0.query', 'www.facebook.com')
            ->where('blocks.0.computer.hostname', 'mac-07'));
});
