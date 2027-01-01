<?php

namespace App\Database\Seeds;

use CodeIgniter\Database\Seeder;
use RuntimeException;
use Throwable;

class DoctorSeeder extends Seeder
{
    private const DOCTOR_COUNT = 300;

    public function run()
    {
        $db = $this->db;
        $doctorRole = $db->table('roles')
            ->where('slug', 'doctor')
            ->get()
            ->getRowArray();

        if ($doctorRole === null) {
            throw new RuntimeException(
                'Doctor role not found. Run RoleSeeder first.'
            );
        }

        if (! $db->transBegin()) {
            throw new RuntimeException('Unable to start doctor seed transaction.');
        }

        try {
            $specializationIds = $this->ensureSpecializations();
            $firstNames = [
                'Aarav', 'Aditi', 'Ananya', 'Arjun', 'Diya',
                'Ishaan', 'Kavya', 'Meera', 'Neha', 'Rohan',
                'Saanvi', 'Vikram', 'Priya', 'Rahul', 'Nisha',
                'Kabir', 'Siddharth', 'Ira', 'Dev', 'Maya',
            ];
            $lastNames = [
                'Sharma', 'Patel', 'Verma', 'Iyer', 'Rao',
                'Singh', 'Gupta', 'Mehta', 'Nair', 'Shah',
                'Das', 'Kulkarni', 'Joshi', 'Reddy', 'Chatterjee',
                'Menon', 'Bhat', 'Kapoor', 'Bose', 'Malhotra',
            ];
            $qualifications = [
                'MBBS, MD',
                'MBBS, MS',
                'MBBS, DNB',
                'MBBS, MD, DM',
                'MBBS, MS, MCh',
            ];
            $verificationStatuses = [
                'verified', 'verified', 'verified', 'verified', 'verified',
                'verified', 'verified', 'pending', 'pending', 'rejected',
            ];
            $now = date('Y-m-d H:i:s');

            for ($number = 1; $number <= self::DOCTOR_COUNT; $number++) {
                $email = sprintf('doctor.seed.%03d@example.test', $number);
                $nameIndex = $number - 1;
                $name = $firstNames[$nameIndex % count($firstNames)]
                    . ' '
                    . $lastNames[intdiv($nameIndex, count($firstNames))];

                $userId = $this->ensureUser($email, $name, $number, $now);
                $this->ensureDoctorRole($userId, (int) $doctorRole['id'], $now);

                $profile = $db->table('doctor_profiles')
                    ->select('id')
                    ->where('user_id', $userId)
                    ->get()
                    ->getRowArray();

                if ($profile === null) {
                    $profileData = [
                        'user_id'             => $userId,
                        'registration_number' => sprintf('SEED-DOCTOR-%04d', $number),
                        'qualification'       => $qualifications[$nameIndex % count($qualifications)],
                        'experience_years'    => ($number * 7) % 41,
                        'consultation_fee'    => number_format(
                            400 + (($number * 125) % 3600),
                            2,
                            '.',
                            ''
                        ),
                        'bio'                 => 'Sample doctor profile for directory testing.',
                        'verification_status' => $verificationStatuses[$nameIndex % count($verificationStatuses)],
                        'created_at'          => $now,
                        'updated_at'          => $now,
                    ];

                    if (! $db->table('doctor_profiles')->insert($profileData)) {
                        throw new RuntimeException(
                            'Unable to create seeded doctor profile ' . $number . '.'
                        );
                    }

                    $profileId = (int) $db->insertID();
                } else {
                    $profileId = (int) $profile['id'];
                }

                $primarySpecializationIndex = $nameIndex % count($specializationIds);
                $this->ensureDoctorSpecialization(
                    $profileId,
                    $specializationIds[$primarySpecializationIndex],
                    $now
                );

                if ($number % 3 === 0) {
                    $secondSpecializationIndex =
                        ($primarySpecializationIndex + 4) % count($specializationIds);
                    $this->ensureDoctorSpecialization(
                        $profileId,
                        $specializationIds[$secondSpecializationIndex],
                        $now
                    );
                }
            }

            if (! $db->transCommit()) {
                throw new RuntimeException('Unable to commit doctor seed transaction.');
            }
        } catch (Throwable $e) {
            $db->transRollback();
            throw $e;
        }
    }

