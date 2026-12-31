<?php

namespace App\Database\Seeds;

use CodeIgniter\CLI\CLI;
use CodeIgniter\Database\Seeder;
use RuntimeException;
use Throwable;

class FutureDoctorAvailabilitySeeder extends Seeder
{
    private const EFFECTIVE_FROM = '2027-01-01';
    private const EFFECTIVE_UNTIL = '2026-12-31';
    private const TIMEZONE = 'Asia/Kolkata';
    private const START_TIME = '09:00:00';
    private const END_TIME = '17:00:00';
    private const APPOINTMENT_DURATION_MINUTES = 30;
    private const BUFFER_MINUTES = 10;

    public function run()
    {
        $doctors = $this->db->table('doctor_profiles dp')
            ->distinct()
            ->select('dp.id')
            ->join('users u', 'u.id = dp.user_id', 'inner')
            ->join('user_roles ur', 'ur.user_id = u.id', 'inner')
            ->join('roles r', 'r.id = ur.role_id', 'inner')
            ->where('r.slug', 'doctor')
            ->where('dp.verification_status', 'verified')
            ->where('u.status', 'active')
            ->where('u.deleted_at', null)
            ->orderBy('dp.id', 'ASC')
            ->get()
            ->getResultArray();

        if ($doctors === []) {
            throw new RuntimeException(
                'No active, verified doctors were found for availability seeding.'
            );
        }

        if (! $this->db->transBegin()) {
            throw new RuntimeException(
                'Unable to start future doctor availability seed transaction.'
            );
        }

        try {
            $now = gmdate('Y-m-d H:i:s');

            foreach ($doctors as $doctor) {
                $doctorProfileId = (int) $doctor['id'];
                $this->upsertAvailabilitySettings($doctorProfileId, $now);
                $this->replaceWeeklyAvailability($doctorProfileId, $now);
                $this->assertSeededSchedule($doctorProfileId);
            }

            if (! $this->db->transStatus()) {
                throw new RuntimeException(
                    'Future doctor availability seeding failed.'
                );
            }

            if (! $this->db->transCommit()) {
                throw new RuntimeException(
                    'Unable to commit future doctor availability seed transaction.'
                );
            }
        } catch (Throwable $e) {
            $this->db->transRollback();
            throw $e;
        }

        CLI::write(
            'Future availability seeded for '
            . count($doctors)
            . ' active, verified doctors.'
        );
    }

    private function upsertAvailabilitySettings(
        int $doctorProfileId,
        string $now
    ): void {
        $settings = $this->db->table('doctor_availability_settings')
            ->where('doctor_profile_id', $doctorProfileId)
            ->get()
            ->getRowArray();

        if ($settings === null) {
            $success = $this->db->table('doctor_availability_settings')
                ->insert([
                    'doctor_profile_id' => $doctorProfileId,
                    'timezone' => self::TIMEZONE,
                    'appointment_duration_minutes' =>
                        self::APPOINTMENT_DURATION_MINUTES,
                    'buffer_minutes' => self::BUFFER_MINUTES,
                    'is_active' => 1,
                    'created_at' => $now,
                    'updated_at' => $now,
                ]);
        } else {
            $success = $this->db->table('doctor_availability_settings')
                ->where('doctor_profile_id', $doctorProfileId)
                ->update([
                    'timezone' => self::TIMEZONE,
                    'is_active' => 1,
                    'updated_at' => $now,
                ]);
        }

        if (! $success) {
            throw new RuntimeException(
                'Unable to update availability settings for doctor '
                . $doctorProfileId . '.'
            );
        }
    }

