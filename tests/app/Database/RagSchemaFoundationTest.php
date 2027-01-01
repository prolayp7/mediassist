<?php

namespace Tests\App\Database;

require_once __DIR__ . '/../../../app/Database/Migrations/2027-01-01-184000_CreateKnowledgeAuditEventsTable.php';

use App\Database\Migrations\CreateKnowledgeAuditEventsTable;
use App\Models\KnowledgeApprovalEventModel;
use App\Models\KnowledgeAuditEventModel;
use App\Models\KnowledgeDocumentVersionModel;
use CodeIgniter\Database\Exceptions\DatabaseException;
use CodeIgniter\Test\CIUnitTestCase;
use CodeIgniter\Test\DatabaseTestTrait;
use RuntimeException;

/**
 * @internal
 */
final class RagSchemaFoundationTest extends CIUnitTestCase
{
    use DatabaseTestTrait;

    protected $migrate = true;
    protected $refresh = false;
    protected $namespace = 'App';

    protected function setUp(): void
    {
        parent::setUp();

        $tables = [
            'knowledge_audit_events',
            'knowledge_ingestion_outbox',
            'knowledge_job_replay_operations',
            'knowledge_approval_events',
            'knowledge_active_generations',
            'knowledge_ingestion_jobs',
            'knowledge_promotion_operations',
            'knowledge_index_generations',
            'knowledge_document_versions',
            'knowledge_documents',
        ];

        foreach ($tables as $table) {
            if ($this->db->tableExists($table)) {
                $this->db->query(
                    'DELETE FROM `' . str_replace(
                        '`',
                        '',
                        $table
                    ) . '`'
                );
            }
        }
    }

    public function testAllRagTablesExist(): void
    {
        $tables = [
            'knowledge_documents',
            'knowledge_document_versions',
            'knowledge_index_generations',
            'knowledge_active_generations',
            'knowledge_approval_events',
            'knowledge_ingestion_jobs',
            'knowledge_job_replay_operations',
            'knowledge_ingestion_outbox',
            'knowledge_promotion_operations',
            'knowledge_audit_events',
        ];

        foreach ($tables as $table) {
            $this->assertTrue(
                $this->db->tableExists($table),
                "Missing RAG table: {$table}"
            );
        }
    }

    public function testDocumentVersionUniqueConstraint(): void
    {
        $userId = $this->createUser('rag-schema-version@example.invalid');
        $documentId = $this->insertDocument($userId);

        $this->insertVersion($documentId, $userId, 1);

        $this->expectException(DatabaseException::class);
        $this->insertVersion($documentId, $userId, 1);
    }

    public function testGenerationSequenceAndScopeUniqueness(): void
    {
        $userId = $this->createUser('rag-schema-generation@example.invalid');

        $generationId = $this->insertGeneration(
            $userId,
            'kb:mediassist:general',
            1,
            'rag-general-generation-1',
            'rag-collection-general-1'
        );

        $this->assertIsInt($generationId);

        $this->expectException(DatabaseException::class);
        $this->insertGeneration(
            $userId,
            'kb:mediassist:general',
            1,
            'rag-general-generation-duplicate',
            'rag-collection-general-duplicate'
        );
    }

    public function testActiveGenerationScopeIsUnique(): void
    {
        $userId = $this->createUser('rag-schema-active@example.invalid');
        $generationId = $this->insertGeneration(
            $userId,
            'kb:mediassist:general',
            1,
            'rag-active-generation-1',
            'rag-active-collection-1'
        );

        $this->db->table('knowledge_active_generations')->insert([
            'scope_key' => 'kb:mediassist:general',
            'generation_id' => $generationId,
            'collection_id' => 'rag-active-collection-1',
            'fencing_version' => 1,
            'updated_by' => $userId,
            'updated_at' => date('Y-m-d H:i:s'),
        ]);

        $this->expectException(DatabaseException::class);
        $this->db->table('knowledge_active_generations')->insert([
            'scope_key' => 'kb:mediassist:general',
            'generation_id' => $generationId,
            'collection_id' => 'rag-active-collection-1',
            'fencing_version' => 2,
            'updated_by' => $userId,
            'updated_at' => date('Y-m-d H:i:s'),
        ]);
    }

