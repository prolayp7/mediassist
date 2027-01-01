<?php

namespace App\Services;

use CodeIgniter\HTTP\Files\UploadedFile;
use Config\KnowledgeBase;
use InvalidArgumentException;
use RuntimeException;
use Throwable;

class PrivateKnowledgeStorageService
{
    private KnowledgeBase $config;

    public function __construct(?KnowledgeBase $config = null)
    {
        $this->config = $config ?? config(KnowledgeBase::class);
    }

    public function initializeDirectories(): array
    {
        $directories = [
            $this->resolveConfiguredDirectory(
                $this->config->quarantineDirectory
            ),
            $this->resolveConfiguredDirectory(
                $this->config->originalsDirectory
            ),
            $this->resolveConfiguredDirectory(
                $this->config->temporaryDirectory
            ),
        ];

        foreach ($directories as $directory) {
            $this->assertDirectoryIsNotPubliclyExposed($directory);
            $this->assertNoSymlinkComponents($directory);

            if (is_link($directory)) {
                throw new RuntimeException(
                    'Knowledge storage directory cannot be a symbolic link.'
                );
            }

            if (
                ! is_dir($directory)
                && ! mkdir($directory, 0750, true)
                && ! is_dir($directory)
            ) {
                throw new RuntimeException(
                    'Unable to initialize private knowledge storage.'
                );
            }
        }

        return [
            'quarantine' => $this->normalizeRelativeKey(
                $this->config->quarantineDirectory
            ),
            'originals' => $this->normalizeRelativeKey(
                $this->config->originalsDirectory
            ),
            'temporary' => $this->normalizeRelativeKey(
                $this->config->temporaryDirectory
            ),
        ];
    }

    public function allocateFinalStorageKey(string $extension): string
    {
        $this->initializeDirectories();
        $extension = strtolower(trim($extension));

        if (
            $extension === ''
            || preg_match('/\A[a-z0-9]{1,20}\z/', $extension) !== 1
        ) {
            throw new InvalidArgumentException(
                'Invalid knowledge document file extension.'
            );
        }

        $directory = $this->resolveConfiguredDirectory(
            $this->config->originalsDirectory
        );
        $fileName = $this->generateAvailableFileName(
            $extension,
            $directory
        );

        return $this->joinRelativeKey(
            $this->normalizeRelativeKey(
                $this->config->originalsDirectory
            ),
            $fileName
        );
    }

    public function storeInQuarantine(UploadedFile $file): array
    {
        $this->initializeDirectories();
        $this->validateUploadedFile($file);

        $extension = strtolower(pathinfo(
            basename($file->getClientName()),
            PATHINFO_EXTENSION
        ));

        if (! in_array($extension, $this->config->allowedExtensions, true)) {
            throw new InvalidArgumentException(
                'The knowledge document format is not supported.'
            );
        }

        $this->validateMimeType($extension, $file->getMimeType());
        $this->validateFileSignature($extension, $file->getTempName());

        $fileName = $this->generateAvailableFileName(
            $extension,
            $this->resolveConfiguredDirectory(
                $this->config->quarantineDirectory
            )
        );
        $storageKey = $this->joinRelativeKey(
            $this->normalizeRelativeKey(
                $this->config->quarantineDirectory
            ),
            $fileName
        );
        $destination = $this->privatePath($storageKey);
        $this->copyExclusive($file->getTempName(), $destination);

        $sha256 = $this->calculateSha256($storageKey);
        $fileSize = filesize($destination);

        if ($fileSize === false || $fileSize !== $file->getSize()) {
            $this->removeKnownFile($storageKey);

            throw new RuntimeException(
                'Knowledge document storage verification failed.'
            );
        }

        return [
            'storage_key' => $storageKey,
            'sha256' => $sha256,
            'file_size' => $fileSize,
            'mime_type' => $file->getMimeType(),
            'file_extension' => $extension,
        ];
    }

    public function calculateSha256(string $relativeStorageKey): string
    {
        $path = $this->privatePath($relativeStorageKey);
        $this->assertSafeRegularFile($path);

        $hash = hash_file('sha256', $path);

        if (! is_string($hash) || strlen($hash) !== 64) {
            throw new RuntimeException(
                'Unable to calculate knowledge document hash.'
            );
        }

        return $hash;
    }

