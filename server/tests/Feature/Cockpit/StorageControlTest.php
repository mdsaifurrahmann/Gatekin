<?php

use App\Enums\Role;
use App\Enums\StorageMode;
use App\Models\Computer;
use App\Models\Event;
use App\Models\Group;
use App\Models\StorageDevice;
use App\Models\User;

function storagePolicy(Computer $computer): array
{
    $response = agentCall($computer, 'POST', route('agent.sync'), [])->assertOk();

    return decodeBundle($response->json('policy'))['storage'];
}

function storageEvent(Computer $computer, array $data = []): Event
{
    agentCall($computer, 'POST', route('agent.events'), ['events' => [blockedEvent([
        'type' => 'storage.connected', 'action' => 'blocked', 'severity' => 'warning', 'path' => null, 'sha256' => null,
        'data' => ['device_id' => 'UUID-1', 'name' => 'KINGSTON', 'bus' => 'USB', 'size' => 32_000_000_000, ...$data],
    ])]])->assertOk();

    return Event::where('type', 'storage.connected')->latest('id')->firstOrFail();
}

it('allows storage by default', function () {
    expect(storagePolicy(Computer::factory()->create()))->toBe(['mode' => 'allow', 'allowed' => []]);
});

it('sets the storage mode per group', function () {
    $this->actingAs(User::factory()->create());
    $group = Group::factory()->create();
    $computer = Computer::factory()->for($group)->create();

    $this->put(route('storage.groups.update', $group), ['storage_mode' => 'block'])->assertRedirect();

    expect($group->fresh()->storage_mode)->toBe(StorageMode::Block)
        ->and(storagePolicy($computer)['mode'])->toBe('block');

    $this->put(route('storage.groups.update', $group), ['storage_mode' => 'nope'])->assertSessionHasErrors('storage_mode');
});

it('approves a device from its event for the group or everyone', function () {
    $this->actingAs(User::factory()->create());
    $computer = Computer::factory()->create();
    $other = Computer::factory()->create();
    $event = storageEvent($computer);

    $this->post(route('storage.devices.store'), ['event_id' => $event->id, 'scope' => 'group'])->assertRedirect();

    expect(storagePolicy($computer)['allowed'])->toBe(['UUID-1'])
        ->and(storagePolicy($other)['allowed'])->toBe([]);

    $this->post(route('storage.devices.store'), ['event_id' => $event->id, 'scope' => 'all']);
    expect(storagePolicy($other)['allowed'])->toBe(['UUID-1'])
        ->and(storagePolicy($computer)['allowed'])->toBe(['UUID-1']);

    $this->get(route('storage.index'))->assertInertia(fn ($page) => $page
        ->where('events.0.name', 'KINGSTON')
        ->where('events.0.approved', true)
        ->has('devices', 2));

    StorageDevice::all()->each(fn ($d) => $this->delete(route('storage.devices.destroy', $d)));
    expect(storagePolicy($other)['allowed'])->toBe([]);
});

it('refuses events without a device id or of another type', function () {
    $this->actingAs(User::factory()->create());
    $computer = Computer::factory()->create();
    $event = storageEvent($computer, ['device_id' => null]);

    $this->post(route('storage.devices.store'), ['event_id' => $event->id, 'scope' => 'all'])->assertSessionHasErrors('event_id');

    $exec = Event::factory()->create(['computer_id' => $computer->id, 'type' => 'execution']);
    $this->post(route('storage.devices.store'), ['event_id' => $exec->id, 'scope' => 'all'])->assertNotFound();
    expect(StorageDevice::count())->toBe(0);
});

it('keeps storage settings away from auditors', function () {
    $this->actingAs(User::factory()->role(Role::Auditor)->create());
    $group = Group::factory()->create();

    $this->put(route('storage.groups.update', $group), ['storage_mode' => 'block'])->assertForbidden();
    $this->post(route('storage.devices.store'), ['event_id' => 1, 'scope' => 'all'])->assertForbidden();
});
