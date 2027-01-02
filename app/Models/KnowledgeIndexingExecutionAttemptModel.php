<?php

namespace App\Models;

use CodeIgniter\Model;

class KnowledgeIndexingExecutionAttemptModel extends Model
{
    protected $table = 'knowledge_indexing_execution_attempts';
    protected $primaryKey = 'id';
    protected $useAutoIncrement = true;
    protected $returnType = 'array';
    protected $protectFields = true;
    protected $allowedFields = [
        'execution_attempt_uuid',
        'outbox_id',
        'job_id',
        'active_job_id',
        'correlation_id',
        'claim_owner',
        'fencing_token',
        'claim_attempt',
        'execution_state',
        'failure_classification',
        'credentials_issued_at',
        'created_at',
        'updated_at',
        'started_at',
        'heartbeat_at',
        'last_progress_sequence',
        'terminal_at',
    ];
    protected $useTimestamps = false;
}
