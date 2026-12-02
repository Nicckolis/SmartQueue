<?php
declare(strict_types=1);
require_once __DIR__ . '/report-actions.php';
require_once __DIR__ . '/report-pdf.php';

// Returns [HTTP status, JSON data or PDF bytes, response format].
function handleReportRequest(string $method, array $query, callable $readUserId, callable $openDb): array
{
    if ($method !== 'GET') { return [405, ['error' => 'Use GET to generate reports.'], 'json']; }
    try {
        $id = $readUserId();
        $userId = (is_int($id) || is_string($id))
            ? filter_var($id, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]) : false;
        if ($userId === false) { throw new ServiceActionException('Please log in first.', 401); }
        $format = $query['format'] ?? 'json';
        $section = $query['section'] ?? 'history';
        unset($query['format'], $query['section']);
        if (!in_array($format, ['json', 'pdf'], true) || !in_array($section, ['summary', 'users', 'services', 'history'], true)) {
            throw new ServiceActionException('Choose JSON or PDF and a valid report section.', 400);
        }
        validateReportFilters($query);
        $report = generateQueueReport($openDb(), $userId, $query);
        return [200, $format === 'pdf' ? queueReportPdf($report, $section) : ['report' => $report], $format];
    } catch (Throwable $error) {
        if ($error instanceof ServiceActionException && in_array($error->getCode(), [400, 401, 403, 404], true)) {
            return [$error->getCode(), ['error' => $error->getMessage()], 'json'];
        }
        error_log('QueueSmart reporting: ' . $error->getMessage());
        return [500, ['error' => 'The report could not be generated. Please try again.'], 'json'];
    }
}
