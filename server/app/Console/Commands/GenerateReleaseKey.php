<?php

namespace App\Console\Commands;

use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

#[Signature('gatekin:release-key')]
#[Description('Generate the Ed25519 key pair that signs agent releases')]
class GenerateReleaseKey extends Command
{
    public function handle(): int
    {
        $pair = sodium_crypto_sign_keypair();

        $this->line('GATEKIN_RELEASE_SIGNING_KEY='.base64_encode(sodium_crypto_sign_secretkey($pair)));
        $this->line('GATEKIN_RELEASE_PUBLIC_KEY='.base64_encode(sodium_crypto_sign_publickey($pair)));
        $this->newLine();
        $this->components->info('Keep the signing key where releases are built, not on the server. Build agents with GATEKIN_RELEASE_KEY set to the public key.');

        return self::SUCCESS;
    }
}
