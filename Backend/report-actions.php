<?php
declare(strict_types=1);
require_once __DIR__ . '/admin-auth.php';

// Dates refer to when a visit was joined using the databases recorded clock
function validateReportFilters(array $input): array
{
    if (array_diff(array_keys($input), ['from', 'to', 'serviceId'])) {
        throw new ServiceActionException('Unknown report filter.', 400);
    }
    $filters = ['from' => null, 'to' => null, 'serviceId' => null];
    foreach (['from', 'to'] as $key) {
        $value = $input[$key] ?? '';
        if ($value === '') { continue; }
        if (!is_string($value) || !preg_match('/^[1-9][0-9]{3}-[0-9]{2}-[0-9]{2}$/D', $value)) {
            throw new ServiceActionException('Dates must use YYYY-MM-DD.', 400);
        }
        [$year, $month, $day] = array_map('intval', explode('-', $value));
        if (!checkdate($month, $day, $year)) {
            throw new ServiceActionException('Choose a valid calendar date.', 400);
        }
        $filters[$key] = $value;
    }
    if ($filters['from'] !== null && $filters['to'] !== null && $filters['from'] > $filters['to']) {
        throw new ServiceActionException('The start date must be on or before the end date.', 400);
    }
    $serviceId = $input['serviceId'] ?? '';
    if ($serviceId !== '') {
        $id = (is_string($serviceId) || is_int($serviceId))
            ? filter_var($serviceId, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]) : false;
        if ($id === false) { throw new ServiceActionException('Choose a valid service.', 400); }
        $filters['serviceId'] = $id;
    }
    return $filters;
}

function emptyReportCounts(): array
{
    return ['visits' => 0, 'served' => 0, 'waiting' => 0, 'left' => 0,
        'removed' => 0, 'no_show' => 0, 'waitSeconds' => 0, 'measuredWaits' => 0];
}

function addReportVisit(array &$counts, array $visit): void
{
    $counts['visits']++;
    $counts[$visit['status']]++;
    if ($visit['waitMinutes'] !== null) {
        $counts['waitSeconds'] += $visit['waitSeconds'];
        $counts['measuredWaits']++;
    }
}

function finishReportCounts(array $counts): array
{
    $counts['averageWaitMinutes'] = $counts['measuredWaits'] === 0 ? null
        : round($counts['waitSeconds'] / $counts['measuredWaits'] / 60, 2);
    unset($counts['waitSeconds'], $counts['measuredWaits']);
    return $counts;
}

// builds the shared data used by the reports page and PDF exports
function generateQueueReport(PDO $db, int $userId, array $input): array
{
    requireDatabaseAdmin($db, $userId);
    $filters = validateReportFilters($input);
    $db->beginTransaction();
    try {
        //Read all sections in one transaction so their totals agree
        $clock = $db->query('SELECT CURRENT_TIMESTAMP AS generatedAt, @@session.time_zone AS clock')->fetch();
        $services = $db->query('SELECT s.service_id AS id, s.name, s.description,
            s.expected_duration_minutes AS expectedDuration, s.priority,
            q.queue_id AS queueId, q.status AS queueStatus
            FROM Service s JOIN `Queue` q ON q.service_id = s.service_id ORDER BY s.service_id')->fetchAll();
        $serviceMap = [];
        foreach ($services as $service) {
            $service['id'] = (int) $service['id'];
            $service['queueId'] = (int) $service['queueId'];
            $service['expectedDuration'] = (int) $service['expectedDuration'];
            if ($filters['serviceId'] === null || $service['id'] === $filters['serviceId']) {
                $serviceMap[$service['id']] = $service + emptyReportCounts();
            }
        }
        if ($filters['serviceId'] !== null && !$serviceMap) {
            throw new ServiceActionException('Service not found.', 404);
        }
        $users = $db->query("SELECT u.user_id AS id, u.username, u.role,
            TRIM(CONCAT(COALESCE(p.first_name, ''), ' ', COALESCE(p.last_name, ''))) AS name
            FROM UserCredentials u LEFT JOIN UserProfile p ON p.user_id = u.user_id
            ORDER BY u.user_id")->fetchAll();
        $userMap = [];
        foreach ($users as $user) {
            $user['id'] = (int) $user['id'];
            $userMap[$user['id']] = $user + emptyReportCounts();
        }
        $where = [];
        $params = [];
        if ($filters['from'] !== null) { $where[] = 'e.joined_at >= ?'; $params[] = $filters['from'] . ' 00:00:00'; }
        if ($filters['to'] !== null) { $where[] = 'e.joined_at <= ?'; $params[] = $filters['to'] . ' 23:59:59'; }
        if ($filters['serviceId'] !== null) { $where[] = 'q.service_id = ?'; $params[] = $filters['serviceId']; }
        $query = $db->prepare("SELECT e.entry_id AS entryId, e.user_id AS userId,
            q.service_id AS serviceId, e.status, e.joined_at AS joinedAt, e.completed_at AS completedAt,
            CASE WHEN e.status = 'served' AND e.completed_at >= e.joined_at
                THEN TIMESTAMPDIFF(SECOND, e.joined_at, e.completed_at) END AS waitSeconds
            FROM QueueEntry e JOIN `Queue` q ON q.queue_id = e.queue_id"
            . ($where ? ' WHERE ' . implode(' AND ', $where) : '') . ' ORDER BY e.joined_at DESC, e.entry_id DESC');
        $query->execute($params);
        $counts = emptyReportCounts();
        $participants = [];
        $servedUsers = [];
        $history = [];
        while ($visit = $query->fetch()) {
            foreach (['entryId', 'userId', 'serviceId'] as $key) { $visit[$key] = (int) $visit[$key]; }
            $visit['waitSeconds'] = $visit['waitSeconds'] === null ? null : (int) $visit['waitSeconds'];
            $visit['waitMinutes'] = $visit['waitSeconds'] === null ? null : round($visit['waitSeconds'] / 60, 2);
            $visit['username'] = $userMap[$visit['userId']]['username'];
            $visit['name'] = $userMap[$visit['userId']]['name'];
            $visit['serviceName'] = $serviceMap[$visit['serviceId']]['name'];
            addReportVisit($counts, $visit);
            addReportVisit($userMap[$visit['userId']], $visit);
            addReportVisit($serviceMap[$visit['serviceId']], $visit);
            $participants[$visit['userId']] = true;
            if ($visit['status'] === 'served') { $servedUsers[$visit['userId']] = true; }
            unset($visit['waitSeconds']);
            $history[] = $visit;
        }
        $report = ['generatedAt' => $clock['generatedAt'],
            'clock' => $clock['clock'] === 'SYSTEM' ? 'queue server time' : $clock['clock'],
            'filters' => $filters,
            'summary' => finishReportCounts($counts) + ['uniqueUsers' => count($participants), 'uniqueUsersServed' => count($servedUsers)],
            'users' => array_values(array_map('finishReportCounts', $userMap)),
            'services' => array_values(array_map('finishReportCounts', $serviceMap)),
            'history' => $history];
        $db->commit();
        return $report;
    } catch (Throwable $error) {
        if ($db->inTransaction()) { $db->rollBack(); }
        throw $error;
    }
}
