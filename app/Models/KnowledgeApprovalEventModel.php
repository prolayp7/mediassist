<?php

namespace App\Models;

use CodeIgniter\Model;
use RuntimeException;

class KnowledgeApprovalEventModel extends Model
{
    protected $table = 'knowledge_approval_events';
    protected $primaryKey = 'id';
    protected $useAutoIncrement = true;
    protected $returnType = 'array';
    protected $protectFields = true;
    protected $allowedFields = [
        'stable_id',
        'document_id',
        'document_version_id',
        'content_sha256',
        'generation_id',
        'decision',
        'actor_user_id',
        'reason',
        'audit_event_id',
        'promotion_operation_id',
        'decided_at',
        'created_at',
    ];
    protected $useTimestamps = false;

    public function update($id = null, $row = null): bool
    {
        throw new RuntimeException(
            'Knowledge approval events are append-only.'
        );
    }

    public function delete($id = null, bool $purge = false)
    {
        throw new RuntimeException(
            'Knowledge approval events cannot be deleted.'
        );
    }
}
