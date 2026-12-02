<?php
declare(strict_types=1);
require_once __DIR__ . '/service-actions.php';

function reportPdfText(mixed $value): string
{
    $text = $value === null || $value === '' ? 'N/A' : (string) $value;
    return htmlspecialchars($text, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

function reportPdfTable(array $headers, array $rows, string $emptyMessage): string
{
    $html = '<table><thead><tr>';
    foreach ($headers as $header) { $html .= '<th>' . reportPdfText($header) . '</th>'; }
    $html .= '</tr></thead><tbody>';
    foreach ($rows as $row) {
        $html .= '<tr>';
        foreach ($row as $value) { $html .= '<td>' . reportPdfText($value) . '</td>'; }
        $html .= '</tr>';
    }
    if (!$rows) {
        $html .= '<tr><td colspan="' . count($headers) . '">' . reportPdfText($emptyMessage) . '</td></tr>';
    }
    return $html . '</tbody></table>';
}

function queueReportPdfHtml(array $report, string $section): string
{
    $title = match ($section) {
        'summary' => 'Queue usage statistics',
        'users' => 'Users and customers',
        'services' => 'Service details and queue activity',
        'history' => 'Customer queue participation history',
        default => throw new ServiceActionException('Choose a valid report section.', 400)
    };
    $service = $report['filters']['serviceId'] === null ? 'All services'
        : ($report['services'][0]['name'] ?? 'Service') . ' (ID ' . $report['filters']['serviceId'] . ')';
    $html = '<!DOCTYPE html><html lang="en"><head><meta charset="UTF-8"><title>QueueSmart report</title><style>
        @page { margin: 34pt 32pt 38pt; }
        body { font-family: "DejaVu Sans", sans-serif; font-size: 9pt; color: #25232a; line-height: 1.35; }
        .brand { color: #60002e; font-size: 11pt; font-weight: bold; letter-spacing: 1pt; }
        h1 { font-size: 20pt; margin: 4pt 0 12pt; color: #60002e; }
        h2 { font-size: 12pt; margin: 18pt 0 6pt; page-break-after: avoid; }
        .context { background: #f5edf1; padding: 10pt; margin-bottom: 12pt; }
        .context p { margin: 2pt 0; }
        p { word-wrap: break-word; }
        .note { color: #555; font-size: 8pt; margin: 10pt 0; }
        table { border-collapse: collapse; width: 100%; table-layout: fixed; margin: 8pt 0 12pt; }
        thead { display: table-header-group; }
        tr { page-break-inside: avoid; }
        th { background: #60002e; color: white; font-weight: bold; }
        th, td { padding: 6pt 5pt; border: 0.5pt solid #d9cdd3; text-align: left; vertical-align: top; word-wrap: break-word; font-size: 8pt; }
        tbody tr:nth-child(even) { background: #faf7f9; }
        .service-meta { page-break-inside: avoid; }
    </style></head><body><div class="brand">QUEUESMART / ADMINISTRATOR REPORT</div><h1>'
        . reportPdfText($title) . '</h1><div class="context"><p><strong>Service:</strong> ' . reportPdfText($service)
        . '</p><p><strong>Joined from:</strong> ' . reportPdfText($report['filters']['from'] ?? 'All dates')
        . ' &nbsp; <strong>through:</strong> ' . reportPdfText($report['filters']['to'] ?? 'All dates')
        . ' (inclusive)</p><p><strong>Generated:</strong> ' . reportPdfText($report['generatedAt'])
        . ' &nbsp; <strong>Clock:</strong> ' . reportPdfText($report['clock']) . '</p></div>';
    $countKeys = ['visits', 'served', 'waiting', 'left', 'removed', 'no_show', 'averageWaitMinutes'];
    $countLabels = ['Visits', 'Served', 'Waiting', 'Left', 'Removed', 'No-show', 'Avg. wait (min)'];
    $countValues = static fn(array $row): array => array_map(static fn($key) => $row[$key], $countKeys);
    switch ($section) {
        case 'summary':
            $labels = ['visits' => 'Total visits', 'uniqueUsers' => 'Unique participants',
                'served' => 'Served visits', 'uniqueUsersServed' => 'Unique users served',
                'averageWaitMinutes' => 'Average wait (minutes)', 'waiting' => 'Waiting visits',
                'left' => 'Left visits', 'removed' => 'Removed visits', 'no_show' => 'No-show visits'];
            $rows = [];
            foreach ($labels as $key => $label) { $rows[] = [$label, $report['summary'][$key]]; }
            $html .= reportPdfTable(['Metric', 'Value'], $rows, 'No activity.');
            break;
        case 'users':
            $html .= '<p class="note">All registered accounts are included, even when no visits match the filters.</p>';
            $rows = [];
            foreach ($report['users'] as $user) {
                $rows[] = array_merge([$user['id'], $user['username'], $user['name'], $user['role']], $countValues($user));
            }
            $html .= reportPdfTable(array_merge(['User ID', 'Username', 'Name', 'Role'], $countLabels), $rows, 'No registered accounts.');
            break;
        case 'services':
            if (!$report['services']) { $html .= '<p>No services available.</p>'; }
            foreach ($report['services'] as $item) {
                $html .= '<h2>' . reportPdfText($item['name']) . ' (ID ' . reportPdfText($item['id']) . ')</h2>'
                    . '<p>' . reportPdfText($item['description']) . '</p><div class="service-meta">'
                    . reportPdfTable(['Queue ID', 'Current queue status', 'Expected duration (min)', 'Priority'],
                        [[$item['queueId'], $item['queueStatus'], $item['expectedDuration'], $item['priority']]], '')
                    . reportPdfTable($countLabels, [$countValues($item)], '') . '</div>';
            }
            break;
        case 'history':
            $html .= '<p class="note">' . count($report['history']) . ' visits, newest first.</p>';
            $rows = [];
            foreach ($report['history'] as $visit) {
                $rows[] = [$visit['entryId'], $visit['username'] . ' (ID ' . $visit['userId'] . ')', $visit['name'],
                    $visit['serviceName'], str_replace('_', '-', $visit['status']), $visit['joinedAt'],
                    $visit['completedAt'], $visit['waitMinutes']];
            }
            $html .= reportPdfTable(['Visit ID', 'Username / user ID', 'Customer name', 'Service', 'Outcome',
                'Joined at', 'Completed at', 'Wait (min)'], $rows, 'No queue visits match these filters.');
            break;
    }
    return $html . '<p class="note">Wait time measures joining to being marked served; averages include served visits only.
        N/A means no recorded served-visit wait or no available value. Zero is a measured zero-minute wait.
        Repeat visits count separately; unique users count once.</p><p class="note">Dates filter when visits were joined.
        Outcomes, account details, and service details show their current values, not a historical end-of-day snapshot.</p></body></html>';
}

function queueReportPdf(array $report, string $section): string
{
    $html = queueReportPdfHtml($report, $section);
    $autoload = dirname(__DIR__) . '/vendor/autoload.php';
    if (!is_file($autoload)) { throw new RuntimeException('Run composer install to enable PDF downloads.'); }
    require_once $autoload;
    $options = new \Dompdf\Options();
    $options->set('defaultFont', 'DejaVu Sans');
    $options->set('isRemoteEnabled', false);
    $options->set('isPhpEnabled', false);
    $options->set('isJavascriptEnabled', false);
    $options->set('isFontSubsettingEnabled', true);
    $options->set('chroot', dirname(__DIR__) . '/vendor/dompdf/dompdf');
    $pdf = new \Dompdf\Dompdf($options);
    $pdf->setPaper('A4', 'landscape');
    $pdf->loadHtml($html, 'UTF-8');
    $pdf->render();
    $canvas = $pdf->getCanvas();
    $font = $pdf->getFontMetrics()->getFont('DejaVu Sans');
    $canvas->page_text(32, $canvas->get_height() - 24, 'QueueSmart | Administrator report', $font, 8, [0.35, 0.35, 0.35]);
    $canvas->page_text($canvas->get_width() - 115, $canvas->get_height() - 24, 'Page {PAGE_NUM} of {PAGE_COUNT}', $font, 8, [0.35, 0.35, 0.35]);
    return $pdf->output();
}
