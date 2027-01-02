<?php

namespace App\Services\Agent\Tools;

use App\Models\AppointmentModel;
use App\Services\Agent\{AgentToolException,AgentToolInterface,ConsultationSummaryMapper};
use App\Services\Agent\AgentExecutionDeadline;
use App\Services\AppointmentService;
use Throwable;

final class GetConsultationStatusTool implements AgentToolInterface
{
    private const STATUSES = [
        AppointmentModel::STATUS_PENDING,
        AppointmentModel::STATUS_PENDING_PAYMENT,
        AppointmentModel::STATUS_CONFIRMED,
        AppointmentModel::STATUS_REJECTED,
        AppointmentModel::STATUS_CANCELLED,
        AppointmentModel::STATUS_COMPLETED,
        AppointmentModel::STATUS_NO_SHOW,
        AppointmentModel::STATUS_EXPIRED,
        AppointmentModel::STATUS_REFUNDED,
    ];

    public function __construct(
        private readonly AppointmentService $appointmentService,
        private readonly ConsultationSummaryMapper $summaryMapper = new ConsultationSummaryMapper()
    ) {
    }

    public function name(): string
    {
        return 'get_consultation_status';
    }

    public function description(): string
    {
        return 'Gets the status and scheduled details of one consultation belonging to the authenticated patient.';
    }

    public function category(): string
    {
        return 'read';
    }

    public function requiredPermission(): string
    {
        return 'appointments.view';
    }

    public function allowedRoles(): array
    {
        return ['patient'];
    }

    public function argumentSchema(): array
    {
        return [
            'type' => 'object',
            'properties' => [
                'consultation_id' => [
                    'type' => 'integer',
                    'minimum' => 1,
                ],
            ],
            'required' => ['consultation_id'],
            'additionalProperties' => false,
        ];
    }

    public function resultSchema(): array
    {
        return [
            'type' => 'object',
            'properties' => [
                'consultation' => $this->consultationSchema(),
            ],
            'required' => ['consultation'],
            'additionalProperties' => false,
        ];
    }

    public function execute(
        int $authenticatedUserId,
        array $arguments,
        AgentExecutionDeadline $deadline,
        ?string $conversationId = null
    ): array
    {
        try {
            $appointment = $this->appointmentService->getAppointmentById(
                $arguments['consultation_id'],
                $authenticatedUserId,
                $deadline
            );
        } catch (AgentToolException $exception) {
            throw $exception;
        } catch (Throwable) {
            throw new AgentToolException(AgentToolException::TOOL_FAILURE);
        }

        return [
            'consultation' => $this->summaryMapper->map($appointment),
        ];
    }

    private function consultationSchema(): array
    {
        return [
            'type' => 'object',
            'properties' => [
                'id' => ['type' => 'integer', 'minimum' => 1],
                'scheduled_start_at' => ['type' => 'string', 'minLength' => 1],
                'scheduled_end_at' => ['type' => 'string', 'minLength' => 1],
                'status' => ['type' => 'string', 'enum' => self::STATUSES],
                'consultation_mode' => ['type' => 'string', 'minLength' => 1],
                'doctor_name' => ['type' => 'string', 'minLength' => 1],
            ],
            'required' => [
                'id',
                'scheduled_start_at',
                'scheduled_end_at',
                'status',
                'consultation_mode',
                'doctor_name',
            ],
            'additionalProperties' => false,
        ];
    }
}
