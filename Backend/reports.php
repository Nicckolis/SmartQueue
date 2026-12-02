<?php
declare(strict_types=1);
ini_set('display_errors', '0');
require_once __DIR__ . '/report-request.php';

[$status, $body, $format] = handleReportRequest($_SERVER['REQUEST_METHOD'] ?? '', $_GET,
    static function () {
        if (session_status() !== PHP_SESSION_ACTIVE && !session_start(['read_and_close' => true])) {
            throw new RuntimeException('Could not read the PHP session.');
        }
        return $_SESSION['user_id'] ?? null;
    },
    static function (): PDO { return require __DIR__ . '/db.php'; }
);
http_response_code($status);
header('Cache-Control: no-store');
header('X-Content-Type-Options: nosniff');
if ($status === 405) { header('Allow: GET'); }
if ($format === 'pdf') {
    header('Content-Type: application/pdf');
    header('Content-Disposition: attachment; filename="queuesmart-' . ($_GET['section'] ?? 'history') . '.pdf"');
    echo $body;
} else {
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode($body, JSON_INVALID_UTF8_SUBSTITUTE);
}
