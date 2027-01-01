<?php

namespace App\Models;

use CodeIgniter\Model;

class KnowledgeIndexGenerationModel extends Model
{
    protected $table = 'knowledge_index_generations';
    protected $primaryKey = 'id';
    protected $useAutoIncrement = true;
    protected $returnType = 'array';
    protected $protectFields = true;
    protected $allowedFields = [
        'stable_id',
        'scope_key',
        'collection_id',
        'sequence_number',
        'fencing_version',
        'embedding_provider',
        'embedding_model',
        'embedding_model_version',
        'embedding_dimension',
        'chunk_config_fingerprint',
        'index_config_fingerprint',
        'lifecycle_status',
        'validation_status',
        'previous_generation_id',
        'promotion_operation_id',
        'created_by',
        'created_at',
        'completed_at',
        'activated_at',
        'deactivated_at',
        'failure_code',
        'failure_details',
    ];
    protected $useTimestamps = false;
}
