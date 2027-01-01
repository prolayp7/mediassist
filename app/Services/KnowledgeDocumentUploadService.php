<?php

namespace App\Services;

use App\Models\KnowledgeAuditEventModel;
use App\Models\KnowledgeDocumentModel;
use App\Models\KnowledgeDocumentVersionModel;
use App\Models\KnowledgeIngestionJobModel;
use App\Models\KnowledgeIngestionOutboxModel;
use App\Models\KnowledgeStorageOperationModel;
use CodeIgniter\Database\BaseConnection;
use CodeIgniter\HTTP\Files\UploadedFile;
use Config\Database;
use Config\KnowledgeBase;
use InvalidArgumentException;
use RuntimeException;
use Throwable;
use ZipArchive;

class KnowledgeDocumentUploadService
{
    public const ERROR_INVALID_REQUEST = 400;
    public const ERROR_FILE_TOO_LARGE = 413;
    public const ERROR_UNSUPPORTED_TYPE = 415;
    public const ERROR_INVALID_STRUCTURE = 422;
    public const ERROR_CONFLICT = 409;

    private BaseConnection $db;
    private KnowledgeBase $config;
    private PrivateKnowledgeStorageService $storageService;

    public function __construct(
        ?BaseConnection $db = null,
        ?KnowledgeBase $config = null,
        ?PrivateKnowledgeStorageService $storageService = null
    ) {
        $this->db = $db ?? Database::connect();
        $this->config = $config ?? config(KnowledgeBase::class);
        $this->storageService = $storageService
            ?? new PrivateKnowledgeStorageService($this->config);
    }

