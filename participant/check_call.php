<?php
require_once __DIR__ . '/../includes/auth.php';
requireRole(['participant']);
require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../includes/queue_estimation.php';

date_default_timezone_set('Asia/Jakarta');

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-cache, no-store, must-revalidate, max-age=0');

$userId = (int)($_SESSION['user_id'] ?? 0);
$today = date('Y-m-d');

try {
    $stmt = $pdo->prepare("
        SELECT
            q.id,
            q.service_id,
            q.queue_number,
            q.queue_code,
            q.status,
            q.queue_date,
            q.called_at,
            q.started_at,
            q.completed_at,
            s.name AS service_name
        FROM queues q
        JOIN services s ON s.id = q.service_id
        WHERE q.user_id = ?
          AND q.queue_date = ?
        ORDER BY q.queue_number ASC
    ");
    $stmt->execute([$userId, $today]);
    $allQueues = enrichParticipantQueueEstimates(
        $pdo,
        $stmt->fetchAll(PDO::FETCH_ASSOC),
        $today
    );

    $calledQueues = [];
    $activeQueues = [];
    $stats = [
        'total' => count($allQueues),
        'waiting' => 0,
        'called' => 0,
        'in_progress' => 0,
        'completed' => 0,
        'cancelled' => 0
    ];

    foreach ($allQueues as &$queue) {
        $queue['id'] = (int)$queue['id'];
        $queue['service_id'] = (int)$queue['service_id'];
        $queue['queue_number'] = (int)$queue['queue_number'];
        $queue['people_ahead'] = (int)$queue['people_ahead'];
        $queue['estimated_minutes'] = (int)$queue['estimated_minutes'];

        if (isset($stats[$queue['status']])) {
            $stats[$queue['status']]++;
        }
        if ($queue['status'] === 'called') {
            $calledQueues[] = $queue;
        }
        if (in_array($queue['status'], ['waiting', 'called', 'in_progress'], true)) {
            $activeQueues[] = $queue;
        }
    }
    unset($queue);

    $serviceStmt = $pdo->prepare("
        SELECT s.id, s.daily_queue_limit, s.opening_time, s.closing_time,
               COUNT(q.id) AS today_active_count
        FROM services s
        LEFT JOIN queues q
          ON q.service_id = s.id
         AND q.queue_date = ?
         AND q.status <> 'cancelled'
        WHERE s.is_active = 1
        GROUP BY s.id, s.daily_queue_limit, s.opening_time, s.closing_time
    ");
    $serviceStmt->execute([$today]);
    $serviceAvailability = [];
    foreach ($serviceStmt->fetchAll(PDO::FETCH_ASSOC) as $service) {
        $serviceAvailability[(int)$service['id']] = [
            'count' => (int)$service['today_active_count'],
            'limit' => $service['daily_queue_limit'] === null ? null : (int)$service['daily_queue_limit'],
            'opening_time' => $service['opening_time'] === null ? null : substr($service['opening_time'], 0, 5),
            'closing_time' => $service['closing_time'] === null ? null : substr($service['closing_time'], 0, 5)
        ];
    }

    echo json_encode([
        'success' => true,
        'queues' => $calledQueues,
        'active_queues' => $activeQueues,
        'all_queues' => $allQueues,
        'stats' => $stats,
        'service_availability' => $serviceAvailability
    ], JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
} catch (Throwable $e) {
    error_log('JKNFlow participant queue polling: ' . $e->getMessage());
    http_response_code(500);
    echo json_encode([
        'success' => false,
        'queues' => [],
        'active_queues' => [],
        'all_queues' => [],
        'stats' => [],
        'service_availability' => []
    ]);
}
