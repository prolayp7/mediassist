<?php

namespace App\Database\Migrations;

use CodeIgniter\Database\Migration;

class CreateDoctorAvailabilityTables extends Migration
{
    public function up()
    {
        /*
         * 1. Doctor Availability Settings
         */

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

            'timezone' => [
                'type'       => 'VARCHAR',
                'constraint' => 64,
                'default'    => 'UTC',
            ],

            'appointment_duration_minutes' => [
                'type'       => 'SMALLINT',
                'unsigned'   => true,
                'default'    => 30,
            ],

            'buffer_minutes' => [
                'type'     => 'SMALLINT',
                'unsigned' => true,
                'default'  => 0,
            ],

            'is_active' => [
                'type'       => 'TINYINT',
                'constraint' => 1,
                'default'    => 1,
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

        $this->forge->addKey('id', true);

        $this->forge->addKey(
            'doctor_profile_id',
            false,
            true,
            'uq_doctor_availability_settings_doctor'
        );

        $this->forge->addForeignKey(
            'doctor_profile_id',
            'doctor_profiles',
            'id',
            'CASCADE',
            'CASCADE'
        );

        $this->forge->createTable(
            'doctor_availability_settings',
            true,
            ['ENGINE' => 'InnoDB']
        );

        /*
         * 2. Doctor Weekly Availability
         */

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

            'day_of_week' => [
                'type'     => 'TINYINT',
                'unsigned' => true,
            ],

            'start_time' => [
                'type' => 'TIME',
            ],

            'end_time' => [
                'type' => 'TIME',
            ],

            'effective_from' => [
                'type' => 'DATE',
                'null' => true,
            ],

            'effective_until' => [
                'type' => 'DATE',
                'null' => true,
            ],

            'is_active' => [
                'type'       => 'TINYINT',
                'constraint' => 1,
                'default'    => 1,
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

        $this->forge->addKey('id', true);

        $this->forge->addKey([
            'doctor_profile_id',
            'day_of_week',
            'is_active',
        ], false, false, 'idx_doctor_weekly_availability_lookup');

        $this->forge->addKey([
            'doctor_profile_id',
            'effective_from',
            'effective_until',
        ], false, false, 'idx_doctor_weekly_availability_effective_dates');

        $this->forge->addForeignKey(
            'doctor_profile_id',
            'doctor_profiles',
            'id',
            'CASCADE',
            'CASCADE'
        );

        $this->forge->createTable(
            'doctor_weekly_availability',
            true,
            ['ENGINE' => 'InnoDB']
        );

        /*
         * 3. Doctor Availability Exceptions
         */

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

            'exception_date' => [
                'type' => 'DATE',
            ],

            'exception_type' => [
                'type'       => 'VARCHAR',
                'constraint' => 20,
            ],

            'start_time' => [
                'type' => 'TIME',
                'null' => true,
            ],

            'end_time' => [
                'type' => 'TIME',
                'null' => true,
            ],

            'reason' => [
                'type'       => 'VARCHAR',
                'constraint' => 255,
                'null'       => true,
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

        $this->forge->addKey('id', true);

        $this->forge->addKey([
            'doctor_profile_id',
            'exception_date',
        ], false, false, 'idx_doctor_availability_exception_date');

        $this->forge->addForeignKey(
            'doctor_profile_id',
            'doctor_profiles',
            'id',
            'CASCADE',
            'CASCADE'
        );

        $this->forge->createTable(
            'doctor_availability_exceptions',
            true,
            ['ENGINE' => 'InnoDB']
        );

        /*
         * 4. Database CHECK Constraints
         *
         * MySQL 8.0.16+ enforces CHECK constraints.
         */

        $this->db->query("
            ALTER TABLE doctor_availability_settings
            ADD CONSTRAINT chk_doctor_appointment_duration
            CHECK (
                appointment_duration_minutes BETWEEN 5 AND 240
            )
        ");

        $this->db->query("
            ALTER TABLE doctor_availability_settings
            ADD CONSTRAINT chk_doctor_buffer_minutes
            CHECK (
                buffer_minutes <= 1440
            )
        ");

        $this->db->query("
            ALTER TABLE doctor_weekly_availability
            ADD CONSTRAINT chk_doctor_availability_day
            CHECK (
                day_of_week BETWEEN 0 AND 6
            )
        ");

        $this->db->query("
            ALTER TABLE doctor_weekly_availability
            ADD CONSTRAINT chk_doctor_availability_time
            CHECK (
                start_time < end_time
            )
        ");

        $this->db->query("
            ALTER TABLE doctor_weekly_availability
            ADD CONSTRAINT chk_doctor_availability_effective_dates
            CHECK (
                effective_from IS NULL
                OR effective_until IS NULL
                OR effective_from <= effective_until
            )
        ");

        $this->db->query("
            ALTER TABLE doctor_availability_exceptions
            ADD CONSTRAINT chk_doctor_exception_type
            CHECK (
                exception_type IN ('open', 'closed')
            )
        ");

        $this->db->query("
            ALTER TABLE doctor_availability_exceptions
            ADD CONSTRAINT chk_doctor_exception_time
            CHECK (
                (
                    start_time IS NULL
                    AND end_time IS NULL
                    AND exception_type = 'closed'
                )
                OR
                (
                    start_time IS NOT NULL
                    AND end_time IS NOT NULL
                    AND start_time < end_time
                )
            )
        ");
    }

    public function down()
    {
        $this->forge->dropTable(
            'doctor_availability_exceptions',
            true
        );

        $this->forge->dropTable(
            'doctor_weekly_availability',
            true
        );

        $this->forge->dropTable(
            'doctor_availability_settings',
            true
        );
    }
}