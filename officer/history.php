<?php
require_once __DIR__ . '/../includes/auth.php';
requireRole(['officer']);
require_once __DIR__ . '/../config/database.php';

date_default_timezone_set('Asia/Jakarta');

$officerId = (int)($_SESSION['user_id'] ?? 0);
if ($officerId <= 0) {
    header('Location: ../login.php');
    exit;
}
$defaultFrom = date('Y-m-d', strtotime('-29 days'));
$defaultTo = date('Y-m-d');

function officerHistoryEscape($value): string
{
    return htmlspecialchars((string)$value, ENT_QUOTES, 'UTF-8');
}

function officerHistoryValidDate(string $value, string $fallback): string
{
    $date = DateTimeImmutable::createFromFormat('!Y-m-d', $value);
    $errors = DateTimeImmutable::getLastErrors();
    if (!$date || ($errors && ($errors['warning_count'] > 0 || $errors['error_count'] > 0)) || $date->format('Y-m-d') !== $value) {
        return $fallback;
    }
    return $value;
}

function officerHistoryStatus(string $status): string
{
    $labels = [
        'waiting' => 'Menunggu',
        'called' => 'Dipanggil',
        'in_progress' => 'Sedang Dilayani',
        'completed' => 'Selesai',
        'cancelled' => 'Dibatalkan'
    ];
    return $labels[$status] ?? 'Tidak diketahui';
}

$dateFromInput = isset($_GET['date_from']) && is_string($_GET['date_from']) ? $_GET['date_from'] : $defaultFrom;
$dateToInput = isset($_GET['date_to']) && is_string($_GET['date_to']) ? $_GET['date_to'] : $defaultTo;
$dateFrom = officerHistoryValidDate($dateFromInput, $defaultFrom);
$dateTo = officerHistoryValidDate($dateToInput, $defaultTo);
if ($dateFrom > $dateTo) {
    [$dateFrom, $dateTo] = [$dateTo, $dateFrom];
}

$serviceFilter = filter_var($_GET['service'] ?? 0, FILTER_VALIDATE_INT);
$serviceFilter = $serviceFilter !== false && $serviceFilter > 0 ? $serviceFilter : 0;
$allowedStatuses = ['called', 'in_progress', 'completed', 'cancelled'];
$statusFilter = isset($_GET['status']) && is_string($_GET['status']) ? $_GET['status'] : '';
if (!in_array($statusFilter, $allowedStatuses, true)) {
    $statusFilter = '';
}

$page = filter_var($_GET['page'] ?? 1, FILTER_VALIDATE_INT);
$page = $page !== false && $page > 0 ? $page : 1;
$pageSize = 20;
$serviceList = $pdo->query('SELECT id, name FROM services ORDER BY name ASC')->fetchAll(PDO::FETCH_ASSOC);

$where = [
    'l.changed_by = ?',
    'l.created_at >= ?',
    'l.created_at < DATE_ADD(?, INTERVAL 1 DAY)'
];
$params = [$officerId, $dateFrom, $dateTo];
if ($serviceFilter > 0) {
    $where[] = 'q.service_id = ?';
    $params[] = $serviceFilter;
}
if ($statusFilter !== '') {
    $where[] = 'l.new_status = ?';
    $params[] = $statusFilter;
}
$whereSql = implode(' AND ', $where);

