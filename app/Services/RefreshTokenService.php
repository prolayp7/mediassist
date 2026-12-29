<?php

namespace App\Services;

use CodeIgniter\Database\BaseConnection;
use Config\Database;
use DateTimeImmutable;
use InvalidArgumentException;
use RuntimeException;
use Throwable;

class RefreshTokenService
{
    private BaseConnection $db;

    private int $refreshTokenTtl;

    public function __construct(?BaseConnection $db = null)
    {
        $this->db = $db ?? Database::connect();

        $this->refreshTokenTtl = (int) env(
            'REFRESH_TOKEN_TTL',
            604800
        );

        if ($this->refreshTokenTtl <= 0) {
            throw new RuntimeException(
                'Refresh token TTL must be greater than zero.'
            );
        }
    }

    /**
     * Issue an initial refresh token for a user.
     */
    public function issue(
        int $userId,
        array $context = []
    ): array {
        $this->validateUserId($userId);

        $rawToken = $this->generateToken();
        $tokenHash = $this->hashToken($rawToken);

        $familyId = $this->generateUuidV4();

        $now = new DateTimeImmutable();
        $expiresAt = $now->modify(
            '+' . $this->refreshTokenTtl . ' seconds'
        );

        $this->db->transBegin();

        try {
            $this->db->table('refresh_tokens')->insert([
                'user_id' => $userId,
                'token_hash' => $tokenHash,
                'family_id' => $familyId,
                'parent_id' => null,
                'replaced_by_token_id' => null,
                'expires_at' => $expiresAt->format('Y-m-d H:i:s'),
                'revoked_at' => null,
                'last_used_at' => null,
                'ip_address' => $this->normalizeContextValue(
                    $context['ip_address'] ?? null,
                    45
                ),
                'user_agent' => $this->normalizeContextValue(
                    $context['user_agent'] ?? null,
                    512
                ),
                'created_at' => $now->format('Y-m-d H:i:s'),
            ]);

            $tokenId = (int) $this->db->insertID();

            if ($tokenId <= 0 || $this->db->transStatus() === false) {
                throw new RuntimeException(
                    'Unable to create refresh token.'
                );
            }

            $this->commitOrFail();

            return [
                'refresh_token' => $rawToken,
                'expires_at' => $expiresAt->format(DATE_ATOM),
                'family_id' => $familyId,
            ];
        } catch (Throwable $exception) {
            $this->db->transRollback();

            throw $exception;
        }
    }

    /**
     * Rotate an existing refresh token.
     *
     * All operations within a token family are serialized.
     *
     * Returns null when the token is invalid, expired,
     * or has already been revoked.
     *
     * Reuse of a revoked token revokes the entire family.
     */
    public function rotate(
        string $rawToken,
        array $context = []
    ): ?array {
        if ($rawToken === '') {
            return null;
        }

        $tokenHash = $this->hashToken($rawToken);

        $this->db->transBegin();

        try {
            /*
            * Step 1:
            * Find the family without taking a row lock.
            *
            * We will acquire locks in a consistent order
            * using the family ID.
            */
            $initialToken = $this->db->query(
                'SELECT family_id
                FROM refresh_tokens
                WHERE token_hash = ?
                LIMIT 1',
                [$tokenHash]
            )->getRowArray();

            if ($initialToken === null) {
                $this->commitOrFail();

                return null;
            }

            $familyId = $initialToken['family_id'];

            /*
            * Step 2:
            * Lock every existing row in the family,
            * always ordered by ID.
            */
            $this->lockTokenFamily($familyId);

            /*
            * Step 3:
            * Re-read the requested token using a locking read.
            *
            * This is important because another request may
            * have rotated it while we waited for the family lock.
            */
            $token = $this->db->query(
                'SELECT *
                FROM refresh_tokens
                WHERE token_hash = ?
                AND family_id = ?
                LIMIT 1
                FOR UPDATE',
                [$tokenHash, $familyId]
            )->getRowArray();

            if ($token === null) {
                $this->commitOrFail();

                return null;
            }

            $now = new DateTimeImmutable();
            $nowString = $now->format('Y-m-d H:i:s');

            /*
            * Step 4:
            * Detect token reuse.
            *
            * A previously consumed token must not be usable.
            * Revoke all active descendants in its family.
            */
            if ($token['revoked_at'] !== null) {
                $this->refreshTokenService->revokeAllForUser($familyId);

                $this->commitOrFail();

                return null;
            }

            /*
            * Step 5:
            * Reject expired tokens.
            */
            $expiresAt = new DateTimeImmutable(
                $token['expires_at']
            );

            if ($expiresAt <= $now) {
                $this->db->table('refresh_tokens')
                    ->where('id', $token['id'])
                    ->where('revoked_at', null)
                    ->update([
                        'revoked_at' => $nowString,
                    ]);

                $newTokenId = (int) $this->db->insertID();

                if (
                    $newTokenId <= 0 ||
                    $this->db->transStatus() === false
                ) {
                    throw new RuntimeException(
                        'Unable to create replacement refresh token.'
                    );
                }

                $this->commitOrFail();

                return null;
            }

            /*
            * Step 6:
            * Generate the replacement token.
            */
            $newRawToken = $this->generateToken();
            $newTokenHash = $this->hashToken($newRawToken);

            $newExpiresAt = $now->modify(
                '+' . $this->refreshTokenTtl . ' seconds'
            );

            $this->db->table('refresh_tokens')->insert([
                'user_id' => $token['user_id'],
                'token_hash' => $newTokenHash,
                'family_id' => $familyId,
                'parent_id' => $token['id'],
                'replaced_by_token_id' => null,
                'expires_at' => $newExpiresAt->format('Y-m-d H:i:s'),
                'revoked_at' => null,
                'last_used_at' => null,
                'ip_address' => $this->normalizeContextValue(
                    $context['ip_address'] ?? null,
                    45
                ),
                'user_agent' => $this->normalizeContextValue(
                    $context['user_agent'] ?? null,
                    512
                ),
                'created_at' => $nowString,
            ]);

            $newTokenId = (int) $this->db->insertID();

            if ($newTokenId <= 0) {
                throw new RuntimeException(
                    'Unable to create replacement refresh token.'
                );
            }

            /*
            * Step 7:
            * Consume the old token and link it to the replacement.
            */
            $this->db->table('refresh_tokens')
                ->where('id', $token['id'])
                ->where('revoked_at', null)
                ->update([
                    'revoked_at' => $nowString,
                    'last_used_at' => $nowString,
                    'replaced_by_token_id' => $newTokenId,
                ]);

            if ($this->db->affectedRows() !== 1) {
                throw new RuntimeException(
                    'Unable to consume the previous refresh token.'
                );
            }

            /*
            * Step 8:
            * Commit both operations atomically.
            */
            $this->commitOrFail();

            return [
                'refresh_token' => $newRawToken,
                'expires_at' => $newExpiresAt->format(DATE_ATOM),
                'family_id' => $familyId,
                'user_id' => (int) $token['user_id'],
            ];
        } catch (Throwable $exception) {
            $this->db->transRollback();

            throw $exception;
        }
    }


