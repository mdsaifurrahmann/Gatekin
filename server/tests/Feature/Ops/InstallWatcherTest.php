<?php

use App\Models\Computer;
use App\Models\User;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia as Assert;

function installEvent(string $type, string $name, ?string $version, ?string $previous = null, ?bool $approved = null): array
{
    return [
        'uuid' => (string) Str::uuid(),
        'type' => $type,
        'action' => 'detected',
        'occurred_at' => now()->toIso8601String(),
        'path' => "/Applications/{$name}.app",
        'data' => ['name' => $name, 'version' => $version, 'previous_version' => $previous, 'approved' => $approved],
    ];
}

it('records installs from agents and shows them on the software page', function () {
    $computer = Computer::factory()->create(['hostname' => 'mac-01']);

    agentCall($computer, 'POST', route('agent.events'), ['events' => [
        installEvent('install.detected', 'Notes Pro', '1.0', null, false),
        installEvent('install.updated', 'Zoom', '6.1', '6.0'),
        installEvent('install.removed', 'Old App', '2.0'),
    ]])->assertOk();

    $this->actingAs(User::factory()->create())->get(route('software.index'))
        ->assertInertia(fn (Assert $page) => $page
            ->has('changes', 3)
            ->where('changes.0.computer.hostname', 'mac-01'));

    $this->get(route('software.index', ['name' => 'Zoom']))
        ->assertInertia(fn (Assert $page) => $page
            ->has('changes', 1)
            ->where('changes.0.type', 'install.updated')
            ->where('changes.0.previous_version', '6.0'));

    $this->get(route('software.index', ['name' => 'Notes Pro']))
        ->assertInertia(fn (Assert $page) => $page->where('changes.0.approved', false));
});
