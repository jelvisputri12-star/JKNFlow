<?php
require_once __DIR__ . '/../includes/auth.php';
requireRole(['officer']);
require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../includes/request.php';

if (jknPostHasInvalidShape()) {
    http_response_code(400);
    exit('Format data permintaan tidak valid. Silakan muat ulang halaman.');
}

date_default_timezone_set('Asia/Jakarta');

$officerId = (int)($_SESSION['user_id'] ?? 0);
$officerName = $_SESSION['full_name'] ?? 'Petugas';

if ($officerId <= 0) {
    header('Location: ../login.php');
    exit;
}

if (empty($_SESSION['officer_queue_csrf'])) {
    $_SESSION['officer_queue_csrf'] = bin2hex(random_bytes(32));
}
$csrfToken = $_SESSION['officer_queue_csrf'];

function officerEscape($value): string
{
    return htmlspecialchars((string)$value, ENT_QUOTES, 'UTF-8');
}

function officerStatusLabel(string $status): string
{
    $labels = [
        'waiting' => 'Menunggu',
        'called' => 'Dipanggil',
        'in_progress' => 'Sedang Dilayani',
        'completed' => 'Selesai'
    ];
    return $labels[$status] ?? 'Tidak diketahui';
}

$flashMessage = '';
$flashType = 'success';

