<?php

namespace App\Services\Agent\Tools;

use App\Services\Agent\AgentExecutionDeadline;
use App\Services\Agent\AgentPendingActionService;
use App\Services\Agent\AgentToolException;
use App\Services\Agent\AgentToolInterface;

final class CancelConsultationRequestTool implements AgentToolInterface
{
    public function __construct(
        private readonly AgentPendingActionService $pendingActions
    ) {
    }

    public function name(): string { return 'cancel_consultation'; }
    public function description(): string
    {
        return 'Creates a pending consultation cancellation proposal for explicit user approval. It does not cancel the consultation.';
    }
    public function category(): string { return 'pending_mutation'; }
    public function requiredPermission(): string { return 'appointments.cancel'; }
    public function allowedRoles(): array { return ['patient']; }
    public function argumentSchema(): array
    {
        return [
            'type'=>'object',
            'properties'=>[
                'consultation_id'=>['type'=>'integer','minimum'=>1],
                'reason'=>['type'=>'string','minLength'=>1,'maxLength'=>500],
            ],
            'required'=>['consultation_id'],
            'additionalProperties'=>false,
        ];
    }
    public function resultSchema(): array
    {
        return [
            'type'=>'object',
            'properties'=>[
                'id'=>['type'=>'integer','minimum'=>1],
                'action_type'=>['type'=>'string','minLength'=>1],
                'status'=>['type'=>'string','minLength'=>1],
                'conversation_id'=>['type'=>'string','minLength'=>1],
                'summary'=>['type'=>'object'],
                'expires_at'=>['type'=>'string','minLength'=>1],
            ],
            'required'=>['id','action_type','status','conversation_id','summary','expires_at'],
            'additionalProperties'=>false,
        ];
    }
    public function execute(
        int $authenticatedUserId,
        array $arguments,
        AgentExecutionDeadline $deadline,
        ?string $conversationId = null
    ): array {
        $deadline->assertActive();
        if (
            $conversationId === null
            || ! is_int($arguments['consultation_id'] ?? null)
        ) {
            throw new AgentToolException(
                AgentToolException::INVALID_ARGUMENTS
            );
        }
        $reason = $arguments['reason'] ?? null;
        $result = $this->pendingActions->createCancellationRequest(
            $authenticatedUserId,
            $conversationId,
            $arguments['consultation_id'],
            is_string($reason) ? $reason : null
        );
        $deadline->assertActive();
        return $result;
    }
}
