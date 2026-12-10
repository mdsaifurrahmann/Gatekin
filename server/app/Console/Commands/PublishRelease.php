<?php

namespace App\Console\Commands;

use App\Models\AgentRelease;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Storage;

#[Signature('gatekin:release
    {file : Path to the agent binary}
    {--agent-version= : Version the binary reports, such as 0.2.0}
    {--platform= : macos-aarch64, macos-x86_64 or windows-x86_64}
    {--signature= : Base64 Ed25519 signature made by the release key. Without it, GATEKIN_RELEASE_SIGNING_KEY signs here.}
    {--inactive : Upload without offering it to agents yet}')]
#[Description('Publish a signed agent release that agents update to')]
class PublishRelease extends Command
{
    public function handle(): int
    {
        $file = (string) $this->argument('file');
        $version = (string) $this->option('agent-version');
        $platform = (string) $this->option('platform');

        if (! is_file($file)) {
            $this->components->error("No file at {$file}.");

            return self::FAILURE;
        }
        if (preg_match('/^\d+\.\d+\.\d+(?:-[0-9A-Za-z.-]+)?$/', $version) !== 1) {
            $this->components->error('Pass --agent-version as MAJOR.MINOR.PATCH.');

            return self::FAILURE;
        }
        if (! in_array($platform, AgentRelease::PLATFORMS, true)) {
            $this->components->error('Pass --platform as one of '.implode(', ', AgentRelease::PLATFORMS).'.');

            return self::FAILURE;
        }

        $sha256 = (string) hash_file('sha256', $file);
        $message = AgentRelease::message($version, $platform, $sha256);
        $signature = $this->option('signature');

        if (! is_string($signature) || $signature === '') {
            $key = base64_decode((string) config('gatekin.release_signing_key'), true);
            if ($key === false || strlen($key) !== SODIUM_CRYPTO_SIGN_SECRETKEYBYTES) {
                $this->components->error('Pass --signature, or set GATEKIN_RELEASE_SIGNING_KEY where you build releases.');

                return self::FAILURE;
            }
            $signature = base64_encode(sodium_crypto_sign_detached($message, $key));
        }

        $public = base64_decode((string) config('gatekin.release_public_key'), true);
        $raw = base64_decode($signature, true);
        if ($public === false || strlen($public) !== SODIUM_CRYPTO_SIGN_PUBLICKEYBYTES || $raw === false || strlen($raw) !== SODIUM_CRYPTO_SIGN_BYTES
            || ! sodium_crypto_sign_verify_detached($raw, $message, $public)) {
            $this->components->error('The signature does not verify against GATEKIN_RELEASE_PUBLIC_KEY. Agents would refuse this release.');

            return self::FAILURE;
        }

        $path = "releases/{$platform}/gatekin-{$version}".(str_starts_with($platform, 'windows') ? '.exe' : '');
        Storage::disk('local')->put($path, (string) file_get_contents($file));

        AgentRelease::updateOrCreate(['version' => $version, 'platform' => $platform], [
            'sha256' => $sha256,
            'signature' => $signature,
            'size' => (int) filesize($file),
            'path' => $path,
            'active' => ! $this->option('inactive'),
        ]);

        $this->components->info("Published {$version} for {$platform}.");

        return self::SUCCESS;
    }
}
