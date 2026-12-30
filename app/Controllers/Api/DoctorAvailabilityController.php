<?php

namespace App\Controllers\Api;

use App\Controllers\BaseController;
use App\Services\DoctorAvailabilityService;
use CodeIgniter\HTTP\ResponseInterface;
use InvalidArgumentException;
use DomainException;
use RuntimeException;
use Throwable;

class DoctorAvailabilityController extends BaseController
{
    private ?DoctorAvailabilityService $availabilityService = null;

    /**
     * Get the availability service.
     */
    private function availability(): DoctorAvailabilityService
    {
        return $this->availabilityService
            ??= new DoctorAvailabilityService();
    }

    /**
     * Get authenticated user ID from AuthenticationFilter.
     */
    private function authenticatedUserId(): int
    {
        $userId = $this->request->getServer(
            'AUTHENTICATED_USER_ID'
        );

        if (
            !is_numeric($userId)
            || (int) $userId <= 0
        ) {
            throw new DomainException(
                'Authenticated user information is unavailable.'
            );
        }

        return (int) $userId;
    }

    /**
     * Validate doctor profile ID.
     */
    private function validateDoctorProfileId(string $id): int
    {
        if (!ctype_digit($id) || (int) $id <= 0) {
            throw new InvalidArgumentException(
                'Invalid doctor profile ID.'
            );
        }

        return (int) $id;
    }

    /**
     * Standard success response.
     */
    private function successResponse(
        mixed $data,
        string $message = 'Request completed successfully.',
        int $statusCode = 200
    ): ResponseInterface {
        return $this->response
            ->setStatusCode($statusCode)
            ->setJSON([
                'success' => true,
                'message' => $message,
                'data' => $data,
            ]);
    }

    /**
     * Standard error response.
     */
    private function errorResponse(
        string $message,
        int $statusCode
    ): ResponseInterface {
        return $this->response
            ->setStatusCode($statusCode)
            ->setJSON([
                'success' => false,
                'message' => $message,
                'data' => null,
            ]);
    }

    /**
     * Handle controller exceptions consistently.
     */
    private function handleException(Throwable $e): ResponseInterface
    {
        if ($e instanceof InvalidArgumentException) {
            return $this->errorResponse(
                $e->getMessage(),
                422
            );
        }

        if ($e instanceof DomainException) {
            return $this->errorResponse(
                $e->getMessage(),
                403
            );
        }

        if ($e instanceof RuntimeException) {
            log_message(
                'error',
                'Doctor availability operation failed: {message}',
                ['message' => $e->getMessage()]
            );

            return $this->errorResponse(
                'Unable to complete the availability operation.',
                500
            );
        }

        log_message(
            'error',
            'Unexpected doctor availability error: {message}',
            ['message' => $e->getMessage()]
        );

        return $this->errorResponse(
            'An unexpected error occurred.',
            500
        );
    }

    /**
     * PUT /api/v1/doctors/{id}/availability/settings
     */
    public function saveSettings(string $id): ResponseInterface
    {
        try {
            $doctorProfileId = $this->validateDoctorProfileId($id);
            $actorUserId = $this->authenticatedUserId();

            $data = $this->request->getJSON(true);

            if (!is_array($data)) {
                throw new InvalidArgumentException(
                    'Invalid JSON request body.'
                );
            }

            $result = $this->availability()->saveSettings(
                $doctorProfileId,
                $actorUserId,
                $data
            );

            return $this->successResponse(
                $result,
                'Doctor availability settings saved successfully.'
            );

        } catch (Throwable $e) {
            return $this->handleException($e);
        }
    }

    /**
     * GET /api/v1/doctors/{id}/availability/settings
     */
    public function getSettings(string $id): ResponseInterface
    {
        try {
            $doctorProfileId = $this->validateDoctorProfileId($id);
            $actorUserId = $this->authenticatedUserId();

            $result = $this->availability()->getSettings(
                $doctorProfileId,
                $actorUserId
            );

            return $this->successResponse(
                $result,
                'Doctor availability settings retrieved successfully.'
            );

        } catch (Throwable $e) {
            return $this->handleException($e);
        }
    }

    /**
     * PUT /api/v1/doctors/{id}/availability/weekly
     */
    public function replaceWeeklyAvailability(
        string $id
    ): ResponseInterface {
        try {
            $doctorProfileId = $this->validateDoctorProfileId($id);
            $actorUserId = $this->authenticatedUserId();

            $data = $this->request->getJSON(true);

            if (
                !is_array($data)
                || !isset($data['periods'])
                || !is_array($data['periods'])
            ) {
                throw new InvalidArgumentException(
                    'The periods field must be an array.'
                );
            }

            $result = $this->availability()->replaceWeeklyAvailability(
                $doctorProfileId,
                $actorUserId,
                $data['periods']
            );

            return $this->successResponse(
                $result,
                'Weekly availability replaced successfully.'
            );

        } catch (Throwable $e) {
            return $this->handleException($e);
        }
    }

    /**
     * GET /api/v1/doctors/{id}/availability/weekly
     */
    public function getWeeklyAvailability(
        string $id
    ): ResponseInterface {
        try {
            $doctorProfileId = $this->validateDoctorProfileId($id);
            $actorUserId = $this->authenticatedUserId();

            $result = $this->availability()->getWeeklyAvailability(
                $doctorProfileId,
                $actorUserId
            );

            return $this->successResponse(
                $result,
                'Weekly availability retrieved successfully.'
            );

        } catch (Throwable $e) {
            return $this->handleException($e);
        }
    }

    /**
     * PUT /api/v1/doctors/{id}/availability/exceptions/{date}
     */
    public function replaceDateExceptions(
        string $id,
        string $date
    ): ResponseInterface {
        try {
            $doctorProfileId = $this->validateDoctorProfileId($id);
            $actorUserId = $this->authenticatedUserId();

            $data = $this->request->getJSON(true);

            if (
                !is_array($data)
                || !isset($data['exceptions'])
                || !is_array($data['exceptions'])
            ) {
                throw new InvalidArgumentException(
                    'The exceptions field must be an array.'
                );
            }

            $result = $this->availability()->replaceDateExceptions(
                $doctorProfileId,
                $actorUserId,
                $date,
                $data['exceptions']
            );

            return $this->successResponse(
                $result,
                'Availability exceptions replaced successfully.'
            );

        } catch (Throwable $e) {
            return $this->handleException($e);
        }
    }

    /**
     * GET /api/v1/doctors/{id}/availability/exceptions/{date}
     */
    public function getDateExceptions(
        string $id,
        string $date
    ): ResponseInterface {
        try {
            $doctorProfileId = $this->validateDoctorProfileId($id);
            $actorUserId = $this->authenticatedUserId();

            $result = $this->availability()->getDateExceptions(
                $doctorProfileId,
                $actorUserId,
                $date
            );

            return $this->successResponse(
                $result,
                'Availability exceptions retrieved successfully.'
            );

        } catch (Throwable $e) {
            return $this->handleException($e);
        }
    }
}