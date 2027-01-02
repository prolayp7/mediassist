<?php

namespace App\Services\Agent;

final class AgentProviderResponseValidator
{
    /**
     * @return array{
     *     message: string|null,
     *     tool_calls: list<array{id: string, name: string, arguments: array}>,
     *     usage: array{prompt_tokens: int|null, completion_tokens: int|null},
     *     finish_reason: 'stop'|'tool_calls',
     *     continuation?: AgentContinuationState
     * }
     */
    public function validate(array $response): array
    {
        $expectedKeys = ['message', 'tool_calls', 'usage', 'finish_reason'];
        if (array_key_exists('continuation', $response)) {
            $expectedKeys[] = 'continuation';
        }
        $actualKeys = array_keys($response);
        sort($expectedKeys);
        sort($actualKeys);

        if ($actualKeys !== $expectedKeys || array_is_list($response)) {
            $this->fail();
        }

        if (
            ! is_array($response['tool_calls'])
            || ! array_is_list($response['tool_calls'])
            || ! is_array($response['usage'])
            || array_is_list($response['usage'])
            || ! is_string($response['finish_reason'])
        ) {
            $this->fail();
        }

        $usageKeys = array_keys($response['usage']);
        sort($usageKeys);
        if ($usageKeys !== ['completion_tokens', 'prompt_tokens']) {
            $this->fail();
        }

        foreach (['prompt_tokens', 'completion_tokens'] as $usageKey) {
            $tokens = $response['usage'][$usageKey];
            if ($tokens !== null && (! is_int($tokens) || $tokens < 0)) {
                $this->fail();
            }
        }

        foreach ($response['tool_calls'] as $toolCall) {
            if (! is_array($toolCall) || array_is_list($toolCall)) {
                $this->fail();
            }

            $toolCallKeys = array_keys($toolCall);
            sort($toolCallKeys);
            if ($toolCallKeys !== ['arguments', 'id', 'name']) {
                $this->fail();
            }

            if (
                ! is_string($toolCall['id'])
                || trim($toolCall['id']) === ''
                || strlen($toolCall['id']) > 128
                || ! mb_check_encoding($toolCall['id'], 'UTF-8')
                || preg_match('/[\x00-\x1F\x7F]/', $toolCall['id']) === 1
                || ! is_string($toolCall['name'])
                || preg_match(
                    '/^[a-z][a-z0-9_]{0,63}$/D',
                    $toolCall['name']
                ) !== 1
                || ! $this->isJsonObject($toolCall['arguments'])
            ) {
                $this->fail();
            }
        }

        $hasToolCalls = $response['tool_calls'] !== [];
        $message = $response['message'];
        if (
            ($hasToolCalls
                !== array_key_exists('continuation', $response))
            || (
                array_key_exists('continuation', $response)
                && ! (
                    $response['continuation']
                    instanceof AgentContinuationState
                )
            )
            ||
            ($message !== null && ! is_string($message))
            || ($message === null && ! $hasToolCalls)
            || (
                is_string($message)
                && (
                    trim($message) === ''
                    || ! mb_check_encoding($message, 'UTF-8')
                )
            )
            || $response['finish_reason']
                !== ($hasToolCalls ? 'tool_calls' : 'stop')
        ) {
            $this->fail();
        }

        return $response;
    }

    private function isJsonObject(mixed $value): bool
    {
        if (! is_array($value) || ($value !== [] && array_is_list($value))) {
            return false;
        }

        foreach ($value as $key => $item) {
            if (! is_string($key) || ! $this->isJsonValue($item)) {
                return false;
            }
        }

        return true;
    }

    private function isJsonValue(mixed $value, int $depth = 0): bool
    {
        if ($depth > 32) {
            return false;
        }

        if (
            $value === null
            || is_string($value)
            || is_bool($value)
            || is_int($value)
        ) {
            return true;
        }

        if (is_float($value)) {
            return is_finite($value);
        }

        if (! is_array($value)) {
            return false;
        }

        foreach ($value as $key => $item) {
            if (
                (! is_int($key) && ! is_string($key))
                || ! $this->isJsonValue($item, $depth + 1)
            ) {
                return false;
            }
        }

        return true;
    }

    private function fail(): never
    {
        throw new AgentProviderException(
            AgentProviderException::LOCAL_VALIDATION_FAILURE
        );
    }
}
