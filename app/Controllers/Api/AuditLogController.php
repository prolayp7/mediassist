<?php

namespace App\Controllers\Api;

use App\Controllers\BaseController;
use App\Services\AuditLogService;
use InvalidArgumentException;
use Throwable;

class AuditLogController extends BaseController
{
    private AuditLogService $auditLogService;

    public function __construct(?AuditLogService $auditLogService = null)
    {
        $this->auditLogService = $auditLogService ?? new AuditLogService();
    }

    /**
     * GET /api/v1/audit-logs
     */
    public function index()
    {
        try {
            $filters = $this->request->getGet();

            $result = $this->auditLogService->listLogs($filters);

            return $this->response->setJSON([
                'success' => true,
                'message' => 'Audit logs retrieved successfully.',
                'data' => $result['items'],
                'pagination' => $result['pagination'],
            ]);
        } catch (InvalidArgumentException $exception) {
            return $this->response
                ->setStatusCode(422)
                ->setJSON([
                    'success' => false,
                    'message' => $exception->getMessage(),
                ]);
        } catch (Throwable $exception) {
            log_message('error', 'Audit log retrieval failed: {message}', [
                'message' => $exception->getMessage(),
            ]);

            return $this->response
                ->setStatusCode(500)
                ->setJSON([
                    'success' => false,
                    'message' => 'Unable to retrieve audit logs.',
                ]);
        }
    }
}