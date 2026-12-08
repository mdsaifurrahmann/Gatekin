<?php

use App\Enums\AlertType;
use App\Enums\Role;
use App\Jobs\AlertTeam;
use App\Models\Alert;
use App\Models\Computer;
use App\Models\Event;
use App\Models\User;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Str;

beforeEach(fn () => Bus::fake());

it('shows open alerts on the overview', function () {
    $computer = Computer::factory()->create();
    $computer->flagTamper('The watchdog was stopped.');

    $this->actingAs(User::factory()->role(Role::Auditor)->create())
        ->get(route('dashboard'))
        ->assertInertia(fn ($page) => $page->has('alerts', 1)
            ->where('alerts.0.type', 'tamper')
            ->where('alerts.0.body', 'The watchdog was stopped.'));
});

it('acknowledges and resolves an alert, clearing the tamper flag', function () {
    $computer = Computer::factory()->create();
    $computer->flagTamper('The watchdog was stopped.');
    $alert = Alert::sole();
    $user = User::factory()->create(['name' => 'Rafi']);

    $this->actingAs($user)->post(route('alerts.acknowledge', $alert))->assertRedirect();
    $this->get(route('dashboard'))->assertInertia(fn ($page) => $page->where('alerts.0.acknowledged_by', 'Rafi'));

    $this->post(route('alerts.resolve', $alert))->assertRedirect();

    expect($alert->fresh()->resolved_at)->not->toBeNull()
        ->and($computer->fresh()->tamper_detected_at)->toBeNull();
    $this->get(route('dashboard'))->assertInertia(fn ($page) => $page->has('alerts', 0));
});

it('keeps auditors from resolving alerts', function () {
    Computer::factory()->create()->flagTamper('x');

    $this->actingAs(User::factory()->role(Role::Auditor)->create())
        ->post(route('alerts.resolve', Alert::sole()))->assertForbidden();
});

it('raises the same alert again only after it was resolved', function () {
    $computer = Computer::factory()->create();
    $computer->flagTamper('first');
    $computer->flagTamper('second');
    expect(Alert::count())->toBe(1);

    Alert::sole()->update(['resolved_at' => now()]);
    $computer->flagTamper('third');

    expect(Alert::count())->toBe(2);
    Bus::assertDispatchedAfterResponseTimes(AlertTeam::class, 2);
});

it('raises and auto-resolves offline alerts', function () {
    $computer = Computer::factory()->create(['last_seen_at' => now()->subDays(2)]);

    $this->artisan('gatekin:check-alerts')->assertSuccessful();
    $this->artisan('gatekin:check-alerts')->assertSuccessful();
    expect(Alert::open()->where('type', AlertType::Offline)->count())->toBe(1);

    $computer->update(['last_seen_at' => now()]);
    $this->artisan('gatekin:check-alerts')->assertSuccessful();
    expect(Alert::open()->count())->toBe(0);
});

it('raises a block spike alert', function () {
    config(['gatekin.alerts.spike_per_hour' => 3]);
    $computer = Computer::factory()->create(['last_seen_at' => now()]);
    foreach (range(1, 3) as $i) {
        Event::create(['uuid' => (string) Str::uuid(), 'computer_id' => $computer->id, 'type' => 'execution', 'action' => 'blocked', 'occurred_at' => now()->subMinutes($i)]);
    }

    $this->artisan('gatekin:check-alerts')->assertSuccessful();

    expect(Alert::sole()->type)->toBe(AlertType::BlockSpike)
        ->and(Alert::sole()->body)->toStartWith('3 launches');
});