    public function testReplayAndOutboxIdsRejectDuplicates(): void
    {
        $userId = $this->createUser('rag-schema-job@example.invalid');
        $documentId = $this->insertDocument($userId);
        $versionId = $this->insertVersion($documentId, $userId, 1);
        $generationId = $this->insertGeneration(
            $userId,
            'kb:mediassist:general',
            1,
            'rag-replay-generation-1',
            'rag-replay-collection-1'
        );

        $jobId = $this->insertJob(
            $documentId,
            $versionId,
            $generationId
        );

        $this->db->table('knowledge_job_replay_operations')->insert([
            'operation_id' => '00000000-0000-4000-8000-000000000101',
            'operation_type' => 'INGEST',
            'job_id' => $jobId,
            'payload_hash' => str_repeat('a', 64),
            'status' => 'REQUESTED',
            'created_at' => date('Y-m-d H:i:s'),
        ]);

        $this->expectException(DatabaseException::class);
        $this->db->table('knowledge_job_replay_operations')->insert([
            'operation_id' => '00000000-0000-4000-8000-000000000101',
            'operation_type' => 'INGEST',
            'job_id' => $jobId,
            'payload_hash' => str_repeat('a', 64),
            'status' => 'REQUESTED',
            'created_at' => date('Y-m-d H:i:s'),
        ]);
    }

    public function testOutboxCanReferenceJob(): void
    {
        $userId = $this->createUser('rag-schema-outbox@example.invalid');
        $documentId = $this->insertDocument($userId);
        $versionId = $this->insertVersion($documentId, $userId, 1);
        $generationId = $this->insertGeneration(
            $userId,
            'kb:mediassist:general',
            1,
            'rag-outbox-generation-1',
            'rag-outbox-collection-1'
        );
        $jobId = $this->insertJob(
            $documentId,
            $versionId,
            $generationId
        );

        $inserted = $this->db->table('knowledge_ingestion_outbox')->insert([
            'event_id' => '00000000-0000-4000-8000-000000000201',
            'event_type' => 'INGEST_REQUESTED',
            'document_id' => $documentId,
            'document_version_id' => $versionId,
            'job_id' => $jobId,
            'payload_hash' => str_repeat('b', 64),
            'payload' => json_encode(['job_id' => $jobId]),
            'delivery_status' => 'PENDING',
            'attempt_count' => 0,
            'available_at' => date('Y-m-d H:i:s'),
            'created_at' => date('Y-m-d H:i:s'),
        ]);

        $this->assertTrue($inserted);
    }

    public function testApprovalRetainsVersionAndContentHash(): void
    {
        $userId = $this->createUser('rag-schema-approval@example.invalid');
        $documentId = $this->insertDocument($userId);
        $versionId = $this->insertVersion($documentId, $userId, 1);

        $inserted = $this->db->table('knowledge_approval_events')->insert([
            'stable_id' => '00000000-0000-4000-8000-000000000301',
            'document_id' => $documentId,
            'document_version_id' => $versionId,
            'content_sha256' => str_repeat('c', 64),
            'decision' => 'APPROVED',
            'actor_user_id' => $userId,
            'decided_at' => date('Y-m-d H:i:s'),
            'created_at' => date('Y-m-d H:i:s'),
        ]);

        $this->assertTrue($inserted);

        $model = new KnowledgeApprovalEventModel();
        $this->expectException(RuntimeException::class);
        $model->update(1, ['reason' => 'changed']);
    }

    public function testApprovalModelPreventsDelete(): void
    {
        $model = new KnowledgeApprovalEventModel();

        $this->expectException(RuntimeException::class);
        $model->delete(1);
    }

    public function testDocumentForeignKeyRestrictsDeletionWithVersions(): void
    {
        $userId = $this->createUser('rag-schema-fk@example.invalid');
        $documentId = $this->insertDocument($userId);
        $this->insertVersion($documentId, $userId, 1);

        $this->expectException(DatabaseException::class);
        $this->db->table('knowledge_documents')
            ->where('id', $documentId)
            ->delete();
    }

    public function testVersionModelPreventsUpdate(): void
    {
        $model = new KnowledgeDocumentVersionModel();

        $this->expectException(RuntimeException::class);
        $model->update(1, ['status' => 'APPROVED']);
    }

    public function testVersionModelPreventsDelete(): void
    {
        $model = new KnowledgeDocumentVersionModel();

        $this->expectException(RuntimeException::class);
        $model->delete(1);
    }

    public function testAuditModelPreventsUpdate(): void
    {
        $model = new KnowledgeAuditEventModel();

        $this->expectException(RuntimeException::class);
        $model->update(1, ['outcome' => 'FAILED']);
    }

    public function testAuditModelPreventsDelete(): void
    {
        $model = new KnowledgeAuditEventModel();

        $this->expectException(RuntimeException::class);
        $model->delete(1);
    }

