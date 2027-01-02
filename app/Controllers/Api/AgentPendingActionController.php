<?php

namespace App\Controllers\Api;

use App\Controllers\BaseController;
use App\Exceptions\AuthorizationException;
use App\Services\Agent\AgentPendingActionService;
use App\Services\Agent\AgentRequestSecurityService;
use App\Services\Agent\AgentToolException;
use CodeIgniter\HTTP\ResponseInterface;
use Throwable;

class AgentPendingActionController extends BaseController
{
    public function __construct(
        private readonly ?AgentPendingActionService $service = null,
        private readonly ?AgentRequestSecurityService $security = null
    ) {
    }

    public function index(): ResponseInterface
    {
        try {
            $userId = $this->security()->requirePermission(
                $this->request,
                'agent.text.use'
            );
            return $this->response->setJSON([
                'success' => true,
                'message' => 'Pending actions retrieved.',
                'data' => $this->service()->listForUser($userId),
            ]);
        } catch (AuthorizationException) {
            return $this->error(
                'You do not have permission to use the assistant.',
                403,
                'authorization_denied'
            );
        } catch (Throwable) {
            return $this->error(
                'Unable to retrieve pending actions safely.',
                500,
                'pending_action_failed'
            );
        }
    }

    public function show(int $actionId): ResponseInterface
    {
        try {
            $userId = $this->security()->requirePermission(
                $this->request,
                'agent.text.use'
            );
            $action = $this->service()->getForUser($userId, $actionId);
            if ($action === null) {
                return $this->error(
                    'Pending action not found.',
                    404,
                    'pending_action_not_found'
                );
            }
            return $this->response->setJSON([
                'success' => true,
                'message' => 'Pending action retrieved.',
                'data' => $action,
            ]);
        } catch (AuthorizationException) {
            return $this->error(
                'You do not have permission to use the assistant.',
                403,
                'authorization_denied'
            );
        } catch (Throwable) {
            return $this->error(
                'Unable to retrieve the pending action safely.',
                500,
                'pending_action_failed'
            );
        }
    }

    public function approve(int $actionId): ResponseInterface
    {
        try {
            $userId = $this->security()->requirePermission(
                $this->request,
                'agent.text.use'
            );
            $action = $this->service()->approve($userId, $actionId);
            return $this->response->setJSON([
                'success' => ($action['status'] ?? null) === 'COMPLETED',
                'message' => ($action['status'] ?? null) === 'COMPLETED'
                    ? 'Pending action completed.'
                    : 'Pending action status returned.',
                'data' => $action,
            ]);
        } catch (AgentToolException $exception) {
            $status = $exception->category()
                === AgentToolException::AUTHORIZATION_DENIED
                ? 403
                : 500;
            return $this->error(
                $exception->getMessage(),
                $status,
                $exception->category()
            );
        } catch (AuthorizationException) {
            return $this->error(
                'You do not have permission to use the assistant.',
                403,
                'authorization_denied'
            );
        } catch (Throwable) {
            return $this->error(
                'Unable to process the pending action safely.',
                500,
                'pending_action_failed'
            );
        }
    }

    public function reject(int $actionId): ResponseInterface
    {
        try {
            $userId = $this->security()->requirePermission(
                $this->request,
                'agent.text.use'
            );
            $action = $this->service()->reject($userId, $actionId);
            return $this->response->setJSON([
                'success' => true,
                'message' => 'Pending action status returned.',
                'data' => $action,
            ]);
        } catch (AuthorizationException) {
            return $this->error(
                'You do not have permission to use the assistant.',
                403,
                'authorization_denied'
            );
        } catch (Throwable) {
            return $this->error(
                'Unable to reject the pending action safely.',
                500,
                'pending_action_failed'
            );
        }
    }

    private function service(): AgentPendingActionService
    {
        return $this->service
            ?? new AgentPendingActionService();
    }

    private function security(): AgentRequestSecurityService
    {
        return $this->security
            ?? new AgentRequestSecurityService();
    }

    private function error(
        string $message,
        int $status,
        string $code
    ): ResponseInterface {
        return $this->response->setStatusCode($status)->setJSON([
            'success' => false,
            'message' => $message,
            'data' => null,
            'errors' => ['code' => $code],
        ]);
    }
}
