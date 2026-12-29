<?php

namespace App\Models;

use CodeIgniter\Model;

class RefreshTokenModel extends Model
{
    protected $table            = 'refresh_tokens';
    protected $primaryKey       = 'id';
    protected $useAutoIncrement = true;
    protected $returnType       = 'array';

    protected $protectFields = true;

    protected $allowedFields = [
        'user_id',
        'token_hash',
        'family_id',
        'parent_id',
        'replaced_by_token_id',
        'expires_at',
        'revoked_at',
        'last_used_at',
        'ip_address',
        'user_agent',
        'created_at',
    ];

    protected $useTimestamps = false;

    /**
     * Find a refresh token by its SHA-256 hash.
     */
    public function findByTokenHash(string $tokenHash): ?array
    {
        return $this->where('token_hash', $tokenHash)->first();
    }

    /**
     * Find all tokens belonging to a session family.
     */
    public function findByFamilyId(string $familyId): array
    {
        return $this->where('family_id', $familyId)->findAll();
    }

    /**
     * Find a refresh token belonging to a specific user.
     */
    public function findByTokenHashAndUserId(
        string $tokenHash,
        int $userId
    ): ?array {
        return $this
            ->where('token_hash', $tokenHash)
            ->where('user_id', $userId)
            ->first();
    }

    /**
     * Revoke all active tokens belonging to a family.
     */
    public function revokeFamily(string $familyId): bool
    {
        return $this->where('family_id', $familyId)
            ->where('revoked_at', null)
            ->set([
                'revoked_at' => date('Y-m-d H:i:s'),
            ])
            ->update();
    }

    /**
     * Revoke all active refresh-token sessions for a user.
     */
    public function revokeAllForUser(int $userId): bool
    {
        return $this->where('user_id', $userId)
            ->where('revoked_at', null)
            ->set([
                'revoked_at' => date('Y-m-d H:i:s'),
            ])
            ->update();
    }
}