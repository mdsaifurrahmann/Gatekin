<?php

use App\Enums\Role;
use App\Enums\WdacMode;
use App\Models\AuditLog;
use App\Models\Computer;
use App\Models\Group;
use App\Models\User;

it('sets the Windows App Control mode per group and sends it to Windows computers only', function () {
    $group = Group::factory()->create();
    $windows = Computer::factory()->for($group)->create(['os' => 'windows']);
    $mac = Computer::factory()->for($group)->create(['os' => 'macos']);

    $this->actingAs(User::factory()->role(Role::Auditor)->create())
        ->put(route('policies.wdac', $group), ['wdac_mode' => 'audit'])->assertForbidden();

    $this->actingAs(User::factory()->create())
        ->put(route('policies.wdac', $group), ['wdac_mode' => 'nope'])->assertSessionHasErrors('wdac_mode');
    $this->put(route('policies.wdac', $group), ['wdac_mode' => 'audit'])->assertSessionHasNoErrors();

    expect($group->fresh()->wdac_mode)->toBe(WdacMode::Audit)
        ->and(AuditLog::where('action', 'wdac.mode_changed')->exists())->toBeTrue()
        ->and(decodeBundle(agentCall($windows, 'POST', route('agent.sync'), [])->json('policy'))['wdac'])->toBe(['mode' => 'audit'])
        ->and(decodeBundle(agentCall($mac, 'POST', route('agent.sync'), [])->json('policy'))['wdac'])->toBe(['mode' => 'off']);
});
