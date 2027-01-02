<?php

namespace App\Models;

use CodeIgniter\Model;

class AgentPendingActionModel extends Model
{
    protected $table = 'agent_pending_actions';
    protected $primaryKey = 'id';
    protected $returnType = 'array';
    protected $protectFields = true;
    protected $allowedFields = [
        'user_id','conversation_id','action_type','target_entity_type',
        'target_entity_id','payload_json','payload_hash','status',
        'idempotency_key','expires_at','approved_at','rejected_at',
        'executed_at','completed_at','failed_at','failure_category',
        'executing_owner','execution_lease_id','lease_expires_at','version',
    ];
    protected $useTimestamps = true;
    protected $createdField = 'created_at';
    protected $updatedField = 'updated_at';
    protected $dateFormat = 'datetime';

    public const PENDING_APPROVAL = 'PENDING_APPROVAL';
    public const APPROVED = 'APPROVED';
    public const REJECTED = 'REJECTED';
    public const EXPIRED = 'EXPIRED';
    public const EXECUTING = 'EXECUTING';
    public const COMPLETED = 'COMPLETED';
    public const FAILED = 'FAILED';
    public const REQUIRES_RECONCILIATION = 'RECONCILIATION_REQUIRED';
}