    public function verifyExistingFileHash(
        string $relativeStorageKey,
        string $expectedSha256
    ): bool {
        $this->validateSha256($expectedSha256);

        $path = $this->privatePath($relativeStorageKey);
        if (! is_file($path) || is_link($path)) {
            return false;
        }

        return hash_equals(
            strtolower($expectedSha256),
            $this->calculateSha256($relativeStorageKey)
        );
    }

    public function openVerifiedOriginal(
        string $relativeStorageKey,
        string $expectedSha256,
        int $expectedLength
    ): array {
        $this->validateSha256($expectedSha256);
        $this->assertAllowedStorageKey(
            $relativeStorageKey,
            $this->config->originalsDirectory
        );

        $path = $this->privatePath($relativeStorageKey);
        $this->assertNoSymlinkComponents($path);
        $this->assertSafeRegularFile($path);

        $stat = stat($path);
        $actualLength = $stat === false
            ? null
            : (int) $stat['size'];

        if ($actualLength !== $expectedLength) {
            throw new InvalidArgumentException(
                'Knowledge document length does not match.'
            );
        }

        $handle = fopen($path, 'rb');
        if ($handle === false) {
            throw new RuntimeException(
                'Unable to open authorized knowledge document.'
            );
        }

        $hash = hash_init('sha256');
        if (! hash_update_stream($hash, $handle)) {
            fclose($handle);
            throw new RuntimeException(
                'Unable to verify authorized knowledge document.'
            );
        }
        $actualHash = hash_final($hash);

        if (! hash_equals(
            strtolower($expectedSha256),
            $actualHash
        )) {
            fclose($handle);
            throw new InvalidArgumentException(
                'Knowledge document hash does not match.'
            );
        }

        rewind($handle);

        return [
            'handle' => $handle,
            'sha256' => $actualHash,
            'length' => $actualLength,
        ];
    }

    public function inspectStorageState(
        string $quarantineStorageKey,
        string $finalStorageKey,
        string $expectedSha256
    ): array {
        $this->validateSha256($expectedSha256);
        $this->assertAllowedStorageKey(
            $quarantineStorageKey,
            $this->config->quarantineDirectory
        );
        $this->assertAllowedStorageKey(
            $finalStorageKey,
            $this->config->originalsDirectory
        );

        $sourcePath = $this->privatePath($quarantineStorageKey);
        $destinationPath = $this->privatePath($finalStorageKey);
        $sourcePresent = $this->safeRegularFileExists($sourcePath);
        $destinationPresent = $this->safeRegularFileExists($destinationPath);
        $sourceMatches = $sourcePresent
            && hash_equals(
                strtolower($expectedSha256),
                $this->calculateSha256($quarantineStorageKey)
            );
        $destinationMatches = $destinationPresent
            && hash_equals(
                strtolower($expectedSha256),
                $this->calculateSha256($finalStorageKey)
            );

        $state = match (true) {
            ! $sourcePresent && ! $destinationPresent =>
                'source_missing_destination_missing',
            $sourcePresent && ! $destinationPresent =>
                'source_present_destination_missing',
            ! $sourcePresent && $destinationPresent && $destinationMatches =>
                'source_missing_destination_present_matching',
            ! $sourcePresent && $destinationPresent =>
                'source_missing_destination_present_mismatch',
            $sourcePresent && $destinationPresent && $sourceMatches && $destinationMatches =>
                'source_present_destination_present_matching',
            $sourcePresent && $destinationPresent =>
                'source_present_destination_present_mismatch',
            default => 'ambiguous',
        };

        return [
            'state' => $state,
            'source_present' => $sourcePresent,
            'destination_present' => $destinationPresent,
            'source_matches_expected_hash' => $sourceMatches,
            'destination_matches_expected_hash' => $destinationMatches,
            'is_recoverable' => in_array(
                $state,
                [
                    'source_present_destination_missing',
                    'source_missing_destination_present_matching',
                    'source_present_destination_present_matching',
                ],
                true
            ),
        ];
    }

