<?php

namespace App\Database\Seeds;

use CodeIgniter\Database\Seeder;
use RuntimeException;
use Throwable;

class PatientSeeder extends Seeder
{
    private const PATIENT_COUNT = 300;

    public function run()
    {
        $db = $this->db;
        $patientRole = $db->table('roles')
            ->where('slug', 'patient')
            ->get()
            ->getRowArray();

        if ($patientRole === null) {
            throw new RuntimeException(
                'Patient role not found. Run RoleSeeder first.'
            );
        }

        if (! $db->transBegin()) {
            throw new RuntimeException('Unable to start patient seed transaction.');
        }

        try {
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
            $genders = ['female', 'male', 'other', 'prefer_not_to_say'];
            $now = date('Y-m-d H:i:s');

            for ($number = 1; $number <= self::PATIENT_COUNT; $number++) {
                $email = sprintf('patient.seed.%03d@example.test', $number);
                $nameIndex = $number - 1;
                $name = $firstNames[$nameIndex % count($firstNames)]
                    . ' '
                    . $lastNames[intdiv($nameIndex, count($firstNames))];

                $userId = $this->ensureUser($email, $name, $number, $now);
                $this->ensurePatientRole($userId, (int) $patientRole['id'], $now);

                $profile = $db->table('patient_profiles')
                    ->select('id')
                    ->where('user_id', $userId)
                    ->get()
                    ->getRowArray();

                if ($profile !== null) {
                    continue;
                }

                $age = 18 + (($number * 11) % 63);
                $dateOfBirth = date(
                    'Y-m-d',
                    strtotime(
                        '-' . $age . ' years -'
                        . ($number % 12) . ' months -'
                        . ($number % 27) . ' days'
                    )
                );
                $profileData = [
                    'user_id'                 => $userId,
                    'date_of_birth'           => $dateOfBirth,
                    'gender'                  => $genders[$nameIndex % count($genders)],
                    'emergency_contact_name'  => null,
                    'emergency_contact_phone' => null,
                    'created_at'              => $now,
                    'updated_at'              => $now,
                ];

                if (! $db->table('patient_profiles')->insert($profileData)) {
                    throw new RuntimeException(
                        'Unable to create seeded patient profile ' . $number . '.'
                    );
                }
            }

            if (! $db->transCommit()) {
                throw new RuntimeException('Unable to commit patient seed transaction.');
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
            throw new RuntimeException('Unable to hash seeded patient password.');
        }

        if (! $db->table('users')->insert([
            'name'              => $name,
            'email'             => $email,
            'password_hash'     => $passwordHash,
            'phone'             => null,
            'status'            => $number % 10 === 0 ? 'inactive' : 'active',
            'email_verified_at' => $now,
            'created_at'        => $now,
            'updated_at'        => $now,
        ])) {
            throw new RuntimeException(
                'Unable to create seeded patient account ' . $number . '.'
            );
        }

        return (int) $db->insertID();
    }

    private function ensurePatientRole(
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
                'Unable to assign patient role to seeded account ' . $userId . '.'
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
                'Unable to invalidate authorization after patient role seeding.'
            );
        }
    }
}
