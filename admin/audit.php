
<?php
require_once __DIR__ . '/../includes/auth.php';
requireRole(['admin']);
require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../includes/request.php';

date_default_timezone_set('Asia/Jakarta');

/* ==========================================================
   FILTER & SEARCH
========================================================== */

$search = jknQueryString('search');
$actionFilter = jknQueryString('action', '', 100);
$dateFrom = jknQueryDate('date_from', '');
$dateTo = jknQueryDate('date_to', '');

$page = jknQueryInt('page', 1, 1);
$limit = 10;
$offset = ($page - 1) * $limit;

$where = [];
$params = [];

if ($search !== '') {
    $where[] = "(u.full_name LIKE :search_name
                 OR a.action LIKE :search_action
                 OR a.entity_type LIKE :search_entity
                 OR a.details LIKE :search_details)";
    $keyword = '%' . $search . '%';

    $params['search_name'] = $keyword;
    $params['search_action'] = $keyword;
    $params['search_entity'] = $keyword;
    $params['search_details'] = $keyword;
}

if ($actionFilter !== '') {
    $where[] = "a.action = :action_filter";
    $params['action_filter'] = $actionFilter;
}

if ($dateFrom !== '') {
    $where[] = "DATE(a.created_at) >= :date_from";
    $params['date_from'] = $dateFrom;
}

if ($dateTo !== '') {
    $where[] = "DATE(a.created_at) <= :date_to";
    $params['date_to'] = $dateTo;
}

$whereSQL = $where ? 'WHERE ' . implode(' AND ', $where) : '';

/* ==========================================================
   STATISTICS
========================================================== */

