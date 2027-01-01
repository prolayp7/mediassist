<?php

namespace App\Models;

use CodeIgniter\Model;

class KnowledgeActiveGenerationModel extends Model
{
    protected $table = 'knowledge_active_generations';
    protected $primaryKey = 'id';
    protected $useAutoIncrement = true;
    protected $returnType = 'array';
    protected $protectFields = true;
    protected $allowedFields = [
        'scope_key',
        'generation_id',
        'collection_id',
        'fencing_version',
        'promotion_operation_id',
        'updated_by',
        'updated_at',
    ];
    protected $useTimestamps = false;
}
