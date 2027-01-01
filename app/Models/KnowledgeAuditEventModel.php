<?php

namespace App\Models;

use CodeIgniter\Model;
use RuntimeException;

class KnowledgeAuditEventModel extends Model
{
    protected $table = 'knowledge_audit_events';
    protected $primaryKey = 'id';
    protected $useAutoIncrement = true;
    protected $returnType = 'array';
    protected $protectFields = true;
    protected $allowedFields = [
        'event_id',
        'event_type',
        'actor_type',
        'actor_user_id',
        'document_id',
        'document_version_id',
        'job_id',
        'generation_id',
        'operation_id',
        'correlation_id',
        'previous_state',
        'new_state',
        'sequence_number',
        'fencing_version',
        'metadata',
        'outcome',
        'failure_code',
    ];
    protected $useTimestamps = false;

    public function update($id = null, $row = null): bool
    {
        throw new RuntimeException(
            'Knowledge audit events are append-only.'
        );
    }

    public function delete($id = null, bool $purge = false)
    {
        throw new RuntimeException(
            'Knowledge audit events cannot be deleted.'
        );
    }
}