    public function promote(
        string $quarantineStorageKey,
        string $finalStorageKey,
        string $expectedSha256
    ): array {
        $state = $this->inspectStorageState(
            $quarantineStorageKey,
            $finalStorageKey,
            $expectedSha256
        );

        if (
            $state['state'] === 'source_missing_destination_missing'
            || str_contains($state['state'], 'mismatch')
        ) {
            return [
                'success' => false,
                'status' => 'failed',
                'state' => $state['state'],
                'cleanup_required' => false,
            ];
        }

        if (
            $state['state'] === 'source_missing_destination_present_matching'
        ) {
            return [
                'success' => true,
                'status' => 'promoted',
                'state' => $state['state'],
                'cleanup_required' => false,
            ];
        }

        if (
            $state['state'] === 'source_present_destination_present_matching'
        ) {
            return [
                'success' => true,
                'status' => 'promoted',
                'state' => $state['state'],
                'cleanup_required' => true,
            ];
        }

        $destination = $this->privatePath($finalStorageKey);
        $this->copyExclusive(
            $this->privatePath($quarantineStorageKey),
            $destination
        );

        if (
            ! $this->verifyExistingFileHash(
                $finalStorageKey,
                $expectedSha256
            )
        ) {
            $this->removeKnownFile($finalStorageKey);

            return [
                'success' => false,
                'status' => 'failed',
                'state' => 'destination_hash_mismatch',
                'cleanup_required' => false,
            ];
        }

        $sourceRemoved = unlink($this->privatePath($quarantineStorageKey));

        return [
            'success' => true,
            'status' => $sourceRemoved
                ? 'promoted'
                : 'promoted',
            'state' => $sourceRemoved
                ? 'source_present_destination_missing'
                : 'source_present_destination_present_matching',
            'cleanup_required' => ! $sourceRemoved,
        ];
    }

    public function cleanupKnownOperationFiles(
        string $quarantineStorageKey,
        string $finalStorageKey,
        string $expectedSha256
    ): array {
        $this->validateSha256($expectedSha256);
        $this->assertAllowedStorageKey(
            $quarantineStorageKey,
            $this->config->quarantineDirectory
        );
        $this->assertAllowedStorageKey(
            $finalStorageKey,
            $this->config->originalsDirectory
        );

        $removed = [];
        $blocked = [];

        foreach (
            [
                'quarantine' => $quarantineStorageKey,
                'originals' => $finalStorageKey,
            ] as $location => $storageKey
        ) {
            $path = $this->privatePath($storageKey);

            if (is_link($path)) {
                throw new RuntimeException(
                    'Knowledge storage cleanup target is unsafe.'
                );
            }

            if (! is_file($path) || is_link($path)) {
                continue;
            }

            if (
                ! hash_equals(
                    strtolower($expectedSha256),
                    $this->calculateSha256($storageKey)
                )
            ) {
                $blocked[] = $location;
                continue;
            }

            if (unlink($path)) {
                $removed[] = $location;
            } else {
                $blocked[] = $location;
            }
        }

        return [
            'removed' => $removed,
            'blocked' => $blocked,
        ];
    }

    public function validateRelativeStorageKey(string $relativeStorageKey): string
    {
        return $this->normalizeRelativeKey($relativeStorageKey);
    }

    private function validateUploadedFile(UploadedFile $file): void
    {
        if (! $file->isValid()) {
            throw new InvalidArgumentException(
                'The knowledge document upload is invalid.'
            );
        }

        $size = $file->getSize();
        if (
            ! is_int($size)
            || $size <= 0
            || $size > $this->config->maxUploadSizeBytes
        ) {
            throw new InvalidArgumentException(
                'The knowledge document exceeds the configured upload limit.'
            );
        }

        $tempPath = $file->getTempName();
        if (! is_file($tempPath) || is_link($tempPath) || ! is_readable($tempPath)) {
            throw new InvalidArgumentException(
                'The knowledge document upload is unavailable.'
            );
        }
    }

    private function validateMimeType(string $extension, string $mimeType): void
    {
        $permittedMimeTypes = $this->config->permittedMimeTypes[$extension]
            ?? [];

        if (! in_array(strtolower($mimeType), $permittedMimeTypes, true)) {
            throw new InvalidArgumentException(
                'The knowledge document MIME type is not supported.'
            );
        }
    }

