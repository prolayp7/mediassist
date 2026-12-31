<?php

namespace App\Controllers\Api;

use App\Controllers\BaseController;
use App\Services\PatientProfileService;
use App\Services\ProfilePictureService;
use CodeIgniter\HTTP\ResponseInterface;
use InvalidArgumentException;
use Mpdf\Mpdf;
use Mpdf\Output\Destination;
use RuntimeException;
use DomainException; //This ensures authorization failures return HTTP 403 instead of being reported as server errors.
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\{Settings,Spreadsheet};
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use Symfony\Component\Cache\Adapter\FilesystemAdapter;
use Symfony\Component\Cache\Psr16Cache;
use Throwable;

class PatientController extends BaseController
{
    private PatientProfileService $patientProfileService;
    private ProfilePictureService $profilePictureService;

    public function __construct()
    {
        $this->patientProfileService = new PatientProfileService();
        $this->profilePictureService = new ProfilePictureService();
    }

    /**
     * Server-side patient listing.
     *
     * GET /api/v1/patients
     */
    public function index(): ResponseInterface
    {
        try {
            $db = db_connect();

            // Pagination.
            $page = max(1, (int) $this->request->getGet('page'));

            $perPage = (int) ($this->request->getGet('perPage') ?? 10);
            $perPage = max(1, min($perPage, 100));

            $offset = ($page - 1) * $perPage;

            // Search.
            $search = trim((string) $this->request->getGet('search'));

            // Filters.
            $status = strtolower(
                trim((string) ($this->request->getGet('status') ?? 'active'))
            );

            $allowedStatuses = [
                'active',
                'inactive',
                'deleted',
                'all',
            ];

            if (! in_array($status, $allowedStatuses, true)) {
                return $this->errorResponse('Invalid status filter.', 422);
            }

            // Allowlisted sorting.
            $sortColumns = $this->patientSortColumns();

            $sort = (string) ($this->request->getGet('sort') ?? 'created_at');

            if (! array_key_exists($sort, $sortColumns)) {
                $sort = 'created_at';
            }

            $sortColumn = $sortColumns[$sort];

            $order = strtolower(
                (string) ($this->request->getGet('order') ?? 'desc')
            );

            if (! in_array($order, ['asc', 'desc'], true)) {
                $order = 'desc';
            }

            /*
            * Total records before applying filters.
            */
            $totalBuilder = $db->table('patient_profiles')
                ->join(
                    'users',
                    'users.id = patient_profiles.user_id',
                    'inner'
                );

            $totalResult = $totalBuilder
                ->select('COUNT(DISTINCT users.id) AS total', false)
                ->get()
                ->getRowArray();

            $recordsTotal = (int) ($totalResult['total'] ?? 0);

            /*
            * Total records after applying filters.
            */
            $filteredBuilder = $db->table('patient_profiles')
                ->join(
                    'users',
                    'users.id = patient_profiles.user_id',
                    'inner'
                );
            $this->applyPatientFilters($filteredBuilder, $search, $status);

            $filteredResult = $filteredBuilder
                ->select('COUNT(DISTINCT users.id) AS filtered_total', false)
                ->get()
                ->getRowArray();

            $recordsFiltered = (int) ($filteredResult['filtered_total'] ?? 0);

            /*
            * Retrieve only the requested page.
            */
            $dataBuilder = $this->buildPatientQuery($db);
            $this->applyPatientFilters($dataBuilder, $search, $status);

            $patients = $dataBuilder
                ->orderBy($sortColumn, $order)
                ->orderBy('users.id', 'DESC')
                ->limit($perPage, $offset)
                ->get()
                ->getResultArray();

            return $this->response->setJSON([
                'success' => true,
                'message' => 'Patients retrieved successfully.',
                'data'    => $patients,
                'meta'    => [
                    'pagination' => [
                        'current_page' => $page,
                        'per_page'     => $perPage,
                        'total'        => $recordsFiltered,
                        'total_pages'  => (int) ceil(
                            $recordsFiltered / $perPage
                        ),
                    ],
                    'recordsTotal'    => $recordsTotal,
                    'recordsFiltered' => $recordsFiltered,
                    'filters' => [
                        'search' => $search,
                        'status' => $status,
                        'sort'   => $sort,
                        'order'  => $order,
                    ],
                ],
            ]);

        } catch (Throwable $e) {
            log_message(
                'error',
                '[PatientController::index] ' . $e->getMessage()
            );

            return $this->errorResponse(
                'Unable to retrieve patients.',
                500
            );
        }
    }

