<?php

namespace App\Controllers\Api;

use App\Controllers\BaseController;
use App\Services\StripePaymentService;
use CodeIgniter\HTTP\ResponseInterface;
use DomainException;
use RuntimeException;
use Throwable;

class PaymentController extends BaseController
{
    private StripePaymentService $stripePaymentService;

    public function __construct()
    {
        $this->stripePaymentService = new StripePaymentService();
    }

    /**
     * Retrieve checkout details for an authenticated patient's appointment.
     */
    public function appointmentCheckout(int $appointmentId): ResponseInterface
    {
        try {
            $actorUserId = (int) $this->request->getServer(
                'AUTHENTICATED_USER_ID'
            );

            if ($actorUserId <= 0) {
                return $this->response
                    ->setStatusCode(401)
                    ->setJSON([
                        'success' => false,
                        'message' => 'Authentication is required.',
                    ]);
            }

            $checkout = $this->stripePaymentService->getCheckoutDetails(
                $appointmentId,
                $actorUserId
            );

            return $this->response
                ->setStatusCode(200)
                ->setJSON([
                    'success' => true,
                    'message' => 'Checkout details retrieved successfully.',
                    'data' => $checkout,
                ]);

        } catch (DomainException $e) {
            return $this->response
                ->setStatusCode(422)
                ->setJSON([
                    'success' => false,
                    'message' => $e->getMessage(),
                ]);

        } catch (RuntimeException $e) {
            log_message(
                'error',
                'Appointment checkout failed: {message}',
                ['message' => $e->getMessage()]
            );

            return $this->response
                ->setStatusCode(500)
                ->setJSON([
                    'success' => false,
                    'message' => 'Unable to initialize checkout. Please try again.',
                ]);

        } catch (Throwable $e) {
            log_message(
                'error',
                'Unexpected appointment checkout error: {exception}',
                ['exception' => get_class($e)]
            );

            return $this->response
                ->setStatusCode(500)
                ->setJSON([
                    'success' => false,
                    'message' => 'An unexpected error occurred.',
                ]);
        }
    }
}