    public function testAuditMigrationDownDropsOnlyAuditTable(): void
    {
        $this->assertTrue(
            $this->db->tableExists('knowledge_audit_events')
        );

        $migration = new CreateKnowledgeAuditEventsTable();
        $migration->down();

        $this->assertFalse(
            $this->db->tableExists('knowledge_audit_events')
        );

        $migration->up();

        $this->assertTrue(
            $this->db->tableExists('knowledge_audit_events')
        );
    }

    private function createUser(string $email): int
    {
        $existing = $this->db->table('users')
            ->where('email', $email)
            ->get()
            ->getRowArray();

        if ($existing !== null) {
            return (int) $existing['id'];
        }

        $this->db->table('users')->insert([
            'name' => 'RAG Schema Test',
            'email' => $email,
            'password_hash' => password_hash('Password123!', PASSWORD_DEFAULT),
            'status' => 'active',
        ]);

        return (int) $this->db->insertID();
    }

    private function insertDocument(int $userId): int
    {
        $uuid = '00000000-0000-4000-8000-' . substr(
            bin2hex(random_bytes(6)),
            0,
            12
        );

        $inserted = $this->db->table('knowledge_documents')->insert([
            'stable_id' => $uuid,
            'title' => 'RAG Schema Document',
            'slug' => 'rag-schema-document-' . bin2hex(random_bytes(4)),
            'category' => 'faq',
            'access_scope' => 'general',
            'status' => 'UPLOADED',
            'created_by' => $userId,
            'created_at' => date('Y-m-d H:i:s'),
            'updated_at' => date('Y-m-d H:i:s'),
        ]);

        $this->assertTrue($inserted);

        return (int) $this->db->insertID();
    }

    private function insertVersion(
        int $documentId,
        int $userId,
        int $versionNumber
    ): int {
        $inserted = $this->db->table('knowledge_document_versions')->insert([
            'stable_id' => '00000000-0000-4000-8000-' . str_pad(
                (string) $versionNumber,
                12,
                '0',
                STR_PAD_LEFT
            ),
            'document_id' => $documentId,
            'version_number' => $versionNumber,
            'sha256' => str_repeat(
                dechex($versionNumber),
                64
            ),
            'storage_key' => 'knowledge-base/originals/test.pdf',
            'original_filename' => 'test.pdf',
            'mime_type' => 'application/pdf',
            'file_extension' => 'pdf',
            'file_size' => 100,
            'status' => 'UPLOADED',
            'created_by' => $userId,
            'created_at' => date('Y-m-d H:i:s'),
        ]);

        $this->assertTrue($inserted);

        return (int) $this->db->insertID();
    }

    private function insertGeneration(
        int $userId,
        string $scopeKey,
        int $sequence,
        string $stableSuffix,
        string $collectionId
    ): int {
        $inserted = $this->db->table('knowledge_index_generations')->insert([
            'stable_id' => '00000000-0000-4000-8000-' . substr(
                hash('sha256', $stableSuffix),
                0,
                12
            ),
            'scope_key' => $scopeKey,
            'collection_id' => $collectionId,
            'sequence_number' => $sequence,
            'fencing_version' => $sequence,
            'embedding_provider' => 'gemini',
            'embedding_model' => 'test-model',
            'embedding_model_version' => 'test-version',
            'embedding_dimension' => 768,
            'chunk_config_fingerprint' => str_repeat('1', 64),
            'index_config_fingerprint' => str_repeat('2', 64),
            'lifecycle_status' => 'CANDIDATE',
            'validation_status' => 'PENDING',
            'created_by' => $userId,
            'created_at' => date('Y-m-d H:i:s'),
        ]);

        $this->assertTrue($inserted);

        return (int) $this->db->insertID();
    }

    private function insertJob(
        int $documentId,
        int $versionId,
        int $generationId
    ): int {
        $inserted = $this->db->table('knowledge_ingestion_jobs')->insert([
            'stable_id' => '00000000-0000-4000-8000-000000000401',
            'document_id' => $documentId,
            'document_version_id' => $versionId,
            'target_generation_id' => $generationId,
            'operation_id' => '00000000-0000-4000-8000-000000000402',
            'job_type' => 'INDEX',
            'status' => 'QUEUED',
            'attempt_count' => 0,
            'max_attempts' => 5,
            'available_at' => date('Y-m-d H:i:s'),
            'fencing_token' => 1,
            'created_at' => date('Y-m-d H:i:s'),
            'updated_at' => date('Y-m-d H:i:s'),
        ]);

        $this->assertTrue($inserted);

        return (int) $this->db->insertID();
    }
}
