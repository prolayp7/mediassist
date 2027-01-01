<?php

namespace App\Models;

use CodeIgniter\Model;

class KnowledgeIngestionJobModel extends Model
{
    protected $table = 'knowledge_ingestion_jobs';
    protected $primaryKey = 'id';
    protected $useAutoIncrement = true;
    protected $returnType = 'array';
    protected $protectFields = true;
    protected $allowedFields = [
        'stable_id',
        'document_id',
        'document_version_id',
        'target_generation_id',
        'operation_id',
        'correlation_id',
        'organization_id',
        'contract_version',
        'expected_content_hash',
        'expected_byte_length',
        'expected_chunk_count',
        'embedding_model',
        'embedding_config_fingerprint',
        'chunker_config_fingerprint',
        'vector_config_fingerprint',
        'job_type',
        'status',
        'attempt_count',
        'max_attempts',
        'available_at',
        'started_at',
        'completed_at',
        'lease_owner',
        'lease_until',
        'fencing_token',
        'last_error_code',
        'last_error_details',
    ];
    protected $useTimestamps = true;
    protected $dateFormat = 'datetime';
    protected $createdField = 'created_at';
    protected $updatedField = 'updated_at';
}
