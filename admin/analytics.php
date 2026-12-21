<?php
require_once __DIR__ . '/../includes/auth.php';
requireRole(['admin']);
require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../includes/request.php';

// Periode laporan yang diizinkan: 7, 30, atau 90 hari.
$allowedPeriods = [7, 30, 90];
$period = jknQueryInt('period', 7, 1);
if (!in_array($period, $allowedPeriods, true)) {
    $period = 7;
}

$endDate = date('Y-m-d');
$startDate = date('Y-m-d', strtotime('-' . ($period - 1) . ' days'));

// Statistik utama selama periode terpilih.
$stmt = $pdo->prepare("
    SELECT
        COUNT(*) AS total,
        COALESCE(SUM(status = 'waiting'), 0) AS waiting,
        COALESCE(SUM(status = 'called'), 0) AS called,
        COALESCE(SUM(status = 'in_progress'), 0) AS in_progress,
        COALESCE(SUM(status = 'completed'), 0) AS completed,
        COALESCE(SUM(status = 'cancelled'), 0) AS cancelled
    FROM queues
    WHERE queue_date BETWEEN ? AND ?");
$stmt->execute([$startDate, $endDate]);
$summary = $stmt->fetch();

$totalQueues = (int)($summary['total'] ?? 0);
$waitingCount = (int)($summary['waiting'] ?? 0);
$calledCount = (int)($summary['called'] ?? 0);
$inProgressCount = (int)($summary['in_progress'] ?? 0);
$completedCount = (int)($summary['completed'] ?? 0);
$cancelledCount = (int)($summary['cancelled'] ?? 0);
$completionRate = $totalQueues > 0
    ? round(($completedCount / $totalQueues) * 100, 1)
    : 0;

function analyticsFormatMinutes($minutes): string
{
    if ($minutes === null) {
        return '—';
    }

    $minutes = (float)$minutes;
    if ($minutes < 1) {
        return '< 1 menit';
    }

    return number_format($minutes, 1, ',', '.') . ' menit';
}

// Jumlah antrean per hari.
$stmt = $pdo->prepare("
    SELECT queue_date, COUNT(*) AS total
    FROM queues
    WHERE queue_date BETWEEN ? AND ?
    GROUP BY queue_date
    ORDER BY queue_date ASC");
$stmt->execute([$startDate, $endDate]);
$dailyRows = $stmt->fetchAll();
$dailyMap = [];
foreach ($dailyRows as $row) {
    $dailyMap[$row['queue_date']] = (int)$row['total'];
}

$dailyLabels = [];
$dailyValues = [];
$start = new DateTimeImmutable($startDate);
$endExclusive = (new DateTimeImmutable($endDate))->modify('+1 day');
$days = new DatePeriod($start, new DateInterval('P1D'), $endExclusive);
foreach ($days as $day) {
    $key = $day->format('Y-m-d');
    $dailyLabels[] = $day->format('d M');
    $dailyValues[] = $dailyMap[$key] ?? 0;
}

// Distribusi antrean per layanan pada periode terpilih.
$stmt = $pdo->prepare("
    SELECT s.id, s.name, s.prefix, COUNT(q.id) AS total,
           COALESCE(SUM(q.status = 'completed'), 0) AS completed,
           COALESCE(SUM(q.status = 'waiting'), 0) AS waiting,
           COALESCE(SUM(q.status = 'called'), 0) AS called,
           COALESCE(SUM(q.status = 'in_progress'), 0) AS in_progress,
           COALESCE(SUM(q.status = 'cancelled'), 0) AS cancelled,
           COALESCE(ROUND(
               100 * SUM(q.status = 'completed') / NULLIF(COUNT(q.id), 0),
               1
           ), 0) AS completion_rate,
           AVG(CASE
               WHEN q.called_at IS NOT NULL
                AND q.created_at IS NOT NULL
                AND q.called_at >= q.created_at
               THEN TIMESTAMPDIFF(SECOND, q.created_at, q.called_at) / 60
           END) AS avg_wait_minutes,
           AVG(CASE
               WHEN q.status = 'completed'
                AND q.started_at IS NOT NULL
                AND q.completed_at IS NOT NULL
                AND q.completed_at >= q.started_at
                AND TIMESTAMPDIFF(SECOND, q.started_at, q.completed_at) <= 14400
               THEN TIMESTAMPDIFF(SECOND, q.started_at, q.completed_at) / 60
           END) AS avg_service_minutes
    FROM services s
    LEFT JOIN queues q
        ON q.service_id = s.id
        AND q.queue_date BETWEEN ? AND ?
    GROUP BY s.id, s.name, s.prefix
    ORDER BY total DESC, s.name ASC");
$stmt->execute([$startDate, $endDate]);
$serviceRows = $stmt->fetchAll();

// Ringkasan berdasarkan status.
$statusLabels = ['Menunggu', 'Dipanggil', 'Sedang Dilayani', 'Selesai', 'Dibatalkan'];
$statusValues = [$waitingCount, $calledCount, $inProgressCount, $completedCount, $cancelledCount];

require_once __DIR__ . '/../includes/header.php';
?>

<style>
.analytics-overview .analytics-chart-grid { grid-template-columns: minmax(0, 1.6fr) minmax(260px, 1fr); }
.analytics-overview .analytics-panel-heading h3 { font-size: 18px; }
.analytics-overview .analytics-panel-heading p { font-size: 13px; color: #526781; }
.analytics-overview .analytics-native-chart { padding: 12px 8px; background: #f5f9ff; border: 1px solid #dce8f5; border-radius: 14px; }
.analytics-overview .analytics-native-chart svg { display: block; width: 100%; height: auto; }
.analytics-overview .analytics-chart-note { color: #526781; font-size: 12px; margin: 8px 8px 0; }
.analytics-overview .analytics-bar-list { display: grid; gap: 16px; padding: 16px; background: #f5f9ff; border: 1px solid #dce8f5; border-radius: 14px; }
.analytics-overview .analytics-bar-item > div:first-child { display: flex; justify-content: space-between; gap: 12px; color: #334e6b; font-size: 13px; }
.analytics-overview .analytics-bar-track { height: 9px; margin-top: 7px; background: #dce9f7; border-radius: 20px; overflow: hidden; }
.analytics-overview .analytics-bar-track span { display: block; height: 100%; background: #1677df; border-radius: inherit; }
.analytics-overview .analytics-donut { display: block; width: 190px; height: 190px; margin: 0 auto 16px; }
.analytics-overview .analytics-donut-number { font-size: 30px; font-weight: 800; fill: #234467; }
.analytics-overview .analytics-donut-caption { font-size: 12px; fill: #526781; }
.analytics-overview .analytics-legend { display: grid; gap: 9px; }
.analytics-overview .analytics-legend-row { display: flex; align-items: center; gap: 8px; color: #334e6b; font-size: 13px; }
.analytics-overview .analytics-legend-dot { width: 10px; height: 10px; border-radius: 50%; flex: 0 0 10px; }
.analytics-overview .analytics-legend-row strong { margin-left: auto; }
.analytics-overview .analytics-status-plot { display: grid; gap: 14px; padding: 18px; background: #f5f9ff; border: 1px solid #dce8f5; border-radius: 14px; }
.analytics-overview .analytics-status-track { height: 17px; margin-top: 6px; border-radius: 4px; background: repeating-linear-gradient(to right, #e1ebf6 0, #e1ebf6 1px, transparent 1px, transparent 25%); border-bottom: 1px solid #d5e3f1; overflow: hidden; }
.analytics-overview .analytics-status-track span { display: block; height: 100%; background: #1677df; border-radius: 4px; }
.analytics-overview .analytics-bottom-grid { grid-template-columns: 1fr; }
@media (max-width: 1100px) { .analytics-overview .analytics-chart-grid { grid-template-columns: 1fr; } }
</style>

<div class="admin-layout">

    <!-- SIDEBAR -->
    <aside class="admin-sidebar">
        <div class="admin-brand">
            <div class="admin-brand-icon"><i class="bi bi-heart-pulse-fill"></i></div>
            <div><strong>JKNFlow</strong><small>Admin Panel</small></div>
        </div>

        <div class="admin-sidebar-label">MENU UTAMA</div>
        <nav class="admin-nav">
            <a href="dashboard.php" class="admin-nav-item">
                <i class="bi bi-grid-1x2-fill"></i><span>Dashboard</span>
            </a>
            <a href="users.php" class="admin-nav-item">
                <i class="bi bi-people-fill"></i><span>Manajemen Pengguna</span>
            </a>
            <a href="services.php" class="admin-nav-item">
                <i class="bi bi-building"></i><span>Manajemen Layanan</span>
            </a>
            <a href="queues.php" class="admin-nav-item">
                <i class="bi bi-ticket-perforated"></i><span>Monitoring Antrean</span>
            </a>
            <a href="analytics.php" class="admin-nav-item active">
                <i class="bi bi-bar-chart-line-fill"></i><span>Analytics</span>
            </a>
            <a href="reports.php" class="admin-nav-item">
                <i class="bi bi-file-earmark-spreadsheet"></i><span>Laporan Antrean</span>
            </a>
        </nav>

        <div class="admin-sidebar-label">SISTEM</div>
        <nav class="admin-nav">
            <a href="display.php" class="admin-nav-item">
                <i class="bi bi-display"></i><span>Display Antrean</span>
            </a>
            <a href="audit.php" class="admin-nav-item">
                <i class="bi bi-clock-history"></i><span>Audit Trail</span>
            </a>
        </nav>

        <div class="admin-sidebar-bottom">
            <div class="admin-sidebar-profile">
                <div class="admin-avatar"><i class="bi bi-person-fill"></i></div>
                <div class="admin-profile-text">
                    <strong><?= htmlspecialchars($_SESSION['full_name']) ?></strong>
                    <small>Administrator</small>
                </div>
            </div>
            <a href="../logout.php" class="admin-logout">
                <i class="bi bi-box-arrow-right"></i> Logout
            </a>
        </div>
    </aside>

    <!-- MAIN CONTENT -->
    <main class="admin-main analytics-overview">

        <header class="admin-topbar">
            <div>
                <span class="admin-topbar-label">SERVICE INSIGHTS</span>
                <h1>Analytics</h1>
            </div>
            <div class="admin-topbar-right">
                <div class="admin-date">
                    <i class="bi bi-calendar3"></i>
                    <?= date('d M Y') ?>
                </div>
                <div class="admin-topbar-user">
                    <div class="admin-avatar admin-avatar-top"><i class="bi bi-person-fill"></i></div>
                    <div>
                        <strong><?= htmlspecialchars($_SESSION['full_name']) ?></strong>
                        <small>Administrator</small>
                    </div>
                </div>
            </div>
        </header>

        <!-- INTRO BANNER -->
        <section class="analytics-intro">
            <div class="analytics-intro-content">
                <span class="analytics-intro-badge"><i class="bi bi-stars"></i> DATA OVERVIEW</span>
                <h2>Insight pelayanan JKNFlow</h2>
                <p>Amati tren antrean, distribusi layanan, dan status pelayanan berdasarkan transaksi yang tercatat.</p>
                <a href="reports.php" class="analytics-report-link"><i class="bi bi-file-earmark-arrow-down"></i> Buka Laporan &amp; Ekspor</a>
            </div>
            <div class="analytics-intro-visual" aria-hidden="true">
                <div class="analytics-visual-orbit analytics-orbit-one"></div>
                <div class="analytics-visual-orbit analytics-orbit-two"></div>
                <div class="analytics-visual-chart-card">
                    <div class="analytics-visual-card-top"><span></span><span></span><span></span><b>ACTIVITY</b></div>
                    <div class="analytics-visual-bars"><i></i><i></i><i></i><i></i><i></i><i></i><i></i></div>
                    <div class="analytics-visual-card-line"></div>
                </div>
                <i class="bi bi-stars analytics-visual-spark"></i>
            </div>
        </section>

        <!-- PERIOD FILTER -->
        <section class="analytics-filter-row">
            <div>
                <span class="analytics-section-kicker">REPORT PERIOD</span>
                <h2>Ringkasan periode</h2>
                <p><?= date('d M Y', strtotime($startDate)) ?> – <?= date('d M Y', strtotime($endDate)) ?></p>
            </div>
            <form method="GET" class="analytics-period-form">
                <label for="period"><i class="bi bi-calendar-range"></i> Periode</label>
                <select name="period" id="period" onchange="this.form.submit()">
                    <option value="7" <?= $period === 7 ? 'selected' : '' ?>>7 hari terakhir</option>
                    <option value="30" <?= $period === 30 ? 'selected' : '' ?>>30 hari terakhir</option>
                    <option value="90" <?= $period === 90 ? 'selected' : '' ?>>90 hari terakhir</option>
                </select>
            </form>
        </section>

        <!-- KPI CARDS -->
        <section class="analytics-stat-grid" data-live-region="analytics-stats">
            <div class="analytics-stat-card analytics-stat-blue">
                <div class="analytics-stat-icon"><i class="bi bi-ticket-perforated"></i></div>
                <div><small>Total Antrean</small><h3><?= $totalQueues ?></h3><span>Selama periode terpilih</span></div>
            </div>
            <div class="analytics-stat-card analytics-stat-green">
                <div class="analytics-stat-icon"><i class="bi bi-check-circle"></i></div>
                <div><small>Antrean Selesai</small><h3><?= $completedCount ?></h3><span>Transaksi selesai</span></div>
            </div>
            <div class="analytics-stat-card analytics-stat-orange">
                <div class="analytics-stat-icon"><i class="bi bi-hourglass-split"></i></div>
                    <div><small>Belum Selesai</small><h3><?= $waitingCount + $calledCount + $inProgressCount ?></h3><span>Menunggu, dipanggil, atau diproses</span></div>
            </div>
            <div class="analytics-stat-card analytics-stat-purple">
                <div class="analytics-stat-icon"><i class="bi bi-graph-up-arrow"></i></div>
                    <div><small>Tingkat Penyelesaian</small><h3><?= number_format($completionRate, 1, ',', '.') ?>%</h3><span>Antrean selesai / total antrean</span></div>
            </div>
            <div class="analytics-stat-card analytics-stat-purple">
                <div class="analytics-stat-icon"><i class="bi bi-x-circle"></i></div>
                <div><small>Antrean Dibatalkan</small><h3><?= $cancelledCount ?></h3><span>Selama periode terpilih</span></div>
            </div>
        </section>

        <!-- CHARTS -->
        <section class="analytics-chart-grid" data-live-region="analytics-charts">

            <div class="analytics-panel analytics-trend-panel">
                <div class="analytics-panel-heading">
                    <div><h3>Tren Antrean</h3><p>Jumlah pendaftaran antrean per hari</p></div>
                    <div class="analytics-panel-icon"><i class="bi bi-activity"></i></div>
                </div>
                <?php
                $chartMax = max(4, max($dailyValues ?: [0]));
                $chartMax = (int)(ceil($chartMax / 4) * 4);
                $points = [];
                $lastDay = max(1, count($dailyValues) - 1);
                foreach ($dailyValues as $i => $value) {
                    $points[] = sprintf('%.2f,%.2f', 42 + 528 * $i / $lastDay, 190 - 160 * $value / $chartMax);
                }
                ?>
                <div class="analytics-native-chart">
                    <svg viewBox="0 0 600 225" role="img" aria-label="Tren jumlah antrean per hari">
                        <?php for ($tick = 0; $tick <= 4; $tick++): $tickY = 190 - $tick * 40; ?>
                            <line x1="42" y1="<?= $tickY ?>" x2="570" y2="<?= $tickY ?>" stroke="#dce7f3" />
                            <text x="32" y="<?= $tickY + 4 ?>" text-anchor="end" fill="#526781" font-size="12"><?= (int)($chartMax * $tick / 4) ?></text>
                        <?php endfor; ?>
                        <polyline points="<?= implode(' ', $points) ?>" fill="none" stroke="#1677df" stroke-width="3" stroke-linecap="round" stroke-linejoin="round" />
                        <?php foreach ($dailyValues as $i => $value): ?>
                            <circle cx="<?= round(42 + 528 * $i / $lastDay, 2) ?>" cy="<?= round(190 - 160 * $value / $chartMax, 2) ?>" r="3" fill="#1677df" />
                        <?php endforeach; ?>
                        <?php foreach ($dailyLabels as $i => $label): ?>
                            <?php if ($i % max(1, (int)ceil(count($dailyLabels) / 7)) === 0 || $i === count($dailyLabels) - 1): ?>
                                <text x="<?= round(42 + 528 * $i / $lastDay, 2) ?>" y="213" text-anchor="middle" fill="#526781" font-size="11"><?= htmlspecialchars($label) ?></text>
                            <?php endif; ?>
                        <?php endforeach; ?>
                    </svg>
                    <?php if ($totalQueues === 0): ?><p class="analytics-chart-note">Belum ada antrean pada periode ini. Grafik menunjukkan nilai 0.</p><?php endif; ?>
                </div>
            </div>

            <div class="analytics-panel analytics-service-panel">
                <div class="analytics-panel-heading">
                    <div><h3>Distribusi Layanan</h3><p>Perbandingan antrean antar layanan</p></div>
                    <div class="analytics-panel-icon"><i class="bi bi-pie-chart"></i></div>
                </div>
                <?php $chartColors = ['#1677df', '#16a085', '#8b65d6', '#e89a28', '#53b8d9', '#e06b83']; $offset = 0.0; ?>
                <svg class="analytics-donut" viewBox="0 0 120 120" role="img" aria-label="Distribusi layanan, total <?= $totalQueues ?> antrean">
                    <circle cx="60" cy="60" r="46" fill="none" stroke="#dce9f7" stroke-width="15" />
                    <?php foreach ($serviceRows as $i => $service): ?>
                        <?php $fraction = $totalQueues > 0 ? (int)$service['total'] / $totalQueues : 0; ?>
                        <?php if ($fraction > 0): ?>
                            <circle cx="60" cy="60" r="46" fill="none" stroke="<?= $chartColors[$i % count($chartColors)] ?>" stroke-width="15" pathLength="100" stroke-dasharray="<?= round($fraction * 100, 5) ?> <?= round(100 - $fraction * 100, 5) ?>" stroke-dashoffset="<?= -round($offset, 5) ?>" transform="rotate(-90 60 60)" />
                        <?php endif; ?>
                        <?php $offset += $fraction * 100; ?>
                    <?php endforeach; ?>
                    <text x="60" y="60" text-anchor="middle" class="analytics-donut-number"><?= $totalQueues ?></text>
                    <text x="60" y="75" text-anchor="middle" class="analytics-donut-caption">Antrean</text>
                </svg>
                <div class="analytics-legend">
                    <?php foreach ($serviceRows as $i => $service): ?>
                        <div class="analytics-legend-row">
                            <span class="analytics-legend-dot" style="background: <?= $chartColors[$i % count($chartColors)] ?>"></span>
                            <span><?= htmlspecialchars($service['name']) ?></span><strong><?= (int)$service['total'] ?></strong>
                        </div>
                    <?php endforeach; ?>
                    <?php if (!$serviceRows): ?><p class="analytics-chart-note">Belum ada layanan terdaftar.</p><?php endif; ?>
                </div>
            </div>

        </section>

        <!-- STATUS CHART -->
        <section class="analytics-bottom-grid" data-live-region="analytics-status">

            <div class="analytics-panel">
                <div class="analytics-panel-heading">
                    <div><h3>Status Antrean</h3><p>Komposisi status selama periode terpilih</p></div>
                    <div class="analytics-panel-icon"><i class="bi bi-list-check"></i></div>
                </div>
                <div class="analytics-status-plot" role="img" aria-label="Grafik jumlah antrean berdasarkan status">
                    <?php foreach ($statusLabels as $i => $label): ?>
                        <div class="analytics-bar-item">
                            <div><span><?= htmlspecialchars($label) ?></span><strong><?= (int)$statusValues[$i] ?></strong></div>
                            <div class="analytics-status-track"><span style="width: <?= $totalQueues > 0 ? round(100 * $statusValues[$i] / $totalQueues, 2) : 0 ?>%"></span></div>
                        </div>
                    <?php endforeach; ?>
                </div>
            </div>

        </section>

        <section class="analytics-performance-section" data-live-region="analytics-performance">
            <div class="analytics-panel analytics-service-table-panel">
                <div class="analytics-panel-heading">
                    <div><h3>Performa per Layanan</h3><p>Rata-rata tunggu: daftar hingga dipanggil. Durasi: mulai hingga selesai; catatan lebih dari 4 jam dikecualikan. Tingkat selesai memakai seluruh pendaftaran sebagai pembagi.</p></div>
                    <div class="analytics-panel-icon"><i class="bi bi-building-check"></i></div>
                </div>
                <div class="admin-table-wrapper">
                    <table class="admin-table analytics-table">
                        <thead><tr><th>Layanan</th><th>Total</th><th>Menunggu</th><th>Dipanggil</th><th>Diproses</th><th>Selesai</th><th>Dibatalkan</th><th>Tingkat selesai</th><th>Rata-rata tunggu</th><th>Rata-rata pelayanan</th></tr></thead>
                        <tbody>
                        <?php if (empty($serviceRows)): ?>
                            <tr><td colspan="10"><div class="admin-empty"><i class="bi bi-inbox"></i><span>Belum ada data layanan pada periode ini.</span></div></td></tr>
                        <?php else: ?>
                            <?php foreach ($serviceRows as $service): ?>
                                <tr>
                                    <td><div class="analytics-service-name"><span><?= htmlspecialchars($service['prefix']) ?></span><strong><?= htmlspecialchars($service['name']) ?></strong></div></td>
                                    <td><strong><?= (int)$service['total'] ?></strong></td>
                                    <td><span class="analytics-number-waiting"><?= (int)$service['waiting'] ?></span></td>
                                    <td><?= (int)$service['called'] ?></td>
                                    <td><?= (int)$service['in_progress'] ?></td>
                                    <td><span class="analytics-number-success"><?= (int)$service['completed'] ?></span></td>
                                    <td><span><?= (int)$service['cancelled'] ?></span></td>
                                    <td><?= number_format((float)$service['completion_rate'], 1, ',', '.') ?>%</td>
                                    <td><?= analyticsFormatMinutes($service['avg_wait_minutes']) ?></td>
                                    <td><?= analyticsFormatMinutes($service['avg_service_minutes']) ?></td>
                                </tr>
                            <?php endforeach; ?>
                        <?php endif; ?>
                        </tbody>
                    </table>
                </div>
            </div>

        </section>

        <footer class="admin-page-footer">
            <span><i class="bi bi-shield-check"></i> JKNFlow Independent Simulation</span>
            <span>&copy; <?= date('Y') ?> JKNFlow</span>
        </footer>

    </main>
</div>

<?php require_once __DIR__ . '/../includes/footer.php'; ?>
