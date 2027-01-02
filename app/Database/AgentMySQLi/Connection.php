<?php

namespace App\Database\AgentMySQLi;

use App\Services\Agent\AgentDeadlineAwareDatabaseConnection;
use App\Services\Agent\AgentDatabaseTimeoutException;
use App\Services\Agent\AgentExecutionDeadline;
use App\Services\Agent\AgentToolException;
use CodeIgniter\Database\BaseConnection;
use CodeIgniter\Database\Exceptions\DatabaseException;
use CodeIgniter\Database\MySQLi\Connection as MySQLiConnection;
use mysqli_result;
use mysqli_sql_exception;
use Throwable;

final class Connection extends MySQLiConnection implements AgentDeadlineAwareDatabaseConnection
{
    private ?AgentExecutionDeadline $agentDeadline = null;
    private ?bool $supportsExecutionTimeout = null;

    public function __construct(array $params)
    {
        $params['DBDriver'] = 'MySQLi';
        parent::__construct($params);
    }

    public function setAgentExecutionDeadline(
        AgentExecutionDeadline $deadline
    ): void {
        if ($this->agentDeadline !== null) {
            throw new AgentToolException(
                AgentToolException::TOOL_FAILURE
            );
        }

        $this->agentDeadline = $deadline;
    }

    public function clearAgentExecutionDeadline(): void
    {
        $this->agentDeadline = null;
    }

    public function databaseConnection(): BaseConnection
    {
        return $this;
    }

    protected function execute(string $sql)
    {
        if ($this->agentDeadline !== null) {
            $this->agentDeadline->assertActive();
            if ($this->transDepth !== 0) {
                throw new AgentToolException(
                    AgentToolException::TIMEOUT_UNAVAILABLE
                );
            }
        }

        while ($this->connID->more_results()) {
            $this->connID->next_result();
            if ($result = $this->connID->store_result()) {
                $result->free();
            }
        }

        if ($this->agentDeadline === null) {
            return $this->executeSafely($sql);
        }

        $this->agentDeadline->assertActive();

        if (preg_match('/^\s*SELECT\b/i', $sql) === 1) {
            return $this->executeSelectWithDeadline($sql);
        }

        try {
            $result = $this->executeSafely($sql);
            $this->agentDeadline->assertActive();

            return $result;
        } catch (AgentToolException $exception) {
            throw $exception;
        } catch (Throwable) {
            throw new AgentToolException(
                AgentToolException::TOOL_FAILURE
            );
        }
    }

    private function executeSelectWithDeadline(string $sql)
    {
        if (! $this->hasNativeStatementTimeout()) {
            throw new AgentToolException(
                AgentToolException::TIMEOUT_UNAVAILABLE
            );
        }

        $remainingMilliseconds = $this->agentDeadline
            ->remainingMilliseconds();
        if ($remainingMilliseconds < 1) {
            throw new AgentToolException(AgentToolException::TOOL_TIMEOUT);
        }

        $timeoutSet = false;
        $previousTimeout = null;
        $result = null;
        try {
            $settings = $this->connID->query(
                'SELECT @@SESSION.max_execution_time AS timeout_ms'
            );
            if (! $settings instanceof mysqli_result) {
                throw new AgentToolException(
                    AgentToolException::TIMEOUT_UNAVAILABLE
                );
            }
            $row = $settings->fetch_assoc();
            $settings->free();

            if (
                ! is_array($row)
                || ! is_numeric($row['timeout_ms'] ?? null)
                || (int) $row['timeout_ms'] < 0
            ) {
                throw new AgentToolException(
                    AgentToolException::TIMEOUT_UNAVAILABLE
                );
            }

            $previousTimeout = (int) $row['timeout_ms'];
            $this->connID->query(
                'SET SESSION max_execution_time = '
                . $remainingMilliseconds
            );
            $timeoutSet = true;

            $this->agentDeadline->assertActive();
            $result = $this->connID->query(
                $this->prepQuery($sql),
                $this->resultMode
            );
            $this->agentDeadline->assertActive();

            return $result;
        } catch (AgentToolException $exception) {
            if ($result instanceof mysqli_result) {
                $result->free();
            }

            throw $exception;
        } catch (mysqli_sql_exception $exception) {
            if ($result instanceof mysqli_result) {
                $result->free();
            }

            if (
                $exception->getCode() === 3024
                || $this->agentDeadline->isExceeded()
            ) {
                if ($exception->getCode() === 3024) {
                    throw new AgentDatabaseTimeoutException();
                }

                throw new AgentToolException(AgentToolException::TOOL_TIMEOUT);
            }

            throw new DatabaseException(
                'Database query failed safely.',
                (int) $exception->getCode()
            );
        } catch (Throwable) {
            if ($result instanceof mysqli_result) {
                $result->free();
            }

            throw new AgentToolException(
                $this->agentDeadline->isExceeded()
                    ? AgentToolException::TOOL_TIMEOUT
                    : AgentToolException::TOOL_FAILURE
            );
        } finally {
            if ($timeoutSet && $previousTimeout !== null) {
                try {
                    $this->connID->query(
                        'SET SESSION max_execution_time = '
                        . $previousTimeout
                    );
                } catch (Throwable) {
                    if ($result instanceof mysqli_result) {
                        $result->free();
                    }
                    $this->close();

                    throw new AgentToolException(
                        AgentToolException::TIMEOUT_UNAVAILABLE
                    );
                }
            }
        }
    }

    private function executeSafely(string $sql)
    {
        try {
            return $this->connID->query(
                $this->prepQuery($sql),
                $this->resultMode
            );
        } catch (mysqli_sql_exception $exception) {
            throw new DatabaseException(
                'Database query failed safely.',
                (int) $exception->getCode()
            );
        }
    }

    private function hasNativeStatementTimeout(): bool
    {
        if ($this->supportsExecutionTimeout !== null) {
            return $this->supportsExecutionTimeout;
        }

        $version = $this->getVersion();
        if (stripos($version, 'mariadb') !== false) {
            return $this->supportsExecutionTimeout = false;
        }

        if (
            preg_match('/^(\d+)\.(\d+)\.(\d+)/', $version, $matches) !== 1
        ) {
            return $this->supportsExecutionTimeout = false;
        }

        $serverVersion = sprintf(
            '%d.%d.%d',
            (int) $matches[1],
            (int) $matches[2],
            (int) $matches[3]
        );

        return $this->supportsExecutionTimeout =
            version_compare($serverVersion, '5.7.4', '>=');
    }
}
