<?php

use App\Enums\Role;
use App\Models\AuditLog;
use App\Models\Computer;
use App\Models\Group;
use App\Models\NetworkBlock;
use App\Models\RingfenceRule;
use App\Models\User;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia as Assert;

it('adds presets and custom rules, then sends the ones that apply to each computer', function () {
    $group = Group::factory()->create();
    $other = Group::factory()->create();
    $computer = Computer::factory()->for($group)->create();

    $this->actingAs(User::factory()->create())->post(route('ringfence.store'), ['preset' => 'office'])->assertSessionHasNoErrors();
    $this->post(route('ringfence.store'), [
        'name' => 'Slack cannot start Terminal', 'parents' => "slack.exe\nSlack, Slack", 'children' => 'Terminal', 'group_id' => $group->id,
    ])->assertSessionHasNoErrors();
    $this->post(route('ringfence.store'), [
        'name' => 'Elsewhere', 'parents' => 'a', 'children' => 'b', 'group_id' => $other->id,
    ]);
    RingfenceRule::create(['name' => 'Off', 'parents' => ['x'], 'children' => ['y'], 'enabled' => false]);

    expect(RingfenceRule::where('name', 'Slack cannot start Terminal')->value('parents'))->toBe(['slack.exe', 'Slack'])
        ->and(AuditLog::where('action', 'ringfence.created')->count())->toBe(3);

    $bundle = decodeBundle(agentCall($computer, 'POST', route('agent.sync'), [])->json('policy'));
    expect(collect($bundle['ringfence'])->pluck('name')->all())->toBe(['Office apps cannot start scripts', 'Slack cannot start Terminal'])
        ->and($bundle['ringfence'][0]['children'])->toContain('powershell.exe', 'osascript');
});

it('validates custom rules and unknown presets', function () {
    $this->actingAs(User::factory()->create());
    $this->post(route('ringfence.store'), ['name' => 'Empty', 'parents' => ' , ', 'children' => ''])->assertSessionHasErrors('children');
    $this->post(route('ringfence.store'), ['preset' => 'nope'])->assertStatus(422);
    expect(RingfenceRule::count())->toBe(0);
});

it('turns rules on and off and removes them, for managers only', function () {
    $rule = RingfenceRule::create(['name' => 'Office', 'parents' => ['winword.exe'], 'children' => ['cmd.exe']]);

    $this->actingAs(User::factory()->role(Role::Auditor)->create());
    $this->put(route('ringfence.update', $rule), ['enabled' => false])->assertForbidden();
    $this->delete(route('ringfence.destroy', $rule))->assertForbidden();
    $this->get(route('ringfence.index'))->assertInertia(fn (Assert $page) => $page->component('ringfence/index')->has('rules', 1)->has('presets', 3));

    $this->actingAs(User::factory()->create());
    $this->put(route('ringfence.update', $rule), ['enabled' => false])->assertSessionHasNoErrors();
    expect($rule->fresh()->enabled)->toBeFalse();
    $this->delete(route('ringfence.destroy', $rule));
    expect(RingfenceRule::count())->toBe(0);
});

it('blocks Windows programs from the network and sends them only to Windows computers', function () {
    $windows = Computer::factory()->create(['os' => 'windows']);
    $mac = Computer::factory()->create(['os' => 'macos']);

    $this->actingAs(User::factory()->create());
    $this->post(route('ringfence.network.store'), ['name' => 'Steam', 'program' => 'steam.exe'])->assertSessionHasErrors('program');
    $this->post(route('ringfence.network.store'), ['name' => 'Bad', 'program' => "C:\\a'; Remove-Item C:\\ -r; '.exe"])->assertSessionHasErrors('program');
    $this->post(route('ringfence.network.store'), ['name' => 'Steam', 'program' => 'C:\\Program Files (x86)\\Steam\\steam.exe'])->assertSessionHasNoErrors();
    $this->post(route('ringfence.network.store'), ['name' => 'Tool', 'program' => '%ProgramFiles%\\Tool\\tool.exe'])->assertSessionHasNoErrors();

    $bundle = decodeBundle(agentCall($windows, 'POST', route('agent.sync'), [])->json('policy'));
    expect($bundle['network_block'])->toBe(['%ProgramFiles%\\Tool\\tool.exe', 'C:\\Program Files (x86)\\Steam\\steam.exe'])
        ->and(decodeBundle(agentCall($mac, 'POST', route('agent.sync'), [])->json('policy'))['network_block'])->toBe([]);

    $this->delete(route('ringfence.network.destroy', NetworkBlock::firstWhere('name', 'Steam')));
    expect(NetworkBlock::count())->toBe(1)
        ->and(AuditLog::where('action', 'network.unblocked')->exists())->toBeTrue();

    $this->actingAs(User::factory()->role(Role::Auditor)->create())
        ->post(route('ringfence.network.store'), ['name' => 'X', 'program' => 'C:\\x.exe'])->assertForbidden();
});

it('flags tamper when firewall rules were removed by hand', function () {
    $computer = Computer::factory()->create(['os' => 'windows']);
    agentCall($computer, 'POST', route('agent.events'), ['events' => [[
        'uuid' => (string) Str::uuid(), 'type' => 'network.rules_restored', 'severity' => 'warning',
        'occurred_at' => now()->toIso8601String(), 'data' => ['programs' => ['c:\\x.exe']],
    ]]])->assertOk();
    expect($computer->fresh()->tamper_detected_at)->not->toBeNull();
});
