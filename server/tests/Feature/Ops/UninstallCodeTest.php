<?php

use App\Enums\Role;
use App\Models\AuditLog;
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

it('derives the same unlock response as the agent', function () {
    $computer = Computer::factory()->make(['secret' => 'secret']);

    expect($computer->unlockResponse('ABCD-2345', 30))->toBe('1509-38B8-2471')
        ->and($computer->unlockResponse('abcd2345', 30))->toBe('1509-38B8-2471')
        ->and($computer->unlockResponse('ABCD-2345', 60))->not->toBe('1509-38B8-2471');
});

it('issues an audited unlock response to managers', function () {
    $computer = Computer::factory()->create();
    $this->actingAs(User::factory()->create());

    $this->post(route('computers.unlock', $computer), ['challenge' => ' k7qf-2m9x ', 'minutes' => 60, 'reason' => 'Demo offline'])
        ->assertRedirect()
        ->assertInertiaFlash('unlock.code', $computer->unlockResponse('K7QF-2M9X', 60));

    $log = AuditLog::where('action', 'computer.unlock_issued')->sole();
    expect($log->data)->toMatchArray(['challenge' => 'K7QF-2M9X', 'minutes' => '60', 'reason' => 'Demo offline']);
});

it('rejects bad unlock input and non-managers', function () {
    $computer = Computer::factory()->create();

    $this->actingAs(User::factory()->create())
        ->post(route('computers.unlock', $computer), ['challenge' => 'nope', 'minutes' => 45, 'reason' => ''])
        ->assertSessionHasErrors(['challenge', 'minutes', 'reason']);

    $this->actingAs(User::factory()->role(Role::Approver)->create())
        ->post(route('computers.unlock', $computer), ['challenge' => 'K7QF-2M9X', 'minutes' => 30, 'reason' => 'x'])
        ->assertForbidden();

    expect(AuditLog::count())->toBe(0);
});
