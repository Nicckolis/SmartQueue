<?php
declare(strict_types=1);

// synthetic input for PDF layout tests
function reportPdfFixture(): array
{
    $counts = ['visits' => 2, 'served' => 1, 'waiting' => 1, 'left' => 0,
        'removed' => 0, 'no_show' => 0, 'averageWaitMinutes' => 5.5];
    return ['generatedAt' => '2026-12-01 10:00:00', 'clock' => 'UTC',
        'filters' => ['from' => '2026-11-30', 'to' => '2026-11-30', 'serviceId' => 1],
        'summary' => $counts + ['uniqueUsers' => 1, 'uniqueUsersServed' => 1],
        'users' => [['id' => 1, 'username' => 'jose-demo', 'name' => 'José Núñez', 'role' => 'user'] + $counts],
        'services' => [['id' => 1, 'name' => 'Prescription Pickup', 'description' => 'Collect prepared prescriptions.',
            'expectedDuration' => 5, 'priority' => 'medium', 'queueId' => 1, 'queueStatus' => 'open'] + $counts],
        'history' => [
            ['entryId' => 2, 'userId' => 1, 'username' => 'jose-demo', 'name' => 'José Núñez',
                'serviceId' => 1, 'serviceName' => 'Prescription Pickup', 'status' => 'waiting',
                'joinedAt' => '2026-11-30 11:00:00', 'completedAt' => null, 'waitMinutes' => null],
            ['entryId' => 1, 'userId' => 1, 'username' => 'jose-demo', 'name' => 'José Núñez',
                'serviceId' => 1, 'serviceName' => 'Prescription Pickup', 'status' => 'served',
                'joinedAt' => '2026-11-30 09:00:00', 'completedAt' => '2026-11-30 09:05:30', 'waitMinutes' => 5.5]
        ]];
}
