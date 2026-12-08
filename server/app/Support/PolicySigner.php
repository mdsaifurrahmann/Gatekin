<?php

namespace App\Support;

use RuntimeException;

final class PolicySigner
{
    /** @var non-empty-string */
    private string $secretKey;

    public function __construct(?string $encodedKey)
    {
        $decoded = $encodedKey ? base64_decode($encodedKey, true) : false;

        if ($decoded === false || strlen($decoded) !== SODIUM_CRYPTO_SIGN_SECRETKEYBYTES) {
            throw new RuntimeException('GATEKIN_SIGNING_KEY is missing or invalid. Run php artisan gatekin:keys.');
        }

        $this->secretKey = $decoded;
    }

    public static function generateKey(): string
    {
        return base64_encode(sodium_crypto_sign_secretkey(sodium_crypto_sign_keypair()));
    }

    public function sign(string $message): string
    {
        return sodium_crypto_sign_detached($message, $this->secretKey);
    }

    public function publicKey(): string
    {
        return sodium_crypto_sign_publickey_from_secretkey($this->secretKey);
    }
}
