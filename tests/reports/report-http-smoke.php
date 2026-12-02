<?php
declare(strict_types=1);
// CLI only- creates a fresh fixture database and uses the real login and routes
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
require_once __DIR__ . '/../services/ServiceDb.php';

function reportCheck(bool $ok, string $message): void
{
    if (!$ok) { throw new RuntimeException($message); }
}

function reportHttp(string $url, string $method = 'GET', ?string $cookie = null, ?array $data = null): array
{
    $headers = ['Connection: close'];
    if ($cookie !== null) { $headers[] = 'Cookie: ' . $cookie; }
    if ($data !== null) { $headers[] = 'Content-Type: application/json'; }
    $context = stream_context_create(['http' => ['method' => $method, 'header' => implode("\r\n", $headers),
        'content' => $data === null ? '' : json_encode($data), 'ignore_errors' => true, 'timeout' => 10]]);
    $stream = fopen($url, 'rb', false, $context);
    reportCheck($stream !== false, 'HTTP request failed.');
    try {
        $responseHeaders = stream_get_meta_data($stream)['wrapper_data'];
        preg_match('/^HTTP\/\S+\s+(\d{3})/', $responseHeaders[0], $match);
        return [(int) $match[1], stream_get_contents($stream), $responseHeaders];
    } finally { fclose($stream); }
}

function reportLogin(string $base, string $username): string
{
    [$status, $body, $headers] = reportHttp($base . '/accounts.php?action=login', 'POST', null,
        ['username' => $username, 'password' => 'test-only-password']);
    reportCheck($status === 200 && json_decode($body, true)['ok'] === true, 'Real PHP login failed.');
    foreach ($headers as $header) {
        if (preg_match('/^Set-Cookie: (PHPSESSID=[^;]+)/i', $header, $match)) { return $match[1]; }
    }
    throw new RuntimeException('Login did not return a session cookie.');
}

