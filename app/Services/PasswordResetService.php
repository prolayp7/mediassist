<?php

namespace App\Services;

use App\Models\PasswordResetTokenModel;
use App\Models\UserModel;
use CodeIgniter\Database\BaseConnection;
use Config\Database;
use InvalidArgumentException;
use RuntimeException;
use Throwable;

class PasswordResetService
{
    private BaseConnection $db;

    private PasswordResetTokenModel $passwordResetTokenModel;

    private UserModel $userModel;

    private RefreshTokenService $refreshTokenService;
    

    private int $tokenTtl;

    public function __construct(
        ?BaseConnection $db = null,
        ?PasswordResetTokenModel $passwordResetTokenModel = null,
        ?UserModel $userModel = null,
        ?RefreshTokenService $refreshTokenService = null
    ) {
        $this->db = $db ?? Database::connect();

        $this->passwordResetTokenModel =
            $passwordResetTokenModel ?? new PasswordResetTokenModel();

        $this->userModel = $userModel ?? new UserModel();

        $this->refreshTokenService =
            $refreshTokenService ?? new RefreshTokenService($this->db);

        $this->tokenTtl = (int) env(
            'PASSWORD_RESET_TOKEN_TTL',
            1800
        );

        if ($this->tokenTtl <= 0) {
            throw new InvalidArgumentException(
                'Password reset token TTL must be positive.'
            );
        }
    }

    /**
     * Issue a password reset token.
     *
     * Returns null when the user does not exist or is inactive.
     */
    public function issue(string $email): ?array
    {
        $email = strtolower(trim($email));

        if (! filter_var($email, FILTER_VALIDATE_EMAIL)) {
            throw new InvalidArgumentException('Invalid email address.');
        }

        $user = $this->userModel->findActiveByEmail($email);

        if ($user === null) {
            return null;
        }

        $rawToken = bin2hex(random_bytes(32));
        $tokenHash = hash('sha256', $rawToken);

        $now = time();
        $expiresAt = $now + $this->tokenTtl;

        $this->db->transBegin();

        try {
            // Invalidate previous unused reset tokens.
            $this->passwordResetTokenModel
                ->where('user_id', $user['id'])
                ->where('used_at', null)
                ->set(['used_at' => date('Y-m-d H:i:s', $now)])
                ->update();

            $inserted = $this->passwordResetTokenModel->insert([
                'user_id'    => $user['id'],
                'token_hash' => $tokenHash,
                'expires_at' => date('Y-m-d H:i:s', $expiresAt),
                'used_at'    => null,
                'created_at' => date('Y-m-d H:i:s', $now),
            ]);

            if ($inserted === false || $this->db->transStatus() === false) {
                throw new RuntimeException(
                    'Unable to create password reset token.'
                );
            }

            $this->db->transCommit();

            return [
                'token'      => $rawToken,
                'expires_at' => date(DATE_ATOM, $expiresAt),
            ];
        } catch (Throwable $exception) {
            $this->db->transRollback();

            throw $exception;
        }
    }

    /**
     * Reset a user's password using a valid reset token.
     */
    public function resetPassword(
        string $rawToken,
        string $newPassword
    ): bool {
        if ($rawToken === '') {
            throw new InvalidArgumentException(
                'Password reset token is required.'
            );
        }

        if (strlen($newPassword) < 12) {
            throw new InvalidArgumentException(
                'Password must contain at least 12 characters.'
            );
        }

        $tokenHash = hash('sha256', $rawToken);

        $this->db->transBegin();

        try {
            // Lock the reset-token row to prevent concurrent consumption.
            $token = $this->db->query(
                'SELECT * FROM password_reset_tokens
                 WHERE token_hash = ?
                 LIMIT 1 FOR UPDATE',
                [$tokenHash]
            )->getRowArray();

            if (
                $token === null ||
                $token['used_at'] !== null ||
                strtotime($token['expires_at']) <= time()
            ) {
                $this->db->transRollback();

                return false;
            }

            $user = $this->db->query(
                'SELECT * FROM users
                 WHERE id = ?
                 LIMIT 1 FOR UPDATE',
                [$token['user_id']]
            )->getRowArray();

            if ($user === null || $user['status'] !== 'active') {
                $this->db->transRollback();

                return false;
            }

            $passwordHash = password_hash(
                $newPassword,
                PASSWORD_DEFAULT
            );

            if ($passwordHash === false) {
                throw new RuntimeException(
                    'Unable to hash the new password.'
                );
            }

            $updated = $this->db->table('users')
                ->where('id', $user['id'])
                ->update([
                    'password_hash' => $passwordHash,
                    'token_version' => ((int) $user['token_version']) + 1,
                    'updated_at'    => date('Y-m-d H:i:s'),
                ]);

            if ($updated === false) {
                throw new RuntimeException(
                    'Unable to update user password.'
                );
            }

            // Consume the token conditionally.
            $consumed = $this->db->table('password_reset_tokens')
                ->where('id', $token['id'])
                ->where('used_at', null)
                ->update([
                    'used_at' => date('Y-m-d H:i:s'),
                ]);

            if ($consumed !== true || $this->db->affectedRows() !== 1) {
                throw new RuntimeException(
                    'Unable to consume password reset token.'
                );
            }

            // Invalidate all outstanding password reset tokens.
            $this->db->table('password_reset_tokens')
                ->where('user_id', $user['id'])
                ->where('used_at', null)
                ->update([
                    'used_at' => date('Y-m-d H:i:s'),
                ]);

            // Revoke every refresh-token session.
            $this->refreshTokenService->revokeAllForUser(
                (int) $user['id']
            );

            if ($this->db->transStatus() === false) {
                throw new RuntimeException(
                    'Password reset transaction failed.'
                );
            }

            $this->db->transCommit();

            return true;
        } catch (Throwable $exception) {
            $this->db->transRollback();

            throw $exception;
        }
    }
}