    public function upload(
        int $actorUserId,
        UploadedFile $file
    ): array {
        $this->validateRequestFile($file);
        $clientName = $this->validateClientFilename(
            $file->getClientName()
        );
        $extension = strtolower(pathinfo(
            $clientName,
            PATHINFO_EXTENSION
        ));

        $this->validateExtension($extension);
        $this->validateSize($file->getSize());
        $this->validateMimeType($extension, $file->getMimeType());
        $this->validateStructure($extension, $file->getTempName());

        $quarantine = $this->storageService->storeInQuarantine($file);
        $finalStorageKey = $this->storageService
            ->allocateFinalStorageKey($extension);
        $operationId = $this->deterministicOperationId(
            $actorUserId,
            $quarantine['sha256']
        );

        $existing = (new KnowledgeStorageOperationModel())
            ->where('operation_id', $operationId)
            ->first();

        if ($existing !== null) {
            $this->cleanupQuarantine($quarantine);

            if (
                ($existing['status'] ?? null)
                !== KnowledgeStorageOperationModel::STATUS_PROMOTED
            ) {
                throw new InvalidArgumentException(
                    'An upload operation with the same content is already in progress.',
                    self::ERROR_CONFLICT
                );
            }

            $finalKey = (string) ($existing['final_storage_key'] ?? '');
            $expectedHash = (string) ($existing['expected_sha256'] ?? '');

            if (
                $finalKey === ''
                || $expectedHash === ''
                || ! $this->storageService->verifyExistingFileHash(
                    $finalKey,
                    $expectedHash
                )
            ) {
                throw new InvalidArgumentException(
                    'The existing upload cannot be verified safely.',
                    self::ERROR_CONFLICT
                );
            }

            $existingJob = (new KnowledgeIngestionJobModel())
                ->where('document_version_id', $existing['document_version_id'])
                ->where('job_type', 'INGEST_DOCUMENT')
                ->orderBy('id', 'DESC')
                ->first();

            if ($existingJob === null) {
                throw new InvalidArgumentException(
                    'The promoted upload has not completed ingestion preparation.',
                    self::ERROR_CONFLICT
                );
            }

            return [
                'document_id' => (int) $existing['document_id'],
                'document_version_id' => (int) $existing['document_version_id'],
                'status' => 'completed',
                'ingestion_job_id' => $existingJob === null
                    ? null
                    : (int) $existingJob['id'],
                'reused_existing_operation' => true,
            ];
        }

        $documentStableId = $this->uuid();
        $versionStableId = $this->uuid();
        $documentTitle = $this->deriveDocumentTitle($clientName);
        $now = date('Y-m-d H:i:s');

        $documentId = null;
        $versionId = null;
        $operationDbId = null;

        if (! $this->db->transBegin()) {
            $this->cleanupQuarantine($quarantine);

            throw new RuntimeException(
                'Unable to begin knowledge document upload.'
            );
        }

        try {
            $documentModel = new KnowledgeDocumentModel();
            $documentInserted = $documentModel->insert([
                'stable_id' => $documentStableId,
                'title' => $documentTitle,
                'slug' => $documentStableId,
                'category' => 'knowledge-document',
                'original_filename' => $clientName,
                'access_scope' => 'general',
                'status' => 'UPLOADED',
                'created_by' => $actorUserId,
                'updated_by' => $actorUserId,
                'created_at' => $now,
                'updated_at' => $now,
            ]);

            if ($documentInserted === false) {
                throw new RuntimeException(
                    'Unable to create knowledge document.'
                );
            }

            $documentId = (int) $documentModel->getInsertID();

            $versionModel = new KnowledgeDocumentVersionModel();
            $versionInserted = $versionModel->insert([
                'stable_id' => $versionStableId,
                'document_id' => $documentId,
                'version_number' => 1,
                'sha256' => $quarantine['sha256'],
                'storage_key' => $finalStorageKey,
                'original_filename' => $clientName,
                'mime_type' => $quarantine['mime_type'],
                'file_extension' => $extension,
                'file_size' => $quarantine['file_size'],
                'status' => 'UPLOADED',
                'extraction_status' => null,
                'ocr_used' => 0,
                'page_count' => null,
                'extraction_metadata' => null,
                'is_candidate' => 1,
                'is_active' => 0,
                'created_by' => $actorUserId,
                'created_at' => $now,
            ]);

            if ($versionInserted === false) {
                throw new RuntimeException(
                    'Unable to create knowledge document version.'
                );
            }

            $versionId = (int) $versionModel->getInsertID();

            $documentModel->update($documentId, [
                'current_version_id' => $versionId,
                'updated_by' => $actorUserId,
            ]);

            $storageOperationModel = new KnowledgeStorageOperationModel();
            $storageOperationInserted = $storageOperationModel->insert([
                'operation_id' => $operationId,
                'document_id' => $documentId,
                'document_version_id' => $versionId,
                'operation_type' => KnowledgeStorageOperationModel::OPERATION_PROMOTE_ORIGINAL,
                'quarantine_storage_key' => $quarantine['storage_key'],
                'final_storage_key' => $finalStorageKey,
                'expected_sha256' => $quarantine['sha256'],
                'status' => KnowledgeStorageOperationModel::STATUS_PENDING_PROMOTION,
                'attempt_count' => 0,
                'max_attempts' => 5,
                'fencing_version' => 1,
                'created_at' => $now,
                'updated_at' => $now,
            ]);

            if ($storageOperationInserted === false) {
                throw new RuntimeException(
                    'Unable to create knowledge storage operation.'
                );
            }

            $operationDbId = (int) $storageOperationModel->getInsertID();

            $this->insertAuditEvent([
                'event_type' => 'KNOWLEDGE_DOCUMENT_UPLOAD_ACCEPTED',
                'actor_user_id' => $actorUserId,
                'document_id' => $documentId,
                'document_version_id' => $versionId,
                'operation_id' => $operationId,
                'correlation_id' => $operationId,
                'previous_state' => null,
                'new_state' => 'UPLOADED',
                'outcome' => 'SUCCESS',
                'metadata' => [
                    'file_extension' => $extension,
                    'file_size' => $quarantine['file_size'],
                    'mime_type' => $quarantine['mime_type'],
                ],
                'created_at' => $now,
            ]);

            if ($this->db->transStatus() === false) {
                throw new RuntimeException(
                    'Knowledge document upload transaction failed.'
                );
            }

            if (! $this->db->transCommit()) {
                throw new RuntimeException(
                    'Unable to commit knowledge document upload.'
                );
            }
        } catch (Throwable $exception) {
            $this->db->transRollback();
            $this->cleanupQuarantine($quarantine);

            throw $exception;
        }

        $promotion = $this->storageService->promote(
            $quarantine['storage_key'],
            $finalStorageKey,
            $quarantine['sha256']
        );

        if (! ($promotion['success'] ?? false)) {
            $this->recordStorageFailure(
                $operationDbId,
                $operationId,
                $documentId,
                $versionId,
                $actorUserId,
                'STORAGE_PROMOTION_FAILED'
            );

            throw new RuntimeException(
                'Knowledge document promotion failed.'
            );
        }

        if (
            ! $this->storageService->verifyExistingFileHash(
                $finalStorageKey,
                $quarantine['sha256']
            )
        ) {
            $this->recordStorageFailure(
                $operationDbId,
                $operationId,
                $documentId,
                $versionId,
                $actorUserId,
                'FINAL_HASH_MISMATCH'
            );

            throw new RuntimeException(
                'Knowledge document promotion verification failed.'
            );
        }

        if (! $this->db->transBegin()) {
            throw new RuntimeException(
                'Unable to begin knowledge upload completion.'
            );
        }

        $jobId = null;

        try {
            $storageOperationModel = new KnowledgeStorageOperationModel();
            $storageOperationModel->assertTransition(
                KnowledgeStorageOperationModel::STATUS_PENDING_PROMOTION,
                KnowledgeStorageOperationModel::STATUS_PROMOTED
            );

            $storageOperationUpdated = $storageOperationModel
                ->update($operationDbId, [
                    'status' => KnowledgeStorageOperationModel::STATUS_PROMOTED,
                    'attempt_count' => 1,
                    'completed_at' => date('Y-m-d H:i:s'),
                    'last_error_code' => null,
                ]);

            if ($storageOperationUpdated === false) {
                throw new RuntimeException(
                    'Unable to mark knowledge storage operation promoted.'
                );
            }

            $documentModel = new KnowledgeDocumentModel();
            $documentModel->update($documentId, [
                'status' => 'READY_FOR_INGESTION',
                'updated_by' => $actorUserId,
            ]);

            $jobId = $this->insertIngestionJob(
                $operationId,
                $documentId,
                $versionId,
                $now
            );

            $this->insertOutboxEvent(
                $operationId,
                $documentId,
                $versionId,
                $jobId,
                $quarantine['sha256'],
                $now
            );

            $this->insertAuditEvent([
                'event_type' => 'KNOWLEDGE_DOCUMENT_UPLOAD_COMPLETED',
                'actor_user_id' => $actorUserId,
                'document_id' => $documentId,
                'document_version_id' => $versionId,
                'job_id' => $jobId,
                'operation_id' => $operationId,
                'correlation_id' => $operationId,
                'previous_state' => 'UPLOADED',
                'new_state' => 'READY_FOR_INGESTION',
                'outcome' => 'SUCCESS',
                'metadata' => [
                    'file_extension' => $extension,
                    'file_size' => $quarantine['file_size'],
                ],
                'created_at' => date('Y-m-d H:i:s'),
            ]);

            if ($this->db->transStatus() === false) {
                throw new RuntimeException(
                    'Knowledge upload completion transaction failed.'
                );
            }

            if (! $this->db->transCommit()) {
                throw new RuntimeException(
                    'Unable to commit knowledge upload completion.'
                );
            }
        } catch (Throwable $exception) {
            $this->db->transRollback();

            throw $exception;
        }

        return [
            'document_id' => $documentId,
            'document_version_id' => $versionId,
            'status' => 'completed',
            'ingestion_job_id' => $jobId,
            'reused_existing_operation' => false,
        ];
    }

