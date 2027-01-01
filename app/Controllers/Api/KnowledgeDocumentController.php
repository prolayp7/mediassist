<?php

namespace App\Controllers\Api;

use App\Controllers\BaseController;
use App\Services\KnowledgeDocumentUploadService;
use CodeIgniter\HTTP\ResponseInterface;
use InvalidArgumentException;
use RuntimeException;
use Throwable;

class KnowledgeDocumentController extends BaseController
{
    private KnowledgeDocumentUploadService $uploadService;

    public function __construct(?KnowledgeDocumentUploadService $uploadService = null)
    {
        $this->uploadService = $uploadService
            ?? new KnowledgeDocumentUploadService();
    }

    public function create(): ResponseInterface
    {
        $actorUserId = (int) $this->request->getServer(
            'AUTHENTICATED_USER_ID'
        );
        $file = $this->request->getFile('file');

        if ($file === null) {
            $this->recordRejectedUpload(
                $actorUserId,
                'INVALID_REQUEST'
            );

            return $this->jsonError(
                400,
                'A knowledge document file is required.'
            );
        }

        try {
            $result = $this->uploadService->upload($actorUserId, $file);

            return $this->response
                ->setStatusCode(201)
                ->setJSON([
                    'success' => true,
                    'message' => 'Knowledge document uploaded successfully.',
                    'data' => [
                        'document_id' => $result['document_id'],
                        'document_version_id' => $result['document_version_id'],
                        'status' => $result['status'],
                        'ingestion_job_id' => $result['ingestion_job_id'],
                    ],
                ]);
        } catch (InvalidArgumentException $exception) {
            $failureCode = match ($exception->getCode()) {
                KnowledgeDocumentUploadService::ERROR_FILE_TOO_LARGE =>
                    'FILE_TOO_LARGE',
                KnowledgeDocumentUploadService::ERROR_UNSUPPORTED_TYPE =>
                    'UNSUPPORTED_FILE_TYPE',
                KnowledgeDocumentUploadService::ERROR_INVALID_STRUCTURE =>
                    'INVALID_FILE_STRUCTURE',
                KnowledgeDocumentUploadService::ERROR_CONFLICT =>
                    'UPLOAD_CONFLICT',
                default => 'INVALID_REQUEST',
            };
            $statusCode = match ($exception->getCode()) {
                KnowledgeDocumentUploadService::ERROR_FILE_TOO_LARGE => 413,
                KnowledgeDocumentUploadService::ERROR_UNSUPPORTED_TYPE => 415,
                KnowledgeDocumentUploadService::ERROR_INVALID_STRUCTURE => 422,
                KnowledgeDocumentUploadService::ERROR_CONFLICT => 409,
                default => 400,
            };

            $this->recordRejectedUpload($actorUserId, $failureCode);

            return $this->jsonError(
                $statusCode,
                $exception->getCode()
                    === KnowledgeDocumentUploadService::ERROR_CONFLICT
                    ? 'The upload is already in progress or cannot be retried safely.'
                    : 'The knowledge document upload is invalid.'
            );
        } catch (RuntimeException) {
            return $this->jsonError(
                500,
                'Unable to upload the knowledge document.'
            );
        } catch (Throwable) {
            return $this->jsonError(
                500,
                'Unable to upload the knowledge document.'
            );
        }
    }

    private function recordRejectedUpload(
        int $actorUserId,
        string $failureCode
    ): void {
        try {
            $this->uploadService->recordRejectedUpload(
                $actorUserId,
                $failureCode
            );
        } catch (Throwable) {
            // Rejection remains safe even if audit persistence is unavailable.
        }
    }

    private function jsonError(int $statusCode, string $message): ResponseInterface
    {
        return $this->response
            ->setStatusCode($statusCode)
            ->setJSON([
                'success' => false,
                'message' => $message,
            ]);
    }
}