/* ==========================================================
   PERUBAHAN STATUS ANTREAN
   queue_logs dan audit_logs disimpan dalam satu transaksi.
========================================================== */
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $submittedToken = $_POST['csrf_token'] ?? '';

    if (!is_string($submittedToken) || !hash_equals($csrfToken, $submittedToken)) {
        http_response_code(403);
        exit('Permintaan tidak valid. Silakan muat ulang halaman.');
    }

    $action = $_POST['action'] ?? '';
    $queueId = (int)($_POST['queue_id'] ?? 0);

    $transitions = [
        'call' => [
            'from' => 'waiting',
            'to' => 'called',
            'audit_action' => 'call_queue',
            'note' => 'Petugas memanggil antrean.'
        ],
        'start' => [
            'from' => 'called',
            'to' => 'in_progress',
            'audit_action' => 'update_queue',
            'note' => 'Petugas memulai pelayanan.'
        ],
        'complete' => [
            'from' => 'in_progress',
            'to' => 'completed',
            'audit_action' => 'complete_queue',
            'note' => 'Petugas menyelesaikan pelayanan.'
        ]
    ];

    try {
        if ($queueId <= 0 || !isset($transitions[$action])) {
            throw new RuntimeException('Aksi antrean tidak valid.');
        }

        $transition = $transitions[$action];
        $pdo->beginTransaction();

        // Kunci baris agar dua petugas tidak mengubah antrean yang sama bersamaan.
        $queueStmt = $pdo->prepare("
            SELECT
                q.id,
                q.queue_code,
                q.status,
                q.officer_id,
                s.name AS service_name
            FROM queues q
            JOIN services s ON s.id = q.service_id
            WHERE q.id = ?
              AND q.queue_date = CURDATE()
            LIMIT 1
            FOR UPDATE
        ");
        $queueStmt->execute([$queueId]);
        $queue = $queueStmt->fetch(PDO::FETCH_ASSOC);

        if (!$queue) {
            throw new RuntimeException('Antrean tidak ditemukan atau bukan antrean hari ini.');
        }

        if ($queue['status'] !== $transition['from']) {
            throw new RuntimeException(
                'Status antrean sudah berubah. Muat ulang halaman sebelum mencoba kembali.'
            );
        }

        // Antrean yang sudah ditangani petugas lain tidak boleh diambil alih.
        if ($action === 'call') {
            if ($queue['officer_id'] !== null && (int)$queue['officer_id'] !== $officerId) {
                throw new RuntimeException('Antrean ini sudah ditangani petugas lain.');
            }

            $updateStmt = $pdo->prepare("
                UPDATE queues
                SET status = 'called',
                    officer_id = ?,
                    called_at = NOW()
                WHERE id = ?
                  AND status = 'waiting'
                  AND (officer_id IS NULL OR officer_id = ?)
            ");
            $updateStmt->execute([$officerId, $queueId, $officerId]);
        } elseif ($action === 'start') {
            if ((int)$queue['officer_id'] !== $officerId) {
                throw new RuntimeException('Antrean ini bukan tanggung jawab akun Anda.');
            }

            $updateStmt = $pdo->prepare("
                UPDATE queues
                SET status = 'in_progress',
                    started_at = NOW()
                WHERE id = ? AND status = 'called' AND officer_id = ?
            ");
            $updateStmt->execute([$queueId, $officerId]);
        } else {
            if ((int)$queue['officer_id'] !== $officerId) {
                throw new RuntimeException('Antrean ini bukan tanggung jawab akun Anda.');
            }

            $updateStmt = $pdo->prepare("
                UPDATE queues
                SET status = 'completed',
                    completed_at = NOW()
                WHERE id = ? AND status = 'in_progress' AND officer_id = ?
            ");
            $updateStmt->execute([$queueId, $officerId]);
        }

        if ($updateStmt->rowCount() !== 1) {
            throw new RuntimeException('Status antrean tidak berhasil diperbarui. Silakan muat ulang.');
        }

        $fromLabel = officerStatusLabel($transition['from']);
        $toLabel = officerStatusLabel($transition['to']);
        $details = sprintf(
            '%s mengubah status antrean %s pada layanan %s dari %s menjadi %s.',
            $officerName,
            $queue['queue_code'],
            $queue['service_name'],
            $fromLabel,
            $toLabel
        );
        $timelineNote = $details;

        // Simpan timeline agar tetap muncul di modal Detail pada Monitoring Antrean.
        $logStmt = $pdo->prepare("
            INSERT INTO queue_logs
                (queue_id, old_status, new_status, note, changed_by, created_at)
            VALUES
                (?, ?, ?, ?, ?, NOW())
        ");
        $logStmt->execute([
            $queueId,
            $transition['from'],
            $transition['to'],
            $timelineNote,
            $officerId
        ]);

        // Simpan jejak audit umum untuk halaman Audit Trail Admin.
        $auditStmt = $pdo->prepare("
            INSERT INTO audit_logs
                (user_id, action, entity_type, entity_id, details, created_at)
            VALUES
                (?, ?, 'queue', ?, ?, NOW())
        ");
        $auditStmt->execute([
            $officerId,
            $transition['audit_action'],
            $queueId,
            $details
        ]);

        $pdo->commit();

        $_SESSION['flash_message'] = 'Status antrean ' . $queue['queue_code'] . ' berhasil diubah menjadi ' . $toLabel . '.';
        $_SESSION['flash_type'] = 'success';
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }

        if ($e instanceof RuntimeException) {
            $_SESSION['flash_message'] = $e->getMessage();
        } else {
            error_log('JKNFlow queue transition error: ' . $e->getMessage());
            $_SESSION['flash_message'] = 'Perubahan status gagal disimpan. Silakan periksa database atau hubungi administrator.';
        }
        $_SESSION['flash_type'] = 'danger';
    }

    if (strtolower($_SERVER['HTTP_X_REQUESTED_WITH'] ?? '') === 'xmlhttprequest') {
        $responseMessage = (string)($_SESSION['flash_message'] ?? '');
        $responseType = (string)($_SESSION['flash_type'] ?? 'success');
        unset($_SESSION['flash_message'], $_SESSION['flash_type']);
        header('Content-Type: application/json; charset=utf-8');
        header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
        echo json_encode([
            'success' => $responseType === 'success',
            'message' => $responseMessage,
            'type' => $responseType
        ], JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
        exit;
    }

    header('Location: dashboard.php');
    exit;
}

if (isset($_SESSION['flash_message'])) {
    $flashMessage = (string)$_SESSION['flash_message'];
    $flashType = (string)($_SESSION['flash_type'] ?? 'success');
    unset($_SESSION['flash_message'], $_SESSION['flash_type']);
}

/* ==========================================================
   FILTER DATA ANTREAN
========================================================== */
$search = jknQueryString('search');
$serviceFilter = jknQueryInt('service', 0, 1);
$statusFilter = jknQueryString('status', '', 30);
$allowedStatuses = ['waiting', 'called', 'in_progress', 'completed'];
if (!in_array($statusFilter, $allowedStatuses, true)) {
    $statusFilter = '';
}

$serviceList = $pdo->query("
    SELECT id, name, prefix
    FROM services
    WHERE is_active = 1
    ORDER BY name ASC
")->fetchAll(PDO::FETCH_ASSOC);

// Statistik hanya menghitung antrean yang tersedia untuk petugas ini
// dan antrean yang memang sudah menjadi tanggung jawabnya.
$statsStmt = $pdo->prepare("
    SELECT
        COUNT(*) AS total,
        COALESCE(SUM(q.status = 'waiting'), 0) AS waiting,
        COALESCE(SUM(q.status = 'called' AND q.officer_id = ?), 0) AS called,
        COALESCE(SUM(q.status = 'in_progress' AND q.officer_id = ?), 0) AS in_progress,
        COALESCE(SUM(q.status = 'completed' AND q.officer_id = ?), 0) AS completed
    FROM queues q
    WHERE q.queue_date = CURDATE()
      AND (
          (q.status = 'waiting' AND (q.officer_id IS NULL OR q.officer_id = ?))
          OR q.officer_id = ?
      )
");
$statsStmt->execute([$officerId, $officerId, $officerId, $officerId, $officerId]);
$stats = $statsStmt->fetch(PDO::FETCH_ASSOC) ?: [];
foreach (['total', 'waiting', 'called', 'in_progress', 'completed'] as $key) {
    $stats[$key] = (int)($stats[$key] ?? 0);
}

$sql = "
    SELECT
        q.id,
        q.queue_number,
        q.queue_code,
        q.status,
        q.created_at,
        q.called_at,
        q.started_at,
        q.completed_at,
        q.officer_id,
        DATE_FORMAT(q.created_at, '%H:%i') AS created_time,
        s.name AS service_name,
        s.prefix AS service_prefix,
        participant.full_name AS participant_name,
        participant.email AS participant_email
    FROM queues q
    JOIN services s ON s.id = q.service_id
    JOIN users participant ON participant.id = q.user_id
    WHERE q.queue_date = CURDATE()
      AND (
          (q.status = 'waiting' AND (q.officer_id IS NULL OR q.officer_id = ?))
          OR q.officer_id = ?
      )
";
$params = [$officerId, $officerId];

if ($search !== '') {
    $sql .= " AND (q.queue_code LIKE ? OR participant.full_name LIKE ? OR participant.email LIKE ?)";
    $keyword = '%' . $search . '%';
    $params[] = $keyword;
    $params[] = $keyword;
    $params[] = $keyword;
}

if ($serviceFilter > 0) {
    $sql .= " AND q.service_id = ?";
    $params[] = $serviceFilter;
}

if ($statusFilter !== '') {
    $sql .= " AND q.status = ?";
    $params[] = $statusFilter;
}

$sql .= "
    ORDER BY
        CASE q.status
            WHEN 'in_progress' THEN 1
            WHEN 'called' THEN 2
            WHEN 'waiting' THEN 3
            WHEN 'completed' THEN 4
            ELSE 5
        END,
        q.created_at ASC
";

$queueStmt = $pdo->prepare($sql);
$queueStmt->execute($params);
$queues = $queueStmt->fetchAll(PDO::FETCH_ASSOC);

if (($_GET['live'] ?? '') === '1') {
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
    echo json_encode([
        'success' => true,
        'stats' => $stats,
        'queues' => $queues,
        'count' => count($queues)
    ], JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
    exit;
}

require_once __DIR__ . '/../includes/header.php';
?>

<style>
.officer-page {
    min-height: calc(100vh - 80px);
    padding: 32px 0 48px;
    background: #F3F7FC;
}
.officer-container { max-width: 1450px; margin: 0 auto; padding: 0 24px; }
.officer-heading {
    display: flex; align-items: center; justify-content: space-between;
    gap: 18px; flex-wrap: wrap; margin-bottom: 26px;
}
.officer-heading-main { display: flex; align-items: center; gap: 16px; }
.officer-heading-icon {
    width: 58px; height: 58px; display: grid; place-items: center;
    border-radius: 18px; color: #fff; font-size: 25px;
    background: linear-gradient(135deg, #2797EE, #1456B8);
    box-shadow: 0 10px 24px rgba(30,115,205,.2);
}
.officer-heading h1 { margin: 0 0 5px; color: #153E70; font-size: 27px; font-weight: 800; }
.officer-heading p { margin: 0; color: #71839A; font-size: 13px; }
.officer-heading-actions { display: flex; align-items: center; gap: 9px; flex-wrap: wrap; }
.officer-history-shortcut { color: #176EBB; border-color: #DFE8F2; }
.officer-history-shortcut:hover { color: #1456B8; background: #F1F7FE; }
.officer-logout {
    display: inline-flex; align-items: center; gap: 8px; padding: 10px 15px;
    border: 1px solid #E1EAF3; border-radius: 11px; background: #fff;
    color: #D14C58; text-decoration: none; font-size: 13px; font-weight: 700;
}
.officer-logout:hover { background: #FFF3F3; color: #B83240; }
.officer-stats { display: grid; grid-template-columns: repeat(4, minmax(0,1fr)); gap: 16px; margin-bottom: 22px; }
.officer-stat {
    display: flex; align-items: center; gap: 14px; padding: 20px;
    background: #fff; border: 1px solid #E6EDF5; border-radius: 17px;
    box-shadow: 0 5px 18px rgba(31,65,105,.035);
}
.officer-stat-icon { width: 48px; height: 48px; flex: 0 0 48px; display: grid; place-items: center; border-radius: 14px; font-size: 21px; }
.officer-stat-icon.waiting { color: #64748B; background: #F1F5F9; }
.officer-stat-icon.called { color: #7654C8; background: #F1ECFF; }
.officer-stat-icon.progress { color: #D18B22; background: #FFF5E5; }
.officer-stat-icon.completed { color: #15966A; background: #E8F8F1; }
.officer-stat small { display: block; color: #7B8BA0; font-size: 11px; margin-bottom: 4px; }
.officer-stat strong { display: block; color: #1C3554; font-size: 25px; line-height: 1; font-weight: 800; }
.officer-panel { background: #fff; border: 1px solid #E5EDF5; border-radius: 19px; overflow: hidden; box-shadow: 0 6px 20px rgba(31,65,105,.035); }
.officer-panel-heading {
    display: flex; align-items: center; justify-content: space-between; gap: 14px;
    padding: 22px 24px; border-bottom: 1px solid #EDF2F7;
}
.officer-panel-heading h2 { margin: 0 0 5px; font-size: 18px; color: #1D3D64; font-weight: 800; }
.officer-panel-heading p { margin: 0; color: #8A9AAF; font-size: 12px; }
.officer-live-tag { padding: 7px 11px; border-radius: 20px; color: #16845E; background: #EAF8F1; font-size: 10px; font-weight: 800; white-space: nowrap; }
.officer-filter { display: grid; grid-template-columns: minmax(200px,1fr) 210px 190px auto auto; gap: 10px; padding: 18px 24px; background: #FAFCFE; border-bottom: 1px solid #EDF2F7; }
.officer-filter input, .officer-filter select { min-height: 42px; border: 1px solid #E1E9F2; border-radius: 10px; padding: 0 12px; color: #40556F; background: #fff; font-size: 12px; }
.officer-filter button, .officer-filter a { min-height: 42px; display: inline-flex; align-items: center; justify-content: center; gap: 7px; padding: 0 15px; border: 0; border-radius: 10px; font-size: 12px; font-weight: 700; text-decoration: none; }
.officer-filter button { color: #fff; background: #1976CC; }
.officer-filter a { color: #64748B; background: #fff; border: 1px solid #E1E9F2; }
.officer-table-wrap { overflow-x: auto; }
.officer-table { width: 100%; min-width: 900px; border-collapse: collapse; }
.officer-table th { padding: 14px 18px; background: #F8FAFC; color: #8292A6; font-size: 10px; letter-spacing: .55px; text-transform: uppercase; text-align: left; white-space: nowrap; }
.officer-table td { padding: 16px 18px; border-top: 1px solid #F0F3F7; color: #40556F; font-size: 12px; vertical-align: middle; }
.officer-table tr:hover td { background: #FBFDFF; }
.officer-queue-code { color: #176EBB; font-weight: 800; font-size: 14px; }
.officer-secondary { display: block; margin-top: 4px; color: #97A5B6; font-size: 10px; }
.officer-status { display: inline-flex; align-items: center; gap: 7px; padding: 7px 10px; border-radius: 20px; font-size: 10px; font-weight: 800; white-space: nowrap; }
.officer-status::before { content: ''; width: 6px; height: 6px; border-radius: 50%; background: currentColor; }
.officer-status.waiting { color: #64748B; background: #F1F5F9; }
.officer-status.called { color: #7654C8; background: #F1ECFF; }
.officer-status.in_progress { color: #B7791F; background: #FFF5E5; }
.officer-status.completed { color: #14845F; background: #E8F8F1; }
.officer-action {
    display: inline-flex; align-items: center; justify-content: center; gap: 7px;
    padding: 9px 12px; border: 0; border-radius: 9px; color: #fff;
    font-size: 11px; font-weight: 700; white-space: nowrap;
}
.officer-action.call { background: #1976CC; }
.officer-action.start { background: #8A63D2; }
.officer-action.complete { background: #15966A; }
.officer-action:hover { filter: brightness(.94); }
.officer-no-action { color: #A1ADBA; font-size: 11px; }
.officer-empty { padding: 55px 20px; text-align: center; color: #8A9AAF; }
.officer-empty i { display: block; margin-bottom: 12px; color: #C4D0DE; font-size: 40px; }
.officer-empty strong { display: block; color: #425A75; font-size: 14px; margin-bottom: 5px; }
.officer-empty span { font-size: 11px; }
.officer-panel-footer { display: flex; align-items: center; justify-content: space-between; gap: 12px; padding: 16px 24px; border-top: 1px solid #EDF2F7; color: #8A9AAF; font-size: 11px; }
.officer-alert { padding: 12px 15px; border-radius: 11px; font-size: 12px; }
.officer-modal-backdrop { position: fixed; inset: 0; z-index: 2000; display: none; align-items: center; justify-content: center; padding: 20px; background: rgba(13,34,61,.48); backdrop-filter: blur(4px); }
.officer-modal-backdrop.is-open { display: flex; }
.officer-modal { width: 100%; max-width: 430px; padding: 28px; border-radius: 22px; background: #fff; box-shadow: 0 25px 70px rgba(13,34,61,.25); }
.officer-modal-icon { width: 58px; height: 58px; display: grid; place-items: center; margin-bottom: 17px; border-radius: 17px; color: #1976CC; background: #EAF4FF; font-size: 24px; }
.officer-modal-icon.start { color: #7654C8; background: #F1ECFF; }
.officer-modal-icon.complete { color: #15966A; background: #E8F8F1; }
.officer-modal h3 { margin: 0 0 8px; color: #1D3D64; font-size: 19px; font-weight: 800; }
.officer-modal p { margin: 0; color: #71839A; font-size: 12px; line-height: 1.7; }
.officer-modal-code { margin-top: 16px; padding: 12px 14px; border-radius: 11px; color: #176EBB; background: #F3F8FD; font-size: 14px; font-weight: 800; }
.officer-modal-actions { display: flex; justify-content: flex-end; gap: 9px; margin-top: 23px; }
.officer-modal-actions button { min-height: 40px; padding: 0 15px; border-radius: 10px; border: 1px solid #E1E9F2; color: #64748B; background: #fff; font-size: 12px; font-weight: 700; }
.officer-modal-actions .confirm { border: 0; color: #fff; background: #1976CC; }
.officer-modal-actions .confirm.start { background: #8A63D2; }
.officer-modal-actions .confirm.complete { background: #15966A; }
@media (max-width: 1050px) { .officer-stats { grid-template-columns: repeat(2,minmax(0,1fr)); } .officer-filter { grid-template-columns: 1fr 1fr; } }
@media (max-width: 600px) { .officer-container { padding: 0 14px; } .officer-page { padding-top: 22px; } .officer-stats { grid-template-columns: 1fr 1fr; gap: 10px; } .officer-stat { padding: 14px 12px; gap: 9px; } .officer-stat-icon { width: 39px; height: 39px; flex-basis: 39px; font-size: 17px; } .officer-stat strong { font-size: 21px; } .officer-filter { grid-template-columns: 1fr; padding: 15px; } .officer-panel-heading, .officer-panel-footer { padding: 17px 15px; } .officer-heading h1 { font-size: 22px; } .officer-heading-icon { width: 48px; height: 48px; } }
</style>

<main class="officer-page">
    <div class="officer-container">

        <header class="officer-heading">
            <div class="officer-heading-main">
                <div class="officer-heading-icon"><i class="bi bi-person-workspace"></i></div>
                <div>
                    <h1>Dashboard Petugas</h1>
                    <p>Selamat datang, <?= officerEscape($officerName) ?>. Kelola antrean pelayanan hari ini.</p>
                </div>
            </div>
            <div class="officer-heading-actions">
                <a href="history.php" class="officer-logout officer-history-shortcut"><i class="bi bi-clock-history"></i> Riwayat Pelayanan</a>
                <a href="../logout.php" class="officer-logout"><i class="bi bi-box-arrow-right"></i> Logout</a>
            </div>
        </header>

        <?php if ($flashMessage !== ''): ?>
            <div class="alert alert-<?= officerEscape($flashType) ?> officer-alert mb-4" role="alert">
                <?= officerEscape($flashMessage) ?>
            </div>
        <?php endif; ?>
        <div class="alert alert-success officer-alert mb-4" id="officerLiveMessage" role="status" hidden></div>

        <section class="officer-stats">
            <article class="officer-stat">
                <div class="officer-stat-icon waiting"><i class="bi bi-hourglass-split"></i></div>
                <div><small>Menunggu / tersedia</small><strong data-officer-stat="waiting"><?= $stats['waiting'] ?></strong></div>
            </article>
            <article class="officer-stat">
                <div class="officer-stat-icon called"><i class="bi bi-megaphone"></i></div>
                <div><small>Dipanggil</small><strong data-officer-stat="called"><?= $stats['called'] ?></strong></div>
            </article>
            <article class="officer-stat">
                <div class="officer-stat-icon progress"><i class="bi bi-arrow-repeat"></i></div>
                <div><small>Sedang dilayani</small><strong data-officer-stat="in_progress"><?= $stats['in_progress'] ?></strong></div>
            </article>
            <article class="officer-stat">
                <div class="officer-stat-icon completed"><i class="bi bi-check-circle"></i></div>
                <div><small>Selesai oleh Anda</small><strong data-officer-stat="completed"><?= $stats['completed'] ?></strong></div>
            </article>
        </section>

        <section class="officer-panel">
            <div class="officer-panel-heading">
                <div>
                    <h2>Antrean Pelayanan</h2>
                    <p>Antrean menunggu yang tersedia dan antrean yang sedang Anda tangani.</p>
                </div>
                <span class="officer-live-tag"><i class="bi bi-circle-fill me-1" style="font-size:7px"></i> HARI INI</span>
            </div>

            <form method="GET" class="officer-filter">
                <input type="search" name="search" value="<?= officerEscape($search) ?>" placeholder="Cari nomor antrean, nama, atau email...">
                <select name="service">
                    <option value="0">Semua layanan</option>
                    <?php foreach ($serviceList as $service): ?>
                        <option value="<?= (int)$service['id'] ?>" <?= $serviceFilter === (int)$service['id'] ? 'selected' : '' ?>>
                            <?= officerEscape($service['name']) ?>
                        </option>
                    <?php endforeach; ?>
                </select>
                <select name="status">
                    <option value="">Semua status</option>
                    <?php foreach ($allowedStatuses as $status): ?>
                        <option value="<?= officerEscape($status) ?>" <?= $statusFilter === $status ? 'selected' : '' ?>><?= officerEscape(officerStatusLabel($status)) ?></option>
                    <?php endforeach; ?>
                </select>
                <button type="submit"><i class="bi bi-search"></i> Filter</button>
                <a href="dashboard.php"><i class="bi bi-arrow-counterclockwise"></i> Reset</a>
            </form>

            <div class="officer-table-wrap">
                <table class="officer-table">
                    <thead>
                        <tr>
                            <th>Nomor Antrean</th>
                            <th>Peserta</th>
                            <th>Layanan</th>
                            <th>Waktu Daftar</th>
                            <th>Status</th>
                            <th>Tindakan</th>
                        </tr>
                    </thead>
                    <tbody id="officerQueueTableBody">
                    <?php if (empty($queues)): ?>
                        <tr><td colspan="6">
                            <div class="officer-empty">
                                <i class="bi bi-ticket-perforated"></i>
                                <strong>Belum ada antrean untuk ditangani</strong>
                                <span>Antrean yang menunggu atau ditugaskan kepada Anda akan muncul di sini.</span>
                            </div>
                        </td></tr>
                    <?php else: ?>
                        <?php foreach ($queues as $queue): ?>
                            <?php
                                $actionConfig = [
                                    'waiting' => ['action' => 'call', 'label' => 'Panggil antrean', 'class' => 'call', 'icon' => 'bi-megaphone', 'title' => 'Panggil antrean ini?'],
                                    'called' => ['action' => 'start', 'label' => 'Mulai pelayanan', 'class' => 'start', 'icon' => 'bi-play-circle', 'title' => 'Mulai pelayanan?'],
                                    'in_progress' => ['action' => 'complete', 'label' => 'Selesaikan', 'class' => 'complete', 'icon' => 'bi-check-circle', 'title' => 'Selesaikan pelayanan?']
                                ];
                                $config = $actionConfig[$queue['status']] ?? null;
                            ?>
                            <tr>
                                <td>
                                    <span class="officer-queue-code"><?= officerEscape($queue['queue_code']) ?></span>
                                    <small class="officer-secondary">Nomor <?= (int)$queue['queue_number'] ?></small>
                                </td>
                                <td>
                                    <strong><?= officerEscape($queue['participant_name']) ?></strong>
                                    <small class="officer-secondary"><?= officerEscape($queue['participant_email']) ?></small>
                                </td>
                                <td>
                                    <strong><?= officerEscape($queue['service_name']) ?></strong>
                                    <small class="officer-secondary">Prefix <?= officerEscape($queue['service_prefix']) ?></small>
                                </td>
                                <td><?= $queue['created_at'] ? date('H:i', strtotime($queue['created_at'])) : '-' ?></td>
                                <td><span class="officer-status <?= officerEscape($queue['status']) ?>"><?= officerEscape(officerStatusLabel($queue['status'])) ?></span></td>
                                <td>
                                    <?php if ($config): ?>
                                        <button
                                            type="button"
                                            class="officer-action <?= officerEscape($config['class']) ?>"
                                            data-queue-action="<?= officerEscape($config['action']) ?>"
                                            data-queue-code="<?= officerEscape($queue['queue_code']) ?>"
                                            data-action-title="<?= officerEscape($config['title']) ?>"
                                            data-action-label="<?= officerEscape($config['label']) ?>"
                                            data-action-class="<?= officerEscape($config['class']) ?>"
                                            data-action-icon="<?= officerEscape($config['icon']) ?>"
                                            data-queue-id="<?= (int)$queue['id'] ?>"
                                        >
                                            <i class="bi <?= officerEscape($config['icon']) ?>"></i>
                                            <?= officerEscape($config['label']) ?>
                                        </button>
                                    <?php else: ?>
                                        <span class="officer-no-action">Sudah selesai</span>
                                    <?php endif; ?>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                    <?php endif; ?>
                    </tbody>
                </table>
            </div>

            <div class="officer-panel-footer">
                <span data-officer-queue-count>Menampilkan <?= count($queues) ?> antrean yang tersedia untuk Anda</span>
                <span>JKNFlow · Officer Workspace</span>
            </div>
        </section>

        <p class="text-center mt-4 mb-0" style="color:#98A7B8;font-size:11px">
            <i class="bi bi-shield-check me-1"></i> Setiap perubahan status tersimpan pada riwayat antrean dan Audit Trail.
        </p>

    </div>
</main>

<!-- KONFIRMASI PERUBAHAN STATUS -->
<div class="officer-modal-backdrop" id="officerActionModal" aria-hidden="true">
    <section class="officer-modal" role="dialog" aria-modal="true" aria-labelledby="officerModalTitle">
        <div class="officer-modal-icon" id="officerModalIcon"><i class="bi bi-megaphone"></i></div>
        <h3 id="officerModalTitle">Konfirmasi tindakan</h3>
        <p id="officerModalDescription">Pastikan antrean yang dipilih sudah benar.</p>
        <div class="officer-modal-code" id="officerModalQueueCode">-</div>
        <form method="POST" id="officerActionForm">
            <input type="hidden" name="csrf_token" value="<?= officerEscape($csrfToken) ?>">
            <input type="hidden" name="action" id="officerModalAction" value="">
            <input type="hidden" name="queue_id" id="officerModalQueueId" value="">
            <div class="officer-modal-actions">
                <button type="button" id="officerModalCancel">Batal</button>
                <button type="submit" class="confirm" id="officerModalConfirm">Konfirmasi</button>
            </div>
        </form>
    </section>
</div>

<script>
(function () {
    const modal = document.getElementById('officerActionModal');
    const modalIcon = document.getElementById('officerModalIcon');
    const modalTitle = document.getElementById('officerModalTitle');
    const modalDescription = document.getElementById('officerModalDescription');
    const modalCode = document.getElementById('officerModalQueueCode');
    const modalAction = document.getElementById('officerModalAction');
    const modalQueueId = document.getElementById('officerModalQueueId');
    const confirmButton = document.getElementById('officerModalConfirm');
    const cancelButton = document.getElementById('officerModalCancel');
    const actionForm = document.getElementById('officerActionForm');
    const tableBody = document.getElementById('officerQueueTableBody');
    const liveMessage = document.getElementById('officerLiveMessage');
    const queueCount = document.querySelector('[data-officer-queue-count]');
    let pollInProgress = false;

    const statusLabels = {
        waiting: 'Menunggu',
        called: 'Dipanggil',
        in_progress: 'Sedang Dilayani',
        completed: 'Selesai'
    };
    const actionConfigs = {
        waiting: { action: 'call', label: 'Panggil antrean', className: 'call', icon: 'bi-megaphone', title: 'Panggil antrean ini?' },
        called: { action: 'start', label: 'Mulai pelayanan', className: 'start', icon: 'bi-play-circle', title: 'Mulai pelayanan?' },
        in_progress: { action: 'complete', label: 'Selesaikan', className: 'complete', icon: 'bi-check-circle', title: 'Selesaikan pelayanan?' }
    };

    function closeModal() {
        modal.classList.remove('is-open');
        modal.setAttribute('aria-hidden', 'true');
    }

    document.addEventListener('click', function (event) {
        const button = event.target.closest('[data-queue-action]');
        if (button) {
            const action = button.dataset.queueAction;
            const code = button.dataset.queueCode;
            const label = button.dataset.actionLabel;
            const actionClass = button.dataset.actionClass;
            const icon = button.dataset.actionIcon;

            modalTitle.textContent = button.dataset.actionTitle || 'Konfirmasi tindakan';
            modalDescription.textContent = 'Apakah Anda yakin ingin melakukan tindakan "' + label + '" untuk nomor antrean berikut?';
            modalCode.textContent = code;
            modalAction.value = action;
            modalQueueId.value = button.dataset.queueId;
            modalIcon.className = 'officer-modal-icon ' + actionClass;
            modalIcon.innerHTML = '<i class="bi ' + icon + '"></i>';
            confirmButton.className = 'confirm ' + actionClass;
            confirmButton.textContent = label;
            modal.classList.add('is-open');
            modal.setAttribute('aria-hidden', 'false');
        }
    });

    function appendCell(row, value, className, strong) {
        const cell = document.createElement('td');
        const content = document.createElement(strong ? 'strong' : 'span');
        content.textContent = value || '-';
        if (className) content.className = className;
        cell.appendChild(content);
        return cell;
    }

    function renderQueue(queue) {
        const row = document.createElement('tr');
        const numberCell = document.createElement('td');
        const code = document.createElement('span');
        code.className = 'officer-queue-code';
        code.textContent = queue.queue_code || '-';
        const number = document.createElement('small');
        number.className = 'officer-secondary';
        number.textContent = 'Nomor ' + String(queue.queue_number || '-');
        numberCell.append(code, number);
        row.appendChild(numberCell);

        const participantCell = document.createElement('td');
        const participantName = document.createElement('strong');
        participantName.textContent = queue.participant_name || '-';
        const participantEmail = document.createElement('small');
        participantEmail.className = 'officer-secondary';
        participantEmail.textContent = queue.participant_email || '';
        participantCell.append(participantName, participantEmail);
        row.appendChild(participantCell);

        const serviceCell = document.createElement('td');
        const serviceName = document.createElement('strong');
        serviceName.textContent = queue.service_name || '-';
        const servicePrefix = document.createElement('small');
        servicePrefix.className = 'officer-secondary';
        servicePrefix.textContent = 'Prefix ' + (queue.service_prefix || '-');
        serviceCell.append(serviceName, servicePrefix);
        row.appendChild(serviceCell);
        row.appendChild(appendCell(row, queue.created_time || '-', '', false));

        const statusCell = document.createElement('td');
        const badge = document.createElement('span');
        badge.className = 'officer-status ' + (queue.status || '');
        badge.textContent = statusLabels[queue.status] || 'Tidak diketahui';
        statusCell.appendChild(badge);
        row.appendChild(statusCell);

        const actionCell = document.createElement('td');
        const config = actionConfigs[queue.status];
        if (config) {
            const button = document.createElement('button');
            button.type = 'button';
            button.className = 'officer-action ' + config.className;
            button.dataset.queueAction = config.action;
            button.dataset.queueCode = queue.queue_code || '';
            button.dataset.actionTitle = config.title;
            button.dataset.actionLabel = config.label;
            button.dataset.actionClass = config.className;
            button.dataset.actionIcon = config.icon;
            button.dataset.queueId = String(queue.id);
            const icon = document.createElement('i');
            icon.className = 'bi ' + config.icon;
            button.append(icon, document.createTextNode(' ' + config.label));
            actionCell.appendChild(button);
        } else {
            const noAction = document.createElement('span');
            noAction.className = 'officer-no-action';
            noAction.textContent = 'Sudah selesai';
            actionCell.appendChild(noAction);
        }
        row.appendChild(actionCell);
        return row;
    }

    function renderEmptyState() {
        const row = document.createElement('tr');
        const cell = document.createElement('td');
        cell.colSpan = 6;
        const empty = document.createElement('div');
        empty.className = 'officer-empty';
        const icon = document.createElement('i');
        icon.className = 'bi bi-ticket-perforated';
        const title = document.createElement('strong');
        title.textContent = 'Belum ada antrean untuk ditangani';
        const detail = document.createElement('span');
        detail.textContent = 'Antrean yang menunggu atau ditugaskan kepada Anda akan muncul di sini.';
        empty.append(icon, title, detail);
        cell.appendChild(empty);
        row.appendChild(cell);
        return row;
    }

    function renderDashboard(data) {
        Object.keys(data.stats || {}).forEach(function (key) {
            const element = document.querySelector('[data-officer-stat="' + key + '"]');
            if (element) element.textContent = String(data.stats[key]);
        });
        tableBody.replaceChildren();
        if (!Array.isArray(data.queues) || data.queues.length === 0) {
            tableBody.appendChild(renderEmptyState());
        } else {
            data.queues.forEach(function (queue) {
                tableBody.appendChild(renderQueue(queue));
            });
        }
        queueCount.textContent = 'Menampilkan ' + String(data.count || 0) + ' antrean yang tersedia untuk Anda';
    }

    async function refreshDashboard() {
        if (pollInProgress) return;
        pollInProgress = true;
        try {
            const url = new URL(window.location.href);
            url.searchParams.set('live', '1');
            const response = await fetch(url.toString(), {
                cache: 'no-store',
                headers: { 'Accept': 'application/json' }
            });
            if (!response.ok) throw new Error('Gagal mengambil antrean terbaru.');
            const data = await response.json();
            if (data.success) renderDashboard(data);
        } catch (error) {
            console.warn('Pembaruan dashboard petugas tertunda:', error);
        } finally {
            pollInProgress = false;
        }
    }

    function showLiveMessage(message, type) {
        liveMessage.className = 'alert alert-' + (type === 'success' ? 'success' : 'danger') + ' officer-alert mb-4';
        liveMessage.textContent = message;
        liveMessage.hidden = false;
        window.setTimeout(function () { liveMessage.hidden = true; }, 5000);
    }

    actionForm.addEventListener('submit', async function (event) {
        event.preventDefault();
        confirmButton.disabled = true;
        try {
            const response = await fetch('dashboard.php', {
                method: 'POST',
                body: new FormData(actionForm),
                headers: {
                    'X-Requested-With': 'XMLHttpRequest',
                    'Accept': 'application/json'
                },
                cache: 'no-store'
            });
            const result = await response.json();
            showLiveMessage(result.message || 'Status antrean telah diproses.', result.success ? 'success' : 'danger');
            if (result.success) {
                closeModal();
                await refreshDashboard();
            }
        } catch (error) {
            showLiveMessage('Permintaan gagal diproses. Periksa koneksi lalu coba kembali.', 'danger');
        } finally {
            confirmButton.disabled = false;
        }
    });

    cancelButton.addEventListener('click', closeModal);
    modal.addEventListener('click', function (event) {
        if (event.target === modal) closeModal();
    });
    document.addEventListener('keydown', function (event) {
        if (event.key === 'Escape' && modal.classList.contains('is-open')) closeModal();
    });

    refreshDashboard();
    window.setInterval(refreshDashboard, 5000);
})();
</script>

<?php require_once __DIR__ . '/../includes/footer.php'; ?>