    public function recordRejectedUpload(
        int $actorUserId,
        string $failureCode,
        string $fileExtension = ''
    ): void {
        $operationId = $this->uuid();

        $this->insertAuditEvent([
            'event_type' => 'KNOWLEDGE_DOCUMENT_UPLOAD_REJECTED',
            'actor_user_id' => $actorUserId,
            'document_id' => null,
            'document_version_id' => null,
            'operation_id' => $operationId,
            'correlation_id' => $operationId,
            'outcome' => 'FAILURE',
            'failure_code' => $failureCode,
            'metadata' => [
                'file_extension' => $fileExtension,
            ],
            'created_at' => date('Y-m-d H:i:s'),
        ]);
    }

    private function validateRequestFile(UploadedFile $file): void
    {
        if (! $file->isValid()) {
            throw new InvalidArgumentException(
                'Invalid upload request.',
                self::ERROR_INVALID_REQUEST
            );
        }

        if ($file->getError() === UPLOAD_ERR_NO_FILE) {
            throw new InvalidArgumentException(
                'A knowledge document file is required.',
                self::ERROR_INVALID_REQUEST
            );
        }
    }

    private function validateClientFilename(string $clientName): string
    {
        $clientName = trim($clientName);

        if (
            $clientName === ''
            || strlen($clientName) > 255
            || str_contains($clientName, "\0")
            || preg_match('/[\x00-\x1F\x7F]/', $clientName) === 1
            || str_contains($clientName, '/')
            || str_contains($clientName, '\\')
            || in_array($clientName, ['.', '..'], true)
        ) {
            throw new InvalidArgumentException(
                'Invalid knowledge document filename.',
                self::ERROR_INVALID_REQUEST
            );
        }

        return $clientName;
    }

