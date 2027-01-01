<?php

namespace App\Database\Migrations;

use CodeIgniter\Database\Migration;

class CreateKnowledgePromotionOperationsTable extends Migration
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
            'scope_key' => [
                'type' => 'VARCHAR',
                'constraint' => 191,
            ],
            'source_generation_id' => [
                'type' => 'BIGINT',
                'unsigned' => true,
                'null' => true,
            ],
            'target_generation_id' => [
                'type' => 'BIGINT',
                'unsigned' => true,
            ],
            'operation_type' => [
                'type' => 'VARCHAR',
                'constraint' => 16,
            ],
            'status' => [
                'type' => 'VARCHAR',
                'constraint' => 32,
                'default' => 'REQUESTED',
            ],
            'expected_active_generation_id' => [
                'type' => 'BIGINT',
                'unsigned' => true,
                'null' => true,
            ],
            'resulting_active_generation_id' => [
                'type' => 'BIGINT',
                'unsigned' => true,
                'null' => true,
            ],
            'promotion_sequence' => [
                'type' => 'BIGINT',
                'unsigned' => true,
            ],
            'expected_fencing_version' => [
                'type' => 'BIGINT',
                'unsigned' => true,
            ],
            'resulting_fencing_version' => [
                'type' => 'BIGINT',
                'unsigned' => true,
                'null' => true,
            ],
            'initiating_actor_id' => [
                'type' => 'BIGINT',
                'unsigned' => true,
                'null' => true,
            ],
            'immutable_audit_event_id' => [
                'type' => 'CHAR',
                'constraint' => 36,
                'null' => true,
            ],
            'started_at' => [
                'type' => 'DATETIME',
            ],
            'completed_at' => [
                'type' => 'DATETIME',
                'null' => true,
            ],
            'failure_code' => [
                'type' => 'VARCHAR',
                'constraint' => 100,
                'null' => true,
            ],
            'failure_details' => [
                'type' => 'TEXT',
                'null' => true,
            ],
        ]);

        $this->forge->addKey('id', true);
        $this->forge->addKey('stable_id', false, true, 'uq_knowledge_promotion_operations_stable');
        $this->forge->addKey(
            ['scope_key', 'promotion_sequence'],
            false,
            true,
            'uq_knowledge_promotion_operations_sequence'
        );
        $this->forge->addKey(
            ['status', 'started_at'],
            false,
            false,
            'idx_knowledge_promotion_operations_status'
        );
        $this->forge->addForeignKey(
            'source_generation_id',
            'knowledge_index_generations',
            'id',
            'SET NULL',
            'RESTRICT',
            'fk_knowledge_promotion_source'
        );
        $this->forge->addForeignKey(
            'target_generation_id',
            'knowledge_index_generations',
            'id',
            'RESTRICT',
            'RESTRICT',
            'fk_knowledge_promotion_target'
        );
        $this->forge->addForeignKey(
            'expected_active_generation_id',
            'knowledge_index_generations',
            'id',
            'SET NULL',
            'RESTRICT',
            'fk_knowledge_promotion_expected'
        );
        $this->forge->addForeignKey(
            'resulting_active_generation_id',
            'knowledge_index_generations',
            'id',
            'SET NULL',
            'RESTRICT',
            'fk_knowledge_promotion_result'
        );
        $this->forge->addForeignKey(
            'initiating_actor_id',
            'users',
            'id',
            'SET NULL',
            'CASCADE',
            'fk_knowledge_promotion_actor'
        );
        $this->forge->createTable('knowledge_promotion_operations', true, ['ENGINE' => 'InnoDB']);

        if ($this->db->tableExists('knowledge_active_generations')) {
            $this->forge->addForeignKey(
                'promotion_operation_id',
                'knowledge_promotion_operations',
                'id',
                'SET NULL',
                'RESTRICT',
                'fk_knowledge_active_generations_promotion'
            );
            $this->forge->processIndexes('knowledge_active_generations');
        }

        if ($this->db->tableExists('knowledge_index_generations')) {
            $this->forge->addForeignKey(
                'promotion_operation_id',
                'knowledge_promotion_operations',
                'id',
                'SET NULL',
                'RESTRICT',
                'fk_knowledge_index_generations_promotion'
            );
            $this->forge->processIndexes('knowledge_index_generations');
        }

        if ($this->db->tableExists('knowledge_approval_events')) {
            $this->forge->addForeignKey(
                'promotion_operation_id',
                'knowledge_promotion_operations',
                'id',
                'SET NULL',
                'RESTRICT',
                'fk_knowledge_approval_events_promotion'
            );
            $this->forge->processIndexes('knowledge_approval_events');
        }
    }

    public function down()
    {
        if ($this->db->tableExists('knowledge_active_generations')) {
            $this->forge->dropForeignKey(
                'knowledge_active_generations',
                'fk_knowledge_active_generations_promotion'
            );
        }

        if ($this->db->tableExists('knowledge_index_generations')) {
            $this->forge->dropForeignKey(
                'knowledge_index_generations',
                'fk_knowledge_index_generations_promotion'
            );
        }

        if ($this->db->tableExists('knowledge_approval_events')) {
            $this->forge->dropForeignKey(
                'knowledge_approval_events',
                'fk_knowledge_approval_events_promotion'
            );
        }

        $this->forge->dropTable('knowledge_promotion_operations', true);
    }
}
