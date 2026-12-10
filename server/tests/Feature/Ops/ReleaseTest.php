<?php

use App\Enums\Role;
use App\Models\AgentRelease;
use App\Models\Computer;
use App\Models\User;
use Illuminate\Support\Facades\Storage;

beforeEach(function () {
    Storage::fake('local');
    $pair = sodium_crypto_sign_keypair();
    config([
        'gatekin.release_signing_key' => base64_encode(sodium_crypto_sign_secretkey($pair)),
        'gatekin.release_public_key' => base64_encode(sodium_crypto_sign_publickey($pair)),
    ]);
    $this->binary = tempnam(sys_get_temp_dir(), 'gk');
    file_put_contents($this->binary, 'agent-binary-0.2.0');
});

function publish(string $version = '0.2.0', array $extra = []): int
{
    return test()->artisan('gatekin:release', ['file' => test()->binary, '--agent-version' => $version, '--platform' => 'macos-aarch64', ...$extra])->run();
}

it('publishes a release signed by the release key', function () {
    expect(publish())->toBe(0);

    $release = AgentRelease::sole();
    $message = AgentRelease::message('0.2.0', 'macos-aarch64', hash('sha256', 'agent-binary-0.2.0'));
    expect($release->sha256)->toBe(hash('sha256', 'agent-binary-0.2.0'))
        ->and(sodium_crypto_sign_verify_detached(base64_decode($release->signature), $message, base64_decode(config('gatekin.release_public_key'))))->toBeTrue();
    Storage::disk('local')->assertExists($release->path);
});

it('refuses a signature from another key and bad input', function () {
    $other = sodium_crypto_sign_secretkey(sodium_crypto_sign_keypair());
    $forged = base64_encode(sodium_crypto_sign_detached('x', $other));

    expect(publish('0.2.0', ['--signature' => $forged]))->toBe(1)
        ->and(publish('latest'))->toBe(1)
        ->and(AgentRelease::count())->toBe(0);
});

it('offers the newest active release for the platform', function () {
    publish('0.2.0');
    publish('0.3.0', ['--inactive' => true]);
    $computer = Computer::factory()->create();

    $offer = agentCall($computer, 'POST', route('agent.sync'), ['agent_version' => '0.1.0', 'platform' => 'macos-aarch64'])->json('update');
    expect($offer)->toMatchArray(['version' => '0.2.0', 'platform' => 'macos-aarch64', 'size' => 18]);

    expect(agentCall($computer, 'POST', route('agent.sync'), ['agent_version' => '0.2.0', 'platform' => 'macos-aarch64'])->json('update'))->toBeNull()
        ->and(agentCall($computer, 'POST', route('agent.sync'), ['agent_version' => '0.1.0', 'platform' => 'windows-x86_64'])->json('update'))->toBeNull()
        ->and(agentCall($computer, 'POST', route('agent.sync'), ['agent_version' => '0.1.0'])->json('update'))->toBeNull();

    agentCall($computer, 'GET', $offer['url'])->assertOk()->assertStreamedContent('agent-binary-0.2.0');
    $this->get($offer['url'])->assertUnauthorized();
});

it('lets managers pause a rollout', function () {
    publish();
    $release = AgentRelease::sole();
    $computer = Computer::factory()->create();

    $this->actingAs(User::factory()->role(Role::Auditor)->create())
        ->patch(route('releases.update', $release), ['active' => false])->assertForbidden();
    $this->actingAs(User::factory()->create())
        ->patch(route('releases.update', $release), ['active' => false])->assertRedirect();

    expect(agentCall($computer, 'POST', route('agent.sync'), ['agent_version' => '0.1.0', 'platform' => 'macos-aarch64'])->json('update'))->toBeNull();
    agentCall($computer, 'GET', route('agent.releases.download', $release, false))->assertNotFound();
});
