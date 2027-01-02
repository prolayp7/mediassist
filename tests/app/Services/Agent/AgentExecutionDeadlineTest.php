<?php

namespace Tests\App\Services\Agent;

use App\Database\AgentMySQLi\Connection as AgentMySQLiConnection;
use App\Services\Agent\AgentDatabaseDeadlineScope;
use App\Services\Agent\AgentDatabaseTimeoutException;
use App\Services\Agent\AgentExecutionDeadline;
use App\Services\Agent\AgentToolException;
use CodeIgniter\Test\CIUnitTestCase;
use Config\Database as DatabaseConfig;

final class AgentExecutionDeadlineTest extends CIUnitTestCase
{
    public function testToolDeadlineUsesTheEarlierRunOrToolDeadline(): void
    {
        $now = 10.0;
        $clock = static function () use (&$now): float {
            return $now;
        };

        $deadline = AgentExecutionDeadline::forTool(12.0, 5, $clock);
        $this->assertSame(12.0, $deadline->deadlineAt());
        $this->assertSame(2.0, $deadline->remainingSeconds());

        $now = 11.25;
        $this->assertSame(750, $deadline->remainingMilliseconds());
    }

    public function testExpiredAndSubsequentToolDeadlinesKeepTheRunDeadline(): void
    {
        $now = 0.0;
        $clock = static function () use (&$now): float {
            return $now;
        };

        $first = AgentExecutionDeadline::forTool(7.0, 5, $clock);
        $this->assertSame(5.0, $first->deadlineAt());

        $now = 4.0;
        $second = AgentExecutionDeadline::forTool(7.0, 5, $clock);
        $this->assertSame(7.0, $second->deadlineAt());
        $this->assertSame(1.0, $first->remainingSeconds());

        $now = 7.0;
        $this->assertTrue($second->isExceeded());
        try {
            $second->assertActive();
            $this->fail('An expired deadline must reject further work.');
        } catch (AgentToolException $exception) {
            $this->assertSame(
                AgentToolException::TOOL_TIMEOUT,
                $exception->category()
            );
        }
    }

    public function testMysqlNativeTimeoutInterruptsASelectAndRestoresSessionState(): void
    {
        $db = $this->createAgentDatabaseConnection();
        $scope = new AgentDatabaseDeadlineScope($db);
        $originalTimeout = (int) $db->query(
            'SELECT @@SESSION.max_execution_time AS timeout_ms'
        )->getRowArray()['timeout_ms'];

        try {
            $scope->run(
                AgentExecutionDeadline::forTool(
                    hrtime(true) / 1_000_000_000 + 1.0,
                    5
                ),
                static fn () => $db->query('SELECT 1 AS value')
            );

            $restoredTimeout = (int) $db->query(
                'SELECT @@SESSION.max_execution_time AS timeout_ms'
            )->getRowArray()['timeout_ms'];
            $this->assertSame($originalTimeout, $restoredTimeout);

            $returnedResult = false;
            try {
                $scope->run(
                    AgentExecutionDeadline::forTool(
                        hrtime(true) / 1_000_000_000 + 0.15,
                        5
                    ),
                    static function () use ($db, &$returnedResult): mixed {
                        $result = $db->query(
                            'SELECT COUNT(*) AS row_count '
                            . 'FROM information_schema.columns a '
                            . 'CROSS JOIN information_schema.columns b '
                            . 'CROSS JOIN information_schema.columns c '
                            . 'CROSS JOIN information_schema.columns d'
                        );
                        $returnedResult = true;

                        return $result;
                    }
                );
                $this->fail('The native statement timeout should interrupt the SELECT.');
            } catch (AgentDatabaseTimeoutException $exception) {
                $this->assertSame(
                    AgentToolException::TOOL_TIMEOUT,
                    $exception->category()
                );
                $this->assertFalse($returnedResult);
            }

            $restoredTimeout = (int) $db->query(
                'SELECT @@SESSION.max_execution_time AS timeout_ms'
            )->getRowArray()['timeout_ms'];
            $this->assertSame($originalTimeout, $restoredTimeout);
            $this->assertSame(
                1,
                (int) $db->query('SELECT 1 AS value')->getRowArray()['value']
            );

            $this->assertTrue($db->transBegin());
            try {
                $operationStarted = false;
                try {
                    $scope->run(
                        AgentExecutionDeadline::forTool(
                            hrtime(true) / 1_000_000_000 + 1.0,
                            5
                        ),
                        static function () use (&$operationStarted): void {
                            $operationStarted = true;
                        }
                    );
                    $this->fail(
                        'Deadline scope must reject an active transaction.'
                    );
                } catch (\LogicException) {
                    $this->assertFalse($operationStarted);
                }
            } finally {
                $db->transRollback();
            }
        } finally {
            $db->close();
        }
    }

    private function createAgentDatabaseConnection(): AgentMySQLiConnection
    {
        $databaseConfig = config(DatabaseConfig::class);
        $parameters = $databaseConfig->default;
        $parameters['DBDriver'] = 'App\\Database\\AgentMySQLi';
        $parameters['pConnect'] = false;

        try {
            $connection = \Config\Database::connect($parameters, false);
            if (! $connection instanceof AgentMySQLiConnection) {
                $this->fail('The configured database did not load the agent driver.');
            }

            $connection->initialize();

            return $connection;
        } catch (\Throwable) {
            $this->markTestSkipped(
                'The runtime MySQL database is unavailable for integration verification.'
            );
        }
    }
}
