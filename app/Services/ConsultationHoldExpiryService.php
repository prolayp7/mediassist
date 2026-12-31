<?php

namespace App\Services;

use CodeIgniter\Database\BaseConnection;
use Config\Database;
use RuntimeException;
use Stripe\Exception\ApiErrorException;
use Stripe\Exception\InvalidRequestException;
use Stripe\StripeClient;
use Throwable;

class ConsultationHoldExpiryService
{
    private BaseConnection $db;
    private ?StripeClient $stripeClient;

    public function __construct(
        ?BaseConnection $db = null,
        ?StripeClient $stripeClient = null
    ) {
        $this->db = $db ?? Database::connect();
        $this->stripeClient = $stripeClient;
    }

    /**
     * Expire old unpaid holds, leaving any unverified Stripe payment untouched.
     *
     * @return array{expired: int, deferred: int, failed: int}
     */
    public function expire(int $limit = 100): array
    {
        if ($limit < 1 || $limit > 1000) {
            throw new \InvalidArgumentException(
                'Expiry batch size must be between 1 and 1000.'
            );
        }

        $candidates = $this->db->query(
            "SELECT
                s.id AS slot_id,
                a.id AS appointment_id,
                p.id AS payment_id,
                p.status AS payment_status,
                p.stripe_payment_intent_id
            FROM availability_slots s
            INNER JOIN appointments a
                ON a.availability_slot_id = s.id
            INNER JOIN payments p
                ON p.appointment_id = a.id
            WHERE s.status = 'held'
                AND s.hold_expires_at <= UTC_TIMESTAMP()
                AND a.status = 'pending_payment'
                AND p.status <> 'succeeded'
            ORDER BY s.hold_expires_at ASC, s.id ASC
            LIMIT ?
            ",
            [$limit]
        );

        if ($candidates === false) {
            throw new RuntimeException(
                'Unable to find expired consultation holds.'
            );
        }

        $counts = ['expired' => 0, 'deferred' => 0, 'failed' => 0];

        foreach ($candidates->getResultArray() as $candidate) {
            try {
                $stripeStatus = $this->cancelStripeIntent($candidate);
                if ($stripeStatus === 'succeeded') {
                    $counts['deferred']++;
                    continue;
                }

                if ($this->expireLocalHold($candidate, $stripeStatus)) {
                    $counts['expired']++;
                } else {
                    $counts['deferred']++;
                }
            } catch (Throwable $e) {
                $counts['failed']++;
                log_message(
                    'error',
                    'Unable to expire consultation hold for appointment {appointmentId}: {message}',
                    [
                        'appointmentId' => $candidate['appointment_id'],
                        'message' => $e->getMessage(),
                    ]
                );
            }
        }

        return $counts;
    }

    /**
     * @return 'canceled'|'succeeded'|null
     */
    private function cancelStripeIntent(array $candidate): ?string
    {
        $intentId = $candidate['stripe_payment_intent_id'];
        if ($intentId === null || $intentId === '') {
            return null;
        }

        $paymentId = (int) $candidate['payment_id'];
        $stripe = $this->stripe();

        try {
            $intent = $stripe->paymentIntents->cancel(
                $intentId,
                [],
                ['idempotency_key' => 'expire-consultation-payment-' . $paymentId]
            );
        } catch (InvalidRequestException $e) {
            $intent = $stripe->paymentIntents->retrieve($intentId);
        } catch (ApiErrorException $e) {
            throw new RuntimeException(
                'Stripe could not safely cancel the expired payment intent.',
                0,
                $e
            );
        }

        if ($intent->status === 'succeeded') {
            return 'succeeded';
        }

        if ($intent->status !== 'canceled') {
            throw new RuntimeException(
                'Stripe payment intent is not canceled; the hold was retained.'
            );
        }

        return 'canceled';
    }

    private function expireLocalHold(
        array $candidate,
        ?string $stripeStatus
    ): bool {
        if (!$this->db->transBegin()) {
            throw new RuntimeException(
                'Unable to begin expired-hold transaction.'
            );
        }

        try {
            $locked = $this->db->query(
                'SELECT
                    s.status AS slot_status,
                    s.hold_expires_at,
                    a.status AS appointment_status,
                    p.status AS payment_status
                FROM payments p
                INNER JOIN appointments a
                    ON a.id = p.appointment_id
                INNER JOIN availability_slots s
                    ON s.id = a.availability_slot_id
                WHERE s.id = ? AND a.id = ? AND p.id = ?
                LIMIT 1
                FOR UPDATE',
                [
                    (int) $candidate['slot_id'],
                    (int) $candidate['appointment_id'],
                    (int) $candidate['payment_id'],
                ]
            )->getRowArray();

            if (
                $locked === null
                || $locked['slot_status'] !== 'held'
                || $locked['appointment_status'] !== 'pending_payment'
                || $locked['hold_expires_at'] === null
                || strtotime($locked['hold_expires_at'] . ' UTC') > time()
                || $locked['payment_status'] === 'succeeded'
                || $stripeStatus === 'succeeded'
            ) {
                if (!$this->db->transCommit()) {
                    throw new RuntimeException(
                        'Unable to finish checking the expired consultation hold.'
                    );
                }

                return false;
            }

            $slotUpdated = $this->db->query(
                "UPDATE availability_slots
                SET status = 'available',
                    hold_expires_at = NULL,
                    updated_at = UTC_TIMESTAMP()
                WHERE id = ? AND status = 'held'
                    AND hold_expires_at <= UTC_TIMESTAMP()",
                [(int) $candidate['slot_id']]
            );
            if ($slotUpdated === false || $this->db->affectedRows() !== 1) {
                throw new RuntimeException(
                    'The expired availability hold could not be released.'
                );
            }

            $appointmentUpdated = $this->db->query(
                "UPDATE appointments
                SET status = 'expired', updated_at = UTC_TIMESTAMP()
                WHERE id = ? AND status = 'pending_payment'",
                [(int) $candidate['appointment_id']]
            );
            if (
                $appointmentUpdated === false
                || $this->db->affectedRows() !== 1
            ) {
                throw new RuntimeException(
                    'The pending consultation could not be expired.'
                );
            }

            if ($candidate['payment_id'] !== null) {
                $paymentUpdated = $this->db->query(
                    "UPDATE payments
                    SET status = 'cancelled', updated_at = UTC_TIMESTAMP()
                    WHERE id = ?
                        AND status NOT IN ('succeeded', 'refunded')",
                    [(int) $candidate['payment_id']]
                );
                if ($paymentUpdated === false) {
                    throw new RuntimeException(
                        'The unpaid consultation payment could not be canceled locally.'
                    );
                }
            }

            if (!$this->db->transCommit()) {
                throw new RuntimeException(
                    'Unable to commit expired consultation hold.'
                );
            }

            return true;
        } catch (Throwable $e) {
            $this->db->transRollback();
            throw $e;
        }
    }

    private function stripe(): StripeClient
    {
        if ($this->stripeClient !== null) {
            return $this->stripeClient;
        }

        $secretKey = env('STRIPE_SECRET_KEY');
        if (
            !is_string($secretKey)
            || !str_starts_with($secretKey, 'sk_test_')
        ) {
            throw new RuntimeException(
                'Stripe test secret key is not configured.'
            );
        }

        return $this->stripeClient = new StripeClient($secretKey);
    }
}
