<?php

namespace App\Database\Seeds;

use CodeIgniter\Database\Seeder;
use RuntimeException;

class UserSeeder extends Seeder
{
    public function run()
    {
        $email = getenv('MEDIASSIST_SUPER_ADMIN_EMAIL');
        $password = getenv('MEDIASSIST_SUPER_ADMIN_PASSWORD');

        if (empty($email) || empty($password)) {
            throw new RuntimeException(
                'Super Admin email and password must be configured in .env'
            );
        }

        $db = $this->db;

        $db->transStart();

        // Find the Super Admin role.
        $role = $db->table('roles')
            ->where('slug', 'super-admin')
            ->get()
            ->getRowArray();

        if (!$role) {
            throw new RuntimeException(
                'Super Admin role not found. Run RoleSeeder first.'
            );
        }

        // Check whether the user already exists.
        $user = $db->table('users')
            ->where('email', $email)
            ->get()
            ->getRowArray();

        // Create user only if it doesn't exist.
        if (!$user) {
            $db->table('users')->insert([
                'name'              => 'Super Administrator',
                'email'             => $email,
                'password_hash'     => password_hash(
                    $password,
                    PASSWORD_DEFAULT
                ),
                'status'            => 'active',
                'email_verified_at' => date('Y-m-d H:i:s'),
                'created_at'        => date('Y-m-d H:i:s'),
                'updated_at'        => date('Y-m-d H:i:s'),
            ]);

            $userId = $db->insertID();
        } else {
            $userId = $user['id'];
        }

        // Check whether the role is already assigned.
        $existingAssignment = $db->table('user_roles')
            ->where('user_id', $userId)
            ->where('role_id', $role['id'])
            ->countAllResults();

        if (!$existingAssignment) {
            $assigned = $db->table('user_roles')->insert([
                'user_id'    => $userId,
                'role_id'    => $role['id'],
                'created_at' => date('Y-m-d H:i:s'),
            ]);

            if (! $assigned) {
                throw new RuntimeException(
                    'Failed to assign Super Admin role.'
                );
            }

            $updated = $db->table('users')
                ->where('id', $userId)
                ->set(
                    'token_version',
                    'COALESCE(token_version, 0) + 1',
                    false
                )
                ->update();

            if ($updated === false) {
                throw new RuntimeException(
                    'Failed to invalidate existing authorization after Super Admin role assignment.'
                );
            }

            $db->table('users')
                ->where('id', $userId)
                ->set(
                    'token_version',
                    'COALESCE(token_version, 0) + 1',
                    false
                )
                ->update();
        }

        $db->transComplete();

        if ($db->transStatus() === false) {
            throw new RuntimeException(
                'Failed to seed Super Admin account.'
            );
        }
    }
}