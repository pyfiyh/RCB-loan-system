<?php
/**
 * serve_document.php
 * The only sanctioned way to retrieve an uploaded file. Re-checks that the
 * requester is logged in (role-appropriate access could be tightened
 * further per bank policy) before streaming bytes from outside the
 * directly-linkable /uploads path structure.
 */

declare(strict_types=1);

require_once __DIR__ . '/config/session.php';
require_once __DIR__ . '/config/db.php';
require_once __DIR__ . '/classes/DocumentService.php';

requireLogin();

$documentId = (int) ($_GET['id'] ?? 0);
if ($documentId <= 0) {
    http_response_code(400);
    die('Invalid document id.');
}

try {
    $docs = new DocumentService();
    $document = $docs->getById($documentId);
    $path = $docs->absolutePath($document);

    if (!is_file($path)) {
        http_response_code(404);
        die('File not found on disk.');
    }

    header('Content-Type: ' . $document['mime_type']);
    header('Content-Disposition: inline; filename="' . basename($document['original_filename']) . '"');
    header('Content-Length: ' . filesize($path));
    header('X-Content-Type-Options: nosniff');
    readfile($path);
} catch (Throwable $e) {
    http_response_code(404);
    die('Document not found.');
}
