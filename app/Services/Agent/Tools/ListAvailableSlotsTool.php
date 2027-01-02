<?php

namespace App\Services\Agent\Tools;

use App\Models\DoctorProfileModel;
use App\Services\Agent\{AgentToolException,AgentToolInterface};
use App\Services\Agent\AgentExecutionDeadline;
use App\Services\AvailabilitySlotService;
use DateTimeImmutable;
use Throwable;

final class ListAvailableSlotsTool implements AgentToolInterface
{
    public function __construct(
        private readonly AvailabilitySlotService $availabilitySlotService,
        private readonly DoctorProfileModel $doctorProfileModel,
    ) {
    }

    public function name(): string
    {
        return 'list_available_slots';
    }

    public function description(): string
    {
        return 'Lists read-only availability times for a verified, active doctor on a local calendar date. This does not reserve a slot or create a booking.';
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
                'doctor_profile_id' => [
                    'type' => 'integer',
                    'minimum' => 1,
                ],
                'date' => [
                    'type' => 'string',
                    'pattern' => '^\d{4}-\d{2}-\d{2}$',
                ],
                'max_results' => [
                    'type' => 'integer',
                    'minimum' => 1,
                    'maximum' => 20,
                ],
            ],
            'required' => ['doctor_profile_id', 'date'],
            'additionalProperties' => false,
        ];
    }

    public function resultSchema(): array
    {
        return [
            'type' => 'object',
            'properties' => [
                'doctor_profile_id' => [
                    'type' => 'integer',
                    'minimum' => 1,
                ],
                'date' => ['type' => 'string', 'minLength' => 10],
                'timezone' => ['type' => 'string', 'minLength' => 1],
                'appointment_duration_minutes' => [
                    'type' => 'integer',
                    'minimum' => 5,
                    'maximum' => 240,
                ],
                'slots' => [
                    'type' => 'array',
                    'maxItems' => 20,
                    'items' => [
                        'type' => 'object',
                        'properties' => [
                            'local_start_at' => [
                                'type' => 'string',
                                'minLength' => 1,
                            ],
                            'local_end_at' => [
                                'type' => 'string',
                                'minLength' => 1,
                            ],
                            'start_at_utc' => [
                                'type' => 'string',
                                'minLength' => 1,
                            ],
                            'end_at_utc' => [
                                'type' => 'string',
                                'minLength' => 1,
                            ],
                        ],
                        'required' => [
                            'local_start_at',
                            'local_end_at',
                            'start_at_utc',
                            'end_at_utc',
                        ],
                        'additionalProperties' => false,
                    ],
                ],
                'truncated' => ['type' => 'boolean'],
            ],
            'required' => [
                'doctor_profile_id',
                'date',
                'timezone',
                'appointment_duration_minutes',
                'slots',
                'truncated',
            ],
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
        $deadline->assertActive();
        $doctorId = $arguments['doctor_profile_id'];
        $date = $arguments['date'];
        $limit = $arguments['max_results'] ?? 10;

        $parsedDate = DateTimeImmutable::createFromFormat('!Y-m-d', $date);
        if (
            $parsedDate === false
            || $parsedDate->format('Y-m-d') !== $date
        ) {
            throw new AgentToolException(AgentToolException::INVALID_ARGUMENTS);
        }

        try {
            $doctor = $this->doctorProfileModel->findPublicProfile($doctorId);
            $deadline->assertActive();
            if ($doctor === null) {
                throw new AgentToolException(AgentToolException::TOOL_FAILURE);
            }
            $availability = $this->availabilitySlotService->getAvailableSlots(
                $doctorId,
                $date,
                deadline: $deadline
            );
        } catch (AgentToolException $exception) {
            throw $exception;
        } catch (Throwable) {
            throw new AgentToolException(AgentToolException::TOOL_FAILURE);
        }

        $allSlots = $availability['slots'] ?? null;
        if (! is_array($allSlots) || ! array_is_list($allSlots)) {
            throw new AgentToolException(AgentToolException::INVALID_RESULT);
        }
        $truncated = count($allSlots) > $limit;
        $slots = array_slice($allSlots, 0, $limit);

        return [
            'doctor_profile_id' => $doctorId,
            'date' => $availability['date'] ?? $date,
            'timezone' => $availability['timezone'] ?? '',
            'appointment_duration_minutes' =>
                $availability['appointment_duration_minutes'] ?? null,
            'slots' => $slots,
            'truncated' => $truncated,
        ];
    }
}
