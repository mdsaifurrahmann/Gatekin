<?php

use App\Enums\Role;
use App\Models\AuditLog;
use App\Models\Computer;
use App\Models\Software;
use App\Models\SoftwareMinimum;
use App\Models\User;
use App\Support\SoftwareVersions;
use Inertia\Testing\AssertableInertia as Assert;

function installSoftware(string $name, string $version): void
{
    $computer = Computer::factory()->create();
    Software::create([
        'computer_id' => $computer->id, 'key' => strtolower($name), 'name' => $name, 'version' => $version,
        'first_seen_at' => now(), 'last_seen_at' => now(),
    ]);
}

it('compares versions numerically against the fleet and the minimum', function () {
    installSoftware('Zoom', '6.10.1');
    installSoftware('Zoom', '6.9.4');
    installSoftware('Zoom', '5.17.0');
    installSoftware('Zoom', 'beta');
    SoftwareMinimum::create(['name' => 'Zoom', 'min_version' => '6.0']);

    expect(SoftwareVersions::summarize(['Zoom'])['Zoom'])->toBe([
        'newest' => '6.10.1', 'minimum' => '6.0', 'behind' => 2, 'below_minimum' => 1,
    ])
        ->and(SoftwareVersions::status('5.17.0', '6.10.1', '6.0'))->toBe('below_minimum')
        ->and(SoftwareVersions::status('6.9.4', '6.10.1', '6.0'))->toBe('behind')
        ->and(SoftwareVersions::status('6.10.1', '6.10.1', '6.0'))->toBeNull()
        ->and(SoftwareVersions::status('beta', '6.10.1', '6.0'))->toBeNull();
});

it('shows behind and outdated installs on the software page', function () {
    installSoftware('Zoom', '6.10.1');
    installSoftware('Zoom', '5.17.0');
    SoftwareMinimum::create(['name' => 'Zoom', 'min_version' => '6.0']);

    $this->actingAs(User::factory()->create())->get(route('software.index', ['name' => 'Zoom']))
        ->assertInertia(fn (Assert $page) => $page
            ->where('apps.0.below_minimum', 1)
            ->where('selected.newest', '6.10.1')
            ->where('installs', fn ($installs) => collect($installs)->pluck('status')->filter()->values()->all() === ['below_minimum']));
});

it('lets managers set and clear a minimum version', function () {
    $this->actingAs(User::factory()->role(Role::Auditor)->create())
        ->put(route('software.minimum'), ['name' => 'Zoom', 'min_version' => '6.0'])->assertForbidden();

    $this->actingAs(User::factory()->create())
        ->put(route('software.minimum'), ['name' => 'Zoom', 'min_version' => 'latest'])->assertSessionHasErrors('min_version');
    $this->put(route('software.minimum'), ['name' => 'Zoom', 'min_version' => '6.0'])->assertSessionHasNoErrors();
    expect(SoftwareMinimum::where('name', 'Zoom')->value('min_version'))->toBe('6.0');

    $this->put(route('software.minimum'), ['name' => 'Zoom', 'min_version' => ''])->assertSessionHasNoErrors();
    expect(SoftwareMinimum::count())->toBe(0)
        ->and(AuditLog::whereIn('action', ['software.minimum_set', 'software.minimum_cleared'])->count())->toBe(2);
});
