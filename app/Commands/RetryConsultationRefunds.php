<?php

namespace App\Commands;

use App\Services\ConsultationCancellationService;
use CodeIgniter\CLI\{BaseCommand,CLI};
use Throwable;

class RetryConsultationRefunds extends BaseCommand
{
    protected $group = 'Consultations';
    protected $name = 'consultations:retry-refunds';
    protected $description = 'Retry idempotent Stripe refunds awaiting completion.';
    protected $usage = 'consultations:retry-refunds [limit]';
    protected $arguments = [
        'limit' => 'Maximum number of refunds to retry (1-1000; default 100).',
    ];

    public function run(array $params)
    {
        $limit = isset($params[0]) ? filter_var(
            $params[0],
            FILTER_VALIDATE_INT,
            ['options' => ['min_range' => 1, 'max_range' => 1000]]
        ) : 100;

        if ($limit === false) {
            CLI::error('Batch limit must be an integer between 1 and 1000.');

            return EXIT_ERROR;
        }

        try {
            $result = (new ConsultationCancellationService())
                ->retryPendingRefunds($limit);
        } catch (Throwable $e) {
            log_message(
                'error',
                'Consultation refund retry command failed: {message}',
                ['message' => $e->getMessage()]
            );
            CLI::error('Refund retry failed; see application logs.');

            return EXIT_ERROR;
        }

        CLI::write(
            sprintf(
                'Retried: %d | refunded: %d | pending: %d | failed: %d',
                $result['retried'],
                $result['refunded'],
                $result['pending'],
                $result['failed']
            )
        );

        return $result['failed'] > 0 ? EXIT_ERROR : EXIT_SUCCESS;
    }
}