$temp = sys_get_temp_dir() . '/queuesmart-report-http-' . bin2hex(random_bytes(12));
$fixture = null;
$process = null;
try {
    mkdir($temp . '/sessions', 0700, true);
    $fixture = ServiceDb::create();
    $db = $fixture->db;
    $db->exec("INSERT INTO UserProfile (user_id, first_name, last_name, email) VALUES
        (1,'Ana','Example','ana@example.test'), (2,'Ben','Example','ben@example.test')");
    $db->exec("INSERT INTO Service (service_id, name, description, expected_duration_minutes) VALUES
        (1,'Prescription Pickup','Collect prepared prescriptions',5), (2,'Consultation','Discuss medication',15)");
    $db->exec("INSERT INTO `Queue` (queue_id, service_id) VALUES (1,1), (2,2)");
    $db->exec("INSERT INTO QueueEntry (queue_id,user_id,status,joined_at,completed_at) VALUES
        (1,1,'served','2026-11-30 09:00:00','2026-11-30 09:05:00'),
        (2,2,'served','2026-11-30 09:10:00','2026-11-30 09:25:00'),
        (1,2,'left','2026-11-30 10:00:00','2026-11-30 10:03:00'),
        (1,1,'waiting','2026-11-30 11:00:00',NULL)");
    $root = dirname(__DIR__, 2);
    $env = getenv();
    $env['QUEUESMART_DB_NAME'] = $db->query('SELECT DATABASE()')->fetchColumn();
    $env['QUEUESMART_DB_USER'] = getenv('QUEUESMART_DB_USER') ?: 'root';
    $env['QUEUESMART_DB_HOST'] = '127.0.0.1';
    $env['QUEUESMART_DB_PORT'] = '3306';
    unset($env['PHP_CLI_SERVER_WORKERS']);
    $socket = stream_socket_server('tcp://127.0.0.1:0');
    $address = stream_socket_get_name($socket, false);
    fclose($socket);
    $extensions = str_replace('\\', '/', realpath(ini_get('extension_dir')));
    $sessions = str_replace('\\', '/', "$temp/sessions");
    file_put_contents("$temp/php.ini", "extension_dir=\"$extensions\"\nextension=pdo_mysql\nextension=mbstring\n"
        . "session.save_path=\"$sessions\"\nsession.use_strict_mode=1\n");
    $process = proc_open([PHP_BINARY, '-c', "$temp/php.ini", '-S', $address, '-t', $root],
        [0 => ['file', PHP_OS_FAMILY === 'Windows' ? 'NUL' : '/dev/null', 'r'],
         1 => ['file', "$temp/server.log", 'a'], 2 => ['file', "$temp/server.log", 'a']], $pipes, null, $env);
    reportCheck(is_resource($process), 'Could not start the test server.');
    $ready = false;
    for ($attempt = 0; $attempt < 100; $attempt++) {
        $probe = @stream_socket_client("tcp://$address", $number, $error, 0.1);
        if ($probe !== false) { fclose($probe); $ready = true; break; }
        usleep(50000);
    }
    reportCheck($ready, 'The test server did not start.');
    $base = "http://$address";
    $endpoint = $base . '/Backend/reports.php';
    reportCheck(reportHttp($endpoint)[0] === 401, 'Anonymous JSON request was not rejected.');
    reportCheck(reportHttp($endpoint . '?format=pdf')[0] === 401, 'Anonymous PDF request was not rejected.');
    reportCheck(reportHttp($endpoint, 'POST')[0] === 405, 'Wrong method was not rejected.');
    $user = reportLogin($base, 'test-user-1');
    reportCheck(reportHttp($endpoint, 'GET', $user)[0] === 403, 'Regular user accessed reports.');
    reportCheck(reportHttp($endpoint . '?format=pdf', 'GET', $user)[0] === 403, 'Regular user downloaded PDF.');
    $admin = reportLogin($base, 'test-admin');
    [$status, $body, $headers] = reportHttp($endpoint, 'GET', $admin);
    $report = json_decode($body, true, 32, JSON_THROW_ON_ERROR)['report'] ?? [];
    reportCheck($status === 200 && $report['summary']['visits'] === 4, 'Admin report did not include persisted visits.');
    reportCheck($report['summary']['averageWaitMinutes'] === 10, 'Average wait should be ten minutes.');
    reportCheck(in_array('Cache-Control: no-store', $headers, true), 'Report must not be cached.');
    [$status, $body] = reportHttp($endpoint . '?serviceId=2&from=2026-11-30&to=2026-11-30', 'GET', $admin);
    reportCheck($status === 200 && json_decode($body, true)['report']['summary']['visits'] === 1, 'Filtered report failed.');
    reportCheck(reportHttp($endpoint . '?from=2026-02-30', 'GET', $admin)[0] === 400, 'Invalid date was not rejected.');
    reportCheck(reportHttp($endpoint . '?format=unsupported', 'GET', $admin)[0] === 400, 'Unsupported report format was accepted.');
    foreach (['summary', 'users', 'services', 'history'] as $section) {
        [$status, $pdf, $headers] = reportHttp($endpoint . '?format=pdf&section=' . $section, 'GET', $admin);
        reportCheck($status === 200 && in_array('Content-Type: application/pdf', $headers, true), 'PDF content type failed.');
        reportCheck(in_array('Content-Disposition: attachment; filename="queuesmart-' . $section . '.pdf"', $headers, true), 'PDF attachment header failed.');
        reportCheck(str_starts_with($pdf, '%PDF-') && str_contains($pdf, '%%EOF'), 'Invalid PDF download.');
    }
    reportHttp($base . '/accounts.php?action=logout', 'POST', $admin, []);
    reportCheck(reportHttp($endpoint . '?format=pdf', 'GET', $admin)[0] === 401, 'Logged-out session still downloaded data.');
    echo "PASS: fresh schema, real login, admin/user/anonymous permissions, filters, totals, four PDF downloads, unsupported-format rejection, and logout.\n";
} catch (Throwable $error) {
    fwrite(STDERR, 'FAIL: ' . $error->getMessage() . "\n");
    if (is_file("$temp/server.log")) { fwrite(STDERR, file_get_contents("$temp/server.log")); }
    $failed = true;
} finally {
    if (is_resource($process)) { proc_terminate($process); proc_close($process); }
    $fixture?->drop();
    if (is_dir($temp) && str_starts_with(basename($temp), 'queuesmart-report-http-')) {
        $files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($temp, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST);
        foreach ($files as $file) {
            $file->isDir() && !$file->isLink() ? rmdir($file->getPathname()) : unlink($file->getPathname());
        }
        rmdir($temp);
    }
}
exit(isset($failed) ? 1 : 0);
