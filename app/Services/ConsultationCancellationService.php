<?php

namespace App\Services;

use App\Models\AppointmentModel;
use App\Models\PaymentModel;
use CodeIgniter\Database\BaseConnection;
use Config\Database;
use DateTimeImmutable;
use DateTimeZone;
use DomainException;
use RuntimeException;
use Throwable;

class ConsultationCancellationService
{
    private BaseConnection $db;
    private AppointmentService $appointmentService;
    private StripePaymentService $stripePaymentService;

    public function __construct(
        ?BaseConnection $db = null,
        ?AppointmentService $appointmentService = null,
        ?StripePaymentService $stripePaymentService = null
    ) {
        $this->db = $db ?? Database::connect();
        $this->appointmentService =
            $appointmentService ?? new AppointmentService($this->db);
        $this->stripePaymentService =
            $stripePaymentService ?? new StripePaymentService($this->db);
    }

    public function cancel(
        int $appointmentId,
        int $actorUserId,
        ?string $reason = null,
        array $context = []
    ): array {
        $this->appointmentService->authorizeCancellation(
            $appointmentId,
            $actorUserId
        );

        $record = $this->db->query(
            'SELECT
                a.id,
                a.status AS appointment_status,
                a.scheduled_start_at,
                p.id AS payment_id,
                p.status AS payment_status,
                p.amount_minor,
                p.stripe_payment_intent_id
            FROM appointments a
            LEFT JOIN payments p ON p.appointment_id = a.id
            WHERE a.id = ?
            ORDER BY p.id DESC
            LIMIT 1',
            [$appointmentId]
        )->getRowArray();

        if ($record === null) {
            throw new DomainException('Appointment not found.');
        }

        $paymentId = $record['payment_id'] === null
            ? null
            : (int) $record['payment_id'];
        $paymentIntentId = $record['stripe_payment_intent_id'];
        $paymentStatus = $record['payment_status'];

        if (
            $paymentId !== null
            && $paymentIntentId !== null
            && $paymentIntentId !== ''
            && !in_array(
                $paymentStatus,
                [
                    PaymentModel::STATUS_SUCCEEDED,
                    PaymentModel::STATUS_REFUND_PENDING,
                    PaymentModel::STATUS_REFUNDED,
                ],
                true
            )
        ) {
            $intentStatus = $this->stripePaymentService
                ->cancelPaymentIntent($paymentId, $paymentIntentId);

            if ($intentStatus === 'succeeded') {
                throw new DomainException(
                    'Payment is already complete. Refresh the appointment and retry cancellation.'
                );
            }
            if ($intentStatus !== 'canceled') {
                throw new RuntimeException(
                    'Payment is still processing; cancellation was not applied.'
                );
            }

            $this->markPaymentCancelled($paymentId);
        }

        $appointment = $this->appointmentService->changeAppointmentStatus(
            $appointmentId,
            $actorUserId,
            AppointmentModel::STATUS_CANCELLED,
            $reason,
            $context
        );

        if (
            $paymentId === null
            || $paymentStatus !== PaymentModel::STATUS_SUCCEEDED
        ) {
            $appointment['payment_refund'] = [
                'status' => 'not_applicable',
                'message' => 'No completed payment is eligible for a refund.',
            ];

            return $appointment;
        }

        if (!CancellationRefundPolicy::isEligible(
            $record['scheduled_start_at'],
            new DateTimeImmutable('now', new DateTimeZone('UTC'))
        )) {
            $appointment['payment_refund'] = [
                'status' => 'not_eligible',
                'message' => 'Cancellations made less than 24 hours before the appointment are not refundable.',
            ];

            return $appointment;
        }

        $appointment['payment_refund'] = $this->refund(
            $appointmentId,
            $paymentId,
            $paymentIntentId,
            (int) $record['amount_minor']
        );
        if (
            $appointment['payment_refund']['status']
                === PaymentModel::STATUS_REFUNDED
        ) {
            $appointment['status'] = AppointmentModel::STATUS_REFUNDED;
        }

        return $appointment;
    }

