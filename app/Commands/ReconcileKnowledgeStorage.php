<?php

namespace App\Commands;

use App\Services\KnowledgeStorageReconciliationService;
use CodeIgniter\CLI\BaseCommand;
use CodeIgniter\CLI\CLI;
use Throwable;

class ReconcileKnowledgeStorage extends BaseCommand
{
    protected $group = 'Knowledge';
    protected $name = 'knowledge:reconcile-storage';
    protected $description = 'Reconcile incomplete private knowledge document storage operations.';
    protected $usage = 'knowledge:reconcile-storage [limit]';
    protected $arguments = [
        'limit' => 'Maximum number of operations to process (1-1000; default 100).',
    ];

    public function run(array $params)
    {
        $limit = isset($params[0]) ? filter_var(
            $params[0],
            FILTER_VALIDATE_INT,
            ['options' => ['min_range' => 1, 'max_range' => 1000]]
        ) : 100;

        if ($limit === false) {
            CLI::error(
                'Batch limit must be an integer between 1 and 1000.'
            );

            return EXIT_ERROR;
        }

        try {
            $result = (new KnowledgeStorageReconciliationService())
                ->reconcile($limit);
        } catch (Throwable) {
            CLI::error(
                'Knowledge storage reconciliation failed; see application logs.'
            );

            return EXIT_ERROR;
        }

        CLI::write(sprintf(
            'Processed: %d | recovered: %d | skipped: %d | failed: %d',
            $result['processed'],
            $result['recovered'],
            $result['skipped'],
            $result['failed']
        ));

        return $result['failed'] > 0 ? EXIT_ERROR : EXIT_SUCCESS;
    }
}
