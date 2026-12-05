<?php
declare(strict_types=1);

require_once __DIR__ . '/../includes/auth.php';
require_auth(['admin', 'staff', 'cashier']);
require_once __DIR__ . '/../config/database.php';

$orderIdInput = $_GET['order_id'] ?? '';
if (!is_string($orderIdInput) || !ctype_digit($orderIdInput) || (int) $orderIdInput < 1) {
    http_response_code(404);
    exit('Payment proof not found.');
}

$statement = $pdo->prepare(
    'SELECT payment_proof_path
     FROM orders
     WHERE id = :id AND order_source = :order_source
       AND payment_status = :payment_status
     LIMIT 1'
);
$statement->execute([
    'id' => (int) $orderIdInput,
    'order_source' => 'online',
    'payment_status' => 'proof_submitted',
]);
$relativePath = $statement->fetchColumn();
if (!is_string($relativePath)
    || !preg_match('#^uploads/[a-f0-9]{32}\.(?:jpg|jpeg|png)$#D', $relativePath)) {
    http_response_code(404);
    exit('Payment proof not found.');
}

$uploadDirectory = realpath(__DIR__ . '/../uploads');
$imagePath = realpath(__DIR__ . '/../' . $relativePath);
if ($uploadDirectory === false || $imagePath === false
    || strpos($imagePath, $uploadDirectory . DIRECTORY_SEPARATOR) !== 0
    || !is_file($imagePath)) {
    http_response_code(404);
    exit('Payment proof not found.');
}

$fileInfo = new finfo(FILEINFO_MIME_TYPE);
$mimeType = $fileInfo->file($imagePath);
if (!in_array($mimeType, ['image/jpeg', 'image/png'], true)) {
    http_response_code(415);
    exit('Unsupported payment proof format.');
}

header('Content-Type: ' . $mimeType);
header('Content-Length: ' . (string) filesize($imagePath));
header('Content-Disposition: inline; filename="payment-proof.' . ($mimeType === 'image/png' ? 'png' : 'jpg') . '"');
header('Cache-Control: no-store, private');
header('X-Content-Type-Options: nosniff');
readfile($imagePath);