$totalLogs = (int)$pdo->query("
    SELECT COUNT(*) FROM audit_logs
")->fetchColumn();

$todayLogs = (int)$pdo->query("
    SELECT COUNT(*)
    FROM audit_logs
    WHERE DATE(created_at) = CURDATE()
")->fetchColumn();

$activeActors = (int)$pdo->query("
    SELECT COUNT(DISTINCT user_id)
    FROM audit_logs
    WHERE DATE(created_at) = CURDATE()
      AND user_id IS NOT NULL
")->fetchColumn();

$totalTypes = (int)$pdo->query("
    SELECT COUNT(DISTINCT action)
    FROM audit_logs
")->fetchColumn();

/* ==========================================================
   ACTION OPTIONS
========================================================== */

$actionOptions = $pdo->query("
    SELECT DISTINCT action
    FROM audit_logs
    WHERE action IS NOT NULL
      AND action <> ''
    ORDER BY action ASC
")->fetchAll(PDO::FETCH_COLUMN);

/* ==========================================================
   TOTAL FILTERED DATA
========================================================== */

$countSQL = "
    SELECT COUNT(*)
    FROM audit_logs a
    LEFT JOIN users u ON a.user_id = u.id
    $whereSQL
";

$countStmt = $pdo->prepare($countSQL);
$countStmt->execute($params);

$filteredTotal = (int)$countStmt->fetchColumn();
$totalPages = max(1, (int)ceil($filteredTotal / $limit));

if ($page > $totalPages) {
    $page = $totalPages;
    $offset = ($page - 1) * $limit;
}

/* ==========================================================
   FETCH AUDIT DATA
========================================================== */

$sql = "
    SELECT
        a.id,
        a.user_id,
        a.action,
        a.entity_type,
        a.entity_id,
        a.details,
        a.created_at,
        u.full_name
    FROM audit_logs a
    LEFT JOIN users u ON a.user_id = u.id
    $whereSQL
    ORDER BY a.created_at DESC, a.id DESC
    LIMIT $limit OFFSET $offset
";

$stmt = $pdo->prepare($sql);
$stmt->execute($params);
$logs = $stmt->fetchAll(PDO::FETCH_ASSOC);

/* ==========================================================
   HELPER
========================================================== */

function auditEscape($value): string {
    return htmlspecialchars((string)$value, ENT_QUOTES, 'UTF-8');
}

function auditActionLabel(string $action): string {
    $labels = [
        'CREATE_USER' => 'Tambah Pengguna',
        'create_user' => 'Tambah Pengguna',
        'UPDATE_USER' => 'Ubah Pengguna',
        'update_user' => 'Ubah Pengguna',
        'DELETE_USER' => 'Hapus Pengguna',
        'delete_user' => 'Hapus Pengguna',
        'ACTIVATE_USER' => 'Aktifkan Pengguna',
        'DEACTIVATE_USER' => 'Nonaktifkan Pengguna',

        'CREATE_SERVICE' => 'Tambah Layanan',
        'create_service' => 'Tambah Layanan',
        'UPDATE_SERVICE' => 'Ubah Layanan',
        'update_service' => 'Ubah Layanan',
        'DELETE_SERVICE' => 'Hapus Layanan',
        'delete_service' => 'Hapus Layanan',
        'ACTIVATE_SERVICE' => 'Aktifkan Layanan',
        'activate_service' => 'Aktifkan Layanan',
        'DEACTIVATE_SERVICE' => 'Nonaktifkan Layanan',
        'deactivate_service' => 'Nonaktifkan Layanan',

        'CALL_QUEUE' => 'Panggil Antrean',
        'call_queue' => 'Panggil Antrean',
        'COMPLETE_QUEUE' => 'Selesaikan Antrean',
        'complete_queue' => 'Selesaikan Antrean',
        'UPDATE_QUEUE' => 'Ubah Antrean',
        'update_queue' => 'Ubah Antrean',
        'CREATE_QUEUE' => 'Buat Antrean',
        'create_queue' => 'Buat Antrean',
        'CANCEL_QUEUE' => 'Batalkan Antrean',
        'cancel_queue' => 'Batalkan Antrean',
    ];

    return $labels[$action] ?? ucwords(str_replace('_', ' ', $action));
}

function auditActionColor(string $action): string {
    $action = strtolower($action);

    if (str_contains($action, 'create') || str_contains($action, 'add')) {
        return 'success';
    }

    if (str_contains($action, 'delete') || str_contains($action, 'deactivate')) {
        return 'danger';
    }

    if (str_contains($action, 'update') || str_contains($action, 'edit')) {
        return 'warning';
    }

    if (str_contains($action, 'call') || str_contains($action, 'queue')) {
        return 'info';
    }

    if (str_contains($action, 'activate')) {
        return 'primary';
    }

    return 'secondary';
}

function auditIcon(string $action): string {
    $action = strtolower($action);

    if (str_contains($action, 'user')) {
        return 'bi-person';
    }

    if (str_contains($action, 'service')) {
        return 'bi-hospital';
    }

    if (str_contains($action, 'queue')) {
        return 'bi-ticket-perforated';
    }

    return 'bi-activity';
}

/* ==========================================================
   URL FOR PAGINATION
========================================================== */

function auditPageURL(int $pageNumber): string {
    $query = $_GET;
    $query['page'] = $pageNumber;

    return '?' . http_build_query($query);
}
?>

<!DOCTYPE html>
<html lang="id">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Audit Trail | JKNFlow Admin</title>

    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.8/dist/css/bootstrap.min.css"
          rel="stylesheet">

    <link href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.3/font/bootstrap-icons.min.css"
          rel="stylesheet">

    <link rel="stylesheet" href="../assets/css/style.css">

    <style>
        /* AUDIT TRAIL PAGE */

        .audit-page {
            min-height: 100vh;
            background: #F1F5F9;
            padding: 30px;
        }

        .audit-container {
            max-width: 1500px;
            margin: auto;
        }

        .audit-heading {
            display: flex;
            align-items: center;
            justify-content: space-between;
            flex-wrap: wrap;
            gap: 20px;
            margin-bottom: 28px;
        }

        .audit-heading h2 {
            font-size: 27px;
            font-weight: 800;
            color: #0D47A1;
            margin-bottom: 7px;
        }

        .audit-heading p {
            color: #64748B;
            margin: 0;
            font-size: 14px;
        }

        .audit-heading-icon {
            width: 55px;
            height: 55px;
            display: flex;
            align-items: center;
            justify-content: center;
            border-radius: 17px;
            background: linear-gradient(135deg, #1677C8, #0D47A1);
            color: white;
            font-size: 23px;
            box-shadow: 0 8px 20px rgba(22,119,200,.20);
        }

        .audit-stats {
            display: grid;
            grid-template-columns: repeat(4, minmax(0, 1fr));
            gap: 18px;
            margin-bottom: 25px;
        }

        .audit-stat-card {
            background: white;
            padding: 23px;
            border: 1px solid #E5EDF5;
            border-radius: 18px;
            display: flex;
            align-items: center;
            gap: 17px;
            box-shadow: 0 5px 18px rgba(15,23,42,.035);
        }

        .audit-stat-icon {
            width: 52px;
            height: 52px;
            border-radius: 15px;
            display: flex;
            align-items: center;
            justify-content: center;
            font-size: 22px;
            flex-shrink: 0;
        }

        .audit-stat-icon.blue {
            background: #EAF4FF;
            color: #1677C8;
        }

        .audit-stat-icon.green {
            background: #E8F8F0;
            color: #16A085;
        }

        .audit-stat-icon.orange {
            background: #FFF3E8;
            color: #F59E0B;
        }

        .audit-stat-icon.purple {
            background: #F1ECFF;
            color: #7C3AED;
        }

        .audit-stat-card small {
            display: block;
            color: #64748B;
            font-size: 12px;
            margin-bottom: 5px;
        }

        .audit-stat-card h3 {
            margin: 0;
            color: #1E293B;
            font-size: 24px;
            font-weight: 800;
        }

        .audit-panel {
            background: white;
            border: 1px solid #E5EDF5;
            border-radius: 20px;
            overflow: hidden;
            box-shadow: 0 5px 18px rgba(15,23,42,.035);
        }

        .audit-panel-header {
            padding: 23px 25px;
            border-bottom: 1px solid #EEF2F7;
            display: flex;
            align-items: center;
            justify-content: space-between;
            flex-wrap: wrap;
            gap: 15px;
        }

        .audit-panel-header h5 {
            font-weight: 800;
            color: #1E293B;
            margin: 0;
        }

        .audit-panel-header small {
            color: #64748B;
        }

        .audit-filter-area {
            padding: 22px 25px;
            background: #FAFCFE;
            border-bottom: 1px solid #EEF2F7;
        }

        .audit-filter-area label {
            font-size: 12px;
            font-weight: 700;
            color: #475569;
            margin-bottom: 7px;
        }

        .audit-filter-area .form-control,
        .audit-filter-area .form-select {
            min-height: 43px;
            border-radius: 11px;
            border: 1px solid #E2E8F0;
            font-size: 13px;
        }

        .audit-filter-area .form-control:focus,
        .audit-filter-area .form-select:focus {
            border-color: #1677C8;
            box-shadow: 0 0 0 3px rgba(22,119,200,.10);
        }

        .audit-search-btn {
            min-height: 43px;
            border-radius: 11px;
            background: #1677C8;
            color: white;
            font-weight: 700;
            border: none;
            padding: 0 18px;
        }

        .audit-search-btn:hover {
            background: #0D47A1;
            color: white;
        }

        .audit-reset-btn {
            min-height: 43px;
            border-radius: 11px;
            display: inline-flex;
            align-items: center;
            justify-content: center;
            text-decoration: none;
            padding: 0 15px;
            font-size: 13px;
            font-weight: 600;
            border: 1px solid #E2E8F0;
            color: #64748B;
            background: white;
        }

        .audit-table-wrap {
            overflow-x: auto;
        }

        .audit-table {
            margin: 0;
            min-width: 850px;
        }

        .audit-table thead th {
            padding: 15px 20px;
            background: #F8FAFC;
            color: #64748B;
            font-size: 11px;
            text-transform: uppercase;
            letter-spacing: .6px;
            border-bottom: 1px solid #E8EEF5;
            white-space: nowrap;
        }

        .audit-table tbody td {
            padding: 17px 20px;
            vertical-align: middle;
            border-bottom: 1px solid #F1F5F9;
            color: #334155;
            font-size: 13px;
        }

        .audit-table tbody tr:hover {
            background: #FAFCFF;
        }

        .audit-user {
            display: flex;
            align-items: center;
            gap: 11px;
        }

        .audit-avatar {
            width: 39px;
            height: 39px;
            display: flex;
            align-items: center;
            justify-content: center;
            border-radius: 12px;
            background: #EAF4FF;
            color: #1677C8;
            font-size: 16px;
            flex-shrink: 0;
        }

        .audit-user-name {
            font-weight: 700;
            color: #1E293B;
        }

        .audit-user-id {
            font-size: 11px;
            color: #94A3B8;
            margin-top: 3px;
        }

        .audit-action-badge {
            display: inline-flex;
            align-items: center;
            gap: 7px;
            border-radius: 9px;
            padding: 7px 10px;
            font-size: 11px;
            font-weight: 700;
            white-space: nowrap;
        }

        .audit-action-badge.success {
            background: #E8F8F0;
            color: #15803D;
        }

        .audit-action-badge.danger {
            background: #FEF2F2;
            color: #DC2626;
        }

        .audit-action-badge.warning {
            background: #FFF7E6;
            color: #B45309;
        }

        .audit-action-badge.info {
            background: #EAF4FF;
            color: #1677C8;
        }

        .audit-action-badge.primary {
            background: #EEF2FF;
            color: #4F46E5;
        }

        .audit-action-badge.secondary {
            background: #F1F5F9;
            color: #64748B;
        }

        .audit-entity {
            display: inline-block;
            background: #F1F5F9;
            color: #475569;
            padding: 5px 9px;
            border-radius: 7px;
            font-size: 11px;
            font-weight: 700;
        }

        .audit-detail-text {
            max-width: 320px;
            color: #64748B;
            line-height: 1.6;
            overflow-wrap: anywhere;
        }

        .audit-time {
            white-space: nowrap;
            color: #475569;
            font-weight: 600;
        }

        .audit-time small {
            display: block;
            font-weight: 400;
            color: #94A3B8;
            margin-top: 4px;
        }

        .audit-empty {
            padding: 65px 20px;
            text-align: center;
        }

        .audit-empty i {
            font-size: 45px;
            color: #CBD5E1;
        }

        .audit-empty h5 {
            color: #334155;
            font-weight: 700;
            margin-top: 15px;
        }

        .audit-empty p {
            color: #94A3B8;
            font-size: 13px;
        }

        .audit-pagination {
            padding: 20px 25px;
            border-top: 1px solid #EEF2F7;
            display: flex;
            justify-content: space-between;
            align-items: center;
            flex-wrap: wrap;
            gap: 15px;
        }

        .audit-pagination-info {
            color: #64748B;
            font-size: 12px;
        }

        .audit-pagination .page-link {
            border-radius: 9px;
            margin: 0 3px;
            border: 1px solid #E2E8F0;
            color: #1677C8;
            font-size: 12px;
        }

        .audit-pagination .page-item.active .page-link {
            background: #1677C8;
            border-color: #1677C8;
            color: white;
        }

        .audit-back {
            display: inline-flex;
            align-items: center;
            gap: 8px;
            text-decoration: none;
            color: #1677C8;
            background: white;
            padding: 11px 15px;
            border: 1px solid #E2E8F0;
            border-radius: 12px;
            font-weight: 700;
            font-size: 13px;
            transition: .2s;
        }

        .audit-back:hover {
            background: #EAF4FF;
            color: #0D47A1;
        }

        @media(max-width: 1100px) {
            .audit-stats {
                grid-template-columns: repeat(2, minmax(0, 1fr));
            }
        }

        @media(max-width: 768px) {
            .audit-page {
                padding: 18px;
            }

            .audit-stats {
                grid-template-columns: 1fr;
                gap: 12px;
            }

            .audit-panel-header,
            .audit-filter-area,
            .audit-pagination {
                padding: 18px;
            }

            .audit-heading h2 {
                font-size: 22px;
            }
        }
    </style>
</head>

<body>

<main class="audit-page">
    <div class="audit-container">

        <!-- HEADER -->
        <div class="audit-heading">
            <div class="d-flex align-items-center gap-3">
                <div class="audit-heading-icon">
                    <i class="bi bi-clock-history"></i>
                </div>

                <div>
                    <h2>Audit Trail</h2>
                    <p>Monitor dan telusuri riwayat aktivitas sistem JKNFlow.</p>
                </div>
            </div>

            <a href="dashboard.php" class="audit-back">
                <i class="bi bi-arrow-left"></i>
                Kembali ke Dashboard
            </a>
        </div>

        <!-- STATISTICS -->
        <section class="audit-stats" data-live-region="audit-stats">

            <div class="audit-stat-card">
                <div class="audit-stat-icon blue">
                    <i class="bi bi-journal-text"></i>
                </div>
                <div>
                    <small>Total Aktivitas</small>
                    <h3><?= number_format($totalLogs) ?></h3>
                </div>
            </div>

            <div class="audit-stat-card">
                <div class="audit-stat-icon green">
                    <i class="bi bi-calendar-check"></i>
                </div>
                <div>
                    <small>Aktivitas Hari Ini</small>
                    <h3><?= number_format($todayLogs) ?></h3>
                </div>
            </div>

            <div class="audit-stat-card">
                <div class="audit-stat-icon orange">
                    <i class="bi bi-people"></i>
                </div>
                <div>
                    <small>Pengguna Beraktivitas Hari Ini</small>
                    <h3><?= number_format($activeActors) ?></h3>
                </div>
            </div>

            <div class="audit-stat-card">
                <div class="audit-stat-icon purple">
                    <i class="bi bi-diagram-3"></i>
                </div>
                <div>
                    <small>Jenis Aktivitas</small>
                    <h3><?= number_format($totalTypes) ?></h3>
                </div>
            </div>

        </section>

        <!-- AUDIT PANEL -->
        <section class="audit-panel">

            <div class="audit-panel-header">
                <div>
                    <h5><i class="bi bi-list-ul me-2 text-primary"></i>Riwayat Aktivitas</h5>
                    <small>Catatan aktivitas yang tersimpan di database.</small>
                </div>

                <span class="badge bg-light text-secondary border" data-live-region="audit-count">
                    <?= number_format($filteredTotal) ?> data
                </span>
            </div>

            <!-- FILTER -->
            <form method="GET" class="audit-filter-area">
                <div class="row g-3 align-items-end">

                    <div class="col-lg-4 col-md-6">
                        <label for="search">Pencarian</label>
                        <input type="text"
                               name="search"
                               id="search"
                               class="form-control"
                               placeholder="Nama, aktivitas, detail..."
                               value="<?= auditEscape($search) ?>">
                    </div>

                    <div class="col-lg-2 col-md-6">
                        <label for="action">Jenis Aktivitas</label>
                        <select name="action" id="action" class="form-select">
                            <option value="">Semua aktivitas</option>

                            <?php foreach ($actionOptions as $option): ?>
                                <option value="<?= auditEscape($option) ?>"
                                    <?= $actionFilter === $option ? 'selected' : '' ?>>
                                    <?= auditEscape(auditActionLabel($option)) ?>
                                </option>
                            <?php endforeach; ?>
                        </select>
                    </div>

                    <div class="col-lg-2 col-md-6">
                        <label for="date_from">Dari tanggal</label>
                        <input type="date"
                               name="date_from"
                               id="date_from"
                               class="form-control"
                               value="<?= auditEscape($dateFrom) ?>">
                    </div>

                    <div class="col-lg-2 col-md-6">
                        <label for="date_to">Sampai tanggal</label>
                        <input type="date"
                               name="date_to"
                               id="date_to"
                               class="form-control"
                               value="<?= auditEscape($dateTo) ?>">
                    </div>

                    <div class="col-lg-2 col-md-12 d-flex gap-2">
                        <button type="submit" class="audit-search-btn flex-grow-1">
                            <i class="bi bi-search me-1"></i> Cari
                        </button>

                        <a href="audit.php" class="audit-reset-btn" title="Reset filter">
                            <i class="bi bi-arrow-counterclockwise"></i>
                        </a>
                    </div>

                </div>
            </form>

            <!-- TABLE -->
            <div class="audit-table-wrap">

                <table class="table audit-table">

                    <thead>
                        <tr>
                            <th>Pengguna</th>
                            <th>Aktivitas</th>
                            <th>Objek</th>
                            <th>Detail</th>
                            <th>Waktu</th>
                        </tr>
                    </thead>

                    <tbody data-live-region="audit-rows">

                    <?php if (!empty($logs)): ?>

                        <?php foreach ($logs as $log): ?>

                            <tr>

                                <!-- USER -->
                                <td>
                                    <div class="audit-user">

                                        <div class="audit-avatar">
                                            <i class="bi bi-person-circle"></i>
                                        </div>

                                        <div>
                                            <div class="audit-user-name">
                                                <?= auditEscape($log['full_name'] ?? 'Pengguna tidak tersedia') ?>
                                            </div>

                                            <div class="audit-user-id">
                                                ID: <?= auditEscape($log['user_id'] ?? '-') ?>
                                            </div>
                                        </div>

                                    </div>
                                </td>

                                <!-- ACTION -->
                                <td>
                                    <span class="audit-action-badge <?= auditActionColor($log['action'] ?? '') ?>">
                                        <i class="bi <?= auditIcon($log['action'] ?? '') ?>"></i>
                                        <?= auditEscape(auditActionLabel($log['action'] ?? '')) ?>
                                    </span>
                                </td>

                                <!-- ENTITY -->
                                <td>
                                    <div class="audit-entity">
                                        <?= auditEscape($log['entity_type'] ?? '-') ?>
                                        <?= $log['entity_id'] !== null
                                            ? '#' . auditEscape($log['entity_id'])
                                            : '' ?>
                                    </div>
                                </td>

                                <!-- DETAILS -->
                                <td>
                                    <div class="audit-detail-text">
                                        <?= auditEscape($log['details'] ?: 'Tidak ada detail tambahan.') ?>
                                    </div>
                                </td>

                                <!-- TIME -->
                                <td>
                                    <div class="audit-time">
                                        <?= date('d M Y', strtotime($log['created_at'])) ?>

                                        <small>
                                            <?= date('H:i:s', strtotime($log['created_at'])) ?> WIB
                                        </small>
                                    </div>
                                </td>

                            </tr>

                        <?php endforeach; ?>

                    <?php else: ?>

                        <tr>
                            <td colspan="5">
                                <div class="audit-empty">
                                    <i class="bi bi-search"></i>
                                    <h5>Data tidak ditemukan</h5>
                                    <p>Tidak ada aktivitas yang sesuai dengan pencarian atau filter.</p>
                                </div>
                            </td>
                        </tr>

                    <?php endif; ?>

                    </tbody>
                </table>

            </div>

            <!-- PAGINATION -->
            <?php if ($filteredTotal > 0): ?>

                <div class="audit-pagination">

                    <div class="audit-pagination-info">
                        Menampilkan
                        <strong><?= $offset + 1 ?></strong>
                        -
                        <strong><?= min($offset + $limit, $filteredTotal) ?></strong>
                        dari
                        <strong><?= number_format($filteredTotal) ?></strong>
                        aktivitas
                    </div>

                    <?php if ($totalPages > 1): ?>

                        <nav aria-label="Audit pagination">
                            <ul class="pagination mb-0">

                                <li class="page-item <?= $page <= 1 ? 'disabled' : '' ?>">
                                    <a class="page-link"
                                       href="<?= $page > 1 ? auditEscape(auditPageURL($page - 1)) : '#' ?>">
                                        <i class="bi bi-chevron-left"></i>
                                    </a>
                                </li>

                                <?php
                                $startPage = max(1, $page - 2);
                                $endPage = min($totalPages, $page + 2);
                                ?>

                                <?php for ($i = $startPage; $i <= $endPage; $i++): ?>

                                    <li class="page-item <?= $i === $page ? 'active' : '' ?>">
                                        <a class="page-link"
                                           href="<?= auditEscape(auditPageURL($i)) ?>">
                                            <?= $i ?>
                                        </a>
                                    </li>

                                <?php endfor; ?>

                                <li class="page-item <?= $page >= $totalPages ? 'disabled' : '' ?>">
                                    <a class="page-link"
                                       href="<?= $page < $totalPages ? auditEscape(auditPageURL($page + 1)) : '#' ?>">
                                        <i class="bi bi-chevron-right"></i>
                                    </a>
                                </li>

                            </ul>
                        </nav>

                    <?php endif; ?>

                </div>

            <?php endif; ?>

        </section>

        <div class="text-center mt-4">
            <small class="text-secondary">
                <i class="bi bi-shield-check me-1"></i>
                JKNFlow Audit System &mdash; Riwayat aktivitas sistem
            </small>
        </div>

    </div>
</main>

<script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.8/dist/js/bootstrap.bundle.min.js"></script>
<script src="/JKNFlow/assets/js/admin-live.js" defer></script>

</body>
</html>