    /**
     * Export all matching patients as a memory-cached Excel workbook.
     */
    public function exportExcel(): ResponseInterface
    {
        $temporaryFile = null;
        $spreadsheet = null;
        $cellCache = null;
        $cleanupScheduled = false;

        try {
            $filters = $this->patientExportFilters();
            $cacheDirectory = WRITEPATH . 'cache';

            if (
                ! is_dir($cacheDirectory)
                && ! mkdir($cacheDirectory, 0750, true)
                && ! is_dir($cacheDirectory)
            ) {
                throw new RuntimeException('Unable to prepare spreadsheet cache directory.');
            }

            $cachePool = new FilesystemAdapter(
                'patient_export_' . bin2hex(random_bytes(8)),
                0,
                $cacheDirectory
            );
            $cellCache = new Psr16Cache($cachePool);
            Settings::setCache($cellCache);

            $spreadsheet = new Spreadsheet();
            $sheet = $spreadsheet->getActiveSheet();
            $sheet->setTitle('Patients');

            $headers = [
                'Patient ID',
                'Patient',
                'Email',
                'Phone',
                'Date of Birth',
                'Gender',
                'Status',
                'Registered',
            ];
            $sheet->fromArray($headers, null, 'A1');
            $sheet->getStyle('A1:H1')->getFont()->setBold(true);
            $sheet->freezePane('A2');
            $sheet->setAutoFilter('A1:H1');

            $columnWidths = [
                'A' => 14,
                'B' => 28,
                'C' => 34,
                'D' => 20,
                'E' => 18,
                'F' => 14,
                'G' => 14,
                'H' => 22,
            ];
            foreach ($columnWidths as $column => $width) {
                $sheet->getColumnDimension($column)->setWidth($width);
            }

            $rowNumber = 2;

            foreach ($this->patientExportRows($filters) as $patient) {
                $values = [
                    $patient['user_id'] ?? '',
                    $patient['name'] ?? '',
                    $patient['email'] ?? '',
                    $patient['phone'] ?? '',
                    $patient['date_of_birth'] ?? '',
                    $patient['gender'] ?? '',
                    $this->exportPatientStatus($patient),
                    $patient['created_at'] ?? '',
                ];

                foreach ($values as $index => $value) {
                    $column = chr(ord('A') + $index);
                    $sheet->setCellValueExplicit(
                        $column . $rowNumber,
                        (string) $value,
                        DataType::TYPE_STRING
                    );
                }

                $rowNumber++;
            }

            $temporaryFile = $this->temporaryExportFile();
            $writer = new Xlsx($spreadsheet);
            $writer->setPreCalculateFormulas(false);
            $writer->save($temporaryFile);

            $spreadsheet->disconnectWorksheets();
            $spreadsheet = null;
            Settings::setCache(null);

            if (! $cellCache->clear()) {
                log_message('warning', 'Unable to clear the patient spreadsheet cell cache.');
            }
            $cellCache = null;

            $response = $this->downloadExport(
                $temporaryFile,
                'patients_' . date('Y-m-d_H-i-s') . '.xlsx',
                'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet'
            );
            $cleanupScheduled = true;

            return $response;
        } catch (DomainException $e) {
            return $this->errorResponse($e->getMessage(), 422);
        } catch (Throwable $e) {
            log_message('error', '[PatientController::exportExcel] ' . $e->getMessage());

            return $this->errorResponse('Unable to export patients to Excel.', 500);
        } finally {
            if ($spreadsheet instanceof Spreadsheet) {
                $spreadsheet->disconnectWorksheets();
            }
            Settings::setCache(null);

            if ($cellCache instanceof Psr16Cache) {
                try {
                    if (! $cellCache->clear()) {
                        log_message('warning', 'Unable to clear the patient spreadsheet cell cache.');
                    }
                } catch (Throwable $cleanupError) {
                    log_message(
                        'warning',
                        'Unable to clear the patient spreadsheet cell cache: '
                            . $cleanupError->getMessage()
                    );
                }
            }

            if (! $cleanupScheduled && is_string($temporaryFile) && is_file($temporaryFile)) {
                if (! unlink($temporaryFile)) {
                    log_message('warning', 'Unable to remove temporary patient export file.');
                }
            }
        }
    }

