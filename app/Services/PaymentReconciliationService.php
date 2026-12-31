<?php

namespace App\Services;

use App\Models\PaymentModel;
use CodeIgniter\Database\BaseConnection;
use Config\Database;
use Throwable;

class PaymentReconciliationService
{
    private BaseConnection $db;
    private StripePaymentService $stripePaymentService;

    public function __construct(
        ?BaseConnection $db = null,
        ?StripePaymentService $stripePaymentService = null
    ) {
        $this->db = $db ?? Database::connect();
        $this->stripePaymentService =
            $stripePaymentService ?? new StripePaymentService($this->db);
    }

    /**
     * Compare recent and non-terminal local payments with Stripe.
     *
     * @return array{checked: int, matched: int, mismatches: list<array<string, mixed>>}
     */
    public function reconcile(int $limit = 100): array
    {
        if ($limit < 1 || $limit > 1000) {
            throw new \InvalidArgumentException(
                'Reconciliation batch size must be between 1 and 1000.'
            );
        }

        $query = $this->db->query(
            "SELECT
                p.id,
                p.appointment_id,
                p.stripe_payment_intent_id,
                p.amount_minor,
                p.currency,
                p.status,
                p.refund_amount_minor,
                p.stripe_refund_id,
                p.updated_at,
                a.status AS appointment_status
            FROM payments p
            INNER JOIN appointments a ON a.id = p.appointment_id
            WHERE p.stripe_payment_intent_id IS NOT NULL
                AND (
                    p.status IN (
                        'pending',
                        'requires_payment_method',
                        'requires_action',
                        'processing',
                        'refund_pending',
                        'refund_failed'
                    )
                    OR p.updated_at >= UTC_TIMESTAMP() - INTERVAL 1 DAY
                )
            ORDER BY p.updated_at ASC, p.id ASC
            LIMIT ?",
            [$limit]
        );

        if ($query === false) {
            throw new \RuntimeException(
                'Unable to load payments for reconciliation.'
            );
        }

        $mismatches = [];
        $checked = 0;

        foreach ($query->getResultArray() as $payment) {
            $checked++;
            try {
                $intent = $this->stripePaymentService
                    ->retrievePaymentIntent(
                        $payment['stripe_payment_intent_id']
                    );
                $reason = $this->compareIntent($payment, $intent);

                if ($reason === null) {
                    $reason = $this->compareRefunds($payment, $intent);
                }
                if (
                    $reason === null
                    && ($intent['status'] ?? null) === 'succeeded'
                    && !in_array(
                        $payment['appointment_status'],
                        ['confirmed', 'cancelled', 'refunded'],
                        true
                    )
                ) {
                    $reason = 'Stripe payment succeeded but the appointment is not confirmed or canceled.';
                }

                if ($reason !== null) {
                    $mismatches[] = $this->mismatch(
                        $payment,
                        $intent['status'] ?? 'unknown',
                        $reason
                    );
                }
            } catch (Throwable $e) {
                $mismatches[] = $this->mismatch(
                    $payment,
                    'unavailable',
                    'Stripe API check failed: ' . $e->getMessage()
                );
            }
        }

        return [
            'checked' => $checked,
            'matched' => $checked - count($mismatches),
            'mismatches' => $mismatches,
        ];
    }

