<?php

namespace App\Models;

use CodeIgniter\Model;

class AccessTokenRevocationModel extends Model
{
    protected $table            = 'revoked_access_tokens';
    protected $primaryKey       = 'id';
    protected $useAutoIncrement = true;
    protected $returnType       = 'array';

    protected $protectFields = true;

    protected $allowedFields = [
        'jti',
        'user_id',
        'expires_at',
        'revoked_at',
        'created_at',
    ];

    protected $useTimestamps = false;

    /**
     * Check whether an access token has been revoked.
     */
    public function isRevoked(string $jti): bool
    {
        return $this->where('jti', $jti)->countAllResults() > 0;
    }

    /**
     * Revoke an access token.
     */
    public function revoke(
        string $jti,
        int $userId,
        string $expiresAt
    ): bool {
        return (bool) $this->insert([
            'jti'        => $jti,
            'user_id'    => $userId,
            'expires_at' => $expiresAt,
            'revoked_at' => date('Y-m-d H:i:s'),
            'created_at' => date('Y-m-d H:i:s'),
        ]);
    }

}