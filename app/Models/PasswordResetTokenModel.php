<?php

namespace App\Models;

use CodeIgniter\Model;

class PasswordResetTokenModel extends Model
{
    protected $table            = 'password_reset_tokens';
    protected $primaryKey       = 'id';
    protected $useAutoIncrement = true;
    protected $returnType       = 'array';
    protected $protectFields    = true;

    protected $allowedFields = [
        'user_id',
        'token_hash',
        'expires_at',
        'used_at',
        'created_at',
    ];

    protected $useTimestamps = false;

    /**
     * Find a password reset token by its hash.
     */
    public function findByTokenHash(string $tokenHash): ?array
    {
        return $this->where('token_hash', $tokenHash)->first();
    }

    /**
     * Invalidate all unused reset tokens for a user.
     */
    public function invalidateUnusedTokens(int $userId): bool
    {
        return $this
            ->where('user_id', $userId)
            ->where('used_at', null)
            ->set([
                'used_at' => date('Y-m-d H:i:s'),
            ])
            ->update();
    }

    /**
     * Mark a reset token as used.
     */
    public function markAsUsed(int $tokenId): bool
    {
        return $this
            ->where('id', $tokenId)
            ->where('used_at', null)
            ->set([
                'used_at' => date('Y-m-d H:i:s'),
            ])
            ->update();
    }

    /**
     * Find an active token.
     */
    public function findValidToken(string $tokenHash): ?array
    {
        return $this
            ->where('token_hash', $tokenHash)
            ->where('used_at', null)
            ->where('expires_at >', date('Y-m-d H:i:s'))
            ->first();
    }
}