<?php
declare(strict_types=1);
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\TestCase;

#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
final class ReportEntryPointTest extends TestCase
{
    public static function requests(): iterable
    {
        yield ['POST', [], 405];
        yield ['GET', [], 401];
        yield ['GET', ['format' => 'pdf'], 401];
    }

    #[DataProvider('requests')]
    public function testRealEndpointRejectsUnauthorizedRequests(string $method, array $query, int $status): void
    {
        $temp = sys_get_temp_dir() . '/queuesmart-report-session-' . bin2hex(random_bytes(8));
        mkdir($temp, 0700);
        session_save_path($temp);
        $_COOKIE = [];
        $_GET = $query;
        $_SERVER['REQUEST_METHOD'] = $method;
        try {
            ob_start();
            try { require __DIR__ . '/../../Backend/reports.php'; }
            finally { $output = ob_get_clean(); }
            self::assertSame($status, http_response_code());
            self::assertArrayHasKey('error', json_decode($output, true, 32, JSON_THROW_ON_ERROR));
        } finally {
            foreach (glob($temp . '/sess_*') ?: [] as $path) { unlink($path); }
            rmdir($temp);
        }
    }
}
