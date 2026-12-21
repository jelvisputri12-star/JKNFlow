
<?php
require_once __DIR__ . '/../includes/auth.php';
requireRole(['admin']);

require_once __DIR__ . '/../config/database.php';

$today = date('Y-m-d');

// Statistik antrean hari ini
$stmt = $pdo->prepare("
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
$stmt->execute([$today]);
$queueStats = $stmt->fetch();

// Statistik pengguna
$userStats = $pdo->query("
    SELECT COUNT(*) AS total
    FROM users
    WHERE is_active = 1
")->fetch();

// Statistik layanan aktif
$serviceStats = $pdo->query("
    SELECT COUNT(*) AS total
    FROM services
    WHERE is_active = 1
")->fetch();

// Antrean terbaru
$stmt = $pdo->prepare("
    SELECT
        q.queue_code,
        q.status,
        q.created_at,
        s.name AS service_name,
        u.full_name AS participant_name
    FROM queues q
    JOIN services s ON q.service_id = s.id
    JOIN users u ON q.user_id = u.id
    WHERE q.queue_date = ?
    ORDER BY q.created_at DESC
    LIMIT 8
");
$stmt->execute([$today]);
$recentQueues = $stmt->fetchAll();

// Data antrean per layanan
$stmt = $pdo->prepare("
    SELECT
        s.name,
        COUNT(q.id) AS total
    FROM services s
    LEFT JOIN queues q
        ON q.service_id = s.id
        AND q.queue_date = ?
    WHERE s.is_active = 1
    GROUP BY s.id, s.name
");
$stmt->execute([$today]);
$serviceChart = $stmt->fetchAll();

$hasQueueDataToday = (int)($queueStats['total'] ?? 0) > 0;

require_once __DIR__ . '/../includes/header.php';
?>

<style>
.admin-chart-container {
    position: relative;
    width: 100%;
    height: 300px;
    min-width: 0;
}

.admin-chart-container canvas {
    width: 100% !important;
    height: 100% !important;
}

.dashboard-overview .admin-panel-header h3 { font-size: 18px; }
.dashboard-overview .admin-panel-header p,
.dashboard-overview .admin-panel-link { font-size: 13px; }
.dashboard-overview .admin-panel-header p { color: #64748b; }
.dashboard-overview .admin-content-grid {
    grid-template-columns: minmax(260px, 1fr) minmax(0, 1.7fr);
    align-items: stretch;
}
.dashboard-overview .admin-chart-empty,
.dashboard-overview .admin-empty-queue {
    min-height: 235px;
    display: flex;
    flex-direction: column;
    align-items: center;
    justify-content: center;
    gap: 10px;
    padding: 22px;
    text-align: center;
    background: #f5f9ff;
    border: 1px dashed #bfd6ef;
    border-radius: 15px;
}
.dashboard-overview .admin-chart-empty-art,
.dashboard-overview .admin-empty-queue-visual {
    display: grid;
    place-items: center;
    width: 56px;
    height: 56px;
    border-radius: 17px;
    background: #dfedff;
    color: #1766bb;
    font-size: 25px;
    margin-bottom: 4px;
}
.dashboard-overview .admin-chart-empty-orbit,
.dashboard-overview .admin-chart-empty-bars,
.dashboard-overview .admin-chart-empty-spark,
.dashboard-overview .admin-empty-queue-circle,
.dashboard-overview .admin-empty-queue-spark,
.dashboard-overview .admin-empty-queue-dot { display: none; }
.dashboard-overview .admin-chart-empty strong,
.dashboard-overview .admin-empty-queue strong { color: #234467; font-size: 16px; }
.dashboard-overview .admin-chart-empty p,
.dashboard-overview .admin-empty-queue p {
    color: #526781;
    font-size: 13px;
    line-height: 1.6;
    margin: 4px auto 0;
    max-width: 340px;
}
.dashboard-overview .admin-chart-empty-note,
.dashboard-overview .admin-empty-queue a {
    display: inline-block;
    color: #175eae;
    font-size: 12px;
    font-weight: 700;
    margin-top: 8px;
}
.dashboard-overview .admin-table tbody td { font-size: 13px; }
.dashboard-overview .admin-table thead th { font-size: 11px; color: #526781; }
.dashboard-overview .admin-table td:has(.admin-empty-queue) { padding: 10px 0 0; }
.dashboard-overview .admin-table:has(.admin-empty-queue) { min-width: 0; }
.dashboard-overview .admin-stat-top span,
.dashboard-overview .admin-stat-footer,
.dashboard-overview .admin-mini-stat small { font-size: 12px; }
.dashboard-overview .admin-stat-card { min-width: 0; }
.dashboard-overview .admin-stat-card h3 { margin: 12px 0 8px; }
.dashboard-overview .admin-empty-queue-content { width: 100%; }
.dashboard-overview .admin-empty-queue a { text-decoration: none; }
.dashboard-overview .admin-empty-queue a:hover { text-decoration: underline; }
.dashboard-overview .dashboard-service-bars { height: auto; min-height: 220px; display: grid; align-content: center; gap: 15px; }
.dashboard-service-bar > div:first-child { display: flex; justify-content: space-between; gap: 10px; color: #334e6b; font-size: 13px; }
.dashboard-service-track { height: 10px; margin-top: 6px; background: #e0ecfa; border-radius: 20px; overflow: hidden; }
.dashboard-service-track span { display: block; height: 100%; background: #1677df; border-radius: inherit; }
@media (min-width: 1200px) {
    .dashboard-overview .admin-stat-grid { grid-template-columns: repeat(5, minmax(0, 1fr)); }
}
@media (min-width: 801px) and (max-width: 1199px) {
    .dashboard-overview .admin-stat-grid { grid-template-columns: repeat(3, minmax(0, 1fr)); }
}
@media (max-width: 1100px) {
    .dashboard-overview .admin-content-grid { grid-template-columns: 1fr; }
}
</style>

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

        <div class="admin-sidebar-label">
            MENU UTAMA
        </div>

        <nav class="admin-nav">

            <a href="dashboard.php" class="admin-nav-item active">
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

            <a href="queues.php" class="admin-nav-item">
                <i class="bi bi-ticket-perforated"></i>
                <span>Monitoring Antrean</span>
            </a>

            <a href="analytics.php" class="admin-nav-item">
                <i class="bi bi-bar-chart-line-fill"></i>
                <span>Analytics</span>
            </a>

        </nav>

        <div class="admin-sidebar-label">
            SISTEM
        </div>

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

    <!-- MAIN CONTENT -->
    <main class="admin-main dashboard-overview">

        <!-- TOPBAR -->
        <header class="admin-topbar">

            <div>
                <span class="admin-topbar-label">
                    OVERVIEW
                </span>
                <h1>Dashboard</h1>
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

        <!-- WELCOME -->
        <section class="admin-welcome">

            <div class="admin-welcome-content">

                <span class="admin-welcome-badge">
                    <i class="bi bi-stars"></i>
                    ADMINISTRATOR
                </span>

                <h2>
                    Selamat datang,
                    <?= htmlspecialchars($_SESSION['full_name']) ?>!
                </h2>

                <p>
                    Pantau aktivitas pelayanan dan kelola
                    sistem antrean JKNFlow dari satu tempat.
                </p>

            </div>

            <!-- DECORATIVE DASHBOARD VISUAL -->
            <div class="admin-welcome-visual" aria-hidden="true">

                <div class="admin-visual-orbit orbit-dashboard-one"></div>
                <div class="admin-visual-orbit orbit-dashboard-two"></div>

                <div class="admin-visual-main-card">

                    <div class="admin-visual-top">

                        <div>
                            <span class="admin-visual-live"></span>
                            SYSTEM OVERVIEW
                        </div>

                        <i class="bi bi-grid-1x2-fill"></i>

                    </div>

                    <div class="admin-visual-metrics">

                        <div class="admin-visual-metric">
                            <i class="bi bi-ticket-perforated"></i>
                            <strong>QUEUE</strong>
                            <span>01</span>
                        </div>

                        <div class="admin-visual-metric">
                            <i class="bi bi-people"></i>
                            <strong>USERS</strong>
                            <span>02</span>
                        </div>

                        <div class="admin-visual-metric">
                            <i class="bi bi-activity"></i>
                            <strong>SERVICE</strong>
                            <span>03</span>
                        </div>

                    </div>

                    <div class="admin-visual-chart">

                        <div class="admin-visual-chart-line"></div>

                        <span></span>
                        <span></span>
                        <span></span>
                        <span></span>
                        <span></span>
                        <span></span>

                    </div>

                </div>

                <div class="admin-visual-sparkle sparkle-admin-one">
                    <i class="bi bi-stars"></i>
                </div>

                <div class="admin-visual-sparkle sparkle-admin-two">
                    <i class="bi bi-plus-circle-fill"></i>
                </div>

            </div>

        </section>

        <!-- STATISTICS -->
        <section class="admin-stat-grid" data-live-region="dashboard-stats">

            <div class="admin-stat-card stat-blue">

                <div class="admin-stat-top">
                    <span>Total Antrean Hari Ini</span>
                    <div class="admin-stat-icon">
                        <i class="bi bi-ticket-perforated"></i>
                    </div>
                </div>

                <h3><?= (int)($queueStats['total'] ?? 0) ?></h3>

                <div class="admin-stat-footer">
                    <i class="bi bi-calendar-check"></i>
                    Data tanggal <?= date('d/m/Y') ?>
                </div>

            </div>

            <div class="admin-stat-card stat-orange">

                <div class="admin-stat-top">
                    <span>Menunggu</span>
                    <div class="admin-stat-icon">
                        <i class="bi bi-hourglass-split"></i>
                    </div>
                </div>

                <h3><?= (int)($queueStats['waiting'] ?? 0) ?></h3>

                <div class="admin-stat-footer">
                    Antrean belum dipanggil
                </div>

            </div>

            <div class="admin-stat-card stat-purple">

                <div class="admin-stat-top">
                    <span>Sedang Dilayani</span>
                    <div class="admin-stat-icon">
                        <i class="bi bi-person-workspace"></i>
                    </div>
                </div>

                <h3>
                    <?= (int)($queueStats['in_progress'] ?? 0) ?>
                </h3>

                <div class="admin-stat-footer">
                    Pelayanan berlangsung
                </div>

            </div>

            <div class="admin-stat-card stat-green">

                <div class="admin-stat-top">
                    <span>Selesai</span>
                    <div class="admin-stat-icon">
                        <i class="bi bi-check-circle"></i>
                    </div>
                </div>

                <h3>
                    <?= (int)($queueStats['completed'] ?? 0) ?>
                </h3>

                <div class="admin-stat-footer">
                    Pelayanan selesai
                </div>

            </div>

            <div class="admin-stat-card stat-orange">

                <div class="admin-stat-top">
                    <span>Dibatalkan</span>
                    <div class="admin-stat-icon">
                        <i class="bi bi-x-circle"></i>
                    </div>
                </div>

                <h3><?= (int)($queueStats['cancelled'] ?? 0) ?></h3>

                <div class="admin-stat-footer">
                    Antrean dibatalkan peserta
                </div>

            </div>

        </section>

        <!-- SECONDARY STATS -->
        <section class="admin-secondary-grid" data-live-region="dashboard-secondary">

            <div class="admin-mini-stat">

                <div class="admin-mini-icon mini-blue">
                    <i class="bi bi-people"></i>
                </div>

                <div>
                    <small>Pengguna Aktif</small>
                    <h3><?= (int)$userStats['total'] ?></h3>
                </div>

            </div>

            <div class="admin-mini-stat">

                <div class="admin-mini-icon mini-green">
                    <i class="bi bi-building"></i>
                </div>

                <div>
                    <small>Layanan Aktif</small>
                    <h3><?= (int)$serviceStats['total'] ?></h3>
                </div>

            </div>

            <div class="admin-mini-stat">

                <div class="admin-mini-icon mini-orange">
                    <i class="bi bi-telephone-outbound"></i>
                </div>

                <div>
                    <small>Dipanggil</small>
                    <h3><?= (int)($queueStats['called'] ?? 0) ?></h3>
                </div>

            </div>

        </section>

        <!-- CHART + RECENT QUEUES -->
        <section class="admin-content-grid" data-live-region="dashboard-content">

            <!-- CHART -->
            <div class="admin-panel">

                <div class="admin-panel-header">

                    <div>
                        <h3>Antrean per Layanan</h3>
                        <p>Distribusi antrean hari ini</p>
                    </div>

                    <div class="admin-panel-icon">
                        <i class="bi bi-pie-chart"></i>
                    </div>

                </div>

                <div class="admin-chart-container dashboard-service-bars">
                    <?php $chartTotal = array_sum(array_map('intval', array_column($serviceChart, 'total'))); ?>
                    <?php foreach ($serviceChart as $chartRow): ?>
                        <div class="dashboard-service-bar">
                            <div><span><?= htmlspecialchars($chartRow['name']) ?></span><strong><?= (int)$chartRow['total'] ?></strong></div>
                            <div class="dashboard-service-track"><span style="width: <?= $chartTotal > 0 ? round(100 * (int)$chartRow['total'] / $chartTotal, 2) : 0 ?>%"></span></div>
                        </div>
                    <?php endforeach; ?>
                    <?php if ($chartTotal === 0): ?><p>Belum ada antrean hari ini.</p><?php endif; ?>
                </div>
            </div>
            <!-- RECENT QUEUES -->
            <div class="admin-panel admin-queue-panel">

                <div class="admin-panel-header">

                    <div>
                        <h3>Antrean Terbaru</h3>
                        <p>Aktivitas pendaftaran terkini</p>
                    </div>

                    <a href="queues.php" class="admin-panel-link">
                        Lihat semua
                        <i class="bi bi-arrow-right"></i>
                    </a>

                </div>

                <div class="admin-table-wrapper">

                    <table class="admin-table">

                        <thead>
                            <tr>
                                <th>Nomor</th>
                                <th>Peserta</th>
                                <th>Layanan</th>
                                <th>Status</th>
                            </tr>
                        </thead>

                        <tbody>

                        <?php if (empty($recentQueues)): ?>

                            <tr>
                                <td colspan="4">

                                    <div class="admin-empty-queue">

                                        <div class="admin-empty-queue-visual">

                                            <div class="admin-empty-queue-circle"></div>

                                            <div class="admin-empty-queue-ticket">
                                                <i class="bi bi-ticket-perforated-fill"></i>
                                            </div>

                                            <span class="admin-empty-queue-spark">
                                                <i class="bi bi-stars"></i>
                                            </span>

                                            <span class="admin-empty-queue-dot"></span>

                                        </div>

                                        <div class="admin-empty-queue-content">

                                            <strong>Belum ada antrean terbaru</strong>

                                            <p>
                                                Pendaftaran antrean yang dilakukan peserta
                                                akan muncul otomatis di bagian ini.
                                            </p>

                                            <a href="queues.php">
                                                Lihat Monitoring Antrean
                                                <i class="bi bi-arrow-right"></i>
                                            </a>

                                        </div>

                                    </div>

                                </td>
                            </tr>

                        <?php else: ?>

                            <?php foreach ($recentQueues as $queue): ?>

                                <tr>

                                    <td>
                                        <strong class="queue-code">
                                            <?= htmlspecialchars($queue['queue_code']) ?>
                                        </strong>
                                    </td>

                                    <td>
                                        <?= htmlspecialchars($queue['participant_name']) ?>
                                    </td>

                                    <td>
                                        <?= htmlspecialchars($queue['service_name']) ?>
                                    </td>

                                    <td>

                                        <?php
                                        $statusLabels = [
                                            'waiting' => 'Menunggu',
                                            'called' => 'Dipanggil',
                                            'in_progress' => 'Dilayani',
                                            'completed' => 'Selesai',
                                            'cancelled' => 'Dibatalkan'
                                        ];

                                        $statusClass = [
                                            'waiting' => 'badge-waiting',
                                            'called' => 'badge-called',
                                            'in_progress' => 'badge-progress',
                                            'completed' => 'badge-completed',
                                            'cancelled' => 'badge-cancelled'
                                        ];

                                        $status = $queue['status'];
                                        ?>

                                        <span class="admin-status <?= $statusClass[$status] ?? '' ?>">
                                            <?= $statusLabels[$status] ?? htmlspecialchars($status) ?>
                                        </span>

                                    </td>

                                </tr>

                            <?php endforeach; ?>

                        <?php endif; ?>

                        </tbody>

                    </table>

                </div>

            </div>

        </section>

        <!-- FOOTER -->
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

<?php require_once __DIR__ . '/../includes/footer.php'; ?>