    /**
     * Export all matching patients as a chunk-rendered PDF.
     */
    public function exportPdf(): ResponseInterface
    {
        $temporaryFile = null;
        $cleanupScheduled = false;

        try {
            $filters = $this->patientExportFilters();
            $tempDirectory = WRITEPATH . 'cache/mpdf';

            if (
                ! is_dir($tempDirectory)
                && ! mkdir($tempDirectory, 0750, true)
                && ! is_dir($tempDirectory)
            ) {
                throw new RuntimeException('Unable to prepare PDF temporary directory.');
            }

            $pdf = new Mpdf([
                'format'  => 'A4-L',
                'mode'    => 'utf-8',
                'tempDir' => $tempDirectory,
            ]);
            $pdf->WriteHTML(
                '<style>
                    body { font-family: sans-serif; font-size: 9pt; }
                    h1 { font-size: 16pt; margin-bottom: 12px; }
                    table { border-collapse: collapse; width: 100%; }
                    th, td { border: 1px solid #bbb; padding: 5px; }
                    th { background-color: #e9ecef; }
                </style><h1>Patient Records</h1>'
            );

            $hasPatients = false;
            $batch = [];

            foreach ($this->patientExportRows($filters) as $patient) {
                $batch[] = $patient;

                if (count($batch) === 200) {
                    $pdf->WriteHTML($this->patientPdfTable($batch));
                    $batch = [];
                    $hasPatients = true;
                }
            }

            if ($batch !== []) {
                $pdf->WriteHTML($this->patientPdfTable($batch));
                $hasPatients = true;
            }

            if (! $hasPatients) {
                $pdf->WriteHTML('<p>No patients match the selected filters.</p>');
            }

            $temporaryFile = $this->temporaryExportFile();
            $pdf->Output($temporaryFile, Destination::FILE);

            $response = $this->downloadExport(
                $temporaryFile,
                'patients_' . date('Y-m-d_H-i-s') . '.pdf',
                'application/pdf'
            );
            $cleanupScheduled = true;

            return $response;
        } catch (DomainException $e) {
            return $this->errorResponse($e->getMessage(), 422);
        } catch (Throwable $e) {
            log_message('error', '[PatientController::exportPdf] ' . $e->getMessage());

            return $this->errorResponse('Unable to export patients to PDF.', 500);
        } finally {
            if (! $cleanupScheduled && is_string($temporaryFile) && is_file($temporaryFile)) {
                if (! unlink($temporaryFile)) {
                    log_message('warning', 'Unable to remove temporary patient export file.');
                }
            }
        }
    }

    public function softDelete(int $userId): ResponseInterface
    {
        return $this->changePatientDeletionState($userId, false);
    }

    public function restore(int $userId): ResponseInterface
    {
        return $this->changePatientDeletionState($userId, true);
    }

    /**
     * Serve a patient's profile picture from private application storage.
     */
    public function picture(int $userId): ResponseInterface
    {
        $profile = db_connect()
            ->table('patient_profiles')
            ->select('profile_picture')
            ->where('user_id', $userId)
            ->get()
            ->getRowArray();

        return $this->profilePictureResponse(
            $profile['profile_picture'] ?? null
        );
    }

    /**
     * Serve the authenticated patient's own profile picture.
     */
    public function myPicture(): ResponseInterface
    {
        $userId = $this->getActorUserId();
        if ($userId === null) {
            return $this->response->setStatusCode(401);
        }

        try {
            $this->patientProfileService
                ->getAuthenticatedPatientProfile($userId);

            $profile = db_connect()
                ->table('patient_profiles')
                ->select('profile_picture')
                ->where('user_id', $userId)
                ->get()
                ->getRowArray();

            return $this->profilePictureResponse(
                $profile['profile_picture'] ?? null
            );
        } catch (InvalidArgumentException $e) {
            return $this->errorResponse($e->getMessage(), 422);
        } catch (RuntimeException $e) {
            return $this->handleRuntimeException($e);
        } catch (DomainException $e) {
            return $this->errorResponse($e->getMessage(), 403);
        } catch (Throwable $e) {
            log_message(
                'error',
                '[PatientController::myPicture] ' . $e->getMessage()
            );

            return $this->errorResponse(
                'Unable to retrieve your profile picture.',
                500
            );
        }
    }

    /**
     * Upload or replace the authenticated patient's profile picture.
     */
    public function updateMyPicture(): ResponseInterface
    {
        $userId = $this->getActorUserId();
        if ($userId === null) {
            return $this->errorResponse(
                'Authentication is required.',
                401
            );
        }

        try {
            $profile = $this->patientProfileService
                ->getAuthenticatedPatientProfile($userId);
            $file = $this->request->getFile('profile_picture');

            if ($file === null || $file->getError() === UPLOAD_ERR_NO_FILE) {
                return $this->errorResponse(
                    'Choose a profile picture to upload.',
                    422
                );
            }

            $this->profilePictureService->replaceForProfile(
                'patient',
                (int) $profile['id'],
                $userId,
                $file,
                $this->request->getIPAddress(),
                $this->request->getUserAgent()->getAgentString()
            );

            return $this->response->setJSON([
                'success' => true,
                'message' => 'Profile picture updated successfully.',
                'data' => [
                    'has_profile_picture' => true,
                ],
            ]);
        } catch (InvalidArgumentException $e) {
            return $this->errorResponse($e->getMessage(), 422);
        } catch (RuntimeException $e) {
            return $this->handleRuntimeException($e);
        } catch (DomainException $e) {
            return $this->errorResponse($e->getMessage(), 403);
        } catch (Throwable $e) {
            log_message(
                'error',
                '[PatientController::updateMyPicture] ' . $e->getMessage()
            );

            return $this->errorResponse(
                'Unable to update your profile picture.',
                500
            );
        }
    }

    /**
     * Create a patient profile for an existing user.
     *
     * POST /api/v1/patients
     */
    public function create(): ResponseInterface
    {
        try {
            $data = $this->getJsonPayload();

            if ($data === null) {
                return $this->errorResponse(
                    'A valid JSON request body is required.',
                    400
                );
            }

            if (
                ! array_key_exists('user_id', $data)
                || filter_var(
                    $data['user_id'],
                    FILTER_VALIDATE_INT
                ) === false
                || (int) $data['user_id'] <= 0
            ) {
                return $this->errorResponse(
                    'A valid user_id is required.',
                    422
                );
            }

            $allowedFields = [
                'user_id',
                'date_of_birth',
                'gender',
                'emergency_contact_name',
                'emergency_contact_phone',
            ];

            if (! $this->hasOnlyAllowedFields($data, $allowedFields)) {
                return $this->errorResponse(
                    'Request contains unsupported fields.',
                    422
                );
            }

            if (
                !isset($data['user_id'])
                || !is_int($data['user_id'])
                || $data['user_id'] <= 0
            ) {
                return $this->errorResponse(
                    'A valid integer user_id is required.',
                    422
                );
            }

            $userId = (int) $data['user_id'];

            unset($data['user_id']);

            $profile = $this->patientProfileService->createProfile(
                $userId,
                $data,
                $this->getActorUserId(),
                $this->requestContext()
            );

            return $this->response
                ->setStatusCode(201)
                ->setJSON([
                    'success' => true,
                    'message' => 'Patient profile created successfully.',
                    'data'    => $profile,
                ]);

        } catch (InvalidArgumentException $e) {
            return $this->errorResponse(
                $e->getMessage(),
                422
            );

        } catch (RuntimeException $e) {
            return $this->handleRuntimeException($e);

        } catch (Throwable $e) {
            log_message(
                'error',
                '[PatientController::create] ' . $e->getMessage()
            );

            return $this->errorResponse(
                'Unable to create patient profile.',
                500
            );
        }
    }

    /**
     * Retrieve patient profile by profile ID.
     *
     * GET /api/v1/patients/{id}
     */
    public function show(int $id): ResponseInterface
    {
        try {
            if ($id <= 0) {
                return $this->errorResponse(
                    'Invalid patient profile ID.',
                    400
                );
            }

           $profile = $this->patientProfileService->getProfileById($id,$this->getActorUserId());

            return $this->response->setJSON([
                'success' => true,
                'message' => 'Patient profile retrieved successfully.',
                'data'    => $profile,
            ]);

        } catch (InvalidArgumentException $e) {
            return $this->errorResponse(
                $e->getMessage(),
                422
            );

        } catch (RuntimeException $e) {
            return $this->handleRuntimeException($e);

        } catch (DomainException $e) {
            return $this->errorResponse(
                $e->getMessage(),
                403
            );
        } catch (Throwable $e) {
            log_message(
                'error',
                '[PatientController::show] ' . $e->getMessage()
            );

            return $this->errorResponse(
                'Unable to retrieve patient profile.',
                500
            );
        }
    }

    /**
     * Update patient profile by profile ID.
     *
     * PUT /api/v1/patients/{id}
     */
    public function update(int $id): ResponseInterface
    {
        try {
            if ($id <= 0) {
                return $this->errorResponse(
                    'Invalid patient profile ID.',
                    400
                );
            }

            $data = $this->getJsonPayload();

            if ($data === null) {
                return $this->errorResponse(
                    'A valid JSON request body is required.',
                    400
                );
            }

            $allowedFields = [
                'date_of_birth',
                'gender',
                'emergency_contact_name',
                'emergency_contact_phone',
            ];

            if ($data === []) {
                return $this->errorResponse(
                    'At least one profile field is required.',
                    422
                );
            }

            if (! $this->hasOnlyAllowedFields($data, $allowedFields)) {
                return $this->errorResponse(
                    'Request contains unsupported fields.',
                    422
                );
            }

            $profile = $this->patientProfileService->updateProfile(
                $id,
                $data,
                $this->getActorUserId(),
                $this->requestContext()
            );

            return $this->response->setJSON([
                'success' => true,
                'message' => 'Patient profile updated successfully.',
                'data'    => $profile,
            ]);

        } catch (InvalidArgumentException $e) {
            return $this->errorResponse(
                $e->getMessage(),
                422
            );

        } catch (RuntimeException $e) {
            return $this->handleRuntimeException($e);

        } catch (DomainException $e) {
            return $this->errorResponse(
                $e->getMessage(),
                403
            );
        } catch (Throwable $e) {
            log_message(
                'error',
                '[PatientController::update] ' . $e->getMessage()
            );

            return $this->errorResponse(
                'Unable to update patient profile.',
                500
            );
        }
    }

    /**
     * Retrieve authenticated patient's own profile.
     *
     * GET /api/v1/patients/me
     */
    public function me(): ResponseInterface
    {
        try {
            $userId = $this->getActorUserId();

            if ($userId === null) {
                return $this->errorResponse(
                    'Authentication is required.',
                    401
                );
            }

            $profile = $this->patientProfileService
                ->getAuthenticatedPatientProfile($userId);

            return $this->response->setJSON([
                'success' => true,
                'message' => 'Patient profile retrieved successfully.',
                'data'    => $profile,
            ]);

        } catch (InvalidArgumentException $e) {
            return $this->errorResponse(
                $e->getMessage(),
                422
            );

        } catch (RuntimeException $e) {
            return $this->handleRuntimeException($e);

        } catch (DomainException $e) {
            return $this->errorResponse(
                $e->getMessage(),
                403
            );
        } catch (Throwable $e) {
            log_message(
                'error',
                '[PatientController::me] ' . $e->getMessage()
            );

            return $this->errorResponse(
                'Unable to retrieve patient profile.',
                500
            );
        }
    }

    /**
     * Update authenticated patient's own profile.
     *
     * PUT /api/v1/patients/me
     */
    public function updateMe(): ResponseInterface
    {
        try {
            $userId = $this->getActorUserId();

            if ($userId === null) {
                return $this->errorResponse(
                    'Authentication is required.',
                    401
                );
            }

            $data = $this->getJsonPayload();

            if ($data === null) {
                return $this->errorResponse(
                    'A valid JSON request body is required.',
                    400
                );
            }

            $allowedFields = [
                'date_of_birth',
                'gender',
                'emergency_contact_name',
                'emergency_contact_phone',
            ];

            if (! $this->hasOnlyAllowedFields($data, $allowedFields)) {
                return $this->errorResponse(
                    'Request contains unsupported fields.',
                    422
                );
            }

            $profile = $this->patientProfileService
                ->getAuthenticatedPatientProfile($userId);

            $updatedProfile = $this->patientProfileService->updateProfile(
                (int) $profile['id'],
                $data,
                $userId,
                $this->requestContext()
            );

            return $this->response->setJSON([
                'success' => true,
                'message' => 'Patient profile updated successfully.',
                'data'    => $updatedProfile,
            ]);

        } catch (InvalidArgumentException $e) {
            return $this->errorResponse(
                $e->getMessage(),
                422
            );

        } catch (RuntimeException $e) {
            return $this->handleRuntimeException($e);

        } catch (DomainException $e) {
            return $this->errorResponse(
                $e->getMessage(),
                403
            );
        } catch (Throwable $e) {
            log_message(
                'error',
                '[PatientController::updateMe] ' . $e->getMessage()
            );

            return $this->errorResponse(
                'Unable to update patient profile.',
                500
            );
        }
    }

    /**
     * Get authenticated user ID from AuthenticationFilter.
     */
    private function getActorUserId(): ?int
    {
        $userId = $this->request->getServer(
            'AUTHENTICATED_USER_ID'
        );

        if (
            ! is_numeric($userId)
            || (int) $userId <= 0
        ) {
            return null;
        }

        return (int) $userId;
    }

    private function profilePictureResponse(
        ?string $relativePath
    ): ResponseInterface {
        $image = $this->profilePictureService->read(
            $relativePath,
            'patient'
        );

        if ($image === null) {
            return $this->response->setStatusCode(404);
        }

        return $this->response
            ->setContentType($image['mime'])
            ->setHeader('X-Content-Type-Options', 'nosniff')
            ->setHeader('Cache-Control', 'private, max-age=3600')
            ->setBody($image['body']);
    }

    /**
     * Retrieve JSON request payload.
     */
    private function getJsonPayload(): ?array
    {
        $data = $this->request->getJSON(true);

        return is_array($data) ? $data : null;
    }

    /**
     * Reject unsupported request fields.
     */
    private function hasOnlyAllowedFields(
        array $data,
        array $allowedFields
    ): bool {
        return array_diff(
            array_keys($data),
            $allowedFields
        ) === [];
    }

    /**
     * Build audit context.
     */
    private function requestContext(): array
    {
        return [
            'ip_address' => $this->request->getIPAddress(),
            'user_agent' => $this->request
                ->getUserAgent()
                ->getAgentString(),
        ];
    }

    /**
     * Map expected runtime exceptions.
     */
    private function handleRuntimeException(
        RuntimeException $e
    ): ResponseInterface {
        $message = $e->getMessage();

        if (str_contains(strtolower($message), 'not found')) {
            return $this->errorResponse(
                $message,
                404
            );
        }

        if (
            str_contains(strtolower($message), 'already exists')
        ) {
            return $this->errorResponse(
                $message,
                409
            );
        }

        log_message(
            'error',
            '[PatientController] Unexpected runtime exception: ' . $message
        );

        return $this->errorResponse(
            'An internal error occurred while processing the request.',
            500
        );
    }

    private function patientSortColumns(): array
    {
        return [
            'name'          => 'users.name',
            'email'         => 'users.email',
            'phone'         => 'users.phone',
            'status'        => 'users.status',
            'created_at'    => 'users.created_at',
            'date_of_birth' => 'patient_profiles.date_of_birth',
        ];
    }

    private function changePatientDeletionState(
        int $userId,
        bool $restore
    ): ResponseInterface {
        $actorUserId = $this->getActorUserId();

        if ($actorUserId === null) {
            return $this->errorResponse('Authentication is required.', 401);
        }

        try {
            $result = $restore
                ? $this->patientProfileService->restorePatient(
                    $userId,
                    $actorUserId,
                    $this->requestContext()
                )
                : $this->patientProfileService->softDeletePatient(
                    $userId,
                    $actorUserId,
                    $this->requestContext()
                );

            return $this->response->setJSON([
                'success' => true,
                'message' => $restore
                    ? 'Patient restored successfully.'
                    : 'Patient soft-deleted successfully.',
                'data' => $result,
            ]);
        } catch (InvalidArgumentException $e) {
            return $this->errorResponse($e->getMessage(), 422);
        } catch (RuntimeException $e) {
            return $this->handleRuntimeException($e);
        } catch (DomainException $e) {
            return $this->errorResponse($e->getMessage(), 403);
        } catch (Throwable $e) {
            log_message(
                'error',
                '[PatientController::changePatientDeletionState] ' . $e->getMessage()
            );

            return $this->errorResponse(
                $restore ? 'Unable to restore patient.' : 'Unable to delete patient.',
                500
            );
        }
    }

    private function buildPatientQuery($db)
    {
        return $db->table('patient_profiles')
            ->select([
                'patient_profiles.id AS patient_profile_id',
                'patient_profiles.user_id',
                'users.name',
                'users.email',
                'users.phone',
                'users.status',
                'users.deleted_at',
                'users.created_at',
                'patient_profiles.date_of_birth',
                'patient_profiles.gender',
                'patient_profiles.address',
                'patient_profiles.profile_picture',
                'patient_profiles.emergency_contact_name',
                'patient_profiles.emergency_contact_phone',
            ])
            ->select(
                "(SELECT GROUP_CONCAT(DISTINCT r.slug ORDER BY r.slug SEPARATOR ', ')
                FROM user_roles ur
                INNER JOIN roles r ON r.id = ur.role_id
                WHERE ur.user_id = users.id) AS roles",
                false
            )
            ->join(
                'users',
                'users.id = patient_profiles.user_id',
                'inner'
            );
    }

    private function applyPatientFilters($builder, string $search, string $status): void
    {
        if ($search !== '') {
            $builder->groupStart()
                ->like('users.name', $search)
                ->orLike('users.email', $search)
                ->orLike('users.phone', $search)
                ->groupEnd();
        }

        switch ($status) {
            case 'active':
                $builder->where('users.status', 'active')
                    ->where('users.deleted_at', null);
                break;

            case 'inactive':
                $builder->where('users.status', 'inactive')
                    ->where('users.deleted_at', null);
                break;

            case 'deleted':
                $builder->where('users.deleted_at IS NOT NULL', null, false);
                break;

            case 'all':
                break;
        }

        $builder->where(
            "EXISTS (
                SELECT 1
                FROM user_roles ur
                INNER JOIN roles r ON r.id = ur.role_id
                WHERE ur.user_id = users.id
                AND r.slug = 'patient'
            )",
            null,
            false
        );
    }

