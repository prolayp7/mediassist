<?php

namespace App\Controllers\Api;

use App\Controllers\BaseController;
use App\Services\KnowledgeIndexingOperationStatusService;
use CodeIgniter\HTTP\ResponseInterface;
use InvalidArgumentException;
use Throwable;

class InternalIndexingOperationStatusController extends BaseController
{
    public function show(string $operationId): ResponseInterface
    {
        $context = $this->request->getServer(
            'DELEGATED_INTERNAL_CONTEXT'
        );
        $context = is_array($context) ? $context : [];

        try {
            $organizationId = (string) (
                $context['organization_id'] ?? ''
            );
            $tokenOperationId = (string) (
                $context['operation_id']
                ?? $this->request->getServer(
                    'DELEGATED_INTERNAL_OPERATION_ID'
                )
            );

            if ($tokenOperationId !== $operationId) {
                throw new InvalidArgumentException(
                    'Status operation mismatch.'
                );
            }

            $status = (new KnowledgeIndexingOperationStatusService())
                ->getStatus($operationId, $organizationId);

            return $this->response
                ->setStatusCode(200)
                ->setJSON([
                    'success' => true,
                    'data' => $status,
                ]);
        } catch (InvalidArgumentException) {
            return $this->response
                ->setStatusCode(403)
                ->setJSON([
                    'success' => false,
                    'message' => 'Operation status is unavailable or unauthorized.',
                ]);
        } catch (Throwable) {
            return $this->response
                ->setStatusCode(503)
                ->setJSON([
                    'success' => false,
                    'message' => 'Operation status is unavailable.',
                ]);
        }
    }
}
