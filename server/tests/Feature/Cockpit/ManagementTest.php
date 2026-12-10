<?php

use App\Enums\PolicyEffect;
use App\Enums\ProtectionMode;
use App\Enums\Role;
use App\Models\Computer;
use App\Models\EnrollmentToken;
use App\Models\Event;
use App\Models\Group;
use App\Models\Policy;
use App\Models\User;

it('renders every cockpit page for every role', function (Role $role, string $route) {
    $computer = Computer::factory()->create();
    $parameters = $route === 'computers.show' ? [$computer] : [];

    $this->actingAs(User::factory()->role($role)->create())->get(route($route, $parameters))->assertOk();
})->with([Role::Owner, Role::Auditor])->with(['dashboard', 'requests.index', 'computers.index', 'computers.show', 'groups.index', 'policies.index', 'audit.index', 'software.index', 'applications.index', 'hardening.index', 'web.index', 'storage.index', 'releases.index']);

it('creates a group in learning mode with an enrollment token', function () {
    $this->actingAs(User::factory()->create())->post(route('groups.store'), ['name' => 'Finance'])->assertRedirect();

    $group = Group::sole();
    expect($group->mode)->toBe(ProtectionMode::Learning)
        ->and($group->learning_until)->not->toBeNull()
        ->and($group->enrollmentTokens()->count())->toBe(1)
        ->and(EnrollmentToken::findUsable($group->enrollmentTokens()->first()->token))->not->toBeNull();
});

it('hides enrollment tokens from auditors', function () {
    EnrollmentToken::issue(Group::factory()->create());

    $this->actingAs(User::factory()->role(Role::Auditor)->create())
        ->get(route('groups.index'))
        ->assertInertia(fn ($page) => $page->where('groups.0.tokens.0.token', null));
});

it('blocks auditors and approvers from management actions', function (Role $role) {
    $group = Group::factory()->create();

    $this->actingAs(User::factory()->role($role)->create())->post(route('groups.store'), ['name' => 'X'])->assertForbidden();
    $this->actingAs(User::factory()->role($role)->create())->patch(route('groups.update', $group), ['mode' => 'monitor'])->assertForbidden();
})->with([Role::Auditor, Role::Approver]);

it('switches a computer into installation mode for a limited time', function () {
    $computer = Computer::factory()->create();

    $this->actingAs(User::factory()->create())
        ->patch(route('computers.update', $computer), ['mode' => 'installation', 'minutes' => 30])
        ->assertRedirect();

    $computer->refresh();
    expect($computer->effectiveMode())->toBe(ProtectionMode::Installation)
        ->and($computer->mode_until->diffInMinutes(now()->addMinutes(30)))->toBeLessThan(1);
});

it('creates a rule and validates sha256 values', function () {
    $user = User::factory()->create();

    $this->actingAs($user)->post(route('policies.store'), [
        'name' => 'Bad', 'scope' => 'global', 'matcher' => 'sha256', 'value' => 'xyz', 'effect' => 'deny',
    ])->assertSessionHasErrors('value');

    $this->actingAs($user)->post(route('policies.store'), [
        'name' => 'Crack tool', 'scope' => 'global', 'matcher' => 'sha256', 'value' => strtoupper(str_repeat('ab', 32)), 'effect' => 'deny',
    ])->assertRedirect();

    expect(Policy::sole())->effect->toBe(PolicyEffect::Deny)->value->toBe(str_repeat('ab', 32));
});

it('refuses to delete a group that still has computers', function () {
    $computer = Computer::factory()->create();

    $this->actingAs(User::factory()->create())->delete(route('groups.destroy', $computer->group));

    expect(Group::count())->toBe(1);
});

it('exports the audit trail as csv', function () {
    Event::factory()->create(['path' => '/tmp/evil']);

    $response = $this->actingAs(User::factory()->create())->get(route('audit.export'));

    $response->assertOk();
    expect($response->streamedContent())->toContain('/tmp/evil');
});

it('stores publisher rules in the form the agent reports', function () {
    $this->actingAs(User::factory()->create())->post(route('policies.store'), [
        'name' => 'Google',
        'scope' => 'global',
        'matcher' => 'publisher',
        'value' => ' CN="Google LLC" ',
        'effect' => 'allow',
    ])->assertRedirect();

    $this->actingAs(User::factory()->create())->post(route('policies.store'), [
        'name' => 'Slack folder',
        'scope' => 'global',
        'matcher' => 'path',
        'value' => '/Applications/Slack.app/**',
        'signer' => 'cn=Slack Technologies, Inc.',
        'effect' => 'allow',
    ])->assertRedirect();

    expect(Policy::where('name', 'Google')->value('value'))->toBe('Google LLC')
        ->and(Policy::where('name', 'Slack folder')->value('signer'))->toBe('Slack Technologies, Inc.');
});
