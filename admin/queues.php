
<?php
require_once __DIR__ . '/../includes/auth.php';
requireRole(['admin']);
require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../includes/request.php';

// --------------------------------------------------
// VALIDASI FILTER
// --------------------------------------------------
$selectedDate = jknQueryDate('date', date('Y-m-d'));

if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $selectedDate)) {
    $selectedDate = date('Y-m-d');
}

$dateObject = DateTime::createFromFormat('Y-m-d', $selectedDate);

if (!$dateObject || $dateObject->format('Y-m-d') !== $selectedDate) {
    $selectedDate = date('Y-m-d');
}

$search = jknQueryString('search');
$serviceFilter = jknQueryString('service', '', 20);
$statusFilter = jknQueryString('status', '', 30);

$allowedStatuses = [
    'waiting',
    'called',
    'in_progress',
    'completed',
    'cancelled'
];

if (!in_array($statusFilter, $allowedStatuses, true)) {
    $statusFilter = '';
}

// --------------------------------------------------
// DAFTAR LAYANAN
// --------------------------------------------------
$serviceList = $pdo->query("
    SELECT id, name, prefix
    FROM services
    ORDER BY name ASC
")->fetchAll();

// --------------------------------------------------
// STATISTIK ANTREAN
// --------------------------------------------------
$statStmt = $pdo->prepare("
    SELECT
        COUNT(*) AS total,
        SUM(status = 'waiting') AS waiting,
        SUM(status = 'called') AS called,
        SUM(status = 'in_progress') AS in_progress,
        SUM(status = 'completed') AS completed,
        SUM(status = 'cancelled') AS cancelled
    FROM queues
    WHERE queue_date = ?
");

$statStmt->execute([$selectedDate]);
$stats = $statStmt->fetch();

$stats['total'] = (int)($stats['total'] ?? 0);
$stats['waiting'] = (int)($stats['waiting'] ?? 0);
$stats['called'] = (int)($stats['called'] ?? 0);
$stats['in_progress'] = (int)($stats['in_progress'] ?? 0);
$stats['completed'] = (int)($stats['completed'] ?? 0);
$stats['cancelled'] = (int)($stats['cancelled'] ?? 0);

// --------------------------------------------------
// QUERY MONITORING
// --------------------------------------------------
$sql = "
    SELECT
        q.id,
        q.queue_number,
        q.queue_code,
        q.queue_date,
        q.status,
        q.created_at,
        q.called_at,
        q.started_at,
        q.completed_at,

        s.name AS service_name,
        s.prefix AS service_prefix,

        participant.full_name AS participant_name,
        participant.email AS participant_email,

        officer.full_name AS officer_name

    FROM queues q

    JOIN services s
        ON q.service_id = s.id

    JOIN users participant
        ON q.user_id = participant.id

    LEFT JOIN users officer
        ON q.officer_id = officer.id

    WHERE q.queue_date = ?
";

$params = [$selectedDate];

if ($search !== '') {

    $sql .= "
        AND (
            q.queue_code LIKE ?
            OR participant.full_name LIKE ?
            OR participant.email LIKE ?
        )
    ";

    $searchParam = '%' . $search . '%';

    $params[] = $searchParam;
    $params[] = $searchParam;
    $params[] = $searchParam;
}

if ($serviceFilter !== '') {

    $sql .= " AND q.service_id = ? ";
    $params[] = (int)$serviceFilter;
}

if ($statusFilter !== '') {

    $sql .= " AND q.status = ? ";
    $params[] = $statusFilter;
}

$sql .= "
    ORDER BY
        CASE q.status
            WHEN 'waiting' THEN 1
            WHEN 'called' THEN 2
            WHEN 'in_progress' THEN 3
            WHEN 'completed' THEN 4
            ELSE 5
        END,
        q.created_at ASC
";

$stmt = $pdo->prepare($sql);
$stmt->execute($params);
$queues = $stmt->fetchAll();


// --------------------------------------------------
// RIWAYAT STATUS UNTUK DETAIL
// --------------------------------------------------
$queueLogs = [];

if (!empty($queues)) {

    $queueIds = array_column($queues, 'id');

    $placeholders = implode(
        ',',
        array_fill(0, count($queueIds), '?')
    );

    $logStmt = $pdo->prepare("
        SELECT
            l.queue_id,
            l.old_status,
            l.new_status,
            l.note,
            l.created_at,
            u.full_name AS changed_by_name
        FROM queue_logs l
        LEFT JOIN users u
            ON l.changed_by = u.id
        WHERE l.queue_id IN ($placeholders)
        ORDER BY l.created_at ASC
    ");

    $logStmt->execute($queueIds);
    $logs = $logStmt->fetchAll();

    foreach ($logs as $log) {

        $queueId = $log['queue_id'];

        if (!isset($queueLogs[$queueId])) {
            $queueLogs[$queueId] = [];
        }

        $queueLogs[$queueId][] = $log;
    }
}

// --------------------------------------------------
// HELPER STATUS
// --------------------------------------------------
function queueStatusLabel($status)
{
    switch ($status) {
        case 'waiting':
            return 'Menunggu';

        case 'called':
            return 'Dipanggil';

        case 'in_progress':
            return 'Sedang Diproses';

        case 'completed':
            return 'Selesai';

        case 'cancelled':
            return 'Dibatalkan';

        default:
            return 'Tidak Diketahui';
    }
}

function queueStatusClass($status)
{
    switch ($status) {
        case 'waiting':
            return 'queue-status-waiting';

        case 'called':
            return 'queue-status-called';

        case 'in_progress':
            return 'queue-status-progress';

        case 'completed':
            return 'queue-status-completed';

        case 'cancelled':
            return 'queue-status-cancelled';

        default:
            return 'queue-status-unknown';
    }
}

function queueTime($time)
{
    if (!$time) {
        return '-';
    }

    return date('H:i', strtotime($time));
}

require_once __DIR__ . '/../includes/header.php';
?>

<div class="admin-layout">

    <!-- SIDEBAR -->
    <aside class="admin-sidebar">

        <div class="admin-brand">

            <div class="admin-brand-icon">
                <i class="bi bi-heart-pulse-fill"></i>
            </div>

            <div>
                <strong>JKNFlow</strong>
                <small>Admin Panel</small>
            </div>

        </div>

        <div class="admin-sidebar-label">MENU UTAMA</div>

        <nav class="admin-nav">

            <a href="dashboard.php" class="admin-nav-item">
                <i class="bi bi-grid-1x2-fill"></i>
                <span>Dashboard</span>
            </a>

            <a href="users.php" class="admin-nav-item">
                <i class="bi bi-people-fill"></i>
                <span>Manajemen Pengguna</span>
            </a>

            <a href="services.php" class="admin-nav-item">
                <i class="bi bi-building"></i>
                <span>Manajemen Layanan</span>
            </a>

            <a href="queues.php" class="admin-nav-item active">
                <i class="bi bi-ticket-perforated"></i>
                <span>Monitoring Antrean</span>
            </a>

            <a href="analytics.php" class="admin-nav-item">
                <i class="bi bi-bar-chart-line-fill"></i>
                <span>Analytics</span>
            </a>

        </nav>

        <div class="admin-sidebar-label">SISTEM</div>

        <nav class="admin-nav">

            <a href="display.php" class="admin-nav-item">
                <i class="bi bi-display"></i>
                <span>Display Antrean</span>
            </a>

            <a href="audit.php" class="admin-nav-item">
                <i class="bi bi-clock-history"></i>
                <span>Audit Trail</span>
            </a>

        </nav>

        <div class="admin-sidebar-bottom">

            <div class="admin-sidebar-profile">

                <div class="admin-avatar">
                    <i class="bi bi-person-fill"></i>
                </div>

                <div class="admin-profile-text">
                    <strong>
                        <?= htmlspecialchars($_SESSION['full_name']) ?>
                    </strong>
                    <small>Administrator</small>
                </div>

            </div>

            <a href="../logout.php" class="admin-logout">
                <i class="bi bi-box-arrow-right"></i>
                Logout
            </a>

        </div>

    </aside>

    <!-- MAIN -->
    <main class="admin-main">

        <header class="admin-topbar">

            <div>
                <span class="admin-topbar-label">
                    QUEUE MONITORING
                </span>
                <h1>Monitoring Antrean</h1>
            </div>

            <div class="admin-topbar-right">

                <div class="admin-date">
                    <i class="bi bi-calendar3"></i>
                    <?= date('d M Y') ?>
                </div>

                <div class="admin-topbar-user">

                    <div class="admin-avatar admin-avatar-top">
                        <i class="bi bi-person-fill"></i>
                    </div>

                    <div>
                        <strong>
                            <?= htmlspecialchars($_SESSION['full_name']) ?>
                        </strong>
                        <small>Administrator</small>
                    </div>

                </div>

            </div>

        </header>

        <!-- INTRO -->
        <section class="queue-page-intro">

            <div class="queue-intro-icon">
                <i class="bi bi-ticket-perforated-fill"></i>
            </div>

            <div>
                <h2>Pusat pemantauan pelayanan</h2>

                <p>
                    Pantau alur antrean, status pelayanan, peserta,
                    dan petugas dalam satu halaman monitoring.
                </p>
            </div>

            
<div class="queue-intro-visual" aria-hidden="true">

    <div class="queue-visual-orbit orbit-one"></div>
    <div class="queue-visual-orbit orbit-two"></div>

    <!-- MAIN QUEUE CARD -->
    <div class="queue-visual-main">

        <div class="queue-visual-header">
            <span class="queue-visual-live"></span>
            <span>LIVE QUEUE BOARD</span>
            <i class="bi bi-grid-1x2-fill"></i>
        </div>

        <div class="queue-visual-code">A-024</div>

        <div class="queue-visual-description">
            Current queue number
        </div>

        <div class="queue-visual-progress">
            <span></span>
            <span></span>
            <span></span>
            <span></span>
            <span></span>
            <span></span>
        </div>

        <div class="queue-visual-status">
            <span>
                <i class="bi bi-circle-fill"></i>
                Waiting
            </span>

            <span>
                <i class="bi bi-check-circle-fill"></i>
                Service
            </span>
        </div>

    </div>

    <div class="queue-visual-circle"></div>
    <div class="queue-visual-sparkle">
        <i class="bi bi-stars"></i>
    </div>

</div>

        </section>

        <!-- DATE -->
        <div class="queue-date-heading">

            <div>
                <span class="queue-date-label">
                    DATA ANTREAN
                </span>

                <h2>
                    <?= date('d F Y', strtotime($selectedDate)) ?>
                </h2>
            </div>

            <form method="GET" class="queue-date-form">

                <label for="queueDate">
                    <i class="bi bi-calendar-event"></i>
                    Pilih tanggal
                </label>

                <input
                    type="date"
                    name="date"
                    id="queueDate"
                    value="<?= htmlspecialchars($selectedDate) ?>"
                    onchange="this.form.submit()"
                >

            </form>

        </div>

        <!-- STATISTICS -->
        <section class="queue-stat-grid" data-live-region="queue-stats">

            <div class="queue-stat-card">

                <div class="queue-stat-icon qs-blue">
                    <i class="bi bi-ticket-perforated"></i>
                </div>

                <div>
                    <small>Total Antrean</small>
                    <h3><?= $stats['total'] ?></h3>
                    <span>Registrasi pada tanggal ini</span>
                </div>

            </div>

            <div class="queue-stat-card">

                <div class="queue-stat-icon qs-gray">
                    <i class="bi bi-hourglass-split"></i>
                </div>

                <div>
                    <small>Menunggu</small>
                    <h3><?= $stats['waiting'] ?></h3>
                    <span>Belum dipanggil</span>
                </div>

            </div>

            <div class="queue-stat-card">

                <div class="queue-stat-icon qs-purple">
                    <i class="bi bi-megaphone"></i>
                </div>

                <div>
                    <small>Dipanggil</small>
                    <h3><?= $stats['called'] ?></h3>
                    <span>Menunggu tindak lanjut</span>
                </div>

            </div>

            <div class="queue-stat-card">

                <div class="queue-stat-icon qs-orange">
                    <i class="bi bi-arrow-repeat"></i>
                </div>

                <div>
                    <small>Diproses</small>
                    <h3><?= $stats['in_progress'] ?></h3>
                    <span>Pelayanan berlangsung</span>
                </div>

            </div>

            <div class="queue-stat-card">

                <div class="queue-stat-icon qs-green">
                    <i class="bi bi-check-circle"></i>
                </div>

                <div>
                    <small>Selesai</small>
                    <h3><?= $stats['completed'] ?></h3>
                    <span>Pelayanan selesai</span>
                </div>

            </div>

            <div class="queue-stat-card">

                <div class="queue-stat-icon qs-gray">
                    <i class="bi bi-x-circle"></i>
                </div>

                <div>
                    <small>Dibatalkan</small>
                    <h3><?= $stats['cancelled'] ?></h3>
                    <span>Dibatalkan oleh peserta</span>
                </div>

            </div>

        </section>

        <!-- PANEL -->
        <section class="queue-management-panel">

            <div class="queue-panel-heading">

                <div>
                    <h3>Daftar Antrean</h3>
                    <p>
                        Monitoring seluruh transaksi pelayanan
                    </p>
                </div>

                <div class="queue-monitoring-tag">
                    <i class="bi bi-eye-fill"></i>
                    Mode Monitoring
                </div>

            </div>

            <!-- FILTER -->
            <form method="GET" class="queue-filter-form">

                <input
                    type="hidden"
                    name="date"
                    value="<?= htmlspecialchars($selectedDate) ?>"
                >

                <div class="queue-search-box">

                    <i class="bi bi-search"></i>

                    <input
                        type="text"
                        name="search"
                        value="<?= htmlspecialchars($search) ?>"
                        placeholder="Cari nomor antrean, peserta, email..."
                    >

                </div>

                <select name="service" class="queue-filter-select">

                    <option value="">Semua Layanan</option>

                    <?php foreach ($serviceList as $service): ?>

                        <option
                            value="<?= (int)$service['id'] ?>"
                            <?= $serviceFilter === (string)$service['id']
                                ? 'selected'
                                : '' ?>
                        >
                            <?= htmlspecialchars($service['name']) ?>
                        </option>

                    <?php endforeach; ?>

                </select>

                <select name="status" class="queue-filter-select">

                    <option value="">Semua Status</option>

                    <option
                        value="waiting"
                        <?= $statusFilter === 'waiting' ? 'selected' : '' ?>
                    >
                        Menunggu
                    </option>

                    <option
                        value="called"
                        <?= $statusFilter === 'called' ? 'selected' : '' ?>
                    >
                        Dipanggil
                    </option>

                    <option
                        value="in_progress"
                        <?= $statusFilter === 'in_progress' ? 'selected' : '' ?>
                    >
                        Sedang Diproses
                    </option>

                    <option
                        value="completed"
                        <?= $statusFilter === 'completed' ? 'selected' : '' ?>
                    >
                        Selesai
                    </option>

                    <option
                        value="cancelled"
                        <?= $statusFilter === 'cancelled' ? 'selected' : '' ?>
                    >
                        Dibatalkan
                    </option>

                </select>

                <button type="submit" class="queue-filter-button">
                    Filter
                </button>

                <a
                    href="queues.php?date=<?= htmlspecialchars($selectedDate) ?>"
                    class="queue-reset-button"
                >
                    Reset
                </a>

            </form>

            <!-- TABLE -->
            <div class="admin-table-wrapper">

                <table class="admin-table queue-table">

                    <thead>

                        <tr>
                            <th>Nomor Antrean</th>
                            <th>Peserta</th>
                            <th>Layanan</th>
                            <th>Petugas</th>
                            <th>Waktu Daftar</th>
                            <th>Status</th>
                            <th>Detail</th>
                        </tr>

                    </thead>

                    <tbody data-live-region="queue-rows">

                    <?php if (empty($queues)): ?>

                        <tr>

                            <td colspan="7">

                                <div class="admin-empty">
                                    <i class="bi bi-ticket-perforated"></i>
                                    <span>
                                        Tidak ada antrean pada filter ini.
                                    </span>
                                </div>

                            </td>

                        </tr>

                    <?php else: ?>

                        <?php foreach ($queues as $queue): ?>

                            <?php

                            $detail = [
                                'code' => $queue['queue_code'],
                                'participant' => $queue['participant_name'],
                                'email' => $queue['participant_email'],
                                'service' => $queue['service_name'],
                                'officer' => $queue['officer_name'] ?: 'Belum ditugaskan',
                                'status' => queueStatusLabel($queue['status']),
                                'created' => $queue['created_at'],
                                'called' => $queue['called_at'],
                                'started' => $queue['started_at'],
                                'completed' => $queue['completed_at'],
                                'logs' => $queueLogs[$queue['id']] ?? []
                            ];

                            $detailJson = htmlspecialchars(
                                json_encode(
                                    $detail,
                                    JSON_HEX_TAG |
                                    JSON_HEX_APOS |
                                    JSON_HEX_AMP |
                                    JSON_HEX_QUOT
                                ),
                                ENT_QUOTES,
                                'UTF-8'
                            );

                            ?>

                            <tr>

                                <td>

                                    <div class="queue-code-cell">

                                        <div class="queue-code-icon">
                                            <i class="bi bi-ticket-perforated-fill"></i>
                                        </div>

                                        <strong>
                                            <?= htmlspecialchars($queue['queue_code']) ?>
                                        </strong>

                                    </div>

                                </td>

                                <td>

                                    <div class="queue-participant-cell">

                                        <strong>
                                            <?= htmlspecialchars($queue['participant_name']) ?>
                                        </strong>

                                        <small>
                                            <?= htmlspecialchars($queue['participant_email']) ?>
                                        </small>

                                    </div>

                                </td>

                                <td>

                                    <div class="queue-service-cell">

                                        <strong>
                                            <?= htmlspecialchars($queue['service_name']) ?>
                                        </strong>

                                        <small>
                                            Prefix <?= htmlspecialchars($queue['service_prefix']) ?>
                                        </small>

                                    </div>

                                </td>

                                <td>

                                    <div class="queue-officer-cell">

                                        <i class="bi bi-person-badge"></i>

                                        <?= htmlspecialchars(
                                            $queue['officer_name']
                                                ?: 'Belum ditugaskan'
                                        ) ?>

                                    </div>

                                </td>

                                <td>

                                    <div class="queue-time-cell">

                                        <strong>
                                            <?= queueTime($queue['created_at']) ?>
                                        </strong>

                                        <small>
                                            <?= date(
                                                'd/m/Y',
                                                strtotime($queue['created_at'])
                                            ) ?>
                                        </small>

                                    </div>

                                </td>

                                <td>

                                    <span class="queue-status-badge <?= queueStatusClass($queue['status']) ?>">

                                        <span></span>

                                        <?= htmlspecialchars(
                                            queueStatusLabel($queue['status'])
                                        ) ?>

                                    </span>

                                </td>

                                <td>

                                    <button
                                        type="button"
                                        class="queue-detail-button"
                                        data-queue="<?= $detailJson ?>"
                                        data-bs-toggle="modal"
                                        data-bs-target="#queueDetailModal"
                                    >
                                        <i class="bi bi-eye"></i>
                                        Detail
                                    </button>

                                </td>

                            </tr>

                        <?php endforeach; ?>

                    <?php endif; ?>

                    </tbody>

                </table>

            </div>

            <div class="queue-table-footer" data-live-region="queue-count">

                <span>
                    Menampilkan <?= count($queues) ?> antrean
                </span>

                <span>
                    JKNFlow Queue Monitoring
                </span>

            </div>

        </section>

        <footer class="admin-page-footer">

            <span>
                <i class="bi bi-shield-check"></i>
                JKNFlow Independent Simulation
            </span>

            <span>
                &copy; <?= date('Y') ?> JKNFlow
            </span>

        </footer>

    </main>

</div>

<!-- MODAL DETAIL -->
<div class="modal fade" id="queueDetailModal" tabindex="-1">

    <div class="modal-dialog modal-dialog-centered modal-lg">

        <div class="modal-content queue-detail-modal">

            <div class="modal-header queue-detail-modal-header">

                <div>

                    <span class="queue-modal-eyebrow">
                        TRANSACTION DETAILS
                    </span>

                    <h5 class="modal-title">
                        Detail Antrean
                    </h5>

                </div>

                <button
                    type="button"
                    class="btn-close"
                    data-bs-dismiss="modal"
                ></button>

            </div>

            <div class="modal-body queue-detail-modal-body">

                <div class="queue-detail-hero">

                    <div class="queue-detail-hero-icon">
                        <i class="bi bi-ticket-perforated-fill"></i>
                    </div>

                    <div>
                        <small>Nomor Antrean</small>
                        <h2 id="detailQueueCode">-</h2>
                    </div>

                    <div class="queue-detail-hero-status">
                        <small>Status</small>
                        <strong id="detailQueueStatus">-</strong>
                    </div>

                </div>

                <div class="queue-detail-grid">

                    <div class="queue-detail-info">

                        <span class="queue-detail-label">
                            <i class="bi bi-person-fill"></i>
                            Informasi Peserta
                        </span>

                        <strong id="detailParticipant">-</strong>

                        <small id="detailEmail">-</small>

                    </div>

                    <div class="queue-detail-info">

                        <span class="queue-detail-label">
                            <i class="bi bi-building"></i>
                            Layanan
                        </span>

                        <strong id="detailService">-</strong>

                    </div>

                    <div class="queue-detail-info">

                        <span class="queue-detail-label">
                            <i class="bi bi-person-badge"></i>
                            Petugas
                        </span>

                        <strong id="detailOfficer">-</strong>

                    </div>

                    <div class="queue-detail-info">

                        <span class="queue-detail-label">
                            <i class="bi bi-calendar3"></i>
                            Waktu Pendaftaran
                        </span>

                        <strong id="detailCreated">-</strong>

                    </div>

                </div>

                <div class="queue-detail-timeline-section">

                    <h6>
                        <i class="bi bi-clock-history"></i>
                        Timeline Pelayanan
                    </h6>

                    <div id="detailTimeline" class="queue-detail-timeline">

                        <div class="queue-detail-empty">
                            Belum ada riwayat perubahan status.
                        </div>

                    </div>

                </div>

            </div>

            <div class="modal-footer queue-detail-modal-footer">

                <button
                    type="button"
                    class="queue-close-button"
                    data-bs-dismiss="modal"
                >
                    Tutup
                </button>

            </div>

        </div>

    </div>

</div>

<script>
const queueDetailModal = document.getElementById('queueDetailModal');

function formatDateTime(value) {

    if (!value) {
        return 'Belum tercatat';
    }

    const date = new Date(value.replace(' ', 'T'));

    if (isNaN(date.getTime())) {
        return value;
    }

    return date.toLocaleString('id-ID', {
        dateStyle: 'medium',
        timeStyle: 'short'
    });
}

const timelineStatusLabels = {
    waiting: 'Menunggu',
    called: 'Dipanggil',
    in_progress: 'Sedang Diproses',
    completed: 'Selesai',
    cancelled: 'Dibatalkan'
};

if (queueDetailModal) {

    queueDetailModal.addEventListener('show.bs.modal', function (event) {

        const button = event.relatedTarget;
        const detail = JSON.parse(button.getAttribute('data-queue'));

        document.getElementById('detailQueueCode').textContent =
            detail.code || '-';

        document.getElementById('detailQueueStatus').textContent =
            detail.status || '-';

        document.getElementById('detailParticipant').textContent =
            detail.participant || '-';

        document.getElementById('detailEmail').textContent =
            detail.email || '-';

        document.getElementById('detailService').textContent =
            detail.service || '-';

        document.getElementById('detailOfficer').textContent =
            detail.officer || '-';

        document.getElementById('detailCreated').textContent =
            formatDateTime(detail.created);

        const timeline = document.getElementById('detailTimeline');

        timeline.innerHTML = '';

        if (detail.logs && detail.logs.length > 0) {

            detail.logs.forEach(function(log) {

                const item = document.createElement('div');
                item.className = 'queue-timeline-item';

                const dot = document.createElement('div');
                dot.className = 'queue-timeline-dot';

                const content = document.createElement('div');
                content.className = 'queue-timeline-content';

                const heading = document.createElement('strong');
                heading.textContent =
                    timelineStatusLabels[log.new_status] ||
                    log.new_status ||
                    '-';

                const time = document.createElement('small');
                time.textContent = formatDateTime(log.created_at);

                const actor = document.createElement('p');
                actor.textContent =
                    'Diubah oleh: ' +
                    (log.changed_by_name || 'Pengguna tidak diketahui');

                content.appendChild(heading);
                content.appendChild(time);
                content.appendChild(actor);

                if (log.note) {
                    const note = document.createElement('p');
                    note.textContent = 'Catatan: ' + log.note;
                    content.appendChild(note);
                }

                item.appendChild(dot);
                item.appendChild(content);

                timeline.appendChild(item);

            });

        } else {

            const empty = document.createElement('div');
            empty.className = 'queue-detail-empty';
            empty.textContent =
                'Belum ada riwayat perubahan status.';

            timeline.appendChild(empty);

        }

    });

}
</script>

<?php require_once __DIR__ . '/../includes/footer.php'; ?>