    private function validateExtension(string $extension): void
    {
        if (! in_array($extension, $this->config->allowedExtensions, true)) {
            throw new InvalidArgumentException(
                'Unsupported knowledge document format.',
                self::ERROR_UNSUPPORTED_TYPE
            );
        }
    }

    private function validateSize($size): void
    {
        if (! is_int($size) || $size <= 0) {
            throw new InvalidArgumentException(
                'The knowledge document is empty.',
                self::ERROR_INVALID_STRUCTURE
            );
        }

        if ($size > $this->config->maxUploadSizeBytes) {
            throw new InvalidArgumentException(
                'Knowledge document exceeds the configured size limit.',
                self::ERROR_FILE_TOO_LARGE
            );
        }
    }

    private function validateMimeType(
        string $extension,
        string $mimeType
    ): void {
        $mimeType = strtolower(trim($mimeType));
        $allowed = $this->config->permittedMimeTypes[$extension] ?? [];

        if (! in_array($mimeType, $allowed, true)) {
            throw new InvalidArgumentException(
                'Unsupported knowledge document MIME type.',
                self::ERROR_UNSUPPORTED_TYPE
            );
        }
    }

    private function validateStructure(
        string $extension,
        string $temporaryPath
    ): void {
        if (! is_file($temporaryPath) || is_link($temporaryPath)) {
            throw new InvalidArgumentException(
                'Knowledge document is unavailable.',
                self::ERROR_INVALID_STRUCTURE
            );
        }

        match ($extension) {
            'pdf' => $this->validatePdfStructure($temporaryPath),
            'docx' => $this->validateDocxStructure($temporaryPath),
            'txt', 'md' => $this->validateTextStructure($temporaryPath),
            default => throw new InvalidArgumentException(
                'Unsupported knowledge document format.',
                self::ERROR_UNSUPPORTED_TYPE
            ),
        };
    }

    private function validatePdfStructure(string $temporaryPath): void
    {
        $handle = fopen($temporaryPath, 'rb');
        if ($handle === false) {
            throw new InvalidArgumentException(
                'Unable to validate PDF structure.',
                self::ERROR_INVALID_STRUCTURE
            );
        }

        $header = fread($handle, 1024);
        fseek($handle, -min(4096, filesize($temporaryPath) ?: 0), SEEK_END);
        $tail = stream_get_contents($handle);
        fclose($handle);

        $valid = is_string($header)
            && str_starts_with($header, '%PDF-')
            && is_string($tail)
            && str_contains($tail, '%%EOF')
            && (
                str_contains($tail, 'startxref')
                || str_contains($tail, '/XRef')
            )
            && (
                str_contains($header, '/Catalog')
                || str_contains($tail, '/Catalog')
            );

        if (! $valid) {
            throw new InvalidArgumentException(
                'Invalid PDF structure.',
                self::ERROR_INVALID_STRUCTURE
            );
        }
    }

