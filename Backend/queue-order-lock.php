<?php
declare(strict_types=1);

// All operations that change the shared line use the same database-scoped lock.
// Keep the original Serve Next lock name for compatibility with existing clients.
function acquireQueueOrderLock(PDO $db): ?string
{
    $name = 'queuesmart-serve-' . substr(hash('sha256', (string) $db->query('SELECT DATABASE()')->fetchColumn()), 0, 40);
    $statement = $db->prepare('SELECT GET_LOCK(?, 5)');
    $statement->execute([$name]);
    return (int) $statement->fetchColumn() === 1 ? $name : null;
}

function releaseQueueOrderLock(PDO $db, string $name): void
{
    $statement = $db->prepare('SELECT RELEASE_LOCK(?)');
    $statement->execute([$name]);
}
