<?php

namespace App\Services\Agent;

final class AgentJsonSchemaValidator
{
    public function isValid(mixed $value, array $schema): bool
    {
        $type = $schema['type'] ?? null;

        if ($type === 'object') {
            if (
                ! is_array($value)
                || ($value !== [] && array_is_list($value))
            ) {
                return false;
            }

            $properties = $schema['properties'] ?? [];
            $required = $schema['required'] ?? [];
            if (! is_array($properties) || ! is_array($required)) {
                return false;
            }
            if (
                array_diff(array_keys($value), array_keys($properties)) !== []
                || array_diff($required, array_keys($value)) !== []
            ) {
                return false;
            }

            foreach ($value as $key => $item) {
                if (
                    ! is_string($key)
                    || ! isset($properties[$key])
                    || ! is_array($properties[$key])
                    || ! $this->isValid($item, $properties[$key])
                ) {
                    return false;
                }
            }

            return true;
        }

        if ($type === 'array') {
            if (
                ! is_array($value)
                || ! array_is_list($value)
                || count($value) < (int) ($schema['minItems'] ?? 0)
                || count($value) > (int) ($schema['maxItems'] ?? PHP_INT_MAX)
                || ! is_array($schema['items'] ?? null)
            ) {
                return false;
            }
            foreach ($value as $item) {
                if (! $this->isValid($item, $schema['items'])) {
                    return false;
                }
            }

            return true;
        }

        if ($type === 'string') {
            if (
                ! is_string($value)
                || ! mb_check_encoding($value, 'UTF-8')
                || mb_strlen($value) < (int) ($schema['minLength'] ?? 0)
                || mb_strlen($value) > (int) ($schema['maxLength'] ?? PHP_INT_MAX)
            ) {
                return false;
            }
            if (
                isset($schema['pattern'])
                && preg_match('~' . str_replace('~', '\~', $schema['pattern']) . '~u', $value) !== 1
            ) {
                return false;
            }

            return ! isset($schema['enum'])
                || in_array($value, $schema['enum'], true);
        }

        if ($type === 'integer') {
            return is_int($value)
                && $value >= (int) ($schema['minimum'] ?? PHP_INT_MIN)
                && $value <= (int) ($schema['maximum'] ?? PHP_INT_MAX);
        }

        if ($type === 'number') {
            return (is_int($value) || (is_float($value) && is_finite($value)))
                && $value >= (float) ($schema['minimum'] ?? -INF)
                && $value <= (float) ($schema['maximum'] ?? INF);
        }

        if ($type === 'boolean') {
            return is_bool($value);
        }

        return false;
    }
}