    private function validateDocxStructure(string $temporaryPath): void
    {
        $zip = new ZipArchive();
        $opened = $zip->open(
            $temporaryPath,
            ZipArchive::CHECKCONS
        );

        if ($opened !== true) {
            throw new InvalidArgumentException(
                'Invalid DOCX archive.',
                self::ERROR_INVALID_STRUCTURE
            );
        }

        try {
            $entryCount = $zip->numFiles;
            if ($entryCount > $this->config->docxArchiveEntryCountLimit) {
                throw new InvalidArgumentException(
                    'DOCX archive entry limit exceeded.',
                    self::ERROR_INVALID_STRUCTURE
                );
            }

            $expandedSize = 0;
            $seenEntries = [];
            $requiredEntries = [
                '[Content_Types].xml',
                'word/document.xml',
            ];

            for ($index = 0; $index < $entryCount; $index++) {
                $entryName = $zip->getNameIndex($index);
                if (! is_string($entryName)) {
                    throw new InvalidArgumentException(
                        'Invalid DOCX archive entry.',
                        self::ERROR_INVALID_STRUCTURE
                    );
                }

                $normalizedName = str_replace('\\', '/', $entryName);
                if (
                    $normalizedName === ''
                    || str_starts_with($normalizedName, '/')
                    || str_contains($normalizedName, "\0")
                    || preg_match('#(^|/)\.\.(?:/|$)#', $normalizedName) === 1
                ) {
                    throw new InvalidArgumentException(
                        'Unsafe DOCX archive entry.',
                        self::ERROR_INVALID_STRUCTURE
                    );
                }

                $lowerName = strtolower($normalizedName);
                if (isset($seenEntries[$lowerName])) {
                    throw new InvalidArgumentException(
                        'Duplicate DOCX archive entry.',
                        self::ERROR_INVALID_STRUCTURE
                    );
                }
                $seenEntries[$lowerName] = true;

                $stat = $zip->statIndex($index);
                if (! is_array($stat)) {
                    throw new InvalidArgumentException(
                        'Invalid DOCX archive metadata.',
                        self::ERROR_INVALID_STRUCTURE
                    );
                }

                $uncompressedSize = (int) ($stat['size'] ?? 0);
                $compressedSize = (int) ($stat['comp_size'] ?? 0);
                $expandedSize += $uncompressedSize;

                if ($expandedSize > $this->config->docxExpandedSizeLimitBytes) {
                    throw new InvalidArgumentException(
                        'DOCX expanded size limit exceeded.',
                        self::ERROR_INVALID_STRUCTURE
                    );
                }

                if (
                    $compressedSize > 0
                    && $uncompressedSize
                        > $compressedSize * $this->config->docxCompressionRatioLimit
                ) {
                    throw new InvalidArgumentException(
                        'DOCX compression ratio limit exceeded.',
                        self::ERROR_INVALID_STRUCTURE
                    );
                }

                $externalAttributes = (int) ($stat['external_attributes'] ?? 0);
                $fileType = ($externalAttributes >> 16) & 0170000;
                if ($fileType === 0120000) {
                    throw new InvalidArgumentException(
                        'DOCX symbolic-link entries are not allowed.',
                        self::ERROR_INVALID_STRUCTURE
                    );
                }
            }

            foreach ($requiredEntries as $requiredEntry) {
                if (! isset($seenEntries[strtolower($requiredEntry)])) {
                    throw new InvalidArgumentException(
                        'DOCX archive is missing required package members.',
                        self::ERROR_INVALID_STRUCTURE
                    );
                }

                $content = $zip->getFromName($requiredEntry);
                if (! is_string($content) || $content === '') {
                    throw new InvalidArgumentException(
                        'DOCX archive package member is invalid.',
                        self::ERROR_INVALID_STRUCTURE
                    );
                }
            }

            $contentTypes = $zip->getFromName('[Content_Types].xml');
            $documentXml = $zip->getFromName('word/document.xml');

            if (
                ! is_string($contentTypes)
                || ! str_contains($contentTypes, 'application/vnd.openxmlformats-officedocument.wordprocessingml.document.main+xml')
                || ! is_string($documentXml)
                || ! str_contains($documentXml, '<w:document')
            ) {
                throw new InvalidArgumentException(
                    'Invalid DOCX package content.',
                    self::ERROR_INVALID_STRUCTURE
                );
            }
        } finally {
            $zip->close();
        }
    }

