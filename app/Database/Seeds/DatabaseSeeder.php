<?php

namespace App\Database\Seeds;

use CodeIgniter\Database\Seeder;

class DatabaseSeeder extends Seeder
{
    public function run()
    {
        // $this->call('RoleSeeder');

        // $this->call('PermissionSeeder');

        // $this->call('RolePermissionSeeder');

        // $this->call('UserSeeder');

        // $this->call('DoctorSeeder');

        // $this->call('DoctorAvailabilitySeeder');

        $this->call('FutureDoctorAvailabilitySeeder');

        $this->call('PatientSeeder');
    }
}