<?php

namespace App\Services\Agent\Tools;

use App\Services\Agent\AgentExecutionDeadline;
use App\Services\Agent\AgentPendingActionService;
use App\Services\Agent\AgentToolException;
use App\Services\Agent\AgentToolInterface;

final class CreateBookingRequestTool implements AgentToolInterface
{
    public function __construct(
        private readonly AgentPendingActionService $pendingActions
    ) {
    }

    public function name(): string { return 'create_booking_request'; }
    public function description(): string
    {
        return 'Creates a pending booking proposal for explicit user approval. It does not book or reserve an appointment.';
    }
    public function category(): string { return 'pending_mutation'; }
    public function requiredPermission(): string { return 'appointments.create'; }
    public function allowedRoles(): array { return ['patient']; }
    public function argumentSchema(): array
    {
        return [
            'type'=>'object',
            'properties'=>[
                'availability_slot_id'=>['type'=>'integer','minimum'=>1],
                'consultation_mode'=>['type'=>'string','enum'=>['in_person','video']],
            ],
            'required'=>['availability_slot_id','consultation_mode'],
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
            || ! is_int($arguments['availability_slot_id'] ?? null)
            || ! is_string($arguments['consultation_mode'] ?? null)
        ) {
            throw new AgentToolException(
                AgentToolException::INVALID_ARGUMENTS
            );
        }
        $result = $this->pendingActions->createBookingRequest(
            $authenticatedUserId,
            $conversationId,
            $arguments['availability_slot_id'],
            $arguments['consultation_mode']
        );
        $deadline->assertActive();
        return $result;
    }
}