    private function validateTextStructure(string $temporaryPath): void
    {
        $content = file_get_contents($temporaryPath);

        if ($content === false || $content === '') {
            throw new InvalidArgumentException(
                'The knowledge document is empty or unreadable.',
                self::ERROR_INVALID_STRUCTURE
            );
        }

        $hasUtf8Bom = str_starts_with($content, "\xEF\xBB\xBF");
        $hasUtf16Bom = str_starts_with($content, "\xFF\xFE")
            || str_starts_with($content, "\xFE\xFF");
        $hasUtf32Bom = str_starts_with($content, "\xFF\xFE\x00\x00")
            || str_starts_with($content, "\x00\x00\xFE\xFF");

        $validEncoding = $hasUtf8Bom
            ? mb_check_encoding(substr($content, 3), 'UTF-8')
            : (
                $hasUtf32Bom
                    ? mb_check_encoding($content, 'UTF-32')
                    : (
                        $hasUtf16Bom
                            ? mb_check_encoding($content, 'UTF-16')
                            : mb_check_encoding($content, 'UTF-8')
                    )
            );

        $decodedContent = $hasUtf32Bom
            ? mb_convert_encoding($content, 'UTF-8', 'UTF-32')
            : (
                $hasUtf16Bom
                    ? mb_convert_encoding($content, 'UTF-8', 'UTF-16')
                    : ($hasUtf8Bom
                        ? substr($content, 3)
                        : $content)
            );

        if (
            ! $validEncoding
            || preg_match('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/', $decodedContent) === 1
        ) {
            throw new InvalidArgumentException(
                'Invalid text document encoding or content.',
                self::ERROR_INVALID_STRUCTURE
            );
        }
    }

