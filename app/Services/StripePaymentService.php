<?php

namespace App\Services;

use App\Models\PaymentModel;
use CodeIgniter\Database\BaseConnection;
use Config\Database;
use DomainException;
use RuntimeException;
use Stripe\Exception\{ApiErrorException,InvalidRequestException};
use Stripe\StripeClient;
use Throwable;

class StripePaymentService
{
    private BaseConnection $db;
    private PaymentModel $paymentModel;
    private ?StripeClient $stripeClient;

    public function __construct(
        ?BaseConnection $db = null,
        ?PaymentModel $paymentModel = null,
        ?StripeClient $stripeClient = null
    ) {
        $this->db = $db ?? Database::connect();
        $this->paymentModel = $paymentModel ?? new PaymentModel($this->db);
        $this->stripeClient = $stripeClient;
    }

    /**
     * Create or retrieve the idempotent PaymentIntent for a patient's payment.
     *
     * The amount and currency always come from the persisted payment row.
     */
    public function createPaymentIntent(
        int $paymentId,
        int $actorUserId
    ): array {
        if ($paymentId <= 0 || $actorUserId <= 0) {
            throw new DomainException('Invalid payment request.');
        }

        $payment = $this->db->query(
            'SELECT
                p.*,
                a.appointment_number,
                a.status AS appointment_status,
                a.availability_slot_id,
                pp.user_id AS patient_user_id,
                s.status AS slot_status,
                s.hold_expires_at
            FROM payments p
            INNER JOIN appointments a ON a.id = p.appointment_id
            INNER JOIN patient_profiles pp
                ON pp.id = a.patient_profile_id
            INNER JOIN availability_slots s
                ON s.id = a.availability_slot_id
            WHERE p.id = ?
            LIMIT 1',
            [$paymentId]
        )->getRowArray();

        if (
            $payment === null
            || (int) $payment['patient_user_id'] !== $actorUserId
        ) {
            throw new DomainException('Payment not found.');
        }

        if (
            $payment['appointment_status'] !== 'pending_payment'
            || $payment['slot_status'] !== 'held'
            || $payment['hold_expires_at'] === null
            || strtotime($payment['hold_expires_at'] . ' UTC') <= time()
        ) {
            throw new DomainException(
                'This payment hold has expired. Choose an available slot again.'
            );
        }

        if (in_array(
            $payment['status'],
            [
                PaymentModel::STATUS_SUCCEEDED,
                PaymentModel::STATUS_REFUNDED,
            ],
            true
        )) {
            throw new DomainException(
                'This payment can no longer be started.'
            );
        }

        $publishableKey = env('STRIPE_PUBLISHABLE_KEY');
        if (
            !is_string($publishableKey)
            || !str_starts_with($publishableKey, 'pk_test_')
        ) {
            throw new RuntimeException(
                'Stripe test publishable key is not configured.'
            );
        }

        $stripe = $this->stripe();
        $stripeIdempotencyKey = 'consultation-payment-' . $paymentId;

        try {
            $intent = $stripe->paymentIntents->create([
                'amount' => (int) $payment['amount_minor'],
                'currency' => strtolower($payment['currency']),
                'automatic_payment_methods' => [
                    'enabled' => true,
                ],
                'metadata' => [
                    'payment_id' => (string) $paymentId,
                    'appointment_id' => (string) $payment['appointment_id'],
                    'appointment_number' => (string) $payment['appointment_number'],
                ],
            ], [
                'idempotency_key' => $stripeIdempotencyKey,
            ]);
        } catch (ApiErrorException $e) {
            log_message(
                'error',
                'Stripe PaymentIntent creation failed for payment {paymentId}: {message}',
                [
                    'paymentId' => $paymentId,
                    'message' => $e->getMessage(),
                ]
            );

            throw new RuntimeException(
                'Unable to initialize payment with Stripe. Please try again.',
                0,
                $e
            );
        }

        if (
            !is_string($intent->client_secret)
            || $intent->client_secret === ''
        ) {
            throw new RuntimeException(
                'Stripe did not return a payment client secret.'
            );
        }

        $this->db->transBegin();
        $transactionRolledBack = false;

        try {
            $lockedPayment = $this->db->query(
                'SELECT
                    p.status AS payment_status,
                    a.status AS appointment_status,
                    s.status AS slot_status,
                    s.hold_expires_at
                FROM payments p
                INNER JOIN appointments a ON a.id = p.appointment_id
                INNER JOIN availability_slots s
                    ON s.id = a.availability_slot_id
                WHERE p.id = ?
                FOR UPDATE',
                [$paymentId]
            )->getRowArray();

            if (
                $lockedPayment === null
                || $lockedPayment['appointment_status'] !== 'pending_payment'
                || $lockedPayment['slot_status'] !== 'held'
                || $lockedPayment['hold_expires_at'] === null
                || strtotime($lockedPayment['hold_expires_at'] . ' UTC') <= time()
            ) {
                $this->db->transRollback();
                $transactionRolledBack = true;
                try {
                    $stripe->paymentIntents->cancel($intent->id, [], [
                        'idempotency_key' =>
                            'cancel-expired-consultation-payment-' . $paymentId,
                    ]);
                } catch (ApiErrorException $e) {
                    log_message(
                        'error',
                        'Unable to cancel expired Stripe PaymentIntent for payment {paymentId}: {message}',
                        [
                            'paymentId' => $paymentId,
                            'message' => $e->getMessage(),
                        ]
                    );
                }

                throw new DomainException(
                    'This payment hold expired before payment could start. Choose another slot.'
                );
            }

            $status = $this->localStatusForStripeIntent($intent->status);
            if (!$this->paymentModel->update($paymentId, [
                'stripe_payment_intent_id' => $intent->id,
                'status' => $status,
            ])) {
                throw new RuntimeException(
                    'Unable to save Stripe payment details.'
                );
            }

            if (!$this->db->transCommit()) {
                throw new RuntimeException(
                    'Unable to save Stripe payment details.'
                );
            }
        } catch (Throwable $e) {
            if (!$transactionRolledBack) {
                $this->db->transRollback();
            }
            throw $e;
        }

        return [
            'payment_id' => $paymentId,
            'payment_intent_id' => $intent->id,
            'client_secret' => $intent->client_secret,
            'publishable_key' => $publishableKey,
            'amount_minor' => (int) $payment['amount_minor'],
            'currency' => strtoupper($payment['currency']),
            'status' => $this->localStatusForStripeIntent($intent->status),
            'hold_expires_at' => $payment['hold_expires_at'],
        ];
    }

