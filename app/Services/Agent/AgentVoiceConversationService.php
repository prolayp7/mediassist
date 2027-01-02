<?php

namespace App\Services\Agent;

use CodeIgniter\Cache\CacheInterface;
use InvalidArgumentException;
use RuntimeException;

final class AgentVoiceConversationService
{
    public const TTL_SECONDS = 900;

    public function __construct(
        private readonly ?CacheInterface $cache = null
    ) {
    }

    public function create(int $userId): array
    {
        if ($userId <= 0) {
            throw new InvalidArgumentException(
                'A valid voice conversation owner is required.'
            );
        }

        $id = rtrim(
            strtr(base64_encode(random_bytes(24)), '+/', '-_'),
            '='
        );
        $expiresAt = time() + self::TTL_SECONDS;
        $saved = ($this->cache ?? cache())->save(
            $this->key($id),
            [
                'user_id' => $userId,
                'status' => 'starting',
                'expires_at' => $expiresAt,
            ],
            self::TTL_SECONDS
        );
        if ($saved !== true) {
            throw new RuntimeException(
                'Unable to create the local voice conversation.'
            );
        }

        return [
            'conversation_id' => $id,
            'status' => 'starting',
            'expires_at' => date(DATE_ATOM, $expiresAt),
        ];
    }

    public function owns(string $conversationId, int $userId): bool
    {
        $value = $this->get($conversationId);
        return is_array($value)
            && (int) ($value['user_id'] ?? 0) === $userId
            && (int) ($value['expires_at'] ?? 0) >= time()
            && ($value['status'] ?? '') !== 'closed';
    }

    public function markActive(string $conversationId, int $userId): bool
    {
        if (! $this->owns($conversationId, $userId)) {
            return false;
        }

        $value = $this->get($conversationId);
        $value['status'] = 'active';
        return ($this->cache ?? cache())->save(
            $this->key($conversationId),
            $value,
            self::TTL_SECONDS
        ) === true;
    }

    public function close(string $conversationId, int $userId): bool
    {
        if (! $this->owns($conversationId, $userId)) {
            return false;
        }

        return ($this->cache ?? cache())->delete(
            $this->key($conversationId)
        );
    }

    public function markFailed(string $conversationId): void
    {
        ($this->cache ?? cache())->delete(
            $this->key($conversationId)
        );
    }

    private function get(string $conversationId): mixed
    {
        if (! preg_match('/^[A-Za-z0-9_-]{32,64}$/D', $conversationId)) {
            return null;
        }

        return ($this->cache ?? cache())->get(
            $this->key($conversationId)
        );
    }

    private function key(string $conversationId): string
    {
        return 'agent_voice_conversation_'
            . hash('sha256', $conversationId);
    }
}
