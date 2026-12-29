<?php

namespace App\Models;

use CodeIgniter\Model;

class SpecializationModel extends Model
{
    protected $table            = 'specializations';
    protected $primaryKey       = 'id';
    protected $useAutoIncrement = true;
    protected $returnType       = 'array';

    protected $protectFields = true;

    protected $allowedFields = [
        'name',
        'slug',
        'description',
        'status',
    ];

    protected $useTimestamps = true;
    protected $dateFormat    = 'datetime';
    protected $createdField  = 'created_at';
    protected $updatedField  = 'updated_at';

    /**
     * Find specialization by slug.
     */
    public function findBySlug(string $slug): ?array
    {
        return $this->where('slug', trim($slug))->first();
    }

    /**
     * Get active specializations.
     */
    public function getActiveSpecializations(): array
    {
        return $this->where('status', 'active')
            ->orderBy('name', 'ASC')
            ->findAll();
    }

    /**
     * Get all specializations with optional status filter.
     */
    public function getSpecializations(?string $status = null): array
    {
        if ($status !== null) {
            $this->where('status', $status);
        }

        return $this->orderBy('name', 'ASC')->findAll();
    }
}