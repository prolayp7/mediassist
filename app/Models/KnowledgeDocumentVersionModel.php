<?php

namespace App\Models;

use CodeIgniter\Model;
use RuntimeException;

class KnowledgeDocumentVersionModel extends Model
{
    protected $table = 'knowledge_document_versions';
    protected $primaryKey = 'id';
    protected $useAutoIncrement = true;
    protected $returnType = 'array';
    protected $protectFields = true;
    protected $allowedFields = [
        'stable_id',
        'document_id',
        'version_number',
        'sha256',
        'storage_key',
        'original_filename',
        'mime_type',
        'file_extension',
        'file_size',
        'status',
        'extraction_status',
        'ocr_used',
        'page_count',
        'extraction_metadata',
        'is_candidate',
        'is_active',
        'created_by',
    ];
    protected $useTimestamps = false;

    public function update($id = null, $row = null): bool
    {
        throw new RuntimeException(
            'Knowledge document versions are immutable.'
        );
    }

    public function delete($id = null, bool $purge = false)
    {
        throw new RuntimeException(
            'Knowledge document versions cannot be deleted directly.'
        );
    }
}
