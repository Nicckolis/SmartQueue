<?php
declare(strict_types=1);
require_once __DIR__ . '/service-actions.php';
require_once __DIR__ . '/queue-status-actions.php';

// Read the same shared line used by the customer dashboard
function listAdminQueue(PDO $db, callable $requireAdmin): array
{
    requireServiceAdmin($requireAdmin);
    $rows = $db->query("SELECT v.*, u.username,
        TRIM(CONCAT(COALESCE(p.first_name, ''), ' ', COALESCE(p.last_name, ''))) AS customer_name
        FROM combined_waiting_line v JOIN UserCredentials u ON u.user_id = v.user_id
        LEFT JOIN UserProfile p ON p.user_id = v.user_id ORDER BY v.`position`")->fetchAll(PDO::FETCH_ASSOC);
    return array_map(static fn(array $row): array => [
        'entryId' => (int) $row['entry_id'], 'userId' => (int) $row['user_id'],
        'username' => $row['username'], 'name' => $row['customer_name'],
        'serviceId' => (int) $row['service_id'], 'serviceName' => $row['service_name'],
        'position' => (int) $row['position'], 'waitMinutes' => (int) $row['wait_minutes']
    ], $rows);
}

function setServiceOpen(PDO $db, callable $requireAdmin, int $serviceId, bool $isOpen): array
{
    requireServiceAdmin($requireAdmin);
    if ($serviceId < 1) { throw new ServiceActionException('A positive service ID is required.', 400); }
    if ($db->inTransaction()) { throw new LogicException('setServiceOpen must start its own transaction.'); }
    $db->beginTransaction();
    try {
        // Lock the queue while saving its status, existing visits stay in line
        $find = $db->prepare('SELECT queue_id FROM `Queue` WHERE service_id = ? FOR UPDATE');
        $find->execute([$serviceId]);
        if ($find->fetchColumn() === false) { throw new ServiceActionException('Service or queue not found.', 404); }
        $update = $db->prepare('UPDATE `Queue` SET status = ? WHERE service_id = ?');
        $update->execute([$isOpen ? 'open' : 'closed', $serviceId]);
        $result = readService($db, $serviceId);
        $db->commit();
        return $result;
    } catch (Throwable $error) {
        if ($db->inTransaction()) { $db->rollBack(); }
        throw $error;
    }
}

// Serialize queue mutations, including joins/leaves, across browser sessions.
function runAdminQueueMutation(PDO $db, callable $requireAdmin, callable $operation): mixed
{
    requireServiceAdmin($requireAdmin);
    if ($db->inTransaction()) { throw new LogicException('Queue changes must start their own transaction.'); }
    $lockName = acquireQueueOrderLock($db);
    if ($lockName === null) { throw new ServiceActionException('The queue is being updated. Please try again.', 409); }
    try {
        $db->beginTransaction();
        $result = $operation();
        $db->commit();
        return $result;
    } catch (Throwable $error) {
        if ($db->inTransaction()) { $db->rollBack(); }
        throw $error;
    } finally {
        releaseQueueOrderLock($db, $lockName);
    }
}

function lockWaitingQueueEntry(PDO $db, int $entryId): array
{
    $statement = $db->prepare("SELECT e.entry_id, e.user_id, e.status, s.service_id, s.name AS service_name,
        COALESCE(e.queue_priority_override, CASE s.priority WHEN 'high' THEN 1 WHEN 'medium' THEN 2 ELSE 3 END) AS sort_priority,
        COALESCE(e.queue_order_override, e.entry_id) AS sort_order
        FROM QueueEntry e JOIN `Queue` q ON q.queue_id = e.queue_id
        JOIN Service s ON s.service_id = q.service_id WHERE e.entry_id = ? FOR UPDATE");
    $statement->execute([$entryId]);
    $entry = $statement->fetch(PDO::FETCH_ASSOC);
    if ($entry === false) { throw new ServiceActionException('Queue visit not found.', 404); }
    if ($entry['status'] !== 'waiting') { throw new ServiceActionException('This person is no longer waiting. Refresh the queue.', 409); }
    return $entry;
}

// The callback receives ($db, $served, $remaining) inside the same transaction.
function serveNextUser(PDO $db, callable $requireAdmin, ?callable $onServed = null): ?array
{
    return runAdminQueueMutation($db, $requireAdmin, static function () use ($db, $requireAdmin, $onServed): ?array {
        // Always serve the first person in the canonical shared view, including manual moves.
        $entryId = $db->query('SELECT entry_id FROM combined_waiting_line ORDER BY `position` LIMIT 1')->fetchColumn();
        if ($entryId === false) { return null; }
        $next = lockWaitingQueueEntry($db, (int) $entryId);
        $update = $db->prepare("UPDATE QueueEntry SET status = 'served', completed_at = CURRENT_TIMESTAMP
            WHERE entry_id = ? AND status = 'waiting'");
        $update->execute([$entryId]);
        if ($update->rowCount() !== 1) { throw new RuntimeException('The visit could not be served.'); }
        $served = ['entryId' => (int) $next['entry_id'], 'userId' => (int) $next['user_id'],
            'serviceId' => (int) $next['service_id'], 'serviceName' => $next['service_name'], 'status' => 'served'];
        if ($onServed !== null) { $onServed($db, $served, listAdminQueue($db, $requireAdmin)); }
        return $served;
    });
}

// A swap can change wait estimates even for people whose numbered place stays the same.
function notifyAdminQueueChanges(PDO $db, array $before, array $after): void
{
    $previous = array_column($before, null, 'entryId');
    foreach ($after as $entry) {
        $old = $previous[$entry['entryId']] ?? null;
        if ($old !== null && $old['position'] === $entry['position'] && $old['waitMinutes'] === $entry['waitMinutes']) { continue; }
        $notification = notifyPositionChange($db, $entry['entryId'], $entry['serviceName'], $entry['position'], $entry['waitMinutes']);
        if ($notification === null) {
            // Almost-ready is sent once; a later administrative move still needs an update.
            addNotification($db, $entry['entryId'], 'position_update',
                "Your position in {$entry['serviceName']} is now {$entry['position']}. Estimated wait: {$entry['waitMinutes']} minutes.");
        }
    }
}

function moveQueueUser(PDO $db, callable $requireAdmin, int $entryId, string $direction, ?int $serviceId, int $neighborEntryId): array
{
    if ($entryId < 1 || $neighborEntryId < 1 || ($serviceId !== null && $serviceId < 1) || !in_array($direction, ['up', 'down'], true)) {
        throw new ServiceActionException('Choose a valid queue visit, direction, and service.', 400);
    }
    return runAdminQueueMutation($db, $requireAdmin, static function () use ($db, $requireAdmin, $entryId, $direction, $serviceId, $neighborEntryId): array {
        if ($serviceId !== null) { readService($db, $serviceId); }
        $source = lockWaitingQueueEntry($db, $entryId);
        if ($serviceId !== null && (int) $source['service_id'] !== $serviceId) {
            throw new ServiceActionException('This visit is not in the selected service.', 400);
        }
        $before = listAdminQueue($db, $requireAdmin);
        $visible = array_values(array_filter($before, static fn($entry) => $serviceId === null || $entry['serviceId'] === $serviceId));
        $index = array_search($entryId, array_column($visible, 'entryId'), true);
        $neighbor = $index === false ? null : ($visible[$index + ($direction === 'up' ? -1 : 1)] ?? null);
        if ($neighbor === null || $neighbor['entryId'] !== $neighborEntryId) {
            throw new ServiceActionException('The queue changed or this person is already at the edge of this view. Refresh and try again.', 409);
        }
        $target = lockWaitingQueueEntry($db, $neighborEntryId);
        $update = $db->prepare('UPDATE QueueEntry SET queue_priority_override = ?, queue_order_override = ? WHERE entry_id = ?');
        $update->execute([(int) $target['sort_priority'], (int) $target['sort_order'], $entryId]);
        $update->execute([(int) $source['sort_priority'], (int) $source['sort_order'], $neighborEntryId]);
        $after = listAdminQueue($db, $requireAdmin);
        notifyAdminQueueChanges($db, $before, $after);
        return ['entryId' => $entryId, 'swappedWith' => $neighborEntryId];
    });
}

function removeQueueUser(PDO $db, callable $requireAdmin, int $entryId): array
{
    if ($entryId < 1) { throw new ServiceActionException('A positive queue visit ID is required.', 400); }
    return runAdminQueueMutation($db, $requireAdmin, static function () use ($db, $requireAdmin, $entryId): array {
        $entry = lockWaitingQueueEntry($db, $entryId);
        $before = listAdminQueue($db, $requireAdmin);
        $update = $db->prepare("UPDATE QueueEntry SET status = 'removed', completed_at = CURRENT_TIMESTAMP
            WHERE entry_id = ? AND status = 'waiting'");
        $update->execute([$entryId]);
        if ($update->rowCount() !== 1) { throw new RuntimeException('The visit could not be removed.'); }
        notifyRemoved($db, $entryId, $entry['service_name']);
        notifyAdminQueueChanges($db, $before, listAdminQueue($db, $requireAdmin));
        return ['entryId' => $entryId, 'userId' => (int) $entry['user_id'], 'status' => 'removed'];
    });
}
