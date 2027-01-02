<?php

namespace App\Database\Seeds;

use CodeIgniter\Database\Seeder;

class PermissionSeeder extends Seeder
{
    public function run()
    {
        if (! $this->db->transBegin()) {
            throw new \RuntimeException(
                'Unable to begin permission seeding transaction.'
            );
        }

        try {
        $permissions = [
            // Platform
            [
                'name' => 'Manage Platform',
                'slug' => 'platform.manage',
                'module' => 'platform',
            ],

            // Users
            [
                'name' => 'View Users',
                'slug' => 'users.view',
                'module' => 'users',
            ],
            [
                'name' => 'Create Users',
                'slug' => 'users.create',
                'module' => 'users',
            ],
            [
                'name' => 'Update Users',
                'slug' => 'users.update',
                'module' => 'users',
            ],
            [
                'name' => 'Deactivate Users',
                'slug' => 'users.deactivate',
                'module' => 'users',
            ],

            // Roles and permissions
            [
                'name' => 'View Roles',
                'slug' => 'roles.view',
                'module' => 'roles',
            ],
            [
                'name' => 'Manage Roles',
                'slug' => 'roles.manage',
                'module' => 'roles',
            ],
            [
                'name' => 'View Permissions',
                'slug' => 'permissions.view',
                'module' => 'permissions',
            ],

            // Doctors
            [
                'name' => 'View Doctors',
                'slug' => 'doctors.view',
                'module' => 'doctors',
            ],
            [
                'name' => 'Manage Doctors',
                'slug' => 'doctors.manage',
                'module' => 'doctors',
            ],
            [
                'name' => 'Manage Doctor Availability',
                'slug' => 'doctor.availability.manage',
                'module' => 'doctor',
                'description' => 'Create, update, and manage doctor availability schedules and exceptions.',
            ],

            // Patients
            [
                'name' => 'View Patients',
                'slug' => 'patients.view',
                'module' => 'patients',
            ],
            [
                'name' => 'Manage Patients',
                'slug' => 'patients.manage',
                'module' => 'patients',
            ],

            // Appointments
            [
                'name' => 'View Appointments',
                'slug' => 'appointments.view',
                'module' => 'appointments',
            ],
            [
                'name' => 'Create Appointments',
                'slug' => 'appointments.create',
                'module' => 'appointments',
            ],
            [
                'name' => 'Update Appointments',
                'slug' => 'appointments.update',
                'module' => 'appointments',
            ],
            [
                'name' => 'Cancel Appointments',
                'slug' => 'appointments.cancel',
                'module' => 'appointments',
            ],

            // Consultations
            [
                'name' => 'View Consultations',
                'slug' => 'consultations.view',
                'module' => 'consultations',
            ],
            [
                'name' => 'Manage Consultations',
                'slug' => 'consultations.manage',
                'module' => 'consultations',
            ],

            // Reports
            [
                'name' => 'View Reports',
                'slug' => 'reports.view',
                'module' => 'reports',
            ],

            // Settings
            [
                'name' => 'Manage Settings',
                'slug' => 'settings.manage',
                'module' => 'settings',
            ],

            // Knowledge base
            [
                'name' => 'Manage Knowledge Base',
                'slug' => 'knowledge.manage',
                'module' => 'knowledge',
            ],
            [
                'name' => 'Query Knowledge Base',
                'slug' => 'knowledge.query',
                'module' => 'knowledge',
            ],
            [
                'name' => 'Query Staff Knowledge Base',
                'slug' => 'knowledge.query.staff',
                'module' => 'knowledge',
            ],

            // Audit
            [
                'name' => 'View Audit Logs',
                'slug' => 'audit.view',
                'module' => 'audit',
            ],

            // Agent
            [
                'name' => 'Use Text Agent',
                'slug' => 'agent.text.use',
                'module' => 'agent',
                'description' => 'Submit messages to the approved text healthcare assistant.',
            ],
            [
                'name' => 'Use Voice Agent',
                'slug' => 'agent.voice.use',
                'module' => 'agent',
                'description' => 'Start approved ElevenLabs voice assistant sessions.',
            ],
        ];

        $builder = $this->db->table('permissions');

        foreach ($permissions as $permission) {
            $existing = $builder
                ->where('slug', $permission['slug'])
                ->get()
                ->getRowArray();

            $permission['updated_at'] = date('Y-m-d H:i:s');

            if ($existing) {
                $updated = $builder->where('id', $existing['id'])
                    ->update($permission);

                if ($updated === false) {
                    throw new \RuntimeException(
                        'Unable to update RAG permission seed.'
                    );
                }
            } else {
                $permission['created_at'] = date('Y-m-d H:i:s');

                $inserted = $builder->insert($permission);

                if ($inserted === false) {
                    throw new \RuntimeException(
                        'Unable to insert RAG permission seed.'
                    );
                }
            }
        }

        if (! $this->db->transCommit()) {
            throw new \RuntimeException(
                'Unable to commit permission seeding.'
            );
        }
        } catch (\Throwable $exception) {
            $this->db->transRollback();
            throw $exception;
        }
    }
}