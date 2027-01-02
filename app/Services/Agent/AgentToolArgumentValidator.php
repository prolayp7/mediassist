<?php

namespace App\Services\Agent;

final class AgentToolArgumentValidator
{
    public function __construct(
        private readonly AgentJsonSchemaValidator $schemaValidator = new AgentJsonSchemaValidator()
    ) {
    }

    public function validate(array $arguments, array $schema): array
    {
        if (! $this->schemaValidator->isValid($arguments, $schema)) {
            throw new AgentToolException(
                AgentToolException::INVALID_ARGUMENTS
            );
        }

        return $arguments;
    }
}
