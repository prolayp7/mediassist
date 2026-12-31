<?php

namespace App\Controllers\Api;

use App\Controllers\BaseController;
use App\Services\DoctorProfileService;
use App\Services\ProfilePictureService;
use CodeIgniter\HTTP\ResponseInterface;
use DomainException;
use InvalidArgumentException;
use Mpdf\Mpdf;
use Mpdf\Output\Destination;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\{Settings,Spreadsheet};
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use RuntimeException;
use Symfony\Component\Cache\Adapter\FilesystemAdapter;
use Symfony\Component\Cache\Psr16Cache;
use Throwable;

class DoctorController extends BaseController
{
    private DoctorProfileService $doctorProfileService;
    private ProfilePictureService $profilePictureService;

    public function __construct()
    {
        $this->doctorProfileService = new DoctorProfileService();
        $this->profilePictureService = new ProfilePictureService();
    }

    /**
     * Retrieve the authenticated doctor's own profile.
     *
     * GET /api/v1/doctors/me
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

            $profileId = $this->getDoctorProfileIdForUser($userId);
            $profile = $this->doctorProfileService
                ->getDoctorProfile($profileId);

            return $this->response->setJSON([
                'success' => true,
                'message' => 'Doctor profile retrieved successfully.',
                'data'    => $this->formatOwnDoctorProfile($profile),
            ]);
        } catch (RuntimeException $e) {
            return $this->handleRuntimeException($e);
        } catch (Throwable $e) {
            log_message('error', '[DoctorController::me] ' . $e->getMessage());

            return $this->errorResponse(
                'Unable to retrieve your doctor profile.',
                500
            );
        }
    }

    /**
     * Update editable fields on the authenticated doctor's own profile.
     *
     * PUT /api/v1/doctors/me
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
                'qualification',
                'experience_years',
                'consultation_fee',
                'bio',
            ];
            if (
                $data === []
                || ! $this->hasOnlyAllowedFields($data, $allowedFields)
            ) {
                return $this->errorResponse(
                    'Request must contain supported profile fields only.',
                    422
                );
            }

            if (
                array_key_exists('qualification', $data)
                && (
                    ! is_string($data['qualification'])
                    || trim($data['qualification']) === ''
                    || mb_strlen(trim($data['qualification'])) > 255
                )
            ) {
                return $this->errorResponse(
                    'Qualification must be between 1 and 255 characters.',
                    422
                );
            }

            if (
                array_key_exists('experience_years', $data)
                && (
                    (! is_int($data['experience_years'])
                        && ! is_string($data['experience_years']))
                    || filter_var(
                        $data['experience_years'],
                        FILTER_VALIDATE_INT
                    ) === false
                )
            ) {
                return $this->errorResponse(
                    'Experience years must be a whole number.',
                    422
                );
            }

            if (
                array_key_exists('consultation_fee', $data)
                && ! is_int($data['consultation_fee'])
                && ! is_float($data['consultation_fee'])
                && ! is_string($data['consultation_fee'])
            ) {
                return $this->errorResponse(
                    'Consultation fee must be a valid amount.',
                    422
                );
            }

            if (
                array_key_exists('bio', $data)
                && $data['bio'] !== null
                && (
                    ! is_string($data['bio'])
                    || mb_strlen($data['bio']) > 10000
                )
            ) {
                return $this->errorResponse(
                    'Biography must not exceed 10000 characters.',
                    422
                );
            }

            $profileId = $this->getDoctorProfileIdForUser($userId);
            $profile = $this->doctorProfileService->updateProfile(
                $profileId,
                $data,
                $userId,
                $this->requestContext()
            );

            return $this->response->setJSON([
                'success' => true,
                'message' => 'Doctor profile updated successfully.',
                'data'    => $this->formatOwnDoctorProfile($profile),
            ]);
        } catch (InvalidArgumentException $e) {
            return $this->errorResponse($e->getMessage(), 422);
        } catch (RuntimeException $e) {
            return $this->handleRuntimeException($e);
        } catch (Throwable $e) {
            log_message(
                'error',
                '[DoctorController::updateMe] ' . $e->getMessage()
            );

            return $this->errorResponse(
                'Unable to update your doctor profile.',
                500
            );
        }
    }

    /**
     * Serve the authenticated doctor's own profile picture.
     */
    public function myPicture(): ResponseInterface
    {
        $userId = $this->getActorUserId();
        if ($userId === null) {
            return $this->response->setStatusCode(401);
        }

        try {
            $profileId = $this->getDoctorProfileIdForUser($userId);
            $profile = $this->doctorProfileService
                ->getDoctorProfile($profileId);
            $image = $this->profilePictureService->read(
                $profile['doctor']['profile_picture'] ?? null,
                'doctor'
            );

            if ($image === null) {
                return $this->response->setStatusCode(404);
            }

            return $this->response
                ->setContentType($image['mime'])
                ->setHeader('X-Content-Type-Options', 'nosniff')
                ->setHeader('Cache-Control', 'private, max-age=3600')
                ->setBody($image['body']);
        } catch (RuntimeException $e) {
            return $this->handleRuntimeException($e);
        } catch (Throwable $e) {
            log_message(
                'error',
                '[DoctorController::myPicture] ' . $e->getMessage()
            );

            return $this->errorResponse(
                'Unable to retrieve your profile picture.',
                500
            );
        }
    }

