<?php

namespace App\Console\Commands;

use App\Enums\ProtectionMode;
use App\Models\AuditLog;
use App\Models\EnrollmentToken;
use App\Models\Group;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

#[Signature('gatekin:group {name : Group name, created if missing} {--mode= : learning, monitor or secure} {--token : Issue an enrollment token and print it}')]
#[Description('Create or update a group and optionally issue an enrollment token')]
class ManageGroup extends Command
{
    public function handle(): int
    {
        $mode = $this->option('mode') ? ProtectionMode::tryFrom((string) $this->option('mode')) : null;

        if ($this->option('mode') && ($mode === null || $mode === ProtectionMode::Installation)) {
            $this->components->error('Mode must be learning, monitor or secure.');

            return self::INVALID;
        }

        $group = Group::firstOrCreate(['name' => (string) $this->argument('name')], [
            'mode' => ProtectionMode::Learning,
            'learning_until' => now()->addDays((int) config('gatekin.learning_days')),
        ]);

        if ($mode) {
            $group->update([
                'mode' => $mode,
                'learning_until' => $mode === ProtectionMode::Learning ? ($group->learning_until ?? now()->addDays((int) config('gatekin.learning_days'))) : null,
            ]);
            AuditLog::record('group.mode_changed', $group, ['mode' => $mode->value, 'via' => 'console']);
        }

        if ($this->option('token')) {
            [, $plain] = EnrollmentToken::issue($group, ['name' => 'Console']);
            $this->line($plain);

            return self::SUCCESS;
        }

        $this->components->info("{$group->name} is in {$group->mode->label()} mode.");

        return self::SUCCESS;
    }
}
