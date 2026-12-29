<?php

namespace App\Models;

use CodeIgniter\Model;

class UserModel extends Model
{
    protected $table            = 'users';
    protected $primaryKey       = 'id';
    protected $useAutoIncrement = true;
    protected $returnType       = 'array';
    protected $protectFields    = true;

    protected $allowedFields = [
        'name',
        'email',
        'password_hash',
        'token_version',
        'phone',
        'status',
        'email_verified_at',
    ];

    protected $useTimestamps = true;
    protected $dateFormat    = 'datetime';
    protected $createdField  = 'created_at';
    protected $updatedField  = 'updated_at';

    /**
     * Find user using email address.
     */
    public function findByEmail(string $email): ?array
    {
        return $this->where('email', $email)->first();
    }

    /**
     * Find active user using email address.
     */
    public function findActiveByEmail(string $email): ?array
    {
        return $this->where('email', $email)
            ->where('status', 'active')
            ->first();
    }

    /**
     * Get user details without password hash.
     */
    public function findPublicById(int $userId): ?array
    {
        return $this->select([
            'id',
            'name',
            'email',
            'phone',
            'status',
            'email_verified_at',
            'created_at',
            'token_version',
        ])->find($userId);
    }
}