<?php

use App\Support\PolicySigner;

it('signs messages that verify with its public key', function () {
    $signer = new PolicySigner(PolicySigner::generateKey());

    expect(sodium_crypto_sign_verify_detached($signer->sign('bundle'), 'bundle', $signer->publicKey()))->toBeTrue()
        ->and(sodium_crypto_sign_verify_detached($signer->sign('bundle'), 'bundl3', $signer->publicKey()))->toBeFalse();
});

it('refuses a missing or malformed key', function (?string $key) {
    new PolicySigner($key);
})->with([null, '', 'not-base64!', base64_encode('short')])->throws(RuntimeException::class);