    /**
     * Lock all existing refresh-token rows in a family.
     *
     * Always acquire locks in ascending ID order to reduce
     * deadlocks between operations involving the same family.
     */
    private function lockTokenFamily(string $familyId): void
    {
        $this->db->query(
            'SELECT id
            FROM refresh_tokens
            WHERE family_id = ?
            ORDER BY id ASC
            FOR UPDATE',
            [$familyId]
        )->getResultArray();
    }

    /**
     * Revoke an entire refresh-token family.
     */
    public function revokeFamily(string $familyId): bool
    {
        if ($familyId === '') {
            throw new InvalidArgumentException(
                'Token family ID is required.'
            );
        }

        $this->db->transBegin();

        try {
            $this->lockTokenFamily($familyId);

            $this->refreshTokenService->revokeAllForUser($familyId);

            $this->commitOrFail();

            return true;
        } catch (Throwable $exception) {
            $this->db->transRollback();

            throw $exception;
        }
    }

   /**
     * Revoke all refresh-token sessions belonging to a user.
     */
    public function revokeAllForUser(int $userId): bool
    {
        $this->validateUserId($userId);

        $this->db->transBegin();

        try {
            // Lock existing user tokens in a consistent order.
            $this->db->query(
                'SELECT id
                FROM refresh_tokens
                WHERE user_id = ?
                ORDER BY id ASC
                FOR UPDATE',
                [$userId]
            )->getResultArray();

            $this->db->table('refresh_tokens')
                ->where('user_id', $userId)
                ->where('revoked_at', null)
                ->update([
                    'revoked_at' => date('Y-m-d H:i:s'),
                ]);

            $this->commitOrFail();

            return true;
        } catch (Throwable $exception) {
            $this->db->transRollback();

            throw $exception;
        }
    }

    /**
     * Revoke every active token in a family.
     *
     * Must be called inside an active transaction.
     * The caller is responsible for acquiring family locks.
     */
    private function revokeFamilyWithinTransaction(
        string $familyId
    ): void {
        $updated = $this->db->table('refresh_tokens')
            ->where('family_id', $familyId)
            ->where('revoked_at', null)
            ->update([
                'revoked_at' => date('Y-m-d H:i:s'),
            ]);

        if ($updated === false) {
            throw new RuntimeException(
                'Unable to revoke refresh-token family.'
            );
        }
    }

    /**
     * Generate a cryptographically secure opaque token.
     */
    private function generateToken(): string
    {
        return bin2hex(random_bytes(32));
    }

    /**
     * Hash a raw refresh token.
     */
    private function hashToken(string $token): string
    {
        return hash('sha256', $token);
    }

    /**
     * Generate a UUID v4 without requiring an additional package.
     */
    private function generateUuidV4(): string
    {
        $bytes = random_bytes(16);

        $bytes[6] = chr((ord($bytes[6]) & 0x0f) | 0x40);
        $bytes[8] = chr((ord($bytes[8]) & 0x3f) | 0x80);

        $hex = bin2hex($bytes);

        return sprintf(
            '%s-%s-%s-%s-%s',
            substr($hex, 0, 8),
            substr($hex, 8, 4),
            substr($hex, 12, 4),
            substr($hex, 16, 4),
            substr($hex, 20, 12)
        );
    }

    private function validateUserId(int $userId): void
    {
        if ($userId <= 0) {
            throw new InvalidArgumentException(
                'A valid user ID is required.'
            );
        }
    }

    private function normalizeContextValue(
        mixed $value,
        int $maxLength
    ): ?string {
        if (! is_string($value) || $value === '') {
            return null;
        }

        return mb_substr($value, 0, $maxLength);
    }

    /**
     * Commit the active transaction or throw.
     */
    private function commitOrFail(): void
    {
        if ($this->db->transStatus() === false) {
            throw new RuntimeException(
                'Refresh token transaction failed.'
            );
        }

        if (!$this->db->transCommit()) {
            throw new RuntimeException(
                'Unable to commit refresh token transaction.'
            );
        }
    }
}