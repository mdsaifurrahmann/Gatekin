<?php

use App\Models\Event;
use Illuminate\Support\Facades\Schedule;

Schedule::command('model:prune', ['--model' => [Event::class]])->daily()->at('03:15');

Schedule::command('queue:work', ['--stop-when-empty', '--max-time' => 55, '--tries' => 3])
    ->everyMinute()
    ->withoutOverlapping(5);

Schedule::command('gatekin:digest')->weeklyOn(1, '08:00');
Schedule::command('gatekin:check-alerts')->everyFiveMinutes();