    /**
     * Upload or replace the authenticated doctor's profile picture.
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
            $profileId = $this->getDoctorProfileIdForUser($userId);
            $file = $this->request->getFile('profile_picture');

            if ($file === null || $file->getError() === UPLOAD_ERR_NO_FILE) {
                return $this->errorResponse(
                    'Choose a profile picture to upload.',
                    422
                );
            }

            $this->profilePictureService->replaceForProfile(
                'doctor',
                $profileId,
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
        } catch (Throwable $e) {
            log_message(
                'error',
                '[DoctorController::updateMyPicture] ' . $e->getMessage()
            );

            return $this->errorResponse(
                'Unable to update your profile picture.',
                500
            );
        }
    }

    /**
     * Serve a doctor's profile picture to users with doctor-view permission.
     *
     * GET /api/v1/doctors/{id}/picture
     */
    public function picture(int $id): ResponseInterface
    {
        if ($id <= 0) {
            return $this->response->setStatusCode(404);
        }

        try {
            $profile = db_connect()
                ->table('doctor_profiles')
                ->select('profile_picture')
                ->where('id', $id)
                ->get()
                ->getRowArray();

            $image = $this->profilePictureService->read(
                $profile['profile_picture'] ?? null,
                'doctor'
            );

            if ($image === null) {
                return $this->response->setStatusCode(404);
            }

            return $this->response
                ->setContentType($image['mime'])
                ->setHeader('X-Content-Type-Options', 'nosniff')
                ->setHeader('Cache-Control', 'private, max-age=3600')
                ->setBody($image['body']);
        } catch (Throwable $e) {
            log_message(
                'error',
                '[DoctorController::picture] ' . $e->getMessage()
            );

            return $this->errorResponse(
                'Unable to retrieve doctor profile picture.',
                500
            );
        }
    }

    public function index(): ResponseInterface
    {
        try {
            $filters = $this->doctorDirectoryFilters();
            $db = db_connect();
            $page = max(1, (int) $this->request->getGet('page'));
            $perPage = max(1, min(100, (int) ($this->request->getGet('perPage') ?? 10)));
            $offset = ($page - 1) * $perPage;

            $total = $db->table('doctor_profiles dp')
                ->join('users u', 'u.id = dp.user_id', 'inner')
                ->join('user_roles ur', 'ur.user_id = u.id', 'inner')
                ->join('roles r', 'r.id = ur.role_id', 'inner')
                ->where('r.slug', 'doctor')
                ->select('COUNT(DISTINCT u.id) AS total', false)
                ->get()
                ->getRowArray();

            $filteredBuilder = $db->table('doctor_profiles dp')
                ->join('users u', 'u.id = dp.user_id', 'inner')
                ->join('user_roles ur', 'ur.user_id = u.id', 'inner')
                ->join('roles r', 'r.id = ur.role_id', 'inner')
                ->where('r.slug', 'doctor');
            $this->applyDoctorDirectoryFilters($filteredBuilder, $filters);
            $filtered = $filteredBuilder
                ->select('COUNT(DISTINCT u.id) AS filtered_total', false)
                ->get()
                ->getRowArray();

            $doctorsBuilder = $this->buildDoctorDirectoryQuery($db);
            $doctorsBuilder->select(
                "CASE WHEN dp.profile_picture IS NOT NULL
                    AND dp.profile_picture != '' THEN 1 ELSE 0 END
                    AS has_profile_picture",
                false
            );
            $this->applyDoctorDirectoryFilters($doctorsBuilder, $filters);
            $doctors = $doctorsBuilder
                ->orderBy($filters['sortColumn'], $filters['order'])
                ->orderBy('u.id', 'DESC')
                ->limit($perPage, $offset)
                ->get()
                ->getResultArray();

            $recordsFiltered = (int) ($filtered['filtered_total'] ?? 0);

            return $this->response->setJSON([
                'success' => true,
                'message' => 'Doctors retrieved successfully.',
                'data'    => $doctors,
                'meta'    => [
                    'pagination' => [
                        'current_page' => $page,
                        'per_page'     => $perPage,
                        'total'        => $recordsFiltered,
                        'total_pages'  => (int) ceil($recordsFiltered / $perPage),
                    ],
                    'recordsTotal'    => (int) ($total['total'] ?? 0),
                    'recordsFiltered' => $recordsFiltered,
                    'filters' => [
                        'search'       => $filters['search'],
                        'status'       => $filters['status'],
                        'verification' => $filters['verification'],
                        'sort'         => $filters['sort'],
                        'order'        => $filters['order'],
                    ],
                ],
            ]);
        } catch (DomainException $e) {
            return $this->errorResponse($e->getMessage(), 422);
        } catch (Throwable $e) {
            log_message('error', '[DoctorController::index] ' . $e->getMessage());

            return $this->errorResponse('Unable to retrieve doctors.', 500);
        }
    }