    private function patientExportFilters(): array
    {
        $search = trim((string) $this->request->getGet('search'));
        $status = strtolower(
            trim((string) ($this->request->getGet('status') ?? 'active'))
        );

        if (! in_array($status, ['active', 'inactive', 'deleted', 'all'], true)) {
            throw new DomainException('Invalid status filter.');
        }

        $sort = (string) ($this->request->getGet('sort') ?? 'created_at');
        $sortColumns = $this->patientSortColumns();

        if (! array_key_exists($sort, $sortColumns)) {
            $sort = 'created_at';
        }

        $order = strtolower((string) ($this->request->getGet('order') ?? 'desc'));

        if (! in_array($order, ['asc', 'desc'], true)) {
            $order = 'desc';
        }

        return [
            'search'     => $search,
            'status'     => $status,
            'sortColumn' => $sortColumns[$sort],
            'order'      => $order,
        ];
    }

    /**
     * Yield bounded result chunks, preserving the listing's filters and ordering.
     */
    private function patientExportRows(array $filters): \Generator
    {
        $db = db_connect();
        $chunkSize = 500;
        $offset = 0;

        while (true) {
            $builder = $this->buildPatientQuery($db);
            $this->applyPatientFilters(
                $builder,
                $filters['search'],
                $filters['status']
            );

            $rows = $builder
                ->orderBy($filters['sortColumn'], $filters['order'])
                ->orderBy('users.id', 'DESC')
                ->limit($chunkSize, $offset)
                ->get()
                ->getResultArray();

            if ($rows === []) {
                return;
            }

            yield from $rows;

            $rowCount = count($rows);
            unset($rows);

            if ($rowCount < $chunkSize) {
                return;
            }

            $offset += $rowCount;
        }
    }

