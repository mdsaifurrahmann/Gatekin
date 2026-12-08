<?php

use App\Enums\Role;
use App\Models\Computer;
use App\Models\User;

it('derives the same uninstall code as the agent', function () {
    expect(Computer::factory()->make(['secret' => 'secret'])->uninstallCode())->toBe('D4C5-2911-41C9');
});

it('shows the uninstall code to managers only', function (Role $role, bool $visible) {
    $computer = Computer::factory()->create();

    $this->actingAs(User::factory()->role($role)->create())
        ->get(route('computers.show', $computer))
        ->assertInertia(fn ($page) => $page->where('computer.uninstall_code', $visible ? $computer->uninstallCode() : null));
})->with([
    [Role::Owner, true],
    [Role::Admin, true],
    [Role::Approver, false],
    [Role::Auditor, false],
]);
