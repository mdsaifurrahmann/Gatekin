<?php

namespace App\Console\Commands;

use App\Support\EnvFile;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Minishlink\WebPush\VAPID;

#[Signature('gatekin:vapid {--force : Replace existing keys. Every browser has to subscribe again.} {--show : Print the keys instead of writing .env}')]
#[Description('Generate the VAPID keys used for browser push notifications')]
class GenerateVapidKeys extends Command
{
    public function handle(): int
    {
        $keys = VAPID::createVapidKeys();

        if ($this->option('show')) {
            $this->line("GATEKIN_VAPID_PUBLIC_KEY={$keys['publicKey']}");
            $this->line("GATEKIN_VAPID_PRIVATE_KEY={$keys['privateKey']}");

            return self::SUCCESS;
        }

        if (config('gatekin.vapid.public_key') && ! $this->option('force')) {
            $this->components->info('VAPID keys already exist. Use --force to replace them.');

            return self::SUCCESS;
        }

        $path = $this->laravel->environmentFilePath();
        EnvFile::set($path, 'GATEKIN_VAPID_PUBLIC_KEY', $keys['publicKey']);
        EnvFile::set($path, 'GATEKIN_VAPID_PRIVATE_KEY', $keys['privateKey']);

        $this->components->info('VAPID keys written to .env. Browser push notifications are ready.');

        return self::SUCCESS;
    }
}
