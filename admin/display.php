<?php
require_once __DIR__ . '/../includes/auth.php';
requireRole(['admin']);
require_once __DIR__ . '/../config/database.php';

date_default_timezone_set('Asia/Jakarta');
$today = date('Y-m-d');

function getDisplayData(PDO $pdo, string $date): array
{
    $services = $pdo->query("
        SELECT id, name, prefix
        FROM services
        WHERE is_active = 1
        ORDER BY name ASC
    ")->fetchAll(PDO::FETCH_ASSOC);

    // Antrean aktif yang ditampilkan pada kartu layanan.
    $currentStmt = $pdo->prepare("
        SELECT id, queue_code, status, called_at, started_at, created_at
        FROM queues
        WHERE service_id = ?
          AND queue_date = ?
          AND status IN ('called', 'in_progress')
        ORDER BY
            CASE WHEN status = 'in_progress' THEN 0 ELSE 1 END,
            COALESCE(started_at, called_at, created_at) DESC,
            queue_number DESC
        LIMIT 1
    ");

    // Nomor panggilan terbaru untuk deteksi suara.
    // Tidak dibatasi status agar panggilan tetap terdeteksi meski status
    // sudah berubah menjadi in_progress atau completed di antara polling.
    $announcementStmt = $pdo->prepare("
        SELECT id, queue_code
        FROM queues
        WHERE service_id = ?
          AND queue_date = ?
          AND called_at IS NOT NULL
        ORDER BY called_at DESC, id DESC
        LIMIT 1
    ");

    $nextStmt = $pdo->prepare("
        SELECT queue_code
        FROM queues
        WHERE service_id = ?
          AND queue_date = ?
          AND status = 'waiting'
        ORDER BY queue_number ASC
        LIMIT 3
    ");

    $countStmt = $pdo->prepare("
        SELECT COUNT(*)
        FROM queues
        WHERE service_id = ?
          AND queue_date = ?
          AND status = 'waiting'
    ");

    $result = [];

    foreach ($services as $service) {
        $id = (int) $service['id'];

        $currentStmt->execute([$id, $date]);
        $row = $currentStmt->fetch(PDO::FETCH_ASSOC);

        $current = null;

        if ($row) {
            $timeValue = $row['status'] === 'in_progress'
                ? ($row['started_at'] ?: $row['called_at'])
                : ($row['called_at'] ?: $row['created_at']);

            $current = [
                'id' => (int) $row['id'],
                'queue_code' => $row['queue_code'],
                'status' => $row['status'],
                'status_label' => $row['status'] === 'in_progress'
                    ? 'SEDANG DILAYANI'
                    : 'SEDANG DIPANGGIL',
                'time' => $timeValue
                    ? date('H:i', strtotime($timeValue))
                    : '--:--'
            ];
        }

        $announcementStmt->execute([$id, $date]);
        $announcementRow = $announcementStmt->fetch(PDO::FETCH_ASSOC);

        $announcement = $announcementRow ? [
            'id' => (int) $announcementRow['id'],
            'queue_code' => $announcementRow['queue_code']
        ] : null;

        $nextStmt->execute([$id, $date]);
        $next = $nextStmt->fetchAll(PDO::FETCH_COLUMN);

        $countStmt->execute([$id, $date]);
        $waitingCount = (int) $countStmt->fetchColumn();

        $result[] = [
            'id' => $id,
            'name' => $service['name'],
            'prefix' => $service['prefix'],
            'current' => $current,
            'announcement' => $announcement,
            'next' => $next,
            'waiting_count' => $waitingCount,
            'estimated_minutes' => $waitingCount * 5
        ];
    }

    return $result;
}

try {
    $servicesData = getDisplayData($pdo, $today);
} catch (Throwable $e) {
    if (isset($_GET['ajax'])) {
        http_response_code(500);
        header('Content-Type: application/json; charset=utf-8');
        echo json_encode(['error' => 'Data gagal dimuat']);
        exit;
    }
    throw $e;
}

if (isset($_GET['ajax']) && $_GET['ajax'] === '1') {
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');

    echo json_encode([
        'updated_at' => date('H:i:s'),
        'server_time_ms' => (int) floor(microtime(true) * 1000),
        'services' => $servicesData
    ], JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
    exit;
}
?>
<!DOCTYPE html>
<html lang="id">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Display Antrean | JKNFlow</title>

    <link href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.3/font/bootstrap-icons.min.css" rel="stylesheet">

    <style>
    :root {
        --primary: #2563eb;
        --primary-dark: #1d4ed8;
        --primary-light: #eff6ff;
        --blue-soft: #dbeafe;
        --background: #f4f7fc;
        --white: #ffffff;
        --text: #1e293b;
        --muted: #64748b;
        --border: #e2eaf5;
        --green: #16a34a;
    }

    * { box-sizing: border-box; }

    body {
        margin: 0;
        min-height: 100vh;
        background:
            radial-gradient(circle at 90% 0%, #e6f0ff, transparent 28%),
            var(--background);
        color: var(--text);
        font-family: Inter, "Segoe UI", Arial, sans-serif;
    }

    button, a { font: inherit; }

    .display-page {
        width: 100%;
        max-width: 1600px;
        margin: auto;
        padding: 32px 48px 24px;
    }

    /* TOPBAR */
    .display-topbar {
        display: flex;
        align-items: center;
        justify-content: space-between;
        gap: 24px;
        padding-bottom: 25px;
        border-bottom: 1px solid var(--border);
    }

    .display-brand {
        display: flex;
        align-items: center;
        gap: 14px;
    }

    .display-brand-icon {
        width: 54px;
        height: 54px;
        display: flex;
        align-items: center;
        justify-content: center;
        border-radius: 16px;
        background: linear-gradient(135deg, #2563eb, #38bdf8);
        color: white;
        font-size: 25px;
        box-shadow: 0 8px 20px rgba(37, 99, 235, .2);
    }

    .display-brand-name {
        margin: 0;
        color: #1e40af;
        font-size: 25px;
        font-weight: 800;
        letter-spacing: -.5px;
    }

    .display-brand-sub {
        display: block;
        color: var(--muted);
        margin-top: 5px;
        font-size: 11px;
        letter-spacing: 1.5px;
        text-transform: uppercase;
    }

    .display-top-right {
        display: flex;
        align-items: center;
        justify-content: flex-end;
        gap: 16px;
        flex-wrap: wrap;
    }

    .display-live {
        display: inline-flex;
        align-items: center;
        gap: 8px;
        padding: 9px 13px;
        border: 1px solid #bbf7d0;
        background: #f0fdf4;
        border-radius: 50px;
        color: #15803d;
        font-size: 12px;
        font-weight: 800;
        letter-spacing: 1px;
    }

    .display-live-dot {
        width: 8px;
        height: 8px;
        background: var(--green);
        border-radius: 50%;
        box-shadow: 0 0 8px rgba(34, 197, 94, .5);
        animation: livePulse 1.6s infinite;
    }

    @keyframes livePulse {
        50% { opacity: .4; }
    }

    .display-clock { text-align: right; }

    .display-clock-time {
        color: #1e40af;
        font-size: 25px;
        font-weight: 800;
        letter-spacing: 1px;
        font-variant-numeric: tabular-nums;
    }

    .display-clock-time small {
        font-size: 12px;
        letter-spacing: 0;
    }

    .display-clock-date {
        color: var(--muted);
        font-size: 12px;
        margin-top: 5px;
    }

    .display-back-btn,
    .display-fullscreen-btn,
    .display-sound-btn {
        display: inline-flex;
        align-items: center;
        justify-content: center;
        gap: 9px;
        text-decoration: none;
        border: 1px solid #dbe5f3;
        color: #334155;
        background: white;
        padding: 11px 15px;
        border-radius: 12px;
        font-size: 13px;
        font-weight: 600;
        cursor: pointer;
        transition: .2s;
    }

    .display-back-btn:hover,
    .display-fullscreen-btn:hover,
    .display-sound-btn:hover {
        background: var(--primary-light);
        border-color: #93c5fd;
        color: var(--primary-dark);
    }

    .display-sound-btn {
        border-color: #bfdbfe;
        background: #eff6ff;
        color: #1d4ed8;
        font-weight: 700;
    }

    .display-sound-btn.is-active {
        border-color: #bbf7d0;
        background: #f0fdf4;
        color: #15803d;
    }

    .display-sound-btn:disabled {
        opacity: .6;
        cursor: not-allowed;
    }

    /* HEADING */
    .display-heading {
        display: flex;
        align-items: center;
        justify-content: space-between;
        gap: 20px;
        margin: 38px 0 28px;
    }

    .display-heading-left { min-width: 0; }

    .display-heading-label {
        display: flex;
        align-items: center;
        gap: 9px;
        color: var(--primary);
        font-size: 12px;
        font-weight: 800;
        letter-spacing: 2px;
        text-transform: uppercase;
    }

    .display-heading h1 {
        margin: 13px 0 9px;
        color: #172554;
        font-size: clamp(30px, 4vw, 44px);
        font-weight: 850;
        letter-spacing: -1.3px;
    }

    .display-heading p {
        color: var(--muted);
        margin: 0;
        line-height: 1.6;
        font-size: 14px;
    }

    .display-heading-icon {
        width: 100px;
        height: 100px;
        min-width: 100px;
        display: flex;
        align-items: center;
        justify-content: center;
        position: relative;
        border-radius: 28px;
        background: linear-gradient(145deg, #dbeafe, #eff6ff);
        border: 1px solid #bfdbfe;
        color: var(--primary);
        font-size: 42px;
    }

    .display-heading-icon::after {
        content: "";
        position: absolute;
        width: 140px;
        height: 140px;
        border: 1px dashed #bfdbfe;
        border-radius: 50%;
    }

    /* UPDATE INFO */
    .display-update-bar {
        display: flex;
        justify-content: space-between;
        align-items: center;
        gap: 12px;
        flex-wrap: wrap;
        margin-bottom: 22px;
    }

    .display-connection {
        display: flex;
        align-items: center;
        gap: 9px;
        color: #15803d;
        font-size: 12px;
        font-weight: 600;
    }

    .display-connection.error { color: #dc2626; }

    .display-update-time {
        color: var(--muted);
        font-size: 12px;
    }

    /* SERVICE GRID */
    .display-services {
        display: grid;
        grid-template-columns: repeat(2, minmax(0, 1fr));
        gap: 24px;
    }

    .display-service-card {
        min-width: 0;
        overflow: hidden;
        border: 1px solid #e0e9f5;
        border-radius: 22px;
        background: var(--white);
        box-shadow: 0 8px 28px rgba(30, 64, 175, .06);
        transition: box-shadow .2s, transform .2s;
    }

    .display-service-card:hover {
        box-shadow: 0 12px 32px rgba(30, 64, 175, .1);
        transform: translateY(-2px);
    }

    .display-service-header {
        display: flex;
        align-items: center;
        justify-content: space-between;
        gap: 14px;
        padding: 23px 25px;
        border-bottom: 1px solid var(--border);
        background: #fbfdff;
    }

    .display-service-title-wrap {
        display: flex;
        align-items: center;
        gap: 14px;
        min-width: 0;
    }

    .display-service-icon {
        width: 48px;
        height: 48px;
        min-width: 48px;
        display: flex;
        align-items: center;
        justify-content: center;
        border-radius: 14px;
        background: #eff6ff;
        color: var(--primary);
        font-size: 20px;
    }

    .display-service-name {
        margin: 0;
        color: #1e3a8a;
        font-size: 19px;
        font-weight: 750;
        overflow-wrap: anywhere;
    }

    .display-service-caption {
        color: var(--muted);
        font-size: 12px;
        margin-top: 5px;
    }

    .display-prefix {
        padding: 8px 12px;
        border-radius: 10px;
        border: 1px solid #bfdbfe;
        background: #eff6ff;
        color: var(--primary-dark);
        font-size: 13px;
        font-weight: 800;
        white-space: nowrap;
    }

    /* CURRENT QUEUE */
    .display-current-area { padding: 25px; }

    .display-current-panel {
        text-align: center;
        padding: 30px 20px 26px;
        border: 1px solid #dbeafe;
        border-radius: 20px;
        background:
            radial-gradient(circle at center top, #dbeafe, transparent 75%),
            #f8fbff;
    }

    .display-current-status {
        display: inline-flex;
        align-items: center;
        justify-content: center;
        gap: 8px;
        color: var(--primary-dark);
        font-size: 11px;
        font-weight: 800;
        letter-spacing: 1.5px;
    }

    .display-current-status.serving { color: #15803d; }

    .display-status-dot {
        width: 8px;
        height: 8px;
        border-radius: 50%;
        background: #3b82f6;
    }

    .display-current-status.serving .display-status-dot {
        background: var(--green);
    }

    .display-current-number {
        margin: 18px 0 12px;
        color: #1d4ed8;
        font-size: clamp(54px, 6vw, 88px);
        font-weight: 900;
        line-height: 1.1;
        letter-spacing: -2px;
        font-variant-numeric: tabular-nums;
        overflow-wrap: anywhere;
    }

    .display-current-time {
        display: inline-flex;
        align-items: center;
        gap: 8px;
        color: var(--muted);
        font-size: 13px;
    }

    .display-no-current {
        min-height: 220px;
        display: flex;
        flex-direction: column;
        align-items: center;
        justify-content: center;
        gap: 12px;
        color: var(--muted);
    }

    .display-no-current i {
        font-size: 38px;
        color: #93c5fd;
    }

    .display-no-current strong {
        color: #334155;
        font-size: 15px;
    }

    /* NEXT QUEUE */
    .display-next-block { margin-top: 26px; }

    .display-section-heading {
        display: flex;
        align-items: center;
        justify-content: space-between;
        gap: 12px;
        margin-bottom: 15px;
    }

    .display-section-heading h3 {
        margin: 0;
        font-size: 14px;
        font-weight: 750;
        color: #1e3a8a;
    }

    .display-waiting-badge {
        padding: 7px 11px;
        border-radius: 50px;
        background: #eff6ff;
        border: 1px solid #dbeafe;
        color: #1d4ed8;
        font-size: 11px;
        font-weight: 700;
    }

    .display-next-list {
        display: flex;
        flex-direction: column;
        gap: 10px;
    }

    .display-next-item {
        display: flex;
        align-items: center;
        gap: 14px;
        padding: 14px 16px;
        border: 1px solid #e8eef7;
        border-radius: 14px;
        background: #fbfdff;
    }

    .display-next-position {
        width: 34px;
        height: 34px;
        min-width: 34px;
        display: flex;
        align-items: center;
        justify-content: center;
        border-radius: 10px;
        background: #f1f5f9;
        color: #64748b;
        font-size: 12px;
        font-weight: 800;
    }

    .display-next-item.first {
        border-color: #bfdbfe;
        background: #f0f7ff;
    }

    .display-next-item.first .display-next-position {
        background: var(--primary);
        color: white;
    }

    .display-next-code {
        font-size: 19px;
        font-weight: 800;
        color: #1e3a8a;
    }

    .display-next-tag {
        margin-left: auto;
        color: var(--primary);
        font-size: 10px;
        font-weight: 800;
        letter-spacing: .8px;
        white-space: nowrap;
    }

    .display-empty-next {
        padding: 18px;
        text-align: center;
        border: 1px dashed #cbd5e1;
        border-radius: 14px;
        color: var(--muted);
        font-size: 13px;
        background: #fbfdff;
    }

    /* WAIT SUMMARY */
    .display-summary {
        display: grid;
        grid-template-columns: repeat(2, minmax(0, 1fr));
        gap: 12px;
        margin-top: 24px;
    }

    .display-summary-item {
        display: flex;
        align-items: center;
        gap: 13px;
        min-width: 0;
        padding: 17px;
        border: 1px solid #e1eaf7;
        border-radius: 15px;
        background: #f8faff;
    }

    .display-summary-icon {
        width: 42px;
        height: 42px;
        min-width: 42px;
        display: flex;
        align-items: center;
        justify-content: center;
        border-radius: 12px;
        background: #eaf2ff;
        color: var(--primary);
        font-size: 18px;
    }

    .display-summary-copy { min-width: 0; }

    .display-summary-label {
        color: var(--muted);
        font-size: 11px;
        margin-bottom: 5px;
    }

    .display-summary-value {
        color: #1e40af;
        font-size: 17px;
        font-weight: 800;
        overflow-wrap: anywhere;
    }

    /* EMPTY SERVICES */
    .display-empty-services {
        grid-column: 1/-1;
        text-align: center;
        padding: 65px 25px;
        border: 1px dashed #bfdbfe;
        border-radius: 22px;
        background: white;
    }

    .display-empty-services i {
        font-size: 45px;
        color: #93c5fd;
    }

    .display-empty-services h2 {
        color: #1e3a8a;
        font-size: 21px;
        margin: 20px 0 10px;
    }

    .display-empty-services p {
        color: var(--muted);
        font-size: 14px;
        line-height: 1.7;
    }

    /* FOOTER */
    .display-footer {
        display: flex;
        align-items: center;
        justify-content: space-between;
        gap: 15px;
        flex-wrap: wrap;
        margin-top: 30px;
        padding-top: 22px;
        border-top: 1px solid var(--border);
        color: var(--muted);
        font-size: 12px;
    }

    .display-footer-note {
        display: flex;
        align-items: center;
        gap: 8px;
    }

    /* RESPONSIVE */
    @media (max-width: 1100px) {
        .display-page { padding: 25px; }
        .display-services { grid-template-columns: 1fr; }
        .display-heading-icon {
            width: 80px;
            height: 80px;
            min-width: 80px;
        }
    }

    @media (max-width: 760px) {
        .display-topbar {
            align-items: flex-start;
            flex-direction: column;
        }

        .display-top-right {
            justify-content: flex-start;
            width: 100%;
        }

        .display-clock { text-align: left; }
        .display-heading-icon { display: none; }
        .display-heading { margin: 28px 0 22px; }
    }

    @media (max-width: 520px) {
        .display-page { padding: 18px; }
        .display-brand-name { font-size: 22px; }
        .display-top-right { gap: 12px; }

        .display-back-btn,
        .display-fullscreen-btn,
        .display-sound-btn {
            padding: 10px 12px;
            font-size: 12px;
        }

        .display-clock-time { font-size: 21px; }
        .display-heading h1 { font-size: 30px; }
        .display-service-header { padding: 18px; }
        .display-current-area { padding: 18px; }
        .display-current-panel { padding: 24px 14px; }
        .display-summary { grid-template-columns: 1fr; }
        .display-next-code { font-size: 17px; }

        .display-footer {
            align-items: flex-start;
            flex-direction: column;
        }
    }

    @media (min-width: 1400px) {
        .display-current-number { font-size: 90px; }
        .display-page { padding-top: 40px; }
    }
    </style>
</head>

<body>

<div class="display-page">

    <!-- TOPBAR -->
    <header class="display-topbar">

        <div class="display-brand">
            <div class="display-brand-icon">
                <i class="bi bi-heart-pulse-fill"></i>
            </div>

            <div>
                <h2 class="display-brand-name">JKNFlow</h2>
                <span class="display-brand-sub">Digital Service Queue</span>
            </div>
        </div>

        <div class="display-top-right">

            <a href="dashboard.php" class="display-back-btn">
                <i class="bi bi-arrow-left"></i>
                Dashboard
            </a>

            <div class="display-live">
                <span class="display-live-dot"></span>
                LIVE
            </div>

            <button type="button" class="display-sound-btn" id="soundToggle" aria-pressed="false">
                <i class="bi bi-volume-mute-fill"></i>
                <span>Aktifkan suara</span>
            </button>

            <div class="display-clock">
                <div class="display-clock-time"><span id="displayClock">--:--:--</span> <small>WIB</small></div>
                <div class="display-clock-date" id="displayDate">--</div>
            </div>

            <button class="display-fullscreen-btn" id="fullscreenBtn" type="button">
                <i class="bi bi-fullscreen"></i>
                Fullscreen
            </button>

        </div>

    </header>

    <!-- HEADING -->
    <section class="display-heading">

        <div class="display-heading-left">
            <div class="display-heading-label">
                <i class="bi bi-broadcast-pin"></i>
                INFORMASI PELAYANAN
            </div>

            <h1>Display Antrean</h1>

            <p>
                Informasi nomor antrean dan estimasi pelayanan
                secara real-time.
            </p>
        </div>

        <div class="display-heading-icon">
            <i class="bi bi-ticket-perforated-fill"></i>
        </div>

    </section>

    <!-- UPDATE STATUS -->
    <div class="display-update-bar">

        <div class="display-connection" id="connectionStatus">
            <i class="bi bi-check-circle-fill"></i>
            Terhubung ke sistem
        </div>

        <div class="display-update-time">
            Pembaruan terakhir:
            <strong id="updatedAt">--:--:--</strong> WIB
        </div>

    </div>

    <!-- SERVICE CARDS -->
    <section class="display-services" id="servicesGrid">

        <?php if (empty($servicesData)): ?>

            <div class="display-empty-services">
                <i class="bi bi-building-x"></i>
                <h2>Belum ada layanan aktif</h2>
                <p>
                    Aktifkan layanan melalui Manajemen Layanan
                    untuk menampilkan antrean.
                </p>
            </div>

        <?php else: ?>

            <?php foreach ($servicesData as $service): ?>

                <article class="display-service-card">

                    <div class="display-service-header">

                        <div class="display-service-title-wrap">
                            <div class="display-service-icon">
                                <i class="bi bi-building"></i>
                            </div>

                            <div>
                                <h2 class="display-service-name">
                                    <?= htmlspecialchars($service['name']) ?>
                                </h2>
                                <div class="display-service-caption">
                                    Informasi pelayanan
                                </div>
                            </div>
                        </div>

                        <span class="display-prefix">
                            <?= htmlspecialchars($service['prefix']) ?>
                        </span>

                    </div>

                    <div class="display-current-area">

                        <div class="display-current-panel">

                            <?php if ($service['current']): ?>

                                <div class="display-current-status <?= $service['current']['status'] === 'in_progress' ? 'serving' : '' ?>">
                                    <span class="display-status-dot"></span>
                                    <?= htmlspecialchars($service['current']['status_label']) ?>
                                </div>

                                <div class="display-current-number">
                                    <?= htmlspecialchars($service['current']['queue_code']) ?>
                                </div>

                                <div class="display-current-time">
                                    <i class="bi bi-clock"></i>
                                    <?= htmlspecialchars($service['current']['time']) ?>
                                </div>

                            <?php else: ?>

                                <div class="display-no-current">
                                    <i class="bi bi-megaphone"></i>
                                    <strong>Belum ada pemanggilan</strong>
                                    <span>Nomor antrean akan muncul di sini</span>
                                </div>

                            <?php endif; ?>

                        </div>

                        <!-- NEXT QUEUES -->
                        <div class="display-next-block">

                            <div class="display-section-heading">
                                <h3>
                                    <i class="bi bi-list-ol"></i>
                                    Antrean Berikutnya
                                </h3>

                                <span class="display-waiting-badge">
                                    <?= (int) $service['waiting_count'] ?> Menunggu
                                </span>
                            </div>

                            <?php if (!empty($service['next'])): ?>

                                <div class="display-next-list">
                                    <?php foreach ($service['next'] as $index => $code): ?>

                                        <div class="display-next-item <?= $index === 0 ? 'first' : '' ?>">
                                            <span class="display-next-position">
                                                <?= $index + 1 ?>
                                            </span>

                                            <strong class="display-next-code">
                                                <?= htmlspecialchars($code) ?>
                                            </strong>

                                            <?php if ($index === 0): ?>
                                                <span class="display-next-tag">BERIKUTNYA</span>
                                            <?php endif; ?>
                                        </div>

                                    <?php endforeach; ?>
                                </div>

                            <?php else: ?>

                                <div class="display-empty-next">
                                    Tidak ada antrean yang menunggu saat ini.
                                </div>

                            <?php endif; ?>

                        </div>

                        <!-- WAITING SUMMARY -->
                        <div class="display-summary">

                            <div class="display-summary-item">
                                <div class="display-summary-icon">
                                    <i class="bi bi-people-fill"></i>
                                </div>

                                <div class="display-summary-copy">
                                    <div class="display-summary-label">
                                        Total antrean menunggu
                                    </div>
                                    <div class="display-summary-value">
                                        <?= (int) $service['waiting_count'] ?> orang
                                    </div>
                                </div>
                            </div>

                            <div class="display-summary-item">
                                <div class="display-summary-icon">
                                    <i class="bi bi-hourglass-split"></i>
                                </div>

                                <div class="display-summary-copy">
                                    <div class="display-summary-label">
                                        Estimasi waktu tunggu
                                    </div>
                                    <div class="display-summary-value">
                                        ~<?= (int) $service['estimated_minutes'] ?> menit
                                    </div>
                                </div>
                            </div>

                        </div>

                    </div>

                </article>

            <?php endforeach; ?>

        <?php endif; ?>

    </section>

    <!-- FOOTER -->
    <footer class="display-footer">
        <div class="display-footer-note">
            <i class="bi bi-info-circle"></i>
            Mohon perhatikan nomor antrean dan layanan yang dituju.
        </div>

        <div>JKNFlow &middot; Independent Simulation Project</div>
    </footer>

</div>

<script>
(function () {
    const grid = document.getElementById('servicesGrid');
    const clock = document.getElementById('displayClock');
    const dateElement = document.getElementById('displayDate');
    const updatedAt = document.getElementById('updatedAt');
    const connectionStatus = document.getElementById('connectionStatus');
    const fullscreenBtn = document.getElementById('fullscreenBtn');
    const soundToggle = document.getElementById('soundToggle');

    // Acuan waktu dari proses PHP, bukan jam lokal browser. PHP di halaman
    // ini sudah memakai Asia/Jakarta, sehingga semua komputer display
    // menunjukkan waktu WIB yang sama.
    let serverTimeAnchorMs = <?= (int) floor(microtime(true) * 1000) ?>;
    let clientMonotonicAnchorMs = performance.now();

    const endpoint = new URL(window.location.href);
    endpoint.searchParams.set('ajax', '1');

    const speechSupported =
        'speechSynthesis' in window &&
        'SpeechSynthesisUtterance' in window;

    let soundEnabled = false;
    let announcementsInitialized = false;
    let isSpeaking = false;

    const lastAnnouncementByService = new Map();
    const speechQueue = [];

    function escapeHtml(value) {
        return String(value ?? '').replace(/[&<>"']/g, function (char) {
            return {
                '&': '&amp;',
                '<': '&lt;',
                '>': '&gt;',
                '"': '&quot;',
                "'": '&#039;'
            }[char];
        });
    }

    function updateSoundButton() {
        if (!speechSupported) {
            soundToggle.disabled = true;
            soundToggle.innerHTML =
                '<i class="bi bi-volume-mute-fill"></i><span>Suara tidak didukung</span>';
            return;
        }

        soundToggle.classList.toggle('is-active', soundEnabled);
        soundToggle.setAttribute('aria-pressed', String(soundEnabled));

        soundToggle.innerHTML = soundEnabled
            ? '<i class="bi bi-volume-up-fill"></i><span>Suara aktif</span>'
            : '<i class="bi bi-volume-mute-fill"></i><span>Aktifkan suara</span>';
    }

    function formatQueueCodeForSpeech(code) {
        const value = String(code ?? '').trim();
        const match = value.match(/^([A-Za-z]+)[\s-]*(\d+)$/);

        if (match) {
            return match[1].split('').join(' ') + ' ' + match[2].split('').join(' ');
        }

        return value.split('').join(' ');
    }

    function processSpeechQueue() {
        if (!speechSupported || !soundEnabled || isSpeaking || speechQueue.length === 0) {
            return;
        }

        const text = speechQueue.shift();
        const utterance = new SpeechSynthesisUtterance(text);
        utterance.lang = 'id-ID';
        utterance.rate = 0.9;
        utterance.pitch = 1;
        utterance.volume = 1;

        const voices = window.speechSynthesis.getVoices();
        const indonesianVoice = voices.find(function (voice) {
            return (voice.lang || '').toLowerCase().startsWith('id');
        });

        if (indonesianVoice) {
            utterance.voice = indonesianVoice;
        }

        isSpeaking = true;

        utterance.onend = function () {
            isSpeaking = false;
            processSpeechQueue();
        };

        utterance.onerror = function () {
            isSpeaking = false;
            processSpeechQueue();
        };

        window.speechSynthesis.speak(utterance);
    }

    function speakText(text) {
        if (!speechSupported || !soundEnabled) return;
        speechQueue.push(text);
        processSpeechQueue();
    }

    // Pada pembacaan pertama, simpan panggilan terakhir sebagai patokan.
    // Jadi nomor yang sudah dipanggil sebelum display dibuka tidak diulang.
    function observeNewAnnouncements(services) {
        if (!announcementsInitialized) {
            services.forEach(function (service) {
                const announcement = service.announcement;
                lastAnnouncementByService.set(
                    String(service.id),
                    announcement ? String(announcement.id) : null
                );
            });

            announcementsInitialized = true;
            return;
        }

        services.forEach(function (service) {
            const serviceKey = String(service.id);
            const announcement = service.announcement;
            const newId = announcement ? String(announcement.id) : null;
            const previousId = lastAnnouncementByService.has(serviceKey)
                ? lastAnnouncementByService.get(serviceKey)
                : null;

            if (announcement && newId && newId !== previousId) {
                const queueCode = formatQueueCodeForSpeech(announcement.queue_code);
                const serviceName = String(service.name || 'layanan');

                speakText(
                    'Nomor antrean ' + queueCode +
                    '. Silakan menuju layanan ' + serviceName + '.'
                );
            }

            lastAnnouncementByService.set(serviceKey, newId);
        });
    }

    function renderService(service) {
        const current = service.current;
        const next = Array.isArray(service.next) ? service.next : [];
        const waitingCount = Number(service.waiting_count) || 0;
        const estimated = Number(service.estimated_minutes) || 0;

        let currentMarkup = '';

        if (current) {
            currentMarkup = `
                <div class="display-current-panel">
                    <div class="display-current-status ${current.status === 'in_progress' ? 'serving' : ''}">
                        <span class="display-status-dot"></span>
                        ${escapeHtml(current.status_label)}
                    </div>
                    <div class="display-current-number">
                        ${escapeHtml(current.queue_code)}
                    </div>
                    <div class="display-current-time">
                        <i class="bi bi-clock"></i>
                        ${escapeHtml(current.time)}
                    </div>
                </div>
            `;
        } else {
            currentMarkup = `
                <div class="display-current-panel">
                    <div class="display-no-current">
                        <i class="bi bi-megaphone"></i>
                        <strong>Belum ada pemanggilan</strong>
                        <span>Nomor antrean akan muncul di sini</span>
                    </div>
                </div>
            `;
        }

        const nextMarkup = next.length
            ? `
                <div class="display-next-list">
                    ${next.map((code, index) => `
                        <div class="display-next-item ${index === 0 ? 'first' : ''}">
                            <span class="display-next-position">${index + 1}</span>
                            <strong class="display-next-code">${escapeHtml(code)}</strong>
                            ${index === 0 ? '<span class="display-next-tag">BERIKUTNYA</span>' : ''}
                        </div>
                    `).join('')}
                </div>
            `
            : `
                <div class="display-empty-next">
                    Tidak ada antrean yang menunggu saat ini.
                </div>
            `;

        return `
            <article class="display-service-card">
                <div class="display-service-header">
                    <div class="display-service-title-wrap">
                        <div class="display-service-icon">
                            <i class="bi bi-building"></i>
                        </div>
                        <div>
                            <h2 class="display-service-name">${escapeHtml(service.name)}</h2>
                            <div class="display-service-caption">Informasi pelayanan</div>
                        </div>
                    </div>
                    <span class="display-prefix">${escapeHtml(service.prefix)}</span>
                </div>

                <div class="display-current-area">
                    ${currentMarkup}

                    <div class="display-next-block">
                        <div class="display-section-heading">
                            <h3><i class="bi bi-list-ol"></i> Antrean Berikutnya</h3>
                            <span class="display-waiting-badge">${waitingCount} Menunggu</span>
                        </div>
                        ${nextMarkup}
                    </div>

                    <div class="display-summary">
                        <div class="display-summary-item">
                            <div class="display-summary-icon">
                                <i class="bi bi-people-fill"></i>
                            </div>
                            <div class="display-summary-copy">
                                <div class="display-summary-label">Total antrean menunggu</div>
                                <div class="display-summary-value">${waitingCount} orang</div>
                            </div>
                        </div>

                        <div class="display-summary-item">
                            <div class="display-summary-icon">
                                <i class="bi bi-hourglass-split"></i>
                            </div>
                            <div class="display-summary-copy">
                                <div class="display-summary-label">Estimasi waktu tunggu</div>
                                <div class="display-summary-value">~${estimated} menit</div>
                            </div>
                        </div>
                    </div>
                </div>
            </article>
        `;
    }

    function renderEmpty() {
        return `
            <div class="display-empty-services">
                <i class="bi bi-building-x"></i>
                <h2>Belum ada layanan aktif</h2>
                <p>Aktifkan layanan melalui Manajemen Layanan untuk menampilkan antrean.</p>
            </div>
        `;
    }

    function updateClock() {
        const now = new Date(
            serverTimeAnchorMs + (performance.now() - clientMonotonicAnchorMs)
        );
        clock.textContent = now.toLocaleTimeString('en-GB', {
            timeZone: 'Asia/Jakarta',
            hour: '2-digit',
            minute: '2-digit',
            second: '2-digit',
            hourCycle: 'h23'
        });
        dateElement.textContent = now.toLocaleDateString('id-ID', {
            timeZone: 'Asia/Jakarta',
            day: '2-digit',
            month: 'long',
            year: 'numeric'
        });
    }

    async function refreshDisplay() {
        try {
            const response = await fetch(endpoint.toString(), {
                cache: 'no-store',
                headers: { 'X-Requested-With': 'XMLHttpRequest' }
            });

            if (!response.ok) {
                throw new Error('Koneksi gagal');
            }

            const data = await response.json();

            if (!Array.isArray(data.services)) {
                throw new Error('Data tidak valid');
            }

            if (Number.isFinite(Number(data.server_time_ms))) {
                serverTimeAnchorMs = Number(data.server_time_ms);
                clientMonotonicAnchorMs = performance.now();
                updateClock();
            }

            // Deteksi panggilan baru sebelum kartu display dirender ulang.
            observeNewAnnouncements(data.services);

            grid.innerHTML = data.services.length
                ? data.services.map(renderService).join('')
                : renderEmpty();

            updatedAt.textContent = data.updated_at || '--:--:--';
            connectionStatus.classList.remove('error');
            connectionStatus.innerHTML =
                '<i class="bi bi-check-circle-fill"></i> Terhubung ke sistem';

        } catch (error) {
            connectionStatus.classList.add('error');
            connectionStatus.innerHTML =
                '<i class="bi bi-exclamation-circle-fill"></i> Koneksi terputus · mencoba kembali';
        }
    }

    soundToggle.addEventListener('click', function () {
        if (!speechSupported) return;

        soundEnabled = !soundEnabled;
        updateSoundButton();

        if (soundEnabled) {
            speakText('Suara pemanggilan antrean JKNFlow telah diaktifkan.');
        } else {
            speechQueue.length = 0;
            window.speechSynthesis.cancel();
            isSpeaking = false;
        }
    });

    fullscreenBtn.addEventListener('click', async function () {
        try {
            if (!document.fullscreenElement) {
                await document.documentElement.requestFullscreen();
            } else {
                await document.exitFullscreen();
            }
        } catch (error) {
            // Fullscreen mungkin ditolak oleh browser.
        }
    });

    function updateFullscreenButton() {
        fullscreenBtn.innerHTML = document.fullscreenElement
            ? '<i class="bi bi-fullscreen-exit"></i> Keluar Fullscreen'
            : '<i class="bi bi-fullscreen"></i> Fullscreen';
    }

    document.addEventListener('fullscreenchange', updateFullscreenButton);

    updateSoundButton();
    updateFullscreenButton();
    updateClock();
    refreshDisplay();

    setInterval(updateClock, 1000);
    setInterval(refreshDisplay, 5000);
})();
</script>

</body>
</html>
