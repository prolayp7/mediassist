<?php

namespace App\Database\Migrations;

use CodeIgniter\Database\Migration;

class AddProfilePictureToDoctorProfiles extends Migration
{
    public function up()
    {
        $this->forge->addColumn('doctor_profiles', [
            'profile_picture' => [
                'type'       => 'VARCHAR',
                'constraint' => 255,
                'null'       => true,
                'after'      => 'bio',
            ],
        ]);
    }

    public function down()
    {
        $this->forge->dropColumn('doctor_profiles', 'profile_picture');
    }
}
