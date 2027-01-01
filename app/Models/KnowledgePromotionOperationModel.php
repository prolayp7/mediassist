<?php

namespace App\Models;

use CodeIgniter\Model;

class KnowledgePromotionOperationModel extends Model
{
    protected $table = 'knowledge_promotion_operations';
    protected $primaryKey = 'id';
    protected $useAutoIncrement = true;
    protected $returnType = 'array';
    protected $protectFields = true;
    protected $allowedFields = [
        'stable_id',
        'scope_key',
        'source_generation_id',
        'target_generation_id',
        'operation_type',
        'status',
        'expected_active_generation_id',
        'resulting_active_generation_id',
        'promotion_sequence',
        'expected_fencing_version',
        'resulting_fencing_version',
        'initiating_actor_id',
        'immutable_audit_event_id',
        'started_at',
        'completed_at',
        'failure_code',
        'failure_details',
    ];
    protected $useTimestamps = false;
}
