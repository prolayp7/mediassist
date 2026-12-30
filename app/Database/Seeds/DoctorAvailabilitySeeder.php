<?php

namespace App\Database\Seeds;

use CodeIgniter\Database\Seeder;
use RuntimeException;
use Throwable;

class DoctorAvailabilitySeeder extends Seeder
{
    private const DOCTOR_COUNT = 160;
    private const TIMEZONE = 'Asia/Kolkata';
    private const APPOINTMENT_DURATION_MINUTES = 30;
    private const BUFFER_MINUTES = 10;

    public function run()
    {
        $doctors = $this->db->table('doctor_profiles dp')
            ->select(['dp.id', 'u.email'])
            ->join('users u', 'u.id = dp.user_id', 'inner')
            ->join('user_roles ur', 'ur.user_id = u.id', 'inner')
            ->join('roles r', 'r.id = ur.role_id', 'inner')
            ->where('r.slug', 'doctor')
            ->where('dp.verification_status', 'verified')
            ->where('u.status', 'active')
            ->where('u.deleted_at', null)
            ->like('u.email', 'doctor.seed.', 'after')
            ->like('u.email', '@example.test', 'before')
            ->orderBy('u.email', 'ASC')
            ->get()
            ->getResultArray();

        $doctors = array_values(array_filter(
            $doctors,
            static fn (array $doctor): bool =>
                preg_match(
                    '/^doctor\.seed\.\d{3}@example\.test$/D',
                    (string) $doctor['email']
                ) === 1
        ));
        $doctors = array_slice($doctors, 0, self::DOCTOR_COUNT);

        if (count($doctors) < self::DOCTOR_COUNT) {
            throw new RuntimeException(
                'At least 160 active, verified seeded doctors are required. '
                . 'Run DoctorSeeder first.'
            );
        }

        if (! $this->db->transBegin()) {
            throw new RuntimeException(
                'Unable to start doctor availability seed transaction.'
            );
        }

        try {
            $now = date('Y-m-d H:i:s');

            foreach ($doctors as $doctor) {
                $doctorProfileId = (int) $doctor['id'];
                $hasSettings = $this->db
                    ->table('doctor_availability_settings')
                    ->where('doctor_profile_id', $doctorProfileId)
                    ->countAllResults() > 0;

                if ($hasSettings) {
                    continue;
                }

                if (! $this->db->table('doctor_availability_settings')->insert([
                    'doctor_profile_id'             => $doctorProfileId,
                    'timezone'                       => self::TIMEZONE,
                    'appointment_duration_minutes'   => self::APPOINTMENT_DURATION_MINUTES,
                    'buffer_minutes'                 => self::BUFFER_MINUTES,
                    'is_active'                      => 1,
                    'created_at'                     => $now,
                    'updated_at'                     => $now,
                ])) {
                    throw new RuntimeException(
                        'Unable to create availability settings for doctor '
                        . $doctorProfileId . '.'
                    );
                }

                $this->ensureWeeklyAvailability($doctorProfileId, $now);
            }

            if (! $this->db->transCommit()) {
                throw new RuntimeException(
                    'Unable to commit doctor availability seed transaction.'
                );
            }
        } catch (Throwable $e) {
            $this->db->transRollback();
            throw $e;
        }
    }

    private function ensureWeeklyAvailability(
        int $doctorProfileId,
        string $now
    ): void {
        for ($dayOfWeek = 1; $dayOfWeek <= 6; $dayOfWeek++) {
            $startTime = '09:00:00';
            $endTime = $dayOfWeek === 6 ? '13:00:00' : '17:00:00';
            $exists = $this->db->table('doctor_weekly_availability')
                ->where('doctor_profile_id', $doctorProfileId)
                ->where('day_of_week', $dayOfWeek)
                ->where('start_time', $startTime)
                ->where('end_time', $endTime)
                ->countAllResults();

            if ($exists > 0) {
                continue;
            }

            if (! $this->db->table('doctor_weekly_availability')->insert([
                'doctor_profile_id' => $doctorProfileId,
                'day_of_week'       => $dayOfWeek,
                'start_time'        => $startTime,
                'end_time'          => $endTime,
                'effective_from'    => null,
                'effective_until'   => null,
                'is_active'         => 1,
                'created_at'        => $now,
                'updated_at'        => $now,
            ])) {
                throw new RuntimeException(
                    'Unable to create weekly availability for doctor '
                    . $doctorProfileId . '.'
                );
            }
        }
    }
}
