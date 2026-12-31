<?php

namespace App\Commands;

use App\Services\PaymentReconciliationService;
use CodeIgniter\CLI\{BaseCommand,CLI};
use Throwable;

class ReconcileConsultationPayments extends BaseCommand
{
    protected $group = 'Consultations';
    protected $name = 'consultations:reconcile-payments';
    protected $description = 'Compare local consultation payments with Stripe.';
    protected $usage = 'consultations:reconcile-payments [limit]';
    protected $arguments = [
        'limit' => 'Maximum number of payments to check (1-1000; default 100).',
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
            $result = (new PaymentReconciliationService())->reconcile($limit);
        } catch (Throwable $e) {
            log_message(
                'error',
                'Consultation payment reconciliation failed: {message}',
                ['message' => $e->getMessage()]
            );
            CLI::error('Payment reconciliation failed; see application logs.');

            return EXIT_ERROR;
        }

        CLI::write(
            sprintf(
                'Checked: %d | matched: %d | mismatches: %d',
                $result['checked'],
                $result['matched'],
                count($result['mismatches'])
            )
        );

        foreach ($result['mismatches'] as $mismatch) {
            CLI::write(json_encode($mismatch, JSON_UNESCAPED_SLASHES));
        }

        return $result['mismatches'] === [] ? EXIT_SUCCESS : EXIT_ERROR;
    }
}
