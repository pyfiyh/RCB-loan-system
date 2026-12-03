<?php
/**
 * classes/DocumentService.php
 *
 * Validates and stores uploaded KYC/collateral documents outside the web
 * root's directly-executable path, and serves them back out only through
 * serve_document.php (which re-checks auth on every download) rather than
 * direct linking.
 */

declare(strict_types=1);

require_once __DIR__ . '/../config/db.php';

class DocumentUploadException extends Exception {}

class DocumentService
{
    private const ALLOWED_MIME = [
        'image/jpeg' => 'jpg',
        'image/png'  => 'png',
        'application/pdf' => 'pdf',
    ];
    private const MAX_BYTES = 5 * 1024 * 1024; // 5 MB

    private PDO $db;
    private string $uploadRoot;

    public function __construct(?PDO $db = null)
    {
        $this->db = $db ?? Database::getConnection();

        $root = __DIR__ . '/../uploads';
        if (!is_dir($root)) {
            mkdir($root, 0750, true);
        }
        $this->uploadRoot = realpath($root);
    }

    /**
     * @param array  $file       A single entry from $_FILES
     * @param string $ownerType  'LOAN' | 'CUSTOMER'
     */
    public function store(array $file, string $ownerType, int $ownerId, int $uploadedBy, string $docType): array
    {
        if (!in_array($ownerType, ['LOAN', 'CUSTOMER'], true)) {
            throw new DocumentUploadException('Invalid document owner type.');
        }

        if (($file['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK) {
            throw new DocumentUploadException('Upload failed (error code ' . ($file['error'] ?? 'unknown') . ').');
        }

        if ($file['size'] > self::MAX_BYTES) {
            throw new DocumentUploadException('File exceeds the 5 MB limit.');
        }

        // Never trust the client-supplied MIME type - inspect the actual bytes.
        $finfo = new finfo(FILEINFO_MIME_TYPE);
        $detectedMime = $finfo->file($file['tmp_name']);
        if (!isset(self::ALLOWED_MIME[$detectedMime])) {
            throw new DocumentUploadException('Only JPG, PNG, or PDF files are accepted.');
        }

        $extension = self::ALLOWED_MIME[$detectedMime];
        $storedFilename = bin2hex(random_bytes(16)) . '.' . $extension;

        $subDir = strtolower($ownerType) . 's'; // "loans" | "customers"
        $destinationDir = $this->uploadRoot . '/' . $subDir . '/' . $ownerId;
        if (!is_dir($destinationDir) && !mkdir($destinationDir, 0750, true) && !is_dir($destinationDir)) {
            throw new DocumentUploadException('Could not prepare storage for this upload.');
        }

        $destination = $destinationDir . '/' . $storedFilename;
        if (!move_uploaded_file($file['tmp_name'], $destination)) {
            throw new DocumentUploadException('Could not save the uploaded file.');
        }

        $stmt = $this->db->prepare(
            'INSERT INTO documents
                (owner_type, owner_id, uploaded_by, doc_type, original_filename, stored_filename, mime_type, file_size_bytes)
             VALUES (:owner_type, :owner_id, :uploaded_by, :doc_type, :original, :stored, :mime, :size)'
        );
        $stmt->execute([
            'owner_type' => $ownerType,
            'owner_id'   => $ownerId,
            'uploaded_by'=> $uploadedBy,
            'doc_type'   => $docType,
            'original'   => basename($file['name']),
            'stored'     => $storedFilename,
            'mime'       => $detectedMime,
            'size'       => $file['size'],
        ]);

        return $this->getById((int) $this->db->lastInsertId());
    }

    public function getById(int $documentId): array
    {
        $stmt = $this->db->prepare('SELECT * FROM documents WHERE id = :id');
        $stmt->execute(['id' => $documentId]);
        $doc = $stmt->fetch();
        if (!$doc) {
            throw new DocumentUploadException('Document not found.');
        }
        return $doc;
    }

    public function absolutePath(array $document): string
    {
        $subDir = strtolower($document['owner_type']) . 's';
        return $this->uploadRoot . '/' . $subDir . '/' . $document['owner_id'] . '/' . $document['stored_filename'];
    }
}
