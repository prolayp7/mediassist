<?php

namespace Tests\App\Services;

use App\Services\RefreshTokenService;
use CodeIgniter\Test\CIUnitTestCase;
use CodeIgniter\Test\DatabaseTestTrait;

class RefreshTokenServiceTest extends CIUnitTestCase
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
            'name' => 'Refresh Service Test',
            'email' => 'refresh-service-test@example.com',
            'password_hash' => password_hash(
                'TestPassword123!',
                PASSWORD_DEFAULT
            ),
            'status' => 'active',
        ], true);
    }

    public function testCanIssueRefreshToken(): void
    {
        $service = new RefreshTokenService($this->db);

        $result = $service->issue($this->userId);

        $this->assertArrayHasKey('refresh_token', $result);
        $this->assertArrayHasKey('expires_at', $result);
        $this->assertArrayHasKey('family_id', $result);

        $this->assertSame(64, strlen($result['refresh_token']));

        $hash = hash('sha256', $result['refresh_token']);

        $storedToken = $this->db->table('refresh_tokens')
            ->where('token_hash', $hash)
            ->get()
            ->getRowArray();

        $this->assertNotNull($storedToken);
        $this->assertSame($this->userId, (int) $storedToken['user_id']);

        // The database must never contain the raw token.
        $this->assertNotSame(
            $result['refresh_token'],
            $storedToken['token_hash']
        );
    }

    public function testCanRotateRefreshToken(): void
    {
        $service = new RefreshTokenService($this->db);

        $first = $service->issue($this->userId);

        $second = $service->rotate($first['refresh_token']);

        $this->assertNotNull($second);
        $this->assertArrayHasKey('refresh_token', $second);

        $this->assertNotSame(
            $first['refresh_token'],
            $second['refresh_token']
        );

        $oldToken = $this->db->table('refresh_tokens')
            ->where(
                'token_hash',
                hash('sha256', $first['refresh_token'])
            )
            ->get()
            ->getRowArray();

        $newToken = $this->db->table('refresh_tokens')
            ->where(
                'token_hash',
                hash('sha256', $second['refresh_token'])
            )
            ->get()
            ->getRowArray();

        $this->assertNotNull($oldToken['revoked_at']);
        $this->assertSame(
            (int) $newToken['id'],
            (int) $oldToken['replaced_by_token_id']
        );

        $this->assertSame(
            (int) $oldToken['id'],
            (int) $newToken['parent_id']
        );
    }

    public function testCannotRotateSameTokenTwice(): void
    {
        $service = new RefreshTokenService($this->db);

        $first = $service->issue($this->userId);

        $second = $service->rotate($first['refresh_token']);

        $this->assertNotNull($second);

        // Reuse the old token.
        $replay = $service->rotate($first['refresh_token']);

        $this->assertNull($replay);

        // The replacement token must also be revoked.
        $replacement = $this->db->table('refresh_tokens')
            ->where(
                'token_hash',
                hash('sha256', $second['refresh_token'])
            )
            ->get()
            ->getRowArray();

        $this->assertNotNull($replacement['revoked_at']);
    }

    public function testCannotRotateUnknownToken(): void
    {
        $service = new RefreshTokenService($this->db);

        $result = $service->rotate(
            bin2hex(random_bytes(32))
        );

        $this->assertNull($result);
    }

    public function testCanRevokeEntireTokenFamily(): void
    {
        $service = new RefreshTokenService($this->db);

        $first = $service->issue($this->userId);

        $second = $service->rotate($first['refresh_token']);

        $this->assertNotNull($second);

        $service->revokeFamily($first['family_id']);

        $tokens = $this->db->table('refresh_tokens')
            ->where('family_id', $first['family_id'])
            ->get()
            ->getResultArray();

        $this->assertCount(2, $tokens);

        foreach ($tokens as $token) {
            $this->assertNotNull($token['revoked_at']);
        }
    }

    public function testCanRevokeAllUserSessions(): void
    {
        $service = new RefreshTokenService($this->db);

        $first = $service->issue($this->userId);
        $second = $service->issue($this->userId);

        $service->revokeAllForUser($this->userId);

        $tokens = $this->db->table('refresh_tokens')
            ->where('user_id', $this->userId)
            ->get()
            ->getResultArray();

        $this->assertCount(2, $tokens);

        foreach ($tokens as $token) {
            $this->assertNotNull($token['revoked_at']);
        }
    }

    public function testRejectsInvalidUserId(): void
    {
        $this->expectException(\InvalidArgumentException::class);

        (new RefreshTokenService($this->db))->issue(0);
    }


    public function testReusingAnOlderTokenRevokesEntireFamily(): void
    {
        // Create initial refresh token.
        $initial = $this->refreshTokenService->issue(
            $this->userId
        );

        // First rotation: RT1 -> RT2.
        $second = $this->refreshTokenService->rotate(
            $initial['refresh_token']
        );

        $this->assertNotNull($second);

        // Second rotation: RT2 -> RT3.
        $third = $this->refreshTokenService->rotate(
            $second['refresh_token']
        );

        $this->assertNotNull($third);

        // Reuse the original RT1.
        $reused = $this->refreshTokenService->rotate(
            $initial['refresh_token']
        );

        $this->assertNull($reused);

        // RT3 must now also be invalid.
        $replacement = $this->refreshTokenService->rotate(
            $third['refresh_token']
        );

        $this->assertNull($replacement);
    }

    public function testRevokingOneFamilyDoesNotAffectAnotherFamily(): void
    {
        $firstFamily = $this->refreshTokenService->issue(
            $this->userId
        );

        $secondFamily = $this->refreshTokenService->issue(
            $this->userId
        );

        $this->refreshTokenService->revokeFamily(
            $firstFamily['family_id']
        );

        $this->assertNull(
            $this->refreshTokenService->rotate(
                $firstFamily['refresh_token']
            )
        );

        $secondFamilyResult = $this->refreshTokenService->rotate(
            $secondFamily['refresh_token']
        );

        $this->assertNotNull($secondFamilyResult);
    }
}