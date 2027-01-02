<?php

namespace App\Services\Agent;

use CodeIgniter\Database\BaseConnection;
use LogicException;

final class AgentDatabaseDeadlineScope
{
    public function __construct(
        private readonly AgentDeadlineAwareDatabaseConnection $connection
    ) {
    }

    public function connection(): BaseConnection
    {
        return $this->connection->databaseConnection();
    }

    public function run(
        AgentExecutionDeadline $deadline,
        callable $operation
    ): mixed {
        $deadline->assertActive();
        $db = $this->connection->databaseConnection();

        if ($db->transDepth !== 0 || $db->pConnect) {
            throw new LogicException(
                'Agent database deadlines require an idle, non-persistent connection.'
            );
        }

        $this->connection->setAgentExecutionDeadline($deadline);
        try {
            $deadline->assertActive();

            return $operation();
        } finally {
            $this->connection->clearAgentExecutionDeadline();
        }
    }
}
