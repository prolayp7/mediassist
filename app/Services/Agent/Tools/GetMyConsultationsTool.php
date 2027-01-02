<?php

namespace App\Services\Agent\Tools;

use App\Models\AppointmentModel;
use App\Services\Agent\{AgentToolException,AgentToolInterface,ConsultationSummaryMapper};
use App\Services\Agent\AgentExecutionDeadline;
use App\Services\AppointmentService;
use Throwable;

final class GetMyConsultationsTool implements AgentToolInterface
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
        return 'get_my_consultations';
    }

    public function description(): string
    {
        return "Lists the authenticated patient's consultations with their doctor, scheduled times, status, and consultation mode. Does not include clinical notes or reasons for visit.";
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
                'status' => [
                    'type' => 'string',
                    'enum' => self::STATUSES,
                ],
            ],
            'required' => [],
            'additionalProperties' => false,
        ];
    }

    public function resultSchema(): array
    {
        return [
            'type' => 'object',
            'properties' => [
                'consultations' => [
                    'type' => 'array',
                    'maxItems' => 20,
                    'items' => $this->consultationSchema(),
                ],
            ],
            'required' => ['consultations'],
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
            $appointments = $this->appointmentService->getPatientAppointments(
                $authenticatedUserId,
                $arguments['status'] ?? null,
                20,
                deadline: $deadline
            );
        } catch (AgentToolException $exception) {
            throw $exception;
        } catch (Throwable) {
            throw new AgentToolException(AgentToolException::TOOL_FAILURE);
        }

        if (! array_is_list($appointments) || count($appointments) > 20) {
            throw new AgentToolException(AgentToolException::INVALID_RESULT);
        }

        $consultations = [];
        foreach ($appointments as $appointment) {
            if (! is_array($appointment)) {
                throw new AgentToolException(AgentToolException::INVALID_RESULT);
            }
            $consultations[] = $this->summaryMapper->map($appointment);
        }

        return ['consultations' => $consultations];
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
