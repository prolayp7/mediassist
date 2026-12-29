<?php

namespace App\Database\Seeds;

use CodeIgniter\Database\Seeder;

class RoleSeeder extends Seeder
{
    public function run()
    {
        $roles = [
            [
                'name'        => 'Super Admin',
                'slug'        => 'super-admin',
                'description' => 'Full platform-level access.',
            ],
            [
                'name'        => 'Admin',
                'slug'        => 'admin',
                'description' => 'Manage healthcare platform operations.',
            ],
            [
                'name'        => 'Doctor',
                'slug'        => 'doctor',
                'description' => 'Manage doctor profile and consultations.',
            ],
            [
                'name'        => 'Patient',
                'slug'        => 'patient',
                'description' => 'Access patient services and appointments.',
            ],
        ];

        $builder = $this->db->table('roles');

        foreach ($roles as $role) {
            $existing = $builder
                ->where('slug', $role['slug'])
                ->get()
                ->getRowArray();

            $role['updated_at'] = date('Y-m-d H:i:s');

            if ($existing) {
                $builder->where('id', $existing['id'])
                    ->update($role);
            } else {
                $role['created_at'] = date('Y-m-d H:i:s');

                $builder->insert($role);
            }
        }
    }
}