<?php

namespace App\Services\Agent;

final class AgentToolResultValidator
{
    public function __construct(
        private readonly AgentJsonSchemaValidator $schemaValidator = new AgentJsonSchemaValidator()
    ) {
    }

    public function validate(mixed $result, array $schema): array
    {
        if (
            ! is_array($result)
            || ($result !== [] && array_is_list($result))
            || ! $this->schemaValidator->isValid($result, $schema)
        ) {
            throw new AgentToolException(
                AgentToolException::INVALID_RESULT
            );
        }

        return $result;
    }
}
