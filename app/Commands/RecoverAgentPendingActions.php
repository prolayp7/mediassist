<?php

namespace App\Commands;

use App\Services\Agent\AgentPendingActionService;
use CodeIgniter\CLI\{BaseCommand, CLI};
use Throwable;

class RecoverAgentPendingActions extends BaseCommand
{
    protected $group = 'Agent';
    protected $name = 'agent:pending-actions:recover';
    protected $description =
        'Mark expired pending-action execution leases as failed or requiring reconciliation.';
    protected $usage = 'agent:pending-actions:recover [limit]';
    protected $arguments = [
        'limit' => 'Maximum number of expired execution leases to inspect (1-1000; default 100).',
    ];

    public function run(array $params)
    {
        $limit = isset($params[0])
            ? filter_var(
                $params[0],
                FILTER_VALIDATE_INT,
                ['options' => ['min_range' => 1, 'max_range' => 1000]]
            )
            : 100;

        if ($limit === false) {
            CLI::error('Batch limit must be an integer between 1 and 1000.');

            return EXIT_ERROR;
        }

        try {
            $result = (new AgentPendingActionService())
                ->recoverExpiredExecutions($limit);
        } catch (Throwable $exception) {
            log_message('error', 'Pending-action recovery failed.');
            CLI::error(
                'Pending-action recovery failed; see application logs.'
            );

            return EXIT_ERROR;
        }

        CLI::write(
            sprintf(
                'Checked: %d | proven not started: %d | reconciliation required: %d',
                $result['checked'],
                $result['not_started'],
                $result['reconciliation_required']
            )
        );

        return EXIT_SUCCESS;
    }
}