    /**
     * Retry a persisted refund request using the same Stripe idempotency key.
     *
     * @return array{status: string, message: string}
     */
    public function retryRefund(int $paymentId): array
    {
        $payment = $this->db->query(
            'SELECT
                p.id,
                p.appointment_id,
                p.amount_minor,
                p.stripe_payment_intent_id,
                p.status
            FROM payments p
            WHERE p.id = ?
            LIMIT 1',
            [$paymentId]
        )->getRowArray();

        if (
            $payment === null
            || $payment['status'] !== PaymentModel::STATUS_REFUND_PENDING
            || $payment['stripe_payment_intent_id'] === null
        ) {
            return [
                'status' => 'skipped',
                'message' => 'Payment is not awaiting a Stripe refund.',
            ];
        }

        return $this->refund(
            (int) $payment['appointment_id'],
            (int) $payment['id'],
            $payment['stripe_payment_intent_id'],
            (int) $payment['amount_minor']
        );
    }

    /**
     * Retry persisted refunds in bounded batches.
     *
     * @return array{retried: int, refunded: int, pending: int, failed: int}
     */
    public function retryPendingRefunds(int $limit = 100): array
    {
        if ($limit < 1 || $limit > 1000) {
            throw new \InvalidArgumentException(
                'Refund batch size must be between 1 and 1000.'
            );
        }

        $query = $this->db->query(
            "SELECT id FROM payments
            WHERE status = ?
                AND stripe_payment_intent_id IS NOT NULL
            ORDER BY updated_at ASC, id ASC
            LIMIT ?",
            [PaymentModel::STATUS_REFUND_PENDING, $limit]
        );
        if ($query === false) {
            throw new RuntimeException(
                'Unable to load pending consultation refunds.'
            );
        }

        $counts = [
            'retried' => 0,
            'refunded' => 0,
            'pending' => 0,
            'failed' => 0,
        ];

        foreach ($query->getResultArray() as $row) {
            $counts['retried']++;
            try {
                $result = $this->retryRefund((int) $row['id']);
                if ($result['status'] === PaymentModel::STATUS_REFUNDED) {
                    $counts['refunded']++;
                } else {
                    $counts['pending']++;
                }
            } catch (Throwable $e) {
                $counts['failed']++;
                log_message(
                    'error',
                    'Unable to retry Stripe refund for payment {paymentId}: {message}',
                    [
                        'paymentId' => $row['id'],
                        'message' => $e->getMessage(),
                    ]
                );
            }
        }

        return $counts;
    }

    private function refund(
        int $appointmentId,
        int $paymentId,
        ?string $paymentIntentId,
        int $amountMinor
    ): array {
        if ($paymentIntentId === null || $paymentIntentId === '') {
            throw new RuntimeException(
                'A Stripe PaymentIntent is required to issue the refund.'
            );
        }

        if (!$this->db->transBegin()) {
            throw new RuntimeException(
                'Unable to begin consultation refund transaction.'
            );
        }
        try {
            $payment = $this->db->query(
                'SELECT status FROM payments WHERE id = ? FOR UPDATE',
                [$paymentId]
            )->getRowArray();

            if ($payment === null) {
                throw new RuntimeException(
                    'Payment record not found while preparing refund.'
                );
            }
            if ($payment['status'] === PaymentModel::STATUS_REFUNDED) {
                $this->db->transCommit();

                return [
                    'status' => 'refunded',
                    'message' => 'This payment has already been refunded.',
                ];
            }
            if (!in_array(
                $payment['status'],
                [
                    PaymentModel::STATUS_SUCCEEDED,
                    PaymentModel::STATUS_REFUND_PENDING,
                ],
                true
            )) {
                throw new DomainException(
                    'Only completed payments can be refunded.'
                );
            }

            $updated = $this->db->query(
                'UPDATE payments
                SET status = ?,
                    refund_requested_at = COALESCE(
                        refund_requested_at,
                        UTC_TIMESTAMP()
                    ),
                    updated_at = UTC_TIMESTAMP()
                WHERE id = ?',
                [PaymentModel::STATUS_REFUND_PENDING, $paymentId]
            );
            if ($updated === false) {
                throw new RuntimeException(
                    'Unable to persist refund request.'
                );
            }
            if (!$this->db->transCommit()) {
                throw new RuntimeException(
                    'Unable to persist refund request.'
                );
            }
        } catch (Throwable $e) {
            $this->db->transRollback();
            throw $e;
        }

        try {
            $refund = $this->stripePaymentService->createRefund(
                $paymentId,
                $paymentIntentId,
                $amountMinor
            );

            $status = match (true) {
                $refund['status'] === 'succeeded'
                    && $refund['amount'] === $amountMinor =>
                    PaymentModel::STATUS_REFUNDED,
                in_array($refund['status'], ['failed', 'canceled'], true) =>
                    PaymentModel::STATUS_REFUND_FAILED,
                default => PaymentModel::STATUS_REFUND_PENDING,
            };
            $this->persistStripeRefund(
                $appointmentId,
                $paymentId,
                $refund['id'],
                $refund['amount'],
                $status,
                $status === PaymentModel::STATUS_REFUND_FAILED
                    ? 'Stripe could not complete the refund.'
                    : null
            );

            return [
                'status' => $status,
                'message' => match ($status) {
                    PaymentModel::STATUS_REFUNDED =>
                        'The full payment has been refunded.',
                    PaymentModel::STATUS_REFUND_FAILED =>
                        'Stripe could not complete the refund. Contact support for assistance.',
                    default =>
                        'The refund is being processed by Stripe.',
                },
            ];
        } catch (Throwable $e) {
            log_message(
                'error',
                'Stripe refund remains pending for payment {paymentId}: {message}',
                [
                    'paymentId' => $paymentId,
                    'message' => $e->getMessage(),
                ]
            );

            return [
                'status' => PaymentModel::STATUS_REFUND_PENDING,
                'message' => 'Cancellation is complete; the refund is pending retry. See the payment status for updates.',
            ];
        }
    }

