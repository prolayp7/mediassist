<?php

namespace App\Database\Migrations;

use CodeIgniter\Database\Migration;

class AddAddressAndProfilePictureToPatientProfiles extends Migration
{
    public function up()
    {
        $this->forge->addColumn('patient_profiles', [
            'address' => [
                'type'       => 'TEXT',
                'null'       => true,
                'after'      => 'gender',
            ],
            'profile_picture' => [
                'type'       => 'VARCHAR',
                'constraint' => 255,
                'null'       => true,
                'after'      => 'address',
            ],
        ]);
    }

    public function down()
    {
        $this->forge->dropColumn('patient_profiles', [
            'address',
            'profile_picture',
        ]);
    }
}