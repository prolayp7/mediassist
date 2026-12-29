<?php

namespace App\Services;

use CodeIgniter\Database\BaseConnection;
use Config\Database;
use Throwable;

class PasswordChangeService
{
    private BaseConnection $db;

    public function __construct(?BaseConnection $db = null)
    {
        $this->db = $db ?? Database::connect();
    }

    public function changePassword(
        int $userId,
        string $currentPassword,
        string $newPassword,
        array $context = []
    ): array {
        if ($userId <= 0) {
            return [
                'success' => false,
                'reason' => 'invalid_user',
            ];
        }

        if (strlen($newPassword) < 12) {
            return [
                'success' => false,
                'reason' => 'password_too_short',
            ];
        }

        if ($currentPassword === $newPassword) {
            return [
                'success' => false,
                'reason' => 'same_password',
            ];
        }

        $this->db->transBegin();

        try {
            // Lock the user row while validating and changing the password.
            $user = $this->db->query(
                'SELECT id, password_hash, status, token_version
                 FROM users
                 WHERE id = ?
                 FOR UPDATE',
                [$userId]
            )->getRowArray();

            if (! $user || $user['status'] !== 'active') {
                $this->db->transRollback();

                return [
                    'success' => false,
                    'reason' => 'invalid_user',
                ];
            }

            if (! password_verify($currentPassword, $user['password_hash'])) {
                $this->db->transRollback();

                return [
                    'success' => false,
                    'reason' => 'invalid_current_password',
                ];
            }

            $passwordHash = password_hash(
                $newPassword,
                PASSWORD_DEFAULT
            );

            if ($passwordHash === false) {
                throw new \RuntimeException('Password hashing failed.');
            }

            // Update the password and invalidate all existing access tokens.
            $updated = $this->db->table('users')
                ->where('id', $userId)
                ->update([
                    'password_hash' => $passwordHash,
                    'token_version' => ((int) $user['token_version']) + 1,
                    'updated_at' => date('Y-m-d H:i:s'),
                ]);

            if ($updated === false) {
                throw new \RuntimeException('Unable to update password.');
            }

            // Revoke every refresh token belonging to this user.
            $now = date('Y-m-d H:i:s');

            $revoked = $this->db->table('refresh_tokens')
                ->where('user_id', $userId)
                ->where('revoked_at', null)
                ->update([
                    'revoked_at' => $now,
                ]);

            if ($revoked === false) {
                throw new \RuntimeException('Unable to revoke refresh tokens.');
            }

            $revokedRefreshTokenCount = $this->db->affectedRows();

            // Write the audit record in the same transaction.
            $auditInserted = $this->db->table('audit_logs')->insert([
                'actor_user_id' => $userId,
                'action' => 'auth.password_changed',
                'entity_type' => 'user',
                'entity_id' => (string) $userId,
                'old_values' => null,
                'new_values' => null,
                'metadata' => json_encode([
                    'refresh_tokens_revoked' => $revokedRefreshTokenCount,
                ], JSON_THROW_ON_ERROR),
                'ip_address' => $context['ip_address'] ?? null,
                'user_agent' => $context['user_agent'] ?? null,
                'created_at' => $now,
            ]);

            if ($auditInserted === false) {
                throw new \RuntimeException('Unable to write password-change audit log.');
            }

            if ($this->db->transStatus() === false) {
                throw new \RuntimeException('Password-change transaction failed.');
            }

            $this->db->transCommit();

            return [
                'success' => true,
            ];
        } catch (Throwable $exception) {
            $this->db->transRollback();

            log_message(
                'error',
                'Password change failed for user {userId}: {message}',
                [
                    'userId' => $userId,
                    'message' => $exception->getMessage(),
                ]
            );

            return [
                'success' => false,
                'reason' => 'operation_failed',
            ];
        }
    }
}