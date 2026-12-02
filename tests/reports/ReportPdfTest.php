<?php
declare(strict_types=1);
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
require_once __DIR__ . '/../../Backend/report-pdf.php';
require_once __DIR__ . '/ReportFixture.php';

final class ReportPdfTest extends TestCase
{
    public static function sections(): iterable
    {
        foreach (['summary', 'users', 'services', 'history'] as $section) { yield [$section]; }
    }

    #[DataProvider('sections')]
    public function testEachSectionProducesAnActualPdf(string $section): void
    {
        $pdf = queueReportPdf(reportPdfFixture(), $section);
        self::assertStringStartsWith('%PDF-', $pdf);
        self::assertStringEndsWith('%%EOF', trim($pdf));
        self::assertStringContainsString('/Type /Page', $pdf);
        self::assertStringNotContainsString('/JavaScript', $pdf);
    }

    public function testUserTextIsEscapedInsteadOfLoadingHtmlOrRemoteResources(): void
    {
        $report = reportPdfFixture();
        $hostile = '<img src="http://example.invalid/private"><script>alert(1)</script>';
        $report['users'][0]['name'] = $hostile;
        $report['services'][0]['name'] = $hostile;
        $report['services'][0]['description'] = $hostile;
        $report['history'][0]['name'] = $hostile;
        foreach (['users', 'services', 'history'] as $section) {
            $html = queueReportPdfHtml($report, $section);
            self::assertStringNotContainsString('<img ', $html);
            self::assertStringNotContainsString('<script>', $html);
            self::assertStringContainsString('&lt;img', $html);
        }
    }

    public function testFiltersUnicodeAndMissingOrZeroWaitAreRepresented(): void
    {
        $report = reportPdfFixture();
        $report['history'][1]['waitMinutes'] = 0;
        $html = queueReportPdfHtml($report, 'history');
        foreach (['2026-11-30', 'Prescription Pickup (ID 1)', 'UTC', 'José Núñez', '<td>N/A</td>', '<td>0</td>'] as $value) {
            self::assertStringContainsString($value, $html);
        }
        $report['filters'] = ['from' => null, 'to' => null, 'serviceId' => null];
        self::assertStringContainsString('All services', queueReportPdfHtml($report, 'summary'));
        self::assertStringContainsString('All dates', queueReportPdfHtml($report, 'summary'));
    }

    public function testEmptyReportsStillHaveReadableContent(): void
    {
        $report = reportPdfFixture();
        $report['users'] = $report['services'] = $report['history'] = [];
        $report['filters']['serviceId'] = null;
        foreach (['users' => 'No registered accounts.', 'services' => 'No services available.',
            'history' => 'No queue visits match these filters.'] as $section => $message) {
            self::assertStringContainsString($message, queueReportPdfHtml($report, $section));
            self::assertStringStartsWith('%PDF-', queueReportPdf($report, $section));
        }
    }

    public function testLongHistoryContinuesAcrossMultiplePages(): void
    {
        $report = reportPdfFixture();
        $row = $report['history'][1];
        $report['history'] = [];
        for ($id = 1; $id <= 80; $id++) { $report['history'][] = array_replace($row, ['entryId' => $id]); }
        $pdf = queueReportPdf($report, 'history');
        self::assertGreaterThan(1, preg_match_all('/\/Type\s*\/Page\b/', $pdf));
    }

    public function testUnknownSectionIsRejected(): void
    {
        $this->expectException(ServiceActionException::class);
        $this->expectExceptionCode(400);
        queueReportPdf(reportPdfFixture(), 'unknown');
    }
}
