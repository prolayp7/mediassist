<?php

namespace App\Controllers\Api;

use App\Controllers\BaseController;
use App\Models\UserModel;
use App\Services\Agent\{AgentRequestValidationException,AgentRequestValidator,AgentSecurityLogger,AgentToolException,AgentVoiceConversationService,ElevenLabsProvider,ElevenLabsProviderException};
use App\Services\Agent\AgentToolExecutor;
use App\Services\AuditLogService;
use Config\ElevenLabsProvider as ElevenLabsProviderConfig;
use CodeIgniter\HTTP\ResponseInterface;
use Throwable;

class AgentVoiceToolController extends BaseController
{
    public function __construct(
        private readonly ?AgentRequestValidator $requestValidator = null,
        private readonly ?AgentVoiceConversationService $conversationService = null,
        private readonly ?ElevenLabsProvider $provider = null,
        private readonly ?ElevenLabsProviderConfig $config = null,
        private readonly ?AuditLogService $auditLogService = null,
        private readonly ?AgentSecurityLogger $logger = null,
        private readonly ?AgentToolExecutor $toolExecutor = null
    ) {
    }

    public function listAvailableSlots(): ResponseInterface
    {
        return $this->executeTool(
            'list_available_slots',
            [
                'doctor_profile_id',
                'date',
                'max_results',
            ],
            [
                'doctor_profile_id' => 'integer',
                'date' => 'date',
                'max_results' => 'integer',
            ],
            ['doctor_profile_id', 'date']
        );
    }

    public function getMyConsultations(): ResponseInterface
    {
        return $this->executeTool(
            'get_my_consultations',
            ['status'],
            ['status' => 'status'],
            []
        );
    }

    public function getConsultationStatus(): ResponseInterface
    {
        return $this->executeTool(
            'get_consultation_status',
            ['consultation_id'],
            ['consultation_id' => 'integer'],
            ['consultation_id']
        );
    }