    private function exportPatientStatus(array $patient): string
    {
        if (! empty($patient['deleted_at'])) {
            return 'Deleted';
        }

        return ucfirst((string) ($patient['status'] ?? 'Unknown'));
    }

    private function patientPdfTable(array $patients): string
    {
        $html = '<table><thead><tr>'
            . '<th>Patient ID</th><th>Patient</th><th>Email</th><th>Phone</th>'
            . '<th>Date of Birth</th><th>Gender</th><th>Status</th><th>Registered</th>'
            . '</tr></thead><tbody>';

        foreach ($patients as $patient) {
            $values = [
                $patient['user_id'] ?? '',
                $patient['name'] ?? '',
                $patient['email'] ?? '',
                $patient['phone'] ?? '',
                $patient['date_of_birth'] ?? '',
                $patient['gender'] ?? '',
                $this->exportPatientStatus($patient),
                $patient['created_at'] ?? '',
            ];

            $html .= '<tr>';

            foreach ($values as $value) {
                $html .= '<td>' . htmlspecialchars(
                    (string) $value,
                    ENT_QUOTES | ENT_SUBSTITUTE,
                    'UTF-8'
                ) . '</td>';
            }

            $html .= '</tr>';
        }

        return $html . '</tbody></table>';
    }

    private function temporaryExportFile(): string
    {
        $directory = WRITEPATH . 'cache/exports';

        if (
            ! is_dir($directory)
            && ! mkdir($directory, 0750, true)
            && ! is_dir($directory)
        ) {
            throw new RuntimeException('Unable to prepare export directory.');
        }

        $file = tempnam($directory, 'patient_export_');

        if ($file === false) {
            throw new RuntimeException('Unable to create temporary export file.');
        }

        return $file;
    }

    private function downloadExport(
        string $path,
        string $filename,
        string $mimeType
    ): ResponseInterface {
        $response = $this->response->download($path, null, true);

        if ($response === null) {
            throw new RuntimeException('Unable to prepare export download.');
        }

        $response
            ->setFileName($filename)
            ->setContentType($mimeType, '')
            ->noCache();

        register_shutdown_function(static function () use ($path): void {
            if (is_file($path) && ! unlink($path)) {
                log_message('warning', 'Unable to remove temporary patient export file.');
            }
        });

        return $response;
    }

    /**
     * Standard API error response.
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
                'data'    => null,
            ]);
    }
}