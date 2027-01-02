<?php

namespace App\Database\Migrations;

use CodeIgniter\Database\Migration;

class CreateKnowledgeIngestionOutboxTable extends Migration
{
    public function up()
    {
        $this->forge->addField([
            'id' => [
                'type' => 'BIGINT',
                'unsigned' => true,
                'auto_increment' => true,
            ],
            'event_id' => [
                'type' => 'CHAR',
                'constraint' => 36,
            ],
            'event_type' => [
                'type' => 'VARCHAR',
                'constraint' => 64,
            ],
            'document_id' => [
                'type' => 'BIGINT',
                'unsigned' => true,
            ],
            'document_version_id' => [
                'type' => 'BIGINT',
                'unsigned' => true,
            ],
            'job_id' => [
                'type' => 'BIGINT',
                'unsigned' => true,
            ],
            'payload_hash' => [
                'type' => 'CHAR',
                'constraint' => 64,
            ],
            'payload' => [
                'type' => 'JSON',
                'null' => true,
            ],
            'delivery_status' => [
                'type' => 'VARCHAR',
                'constraint' => 32,
                'default' => 'PENDING',
            ],
            'attempt_count' => [
                'type' => 'INT',
                'unsigned' => true,
                'default' => 0,
            ],
            'available_at' => [
                'type' => 'DATETIME',
            ],
            'last_attempt_at' => [
                'type' => 'DATETIME',
                'null' => true,
            ],
            'published_at' => [
                'type' => 'DATETIME',
                'null' => true,
            ],
            'last_error_code' => [
                'type' => 'VARCHAR',
                'constraint' => 100,
                'null' => true,
            ],
            'last_error_details' => [
                'type' => 'TEXT',
                'null' => true,
            ],
            'created_at' => [
                'type' => 'DATETIME',
            ],
        ]);

        $this->forge->addKey('id', true);
        $this->forge->addKey('event_id', false, true, 'uq_knowledge_ingestion_outbox_event');
        $this->forge->addKey(
            ['delivery_status', 'available_at'],
            false,
            false,
            'idx_knowledge_ingestion_outbox_pending'
        );
        $this->forge->addKey(
            ['job_id', 'delivery_status'],
            false,
            false,
            'idx_knowledge_ingestion_outbox_job_status'
        );
        $this->forge->addKey(
            ['id', 'job_id'],
            false,
            true,
            'uq_knowledge_outbox_id_job'
        );
        $this->forge->addForeignKey(
            'document_id',
            'knowledge_documents',
            'id',
            'CASCADE',
            'RESTRICT',
            'fk_knowledge_ingestion_outbox_document'
        );
        $this->forge->addForeignKey(
            'document_version_id',
            'knowledge_document_versions',
            'id',
            'CASCADE',
            'RESTRICT',
            'fk_knowledge_ingestion_outbox_version'
        );
        $this->forge->addForeignKey(
            'job_id',
            'knowledge_ingestion_jobs',
            'id',
            'CASCADE',
            'RESTRICT',
            'fk_knowledge_ingestion_outbox_job'
        );
        $this->forge->createTable('knowledge_ingestion_outbox', true, ['ENGINE' => 'InnoDB']);
    }

    public function down()
    {
        $this->forge->dropTable('knowledge_ingestion_outbox', true);
    }
}