    private function compareIntent(array $payment, array $intent): ?string
    {
        if (
            ($intent['object'] ?? null) !== 'payment_intent'
            || ($intent['id'] ?? null)
                !== $payment['stripe_payment_intent_id']
        ) {
            return 'Stripe returned a different payment intent.';
        }

        if (
            !is_numeric($intent['amount'] ?? null)
            || (int) $intent['amount'] !== (int) $payment['amount_minor']
            || strtolower((string) ($intent['currency'] ?? ''))
                !== strtolower((string) $payment['currency'])
        ) {
            return 'Stripe amount or currency differs from the local payment.';
        }

        $metadata = $intent['metadata'] ?? [];
        if (
            (string) ($metadata['payment_id'] ?? '')
                !== (string) $payment['id']
            || (string) ($metadata['appointment_id'] ?? '')
                !== (string) $payment['appointment_id']
        ) {
            return 'Stripe payment metadata differs from the local records.';
        }

        $stripeStatus = $intent['status'] ?? 'unknown';
        $expectedLocalStatuses = match ($stripeStatus) {
            'requires_payment_method' => [
                PaymentModel::STATUS_PENDING,
                PaymentModel::STATUS_REQUIRES_PAYMENT_METHOD,
            ],
            'requires_action', 'requires_confirmation' => [
                PaymentModel::STATUS_REQUIRES_ACTION,
                PaymentModel::STATUS_PENDING,
            ],
            'processing' => [
                PaymentModel::STATUS_PROCESSING,
                PaymentModel::STATUS_PENDING,
            ],
            'succeeded' => [
                PaymentModel::STATUS_SUCCEEDED,
                PaymentModel::STATUS_REFUND_PENDING,
                PaymentModel::STATUS_REFUNDED,
                PaymentModel::STATUS_REFUND_FAILED,
            ],
            'canceled' => [
                PaymentModel::STATUS_CANCELLED,
                PaymentModel::STATUS_PENDING,
                PaymentModel::STATUS_REQUIRES_PAYMENT_METHOD,
                PaymentModel::STATUS_REQUIRES_ACTION,
            ],
            default => [],
        };

        if (!in_array($payment['status'], $expectedLocalStatuses, true)) {
            return sprintf(
                'Stripe status "%s" conflicts with local status "%s".',
                $stripeStatus,
                $payment['status']
            );
        }

        if (
            $stripeStatus === 'succeeded'
            && (
                !is_numeric($intent['amount_received'] ?? null)
                || (int) $intent['amount_received']
                    !== (int) $payment['amount_minor']
            )
        ) {
            return 'Stripe reports a successful payment with a mismatched received amount.';
        }

        return null;
    }

    private function compareRefunds(array $payment, array $intent): ?string
    {
        if (!in_array(
            $payment['status'],
            [
                PaymentModel::STATUS_REFUND_PENDING,
                PaymentModel::STATUS_REFUND_FAILED,
                PaymentModel::STATUS_REFUNDED,
            ],
            true
        )) {
            return null;
        }

        $refunds = $this->stripePaymentService->listRefunds(
            $payment['stripe_payment_intent_id']
        );
        $successfulAmount = 0;
        $pendingAmount = 0;
        $failedAmount = 0;

        foreach ($refunds as $refund) {
            if (($refund['status'] ?? null) === 'succeeded') {
                $successfulAmount += (int) ($refund['amount'] ?? 0);
            } elseif (in_array(
                $refund['status'] ?? null,
                ['pending', 'requires_action'],
                true
            )) {
                $pendingAmount += (int) ($refund['amount'] ?? 0);
            } elseif (in_array(
                $refund['status'] ?? null,
                ['failed', 'canceled'],
                true
            )) {
                $failedAmount += (int) ($refund['amount'] ?? 0);
            }
        }

        if (
            $payment['status'] === PaymentModel::STATUS_REFUNDED
            && $successfulAmount < (int) $payment['amount_minor']
        ) {
            return 'Local payment is refunded but Stripe has not completed the full refund.';
        }

        if (
            $payment['status'] === PaymentModel::STATUS_REFUND_PENDING
            && $successfulAmount >= (int) $payment['amount_minor']
        ) {
            return 'Stripe completed the refund but the local payment is still pending.';
        }

        if (
            $payment['status'] === PaymentModel::STATUS_REFUND_PENDING
            && $successfulAmount + $pendingAmount
                < (int) $payment['amount_minor']
        ) {
            return 'Local refund is pending but Stripe has no matching full refund.';
        }

        if (
            $payment['status'] === PaymentModel::STATUS_REFUND_FAILED
            && (
                $successfulAmount > 0
                || $failedAmount < (int) $payment['amount_minor']
            )
        ) {
            return 'Local refund is marked failed but Stripe reports a successful refund.';
        }

        return null;
    }

    private function mismatch(
        array $payment,
        string $stripeStatus,
        string $reason
    ): array {
        return [
            'payment_id' => (int) $payment['id'],
            'appointment_id' => (int) $payment['appointment_id'],
            'payment_intent_id' => $payment['stripe_payment_intent_id'],
            'local_status' => $payment['status'],
            'stripe_status' => $stripeStatus,
            'amount_minor' => (int) $payment['amount_minor'],
            'currency' => strtoupper($payment['currency']),
            'reason' => $reason,
        ];
    }
}