    private function replaceWeeklyAvailability(
        int $doctorProfileId,
        string $now
    ): void {
        $periods = $this->db->table('doctor_weekly_availability')
            ->where('doctor_profile_id', $doctorProfileId)
            ->orderBy('id', 'ASC')
            ->get()
            ->getResultArray();

        $keptPeriods = [];

        foreach ($periods as $period) {
            $dayOfWeek = (int) $period['day_of_week'];
            $startTime = $period['start_time'];
            $endTime = $period['end_time'];
            $effectiveFrom = $period['effective_from'];
            $isTargetPeriod = $dayOfWeek >= 1
                && $dayOfWeek <= 6
                && $startTime === self::START_TIME
                && $endTime === self::END_TIME
                && $effectiveFrom === self::EFFECTIVE_FROM;

            if ($isTargetPeriod) {
                if (isset($keptPeriods[$dayOfWeek])) {
                    $this->updateWeeklyPeriod((int) $period['id'], [
                        'is_active' => 0,
                        'updated_at' => $now,
                    ], $doctorProfileId);

                    continue;
                }

                $this->updateWeeklyPeriod((int) $period['id'], [
                    'effective_until' => null,
                    'is_active' => 1,
                    'updated_at' => $now,
                ], $doctorProfileId);
                $keptPeriods[$dayOfWeek] = true;

                continue;
            }

            if ((int) $period['is_active'] !== 1) {
                continue;
            }

            if (
                is_string($effectiveFrom)
                && $effectiveFrom >= self::EFFECTIVE_FROM
            ) {
                $this->updateWeeklyPeriod((int) $period['id'], [
                    'is_active' => 0,
                    'updated_at' => $now,
                ], $doctorProfileId);

                continue;
            }

            $effectiveUntil = $period['effective_until'];
            if (
                $effectiveUntil === null
                || $effectiveUntil >= self::EFFECTIVE_FROM
            ) {
                $this->updateWeeklyPeriod((int) $period['id'], [
                    'effective_until' => self::EFFECTIVE_UNTIL,
                    'updated_at' => $now,
                ], $doctorProfileId);
            }
        }

        for ($dayOfWeek = 1; $dayOfWeek <= 6; $dayOfWeek++) {
            if (isset($keptPeriods[$dayOfWeek])) {
                continue;
            }

            $success = $this->db->table('doctor_weekly_availability')
                ->insert([
                    'doctor_profile_id' => $doctorProfileId,
                    'day_of_week' => $dayOfWeek,
                    'start_time' => self::START_TIME,
                    'end_time' => self::END_TIME,
                    'effective_from' => self::EFFECTIVE_FROM,
                    'effective_until' => null,
                    'is_active' => 1,
                    'created_at' => $now,
                    'updated_at' => $now,
                ]);

            if (! $success) {
                throw new RuntimeException(
                    'Unable to create future weekly availability for doctor '
                    . $doctorProfileId . '.'
                );
            }
        }
    }

    private function updateWeeklyPeriod(
        int $periodId,
        array $data,
        int $doctorProfileId
    ): void {
        $success = $this->db->table('doctor_weekly_availability')
            ->where('id', $periodId)
            ->update($data);

        if (! $success) {
            throw new RuntimeException(
                'Unable to replace weekly availability for doctor '
                . $doctorProfileId . '.'
            );
        }
    }

    private function assertSeededSchedule(int $doctorProfileId): void
    {
        $settings = $this->db->table('doctor_availability_settings')
            ->select(['timezone', 'is_active'])
            ->where('doctor_profile_id', $doctorProfileId)
            ->get()
            ->getRowArray();

        if (
            $settings === null
            || $settings['timezone'] !== self::TIMEZONE
            || (int) $settings['is_active'] !== 1
        ) {
            throw new RuntimeException(
                'Availability settings verification failed for doctor '
                . $doctorProfileId . '.'
            );
        }

        $targetPeriodCount = $this->db
            ->table('doctor_weekly_availability')
            ->where('doctor_profile_id', $doctorProfileId)
            ->whereIn('day_of_week', range(1, 6))
            ->where('start_time', self::START_TIME)
            ->where('end_time', self::END_TIME)
            ->where('effective_from', self::EFFECTIVE_FROM)
            ->where('effective_until', null)
            ->where('is_active', 1)
            ->countAllResults();

        if ($targetPeriodCount !== 6) {
            throw new RuntimeException(
                'Weekly availability verification failed for doctor '
                . $doctorProfileId . '.'
            );
        }

        $legacyPeriodCount = $this->db
            ->table('doctor_weekly_availability')
            ->where('doctor_profile_id', $doctorProfileId)
            ->where('is_active', 1)
            ->groupStart()
                ->where('effective_from', null)
                ->orWhere('effective_from <', self::EFFECTIVE_FROM)
            ->groupEnd()
            ->groupStart()
                ->where('effective_until', null)
                ->orWhere('effective_until >=', self::EFFECTIVE_FROM)
            ->groupEnd()
            ->countAllResults();

        if ($legacyPeriodCount !== 0) {
            throw new RuntimeException(
                'Old weekly availability still overlaps the cutoff for doctor '
                . $doctorProfileId . '.'
            );
        }
    }
}
