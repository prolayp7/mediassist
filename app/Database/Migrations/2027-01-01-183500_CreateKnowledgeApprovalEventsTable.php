<?php

namespace App\Database\Migrations;

use CodeIgniter\Database\Migration;

class CreateKnowledgeApprovalEventsTable extends Migration
{
    public function up()
    {
        $this->forge->addField([
            'id' => [
                'type' => 'BIGINT',
                'unsigned' => true,
                'auto_increment' => true,
            ],
            'stable_id' => [
                'type' => 'CHAR',
                'constraint' => 36,
            ],
            'document_id' => [
                'type' => 'BIGINT',
                'unsigned' => true,
            ],
            'document_version_id' => [
                'type' => 'BIGINT',
                'unsigned' => true,
            ],
            'content_sha256' => [
                'type' => 'CHAR',
                'constraint' => 64,
            ],
            'generation_id' => [
                'type' => 'BIGINT',
                'unsigned' => true,
                'null' => true,
            ],
            'decision' => [
                'type' => 'VARCHAR',
                'constraint' => 32,
            ],
            'actor_user_id' => [
                'type' => 'BIGINT',
                'unsigned' => true,
                'null' => true,
            ],
            'reason' => [
                'type' => 'TEXT',
                'null' => true,
            ],
            'audit_event_id' => [
                'type' => 'CHAR',
                'constraint' => 36,
                'null' => true,
            ],
            'promotion_operation_id' => [
                'type' => 'BIGINT',
                'unsigned' => true,
                'null' => true,
            ],
            'decided_at' => [
                'type' => 'DATETIME',
            ],
            'created_at' => [
                'type' => 'DATETIME',
            ],
        ]);

        $this->forge->addKey('id', true);
        $this->forge->addKey('stable_id', false, true, 'uq_knowledge_approval_events_stable');
        $this->forge->addKey(
            ['document_version_id', 'decided_at'],
            false,
            false,
            'idx_knowledge_approval_events_version_time'
        );
        $this->forge->addKey('actor_user_id', false, false, 'idx_knowledge_approval_events_actor');
        $this->forge->addForeignKey(
            'document_id',
            'knowledge_documents',
            'id',
            'CASCADE',
            'RESTRICT',
            'fk_knowledge_approval_events_document'
        );
        $this->forge->addForeignKey(
            'document_version_id',
            'knowledge_document_versions',
            'id',
            'CASCADE',
            'RESTRICT',
            'fk_knowledge_approval_events_version'
        );
        $this->forge->addForeignKey(
            'generation_id',
            'knowledge_index_generations',
            'id',
            'SET NULL',
            'RESTRICT',
            'fk_knowledge_approval_events_generation'
        );
        $this->forge->addForeignKey(
            'actor_user_id',
            'users',
            'id',
            'SET NULL',
            'CASCADE',
            'fk_knowledge_approval_events_actor'
        );
        $this->forge->createTable('knowledge_approval_events', true, ['ENGINE' => 'InnoDB']);
    }

    public function down()
    {
        $this->forge->dropTable('knowledge_approval_events', true);
    }
}