    private function executeTool(
        string $toolName,
        array $allowedArguments,
        array $argumentTypes,
        array $requiredArguments
    ): ResponseInterface {
        $config = $this->config ?? new ElevenLabsProviderConfig();
        if (
            ! $config->voiceProcessingApproved
            || ! $config->voiceToolsApproved
        ) {
            return $this->toolError(
                503,
                'tool_execution_disabled',
                'Voice tools are not enabled.'
            );
        }

        try {
            $payload = ($this->requestValidator
                ?? new AgentRequestValidator())
                ->decodeJsonObject($this->request);

            $allowedFields = array_merge(
                ['system__conversation_id'],
                $allowedArguments
            );
            $unexpected = array_diff(
                array_keys($payload),
                $allowedFields
            );
            if (
                $unexpected !== []
                || ! is_string(
                    $payload['system__conversation_id'] ?? null
                )
            ) {
                return $this->toolError(
                    422,
                    'invalid_request',
                    'The voice tool request is invalid.'
                );
            }

            $providerConversationId =
                $payload['system__conversation_id'];
            unset($payload['system__conversation_id']);

            foreach ($requiredArguments as $required) {
                if (! array_key_exists($required, $payload)) {
                    return $this->toolError(
                        422,
                        'invalid_request',
                        'Required voice tool parameters are missing.'
                    );
                }
            }

            $arguments = $this->validateArguments(
                $payload,
                $argumentTypes
            );
            if ($arguments === null) {
                return $this->toolError(
                    422,
                    'invalid_request',
                    'The voice tool parameters are invalid.'
                );
            }

            $conversationService = $this->conversationService
                ?? new AgentVoiceConversationService();
            $context = $conversationService
                ->resolveVerifiedProviderConversation(
                    $providerConversationId
                );
            if ($context === null) {
                return $this->toolError(
                    404,
                    'conversation_not_available',
                    'The voice conversation is unavailable.'
                );
            }

            $provider = $this->provider
                ?? new ElevenLabsProvider($config);
            $verification = $provider->verifyConversation(
                $providerConversationId
            );
            if ($verification['terminal'] === true) {
                $conversationService->expireTerminal(
                    $context['local_conversation_id'],
                    $context['user_id'],
                    $verification['status']
                );
                return $this->toolError(
                    409,
                    'voice_session_terminal',
                    'The voice conversation is no longer active.'
                );
            }
            if ($verification['eligible'] !== true) {
                return $this->toolError(
                    409,
                    'voice_session_not_active',
                    'The voice conversation is not active.'
                );
            }

            $user = (new UserModel())->findPublicById(
                $context['user_id']
            );
            if (
                ! is_array($user)
                || ($user['status'] ?? null) !== 'active'
            ) {
                return $this->toolError(
                    403,
                    'account_unavailable',
                    'The account is not available.'
                );
            }

            $audit = $this->auditLogService
                ?? new AuditLogService();
            try {
                $audit->record(
                    $context['user_id'],
                    'agent.voice.tool.invoked',
                    'agent_voice_conversation',
                    null,
                    metadata: [
                        'tool_name' => $toolName,
                        'outcome' => 'invoked',
                        'duration_ms' => 0,
                    ]
                );
            } catch (Throwable) {
                return $this->toolError(
                    500,
                    'audit_failure',
                    'The voice tool could not be safely recorded.'
                );
            }

            $startedAt = hrtime(true) / 1_000_000_000;
            try {
                $toolExecutor = $this->toolExecutor
                    ?? \Config\Services::agentToolExecutor();
                $responses = $toolExecutor->executeBatch(
                    $context['user_id'],
                    [[
                        'id' => 'voice-' . bin2hex(random_bytes(8)),
                        'name' => $toolName,
                        'arguments' => $arguments,
                    ]],
                    0,
                    hrtime(true) / 1_000_000_000 + 30
                );
            } catch (AgentToolException $exception) {
                $auditRecorded = $this->recordToolOutcome(
                    $context['user_id'],
                    $toolName,
                    'failed',
                    $startedAt,
                    $exception->category()
                );
                if (! $auditRecorded) {
                    return $this->toolError(
                        500,
                        'audit_failure',
                        'The voice tool operation could not be safely recorded.'
                    );
                }
                return $this->toolError(
                    match ($exception->category()) {
                        AgentToolException::TOOL_TIMEOUT =>
                            504,
                        AgentToolException::AUTHORIZATION_DENIED =>
                            403,
                        AgentToolException::INVALID_ARGUMENTS =>
                            422,
                        default => 502,
                    },
                    $this->safeToolErrorCode($exception->category()),
                    $this->safeToolErrorMessage($exception->category())
                );
            } catch (Throwable) {
                $auditRecorded = $this->recordToolOutcome(
                    $context['user_id'],
                    $toolName,
                    'failed',
                    $startedAt,
                    'tool_execution_failed'
                );
                if (! $auditRecorded) {
                    return $this->toolError(
                        500,
                        'audit_failure',
                        'The voice tool operation could not be safely recorded.'
                    );
                }
                return $this->toolError(
                    502,
                    'tool_execution_failed',
                    'The voice tool could not complete the operation.'
                );
            }

            $response = $responses[0]['response'] ?? null;
            if (! is_array($response)) {
                $this->recordToolOutcome(
                    $context['user_id'],
                    $toolName,
                    'failed',
                    $startedAt,
                    'invalid_tool_response'
                );
                return $this->toolError(
                    502,
                    'invalid_tool_response',
                    'The voice tool returned an invalid result.'
                );
            }

            $completedAuditRecorded = $this->recordToolOutcome(
                $context['user_id'],
                $toolName,
                'completed',
                $startedAt,
                null
            );
            if (! $completedAuditRecorded) {
                return $this->toolError(
                    500,
                    'audit_failure',
                    'The voice tool operation could not be safely recorded.'
                );
            }

            return $this->response->setJSON([
                'success' => true,
                'message' => 'Voice tool operation completed.',
                'data' => $response,
            ]);
        } catch (AgentRequestValidationException $exception) {
            return $this->toolError(
                $exception->errorCategory() === 'oversized_request'
                    ? 413
                    : 422,
                $exception->errorCategory(),
                $exception->getMessage()
            );
        } catch (ElevenLabsProviderException $exception) {
            ($this->logger ?? new AgentSecurityLogger())->record(
                'agent.provider.failed',
                [
                    'outcome' => 'provider_failed',
                    'error_category' => $exception->category(),
                ]
            );
            $status = match ($exception->category()) {
                ElevenLabsProviderException::PROVIDER_TIMEOUT => 504,
                ElevenLabsProviderException::INVALID_CONFIGURATION => 503,
                default => 502,
            };
            return $this->toolError(
                $status,
                'provider_verification_failed',
                'The voice conversation could not be verified.'
            );
        } catch (Throwable) {
            ($this->logger ?? new AgentSecurityLogger())->record(
                'agent.request.rejected',
                [
                    'outcome' => 'rejected',
                    'error_category' => 'invalid_request',
                ]
            );
            return $this->toolError(
                500,
                'voice_tool_failed',
                'The voice tool request failed safely.'
            );
        }
    }

