<?php

namespace App\Models;

use CodeIgniter\Model;

class KnowledgeDocumentModel extends Model
{
    protected $table = 'knowledge_documents';
    protected $primaryKey = 'id';
    protected $useAutoIncrement = true;
    protected $returnType = 'array';
    protected $protectFields = true;
    protected $allowedFields = [
        'stable_id',
        'title',
        'slug',
        'category',
        'original_filename',
        'access_scope',
        'status',
        'current_version_id',
        'created_by',
        'updated_by',
        'deleted_at',
    ];
    protected $useTimestamps = true;
    protected $dateFormat = 'datetime';
    protected $createdField = 'created_at';
    protected $updatedField = 'updated_at';
    protected $useSoftDeletes = true;
    protected $deletedField = 'deleted_at';
}