    private function validateFileSignature(
        string $extension,
        string $tempPath
    ): void {
        $handle = fopen($tempPath, 'rb');
        if ($handle === false) {
            throw new InvalidArgumentException(
                'The knowledge document signature cannot be verified.'
            );
        }

        try {
            $header = fread($handle, 8);
        } finally {
            fclose($handle);
        }

        if (! is_string($header)) {
            throw new InvalidArgumentException(
                'The knowledge document signature cannot be verified.'
            );
        }

        $valid = match ($extension) {
            'pdf' => str_starts_with($header, '%PDF-'),
            'docx' => str_starts_with($header, "PK\x03\x04"),
            'txt', 'md' => ! str_contains($header, "\0"),
            default => false,
        };

        if (! $valid) {
            throw new InvalidArgumentException(
                'The knowledge document signature is not valid.'
            );
        }
    }

    private function generateAvailableFileName(
        string $extension,
        string $directory
    ): string
    {
        for ($attempt = 0; $attempt < 20; $attempt++) {
            $fileName = bin2hex(random_bytes(16)) . '.' . $extension;
            $path = $directory . DIRECTORY_SEPARATOR . $fileName;

            if (! file_exists($path) && ! is_link($path)) {
                return $fileName;
            }
        }

        throw new RuntimeException(
            'Unable to allocate a collision-safe storage filename.'
        );
    }

    private function copyExclusive(string $source, string $destination): void
    {
        $this->assertSafeRegularFile($source);
        $destinationDirectory = dirname($destination);

        if (
            ! is_dir($destinationDirectory)
            || is_link($destinationDirectory)
        ) {
            throw new RuntimeException(
                'Knowledge storage destination is unavailable.'
            );
        }

        $sourceHandle = fopen($source, 'rb');
        $destinationHandle = @fopen($destination, 'x+b');

        if ($sourceHandle === false || $destinationHandle === false) {
            if (is_resource($sourceHandle)) {
                fclose($sourceHandle);
            }
            if (is_resource($destinationHandle)) {
                fclose($destinationHandle);
            }

            throw new RuntimeException(
                'Unable to create knowledge document storage without overwriting.'
            );
        }

        try {
            if (stream_copy_to_stream($sourceHandle, $destinationHandle) === false) {
                throw new RuntimeException(
                    'Unable to copy knowledge document storage.'
                );
            }

            if (function_exists('fsync')) {
                fsync($destinationHandle);
            }
        } catch (Throwable $exception) {
            fclose($destinationHandle);
            fclose($sourceHandle);
            $this->removeKnownFile(
                $this->relativeKeyForAbsolutePath($destination)
            );

            throw $exception;
        }

        fclose($destinationHandle);
        fclose($sourceHandle);
    }

    private function assertSafeRegularFile(string $path): void
    {
        if (
            ! is_file($path)
            || is_link($path)
            || ! is_readable($path)
        ) {
            throw new RuntimeException(
                'Knowledge document file is unavailable or unsafe.'
            );
        }
    }

    private function safeRegularFileExists(string $path): bool
    {
        if (is_link($path)) {
            throw new RuntimeException(
                'Knowledge storage contains an unsafe symbolic link.'
            );
        }

        return is_file($path);
    }

    private function removeKnownFile(string $relativeStorageKey): void
    {
        $path = $this->privatePath($relativeStorageKey);

        if (! file_exists($path) && ! is_link($path)) {
            return;
        }

        if (is_link($path) || ! is_file($path)) {
            throw new RuntimeException(
                'Knowledge storage cleanup target is unsafe.'
            );
        }

        if (! unlink($path)) {
            throw new RuntimeException(
                'Unable to clean up knowledge document storage.'
            );
        }
    }

    private function privatePath(string $relativeStorageKey): string
    {
        $relativeStorageKey = $this->normalizeRelativeKey(
            $relativeStorageKey
        );

        return rtrim(WRITEPATH, DIRECTORY_SEPARATOR)
            . DIRECTORY_SEPARATOR
            . str_replace('/', DIRECTORY_SEPARATOR, $relativeStorageKey);
    }

