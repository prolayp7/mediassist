<?php

namespace App\Services\Agent;

use CodeIgniter\Database\BaseConnection;

interface AgentDeadlineAwareDatabaseConnection
{
    public function setAgentExecutionDeadline(
        AgentExecutionDeadline $deadline
    ): void;

    public function clearAgentExecutionDeadline(): void;

    public function databaseConnection(): BaseConnection;
}
