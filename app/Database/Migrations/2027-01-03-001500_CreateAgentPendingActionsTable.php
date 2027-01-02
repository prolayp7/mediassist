<?php

namespace App\Database\Migrations;

use CodeIgniter\Database\Migration;

class CreateAgentPendingActionsTable extends Migration
{
    public function up(): void
    {
        $this->forge->addField([
            'id' => ['type'=>'BIGINT','unsigned'=>true,'auto_increment'=>true],
            'user_id' => ['type'=>'BIGINT','unsigned'=>true],
            'conversation_id' => ['type'=>'VARCHAR','constraint'=>64],
            'action_type' => ['type'=>'VARCHAR','constraint'=>32],
            'target_entity_type' => ['type'=>'VARCHAR','constraint'=>32,'null'=>true],
            'target_entity_id' => ['type'=>'BIGINT','unsigned'=>true,'null'=>true],
            'payload_json' => ['type'=>'TEXT'],
            'payload_hash' => ['type'=>'VARCHAR','constraint'=>64],
            'status' => ['type'=>'VARCHAR','constraint'=>32,'default'=>'PENDING_APPROVAL'],
            'idempotency_key' => ['type'=>'VARCHAR','constraint'=>100],
            'expires_at' => ['type'=>'DATETIME'],
            'approved_at' => ['type'=>'DATETIME','null'=>true],
            'rejected_at' => ['type'=>'DATETIME','null'=>true],
            'executed_at' => ['type'=>'DATETIME','null'=>true],
            'completed_at' => ['type'=>'DATETIME','null'=>true],
            'failed_at' => ['type'=>'DATETIME','null'=>true],
            'failure_category' => ['type'=>'VARCHAR','constraint'=>64,'null'=>true],
            'executing_owner' => ['type'=>'VARCHAR','constraint'=>64,'null'=>true],
            'execution_lease_id' => ['type'=>'VARCHAR','constraint'=>64,'null'=>true],
            'lease_expires_at' => ['type'=>'DATETIME','null'=>true],
            'version' => ['type'=>'INT','unsigned'=>true,'default'=>1],
            'created_at' => ['type'=>'DATETIME','null'=>true],
            'updated_at' => ['type'=>'DATETIME','null'=>true],
        ]);
        $this->forge->addKey('id', true);
        $this->forge->addKey(['user_id','status','expires_at']);
        $this->forge->addKey(['conversation_id','created_at']);
        $this->forge->addUniqueKey('idempotency_key');
        $this->forge->addForeignKey(
            'user_id','users','id','RESTRICT','CASCADE'
        );
        $this->forge->createTable('agent_pending_actions', true, [
            'ENGINE'=>'InnoDB','DEFAULT CHARSET'=>'utf8mb4','COLLATE'=>'utf8mb4_unicode_ci',
        ]);

        $this->forge->reset();
        $this->forge->addField([
            'id' => ['type'=>'BIGINT','unsigned'=>true,'auto_increment'=>true],
            'pending_action_id' => ['type'=>'BIGINT','unsigned'=>true],
            'operation_key' => ['type'=>'VARCHAR','constraint'=>64],
            'provider' => ['type'=>'VARCHAR','constraint'=>32],
            'provider_idempotency_key' => ['type'=>'VARCHAR','constraint'=>100],
            'request_payload_hash' => ['type'=>'VARCHAR','constraint'=>64],
            'provider_reference' => ['type'=>'VARCHAR','constraint'=>128,'null'=>true],
            'status' => ['type'=>'VARCHAR','constraint'=>32,'default'=>'PENDING'],
            'attempt_count' => ['type'=>'INT','unsigned'=>true,'default'=>0],
            'result_category' => ['type'=>'VARCHAR','constraint'=>64,'null'=>true],
            'started_at' => ['type'=>'DATETIME','null'=>true],
            'completed_at' => ['type'=>'DATETIME','null'=>true],
            'created_at' => ['type'=>'DATETIME','null'=>true],
            'updated_at' => ['type'=>'DATETIME','null'=>true],
        ]);
        $this->forge->addKey('id', true);
        $this->forge->addUniqueKey(['pending_action_id','operation_key']);
        $this->forge->addUniqueKey(['provider','provider_idempotency_key']);
        $this->forge->addForeignKey(
            'pending_action_id','agent_pending_actions','id','RESTRICT','CASCADE'
        );
        $this->forge->createTable('agent_action_operations', true, [
            'ENGINE'=>'InnoDB','DEFAULT CHARSET'=>'utf8mb4','COLLATE'=>'utf8mb4_unicode_ci',
        ]);
    }

    public function down(): void
    {
        $this->forge->dropTable('agent_action_operations', true);
        $this->forge->dropTable('agent_pending_actions', true);
    }
}
