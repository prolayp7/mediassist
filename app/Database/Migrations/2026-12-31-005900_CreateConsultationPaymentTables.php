<?php

namespace App\Database\Migrations;

use CodeIgniter\Database\Migration;

class CreateConsultationPaymentTables extends Migration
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
            'starts_at_utc' => [
                'type' => 'DATETIME',
            ],
            'ends_at_utc' => [
                'type' => 'DATETIME',
            ],
            'timezone' => [
                'type'       => 'VARCHAR',
                'constraint' => 64,
            ],
            'status' => [
                'type'       => 'VARCHAR',
                'constraint' => 20,
                'default'    => 'available',
            ],
            'hold_expires_at' => [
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

        $this->forge->addKey('id', true);
        $this->forge->addKey(
            ['doctor_profile_id', 'starts_at_utc'],
            false,
            true,
            'uq_availability_slots_doctor_start'
        );
        $this->forge->addKey(
            ['doctor_profile_id', 'status', 'starts_at_utc'],
            false,
            false,
            'idx_availability_slots_lookup'
        );
        $this->forge->addKey(
            ['status', 'hold_expires_at'],
            false,
            false,
            'idx_availability_slots_expiry'
        );
        $this->forge->addForeignKey(
            'doctor_profile_id',
            'doctor_profiles',
            'id',
            'CASCADE',
            'RESTRICT',
            'fk_availability_slots_doctor'
        );
        $this->forge->createTable(
            'availability_slots',
            true,
            ['ENGINE' => 'InnoDB']
        );

        $this->db->query("
            ALTER TABLE availability_slots
            ADD CONSTRAINT chk_availability_slots_status
            CHECK (status IN ('available', 'held', 'booked', 'blocked'))
        ");
        $this->db->query("
            ALTER TABLE availability_slots
            ADD CONSTRAINT chk_availability_slots_time
            CHECK (starts_at_utc < ends_at_utc)
        ");

        $this->forge->addColumn('appointments', [
            'availability_slot_id' => [
                'type'     => 'BIGINT',
                'unsigned' => true,
                'null'     => true,
                'after'    => 'doctor_profile_id',
            ],
        ]);
        $this->forge->addKey(
            'availability_slot_id',
            false,
            false,
            'idx_appointments_availability_slot'
        );
        $this->forge->addForeignKey(
            'availability_slot_id',
            'availability_slots',
            'id',
            'CASCADE',
            'RESTRICT',
            'fk_appointments_availability_slot'
        );
        $this->forge->processIndexes('appointments');

        $this->forge->addField([
            'id' => [
                'type'           => 'BIGINT',
                'unsigned'       => true,
                'auto_increment' => true,
            ],
            'appointment_id' => [
                'type'     => 'BIGINT',
                'unsigned' => true,
            ],
            'provider' => [
                'type'       => 'VARCHAR',
                'constraint' => 20,
                'default'    => 'stripe',
            ],
            'stripe_payment_intent_id' => [
                'type'       => 'VARCHAR',
                'constraint' => 255,
                'null'       => true,
            ],
            'idempotency_key' => [
                'type'       => 'VARCHAR',
                'constraint' => 100,
                'null'       => true,
            ],
            'amount_minor' => [
                'type'     => 'BIGINT',
                'unsigned' => true,
            ],
            'currency' => [
                'type'       => 'CHAR',
                'constraint' => 3,
                'default'    => 'INR',
            ],
            'status' => [
                'type'       => 'VARCHAR',
                'constraint' => 32,
                'default'    => 'pending',
            ],
            'failure_code' => [
                'type'       => 'VARCHAR',
                'constraint' => 100,
                'null'       => true,
            ],
            'failure_message' => [
                'type' => 'TEXT',
                'null' => true,
            ],
            'stripe_refund_id' => [
                'type'       => 'VARCHAR',
                'constraint' => 255,
                'null'       => true,
            ],
            'refund_amount_minor' => [
                'type'     => 'BIGINT',
                'unsigned' => true,
                'default'  => 0,
            ],
            'paid_at' => [
                'type' => 'DATETIME',
                'null' => true,
            ],
            'refund_requested_at' => [
                'type' => 'DATETIME',
                'null' => true,
            ],
            'refunded_at' => [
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

        $this->forge->addKey('id', true);
        $this->forge->addKey(
            'stripe_payment_intent_id',
            false,
            true,
            'uq_payments_stripe_payment_intent'
        );
        $this->forge->addKey(
            'idempotency_key',
            false,
            true,
            'uq_payments_idempotency_key'
        );
        $this->forge->addKey(
            ['appointment_id', 'created_at'],
            false,
            false,
            'idx_payments_appointment_created'
        );
        $this->forge->addKey(
            ['status', 'updated_at'],
            false,
            false,
            'idx_payments_status_updated'
        );
        $this->forge->addForeignKey(
            'appointment_id',
            'appointments',
            'id',
            'CASCADE',
            'RESTRICT',
            'fk_payments_appointment'
        );
        $this->forge->createTable(
            'payments',
            true,
            ['ENGINE' => 'InnoDB']
        );

        $this->forge->addField([
            'id' => [
                'type'           => 'BIGINT',
                'unsigned'       => true,
                'auto_increment' => true,
            ],
            'payment_id' => [
                'type'     => 'BIGINT',
                'unsigned' => true,
                'null'     => true,
            ],
            'stripe_event_id' => [
                'type'       => 'VARCHAR',
                'constraint' => 255,
            ],
            'event_type' => [
                'type'       => 'VARCHAR',
                'constraint' => 100,
            ],
            'stripe_object_id' => [
                'type'       => 'VARCHAR',
                'constraint' => 255,
                'null'       => true,
            ],
            'event_created_at' => [
                'type' => 'DATETIME',
                'null' => true,
            ],
            'processing_status' => [
                'type'       => 'VARCHAR',
                'constraint' => 20,
                'default'    => 'received',
            ],
            'payload' => [
                'type' => 'JSON',
                'null' => true,
            ],
            'processing_error' => [
                'type' => 'TEXT',
                'null' => true,
            ],
            'received_at' => [
                'type' => 'DATETIME',
            ],
            'processed_at' => [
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

        $this->forge->addKey('id', true);
        $this->forge->addKey(
            'stripe_event_id',
            false,
            true,
            'uq_payment_events_stripe_event'
        );
        $this->forge->addKey(
            ['payment_id', 'received_at'],
            false,
            false,
            'idx_payment_events_payment_received'
        );
        $this->forge->addKey(
            ['processing_status', 'received_at'],
            false,
            false,
            'idx_payment_events_processing'
        );
        $this->forge->addForeignKey(
            'payment_id',
            'payments',
            'id',
            'CASCADE',
            'SET NULL',
            'fk_payment_events_payment'
        );
        $this->forge->createTable(
            'payment_events',
            true,
            ['ENGINE' => 'InnoDB']
        );
    }

    public function down()
    {
        $this->forge->dropTable('payment_events', true);
        $this->forge->dropTable('payments', true);
        $this->forge->dropForeignKey(
            'appointments',
            'fk_appointments_availability_slot'
        );
        $this->forge->dropKey(
            'appointments',
            'idx_appointments_availability_slot'
        );
        $this->forge->dropColumn(
            'appointments',
            'availability_slot_id'
        );
        $this->forge->dropTable('availability_slots', true);
    }
}
