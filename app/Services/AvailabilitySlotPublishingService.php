<?php

namespace App\Services;

use CodeIgniter\Database\BaseConnection;
use Config\Database;
use DateTimeImmutable;
use DateTimeZone;

class AvailabilitySlotPublishingService
{
    private BaseConnection $db;
    private AvailabilitySlotService $availabilitySlotService;

    public function __construct(
        ?BaseConnection $db = null,
        ?AvailabilitySlotService $availabilitySlotService = null
    ) {
        $this->db = $db ?? Database::connect();
        $this->availabilitySlotService =
            $availabilitySlotService ?? new AvailabilitySlotService($this->db);
    }

    /**
     * Materialize the generated schedule as persistent, bookable slot rows.
     */
    public function publishAndListAvailableSlots(
        int $doctorProfileId,
        string $date
    ): array {
        $schedule = $this->availabilitySlotService
            ->getAvailableSlots($doctorProfileId, $date);
        $generatedSlots = $schedule['slots'] ?? [];

        if ($generatedSlots === []) {
            return $schedule;
        }

        $utc = new DateTimeZone('UTC');
        $candidateStarts = [];

        foreach ($generatedSlots as $slot) {
            $startAt = (new DateTimeImmutable($slot['start_at_utc']))
                ->setTimezone($utc)
                ->format('Y-m-d H:i:s');
            $endAt = (new DateTimeImmutable($slot['end_at_utc']))
                ->setTimezone($utc)
                ->format('Y-m-d H:i:s');

            $this->db->query(
                "INSERT INTO availability_slots (
                    doctor_profile_id,
                    starts_at_utc,
                    ends_at_utc,
                    timezone,
                    status,
                    hold_expires_at,
                    created_at,
                    updated_at
                ) VALUES (?, ?, ?, ?, 'available', NULL, UTC_TIMESTAMP(), UTC_TIMESTAMP())
                ON DUPLICATE KEY UPDATE id = id",
                [
                    $doctorProfileId,
                    $startAt,
                    $endAt,
                    $schedule['timezone'],
                ]
            );

            $candidateStarts[] = $startAt;
        }

        $rows = $this->db->table('availability_slots')
            ->select(['id', 'starts_at_utc'])
            ->where('doctor_profile_id', $doctorProfileId)
            ->where('status', 'available')
            ->where('hold_expires_at', null)
            ->whereIn('starts_at_utc', $candidateStarts)
            ->get()
            ->getResultArray();

        $slotIdsByStart = [];
        foreach ($rows as $row) {
            $slotIdsByStart[$row['starts_at_utc']] = (int) $row['id'];
        }

        $schedule['slots'] = [];
        foreach ($generatedSlots as $slot) {
            $startAt = (new DateTimeImmutable($slot['start_at_utc']))
                ->setTimezone($utc)
                ->format('Y-m-d H:i:s');

            if (!isset($slotIdsByStart[$startAt])) {
                continue;
            }

            $schedule['slots'][] = [
                'availability_slot_id' => $slotIdsByStart[$startAt],
                ...$slot,
            ];
        }

        return $schedule;
    }
}