    private function ensureUser(
        string $email,
        string $name,
        int $number,
        string $now
    ): int {
        $db = $this->db;
        $existing = $db->table('users')
            ->select('id')
            ->where('email', $email)
            ->get()
            ->getRowArray();

        if ($existing !== null) {
            return (int) $existing['id'];
        }

        $passwordHash = password_hash(
            bin2hex(random_bytes(32)),
            PASSWORD_DEFAULT
        );

        if ($passwordHash === false) {
            throw new RuntimeException('Unable to hash seeded doctor password.');
        }

        $data = [
            'name'              => $name,
            'email'             => $email,
            'password_hash'     => $passwordHash,
            'phone'             => null,
            'status'            => $number % 10 === 0 ? 'inactive' : 'active',
            'email_verified_at' => $now,
            'created_at'        => $now,
            'updated_at'        => $now,
        ];

        if (! $db->table('users')->insert($data)) {
            throw new RuntimeException(
                'Unable to create seeded doctor account ' . $number . '.'
            );
        }

        return (int) $db->insertID();
    }

    private function ensureDoctorRole(
        int $userId,
        int $roleId,
        string $now
    ): void {
        $existing = $this->db->table('user_roles')
            ->where('user_id', $userId)
            ->where('role_id', $roleId)
            ->countAllResults();

        if ($existing > 0) {
            return;
        }

        if (! $this->db->table('user_roles')->insert([
            'user_id'    => $userId,
            'role_id'    => $roleId,
            'created_at' => $now,
        ])) {
            throw new RuntimeException(
                'Unable to assign doctor role to seeded account ' . $userId . '.'
            );
        }

        $updated = $this->db->table('users')
            ->where('id', $userId)
            ->set(
                'token_version',
                'COALESCE(token_version, 0) + 1',
                false
            )
            ->update();

        if ($updated === false) {
            throw new RuntimeException(
                'Unable to invalidate authorization after doctor role seeding.'
            );
        }
    }

    private function ensureSpecializations(): array
    {
        $specializations = [
            ['name' => 'Cardiology', 'slug' => 'cardiology'],
            ['name' => 'Dermatology', 'slug' => 'dermatology'],
            ['name' => 'Endocrinology', 'slug' => 'endocrinology'],
            ['name' => 'General Practice', 'slug' => 'general-practice'],
            ['name' => 'Gynecology', 'slug' => 'gynecology'],
            ['name' => 'Neurology', 'slug' => 'neurology'],
            ['name' => 'Ophthalmology', 'slug' => 'ophthalmology'],
            ['name' => 'Orthopedics', 'slug' => 'orthopedics'],
            ['name' => 'Pediatrics', 'slug' => 'pediatrics'],
            ['name' => 'Psychiatry', 'slug' => 'psychiatry'],
        ];
        $now = date('Y-m-d H:i:s');
        $ids = [];

        foreach ($specializations as $specialization) {
            $existing = $this->db->table('specializations')
                ->select('id')
                ->where('slug', $specialization['slug'])
                ->get()
                ->getRowArray();

            if ($existing !== null) {
                $ids[] = (int) $existing['id'];
                continue;
            }

            if (! $this->db->table('specializations')->insert([
                'name'        => $specialization['name'],
                'slug'        => $specialization['slug'],
                'description' => 'Sample specialization for seeded doctor profiles.',
                'status'      => 'active',
                'created_at'  => $now,
                'updated_at'  => $now,
            ])) {
                throw new RuntimeException(
                    'Unable to create specialization ' . $specialization['name'] . '.'
                );
            }

            $ids[] = (int) $this->db->insertID();
        }

        return $ids;
    }

    private function ensureDoctorSpecialization(
        int $doctorProfileId,
        int $specializationId,
        string $now
    ): void {
        $existing = $this->db->table('doctor_specializations')
            ->where('doctor_profile_id', $doctorProfileId)
            ->where('specialization_id', $specializationId)
            ->countAllResults();

        if ($existing > 0) {
            return;
        }

        if (! $this->db->table('doctor_specializations')->insert([
            'doctor_profile_id' => $doctorProfileId,
            'specialization_id' => $specializationId,
            'created_at'        => $now,
        ])) {
            throw new RuntimeException(
                'Unable to assign specialization to seeded doctor profile '
                    . $doctorProfileId . '.'
            );
        }
    }
}
