<?php

namespace App\Controllers\Api;

use App\Controllers\BaseController;
use App\Models\{KnowledgeDocumentModel,KnowledgeDocumentVersionModel};
use App\Services\PrivateKnowledgeStorageService;
use CodeIgniter\HTTP\ResponseInterface;
use InvalidArgumentException;
use RuntimeException;
use Throwable;

class InternalKnowledgeFileController extends BaseController
{
    public function read(int $documentId, int $documentVersionId): ResponseInterface
    {
        $context = $this->request->getServer(
            'DELEGATED_INTERNAL_CONTEXT'
        );
        $context = is_array($context) ? $context : [];

        try {
            $document = (new KnowledgeDocumentModel())
                ->where('id', $documentId)
                ->where('deleted_at', null)
                ->first();
            $version = (new KnowledgeDocumentVersionModel())
                ->where('id', $documentVersionId)
                ->where('document_id', $documentId)
                ->where('status', 'UPLOADED')
                ->first();

            if ($document === null
                || $version === null
                || (int) ($document['current_version_id'] ?? 0)
                !== $documentVersionId
            ) {
                return $this->error(404, 'Document version is unavailable.');
            }

            $expectedSha256 = strtolower(
                (string) ($context['expected_sha256'] ?? '')
            );
            $expectedLength = (int) (
                $context['expected_length'] ?? 0
            );

            if (
                $expectedSha256
                !== strtolower((string) $version['sha256'])
                || $expectedLength
                !== (int) $version['file_size']
                || ! in_array(
                    (string) $document['status'],
                    ['READY_FOR_INGESTION', 'INDEXED'],
                    true
                )
            ) {
                return $this->error(
                    409,
                    'Document version is not valid for file transfer.'
                );
            }

            $storage = new PrivateKnowledgeStorageService();
            $file = $storage->openVerifiedOriginal(
                (string) $version['storage_key'],
                $expectedSha256,
                $expectedLength
            );
            $handle = $file['handle'];

            $this->response
                ->setStatusCode(200)
                ->setHeader('Content-Type', $version['mime_type'])
                ->setHeader('Content-Length', (string) $expectedLength)
                ->setHeader(
                    'Content-Disposition',
                    'attachment; filename="knowledge-document"'
                )
                ->setHeader('Cache-Control', 'no-store')
                ->setHeader('Pragma', 'no-cache')
                ->setHeader('X-Knowledge-SHA256', $expectedSha256)
                ->setHeader(
                    'X-Knowledge-Length',
                    (string) $expectedLength
                );

            while (! feof($handle)) {
                $chunk = fread($handle, 1024 * 64);
                if ($chunk === false) {
                    fclose($handle);
                    throw new RuntimeException(
                        'File transfer interrupted.'
                    );
                }
                echo $chunk;

                if (connection_aborted()) {
                    break;
                }
            }

            fclose($handle);

            return $this->response;
        } catch (InvalidArgumentException) {
            return $this->error(
                422,
                'Document file validation failed.'
            );
        } catch (Throwable) {
            return $this->error(
                500,
                'Unable to retrieve document file.'
            );
        }
    }

    private function error(int $statusCode, string $message): ResponseInterface
    {
        return $this->response
            ->setStatusCode($statusCode)
            ->setJSON([
                'success' => false,
                'message' => $message,
            ]);
    }
}
