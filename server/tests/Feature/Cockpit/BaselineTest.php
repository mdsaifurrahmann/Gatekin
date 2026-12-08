<?php

use App\Enums\PolicyEffect;
use App\Enums\PolicyMatcher;
use App\Enums\PolicyScope;
use App\Enums\ProtectionMode;
use App\Enums\Role;
use App\Models\Computer;
use App\Models\Event;
use App\Models\Group;
use App\Models\Policy;
use App\Models\User;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia as Assert;

function learned(Computer $computer, string $path, string $sha, ?string $publisher = null): void
{
    Event::create(['uuid' => (string) Str::uuid(), 'computer_id' => $computer->id, 'type' => 'process.exec', 'action' => 'learned', 'occurred_at' => now(), 'path' => $path, 'sha256' => $sha, 'publisher' => $publisher]);
}

it('lists what the group ran while learning, grouped by developer', function () {
    $group = Group::factory()->create(['mode' => ProtectionMode::Learning]);
    [$a, $b] = Computer::factory()->count(2)->create(['group_id' => $group->id]);
    $other = Computer::factory()->create();
    learned($a, '/Applications/Slack.app/Contents/MacOS/Slack', str_repeat('1', 64), 'BQR82RBBHL');
    learned($b, '/Applications/Slack.app/Contents/MacOS/Slack Helper', str_repeat('2', 64), 'BQR82RBBHL');
    learned($a, 'C:\\Users\\m\\Downloads\\tool.exe', str_repeat('3', 64));
    learned($other, '/elsewhere', str_repeat('4', 64));
    learned($a, '/Applications/Zoom.app', str_repeat('5', 64), 'BJ4HAAB9B3');
    Policy::factory()->create(['scope' => PolicyScope::Global, 'matcher' => PolicyMatcher::Publisher, 'value' => 'BJ4HAAB9B3', 'effect' => PolicyEffect::Allow]);

    $this->actingAs(User::factory()->role(Role::Owner)->create())
        ->get(route('groups.baseline', $group))
        ->assertInertia(fn (Assert $page) => $page
            ->component('groups/baseline')
            ->has('items', 2)
            ->where('items.0.matcher', 'publisher')
            ->where('items.0.value', 'BQR82RBBHL')
            ->where('items.0.computers', 2)
            ->where('items.0.apps', ['Slack', 'Slack Helper'])
            ->where('items.1.matcher', 'sha256')
            ->where('items.0.name', 'Slack (BQR82RBBHL)')
            ->where('items.1.name', 'tool.exe'));
});

it('turns the approved baseline into group rules and switches to secure', function () {
    $group = Group::factory()->create(['mode' => ProtectionMode::Learning, 'learning_until' => now()->addDays(3)]);

    $this->actingAs(User::factory()->role(Role::Admin)->create())
        ->post(route('groups.baseline.store', $group), [
            'secure' => true,
            'items' => [
                ['matcher' => 'publisher', 'value' => 'CN=Slack Technologies', 'name' => 'Slack Technologies'],
                ['matcher' => 'sha256', 'value' => str_repeat('A', 64), 'name' => 'tool.exe'],
            ],
        ])
        ->assertRedirect(route('groups.baseline', $group));

    expect($group->fresh())->mode->toBe(ProtectionMode::Secure)->learning_until->toBeNull()
        ->and(Policy::where('group_id', $group->id)->where('effect', PolicyEffect::Allow)->pluck('value')->sort()->values()->all())
        ->toEqualCanonicalizing([str_repeat('a', 64), 'Slack Technologies']);
});

it('lets only managers approve a baseline', function () {
    $group = Group::factory()->create(['mode' => ProtectionMode::Learning]);

    $this->actingAs(User::factory()->role(Role::Approver)->create())
        ->post(route('groups.baseline.store', $group), ['secure' => true])
        ->assertForbidden();

    expect($group->fresh()->mode)->toBe(ProtectionMode::Learning);
});
