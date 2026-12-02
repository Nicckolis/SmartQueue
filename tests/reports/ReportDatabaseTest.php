<?php
declare(strict_types=1);
use PHPUnit\Framework\TestCase;
require_once __DIR__ . '/../services/ServiceDb.php';
require_once __DIR__ . '/../../Backend/report-request.php';

final class ReportDatabaseTest extends TestCase
{
    private ?ServiceDb $fixture = null;
    private PDO $db;

    protected function setUp(): void
    {
        $this->fixture = ServiceDb::create();
        $this->db = $this->fixture->db;
        $this->db->exec("INSERT INTO UserProfile (user_id, first_name, last_name, email)
            VALUES (1, 'Ana', 'Demo', 'ana@example.test')");
        $this->db->exec("INSERT INTO Service (service_id, name, description, expected_duration_minutes, priority) VALUES
            (1, 'Pickup', 'Collect prescriptions', 5, 'medium'),
            (2, 'Consultation', 'Discuss medication', 15, 'high'),
            (3, 'Unused service', 'No visits yet', 10, 'low')");
        $this->db->exec("INSERT INTO `Queue` (queue_id, service_id, status) VALUES (1,1,'open'), (2,2,'closed'), (3,3,'open')");
        // Distinct outcomes, a repeat visitor, fractional minutes and date boundaries.
        $this->db->exec("INSERT INTO QueueEntry (queue_id, user_id, status, joined_at, completed_at) VALUES
            (1,1,'served','2026-11-29 23:59:59','2026-11-30 00:09:59'),
            (1,1,'served','2026-11-30 00:00:00','2026-11-30 00:05:30'),
            (2,2,'served','2026-11-30 10:00:00','2026-11-30 10:20:00'),
            (1,2,'left','2026-11-30 11:00:00','2026-11-30 12:00:00'),
            (2,1,'removed','2026-11-30 12:00:00','2026-11-30 12:30:00'),
            (2,2,'no_show','2026-11-30 13:00:00','2026-11-30 13:05:00'),
            (1,1,'waiting','2026-11-30 23:59:59',NULL),
            (2,2,'waiting','2026-12-01 00:00:00',NULL)");
    }

    protected function tearDown(): void
    {
        if ($this->fixture !== null) {
            if ($this->db->inTransaction()) { $this->db->rollBack(); }
            $this->fixture->drop();
        }
    }

    private function request(array $query = [], int $user = 3): array
    {
        return handleReportRequest('GET', $query, fn() => $user, fn() => $this->db);
    }

    public function testTotalsAndHistoriesMatchPersistedVisits(): void
    {
        [$status, $body] = $this->request();
        self::assertSame(200, $status);
        $report = $body['report'];
        self::assertSame(['visits' => 8, 'served' => 3, 'waiting' => 2, 'left' => 1,
            'removed' => 1, 'no_show' => 1, 'averageWaitMinutes' => 11.83,
            'uniqueUsers' => 2, 'uniqueUsersServed' => 2], $report['summary']);
        self::assertCount(8, $report['history']);
        self::assertSame('2026-12-01 00:00:00', $report['history'][0]['joinedAt']);
        self::assertNull($report['history'][0]['waitMinutes']);
        self::assertSame(5.5, $report['history'][6]['waitMinutes']);
        self::assertSame('Ana Demo', $report['history'][6]['name']);
        self::assertSame(0, $report['users'][2]['visits']);
        self::assertSame('', $report['users'][1]['name']);
        self::assertSame(0, $report['services'][2]['visits']);
        self::assertNull($report['services'][2]['averageWaitMinutes']);
        self::assertSame('closed', $report['services'][1]['queueStatus']);
        self::assertSame(8, array_sum(array_column($report['users'], 'visits')));
        self::assertSame(8, array_sum(array_column($report['services'], 'visits')));
        self::assertFalse($this->db->inTransaction());
        self::assertSame(8, (int) $this->fixture->observer()->query('SELECT COUNT(*) FROM QueueEntry')->fetchColumn());
    }

    public function testInclusiveDatesAndServiceFilterApplyToEverySection(): void
    {
        $report = $this->request(['from' => '2026-11-30', 'to' => '2026-11-30', 'serviceId' => '1'])[1]['report'];
        self::assertSame(3, $report['summary']['visits']);
        self::assertSame(1, $report['summary']['served']);
        self::assertSame(1, $report['summary']['waiting']);
        self::assertSame(1, $report['summary']['left']);
        self::assertSame(5.5, $report['summary']['averageWaitMinutes']);
        self::assertSame(1, $report['summary']['uniqueUsersServed']);
        self::assertCount(1, $report['services']);
        self::assertSame(2, $report['users'][0]['visits']);
        self::assertSame(1, $report['users'][1]['visits']);
        self::assertSame([7, 4, 2], array_column($report['history'], 'entryId'));
    }

    public function testOpenEndedRanges(): void
    {
        self::assertSame(1, $this->request(['to' => '2026-11-30'])[1]['report']['summary']['waiting']);
        self::assertSame(1, $this->request(['from' => '2026-12-01'])[1]['report']['summary']['visits']);
    }

    public function testEmptyDateRangeAndUnusedServiceHaveNoFakeWait(): void
    {
        foreach ([['from' => '2027-01-01'], ['serviceId' => 3]] as $filters) {
            $report = $this->request($filters)[1]['report'];
            self::assertSame(0, $report['summary']['visits']);
            self::assertSame(0, $report['summary']['uniqueUsers']);
            self::assertNull($report['summary']['averageWaitMinutes']);
            self::assertSame([], $report['history']);
            self::assertCount(3, $report['users']);
        }
    }

    public function testZeroMinuteWaitIsNotMissing(): void
    {
        $this->db->exec("UPDATE QueueEntry SET completed_at = joined_at WHERE status = 'served'");
        self::assertSame(0.0, $this->request()[1]['report']['summary']['averageWaitMinutes']);
    }

    public function testDeniedUsersAndDirectPdfRequests(): void
    {
        foreach ([[], ['format' => 'pdf']] as $query) {
            self::assertSame(403, $this->request($query, 1)[0]);
            self::assertSame(401, $this->request($query, 999)[0]);
        }
        $this->db->exec("UPDATE UserCredentials SET role = 'user' WHERE user_id = 3");
        self::assertSame(403, $this->request()[0]);
    }

    public function testUnknownServiceRollsBackAndReturns404(): void
    {
        self::assertSame(404, $this->request(['serviceId' => 999])[0]);
        self::assertFalse($this->db->inTransaction());
        self::assertSame(200, $this->request()[0]);
    }

    public function testEveryPdfSectionUsesTheFilteredDatabaseReport(): void
    {
        $filters = ['from' => '2026-11-30', 'to' => '2026-11-30', 'serviceId' => 1];
        $report = $this->request($filters)[1]['report'];
        self::assertCount(3, $report['history']);
        foreach (['summary', 'users', 'services', 'history'] as $section) {
            [$status, $pdf, $format] = $this->request($filters + ['format' => 'pdf', 'section' => $section]);
            self::assertSame(200, $status);
            self::assertSame('pdf', $format);
            self::assertStringStartsWith('%PDF-', $pdf);
            self::assertStringContainsString('2026-11-30', queueReportPdfHtml($report, $section));
        }
    }

    public function testEmptyPdfIncludesAnExplicitEmptyMessage(): void
    {
        $filters = ['from' => '2027-01-01'];
        [$status, $pdf] = $this->request($filters + ['format' => 'pdf']);
        self::assertSame(200, $status);
        self::assertStringStartsWith('%PDF-', $pdf);
        self::assertStringContainsString('No queue visits match these filters.',
            queueReportPdfHtml($this->request($filters)[1]['report'], 'history'));
    }
}