    private function persistStripeRefund(
        int $appointmentId,
        int $paymentId,
        string $refundId,
        int $amountMinor,
        string $status,
        ?string $failureMessage
    ): void {
        if (!$this->db->transBegin()) {
            throw new RuntimeException(
                'Unable to begin Stripe refund result transaction.'
            );
        }
        try {
            $paymentUpdate = $this->db->query(
                'UPDATE payments
                SET stripe_refund_id = ?,
                    refund_amount_minor = ?,
                    status = ?,
                    refunded_at = CASE
                        WHEN ? = ? THEN COALESCE(refunded_at, UTC_TIMESTAMP())
                        ELSE refunded_at
                    END,
                    failure_message = ?,
                    updated_at = UTC_TIMESTAMP()
                WHERE id = ?',
                [
                    $refundId,
                    $amountMinor,
                    $status,
                    $status,
                    PaymentModel::STATUS_REFUNDED,
                    $failureMessage,
                    $paymentId,
                ]
            );
            if ($paymentUpdate === false) {
                throw new RuntimeException(
                    'Unable to persist the Stripe refund result.'
                );
            }

            if ($status === PaymentModel::STATUS_REFUNDED) {
                $appointmentUpdate = $this->db->query(
                    'UPDATE appointments
                    SET status = ?, updated_at = UTC_TIMESTAMP()
                    WHERE id = ? AND status = ?',
                    [
                        AppointmentModel::STATUS_REFUNDED,
                        $appointmentId,
                        AppointmentModel::STATUS_CANCELLED,
                    ]
                );
                if ($appointmentUpdate === false) {
                    throw new RuntimeException(
                        'Unable to update the refunded appointment status.'
                    );
                }
            }

            if (!$this->db->transCommit()) {
                throw new RuntimeException(
                    'Unable to save Stripe refund result.'
                );
            }
        } catch (Throwable $e) {
            $this->db->transRollback();
            throw $e;
        }
    }

    private function markPaymentCancelled(int $paymentId): void
    {
        $result = $this->db->query(
            "UPDATE payments
            SET status = ?, updated_at = UTC_TIMESTAMP()
            WHERE id = ? AND status NOT IN ('succeeded', 'refunded')",
            [PaymentModel::STATUS_CANCELLED, $paymentId]
        );
        if ($result === false) {
            throw new RuntimeException(
                'Unable to update the canceled payment status.'
            );
        }
    }
}
