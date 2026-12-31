<?php

namespace App\Commands;

use App\Services\ConsultationHoldExpiryService;
use CodeIgniter\CLI\{BaseCommand,CLI};
use Throwable;

class ExpireConsultationHolds extends BaseCommand
{
    protected $group = 'Consultations';
    protected $name = 'consultations:expire-holds';
    protected $description = 'Expire unpaid consultation holds and release their slots.';
    protected $usage = 'consultations:expire-holds [limit]';
    protected $arguments = [
        'limit' => 'Maximum number of expired holds to process (1-1000; default 100).',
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
            $result = (new ConsultationHoldExpiryService())->expire($limit);
        } catch (Throwable $e) {
            log_message(
                'error',
                'Consultation hold expiry command failed: {message}',
                ['message' => $e->getMessage()]
            );
            CLI::error('Consultation hold expiry failed; see application logs.');

            return EXIT_ERROR;
        }

        CLI::write(
            sprintf(
                'Expired: %d | deferred: %d | failed: %d',
                $result['expired'],
                $result['deferred'],
                $result['failed']
            )
        );

        return $result['failed'] > 0 ? EXIT_ERROR : EXIT_SUCCESS;
    }
}
