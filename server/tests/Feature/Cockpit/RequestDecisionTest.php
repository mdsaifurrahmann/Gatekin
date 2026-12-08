<?php

use App\Enums\PolicyScope;
use App\Enums\RequestStatus;
use App\Enums\Role;
use App\Models\ApprovalRequest;
use App\Models\AuditLog;
use App\Models\Computer;
use App\Models\Policy;
use App\Models\User;

it('lists pending requests oldest first', function () {
    $old = ApprovalRequest::factory()->create(['created_at' => now()->subHour()]);
    $new = ApprovalRequest::factory()->create();

    $this->actingAs(User::factory()->create())
        ->get(route('requests.index'))
        ->assertOk()
        ->assertInertia(fn ($page) => $page->component('requests/index')
            ->where('requests.0.id', $old->id)
            ->where('requests.1.id', $new->id));
});

it('approves for a computer with an expiry and creates an allow rule', function () {
    $request = ApprovalRequest::factory()->create();
    $user = User::factory()->role(Role::Approver)->create();

    $this->actingAs($user)
        ->post(route('requests.approve', $request), ['scope' => 'computer', 'duration' => '1d', 'note' => 'Go ahead'])
        ->assertRedirect();

    $policy = Policy::sole();
    expect($policy)
        ->scope->toBe(PolicyScope::Computer)
        ->computer_id->toBe($request->computer_id)
        ->value->toBe($request->sha256)
        ->and($policy->expires_at->diffInHours(now()->addDay()))->toBeLessThan(1)
        ->and($request->fresh())
        ->status->toBe(RequestStatus::Approved)
        ->decided_by->toBe($user->id)
        ->decision_note->toBe('Go ahead');
    expect(AuditLog::where('action', 'request.approved')->exists())->toBeTrue();
});

it('approving for a group resolves matching requests from the same group only', function () {
    $request = ApprovalRequest::factory()->create();
    $sameGroup = ApprovalRequest::factory()->for(Computer::factory()->for($request->computer->group))->create(['sha256' => $request->sha256]);
    $otherGroup = ApprovalRequest::factory()->create(['sha256' => $request->sha256]);

    $this->actingAs(User::factory()->create())
        ->post(route('requests.approve', $request), ['scope' => 'group', 'duration' => 'always']);

    expect($sameGroup->fresh()->status)->toBe(RequestStatus::Approved)
        ->and($otherGroup->fresh()->status)->toBe(RequestStatus::Pending)
        ->and(Policy::sole()->group_id)->toBe($request->computer->group_id);
});

it('rejects with a note and no rule', function () {
    $request = ApprovalRequest::factory()->create();

    $this->actingAs(User::factory()->create())
        ->post(route('requests.reject', $request), ['note' => 'Use the approved alternative'])
        ->assertRedirect();

    expect($request->fresh())->status->toBe(RequestStatus::Rejected)->decision_note->toBe('Use the approved alternative')
        ->and(Policy::count())->toBe(0);
});

it('refuses to decide twice', function () {
    $request = ApprovalRequest::factory()->create(['status' => RequestStatus::Rejected]);

    $this->actingAs(User::factory()->create())
        ->post(route('requests.approve', $request), ['scope' => 'computer', 'duration' => 'always'])
        ->assertStatus(409);
});

it('does not let auditors decide', function () {
    $request = ApprovalRequest::factory()->create();

    $this->actingAs(User::factory()->role(Role::Auditor)->create())
        ->post(route('requests.approve', $request), ['scope' => 'computer', 'duration' => 'always'])
        ->assertForbidden();
});

it('validates scope and duration', function () {
    $this->actingAs(User::factory()->create())
        ->post(route('requests.approve', ApprovalRequest::factory()->create()), ['scope' => 'planet', 'duration' => 'forever'])
        ->assertSessionHasErrors(['scope', 'duration']);
});
