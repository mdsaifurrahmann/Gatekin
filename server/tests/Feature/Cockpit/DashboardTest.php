<?php

use App\Models\Computer;
use App\Models\Event;
use App\Models\User;
use Illuminate\Support\Carbon;

it('counts blocked launches per hour for the last day', function () {
    Carbon::setTestNow('2026-12-09 10:20:00');
    $computer = Computer::factory()->create();
    $at = fn (string $time, string $action = 'blocked') => Event::factory()->for($computer)->create(['action' => $action, 'occurred_at' => $time]);

    $at('2026-12-09 10:05:00');
    $at('2026-12-09 10:19:59');
    $at('2026-12-09 09:59:59');
    $at('2026-12-09 05:30:00');
    $at('2026-12-09 05:31:00', 'learned');
    $at('2026-12-08 09:59:00');

    $this->actingAs(User::factory()->create())
        ->get(route('dashboard'))
        ->assertInertia(fn ($page) => $page
            ->has('timeline', 24)
            ->where('timeline.23.hour', '2026-12-09T10:00:00+00:00')
            ->where('timeline.23.blocked', 2)
            ->where('timeline.22.blocked', 1)
            ->where('timeline.18.blocked', 1)
            ->where('timeline.0.blocked', 0)
            ->where('stats.blocked_24h', 4));
});
