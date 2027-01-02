<?php

namespace App\Controllers\Api;

use App\Controllers\BaseController;
use App\Exceptions\AuthorizationException;
use App\Services\Agent\{AgentRequestSecurityService,AgentRequestValidationException,AgentRequestValidator,AgentSecurityLogger,AgentVoiceConversationService,ElevenLabsProvider,ElevenLabsProviderException};
use App\Services\AuditLogService;
use Config\ElevenLabsProvider as ElevenLabsProviderConfig;
use CodeIgniter\HTTP\ResponseInterface;
use Throwable;

class AgentVoiceController extends BaseController
{
    public function __construct(
        private readonly ?AgentRequestValidator $requestValidator = null,
        private readonly ?AgentRequestSecurityService $securityService = null,
        private readonly ?AgentVoiceConversationService $conversationService = null,
        private readonly ?ElevenLabsProvider $provider = null,
        private readonly ?ElevenLabsProviderConfig $config = null,
        private readonly ?AgentSecurityLogger $logger = null,
        private readonly ?AuditLogService $auditLogService = null
    ) {
    }

    public function start(): ResponseInterface
    {
        $localConversationId = null;

        try {
            $payload = ($this->requestValidator ?? new AgentRequestValidator())
                ->decodeJsonObject($this->request);
            if (
                array_diff(
                    array_keys($payload),
                    [
                        'preferred_language',
                        'voice_processing_notice_acknowledged',
                        'voice_processing_notice_version',
                        'history_storage_opt_in',
                    ]
                ) !== []
                || ($payload['voice_processing_notice_acknowledged'] ?? false)
                    !== true
                || ($payload['voice_processing_notice_version'] ?? null)
                    !== 'voice-processing-baseline-1'
                || ($payload['history_storage_opt_in'] ?? false) !== false
            ) {
                return $this->errorResponse(
                    'Voice processing acknowledgement is invalid.',
                    422,
                    'invalid_structure'
                );
            }

            $preferredLanguage = $payload['preferred_language'] ?? 'en';
            if (
                ! is_string($preferredLanguage)
                || preg_match('/^[a-z]{2,8}(?:-[A-Z]{2})?$/D', $preferredLanguage)
                    !== 1
            ) {
                return $this->errorResponse(
                    'Preferred language is invalid.',
                    422,
                    'invalid_structure'
                );
            }

            $userId = ($this->securityService
                ?? new AgentRequestSecurityService())
                ->requirePermission($this->request, 'agent.voice.use');

            $config = $this->config ?? new ElevenLabsProviderConfig();
            if (! $config->voiceProcessingApproved) {
                return $this->errorResponse(
                    'Voice processing is not enabled.',
                    503,
                    'processing_not_approved'
                );
            }

            if ($this->isRateLimited($userId)) {
                return $this->rateLimitResponse();
            }

            $conversationService = $this->conversationService
                ?? new AgentVoiceConversationService();
            $conversation = $conversationService->create($userId);
            $localConversationId = $conversation['conversation_id'];

            $provider = $this->provider
                ?? new ElevenLabsProvider($config);
            $session = $provider->conversationSession();
            $token = $session['token'];

            if (! $conversationService->bindIssuedProviderConversation(
                $localConversationId,
                $userId,
                $session['conversation_id']
            )) {
                $conversationService->markFailed($localConversationId);
                throw new ElevenLabsProviderException(
                    ElevenLabsProviderException::LOCAL_VALIDATION_FAILURE
                );
            }

            if (! $conversationService->markActive(
                $localConversationId,
                $userId
            )) {
                $conversationService->markFailed($localConversationId);
                throw new ElevenLabsProviderException(
                    ElevenLabsProviderException::LOCAL_VALIDATION_FAILURE
                );
            }

            try {
                ($this->auditLogService ?? new AuditLogService())->record(
                    $userId,
                    'agent.voice.session.started',
                    'agent_voice_conversation',
                    null,
                    metadata: [
                        'outcome' => 'provider_issued',
                        'channel' => 'voice',
                    ]
                );
            } catch (Throwable) {
                $conversationService->markFailed($localConversationId);
                return $this->errorResponse(
                    'The voice session could not be safely recorded.',
                    500,
                    'audit_failure'
                );
            }

            return $this->response->setStatusCode(201)->setJSON([
                'success' => true,
                'message' => 'Voice session initialized.',
                'data' => [
                    'conversation_id' => $localConversationId,
                    'conversation_token' => $token,
                    'expires_in' => $conversationService::TTL_SECONDS,
                    'connection_type' => 'webrtc',
                    'preferred_language' => $preferredLanguage,
                    'disclaimer' =>
                        'General informational voice support only. It is not a substitute for professional medical advice.',
                ],
            ]);
        } catch (AuthorizationException) {
            $this->recordProviderFailure(
                'authorization_denied'
            );
            return $this->errorResponse(
                'You do not have permission to use the voice assistant.',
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
        } catch (ElevenLabsProviderException $exception) {
            if ($localConversationId !== null) {
                ($this->conversationService
                    ?? new AgentVoiceConversationService())
                    ->markFailed($localConversationId);
            }

            $this->recordProviderFailure(
                $exception->category()
            );
            $status = match ($exception->category()) {
                ElevenLabsProviderException::INVALID_CONFIGURATION =>
                    503,
                ElevenLabsProviderException::AUTHENTICATION_FAILURE,
                ElevenLabsProviderException::PROVIDER_UNAVAILABLE,
                ElevenLabsProviderException::TRANSPORT_FAILURE =>
                    502,
                ElevenLabsProviderException::PROVIDER_TIMEOUT =>
                    504,
                default => 502,
            };

            return $this->errorResponse(
                $exception->getMessage(),
                $status,
                $exception->category()
            );
        } catch (Throwable) {
            if ($localConversationId !== null) {
                ($this->conversationService
                    ?? new AgentVoiceConversationService())
                    ->markFailed($localConversationId);
            }
            $this->recordProviderFailure('internal');
            return $this->errorResponse(
                'Unable to initialize the voice session safely.',
                500,
                'internal_error'
            );
        }
    }

    public function bind(string $conversationId): ResponseInterface
    {
        try {
            $payload = ($this->requestValidator ?? new AgentRequestValidator())
                ->decodeJsonObject($this->request);
            if (
                array_diff(
                    array_keys($payload),
                    ['provider_conversation_id']
                ) !== []
                || ! is_string(
                    $payload['provider_conversation_id'] ?? null
                )
            ) {
                return $this->errorResponse(
                    'Invalid voice conversation binding.',
                    422,
                    'invalid_structure'
                );
            }

            $providerConversationId =
                $payload['provider_conversation_id'];
            $userId = ($this->securityService
                ?? new AgentRequestSecurityService())
                ->requirePermission($this->request, 'agent.voice.use');

            $conversationService = $this->conversationService
                ?? new AgentVoiceConversationService();
            $issuedProviderId =
                $conversationService->providerConversationId(
                    $conversationId,
                    $userId
                );
            if (
                $issuedProviderId === null
                || $issuedProviderId !== $providerConversationId
            ) {
                return $this->errorResponse(
                    'Voice conversation binding is invalid.',
                    409,
                    'invalid_provider_binding'
                );
            }

            $provider = $this->provider
                ?? new ElevenLabsProvider(
                    $this->config ?? new ElevenLabsProviderConfig()
                );
            $verification = $provider->verifyConversation(
                $providerConversationId
            );
            if ($verification['terminal'] === true) {
                $conversationService->expireTerminal(
                    $conversationId,
                    $userId,
                    $verification['status']
                );
                return $this->errorResponse(
                    'Voice conversation is no longer active.',
                    409,
                    'provider_session_terminal'
                );
            }
            if ($verification['eligible'] !== true) {
                return $this->errorResponse(
                    'Voice conversation could not be verified.',
                    409,
                    'provider_verification_failed'
                );
            }

            if (! $conversationService->bindVerifiedProviderConversation(
                $conversationId,
                $userId,
                $providerConversationId
            )) {
                return $this->errorResponse(
                    'Voice conversation binding is invalid.',
                    409,
                    'invalid_provider_binding'
                );
            }

            return $this->response->setJSON([
                'success' => true,
                'message' => 'Voice conversation verified.',
                'data' => [
                    'conversation_id' => $conversationId,
                    'status' => 'verified',
                ],
            ]);
        } catch (AuthorizationException) {
            return $this->errorResponse(
                'You do not have permission to use the voice assistant.',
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
        } catch (ElevenLabsProviderException $exception) {
            $this->recordProviderFailure($exception->category());
            $status = match ($exception->category()) {
                ElevenLabsProviderException::PROVIDER_TIMEOUT => 504,
                ElevenLabsProviderException::INVALID_CONFIGURATION => 503,
                ElevenLabsProviderException::AUTHENTICATION_FAILURE => 502,
                default => 502,
            };
            return $this->errorResponse(
                $exception->getMessage(),
                $status,
                $exception->category()
            );
        } catch (Throwable) {
            $this->recordProviderFailure('internal');
            return $this->errorResponse(
                'Voice conversation verification failed safely.',
                500,
                'internal_error'
            );
        }
    }

    public function close(string $conversationId): ResponseInterface
    {
        try {
            $userId = ($this->securityService
                ?? new AgentRequestSecurityService())
                ->requirePermission($this->request, 'agent.voice.use');

            $conversationService = $this->conversationService
                ?? new AgentVoiceConversationService();
            $alreadyClosed = $conversationService->isClosed(
                $conversationId,
                $userId
            );
            $closed = $conversationService->close(
                $conversationId,
                $userId
            );
            if (! $closed) {
                return $this->errorResponse(
                    'Voice conversation not found.',
                    404,
                    'conversation_not_found'
                );
            }

            if (! $alreadyClosed) {
                try {
                ($this->auditLogService ?? new AuditLogService())->record(
                    $userId,
                    'agent.voice.session.closed',
                    'agent_voice_conversation',
                    null,
                    metadata: [
                        'outcome' => 'closed',
                        'channel' => 'voice',
                    ]
                );
                } catch (Throwable) {
                    return $this->errorResponse(
                        'The voice session could not be safely closed.',
                        500,
                        'audit_failure'
                    );
                }
            }

            return $this->response->setJSON([
                'success' => true,
                'message' => 'Voice conversation closed.',
                'data' => [
                    'conversation_id' => $conversationId,
                    'status' => 'closed',
                ],
            ]);
        } catch (AuthorizationException) {
            return $this->errorResponse(
                'You do not have permission to use the voice assistant.',
                403,
                'authorization_denied'
            );
        } catch (Throwable) {
            return $this->errorResponse(
                'Unable to close the voice conversation safely.',
                500,
                'internal_error'
            );
        }
    }

    private function isRateLimited(int $userId): bool
    {
        $key = 'mediassist_agent_voice_'
            . hash('sha256', (string) $userId);
        return service('throttler')->check($key, 5, 60) === false;
    }

    private function recordProviderFailure(string $category): void
    {
        try {
            ($this->logger ?? new AgentSecurityLogger())->record(
                'agent.provider.failed',
                [
                    'outcome' => 'provider_failed',
                    'error_category' => $category,
                ]
            );
        } catch (Throwable) {
        }
    }

    private function rateLimitResponse(): ResponseInterface
    {
        return $this->response->setStatusCode(429)->setJSON([
            'success' => false,
            'message' => 'Too many voice requests. Please try again later.',
            'data' => null,
            'errors' => ['category' => 'rate_limit'],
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
            'errors' => ['category' => $category],
        ]);
    }
}
