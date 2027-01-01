<?php

namespace App\Database\Migrations;

use CodeIgniter\Database\Migration;

class CreateKnowledgeAuditEventsTable extends Migration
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
                'constraint' => 100,
            ],
            'actor_type' => [
                'type' => 'VARCHAR',
                'constraint' => 32,
            ],
            'actor_user_id' => [
                'type' => 'BIGINT',
                'unsigned' => true,
                'null' => true,
            ],
            'document_id' => [
                'type' => 'BIGINT',
                'unsigned' => true,
                'null' => true,
            ],
            'document_version_id' => [
                'type' => 'BIGINT',
                'unsigned' => true,
                'null' => true,
            ],
            'job_id' => [
                'type' => 'BIGINT',
                'unsigned' => true,
                'null' => true,
            ],
            'generation_id' => [
                'type' => 'BIGINT',
                'unsigned' => true,
                'null' => true,
            ],
            'operation_id' => [
                'type' => 'CHAR',
                'constraint' => 36,
                'null' => true,
            ],
            'correlation_id' => [
                'type' => 'CHAR',
                'constraint' => 36,
                'null' => true,
            ],
            'previous_state' => [
                'type' => 'VARCHAR',
                'constraint' => 64,
                'null' => true,
            ],
            'new_state' => [
                'type' => 'VARCHAR',
                'constraint' => 64,
                'null' => true,
            ],
            'sequence_number' => [
                'type' => 'BIGINT',
                'unsigned' => true,
                'null' => true,
            ],
            'fencing_version' => [
                'type' => 'BIGINT',
                'unsigned' => true,
                'null' => true,
            ],
            'metadata' => [
                'type' => 'JSON',
                'null' => true,
            ],
            'outcome' => [
                'type' => 'VARCHAR',
                'constraint' => 32,
                'default' => 'SUCCESS',
            ],
            'failure_code' => [
                'type' => 'VARCHAR',
                'constraint' => 100,
                'null' => true,
            ],
            'created_at' => [
                'type' => 'DATETIME',
            ],
        ]);

        $this->forge->addKey('id', true);
        $this->forge->addKey('event_id', false, true, 'uq_knowledge_audit_events_event');
        $this->forge->addKey(
            ['document_id', 'created_at'],
            false,
            false,
            'idx_knowledge_audit_events_document_time'
        );
        $this->forge->addKey(
            ['actor_user_id', 'created_at'],
            false,
            false,
            'idx_knowledge_audit_events_actor_time'
        );
        $this->forge->addKey(
            ['event_type', 'created_at'],
            false,
            false,
            'idx_knowledge_audit_events_type_time'
        );
        $this->forge->addKey(
            ['generation_id', 'created_at'],
            false,
            false,
            'idx_knowledge_audit_events_generation_time'
        );
        $this->forge->addForeignKey(
            'actor_user_id',
            'users',
            'id',
            'SET NULL',
            'CASCADE',
            'fk_knowledge_audit_events_actor'
        );
        $this->forge->addForeignKey(
            'document_id',
            'knowledge_documents',
            'id',
            'SET NULL',
            'CASCADE',
            'fk_knowledge_audit_events_document'
        );
        $this->forge->addForeignKey(
            'document_version_id',
            'knowledge_document_versions',
            'id',
            'SET NULL',
            'CASCADE',
            'fk_knowledge_audit_events_version'
        );
        $this->forge->addForeignKey(
            'job_id',
            'knowledge_ingestion_jobs',
            'id',
            'SET NULL',
            'CASCADE',
            'fk_knowledge_audit_events_job'
        );
        $this->forge->addForeignKey(
            'generation_id',
            'knowledge_index_generations',
            'id',
            'SET NULL',
            'CASCADE',
            'fk_knowledge_audit_events_generation'
        );
        $this->forge->createTable('knowledge_audit_events', true, ['ENGINE' => 'InnoDB']);
    }

    public function down()
    {
        $this->forge->dropTable('knowledge_audit_events', true);
    }
}