    private function validateArguments(
        array $payload,
        array $types
    ): ?array {
        $result = [];
        foreach ($payload as $key => $value) {
            $type = $types[$key] ?? null;
            if ($type === null) {
                return null;
            }

            if ($type === 'integer') {
                if (
                    ! is_int($value)
                    || $value < 1
                    || $value > 2147483647
                ) {
                    return null;
                }
                $result[$key] = $value;
                continue;
            }

            if ($type === 'date') {
                if (
                    ! is_string($value)
                    || preg_match(
                        '/^\d{4}-\d{2}-\d{2}$/D',
                        $value
                    ) !== 1
                ) {
                    return null;
                }
                $parsed = \DateTimeImmutable::createFromFormat(
                    '!Y-m-d',
                    $value
                );
                if (
                    $parsed === false
                    || $parsed->format('Y-m-d') !== $value
                ) {
                    return null;
                }
                $result[$key] = $value;
                continue;
            }

            if ($type === 'status') {
                if (
                    ! is_string($value)
                    || ! preg_match(
                        '/^[a-z_]{1,32}$/D',
                        $value
                    )
                ) {
                    return null;
                }
                $result[$key] = $value;
                continue;
            }
        }

        if (
            array_key_exists('max_results', $result)
            && (
                $result['max_results'] < 1
                || $result['max_results'] > 20
            )
        ) {
            return null;
        }

        return $result;
    }

    private function recordToolOutcome(
        int $userId,
        string $toolName,
        string $outcome,
        float $startedAt,
        ?string $errorCategory
    ): bool {
        $durationMs = max(
            0,
            (int) ((hrtime(true) / 1_000_000_000 - $startedAt) * 1000)
        );

        $metadata = [
            'tool_name' => $toolName,
            'outcome' => $outcome,
            'duration_ms' => $durationMs,
        ];
        if ($errorCategory !== null) {
            $metadata['error_category'] = $errorCategory;
        }

        try {
            ($this->auditLogService ?? new AuditLogService())->record(
                $userId,
                'agent.voice.tool.completed',
                'agent_voice_tool',
                null,
                metadata: $metadata
            );
            return true;
        } catch (Throwable) {
            return false;
        }
    }

    private function safeToolErrorCode(string $category): string
    {
        return match ($category) {
            AgentToolException::TOOL_TIMEOUT => 'tool_timeout',
            AgentToolException::AUTHORIZATION_DENIED =>
                'authorization_denied',
            AgentToolException::INVALID_ARGUMENTS =>
                'invalid_request',
            AgentToolException::EXECUTION_LIMIT =>
                'execution_limit',
            AgentToolException::AUDIT_FAILURE =>
                'audit_failure',
            default => 'tool_execution_failed',
        };
    }

    private function safeToolErrorMessage(string $category): string
    {
        return match ($category) {
            AgentToolException::TOOL_TIMEOUT =>
                'The voice tool operation timed out.',
            AgentToolException::AUTHORIZATION_DENIED =>
                'The voice tool operation is not authorized.',
            AgentToolException::INVALID_ARGUMENTS =>
                'The voice tool parameters are invalid.',
            AgentToolException::EXECUTION_LIMIT =>
                'The voice tool execution limit was reached.',
            AgentToolException::AUDIT_FAILURE =>
                'The voice tool operation could not be safely recorded.',
            default => 'The voice tool could not complete the operation.',
        };
    }

    private function toolError(
        int $status,
        string $code,
        string $message
    ): ResponseInterface {
        return $this->response->setStatusCode($status)->setJSON([
            'success' => false,
            'message' => $message,
            'data' => null,
            'errors' => ['code' => $code],
        ]);
    }
}
