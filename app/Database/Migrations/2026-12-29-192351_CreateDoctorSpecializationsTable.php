<?php

namespace App\Database\Migrations;

use CodeIgniter\Database\Migration;

class CreateDoctorSpecializationsTable extends Migration
{
    public function up()
    {
        $this->forge->addField([
            'id' => [
                'type'           => 'BIGINT',
                'unsigned'       => true,
                'auto_increment' => true,
            ],
            'doctor_profile_id' => [
                'type'     => 'BIGINT',
                'unsigned' => true,
            ],
            'specialization_id' => [
                'type'     => 'BIGINT',
                'unsigned' => true,
            ],
            'created_at' => [
                'type' => 'DATETIME',
                'null' => true,
            ],
        ]);

        $this->forge->addKey('id', true);

        // Prevent duplicate specialization assignments.
        $this->forge->addUniqueKey([
            'doctor_profile_id',
            'specialization_id',
        ]);

        // Reverse lookup: find doctors by specialization.
        $this->forge->addKey('specialization_id');

        $this->forge->addForeignKey(
            'doctor_profile_id',
            'doctor_profiles',
            'id',
            'CASCADE',
            'CASCADE'
        );

        $this->forge->addForeignKey(
            'specialization_id',
            'specializations',
            'id',
            'RESTRICT',
            'CASCADE'
        );

        $this->forge->createTable('doctor_specializations', true, [
            'ENGINE'          => 'InnoDB',
            'DEFAULT CHARSET' => 'utf8mb4',
            'COLLATE'         => 'utf8mb4_unicode_ci',
        ]);
    }

    public function down()
    {
        $this->forge->dropTable('doctor_specializations', true);
    }
}