<?php

namespace App\Models;

use CodeIgniter\Model;

class KnowledgeJobReplayOperationModel extends Model
{
    protected $table = 'knowledge_job_replay_operations';
    protected $primaryKey = 'id';
    protected $useAutoIncrement = true;
    protected $returnType = 'array';
    protected $protectFields = true;
    protected $allowedFields = [
        'operation_id',
        'operation_type',
        'job_id',
        'payload_hash',
        'status',
        'completed_at',
    ];
    protected $useTimestamps = false;
}
