<?php

namespace App\Database\Migrations;

use CodeIgniter\Database\Migration;

class AddReliableOutboxDispatchFields extends Migration
{
    public function up()
    {
        $this->forge->addColumn('knowledge_ingestion_outbox', [
            'lease_owner' => [
                'type' => 'VARCHAR',
                'constraint' => 191,
                'null' => true,
                'after' => 'attempt_count',
            ],
            'lease_expires_at' => [
                'type' => 'DATETIME',
                'null' => true,
                'after' => 'lease_owner',
            ],
            'fencing_token' => [
                'type' => 'BIGINT',
                'unsigned' => true,
                'default' => 0,
                'after' => 'lease_expires_at',
            ],
            'max_attempts' => [
                'type' => 'INT',
                'unsigned' => true,
                'default' => 5,
                'after' => 'fencing_token',
            ],
            'next_attempt_at' => [
                'type' => 'DATETIME',
                'null' => true,
                'after' => 'available_at',
            ],
            'last_error_class' => [
                'type' => 'VARCHAR',
                'constraint' => 32,
                'null' => true,
                'after' => 'last_error_code',
            ],
        ]);

        $this->forge->addKey(
            ['delivery_status', 'available_at', 'next_attempt_at'],
            false,
            false,
            'idx_knowledge_outbox_claimable'
        );
        $this->forge->addKey(
            ['delivery_status', 'lease_expires_at', 'fencing_token'],
            false,
            false,
            'idx_knowledge_outbox_expired_lease'
        );
        $this->forge->processIndexes('knowledge_ingestion_outbox');
    }

    public function down()
    {
        $this->forge->dropKey(
            'knowledge_ingestion_outbox',
            'idx_knowledge_outbox_claimable'
        );
        $this->forge->dropKey(
            'knowledge_ingestion_outbox',
            'idx_knowledge_outbox_expired_lease'
        );
        $this->forge->dropColumn(
            'knowledge_ingestion_outbox',
            [
                'lease_owner',
                'lease_expires_at',
                'fencing_token',
                'max_attempts',
                'next_attempt_at',
                'last_error_class',
            ]
        );
    }
}
