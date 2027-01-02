<?php

namespace App\Services\Agent;

interface AgentToolInterface
{
    public function name(): string;

    public function description(): string;

    public function category(): string;

    public function requiredPermission(): string;

    /**
     * @return list<string>
     */
    public function allowedRoles(): array;

    /**
     * @return array<string, mixed>
     */
    public function argumentSchema(): array;

    /**
     * @return array<string, mixed>
     */
    public function resultSchema(): array;

    /**
     * @param array<string, mixed> $arguments
     * @return array<string, mixed>
     */
    public function execute(
        int $authenticatedUserId,
        array $arguments,
        AgentExecutionDeadline $deadline,
        ?string $conversationId = null
    ): array;
}
