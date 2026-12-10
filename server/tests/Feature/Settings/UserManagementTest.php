<?php

use App\Enums\Role;
use App\Models\AuditLog;
use App\Models\User;
use App\Notifications\UserInvitedNotification;
use Illuminate\Support\Facades\Notification;
use Inertia\Testing\AssertableInertia as Assert;

it('lets only owners see and manage users', function () {
    $this->actingAs(User::factory()->role(Role::Admin)->create())
        ->get(route('users.index'))->assertForbidden();

    $owner = User::factory()->role(Role::Owner)->create();
    $this->actingAs($owner)->get(route('users.index'))
        ->assertInertia(fn (Assert $page) => $page
            ->component('settings/users')
            ->has('users', 2)
            ->where('users', fn ($users) => collect($users)->where('is_me', true)->pluck('id')->all() === [$owner->id])
            ->where('auth.can.manageUsers', true));
});

it('invites a user who sets their own password from the email', function () {
    Notification::fake();
    $owner = User::factory()->role(Role::Owner)->create(['name' => 'Rafi']);

    $this->actingAs($owner)->post(route('users.store'), [
        'name' => 'Nadia', 'email' => 'nadia@example.com', 'role' => 'approver',
    ])->assertRedirect();

    $nadia = User::where('email', 'nadia@example.com')->sole();
    expect($nadia->role)->toBe(Role::Approver)
        ->and(AuditLog::where('action', 'user.invited')->exists())->toBeTrue();

    $token = null;
    Notification::assertSentTo($nadia, UserInvitedNotification::class, function (UserInvitedNotification $n) use (&$token) {
        $token = $n->token;

        return str_contains($n->toMail(User::where('email', 'nadia@example.com')->sole())->actionUrl, $n->token);
    });

    auth()->logout();
    $this->post(route('password.update'), [
        'token' => $token, 'email' => 'nadia@example.com',
        'password' => 'a-long-new-password', 'password_confirmation' => 'a-long-new-password',
    ])->assertSessionHasNoErrors();
    $this->post(route('login.store'), ['email' => 'nadia@example.com', 'password' => 'a-long-new-password']);
    $this->assertAuthenticatedAs($nadia);
});

it('changes roles but always keeps an owner', function () {
    $owner = User::factory()->role(Role::Owner)->create();
    $admin = User::factory()->role(Role::Admin)->create();

    $this->actingAs($owner)->patch(route('users.update', $owner), ['role' => 'admin'])
        ->assertSessionHasErrors('role');
    expect($owner->fresh()->role)->toBe(Role::Owner);

    $this->patch(route('users.update', $admin), ['role' => 'owner'])->assertSessionHasNoErrors();
    $this->patch(route('users.update', $owner), ['role' => 'auditor'])->assertSessionHasNoErrors();
    expect($owner->fresh()->role)->toBe(Role::Auditor)
        ->and(AuditLog::where('action', 'user.role_changed')->count())->toBe(2);
});

it('removes users but not yourself', function () {
    $owner = User::factory()->role(Role::Owner)->create();
    $approver = User::factory()->role(Role::Approver)->create();

    $this->actingAs($owner)->delete(route('users.destroy', $owner))->assertSessionHasErrors('user');
    $this->delete(route('users.destroy', $approver))->assertSessionHasNoErrors();

    expect(User::find($approver->id))->toBeNull()
        ->and(AuditLog::where('action', 'user.removed')->exists())->toBeTrue();
});
