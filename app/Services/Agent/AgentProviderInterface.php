<?php

namespace App\Services\Agent;

interface AgentProviderInterface
{
    /**
     * @param array{
     *     system_instruction?: string,
     *     messages: list<array{role: 'user'|'assistant', content: string}>,
     *     timeout_seconds?: int,
     *     tool_declarations?: list<array{name: string, description: string, parameters: array}>,
     *     tool_responses?: list<array{id: string, name: string, response: array}>,
     *     continuation?: AgentContinuationState,
     *     max_retries?: int
     * } $request
     * @return array{
     *     message: string|null,
     *     tool_calls: list<array{id: string, name: string, arguments: array}>,
     *     usage: array{prompt_tokens: int|null, completion_tokens: int|null},
     *     finish_reason: 'stop'|'tool_calls',
     *     continuation?: AgentContinuationState
     * }
     */
    public function complete(array $request): array;
}
