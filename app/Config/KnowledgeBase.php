<?php

namespace Config;

use CodeIgniter\Config\BaseConfig;

class KnowledgeBase extends BaseConfig
{
    public int $maxUploadSizeBytes = 20971520;

    public array $allowedExtensions = [
        'pdf',
        'docx',
        'txt',
        'md',
    ];

    public string $quarantineDirectory = 'uploads/knowledge-base/quarantine';
    public string $originalsDirectory = 'uploads/knowledge-base/originals';
    public string $temporaryDirectory = 'uploads/knowledge-base/temporary';

    public array $permittedMimeTypes = [
        'pdf' => [
            'application/pdf',
        ],
        'docx' => [
            'application/vnd.openxmlformats-officedocument.wordprocessingml.document',
            'application/zip',
        ],
        'txt' => [
            'text/plain',
        ],
        'md' => [
            'text/plain',
            'text/markdown',
            'application/octet-stream',
        ],
    ];

    public array $allowedTextEncodings = [
        'UTF-8',
        'UTF-16LE',
        'UTF-16BE',
        'UTF-32LE',
        'UTF-32BE',
    ];

    public int $docxArchiveEntryCountLimit = 10000;
    public int $docxExpandedSizeLimitBytes = 104857600;
    public float $docxCompressionRatioLimit = 100.0;
    public int $minimumCleanupAgeSeconds = 86400;

    public function __construct()
    {
        parent::__construct();

        $maxUploadSize = env('KNOWLEDGE_BASE_MAX_UPLOAD_SIZE_BYTES');
        if (is_numeric($maxUploadSize) && (int) $maxUploadSize > 0) {
            $this->maxUploadSizeBytes = (int) $maxUploadSize;
        }

        $quarantineDirectory = env('KNOWLEDGE_BASE_QUARANTINE_DIRECTORY');
        if (is_string($quarantineDirectory) && trim($quarantineDirectory) !== '') {
            $this->quarantineDirectory = trim($quarantineDirectory);
        }

        $originalsDirectory = env('KNOWLEDGE_BASE_ORIGINALS_DIRECTORY');
        if (is_string($originalsDirectory) && trim($originalsDirectory) !== '') {
            $this->originalsDirectory = trim($originalsDirectory);
        }

        $temporaryDirectory = env('KNOWLEDGE_BASE_TEMPORARY_DIRECTORY');
        if (is_string($temporaryDirectory) && trim($temporaryDirectory) !== '') {
            $this->temporaryDirectory = trim($temporaryDirectory);
        }

        $minimumCleanupAge = env('KNOWLEDGE_BASE_MINIMUM_CLEANUP_AGE_SECONDS');
        if (is_numeric($minimumCleanupAge) && (int) $minimumCleanupAge >= 0) {
            $this->minimumCleanupAgeSeconds = (int) $minimumCleanupAge;
        }

        $docxEntryLimit = env('KNOWLEDGE_BASE_DOCX_ENTRY_COUNT_LIMIT');
        if (is_numeric($docxEntryLimit) && (int) $docxEntryLimit > 0) {
            $this->docxArchiveEntryCountLimit = (int) $docxEntryLimit;
        }

        $docxExpandedLimit = env('KNOWLEDGE_BASE_DOCX_EXPANDED_SIZE_LIMIT_BYTES');
        if (is_numeric($docxExpandedLimit) && (int) $docxExpandedLimit > 0) {
            $this->docxExpandedSizeLimitBytes = (int) $docxExpandedLimit;
        }

        $docxRatioLimit = env('KNOWLEDGE_BASE_DOCX_COMPRESSION_RATIO_LIMIT');
        if (is_numeric($docxRatioLimit) && (float) $docxRatioLimit > 0) {
            $this->docxCompressionRatioLimit = (float) $docxRatioLimit;
        }
    }

    /**
     * PHP upload_max_filesize and post_max_size must be configured at least
     * as large as maxUploadSizeBytes. post_max_size must remain greater than
     * upload_max_filesize so multipart request overhead is accommodated.
     *
     * This application configuration does not modify system PHP or web-server
     * upload limits.
     */
}