    /**
     * Cancel an intent idempotently and return its authoritative Stripe status.
     */
    public function cancelPaymentIntent(
        int $paymentId,
        string $paymentIntentId
    ): string {
        if ($paymentId <= 0 || trim($paymentIntentId) === '') {
            throw new DomainException('Invalid Stripe payment cancellation.');
        }

        $stripe = $this->stripe();
        try {
            $intent = $stripe->paymentIntents->cancel(
                $paymentIntentId,
                [],
                [
                    'idempotency_key' =>
                        'cancel-consultation-payment-' . $paymentId,
                ]
            );
        } catch (InvalidRequestException $e) {
            try {
                $intent = $stripe->paymentIntents->retrieve($paymentIntentId);
            } catch (ApiErrorException $retrieveError) {
                throw new RuntimeException(
                    'Unable to verify the Stripe payment intent status.',
                    0,
                    $retrieveError
                );
            }
        } catch (ApiErrorException $e) {
            throw new RuntimeException(
                'Unable to cancel the Stripe payment intent.',
                0,
                $e
            );
        }

        return (string) $intent->status;
    }


    /**
     * Retrieve secure checkout details for an authenticated patient's appointment.
     *
     * This method never creates a new PaymentIntent.
     *
     * @return array<string, mixed>
     */
    public function getCheckoutDetails(
        int $appointmentId,
        int $actorUserId
    ): array {
        if ($appointmentId <= 0 || $actorUserId <= 0) {
            throw new DomainException('Invalid checkout request.');
        }

        // Verify appointment ownership and payment eligibility.
        $payment = $this->db->query(
            'SELECT
                p.id AS payment_id,
                p.provider,
                p.stripe_payment_intent_id,
                p.amount_minor,
                p.currency,
                p.status AS payment_status,
                a.id AS appointment_id,
                a.appointment_number,
                a.status AS appointment_status,
                pp.user_id AS patient_user_id,
                s.status AS slot_status,
                s.hold_expires_at
            FROM appointments a
            INNER JOIN patient_profiles pp
                ON pp.id = a.patient_profile_id
            INNER JOIN payments p
                ON p.appointment_id = a.id
            INNER JOIN availability_slots s
                ON s.id = a.availability_slot_id
            WHERE a.id = ?
            LIMIT 1',
            [$appointmentId]
        )->getRowArray();

        if (
            $payment === null
            || (int) $payment['patient_user_id'] !== $actorUserId
        ) {
            throw new DomainException('Appointment not found.');
        }

        if (
            $payment['appointment_status'] !== 'pending_payment'
            || $payment['slot_status'] !== 'held'
            || $payment['hold_expires_at'] === null
            || strtotime($payment['hold_expires_at'] . ' UTC') <= time()
        ) {
            throw new DomainException(
                'This appointment payment hold has expired or is no longer available.'
            );
        }

        if (
            $payment['provider'] !== 'stripe'
            || !is_string($payment['stripe_payment_intent_id'])
            || trim($payment['stripe_payment_intent_id']) === ''
        ) {
            throw new DomainException(
                'No valid Stripe payment is available for this appointment.'
            );
        }

        if (in_array(
            $payment['payment_status'],
            [
                PaymentModel::STATUS_SUCCEEDED,
                PaymentModel::STATUS_REFUNDED,
                PaymentModel::STATUS_CANCELLED,
            ],
            true
        )) {
            throw new DomainException(
                'This payment can no longer be processed.'
            );
        }

        // Retrieve the existing PaymentIntent from Stripe.
        try {
            $intent = $this->stripe()->paymentIntents->retrieve(
                $payment['stripe_payment_intent_id']
            );
        } catch (ApiErrorException $e) {
            log_message(
                'error',
                'Stripe checkout retrieval failed for appointment {appointmentId}.',
                ['appointmentId' => $appointmentId]
            );

            throw new RuntimeException(
                'Unable to retrieve checkout details. Please try again.',
                0,
                $e
            );
        }

        // Verify that the PaymentIntent belongs to this exact payment.
        if (
            (int) $intent->amount !== (int) $payment['amount_minor']
            || strtolower((string) $intent->currency)
                !== strtolower((string) $payment['currency'])
            || (string) ($intent->metadata->payment_id ?? '')
                !== (string) $payment['payment_id']
            || (string) ($intent->metadata->appointment_id ?? '')
                !== (string) $appointmentId
        ) {
            throw new RuntimeException(
                'Stripe payment details could not be verified.'
            );
        }

        // Do not reopen completed, canceled or processing payments.
        if (!in_array(
            $intent->status,
            [
                'requires_payment_method',
                'requires_action',
                'requires_confirmation',
            ],
            true
        )) {
            throw new DomainException(
                'This payment is not currently available for checkout.'
            );
        }

        if (
            !is_string($intent->client_secret)
            || $intent->client_secret === ''
        ) {
            throw new RuntimeException(
                'Stripe checkout credentials are unavailable.'
            );
        }

        // Recheck the hold after the external Stripe request.
        $currentState = $this->db->query(
            'SELECT
                a.status AS appointment_status,
                s.status AS slot_status,
                s.hold_expires_at
            FROM appointments a
            INNER JOIN patient_profiles pp
                ON pp.id = a.patient_profile_id
            INNER JOIN availability_slots s
                ON s.id = a.availability_slot_id
            WHERE a.id = ?
                AND pp.user_id = ?
            LIMIT 1',
            [$appointmentId, $actorUserId]
        )->getRowArray();

        if (
            $currentState === null
            || $currentState['appointment_status'] !== 'pending_payment'
            || $currentState['slot_status'] !== 'held'
            || $currentState['hold_expires_at'] === null
            || strtotime($currentState['hold_expires_at'] . ' UTC') <= time()
        ) {
            throw new DomainException(
                'This appointment payment hold has expired. Choose another slot.'
            );
        }

        $publishableKey = env('STRIPE_PUBLISHABLE_KEY');

        if (
            !is_string($publishableKey)
            || !str_starts_with($publishableKey, 'pk_test_')
        ) {
            throw new RuntimeException(
                'Stripe test publishable key is not configured.'
            );
        }

        // Return only the information required by the trusted payment frontend.
        return [
            'appointment_id' => (int) $payment['appointment_id'],
            'appointment_number' => $payment['appointment_number'],
            'client_secret' => $intent->client_secret,
            'publishable_key' => $publishableKey,
            'amount_minor' => (int) $payment['amount_minor'],
            'currency' => strtoupper($payment['currency']),
            'status' => $this->localStatusForStripeIntent($intent->status),
            'hold_expires_at' => $currentState['hold_expires_at'],
        ];
    }

