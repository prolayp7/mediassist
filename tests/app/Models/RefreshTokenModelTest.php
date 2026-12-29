<?php

namespace Tests\App\Models;

use App\Models\RefreshTokenModel;
use CodeIgniter\Test\CIUnitTestCase;
use CodeIgniter\Test\DatabaseTestTrait;

class RefreshTokenModelTest extends CIUnitTestCase
{
    use DatabaseTestTrait;

    protected $migrate = true;
    protected $refresh = true;
    protected $namespace = 'App';

    private int $userId;

    protected function setUp(): void
    {
        parent::setUp();

        $this->db = db_connect();

        $this->userId = (int) $this->db->table('users')->insert([
            'name' => 'Refresh Test User',
            'email' => 'refresh-test@example.com',
            'password_hash' => password_hash('TestPassword123!', PASSWORD_DEFAULT),
            'status' => 'active',
        ], true);
    }

    public function testCanCreateRefreshToken(): void
    {
        $model = new RefreshTokenModel();

        $id = $model->insert([
            'user_id' => $this->userId,
            'token_hash' => hash('sha256', 'test-refresh-token'),
            'family_id' => '123e4567-e89b-12d3-a456-426614174000',
            'expires_at' => date('Y-m-d H:i:s', strtotime('+7 days')),
            'created_at' => date('Y-m-d H:i:s'),
        ], true);

        $this->assertNotFalse($id);
        $this->assertNotNull($model->find($id));
    }

    public function testCanFindTokenByHash(): void
    {
        $model = new RefreshTokenModel();

        $hash = hash('sha256', 'test-refresh-token');

        $model->insert([
            'user_id' => $this->userId,
            'token_hash' => $hash,
            'family_id' => '123e4567-e89b-12d3-a456-426614174000',
            'expires_at' => date('Y-m-d H:i:s', strtotime('+7 days')),
            'created_at' => date('Y-m-d H:i:s'),
        ]);

        $result = $model->findByTokenHash($hash);

        $this->assertNotNull($result);
        $this->assertSame($hash, $result['token_hash']);
    }

    public function testCanRevokeTokenFamily(): void
    {
        $model = new RefreshTokenModel();

        $familyId = '123e4567-e89b-12d3-a456-426614174000';

        $model->insert([
            'user_id' => $this->userId,
            'token_hash' => hash('sha256', 'test-refresh-token'),
            'family_id' => $familyId,
            'expires_at' => date('Y-m-d H:i:s', strtotime('+7 days')),
            'created_at' => date('Y-m-d H:i:s'),
        ]);

        $model->revokeFamily($familyId);

        $token = $model->findByFamilyId($familyId)[0];

        $this->assertNotNull($token['revoked_at']);
    }

    public function testFindByTokenHashAndUserIdReturnsMatchingToken(): void
    {
        $userId = $this->createTestUser();

        $tokenHash = hash('sha256', 'test-refresh-token');

        $tokenId = $this->refreshTokenModel->insert([
            'user_id' => $userId,
            'token_hash' => $tokenHash,
            'family_id' => 'test-family-001',
            'expires_at' => date('Y-m-d H:i:s', strtotime('+7 days')),
            'created_at' => date('Y-m-d H:i:s'),
        ]);

        $token = $this->refreshTokenModel->findByTokenHashAndUserId(
            $tokenHash,
            $userId
        );

        $this->assertNotNull($token);
        $this->assertSame((int) $tokenId, (int) $token['id']);
    }

    public function testFindByTokenHashAndUserIdRejectsDifferentUser(): void
    {
        $userId = $this->createTestUser();

        $tokenHash = hash('sha256', 'test-refresh-token');

        $this->refreshTokenModel->insert([
            'user_id' => $userId,
            'token_hash' => $tokenHash,
            'family_id' => 'test-family-002',
            'expires_at' => date('Y-m-d H:i:s', strtotime('+7 days')),
            'created_at' => date('Y-m-d H:i:s'),
        ]);

        $token = $this->refreshTokenModel->findByTokenHashAndUserId(
            $tokenHash,
            $userId + 999
        );

        $this->assertNull($token);
    }
}