    public function directory(): ResponseInterface
    {
        try {
            $db = db_connect();
            $page = max(1, (int) $this->request->getGet('page'));
            $perPage = max(
                1,
                min(100, (int) ($this->request->getGet('perPage') ?? 12))
            );
            $offset = ($page - 1) * $perPage;
            $search = trim((string) $this->request->getGet('search'));
            $specializationValue = trim(
                (string) $this->request->getGet('specialization')
            );
            $sortColumns = [
                'name'             => 'u.name',
                'qualification'    => 'dp.qualification',
                'experience_years' => 'dp.experience_years',
                'consultation_fee' => 'dp.consultation_fee',
            ];
            $sort = (string) ($this->request->getGet('sort') ?? 'name');
            if (! array_key_exists($sort, $sortColumns)) {
                $sort = 'name';
            }
            $order = strtolower((string) ($this->request->getGet('order') ?? 'asc'));
            if (! in_array($order, ['asc', 'desc'], true)) {
                $order = 'asc';
            }

            $specializations = $this->getPublicDoctorSpecializations($db);
            $specializationId = null;
            if ($specializationValue !== '') {
                if (
                    filter_var($specializationValue, FILTER_VALIDATE_INT) === false
                    || (int) $specializationValue <= 0
                ) {
                    return $this->errorResponse(
                        'Invalid specialization filter.',
                        422
                    );
                }

                $specializationId = (int) $specializationValue;
                $availableIds = array_map(
                    static fn (array $specialization): int =>
                        (int) $specialization['id'],
                    $specializations
                );
                if (! in_array($specializationId, $availableIds, true)) {
                    return $this->errorResponse(
                        'Invalid specialization filter.',
                        422
                    );
                }
            }

            $total = $this->buildPublicDoctorDirectoryBuilder($db)
                ->select('COUNT(DISTINCT dp.id) AS total', false)
                ->get()
                ->getRowArray();

            $filteredBuilder = $this->buildPublicDoctorDirectoryBuilder($db);
            $this->applyPublicDoctorDirectorySearch($filteredBuilder, $search);
            $this->applyPublicDoctorSpecializationFilter(
                $filteredBuilder,
                $specializationId
            );
            $filtered = $filteredBuilder
                ->select('COUNT(DISTINCT dp.id) AS filtered_total', false)
                ->get()
                ->getRowArray();

            $doctorsBuilder = $this->buildPublicDoctorDirectoryBuilder($db)
                ->select([
                    'dp.id AS doctor_profile_id',
                    'u.name',
                    'dp.qualification',
                    'dp.experience_years',
                    'dp.consultation_fee',
                    'dp.bio',
                ])
                ->select(
                    "(SELECT GROUP_CONCAT(DISTINCT s.name ORDER BY s.name SEPARATOR ', ')
                        FROM doctor_specializations ds
                        INNER JOIN specializations s ON s.id = ds.specialization_id
                        WHERE ds.doctor_profile_id = dp.id
                            AND s.status = 'active') AS specializations",
                    false
                );
            $this->applyPublicDoctorDirectorySearch($doctorsBuilder, $search);
            $this->applyPublicDoctorSpecializationFilter(
                $doctorsBuilder,
                $specializationId
            );
            $doctors = $doctorsBuilder
                ->orderBy($sortColumns[$sort], $order)
                ->orderBy('dp.id', 'ASC')
                ->limit($perPage, $offset)
                ->get()
                ->getResultArray();

            $recordsFiltered = (int) ($filtered['filtered_total'] ?? 0);

            return $this->response->setJSON([
                'success' => true,
                'message' => 'Doctor directory retrieved successfully.',
                'data'    => $doctors,
                'meta'    => [
                    'pagination' => [
                        'current_page' => $page,
                        'per_page'     => $perPage,
                        'total'        => $recordsFiltered,
                        'total_pages'  => (int) ceil($recordsFiltered / $perPage),
                    ],
                    'recordsTotal'    => (int) ($total['total'] ?? 0),
                    'recordsFiltered' => $recordsFiltered,
                    'filters' => [
                        'search'         => $search,
                        'specialization' => $specializationId,
                        'sort'           => $sort,
                        'order'          => $order,
                    ],
                    'specializations' => $specializations,
                ],
            ]);
        } catch (Throwable $e) {
            log_message('error', '[DoctorController::directory] ' . $e->getMessage());

            return $this->errorResponse('Unable to retrieve the doctor directory.', 500);
        }
    }

    public function exportExcel(): ResponseInterface
    {
        $temporaryFile = null;
        $spreadsheet = null;
        $cellCache = null;
        $cleanupScheduled = false;

        try {
            $filters = $this->doctorDirectoryFilters();
            $cacheDirectory = WRITEPATH . 'cache';

            if (
                ! is_dir($cacheDirectory)
                && ! mkdir($cacheDirectory, 0750, true)
                && ! is_dir($cacheDirectory)
            ) {
                throw new RuntimeException('Unable to prepare spreadsheet cache directory.');
            }

            $cachePool = new FilesystemAdapter(
                'doctor_export_' . bin2hex(random_bytes(8)),
                0,
                $cacheDirectory
            );
            $cellCache = new Psr16Cache($cachePool);
            Settings::setCache($cellCache);

            $spreadsheet = new Spreadsheet();
            $sheet = $spreadsheet->getActiveSheet();
            $sheet->setTitle('Doctors');
            $headers = [
                'Doctor ID', 'Doctor', 'Email', 'Phone', 'Registration Number',
                'Qualification', 'Specializations', 'Experience (years)',
                'Consultation Fee', 'Verification', 'Account Status', 'Registered',
            ];
            $sheet->fromArray($headers, null, 'A1');
            $sheet->getStyle('A1:L1')->getFont()->setBold(true);
            $sheet->freezePane('A2');
            $sheet->setAutoFilter('A1:L1');

            $rowNumber = 2;
            foreach ($this->doctorExportRows($filters) as $doctor) {
                $values = [
                    $doctor['user_id'] ?? '',
                    $doctor['name'] ?? '',
                    $doctor['email'] ?? '',
                    $doctor['phone'] ?? '',
                    $doctor['registration_number'] ?? '',
                    $doctor['qualification'] ?? '',
                    $doctor['specializations'] ?? '',
                    $doctor['experience_years'] ?? '',
                    $doctor['consultation_fee'] ?? '',
                    $doctor['verification_status'] ?? '',
                    $this->exportDoctorAccountStatus($doctor),
                    $doctor['created_at'] ?? '',
                ];

                foreach ($values as $index => $value) {
                    $sheet->setCellValueExplicit(
                        chr(ord('A') + $index) . $rowNumber,
                        (string) $value,
                        DataType::TYPE_STRING
                    );
                }
                $rowNumber++;
            }

            $temporaryFile = $this->temporaryDoctorExportFile();
            $writer = new Xlsx($spreadsheet);
            $writer->setPreCalculateFormulas(false);
            $writer->save($temporaryFile);
            $spreadsheet->disconnectWorksheets();
            $spreadsheet = null;
            Settings::setCache(null);

            if (! $cellCache->clear()) {
                log_message('warning', 'Unable to clear doctor spreadsheet cell cache.');
            }
            $cellCache = null;

            $response = $this->downloadDoctorExport(
                $temporaryFile,
                'doctors_' . date('Y-m-d_H-i-s') . '.xlsx',
                'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet'
            );
            $cleanupScheduled = true;

            return $response;
        } catch (DomainException $e) {
            return $this->errorResponse($e->getMessage(), 422);
        } catch (Throwable $e) {
            log_message('error', '[DoctorController::exportExcel] ' . $e->getMessage());

            return $this->errorResponse('Unable to export doctors to Excel.', 500);
        } finally {
            if ($spreadsheet instanceof Spreadsheet) {
                $spreadsheet->disconnectWorksheets();
            }
            Settings::setCache(null);

            if ($cellCache instanceof Psr16Cache && ! $cellCache->clear()) {
                log_message('warning', 'Unable to clear doctor spreadsheet cell cache.');
            }
            if (! $cleanupScheduled && is_string($temporaryFile) && is_file($temporaryFile)) {
                if (! unlink($temporaryFile)) {
                    log_message('warning', 'Unable to remove temporary doctor export file.');
                }
            }
        }
    }

    public function exportPdf(): ResponseInterface
    {
        $temporaryFile = null;
        $cleanupScheduled = false;

        try {
            $filters = $this->doctorDirectoryFilters();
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
                '<style>body{font-family:sans-serif;font-size:8pt}h1{font-size:16pt}'
                . 'table{border-collapse:collapse;width:100%}th,td{border:1px solid #bbb;'
                . 'padding:4px}th{background:#e9ecef}</style><h1>Doctor Records</h1>'
            );

            $batch = [];
            $hasDoctors = false;
            foreach ($this->doctorExportRows($filters) as $doctor) {
                $batch[] = $doctor;
                if (count($batch) === 200) {
                    $pdf->WriteHTML($this->doctorPdfTable($batch));
                    $batch = [];
                    $hasDoctors = true;
                }
            }
            if ($batch !== []) {
                $pdf->WriteHTML($this->doctorPdfTable($batch));
                $hasDoctors = true;
            }
            if (! $hasDoctors) {
                $pdf->WriteHTML('<p>No doctors match the selected filters.</p>');
            }

            $temporaryFile = $this->temporaryDoctorExportFile();
            $pdf->Output($temporaryFile, Destination::FILE);
            $response = $this->downloadDoctorExport(
                $temporaryFile,
                'doctors_' . date('Y-m-d_H-i-s') . '.pdf',
                'application/pdf'
            );
            $cleanupScheduled = true;

            return $response;
        } catch (DomainException $e) {
            return $this->errorResponse($e->getMessage(), 422);
        } catch (Throwable $e) {
            log_message('error', '[DoctorController::exportPdf] ' . $e->getMessage());

            return $this->errorResponse('Unable to export doctors to PDF.', 500);
        } finally {
            if (! $cleanupScheduled && is_string($temporaryFile) && is_file($temporaryFile)) {
                if (! unlink($temporaryFile)) {
                    log_message('warning', 'Unable to remove temporary doctor export file.');
                }
            }
        }
    }

    public function softDelete(int $userId): ResponseInterface
    {
        return $this->changeDoctorDeletionState($userId, false);
    }

    public function restore(int $userId): ResponseInterface
    {
        return $this->changeDoctorDeletionState($userId, true);
    }

    /**
     * Register a new doctor.
     *
     * POST /api/v1/doctors
     */
    public function register(): ResponseInterface
    {
        try {
            $data = $this->getJsonPayload();

            if ($data === null) {
                return $this->errorResponse(
                    'A valid JSON request body is required.',
                    400
                );
            }

            $allowedFields = [
                'name',
                'email',
                'password',
                'phone',
                'registration_number',
                'qualification',
                'experience_years',
                'consultation_fee',
                'bio',
                'specialization_ids',
            ];

            if (! $this->hasOnlyAllowedFields($data, $allowedFields)) {
                return $this->errorResponse(
                    'Request contains unsupported fields.',
                    422
                );
            }

            $doctor = $this->doctorProfileService->registerDoctor(
                $data,
                $this->getActorUserId(),
                $this->requestContext()
            );

            return $this->response->setStatusCode(201)->setJSON([
                'success' => true,
                'message' => 'Doctor registered successfully. Verification is pending.',
                'data'    => $doctor,
            ]);

        } catch (InvalidArgumentException $e) {
            return $this->errorResponse($e->getMessage(), 422);

        } catch (RuntimeException $e) {
            return $this->handleRuntimeException($e);
        } catch (Throwable $e) {
            log_message('error', '[DoctorController::register] ' . $e->getMessage());

            return $this->errorResponse(
                'Unable to register doctor.',
                500
            );
        }
    }

    /**
     * Retrieve doctor profile.
     *
     * GET /api/v1/doctors/{id}
     */
    public function show(int $id): ResponseInterface
    {
        try {
            if ($id <= 0) {
                return $this->errorResponse(
                    'Invalid doctor profile ID.',
                    400
                );
            }

            $doctor = $this->doctorProfileService
                ->getPublicDoctorProfile($id);

            return $this->response->setJSON([
                'success' => true,
                'message' => 'Doctor profile retrieved successfully.',
                'data'    => $doctor,
            ]);

        } catch (RuntimeException $e) {
            return $this->handleRuntimeException($e);
        } catch (Throwable $e) {
            log_message('error', '[DoctorController::show] ' . $e->getMessage());

            return $this->errorResponse(
                'Unable to retrieve doctor profile.',
                500
            );
        }
    }

    /**
     * Update doctor profile.
     *
     * PUT /api/v1/doctors/{id}
     */
    public function update(int $id): ResponseInterface
    {
        try {
            if ($id <= 0) {
                return $this->errorResponse(
                    'Invalid doctor profile ID.',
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
                'registration_number',
                'qualification',
                'experience_years',
                'consultation_fee',
                'bio',
            ];

            if ($data === []) {
                return $this->errorResponse(
                    'At least one profile field is required.',
                    422
                );
            }

            if (! $this->hasOnlyAllowedFields($data, $allowedFields)) {
                return $this->errorResponse(
                    'Request contains unsupported or restricted fields.',
                    422
                );
            }

            $doctor = $this->doctorProfileService->updateProfile(
                $id,
                $data,
                $this->getActorUserId(),
                $this->requestContext()
            );

            return $this->response->setJSON([
                'success' => true,
                'message' => 'Doctor profile updated successfully.',
                'data'    => $doctor,
            ]);

        } catch (InvalidArgumentException $e) {
            return $this->errorResponse($e->getMessage(), 422);

        } catch (RuntimeException $e) {
            return $this->handleRuntimeException($e);
        } catch (Throwable $e) {
            log_message('error', '[DoctorController::update] ' . $e->getMessage());

            return $this->errorResponse(
                'Unable to update doctor profile.',
                500
            );
        }
    }

    /**
     * Verify or reject doctor profile.
     *
     * PATCH /api/v1/doctors/{id}/verification
     */
    public function verify(int $id): ResponseInterface
    {
        try {
            if ($id <= 0) {
                return $this->errorResponse(
                    'Invalid doctor profile ID.',
                    400
                );
            }

            $data = $this->getJsonPayload();

            if (
                $data === null
                || ! array_key_exists('verification_status', $data)
            ) {
                return $this->errorResponse(
                    'Verification status is required.',
                    422
                );
            }

            if (
                ! $this->hasOnlyAllowedFields(
                    $data,
                    ['verification_status']
                )
            ) {
                return $this->errorResponse(
                    'Request contains unsupported fields.',
                    422
                );
            }

            if (! is_string($data['verification_status'])) {
                return $this->errorResponse(
                    'Verification status must be a string.',
                    422
                );
            }

            $doctor = $this->doctorProfileService->verifyDoctor(
                $id,
                (string) $data['verification_status'],
                $this->getActorUserId(),
                $this->requestContext()
            );

            return $this->response->setJSON([
                'success' => true,
                'message' => 'Doctor verification status updated successfully.',
                'data'    => $doctor,
            ]);

        } catch (InvalidArgumentException $e) {
            return $this->errorResponse($e->getMessage(), 422);

        } catch (RuntimeException $e) {
            return $this->handleRuntimeException($e);
        } catch (Throwable $e) {
            log_message('error', '[DoctorController::verify] ' . $e->getMessage());

            return $this->errorResponse(
                'Unable to update doctor verification status.',
                500
            );
        }
    }

    /**
     * Replace doctor specializations.
     *
     * PUT /api/v1/doctors/{id}/specializations
     */
    public function updateSpecializations(int $id): ResponseInterface
    {
        try {
            if ($id <= 0) {
                return $this->errorResponse(
                    'Invalid doctor profile ID.',
                    400
                );
            }

            $data = $this->getJsonPayload();

            if (
                ! is_array($data)
                || ! isset($data['specialization_ids'])
                || ! is_array($data['specialization_ids'])
            ) {
                return $this->errorResponse(
                    'A specialization_ids array is required.',
                    422
                );
            }

            $allowedFields = [
                'name',
                'email',
                'password',
                'phone',
                'registration_number',
                'qualification',
                'experience_years',
                'consultation_fee',
                'bio',
                'specialization_ids',
            ];

            if (! $this->hasOnlyAllowedFields($data, $allowedFields)) {
                return $this->errorResponse(
                    'Request contains unsupported fields.',
                    422
                );
            }

            $doctor = $this->doctorProfileService
                ->updateSpecializations(
                    $id,
                    $data['specialization_ids'],
                    $this->getActorUserId(),
                    $this->requestContext()
                );

            return $this->response->setJSON([
                'success' => true,
                'message' => 'Doctor specializations updated successfully.',
                'data'    => $doctor,
            ]);

        } catch (InvalidArgumentException $e) {
            return $this->errorResponse($e->getMessage(), 422);

        } catch (RuntimeException $e) {
            return $this->handleRuntimeException($e);
        } catch (Throwable $e) {
            log_message(
                'error',
                '[DoctorController::updateSpecializations] ' . $e->getMessage()
            );

            return $this->errorResponse(
                'Unable to update doctor specializations.',
                500
            );
        }
    }

    private function buildPublicDoctorDirectoryBuilder($db)
    {
        return $db->table('doctor_profiles dp')
            ->join('users u', 'u.id = dp.user_id', 'inner')
            ->join('user_roles ur', 'ur.user_id = u.id', 'inner')
            ->join('roles r', 'r.id = ur.role_id', 'inner')
            ->where('r.slug', 'doctor')
            ->where('dp.verification_status', 'verified')
            ->where('u.status', 'active')
            ->where('u.deleted_at', null);
    }

    private function applyPublicDoctorDirectorySearch(
        $builder,
        string $search
    ): void {
        if ($search === '') {
            return;
        }

        $builder->groupStart()
            ->like('u.name', $search)
            ->orLike('dp.qualification', $search)
            ->orLike('dp.bio', $search)
            ->groupEnd();
    }

    private function applyPublicDoctorSpecializationFilter(
        $builder,
        ?int $specializationId
    ): void {
        if ($specializationId === null) {
            return;
        }

        $builder->where(
            "EXISTS (
                SELECT 1
                FROM doctor_specializations ds
                INNER JOIN specializations s ON s.id = ds.specialization_id
                WHERE ds.doctor_profile_id = dp.id
                    AND ds.specialization_id = {$specializationId}
                    AND s.status = 'active'
            )",
            null,
            false
        );
    }

    private function getPublicDoctorSpecializations($db): array
    {
        return $db->table('specializations s')
            ->select(['s.id', 's.name'])
            ->where('s.status', 'active')
            ->where(
                "EXISTS (
                    SELECT 1
                    FROM doctor_specializations ds
                    INNER JOIN doctor_profiles dp
                        ON dp.id = ds.doctor_profile_id
                    INNER JOIN users u ON u.id = dp.user_id
                    INNER JOIN user_roles ur ON ur.user_id = u.id
                    INNER JOIN roles r ON r.id = ur.role_id
                    WHERE ds.specialization_id = s.id
                        AND dp.verification_status = 'verified'
                        AND u.status = 'active'
                        AND u.deleted_at IS NULL
                        AND r.slug = 'doctor'
                )",
                null,
                false
            )
            ->orderBy('s.name', 'ASC')
            ->get()
            ->getResultArray();
    }

    private function doctorDirectoryFilters(): array
    {
        $status = strtolower(trim((string) ($this->request->getGet('status') ?? 'active')));
        $verification = strtolower(
            trim((string) ($this->request->getGet('verification') ?? 'all'))
        );

        if (! in_array($status, ['active', 'inactive', 'deleted', 'all'], true)) {
            throw new DomainException('Invalid status filter.');
        }
        if (! in_array($verification, ['pending', 'verified', 'rejected', 'all'], true)) {
            throw new DomainException('Invalid verification filter.');
        }

        $sortColumns = [
            'name'                => 'u.name',
            'email'               => 'u.email',
            'registration_number' => 'dp.registration_number',
            'qualification'       => 'dp.qualification',
            'experience_years'    => 'dp.experience_years',
            'consultation_fee'    => 'dp.consultation_fee',
            'verification_status' => 'dp.verification_status',
            'status'              => 'u.status',
            'created_at'          => 'u.created_at',
        ];
        $sort = (string) ($this->request->getGet('sort') ?? 'created_at');
        if (! array_key_exists($sort, $sortColumns)) {
            $sort = 'created_at';
        }
        $order = strtolower((string) ($this->request->getGet('order') ?? 'desc'));
        if (! in_array($order, ['asc', 'desc'], true)) {
            $order = 'desc';
        }

        return [
            'search'       => trim((string) $this->request->getGet('search')),
            'status'       => $status,
            'verification' => $verification,
            'sort'         => $sort,
            'sortColumn'   => $sortColumns[$sort],
            'order'        => $order,
        ];
    }

    private function buildDoctorDirectoryQuery($db)
    {
        return $db->table('doctor_profiles dp')
            ->select([
                'dp.id AS doctor_profile_id',
                'dp.user_id',
                'u.name',
                'u.email',
                'u.phone',
                'u.status',
                'u.deleted_at',
                'u.created_at',
                'dp.registration_number',
                'dp.qualification',
                'dp.experience_years',
                'dp.consultation_fee',
                'dp.verification_status',
            ])
            ->select(
                "(SELECT GROUP_CONCAT(DISTINCT s.name ORDER BY s.name SEPARATOR ', ')
                    FROM doctor_specializations ds
                    INNER JOIN specializations s ON s.id = ds.specialization_id
                    WHERE ds.doctor_profile_id = dp.id) AS specializations",
                false
            )
            ->select(
                "(SELECT GROUP_CONCAT(DISTINCT r2.slug ORDER BY r2.slug SEPARATOR ', ')
                    FROM user_roles ur2
                    INNER JOIN roles r2 ON r2.id = ur2.role_id
                    WHERE ur2.user_id = u.id) AS roles",
                false
            )
            ->join('users u', 'u.id = dp.user_id', 'inner')
            ->join('user_roles ur', 'ur.user_id = u.id', 'inner')
            ->join('roles r', 'r.id = ur.role_id', 'inner')
            ->where('r.slug', 'doctor');
    }

    private function applyDoctorDirectoryFilters($builder, array $filters): void
    {
        if ($filters['search'] !== '') {
            $builder->groupStart()
                ->like('u.name', $filters['search'])
                ->orLike('u.email', $filters['search'])
                ->orLike('u.phone', $filters['search'])
                ->orLike('dp.registration_number', $filters['search'])
                ->orLike('dp.qualification', $filters['search'])
                ->groupEnd();
        }

        switch ($filters['status']) {
            case 'active':
                $builder->where('u.status', 'active')
                    ->where('u.deleted_at', null);
                break;
            case 'inactive':
                $builder->where('u.status', 'inactive')
                    ->where('u.deleted_at', null);
                break;
            case 'deleted':
                $builder->where('u.deleted_at IS NOT NULL', null, false);
                break;
        }

        if ($filters['verification'] !== 'all') {
            $builder->where('dp.verification_status', $filters['verification']);
        }
    }

    private function doctorExportRows(array $filters): \Generator
    {
        $db = db_connect();
        $chunkSize = 500;
        $offset = 0;

        while (true) {
            $builder = $this->buildDoctorDirectoryQuery($db);
            $this->applyDoctorDirectoryFilters($builder, $filters);
            $rows = $builder
                ->orderBy($filters['sortColumn'], $filters['order'])
                ->orderBy('u.id', 'DESC')
                ->limit($chunkSize, $offset)
                ->get()
                ->getResultArray();

            if ($rows === []) {
                return;
            }

            yield from $rows;
            $offset += $chunkSize;
        }
    }

    private function exportDoctorAccountStatus(array $doctor): string
    {
        if (! empty($doctor['deleted_at'])) {
            return 'Deleted';
        }

        return ucfirst((string) ($doctor['status'] ?? 'Unknown'));
    }

    private function doctorPdfTable(array $doctors): string
    {
        $html = '<table><thead><tr><th>ID</th><th>Doctor</th><th>Email</th>'
            . '<th>Phone</th><th>Registration</th><th>Qualification</th>'
            . '<th>Specializations</th><th>Experience</th><th>Fee</th>'
            . '<th>Verification</th><th>Status</th></tr></thead><tbody>';

        foreach ($doctors as $doctor) {
            $values = [
                $doctor['user_id'] ?? '',
                $doctor['name'] ?? '',
                $doctor['email'] ?? '',
                $doctor['phone'] ?? '',
                $doctor['registration_number'] ?? '',
                $doctor['qualification'] ?? '',
                $doctor['specializations'] ?? '',
                $doctor['experience_years'] ?? '',
                $doctor['consultation_fee'] ?? '',
                $doctor['verification_status'] ?? '',
                $this->exportDoctorAccountStatus($doctor),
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

    private function temporaryDoctorExportFile(): string
    {
        $directory = WRITEPATH . 'cache/exports';
        if (
            ! is_dir($directory)
            && ! mkdir($directory, 0750, true)
            && ! is_dir($directory)
        ) {
            throw new RuntimeException('Unable to prepare export directory.');
        }

        $file = tempnam($directory, 'doctor_export_');
        if ($file === false) {
            throw new RuntimeException('Unable to create temporary export file.');
        }

        return $file;
    }

    private function downloadDoctorExport(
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
                log_message('warning', 'Unable to remove temporary doctor export file.');
            }
        });

        return $response;
    }

    private function changeDoctorDeletionState(
        int $userId,
        bool $restore
    ): ResponseInterface {
        $actorUserId = $this->getActorUserId();
        if ($actorUserId === null) {
            return $this->errorResponse('Authentication is required.', 401);
        }

        try {
            $result = $restore
                ? $this->doctorProfileService->restoreDoctor(
                    $userId,
                    $actorUserId,
                    $this->requestContext()
                )
                : $this->doctorProfileService->softDeleteDoctor(
                    $userId,
                    $actorUserId,
                    $this->requestContext()
                );

            return $this->response->setJSON([
                'success' => true,
                'message' => $restore
                    ? 'Doctor restored successfully.'
                    : 'Doctor soft-deleted successfully.',
                'data' => $result,
            ]);
        } catch (DomainException $e) {
            return $this->errorResponse($e->getMessage(), 403);
        } catch (RuntimeException $e) {
            return $this->handleRuntimeException($e);
        } catch (Throwable $e) {
            log_message(
                'error',
                '[DoctorController::changeDoctorDeletionState] ' . $e->getMessage()
            );

            return $this->errorResponse(
                $restore ? 'Unable to restore doctor.' : 'Unable to delete doctor.',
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

    private function getDoctorProfileIdForUser(int $userId): int
    {
        $profile = db_connect()
            ->table('doctor_profiles')
            ->select('id')
            ->where('user_id', $userId)
            ->get()
            ->getRowArray();

        if ($profile === null) {
            throw new RuntimeException('Doctor profile not found.');
        }

        return (int) $profile['id'];
    }

    private function formatOwnDoctorProfile(array $profile): array
    {
        $doctor = $profile['doctor'] ?? [];
        $user = $profile['user'] ?? [];

        return [
            'doctor' => [
                'id' => (int) ($doctor['id'] ?? 0),
                'registration_number' => $doctor['registration_number'] ?? null,
                'qualification' => $doctor['qualification'] ?? null,
                'experience_years' => (int) ($doctor['experience_years'] ?? 0),
                'consultation_fee' => $doctor['consultation_fee'] ?? null,
                'bio' => $doctor['bio'] ?? null,
                'has_profile_picture' => ! empty($doctor['profile_picture']),
                'verification_status' => $doctor['verification_status'] ?? null,
                'created_at' => $doctor['created_at'] ?? null,
            ],
            'user' => [
                'name' => $user['name'] ?? null,
                'email' => $user['email'] ?? null,
                'phone' => $user['phone'] ?? null,
                'created_at' => $user['created_at'] ?? null,
            ],
            'specializations' => $profile['specializations'] ?? [],
        ];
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


    /**
     * Validate JSON request body.
     */
    private function getJsonPayload(): ?array
    {
        $data = $this->request->getJSON(true);

        if (! is_array($data)) {
            return null;
        }

        return $data;
    }

    /**
     * Reject unexpected request fields.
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
     * Map expected business exceptions to safe API responses.
     */
    private function handleRuntimeException(
        RuntimeException $e
    ): ResponseInterface {
        $message = $e->getMessage();

        if (str_contains($message, 'not found')) {
            return $this->errorResponse(
                $message,
                404
            );
        }

        if (
            str_contains($message, 'already exists')
            || str_contains($message, 'already registered')
        ) {
            return $this->errorResponse(
                $message,
                409
            );
        }

        log_message(
            'error',
            '[DoctorController] Unexpected runtime exception: ' . $message
        );

        return $this->errorResponse(
            'An internal error occurred while processing the request.',
            500
        );
    }
}