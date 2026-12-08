<?php

use App\Enums\PolicyScope;
use App\Enums\ProtectionMode;
use App\Enums\RequestStatus;
use App\Enums\Role;
use App\Models\ApprovalRequest;
use App\Models\EnrollmentToken;
use App\Models\Group;
use App\Models\Policy;
use App\Models\User;
use Illuminate\Support\Facades\Artisan;

it('creates a group and prints a usable enrollment token', function () {
    Artisan::call('gatekin:group', ['name' => 'E2E', '--mode' => 'secure', '--token' => true]);
    $token = trim(Artisan::output());

    $group = Group::where('name', 'E2E')->sole();
    expect($group->mode)->toBe(ProtectionMode::Secure)
        ->and($group->learning_until)->toBeNull()
        ->and(EnrollmentToken::findUsable($token)?->group_id)->toBe($group->id);
});

it('refuses installation mode for groups', function () {
    $this->artisan('gatekin:group', ['name' => 'X', '--mode' => 'installation'])->assertExitCode(2);
});

it('approves the newest pending request as the first owner', function () {
    $owner = User::factory()->role(Role::Owner)->create();
    $older = ApprovalRequest::factory()->create();
    $newest = ApprovalRequest::factory()->create();

    $this->artisan('gatekin:approve', ['--scope' => 'group'])->assertSuccessful();

    expect($newest->fresh()->status)->toBe(RequestStatus::Approved)
        ->and($newest->fresh()->decided_by)->toBe($owner->id)
        ->and($older->fresh()->status)->toBe(RequestStatus::Pending)
        ->and(Policy::sole()->scope)->toBe(PolicyScope::Group);
});

it('rejects a specific request', function () {
    User::factory()->role(Role::Owner)->create();
    $request = ApprovalRequest::factory()->create();

    $this->artisan('gatekin:approve', ['request' => $request->uuid, '--reject' => true, '--note' => 'Not for work'])->assertSuccessful();

    expect($request->fresh()->status)->toBe(RequestStatus::Rejected)
        ->and($request->fresh()->decision_note)->toBe('Not for work')
        ->and(Policy::count())->toBe(0);
});

it('fails clearly when nothing is pending', function () {
    User::factory()->role(Role::Owner)->create();

    $this->artisan('gatekin:approve')->expectsOutputToContain('No pending request found.')->assertFailed();
});