    /**
     * Create an idempotent full refund for the server-calculated amount.
     *
     * @return array{id: string, status: string, amount: int}
     */
    public function createRefund(
        int $paymentId,
        string $paymentIntentId,
        int $amountMinor
    ): array {
        if (
            $paymentId <= 0
            || trim($paymentIntentId) === ''
            || $amountMinor <= 0
        ) {
            throw new DomainException('Invalid consultation refund request.');
        }

        try {
            $refund = $this->stripe()->refunds->create([
                'payment_intent' => $paymentIntentId,
                'amount' => $amountMinor,
                'metadata' => [
                    'payment_id' => (string) $paymentId,
                ],
            ], [
                'idempotency_key' => 'consultation-refund-' . $paymentId,
            ]);
        } catch (ApiErrorException $e) {
            throw new RuntimeException(
                'Unable to create the Stripe consultation refund.',
                0,
                $e
            );
        }

        return [
            'id' => (string) $refund->id,
            'status' => (string) $refund->status,
            'amount' => (int) $refund->amount,
        ];
    }

    /**
     * Retrieve a PaymentIntent for reconciliation.
     *
     * @return array<string, mixed>
     */
    public function retrievePaymentIntent(string $paymentIntentId): array
    {
        if (trim($paymentIntentId) === '') {
            throw new DomainException('A Stripe PaymentIntent ID is required.');
        }

        try {
            return $this->stripe()->paymentIntents
                ->retrieve($paymentIntentId)
                ->toArray();
        } catch (ApiErrorException $e) {
            throw new RuntimeException(
                'Unable to retrieve the Stripe payment intent.',
                0,
                $e
            );
        }
    }

    /**
     * List Stripe refunds for a PaymentIntent during reconciliation.
     *
     * @return list<array<string, mixed>>
     */
    public function listRefunds(string $paymentIntentId): array
    {
        try {
            $refunds = $this->stripe()->refunds->all([
                'payment_intent' => $paymentIntentId,
                'limit' => 100,
            ]);
        } catch (ApiErrorException $e) {
            throw new RuntimeException(
                'Unable to retrieve Stripe refunds.',
                0,
                $e
            );
        }

        return array_map(
            static fn ($refund): array => $refund->toArray(),
            $refunds->data
        );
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

    private function localStatusForStripeIntent(?string $status): string
    {
        return match ($status) {
            'requires_payment_method' =>
                PaymentModel::STATUS_REQUIRES_PAYMENT_METHOD,
            'requires_action', 'requires_confirmation' =>
                PaymentModel::STATUS_REQUIRES_ACTION,
            'processing' =>
                PaymentModel::STATUS_PROCESSING,
            'succeeded' =>
                PaymentModel::STATUS_SUCCEEDED,
            'canceled' =>
                PaymentModel::STATUS_CANCELLED,
            default =>
                PaymentModel::STATUS_PENDING,
        };
    }
}
