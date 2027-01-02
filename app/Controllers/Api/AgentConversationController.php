<?php

namespace App\Controllers\Api;

use App\Controllers\BaseController;
use App\Exceptions\AuthorizationException;
use App\Services\Agent\{AgentConversationService,AgentRequestSecurityService,AgentRequestValidationException,AgentRequestValidator,AgentOrchestrationException,AgentOrchestrator};
use CodeIgniter\HTTP\ResponseInterface;
use Throwable;

class AgentConversationController extends BaseController
{
    public function __construct(
        private readonly ?AgentRequestValidator $requestValidator = null,
        private readonly ?AgentRequestSecurityService $securityService = null,
        private readonly ?AgentConversationService $conversationService = null,
        private readonly ?AgentOrchestrator $orchestrator = null
    ) {
    }

    public function create(): ResponseInterface
    {
        try {
            $payload = ($this->requestValidator ?? new AgentRequestValidator())
                ->decodeJsonObject($this->request);
            if (
                array_diff(
                    array_keys($payload),
                    [
                        'channel',
                        'preferred_language',
                        'history_storage_opt_in',
                        'history_notice_version',
                        'summary_storage_opt_in',
                        'summary_notice_version',
                    ]
                ) !== []
            ) {
                return $this->errorResponse(
                    'Invalid request structure.',
                    422,
                    'invalid_structure'
                );
            }

            if (
                ($payload['channel'] ?? 'text') !== 'text'
                || ($payload['history_storage_opt_in'] ?? false) !== false
                || ($payload['summary_storage_opt_in'] ?? false) !== false
            ) {
                return $this->errorResponse(
                    'Invalid conversation settings.',
                    422,
                    'invalid_structure'
                );
            }

            $userId = ($this->securityService
                ?? new AgentRequestSecurityService())
                ->requirePermission($this->request, 'agent.text.use');

            if ($this->isRateLimited($userId, 'create')) {
                return $this->rateLimitResponse();
            }

            $conversation = ($this->conversationService
                ?? new AgentConversationService())
                ->create($userId);

            return $this->response->setStatusCode(201)->setJSON([
                'success' => true,
                'message' => 'Transient conversation created.',
                'data' => $conversation,
            ]);
        } catch (AuthorizationException) {
            return $this->errorResponse(
                'You do not have permission to use the assistant.',
                403,
                'authorization_denied'
            );
        } catch (AgentRequestValidationException $exception) {
            return $this->errorResponse(
                $exception->getMessage(),
                $exception->errorCategory() === 'oversized_request'
                    ? 413
                    : 422,
                $exception->errorCategory()
            );
        } catch (Throwable) {
            return $this->errorResponse(
                'Unable to create the conversation.',
                500,
                'internal_error'
            );
        }
    }

    public function sendMessage(string $conversationId): ResponseInterface
    {
        try {
            $payload = ($this->requestValidator ?? new AgentRequestValidator())
                ->decodeJsonObject($this->request);
            if (
                array_diff(array_keys($payload), ['message']) !== []
                || ! is_string($payload['message'] ?? null)
                || trim($payload['message']) === ''
            ) {
                return $this->errorResponse(
                    'Invalid request structure.',
                    422,
                    'invalid_structure'
                );
            }

            $message = trim($payload['message']);
            if (mb_strlen($message) > 4000) {
                return $this->errorResponse(
                    'Message is too long.',
                    422,
                    'oversized_message'
                );
            }

            $userId = ($this->securityService
                ?? new AgentRequestSecurityService())
                ->requirePermission($this->request, 'agent.text.use');

            $conversationService = $this->conversationService
                ?? new AgentConversationService();
            if (! $conversationService->owns($conversationId, $userId)) {
                return $this->errorResponse(
                    'Conversation not found.',
                    404,
                    'conversation_not_found'
                );
            }

            if ($this->isRateLimited($userId, 'message')) {
                return $this->rateLimitResponse();
            }

            $orchestrator = $this->orchestrator
                ?? \Config\Services::agentOrchestrator();
            $result = $orchestrator->run(
                $this->request,
                $message,
                $conversationId
            );

            return $this->response->setJSON([
                'success' => true,
                'message' => 'Message processed.',
                'data' => [
                    'conversation_id' => $conversationId,
                    'role' => 'assistant',
                    'content' => $result['message'],
                    'pending_action_ids' =>
                        $result['pending_action_ids'] ?? [],
                    'disclaimer' => config(
                        \Config\AgentGuardrails::class
                    )->disclaimer,
                ],
            ]);
        } catch (AuthorizationException) {
            return $this->errorResponse(
                'You do not have permission to use the assistant.',
                403,
                'authorization_denied'
            );
        } catch (AgentRequestValidationException $exception) {
            return $this->errorResponse(
                $exception->getMessage(),
                $exception->errorCategory() === 'oversized_request'
                    ? 413
                    : 422,
                $exception->errorCategory()
            );
        } catch (AgentOrchestrationException $exception) {
            $status = match ($exception->category()) {
                AgentOrchestrationException::PROCESSING_NOT_APPROVED =>
                    503,
                AgentOrchestrationException::TOOL_TIMEOUT,
                AgentOrchestrationException::EXECUTION_LIMIT =>
                    504,
                AgentOrchestrationException::AUTHENTICATION_REQUIRED =>
                    401,
                AgentOrchestrationException::AUTHORIZATION_DENIED =>
                    403,
                default => 502,
            };

            return $this->errorResponse(
                $exception->getMessage(),
                $status,
                $exception->category()
            );
        } catch (Throwable) {
            return $this->errorResponse(
                'Unable to complete the request safely.',
                500,
                'internal_error'
            );
        }
    }

    public function history(string $conversationId): ResponseInterface
    {
        try {
            $userId = ($this->securityService
                ?? new AgentRequestSecurityService())
                ->requirePermission($this->request, 'agent.text.use');

            $owns = ($this->conversationService
                ?? new AgentConversationService())
                ->owns($conversationId, $userId);
            if (! $owns) {
                return $this->errorResponse(
                    'Conversation not found.',
                    404,
                    'conversation_not_found'
                );
            }

            return $this->response->setJSON([
                'success' => true,
                'message' => 'No persisted history is available.',
                'data' => [
                    'conversation_id' => $conversationId,
                    'messages' => [],
                    'history_storage_status' => 'disabled',
                ],
            ]);
        } catch (AuthorizationException) {
            return $this->errorResponse(
                'You do not have permission to use the assistant.',
                403,
                'authorization_denied'
            );
        }
    }

    private function isRateLimited(int $userId, string $operation): bool
    {
        $key = 'mediassist_agent_'
            . $operation
            . '_'
            . hash('sha256', (string) $userId);
        return service('throttler')->check($key, 10, 60) === false;
    }

    private function rateLimitResponse(): ResponseInterface
    {
        return $this->response->setStatusCode(429)->setJSON([
            'success' => false,
            'message' => 'Too many assistant requests. Please try again later.',
            'data' => null,
            'errors' => [
                'category' => 'rate_limit',
            ],
        ]);
    }

    private function errorResponse(
        string $message,
        int $status,
        string $category
    ): ResponseInterface {
        return $this->response->setStatusCode($status)->setJSON([
            'success' => false,
            'message' => $message,
            'data' => null,
            'errors' => [
                'category' => $category,
            ],
        ]);
    }
}
