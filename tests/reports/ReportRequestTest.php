<?php
declare(strict_types=1);
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
require_once __DIR__ . '/../../Backend/report-request.php';

final class ReportRequestTest extends TestCase
{
    public static function invalidRequests(): iterable
    {
        yield 'wrong method' => ['POST', [], 3, 405];
        foreach ([null, false, [], 0, -1, 'abc'] as $id) { yield ['GET', [], $id, 401]; }
        foreach ([['from' => '2026-02-30'], ['to' => '2026-13-01'], ['from' => '11/30/2026'],
            ['from' => []], ['to' => true], ['from' => '2026-12-01', 'to' => '2026-11-30'],
            ['serviceId' => 0], ['serviceId' => -1], ['serviceId' => []], ['serviceId' => true],
            ['serviceId' => '1 OR 1=1'], ['userId' => 1], ['format' => 'unsupported'],
            ['format' => []], ['section' => 'passwords'], ['section' => []]] as $query) {
            yield ['GET', $query, 3, 400];
        }
    }

    #[DataProvider('invalidRequests')]
    public function testRejectsInvalidRequestsBeforeConnecting(string $method, array $query, mixed $id, int $expected): void
    {
        [$status, $body, $format] = handleReportRequest($method, $query, fn() => $id,
            function () { self::fail('Invalid requests must not open the database.'); });
        self::assertSame($expected, $status);
        self::assertArrayHasKey('error', $body);
        self::assertSame('json', $format);
    }

    public function testValidDatesAndOptionalFilters(): void
    {
        self::assertSame(['from' => null, 'to' => null, 'serviceId' => null], validateReportFilters([]));
        self::assertSame(['from' => '2024-02-29', 'to' => '2024-02-29', 'serviceId' => 1],
            validateReportFilters(['from' => '2024-02-29', 'to' => '2024-02-29', 'serviceId' => '1']));
    }

    public function testHidesInternalDatabaseErrors(): void
    {
        [$status, $body, $format] = handleReportRequest('GET', ['format' => 'pdf'], fn() => 3,
            function () { throw new RuntimeException('private connection details'); });
        self::assertSame(500, $status);
        self::assertStringNotContainsString('private', $body['error']);
        self::assertSame('json', $format);
    }

}
