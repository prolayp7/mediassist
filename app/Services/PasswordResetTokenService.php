<?php

namespace App\Services;

use CodeIgniter\Database\BaseConnection;
use Config\Database;
use DateTimeImmutable;
use InvalidArgumentException;
use RuntimeException;
use Throwable;

class PasswordResetTokenService
{
    private BaseConnection $db;

    private int $tokenTtl;

    public function __construct(?BaseConnection $db = null)
    {
        $this->db = $db ?? Database::connect();

        $this->tokenTtl = (int) env(
            'PASSWORD_RESET_TOKEN_TTL',
            1800
        );

        if ($this->tokenTtl <= 0) {
            throw new InvalidArgumentException(
                'Password reset token TTL must be greater than zero.'
            );
        }
    }

    /**
     * Generate and store a password reset token.
     *
     * Only the SHA-256 hash is stored in the database.
     */
    public function issue(int $userId): array
    {
        if ($userId <= 0) {
            throw new InvalidArgumentException(
                'A valid user ID is required.'
            );
        }

        $rawToken = bin2hex(random_bytes(32));

        $tokenHash = hash('sha256', $rawToken);

        $now = new DateTimeImmutable();

        $expiresAt = $now->modify(
            '+' . $this->tokenTtl . ' seconds'
        );

        $this->db->transBegin();

        try {
            /*
             * Lock the user row to serialize simultaneous
             * reset-token issuance requests for the same user.
             */
            $user = $this->db->query(
                'SELECT id FROM users WHERE id = ? FOR UPDATE',
                [$userId]
            )->getRowArray();

            if ($user === null) {
                throw new RuntimeException(
                    'Unable to issue password reset token.'
                );
            }

            // Invalidate previous unused tokens.
            $this->db->table('password_reset_tokens')
                ->where('user_id', $userId)
                ->where('used_at', null)
                ->update([
                    'used_at' => $now->format('Y-m-d H:i:s'),
                ]);

            // Store the new hashed token.
            $this->db->table('password_reset_tokens')->insert([
                'user_id'    => $userId,
                'token_hash' => $tokenHash,
                'expires_at' => $expiresAt->format('Y-m-d H:i:s'),
                'used_at'    => null,
                'created_at' => $now->format('Y-m-d H:i:s'),
            ]);

            $this->commitOrFail();

            return [
                'token'      => $rawToken,
                'expires_at' => $expiresAt->format(DATE_ATOM),
            ];
        } catch (Throwable $exception) {
            $this->db->transRollback();

            throw $exception;
        }
    }

    /**
     * Validate a raw password reset token.
     */
    public function validate(string $rawToken): ?array
    {
        if (trim($rawToken) === '') {
            return null;
        }

        $tokenHash = hash('sha256', $rawToken);

        return $this->db->table('password_reset_tokens')
            ->where('token_hash', $tokenHash)
            ->where('used_at', null)
            ->where('expires_at >', date('Y-m-d H:i:s'))
            ->get()
            ->getRowArray() ?: null;
    }

    /**
     * Atomically consume a password reset token.
     *
     * Returns the associated user ID on success.
     * Returns null if the token is invalid, expired or already used.
     */
    public function consume(string $rawToken): ?int
    {
        if (trim($rawToken) === '') {
            return null;
        }

        $tokenHash = hash('sha256', $rawToken);

        $now = date('Y-m-d H:i:s');

        $this->db->transBegin();

        try {
            $token = $this->db->table('password_reset_tokens')
                ->where('token_hash', $tokenHash)
                ->where('used_at', null)
                ->where('expires_at >', $now)
                ->get()
                ->getRowArray();

            if ($token === null) {
                $this->db->transRollback();

                return null;
            }

            /*
             * Conditional update ensures that only one
             * concurrent request can consume this token.
             */
            $this->db->table('password_reset_tokens')
                ->where('id', $token['id'])
                ->where('used_at', null)
                ->where('expires_at >', $now)
                ->update([
                    'used_at' => $now,
                ]);

            if ($this->db->affectedRows() !== 1) {
                $this->db->transRollback();

                return null;
            }

            $this->commitOrFail();

            return (int) $token['user_id'];
        } catch (Throwable $exception) {
            $this->db->transRollback();

            throw $exception;
        }
    }

    /**
     * Commit transaction and verify transaction status.
     */
    private function commitOrFail(): void
    {
        if ($this->db->transStatus() === false) {
            throw new RuntimeException(
                'Unable to complete password reset token operation.'
            );
        }

        $this->db->transCommit();
    }
}