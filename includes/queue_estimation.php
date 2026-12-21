<?php

/**
 * Menghitung estimasi antrean peserta memakai durasi pelayanan selesai
 * pada layanan yang sama selama 30 hari terakhir.
 */
function enrichParticipantQueueEstimates(PDO $pdo, array $queues, string $today): array
{
    if (!$queues) {
        return [];
    }

    $historyStart = date('Y-m-d', strtotime($today . ' -29 days'));
    $averageStmt = $pdo->prepare("
        SELECT
            service_id,
            AVG(TIMESTAMPDIFF(SECOND, started_at, completed_at)) / 60 AS average_minutes,
            COUNT(*) AS sample_count
        FROM queues
        WHERE queue_date BETWEEN ? AND ?
          AND status = 'completed'
          AND started_at IS NOT NULL
          AND completed_at IS NOT NULL
          AND completed_at >= started_at
          AND TIMESTAMPDIFF(SECOND, started_at, completed_at) BETWEEN 1 AND 14400
        GROUP BY service_id
    ");
    $averageStmt->execute([$historyStart, $today]);

    $serviceAverages = [];
    foreach ($averageStmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
        $serviceAverages[(int)$row['service_id']] = [
            'minutes' => (float)$row['average_minutes'],
            'samples' => (int)$row['sample_count']
        ];
    }

    $aheadStmt = $pdo->prepare("
        SELECT status, started_at
        FROM queues
        WHERE service_id = ?
          AND queue_date = ?
          AND queue_number < ?
          AND status IN ('waiting', 'called', 'in_progress')
        ORDER BY queue_number ASC
    ");

    foreach ($queues as &$queue) {
        $serviceId = (int)$queue['service_id'];
        $average = $serviceAverages[$serviceId]['minutes'] ?? 5.0;
        $sampleCount = $serviceAverages[$serviceId]['samples'] ?? 0;
        $queue['average_service_minutes'] = round($average, 1);
        $queue['average_sample_count'] = $sampleCount;
        $queue['people_ahead'] = 0;
        $queue['estimated_minutes'] = 0;

        if ($queue['status'] !== 'waiting') {
            $queue['estimate_note'] = '';
            continue;
        }

        $aheadStmt->execute([
            $serviceId,
            $queue['queue_date'],
            (int)$queue['queue_number']
        ]);
        $aheadQueues = $aheadStmt->fetchAll(PDO::FETCH_ASSOC);
        $remainingSeconds = 0.0;

        foreach ($aheadQueues as $aheadQueue) {
            if ($aheadQueue['status'] === 'in_progress' && !empty($aheadQueue['started_at'])) {
                $startedAt = strtotime($aheadQueue['started_at']);
                $elapsedSeconds = $startedAt === false ? 0 : max(0, time() - $startedAt);
                $remainingSeconds += max(0, ($average * 60) - $elapsedSeconds);
            } else {
                $remainingSeconds += $average * 60;
            }
        }

        $queue['people_ahead'] = count($aheadQueues);
        $queue['estimated_minutes'] = (int)ceil($remainingSeconds / 60);
        $queue['estimate_note'] = $sampleCount > 0
            ? 'Estimasi memakai rata-rata ' . number_format($average, 1, ',', '.')
                . ' menit dari ' . $sampleCount . ' pelayanan selesai pada layanan ini dalam 30 hari terakhir. Waktu aktual dapat berbeda.'
            : 'Belum ada riwayat pelayanan selesai pada layanan ini dalam 30 hari terakhir. Estimasi memakai patokan awal 5 menit per antrean.';
    }
    unset($queue);

    return $queues;
}
