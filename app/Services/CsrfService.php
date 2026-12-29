<?php

namespace App\Services;

use InvalidArgumentException;

class CsrfService
{
    private string $secret;

    public function __construct()
    {
        $this->secret = (string) env('MEDIASSIST_CSRF_SECRET', '');

        if (strlen($this->secret) < 32) {
            throw new InvalidArgumentException(
                'CSRF secret must contain at least 32 characters.'
            );
        }
    }

    public function generateToken(): string
    {
        $nonce = bin2hex(random_bytes(32));

        $signature = hash_hmac(
            'sha256',
            $nonce,
            $this->secret
        );

        return $nonce . '.' . $signature;
    }

    public function validateToken(string $token): bool
    {
        $parts = explode('.', $token);

        if (count($parts) !== 2) {
            return false;
        }

        [$nonce, $signature] = $parts;

        if (
            ! preg_match('/^[a-f0-9]{64}$/', $nonce) ||
            ! preg_match('/^[a-f0-9]{64}$/', $signature)
        ) {
            return false;
        }

        $expectedSignature = hash_hmac(
            'sha256',
            $nonce,
            $this->secret
        );

        return hash_equals($expectedSignature, $signature);
    }
}