    private function assertAllowedStorageKey(
        string $relativeStorageKey,
        string $configuredDirectory
    ): void {
        $normalizedKey = $this->normalizeRelativeKey($relativeStorageKey);
        $normalizedDirectory = $this->normalizeRelativeKey(
            $configuredDirectory
        );

        if (
            $normalizedKey === $normalizedDirectory
            || ! str_starts_with(
                $normalizedKey,
                $normalizedDirectory . '/'
            )
        ) {
            throw new InvalidArgumentException(
                'The knowledge storage key is outside its configured directory.'
            );
        }
    }

    private function normalizeRelativeKey(string $relativeStorageKey): string
    {
        $relativeStorageKey = str_replace('\\', '/', trim($relativeStorageKey));

        if (
            $relativeStorageKey === ''
            || str_starts_with($relativeStorageKey, '/')
            || preg_match('#^[A-Za-z]:/#', $relativeStorageKey) === 1
            || str_contains($relativeStorageKey, "\0")
        ) {
            throw new InvalidArgumentException(
                'Invalid knowledge storage key.'
            );
        }

        $segments = explode('/', $relativeStorageKey);
        foreach ($segments as $segment) {
            if (
                $segment === ''
                || $segment === '.'
                || $segment === '..'
            ) {
                throw new InvalidArgumentException(
                    'Invalid knowledge storage key.'
                );
            }
        }

        return implode('/', $segments);
    }

    private function resolveConfiguredDirectory(string $configuredDirectory): string
    {
        $normalized = $this->normalizeRelativeKey($configuredDirectory);

        return rtrim(WRITEPATH, DIRECTORY_SEPARATOR)
            . DIRECTORY_SEPARATOR
            . str_replace('/', DIRECTORY_SEPARATOR, $normalized);
    }

    private function assertDirectoryIsNotPubliclyExposed(string $directory): void
    {
        $publicRoot = rtrim(
            str_replace('\\', '/', FCPATH),
            '/'
        );
        $privateRoot = rtrim(
            str_replace('\\', '/', WRITEPATH),
            '/'
        );

        $normalizedDirectory = rtrim(
            str_replace('\\', '/', $directory),
            '/'
        );

        if (
            $normalizedDirectory === $publicRoot
            || str_starts_with($normalizedDirectory, $publicRoot . '/')
        ) {
            throw new RuntimeException(
                'Knowledge storage must remain outside the public webroot.'
            );
        }

        if (
            $normalizedDirectory !== $privateRoot
            && ! str_starts_with($normalizedDirectory, $privateRoot . '/')
        ) {
            throw new RuntimeException(
                'Knowledge storage must remain under the private writable root.'
            );
        }
    }

    private function assertNoSymlinkComponents(string $directory): void
    {
        $relativeDirectory = $this->normalizeRelativeKey(
            substr(
                str_replace('\\', '/', $directory),
                strlen(rtrim(str_replace('\\', '/', WRITEPATH), '/') . '/')
            )
        );
        $current = rtrim(WRITEPATH, DIRECTORY_SEPARATOR);

        foreach (explode('/', $relativeDirectory) as $segment) {
            $current .= DIRECTORY_SEPARATOR . $segment;

            if (is_link($current)) {
                throw new RuntimeException(
                    'Knowledge storage directory cannot contain symbolic links.'
                );
            }
        }
    }

    private function joinRelativeKey(string $directory, string $fileName): string
    {
        return rtrim($directory, '/') . '/' . $fileName;
    }

    private function validateSha256(string $sha256): void
    {
        if (preg_match('/\A[a-f0-9]{64}\z/i', $sha256) !== 1) {
            throw new InvalidArgumentException(
                'Invalid knowledge document SHA-256.'
            );
        }
    }

    private function relativeKeyForAbsolutePath(string $absolutePath): string
    {
        $root = rtrim(WRITEPATH, DIRECTORY_SEPARATOR)
            . DIRECTORY_SEPARATOR;
        $normalizedPath = str_replace('\\', '/', $absolutePath);
        $normalizedRoot = str_replace('\\', '/', $root);

        if (! str_starts_with($normalizedPath, $normalizedRoot)) {
            throw new RuntimeException(
                'Knowledge storage path is outside the private root.'
            );
        }

        return $this->normalizeRelativeKey(
            substr($normalizedPath, strlen($normalizedRoot))
        );
    }
}
