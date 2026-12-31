<?php

namespace App\Services;

use CodeIgniter\Database\BaseConnection;
use CodeIgniter\HTTP\Files\UploadedFile;
use Config\Database;
use RuntimeException;
use Throwable;

class ProfilePictureService
{
    private const ALLOWED_MIME_TYPES = [
        'image/jpeg',
        'image/png',
        'image/webp',
    ];

    private BaseConnection $db;
    private AuditLogService $auditLogService;

    public function __construct(
        ?BaseConnection $db = null,
        ?AuditLogService $auditLogService = null
    ) {
        $this->db = $db ?? Database::connect();
        $this->auditLogService = $auditLogService
            ?? new AuditLogService(null, $this->db);
    }

    public function replaceForProfile(
        string $profileType,
        int $profileId,
        int $userId,
        UploadedFile $file,
        ?string $ipAddress = null,
        ?string $userAgent = null
    ): string {
        $table = $this->profileTable($profileType);
        $directory = $this->profileDirectory($profileType);
        $profile = $this->db->table($table)
            ->select('profile_picture')
            ->where('id', $profileId)
            ->where('user_id', $userId)
            ->get()
            ->getRowArray();

        if ($profile === null) {
            throw new RuntimeException('Profile not found.');
        }

        $oldPath = $profile['profile_picture'] ?? null;
        $newPath = $this->store($file, $directory);

        if (! $this->db->transBegin()) {
            if (! $this->delete($newPath, $directory)) {
                log_message(
                    'error',
                    'Unable to remove uncommitted profile picture: {path}',
                    ['path' => $newPath]
                );
            }

            throw new RuntimeException(
                'Unable to begin profile picture update.'
            );
        }

        try {
            $updated = $this->db->table($table)
                ->where('id', $profileId)
                ->where('user_id', $userId)
                ->update(['profile_picture' => $newPath]);

            if ($updated === false || $this->db->affectedRows() !== 1) {
                throw new RuntimeException(
                    'Unable to update profile picture.'
                );
            }

            $this->auditLogService->record(
                $userId,
                $profileType . '.profile_picture_updated',
                $profileType . '_profile',
                $profileId,
                ['has_profile_picture' => is_string($oldPath) && $oldPath !== ''],
                ['has_profile_picture' => true],
                [],
                $ipAddress,
                $userAgent
            );

            if (! $this->db->transCommit()) {
                throw new RuntimeException(
                    'Unable to save profile picture changes.'
                );
            }
        } catch (Throwable $e) {
            $this->db->transRollback();

            if (! $this->delete($newPath, $directory)) {
                log_message(
                    'error',
                    'Unable to remove uncommitted profile picture: {path}',
                    ['path' => $newPath]
                );
            }

            throw $e;
        }

        if (
            is_string($oldPath)
            && $oldPath !== ''
            && ! $this->delete($oldPath, $directory)
        ) {
            log_message(
                'warning',
                'Unable to remove replaced profile picture: {path}',
                ['path' => $oldPath]
            );
        }

        return $newPath;
    }

    public function read(?string $relativePath, string $profileType): ?array
    {
        $directory = $this->profileDirectory($profileType);
        $prefix = 'uploads/' . $directory . '/';

        if (
            ! is_string($relativePath)
            || ! str_starts_with($relativePath, $prefix)
        ) {
            return null;
        }

        $fileName = substr($relativePath, strlen($prefix));
        if ($fileName === '' || basename($fileName) !== $fileName) {
            return null;
        }

        $filePath = WRITEPATH . $relativePath;
        if (! is_file($filePath) || ! is_readable($filePath)) {
            return null;
        }

        $imageInfo = getimagesize($filePath);
        if (
            $imageInfo === false
            || ! in_array($imageInfo['mime'], self::ALLOWED_MIME_TYPES, true)
        ) {
            return null;
        }

        $image = file_get_contents($filePath);
        if ($image === false) {
            log_message(
                'error',
                'Unable to read profile picture: {path}',
                ['path' => $filePath]
            );

            throw new RuntimeException('Unable to read profile picture.');
        }

        return [
            'mime' => $imageInfo['mime'],
            'body' => $image,
        ];
    }

    private function store(UploadedFile $file, string $directory): string
    {
        if (! $file->isValid()) {
            throw new \InvalidArgumentException(
                'The profile picture upload is invalid.'
            );
        }

        if ($file->getSizeByUnit('kb') > 2048) {
            throw new \InvalidArgumentException(
                'Profile picture must not exceed 2 MB.'
            );
        }

        $mimeType = $file->getMimeType();
        $imageInfo = getimagesize($file->getTempName());

        if (
            ! in_array($mimeType, self::ALLOWED_MIME_TYPES, true)
            || $imageInfo === false
            || ! in_array($imageInfo['mime'], self::ALLOWED_MIME_TYPES, true)
        ) {
            throw new \InvalidArgumentException(
                'Upload a valid JPG, PNG or WEBP image.'
            );
        }

        $uploadDirectory = WRITEPATH . 'uploads/' . $directory;
        if (
            ! is_dir($uploadDirectory)
            && ! mkdir($uploadDirectory, 0750, true)
            && ! is_dir($uploadDirectory)
        ) {
            throw new RuntimeException(
                'Unable to prepare profile picture storage.'
            );
        }

        $fileName = $file->getRandomName();
        $file->move($uploadDirectory, $fileName);

        return 'uploads/' . $directory . '/' . $fileName;
    }

    private function delete(string $relativePath, string $directory): bool
    {
        $prefix = 'uploads/' . $directory . '/';
        if (! str_starts_with($relativePath, $prefix)) {
            return false;
        }

        $fileName = substr($relativePath, strlen($prefix));
        if ($fileName === '' || basename($fileName) !== $fileName) {
            return false;
        }

        $filePath = WRITEPATH . $relativePath;

        return ! is_file($filePath) || unlink($filePath);
    }

    private function profileTable(string $profileType): string
    {
        return match ($profileType) {
            'patient' => 'patient_profiles',
            'doctor' => 'doctor_profiles',
            default => throw new \InvalidArgumentException(
                'Unsupported profile type.'
            ),
        };
    }

    private function profileDirectory(string $profileType): string
    {
        return match ($profileType) {
            'patient' => 'patient-profiles',
            'doctor' => 'doctor-profiles',
            default => throw new \InvalidArgumentException(
                'Unsupported profile type.'
            ),
        };
    }
}
