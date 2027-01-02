<?php

namespace App\Models;

use CodeIgniter\Model;

class AgentActionOperationModel extends Model
{
    protected $table = 'agent_action_operations';
    protected $primaryKey = 'id';
    protected $returnType = 'array';
    protected $protectFields = true;
    protected $allowedFields = [
        'pending_action_id','operation_key','provider',
        'provider_idempotency_key','request_payload_hash',
        'provider_reference','status','attempt_count','result_category',
        'started_at','completed_at',
    ];
    protected $useTimestamps = true;
    protected $createdField = 'created_at';
    protected $updatedField = 'updated_at';
    protected $dateFormat = 'datetime';
}