$summaryStmt = $pdo->prepare("
    SELECT
        COUNT(*) AS total_activity,
        COALESCE(SUM(l.new_status = 'completed'), 0) AS completed_activity,
        COUNT(DISTINCT l.queue_id) AS unique_queues
    FROM queue_logs l
    LEFT JOIN queues q ON q.id = l.queue_id
    WHERE $whereSql
");
$summaryStmt->execute($params);
$summary = $summaryStmt->fetch(PDO::FETCH_ASSOC) ?: [];

$countStmt = $pdo->prepare("
    SELECT COUNT(*)
    FROM queue_logs l
    LEFT JOIN queues q ON q.id = l.queue_id
    WHERE $whereSql
");
$countStmt->execute($params);
$totalRows = (int)$countStmt->fetchColumn();
$totalPages = max(1, (int)ceil($totalRows / $pageSize));
$page = min($page, $totalPages);
$offset = ($page - 1) * $pageSize;

$historyStmt = $pdo->prepare("
    SELECT
        l.id,
        l.queue_id,
        l.old_status,
        l.new_status,
        l.note,
        l.created_at,
        q.queue_code,
        q.queue_number,
        s.name AS service_name,
        participant.full_name AS participant_name
    FROM queue_logs l
    LEFT JOIN queues q ON q.id = l.queue_id
    LEFT JOIN services s ON s.id = q.service_id
    LEFT JOIN users participant ON participant.id = q.user_id
    WHERE $whereSql
    ORDER BY l.created_at DESC, l.id DESC
    LIMIT $pageSize OFFSET $offset
");
foreach ($params as $index => $value) {
    $historyStmt->bindValue($index + 1, $value, is_int($value) ? PDO::PARAM_INT : PDO::PARAM_STR);
}
$historyStmt->execute();
$historyRows = $historyStmt->fetchAll(PDO::FETCH_ASSOC);

$paginationQuery = [
    'date_from' => $dateFrom,
    'date_to' => $dateTo,
    'service' => $serviceFilter,
    'status' => $statusFilter
];
require_once __DIR__ . '/../includes/header.php';
?>

<style>
.officer-history-page { min-height: calc(100vh - 80px); padding: 32px 0 48px; background: #F3F7FC; }
.officer-history-container { max-width: 1450px; margin: 0 auto; padding: 0 24px; }
.officer-history-heading { display:flex; justify-content:space-between; align-items:center; gap:18px; flex-wrap:wrap; margin-bottom:24px; }
.officer-history-heading h1 { margin:0 0 5px; color:#153E70; font-size:27px; font-weight:800; }
.officer-history-heading p { margin:0; color:#71839A; font-size:13px; }
.officer-history-heading-actions { display:flex; gap:9px; }
.officer-history-link { display:inline-flex; align-items:center; gap:8px; padding:10px 14px; border:1px solid #DFE8F2; border-radius:11px; background:#fff; color:#176EBB; text-decoration:none; font-size:12px; font-weight:700; }
.officer-history-stats { display:grid; grid-template-columns:repeat(3,minmax(0,1fr)); gap:14px; margin-bottom:20px; }
.officer-history-stat,.officer-history-panel { border:1px solid #E4ECF5; border-radius:17px; background:#fff; box-shadow:0 5px 18px rgba(31,65,105,.035); }
.officer-history-stat { padding:18px 20px; }
.officer-history-stat small { display:block; margin-bottom:5px; color:#7B8BA0; font-size:11px; }
.officer-history-stat strong { color:#1C3554; font-size:25px; font-weight:800; }
.officer-history-filter { display:grid; grid-template-columns:repeat(4,minmax(0,1fr)) auto auto; gap:10px; padding:18px 20px; border-bottom:1px solid #EDF2F7; }
.officer-history-filter label { display:block; margin-bottom:5px; color:#6F8198; font-size:10px; font-weight:700; }
.officer-history-filter input,.officer-history-filter select { width:100%; min-height:40px; padding:8px 10px; border:1px solid #DFE8F2; border-radius:9px; color:#33465E; background:#fff; font-size:12px; }
.officer-history-filter button,.officer-history-reset { align-self:end; display:inline-flex; align-items:center; justify-content:center; gap:6px; min-height:40px; padding:0 13px; border:0; border-radius:9px; background:#1976CC; color:#fff; text-decoration:none; font-size:12px; font-weight:700; }
.officer-history-reset { border:1px solid #DFE8F2; background:#fff; color:#71839A; }
.officer-history-table-wrap { overflow-x:auto; }
.officer-history-table { width:100%; border-collapse:collapse; min-width:880px; }
.officer-history-table th { padding:13px 15px; border-bottom:1px solid #EDF2F7; color:#8A9AAF; background:#F9FBFE; text-align:left; font-size:9px; letter-spacing:.4px; text-transform:uppercase; }
.officer-history-table td { padding:14px 15px; border-bottom:1px solid #F0F4F8; color:#405670; font-size:11px; vertical-align:top; }
.officer-history-table tr:last-child td { border-bottom:0; }
.officer-history-code { display:block; color:#176EBB; font-size:12px; font-weight:800; }
.officer-history-secondary { display:block; margin-top:4px; color:#91A0B3; font-size:10px; }
.officer-history-transition { display:inline-flex; align-items:center; gap:7px; padding:6px 9px; border-radius:20px; background:#F3F8FD; color:#45617F; font-weight:700; white-space:nowrap; }
.officer-history-note { max-width:360px; color:#71839A; line-height:1.6; }
.officer-history-empty { padding:44px 20px; color:#8392A6; text-align:center; font-size:12px; }
.officer-history-footer { display:flex; justify-content:space-between; align-items:center; gap:12px; padding:14px 20px; border-top:1px solid #EDF2F7; color:#8A9AAF; font-size:11px; }
.officer-history-pagination { display:flex; gap:6px; }
.officer-history-pagination a,.officer-history-pagination span { padding:6px 10px; border:1px solid #DFE8F2; border-radius:8px; color:#52708F; text-decoration:none; }
.officer-history-pagination .current { border-color:#1976CC; background:#1976CC; color:#fff; }
@media(max-width:900px) { .officer-history-filter { grid-template-columns:repeat(2,minmax(0,1fr)); } .officer-history-filter button,.officer-history-reset { align-self:stretch; } }
@media(max-width:600px) { .officer-history-container { padding:0 14px; } .officer-history-page { padding-top:22px; } .officer-history-stats { gap:8px; } .officer-history-stat { padding:14px 10px; } .officer-history-stat small { font-size:9px; } .officer-history-stat strong { font-size:20px; } .officer-history-heading h1 { font-size:22px; } .officer-history-filter { padding:14px; } .officer-history-footer { flex-direction:column; align-items:flex-start; } }
</style>

<main class="officer-history-page">
    <div class="officer-history-container">
        <header class="officer-history-heading">
            <div>
                <h1>Riwayat Pelayanan</h1>
                <p>Aktivitas antrean yang dilakukan oleh akun petugas ini.</p>
            </div>
            <div class="officer-history-heading-actions">
                <a class="officer-history-link" href="dashboard.php"><i class="bi bi-arrow-left"></i> Dashboard Petugas</a>
                <a class="officer-history-link" href="../logout.php"><i class="bi bi-box-arrow-right"></i> Logout</a>
            </div>
        </header>

        <section class="officer-history-stats" aria-label="Ringkasan riwayat">
            <article class="officer-history-stat"><small>Total aktivitas pada filter</small><strong><?= (int)($summary['total_activity'] ?? 0) ?></strong></article>
            <article class="officer-history-stat"><small>Pelayanan diselesaikan</small><strong><?= (int)($summary['completed_activity'] ?? 0) ?></strong></article>
            <article class="officer-history-stat"><small>Antrean yang ditangani</small><strong><?= (int)($summary['unique_queues'] ?? 0) ?></strong></article>
        </section>

        <section class="officer-history-panel">
            <form method="GET" class="officer-history-filter">
                <div><label for="historyDateFrom">Dari tanggal</label><input id="historyDateFrom" type="date" name="date_from" value="<?= officerHistoryEscape($dateFrom) ?>"></div>
                <div><label for="historyDateTo">Sampai tanggal</label><input id="historyDateTo" type="date" name="date_to" value="<?= officerHistoryEscape($dateTo) ?>"></div>
                <div><label for="historyService">Layanan</label><select id="historyService" name="service"><option value="0">Semua layanan</option><?php foreach ($serviceList as $service): ?><option value="<?= (int)$service['id'] ?>" <?= $serviceFilter === (int)$service['id'] ? 'selected' : '' ?>><?= officerHistoryEscape($service['name']) ?></option><?php endforeach; ?></select></div>
                <div><label for="historyStatus">Status perubahan</label><select id="historyStatus" name="status"><option value="">Semua status</option><?php foreach ($allowedStatuses as $status): ?><option value="<?= officerHistoryEscape($status) ?>" <?= $statusFilter === $status ? 'selected' : '' ?>><?= officerHistoryEscape(officerHistoryStatus($status)) ?></option><?php endforeach; ?></select></div>
                <button type="submit"><i class="bi bi-funnel"></i> Terapkan</button>
                <a class="officer-history-reset" href="history.php"><i class="bi bi-arrow-counterclockwise"></i> Reset</a>
            </form>

            <div class="officer-history-table-wrap">
                <table class="officer-history-table">
                    <thead><tr><th>Waktu</th><th>Antrean / Peserta</th><th>Layanan</th><th>Perubahan Status</th><th>Catatan</th></tr></thead>
                    <tbody>
                    <?php if (!$historyRows): ?>
                        <tr><td colspan="5"><div class="officer-history-empty">Belum ada aktivitas pada rentang dan filter yang dipilih.</div></td></tr>
                    <?php else: ?>
                        <?php foreach ($historyRows as $row): ?>
                            <tr>
                                <td><?= officerHistoryEscape(date('d M Y', strtotime($row['created_at']))) ?><span class="officer-history-secondary"><?= officerHistoryEscape(date('H:i:s', strtotime($row['created_at']))) ?> WIB</span></td>
                                <td><span class="officer-history-code"><?= officerHistoryEscape($row['queue_code'] ?: ('Antrean #' . $row['queue_id'])) ?></span><span class="officer-history-secondary"><?= officerHistoryEscape($row['participant_name'] ?: 'Peserta tidak tersedia') ?></span></td>
                                <td><?= officerHistoryEscape($row['service_name'] ?: 'Layanan tidak tersedia') ?></td>
                                <td><span class="officer-history-transition"><?= officerHistoryEscape(officerHistoryStatus((string)$row['old_status'])) ?> <i class="bi bi-arrow-right"></i> <?= officerHistoryEscape(officerHistoryStatus((string)$row['new_status'])) ?></span></td>
                                <td><div class="officer-history-note"><?= officerHistoryEscape($row['note'] ?: 'Tidak ada catatan tambahan.') ?></div></td>
                            </tr>
                        <?php endforeach; ?>
                    <?php endif; ?>
                    </tbody>
                </table>
            </div>

            <footer class="officer-history-footer">
                <span>Menampilkan <?= count($historyRows) ?> dari <?= $totalRows ?> aktivitas · Maksimal 20 per halaman</span>
                <?php if ($totalPages > 1): ?>
                    <nav class="officer-history-pagination" aria-label="Halaman riwayat">
                        <?php if ($page > 1): ?><a href="?<?= officerHistoryEscape(http_build_query($paginationQuery + ['page' => $page - 1])) ?>" aria-label="Halaman sebelumnya"><i class="bi bi-chevron-left"></i></a><?php endif; ?>
                        <span class="current"><?= $page ?> / <?= $totalPages ?></span>
                        <?php if ($page < $totalPages): ?><a href="?<?= officerHistoryEscape(http_build_query($paginationQuery + ['page' => $page + 1])) ?>" aria-label="Halaman berikutnya"><i class="bi bi-chevron-right"></i></a><?php endif; ?>
                    </nav>
                <?php endif; ?>
            </footer>
        </section>
    </div>
</main>

<?php require_once __DIR__ . '/../includes/footer.php'; ?>
