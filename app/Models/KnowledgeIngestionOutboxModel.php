<?php

namespace App\Models;

use CodeIgniter\Model;

class KnowledgeIngestionOutboxModel extends Model
{
    protected $table = 'knowledge_ingestion_outbox';
    protected $primaryKey = 'id';
    protected $useAutoIncrement = true;
    protected $returnType = 'array';
    protected $protectFields = true;
    protected $allowedFields = [
        'event_id',
        'event_type',
        'document_id',
        'document_version_id',
        'job_id',
        'payload_hash',
        'payload',
        'delivery_status',
        'attempt_count',
        'available_at',
        'last_attempt_at',
        'published_at',
        'last_error_code',
        'last_error_details',
    ];
    protected $useTimestamps = false;
}
