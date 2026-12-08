<?php

namespace App\Console\Commands;

use App\Support\EnvFile;
use App\Support\PolicySigner;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

#[Signature('gatekin:keys {--force : Replace an existing key. Enrolled agents must re-enroll.} {--show : Print the key instead of writing .env}')]
#[Description('Generate the Ed25519 key that signs policy bundles')]
class GenerateSigningKey extends Command
{
    public function handle(): int
    {
        $key = PolicySigner::generateKey();

        if ($this->option('show')) {
            $this->line($key);

            return self::SUCCESS;
        }

        if (config('gatekin.signing_key') && ! $this->option('force')) {
            $this->components->info('A signing key already exists. Use --force to replace it.');

            return self::SUCCESS;
        }

        EnvFile::set($this->laravel->environmentFilePath(), 'GATEKIN_SIGNING_KEY', $key);

        $this->components->info('Policy signing key written to .env.');

        return self::SUCCESS;
    }
}
