<?php

namespace App\Database\Migrations;

use CodeIgniter\Database\Migration;

class CreateAppointmentsTable extends Migration
{
    public function up()
    {
        $this->forge->addField([
            'id' => [
                'type'           => 'BIGINT',
                'unsigned'       => true,
                'auto_increment' => true,
            ],

            'appointment_number' => [
                'type'       => 'VARCHAR',
                'constraint' => 50,
            ],

            'patient_profile_id' => [
                'type'     => 'BIGINT',
                'unsigned' => true,
            ],

            'doctor_profile_id' => [
                'type'     => 'BIGINT',
                'unsigned' => true,
            ],

            'scheduled_start_at' => [
                'type' => 'DATETIME',
            ],

            'scheduled_end_at' => [
                'type' => 'DATETIME',
            ],

            'timezone' => [
                'type'       => 'VARCHAR',
                'constraint' => 64,
                'default'    => 'UTC',
            ],

            'status' => [
                'type'       => 'VARCHAR',
                'constraint' => 20,
                'default'    => 'pending',
            ],

            'consultation_mode' => [
                'type'       => 'VARCHAR',
                'constraint' => 20,
                'default'    => 'in_person',
            ],

            'consultation_fee' => [
                'type'       => 'DECIMAL',
                'constraint' => '10,2',
                'default'    => 0.00,
            ],

            'reason_for_visit' => [
                'type' => 'TEXT',
                'null' => true,
            ],

            'cancellation_reason' => [
                'type'       => 'VARCHAR',
                'constraint' => 500,
                'null'       => true,
            ],

            'created_by_user_id' => [
                'type'     => 'BIGINT',
                'unsigned' => true,
                'null'     => true,
            ],

            'cancelled_by_user_id' => [
                'type'     => 'BIGINT',
                'unsigned' => true,
                'null'     => true,
            ],

            'idempotency_key' => [
                'type'       => 'VARCHAR',
                'constraint' => 100,
                'null'       => true,
            ],

            'confirmed_at' => [
                'type' => 'DATETIME',
                'null' => true,
            ],

            'cancelled_at' => [
                'type' => 'DATETIME',
                'null' => true,
            ],

            'completed_at' => [
                'type' => 'DATETIME',
                'null' => true,
            ],

            'created_at' => [
                'type' => 'DATETIME',
                'null' => true,
            ],

            'updated_at' => [
                'type' => 'DATETIME',
                'null' => true,
            ],
        ]);

        // Primary key.
        $this->forge->addKey('id', true);

        // Unique constraints.
        $this->forge->addKey(
            'appointment_number',
            false,
            true
        );

        $this->forge->addKey(
            'idempotency_key',
            false,
            true
        );

        // Query optimization indexes.
        $this->forge->addKey([
            'doctor_profile_id',
            'scheduled_start_at',
            'status',
        ]);

        $this->forge->addKey([
            'patient_profile_id',
            'scheduled_start_at',
            'status',
        ]);

        $this->forge->addKey('status');

        // Create table.
        $this->forge->createTable(
            'appointments',
            true,
            ['ENGINE' => 'InnoDB']
        );

        // Foreign keys.
        $this->forge->addForeignKey(
            'patient_profile_id',
            'patient_profiles',
            'id',
            'RESTRICT',
            'CASCADE'
        );

        $this->forge->addForeignKey(
            'doctor_profile_id',
            'doctor_profiles',
            'id',
            'RESTRICT',
            'CASCADE'
        );

        $this->forge->addForeignKey(
            'created_by_user_id',
            'users',
            'id',
            'SET NULL',
            'CASCADE'
        );

        $this->forge->addForeignKey(
            'cancelled_by_user_id',
            'users',
            'id',
            'SET NULL',
            'CASCADE'
        );

        $this->forge->processIndexes('appointments');
    }

    public function down()
    {
        $this->forge->dropTable('appointments', true);
    }
}