<?php

namespace App\Services;

use Exception;
use Illuminate\Support\Facades\Log;

class CertificateSignerService
{
    /**
     * The Ed25519 private key, loaded from environment.
     * Must be a 64-byte hex string (or bin).
     */
    private string $privateKeyHex;

    public function __construct()
    {
        $this->privateKeyHex = (string) config('license.private_key');
    }

    /**
     * Sign a stored licence again with a fresh offline lease.
     */
    public function lease(array $payload, ?\DateTimeInterface $expiresAt): array
    {
        $until = now()->addDays((int) config('license.lease_days'));

        if ($expiresAt && $until->greaterThan($expiresAt)) {
            $until = \Illuminate\Support\Carbon::instance($expiresAt);
        }

        $payload['expires_at'] = $expiresAt?->format(DATE_ATOM);
        $payload['lease_until'] = $until->toIso8601String();

        return $this->signCertificate($payload);
    }

    /**
     * Sign a certificate payload and return the signature + base64 encoded payload.
     *
     * @param array $payload
     * @return array
     * @throws Exception
     */
    public function signCertificate(array $payload): array
    {
        if ($this->privateKeyHex === '' || ! ctype_xdigit($this->privateKeyHex) || strlen($this->privateKeyHex) !== 128) {
            // A temporary key would produce licences no installed app can verify.
            throw new Exception('ED25519_PRIVATE_KEY is not set.');
        }

        // Signer and apps must encode the same bytes, whatever order the database returns.
        // HMS sorts only the top level, so nested lists must keep their order.
        ksort($payload);

        try {
            $privateKey = sodium_hex2bin($this->privateKeyHex);
            $payloadString = json_encode($payload, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
            
            $signature = sodium_crypto_sign_detached($payloadString, $privateKey);
            
            return [
                'payload' => $payload,
                'signature' => sodium_bin2hex($signature),
            ];
        } catch (\Throwable $e) {
            Log::error('CertificateSigner: Failed to sign certificate', ['error' => $e->getMessage()]);
            throw new Exception('Could not generate digital signature.');
        }
    }

    /**
     * Generate a new Ed25519 keypair for configuration.
     *
     * @return array{public: string, private: string}
     */
    public static function generateKeyPair(): array
    {
        $keyPair = sodium_crypto_sign_keypair();
        return [
            'public' => sodium_bin2hex(sodium_crypto_sign_publickey($keyPair)),
            'private' => sodium_bin2hex(sodium_crypto_sign_secretkey($keyPair)),
        ];
    }
}
