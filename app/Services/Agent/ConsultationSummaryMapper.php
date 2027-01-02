<?php

namespace App\Services\Agent;

final class ConsultationSummaryMapper
{
    public function map(array $appointment): array
    {
        $doctor = $appointment['doctor'] ?? null;
        $doctorName = is_array($doctor)
            ? ($doctor['name'] ?? null)
            : ($appointment['doctor_name'] ?? null);

        if (
            ! is_int($appointment['id'] ?? null)
            || ! is_string($appointment['scheduled_start_at'] ?? null)
            || ! is_string($appointment['scheduled_end_at'] ?? null)
            || ! is_string($appointment['status'] ?? null)
            || ! is_string($appointment['consultation_mode'] ?? null)
            || ! is_string($doctorName)
        ) {
            throw new AgentToolException(
                AgentToolException::INVALID_RESULT
            );
        }

        return [
            'id' => $appointment['id'],
            'scheduled_start_at' => $appointment['scheduled_start_at'],
            'scheduled_end_at' => $appointment['scheduled_end_at'],
            'status' => $appointment['status'],
            'consultation_mode' => $appointment['consultation_mode'],
            'doctor_name' => $doctorName,
        ];
    }
}