    private function insertIngestionJob(
        string $operationId,
        int $documentId,
        int $documentVersionId,
        string $now
    ): int {
        $model = new KnowledgeIngestionJobModel();
        $inserted = $model->insert([
            'stable_id' => $this->uuid(),
            'document_id' => $documentId,
            'document_version_id' => $documentVersionId,
            'target_generation_id' => null,
            'operation_id' => $operationId,
            'job_type' => 'INGEST_DOCUMENT',
            'status' => 'QUEUED',
            'attempt_count' => 0,
            'max_attempts' => 5,
            'available_at' => $now,
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        if ($inserted === false) {
            throw new RuntimeException(
                'Unable to create knowledge ingestion job.'
            );
        }

        return (int) $model->getInsertID();
    }

    private function insertOutboxEvent(
        string $operationId,
        int $documentId,
        int $documentVersionId,
        int $jobId,
        string $sha256,
        string $now
    ): void {
        $payload = json_encode([
            'operation_id' => $operationId,
            'job_id' => $jobId,
            'document_id' => $documentId,
            'document_version_id' => $documentVersionId,
        ], JSON_UNESCAPED_SLASHES);

        if (! is_string($payload)) {
            throw new RuntimeException(
                'Unable to create knowledge ingestion event.'
            );
        }

        $model = new KnowledgeIngestionOutboxModel();
        $inserted = $model->insert([
            'event_id' => $this->uuid(),
            'event_type' => 'INGESTION_REQUESTED',
            'document_id' => $documentId,
            'document_version_id' => $documentVersionId,
            'job_id' => $jobId,
            'payload_hash' => hash('sha256', $payload),
            'payload' => $payload,
            'delivery_status' => 'PENDING',
            'attempt_count' => 0,
            'available_at' => $now,
            'created_at' => $now,
        ]);

        if ($inserted === false) {
            throw new RuntimeException(
                'Unable to create knowledge ingestion outbox event.'
            );
        }
    }

    private function insertAuditEvent(array $event): void
    {
        $model = new KnowledgeAuditEventModel();
        $inserted = $model->insert([
            'event_id' => $this->uuid(),
            'event_type' => $event['event_type'],
            'actor_type' => 'USER',
            'actor_user_id' => $event['actor_user_id'] ?? null,
            'document_id' => $event['document_id'] ?? null,
            'document_version_id' => $event['document_version_id'] ?? null,
            'job_id' => $event['job_id'] ?? null,
            'generation_id' => null,
            'operation_id' => $event['operation_id'] ?? null,
            'correlation_id' => $event['correlation_id'] ?? null,
            'previous_state' => $event['previous_state'] ?? null,
            'new_state' => $event['new_state'] ?? null,
            'sequence_number' => null,
            'fencing_version' => null,
            'metadata' => json_encode($event['metadata'] ?? [], JSON_UNESCAPED_SLASHES),
            'outcome' => $event['outcome'] ?? 'SUCCESS',
            'failure_code' => $event['failure_code'] ?? null,
            'created_at' => $event['created_at'] ?? date('Y-m-d H:i:s'),
        ]);

        if ($inserted === false) {
            throw new RuntimeException(
                'Unable to create knowledge audit event.'
            );
        }
    }

    private function recordStorageFailure(
        int $operationDbId,
        string $operationId,
        int $documentId,
        int $documentVersionId,
        int $actorUserId,
        string $failureCode
    ): void {
        if (! $this->db->transBegin()) {
            return;
        }

        try {
            $model = new KnowledgeStorageOperationModel();
            $model->assertTransition(
                KnowledgeStorageOperationModel::STATUS_PENDING_PROMOTION,
                KnowledgeStorageOperationModel::STATUS_FAILED
            );
            $model->update($operationDbId, [
                'status' => KnowledgeStorageOperationModel::STATUS_FAILED,
                'attempt_count' => 1,
                'last_error_code' => $failureCode,
                'completed_at' => date('Y-m-d H:i:s'),
            ]);

            $documentModel = new KnowledgeDocumentModel();
            $documentModel->update($documentId, [
                'status' => 'STORAGE_FAILED',
                'updated_by' => $actorUserId,
            ]);

            $this->insertAuditEvent([
                'event_type' => 'KNOWLEDGE_DOCUMENT_STORAGE_PROMOTION_FAILED',
                'actor_user_id' => $actorUserId,
                'document_id' => $documentId,
                'document_version_id' => $documentVersionId,
                'operation_id' => $operationId,
                'correlation_id' => $operationId,
                'previous_state' => 'UPLOADED',
                'new_state' => 'STORAGE_FAILED',
                'outcome' => 'FAILURE',
                'failure_code' => $failureCode,
                'metadata' => [],
                'created_at' => date('Y-m-d H:i:s'),
            ]);

            if ($this->db->transStatus() !== false) {
                $this->db->transCommit();
            } else {
                $this->db->transRollback();
            }
        } catch (Throwable) {
            $this->db->transRollback();
        }
    }

    private function cleanupQuarantine(array $quarantine): void
    {
        try {
            $this->storageService->cleanupKnownOperationFiles(
                $quarantine['storage_key'],
                $this->storageService->allocateFinalStorageKey(
                    $quarantine['file_extension']
                ),
                $quarantine['sha256']
            );
        } catch (Throwable) {
            // The durable operation remains recoverable through quarantined
            // files and explicit storage-operation records.
        }
    }

    private function deriveDocumentTitle(string $clientName): string
    {
        $title = pathinfo($clientName, PATHINFO_FILENAME);
        $title = preg_replace('/[\x00-\x1F\x7F]/', '', $title);
        $title = trim((string) $title);

        return $title === '' ? 'Knowledge document' : substr($title, 0, 255);
    }

    private function deterministicOperationId(
        int $actorUserId,
        string $sha256
    ): string {
        $digest = hash(
            'sha256',
            'knowledge-upload:' . $actorUserId . ':' . $sha256
        );
        $bytes = substr($digest, 0, 32);

        return $this->formatUuid($bytes);
    }

    private function uuid(): string
    {
        $bytes = random_bytes(16);
        $bytes[6] = chr((ord($bytes[6]) & 0x0F) | 0x40);
        $bytes[8] = chr((ord($bytes[8]) & 0x3F) | 0x80);

        return $this->formatUuid(bin2hex($bytes));
    }

    private function formatUuid(string $hex): string
    {
        $hex = strtolower($hex);

        return substr($hex, 0, 8)
            . '-'
            . substr($hex, 8, 4)
            . '-'
            . substr($hex, 12, 4)
            . '-'
            . substr($hex, 16, 4)
            . '-'
            . substr($hex, 20, 12);
    }
}
