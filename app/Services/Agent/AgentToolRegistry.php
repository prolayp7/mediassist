<?php

namespace App\Services\Agent;

use InvalidArgumentException;

final class AgentToolRegistry
{
    private const DISABLED_TOOLS = [
        'search_knowledge_base',
    ];

    /**
     * @var array<string, AgentToolInterface>
     */
    private array $tools = [];

    /**
     * @param list<AgentToolInterface> $tools
     */
    public function __construct(array $tools)
    {
        if (! array_is_list($tools)) {
            throw new InvalidArgumentException(
                'Agent tools must be provided as a list.'
            );
        }

        foreach ($tools as $tool) {
            if (! $tool instanceof AgentToolInterface) {
                throw new InvalidArgumentException(
                    'Every registered agent tool must implement its contract.'
                );
            }

            if (
                preg_match('/^[a-z][a-z0-9_]{0,63}$/D', $tool->name()) !== 1
                || isset($this->tools[$tool->name()])
                || trim($tool->description()) === ''
                || preg_match(
                    '/^[a-z][a-z0-9.]*$/D',
                    $tool->requiredPermission()
                ) !== 1
                || ! in_array(
                    $tool->category(),
                    ['read', 'pending_mutation'],
                    true
                )
                || $tool->allowedRoles() === []
            ) {
                throw new InvalidArgumentException(
                    'Agent tool metadata is invalid.'
                );
            }

            $this->tools[$tool->name()] = $tool;
        }
    }

    public function get(string $name): ?AgentToolInterface
    {
        return $this->tools[$name] ?? null;
    }

    public function isDisabled(string $name): bool
    {
        return in_array($name, self::DISABLED_TOOLS, true);
    }

    /**
     * @return list<array{name: string, description: string, parameters: array}>
     */
    public function functionDeclarations(): array
    {
        $declarations = [];
        foreach ($this->tools as $tool) {
            $declarations[] = [
                'name' => $tool->name(),
                'description' => $tool->description(),
                'parameters' => $tool->argumentSchema(),
            ];
        }

        return $declarations;
    }
}
