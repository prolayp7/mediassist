<?php

namespace App\Controllers\Api;

use App\Controllers\BaseController;
use App\Services\StripeWebhookService;
use CodeIgniter\HTTP\ResponseInterface;
use InvalidArgumentException;
use RuntimeException;
use Throwable;

class StripeWebhookController extends BaseController
{
    private StripeWebhookService $webhookService;

    public function __construct()
    {
        $this->webhookService = new StripeWebhookService();
    }

    /**
     * POST /api/v1/webhooks/stripe
     */
    public function receive(): ResponseInterface
    {
        try {
            $result = $this->webhookService->handle(
                $this->request->getBody(),
                $this->request->getHeaderLine('Stripe-Signature')
            );

            return $this->response->setJSON([
                'received' => true,
                'duplicate' => $result['duplicate'],
                'status' => $result['status'],
            ]);
        } catch (InvalidArgumentException $e) {
            log_message(
                'warning',
                'Rejected Stripe webhook: {message}',
                ['message' => $e->getMessage()]
            );

            return $this->response->setStatusCode(400)->setJSON([
                'received' => false,
                'message' => 'Invalid Stripe webhook signature or payload.',
            ]);
        } catch (RuntimeException $e) {
            log_message(
                'error',
                'Stripe webhook processing failed: {message}',
                ['message' => $e->getMessage()]
            );

            return $this->response->setStatusCode(500)->setJSON([
                'received' => false,
                'message' => 'Stripe webhook processing failed.',
            ]);
        } catch (Throwable $e) {
            log_message(
                'error',
                '[StripeWebhookController::receive] {message}',
                ['message' => $e->getMessage()]
            );

            return $this->response->setStatusCode(500)->setJSON([
                'received' => false,
                'message' => 'Stripe webhook processing failed.',
            ]);
        }
    }
}
