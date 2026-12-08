<?php

use App\Models\Event;

it('prunes events older than the retention window', function () {
    config(['gatekin.event_retention_days' => 30]);
    $old = Event::factory()->create(['occurred_at' => now()->subDays(31)]);
    $recent = Event::factory()->create(['occurred_at' => now()->subDays(29)]);

    $this->artisan('model:prune', ['--model' => [Event::class]])->assertSuccessful();

    expect($old->fresh())->toBeNull()->and($recent->fresh())->not->toBeNull();
});

it('runs pruning and the queue from the scheduler', function () {
    $this->artisan('schedule:list')
        ->expectsOutputToContain('model:prune')
        ->expectsOutputToContain('queue:work')
        ->assertSuccessful();
});
