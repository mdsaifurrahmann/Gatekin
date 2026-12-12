<?php

use App\Models\Computer;
use App\Models\Event;
use App\Models\Software;
use App\Models\User;
use Illuminate\Support\Str;

function app_item(string $name, ?string $version = '1.0', array $extra = []): array
{
    return ['name' => $name, 'version' => $version, 'publisher' => null, 'bundle_id' => null, 'path' => null, ...$extra];
}

it('stores the first inventory quietly', function () {
    $computer = Computer::factory()->create();

    agentCall($computer, 'POST', route('agent.inventory'), ['software' => [
        app_item('Slack', '4.41', ['bundle_id' => 'com.tinyspeck.slackmacgap']),
        app_item('Zoom', '6.2'),
    ]])->assertOk()->assertJson(['software' => 2]);

    expect(Software::where('computer_id', $computer->id)->count())->toBe(2)
        ->and($computer->fresh()->inventory_at)->not->toBeNull()
        ->and(Event::count())->toBe(0);
});

it('records installs, updates and removals after the first report', function () {
    $computer = Computer::factory()->create();
    agentCall($computer, 'POST', route('agent.inventory'), ['software' => [app_item('Slack', '4.41'), app_item('Zoom', '6.2')]]);

    agentCall($computer, 'POST', route('agent.inventory'), ['software' => [app_item('Slack', '4.42'), app_item('uTorrent', '3.6')]])->assertOk();

    expect(Event::pluck('type')->sort()->values()->all())->toBe(['install.detected', 'install.removed', 'install.updated'])
        ->and(Software::where('computer_id', $computer->id)->pluck('name')->sort()->values()->all())->toBe(['Slack', 'uTorrent'])
        ->and(Software::where('name', 'Slack')->value('version'))->toBe('4.42');
});

it('searches inventory across the fleet', function () {
    $a = Computer::factory()->create(['hostname' => 'A']);
    $b = Computer::factory()->create(['hostname' => 'B']);
    agentCall($a, 'POST', route('agent.inventory'), ['software' => [app_item('Slack', '4.41'), app_item('Zoom', '6.2')]]);
    agentCall($b, 'POST', route('agent.inventory'), ['software' => [app_item('Slack', '4.42')]]);

    $this->actingAs(User::factory()->create())
        ->get(route('software.index', ['search' => 'sla', 'name' => 'Slack']))
        ->assertInertia(fn ($page) => $page
            ->has('apps', 1)
            ->where('apps.0.computers', 2)
            ->where('apps.0.versions', 2)
            ->has('installs', 2)
            ->where('reporting', 2));

    $this->get(route('computers.show', $b))->assertInertia(fn ($page) => $page->where('software.0.name', 'Slack'));
});

it('rejects malformed inventory', function () {
    agentCall(Computer::factory()->create(), 'POST', route('agent.inventory'), ['software' => [['version' => '1']]])
        ->assertUnprocessable();
});

it('stores hardening results and shows them per computer and fleet-wide', function () {
    $computer = Computer::factory()->create();

    agentCall($computer, 'POST', route('agent.inventory'), ['software' => [], 'hardening' => [
        'firewall' => false,
        'disk_encryption' => true,
        'user_is_admin' => true,
    ]])->assertOk();

    $this->actingAs(User::factory()->create());
    $this->get(route('computers.show', $computer))->assertInertia(fn ($page) => $page
        ->where('computer.hardening.firewall', false)
        ->where('computer.hardening.disk_encryption', true)
        ->where('computer.hardening.user_is_admin', false)
        ->where('computer.hardening.app_protection', null));
    $this->get(route('hardening.index'))->assertInertia(fn ($page) => $page
        ->has('checks', 5)
        ->where('computers.0.reported', true)
        ->where('computers.0.results.firewall', false));
});

it('rejects unknown hardening checks', function () {
    agentCall(Computer::factory()->create(), 'POST', route('agent.inventory'), ['software' => [], 'hardening' => ['nope' => true]])
        ->assertUnprocessable();
});

it('does not repeat installs the agent already reported as they happened', function () {
    $computer = Computer::factory()->create();
    agentCall($computer, 'POST', route('agent.inventory'), ['software' => [app_item('Slack', '4.41')]]);

    agentCall($computer, 'POST', route('agent.events'), ['events' => [[
        'uuid' => (string) Str::uuid(), 'type' => 'install.detected', 'action' => 'detected', 'severity' => 'warning',
        'occurred_at' => now()->toIso8601String(), 'data' => ['name' => 'AppCleaner', 'version' => '3.7.0', 'approved' => false],
    ]]])->assertOk();

    agentCall($computer, 'POST', route('agent.inventory'), ['software' => [
        app_item('Slack', '4.41'), app_item('AppCleaner', '3.7.0'), app_item('Zoom', '6.2'),
    ]])->assertOk();

    expect(Event::where('type', 'install.detected')->get()->map(fn ($e) => [$e->data['name'], $e->severity])->sortBy(0)->values()->all())
        ->toBe([['AppCleaner', 'warning'], ['Zoom', 'info']]);
});
