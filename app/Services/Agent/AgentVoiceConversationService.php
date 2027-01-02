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

    public function bindIssuedProviderConversation(
        string $conversationId,
        int $userId,
        string $providerConversationId
    ): bool {
        if (
            ! $this->owns($conversationId, $userId)
            || preg_match(
                '/^[A-Za-z0-9_-]{1,128}$/D',
                $providerConversationId
            ) !== 1
        ) {
            return false;
        }

        $value = $this->get($conversationId);
        if (($value['provider_conversation_id'] ?? null) !== null) {
            return $value['provider_conversation_id']
                === $providerConversationId;
        }

        $providerKey = $this->providerKey($providerConversationId);
        $existing = ($this->cache ?? cache())->get($providerKey);
        if (
            is_array($existing)
            && ($existing['conversation_id'] ?? null)
                !== $conversationId
        ) {
            return false;
        }

        $value['provider_conversation_id'] = $providerConversationId;
        $value['binding_status'] = 'issued';
        $saved = ($this->cache ?? cache())->save(
            $this->key($conversationId),
            $value,
            self::TTL_SECONDS
        );
        if ($saved !== true) {
            return false;
        }

        return ($this->cache ?? cache())->save(
            $providerKey,
            ['conversation_id' => $conversationId, 'user_id' => $userId],
            self::TTL_SECONDS
        ) === true;
    }

    public function bindVerifiedProviderConversation(
        string $conversationId,
        int $userId,
        string $providerConversationId
    ): bool {
        $value = $this->get($conversationId);
        if (
            ! $this->owns($conversationId, $userId)
            || ($value['provider_conversation_id'] ?? null)
                !== $providerConversationId
            || ($value['binding_status'] ?? null) === 'closed'
        ) {
            return false;
        }

        $existing = ($this->cache ?? cache())->get(
            $this->providerKey($providerConversationId)
        );
        if (
            ! is_array($existing)
            || ($existing['conversation_id'] ?? null)
                !== $conversationId
            || (int) ($existing['user_id'] ?? 0) !== $userId
        ) {
            return false;
        }

        $value['binding_status'] = 'verified';
        return ($this->cache ?? cache())->save(
            $this->key($conversationId),
            $value,
            self::TTL_SECONDS
        ) === true;
    }

    public function providerConversationId(
        string $conversationId,
        int $userId
    ): ?string {
        $value = $this->get($conversationId);
        if (
            ! $this->owns($conversationId, $userId)
            || ! is_string($value['provider_conversation_id'] ?? null)
        ) {
            return null;
        }

        return $value['provider_conversation_id'];
    }

    public function resolveVerifiedProviderConversation(
        string $providerConversationId
    ): ?array {
        if (
            preg_match(
                '/^[A-Za-z0-9_-]{1,128}$/D',
                $providerConversationId
            ) !== 1
        ) {
            return null;
        }

        $mapping = ($this->cache ?? cache())->get(
            $this->providerKey($providerConversationId)
        );
        if (
            ! is_array($mapping)
            || ! is_string($mapping['conversation_id'] ?? null)
            || (int) ($mapping['user_id'] ?? 0) <= 0
        ) {
            return null;
        }

        $localConversationId = $mapping['conversation_id'];
        $value = $this->get($localConversationId);
        if (
            ! is_array($value)
            || ($value['provider_conversation_id'] ?? null)
                !== $providerConversationId
            || ($value['binding_status'] ?? null) !== 'verified'
            || ($value['status'] ?? null) === 'closed'
            || ($value['status'] ?? null) === 'revoked'
            || (int) ($value['expires_at'] ?? 0) < time()
            || (int) ($value['user_id'] ?? 0)
                !== (int) $mapping['user_id']
        ) {
            return null;
        }

        return [
            'local_conversation_id' => $localConversationId,
            'user_id' => (int) $mapping['user_id'],
        ];
    }

    public function isClosed(
        string $conversationId,
        int $userId
    ): bool {
        $value = $this->get($conversationId);
        return is_array($value)
            && (int) ($value['user_id'] ?? 0) === $userId
            && ($value['status'] ?? null) === 'closed';
    }

    public function close(string $conversationId, int $userId): bool
    {
        $value = $this->get($conversationId);
        if (
            ! is_array($value)
            || (int) ($value['user_id'] ?? 0) !== $userId
        ) {
            return false;
        }

        if (($value['status'] ?? null) === 'closed') {
            return true;
        }
        if ((int) ($value['expires_at'] ?? 0) < time()) {
            $this->markFailed($conversationId);
            return true;
        }

        $providerConversationId =
            $value['provider_conversation_id'] ?? null;
        $value['status'] = 'closed';
        $value['binding_status'] = 'closed';
        $saved = ($this->cache ?? cache())->save(
            $this->key($conversationId),
            $value,
            self::TTL_SECONDS
        );
        if ($saved !== true) {
            return false;
        }

        if (is_string($providerConversationId)) {
            ($this->cache ?? cache())->delete(
                $this->providerKey($providerConversationId)
            );
        }

        return true;
    }

    public function revoke(
        string $conversationId,
        int $userId
    ): bool {
        $value = $this->get($conversationId);
        if (
            ! is_array($value)
            || (int) ($value['user_id'] ?? 0) !== $userId
        ) {
            return false;
        }

        if (
            in_array(
                $value['status'] ?? null,
                ['closed', 'revoked'],
                true
            )
        ) {
            return true;
        }

        $providerConversationId =
            $value['provider_conversation_id'] ?? null;
        $value['status'] = 'revoked';
        $value['binding_status'] = 'revoked';
        $saved = ($this->cache ?? cache())->save(
            $this->key($conversationId),
            $value,
            self::TTL_SECONDS
        );
        if ($saved !== true) {
            return false;
        }

        if (is_string($providerConversationId)) {
            ($this->cache ?? cache())->delete(
                $this->providerKey($providerConversationId)
            );
        }

        return true;
    }

    public function expireTerminal(
        string $conversationId,
        int $userId,
        string $providerStatus
    ): bool {
        $value = $this->get($conversationId);
        if (
            ! is_array($value)
            || (int) ($value['user_id'] ?? 0) !== $userId
            || in_array(
                $providerStatus,
                ['processing', 'done', 'failed'],
                true
            ) !== true
        ) {
            return false;
        }

        $this->markFailed($conversationId);
        return true;
    }

    public function markFailed(string $conversationId): void
    {
        $value = $this->get($conversationId);
        if (
            is_array($value)
            && is_string($value['provider_conversation_id'] ?? null)
        ) {
            ($this->cache ?? cache())->delete(
                $this->providerKey(
                    $value['provider_conversation_id']
                )
            );
        }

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

    private function providerKey(string $providerConversationId): string
    {
        return 'agent_voice_provider_conversation_'
            . hash('sha256', $providerConversationId);
    }
}
