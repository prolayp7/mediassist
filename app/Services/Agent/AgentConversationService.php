<?php

namespace App\Services\Agent;

use CodeIgniter\Cache\CacheInterface;

final class AgentConversationService
{
    public const TTL_SECONDS = 1800;

    public function __construct(
        private readonly ?CacheInterface $cache = null
    ) {
    }

    public function create(int $userId): array
    {
        if ($userId <= 0) {
            throw new \InvalidArgumentException(
                'A valid conversation owner is required.'
            );
        }

        $id = rtrim(
            strtr(
                base64_encode(random_bytes(24)),
                '+/',
                '-_'
            ),
            '='
        );

        $cache = $this->cache ?? cache();
        $saved = $cache->save(
            $this->key($id),
            ['user_id' => $userId],
            self::TTL_SECONDS
        );
        if ($saved !== true) {
            throw new \RuntimeException(
                'The transient conversation could not be created.'
            );
        }

        return [
            'conversation_id' => $id,
            'status' => 'active',
            'expires_at' => date(
                DATE_ATOM,
                time() + self::TTL_SECONDS
            ),
            'history_storage_status' => 'disabled',
        ];
    }

    public function owns(string $conversationId, int $userId): bool
    {
        if (
            ! preg_match('/^[A-Za-z0-9_-]{32,64}$/D', $conversationId)
            || $userId <= 0
        ) {
            return false;
        }

        $value = ($this->cache ?? cache())->get(
            $this->key($conversationId)
        );

        return is_array($value)
            && (int) ($value['user_id'] ?? 0) === $userId;
    }

    public function delete(string $conversationId, int $userId): bool
    {
        if (! $this->owns($conversationId, $userId)) {
            return false;
        }

        ($this->cache ?? cache())->delete(
            $this->key($conversationId)
        );

        return true;
    }

    private function key(string $conversationId): string
    {
        return 'agent_conversation_'
            . hash('sha256', $conversationId);
    }
}
