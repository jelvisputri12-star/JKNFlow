
<?php
require_once __DIR__ . '/../includes/auth.php';
requireRole(['admin']);
require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../includes/request.php';

if (jknPostHasInvalidShape()) {
    http_response_code(400);
    exit('Format data permintaan tidak valid. Silakan muat ulang halaman.');
}

if (empty($_SESSION['csrf_token'])) {
    $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
}

$csrfToken = $_SESSION['csrf_token'];

// --------------------------------------------------
// AUDIT LOG
// --------------------------------------------------
function serviceAudit($pdo, $action, $entityId, $details)
{
    $stmt = $pdo->prepare("
        INSERT INTO audit_logs
        (user_id, action, entity_type, entity_id, details, created_at)
        VALUES (?, ?, ?, ?, ?, NOW())
    ");

    $stmt->execute([
        $_SESSION['user_id'],
        $action,
        'service',
        $entityId,
        $details
    ]);
}

function serviceOperatingHoursFromPost(): array
{
    $openingTime = trim((string)($_POST['opening_time'] ?? ''));
    $closingTime = trim((string)($_POST['closing_time'] ?? ''));

    if ($openingTime === '' && $closingTime === '') {
        return [null, null];
    }

    $validTime = '/^(?:[01][0-9]|2[0-3]):[0-5][0-9]$/';
    if (!preg_match($validTime, $openingTime) || !preg_match($validTime, $closingTime)) {
        throw new Exception('Isi jam buka dan jam tutup dengan format waktu yang valid.');
    }
    if ($openingTime >= $closingTime) {
        throw new Exception('Jam tutup harus lebih akhir daripada jam buka pada hari yang sama.');
    }

    return [$openingTime . ':00', $closingTime . ':00'];
}

// --------------------------------------------------
// PROSES FORM
// --------------------------------------------------
if ($_SERVER['REQUEST_METHOD'] === 'POST') {

    $submittedToken = $_POST['csrf_token'] ?? '';
    if (!is_string($submittedToken) || !hash_equals($csrfToken, $submittedToken)) {
        http_response_code(403);
        exit('Permintaan tidak valid. Silakan refresh halaman.');
    }

    $action = $_POST['action'] ?? '';

    try {

        // TAMBAH LAYANAN
        if ($action === 'create') {

            $name = trim($_POST['name'] ?? '');
            $prefix = strtoupper(trim($_POST['prefix'] ?? ''));
            $description = trim($_POST['description'] ?? '');
            $limitInput = trim((string)($_POST['daily_queue_limit'] ?? ''));
            $dailyQueueLimit = null;
            if ($limitInput !== '') {
                $dailyQueueLimit = filter_var($limitInput, FILTER_VALIDATE_INT);
                if ($dailyQueueLimit === false || $dailyQueueLimit < 1 || $dailyQueueLimit > 5000) {
                    throw new Exception('Batas antrean harian harus berupa angka 1 sampai 5000, atau dikosongkan untuk tanpa batas.');
                }
            }
            [$openingTime, $closingTime] = serviceOperatingHoursFromPost();

            if ($name === '' || $prefix === '') {
                throw new Exception('Nama dan prefix layanan wajib diisi.');
            }

            if (!preg_match('/^[A-Z0-9]{1,5}$/', $prefix)) {
                throw new Exception(
                    'Prefix hanya boleh berisi 1-5 huruf atau angka.'
                );
            }

            $check = $pdo->prepare("
                SELECT id FROM services
                WHERE name = ? OR prefix = ?
                LIMIT 1
            ");
            $check->execute([$name, $prefix]);

            if ($check->fetch()) {
                throw new Exception(
                    'Nama atau prefix layanan sudah digunakan.'
                );
            }

            // Simpan layanan dan audit dalam satu transaksi.
            $pdo->beginTransaction();

            $stmt = $pdo->prepare("
                INSERT INTO services
                (name, prefix, description, daily_queue_limit, opening_time, closing_time, is_active, created_at, updated_at)
                VALUES (?, ?, ?, ?, ?, ?, 1, NOW(), NOW())
            ");

            $stmt->execute([
                $name,
                $prefix,
                $description,
                $dailyQueueLimit,
                $openingTime,
                $closingTime
            ]);

            $newId = (int)$pdo->lastInsertId();

            serviceAudit(
                $pdo,
                'create_service',
                $newId,
                'Admin menambahkan layanan baru. Nama: ' . $name
                . '; prefix: ' . $prefix
                . '; deskripsi: ' . ($description !== '' ? $description : 'tidak ada')
                . '; batas antrean harian: ' . ($dailyQueueLimit === null ? 'tanpa batas' : $dailyQueueLimit)
                . '; jam operasional: ' . ($openingTime === null ? 'tanpa batas waktu' : substr($openingTime, 0, 5) . '-' . substr($closingTime, 0, 5) . ' WIB')
                . '; status: aktif.'
            );

            $pdo->commit();

            $_SESSION['flash_message'] = 'Layanan berhasil ditambahkan.';
            $_SESSION['flash_type'] = 'success';

            header('Location: services.php');
            exit;
        }

        // EDIT LAYANAN
        elseif ($action === 'update') {

            $serviceId = (int)($_POST['service_id'] ?? 0);
            $name = trim($_POST['name'] ?? '');
            $prefix = strtoupper(trim($_POST['prefix'] ?? ''));
            $description = trim($_POST['description'] ?? '');
            $limitInput = trim((string)($_POST['daily_queue_limit'] ?? ''));
            $dailyQueueLimit = null;
            if ($limitInput !== '') {
                $dailyQueueLimit = filter_var($limitInput, FILTER_VALIDATE_INT);
                if ($dailyQueueLimit === false || $dailyQueueLimit < 1 || $dailyQueueLimit > 5000) {
                    throw new Exception('Batas antrean harian harus berupa angka 1 sampai 5000, atau dikosongkan untuk tanpa batas.');
                }
            }
            [$openingTime, $closingTime] = serviceOperatingHoursFromPost();

            if ($serviceId <= 0 || $name === '' || $prefix === '') {
                throw new Exception('Data layanan tidak lengkap.');
            }

            if (!preg_match('/^[A-Z0-9]{1,5}$/', $prefix)) {
                throw new Exception(
                    'Prefix hanya boleh berisi 1-5 huruf atau angka.'
                );
            }

            $check = $pdo->prepare("
                SELECT id
                FROM services
                WHERE (name = ? OR prefix = ?)
                AND id <> ?
                LIMIT 1
            ");
            $check->execute([$name, $prefix, $serviceId]);

            if ($check->fetch()) {
                throw new Exception(
                    'Nama atau prefix telah digunakan layanan lain.'
                );
            }

            $checkService = $pdo->prepare("
                SELECT id, name, prefix, description, daily_queue_limit, opening_time, closing_time
                FROM services
                WHERE id = ?
                LIMIT 1
            ");
            $checkService->execute([$serviceId]);
            $existing = $checkService->fetch();

            if (!$existing) {
                throw new Exception('Layanan tidak ditemukan.');
            }

            $pdo->beginTransaction();

            $stmt = $pdo->prepare("
                UPDATE services
                SET name = ?,
                    prefix = ?,
                    description = ?,
                    daily_queue_limit = ?,
                    opening_time = ?,
                    closing_time = ?,
                    updated_at = NOW()
                WHERE id = ?
            ");

            $stmt->execute([
                $name,
                $prefix,
                $description,
                $dailyQueueLimit,
                $openingTime,
                $closingTime,
                $serviceId
            ]);

            serviceAudit(
                $pdo,
                'update_service',
                $serviceId,
                'Admin memperbarui layanan ID #' . $serviceId . '. '
                . 'Nama: "' . $existing['name'] . '" menjadi "' . $name . '"; '
                . 'prefix: "' . $existing['prefix'] . '" menjadi "' . $prefix . '"; '
                . 'deskripsi: "' . ($existing['description'] ?? '') . '" menjadi "'
                . $description . '"; batas antrean harian: '
                . ($existing['daily_queue_limit'] === null ? 'tanpa batas' : $existing['daily_queue_limit'])
                . ' menjadi ' . ($dailyQueueLimit === null ? 'tanpa batas' : $dailyQueueLimit) . '.'
                . ' Jam operasional: '
                . (($existing['opening_time'] ?? null) === null ? 'tanpa batas waktu' : substr($existing['opening_time'], 0, 5) . '-' . substr($existing['closing_time'], 0, 5) . ' WIB')
                . ' menjadi ' . ($openingTime === null ? 'tanpa batas waktu' : substr($openingTime, 0, 5) . '-' . substr($closingTime, 0, 5) . ' WIB') . '.'
            );

            $pdo->commit();

            $_SESSION['flash_message'] = 'Layanan berhasil diperbarui.';
            $_SESSION['flash_type'] = 'success';

            header('Location: services.php');
            exit;
        }

        // AKTIF / NONAKTIF
        elseif ($action === 'toggle') {

            $serviceId = (int)($_POST['service_id'] ?? 0);

            $stmt = $pdo->prepare("
                SELECT id, name, prefix, is_active
                FROM services
                WHERE id = ?
                LIMIT 1
            ");
            $stmt->execute([$serviceId]);
            $service = $stmt->fetch();

            if (!$service) {
                throw new Exception('Layanan tidak ditemukan.');
            }

            $newStatus = $service['is_active'] ? 0 : 1;

            $pdo->beginTransaction();

            $stmt = $pdo->prepare("
                UPDATE services
                SET is_active = ?,
                    updated_at = NOW()
                WHERE id = ?
            ");
            $stmt->execute([$newStatus, $serviceId]);

            serviceAudit(
                $pdo,
                $newStatus ? 'activate_service' : 'deactivate_service',
                $serviceId,
                'Admin mengubah status layanan "' . $service['name']
                . '" (' . $service['prefix'] . ') dari '
                . ($service['is_active'] ? 'aktif' : 'nonaktif')
                . ' menjadi ' . ($newStatus ? 'aktif' : 'nonaktif') . '.'
            );

            $pdo->commit();

            $_SESSION['flash_message'] = $newStatus
                ? 'Layanan berhasil diaktifkan.'
                : 'Layanan berhasil dinonaktifkan.';

            $_SESSION['flash_type'] = 'success';

            header('Location: services.php');
            exit;
        }

        else {
            throw new Exception('Aksi tidak dikenal.');
        }

    } catch (Throwable $e) {

        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }

        error_log('JKNFlow service management error: ' . $e->getMessage());

        $_SESSION['flash_message'] = $e->getMessage();
        $_SESSION['flash_type'] = 'danger';

        header('Location: services.php');
        exit;
    }
}

// --------------------------------------------------
// FLASH MESSAGE
// --------------------------------------------------
$message = '';
$messageType = 'success';

if (isset($_SESSION['flash_message'])) {

    $message = $_SESSION['flash_message'];
    $messageType = $_SESSION['flash_type'] ?? 'success';

    unset(
        $_SESSION['flash_message'],
        $_SESSION['flash_type']
    );
}

// --------------------------------------------------
// STATISTIK
// --------------------------------------------------
$totalServices = $pdo->query("
    SELECT COUNT(*) FROM services
")->fetchColumn();

$activeServices = $pdo->query("
    SELECT COUNT(*)
    FROM services
    WHERE is_active = 1
")->fetchColumn();

$inactiveServices = $pdo->query("
    SELECT COUNT(*)
    FROM services
    WHERE is_active = 0
")->fetchColumn();

// Jumlah antrean hari ini
$todayQueues = $pdo->query("
    SELECT COUNT(*)
    FROM queues
    WHERE queue_date = CURDATE()
")->fetchColumn();

// --------------------------------------------------
// FILTER
// --------------------------------------------------
$search = jknQueryString('search');
$statusFilter = jknQueryString('status', '', 10);

$sql = "
    SELECT
        s.id,
        s.name,
        s.prefix,
        s.description,
        s.daily_queue_limit,
        s.opening_time,
        s.closing_time,
        s.is_active,
        s.created_at,
        s.updated_at,
        (
            SELECT COUNT(*)
            FROM queues q
            WHERE q.service_id = s.id
            AND q.queue_date = CURDATE()
            AND q.status <> 'cancelled'
        ) AS today_count
    FROM services s
    WHERE 1 = 1
";

$params = [];

if ($search !== '') {
    $sql .= " AND (s.name LIKE ? OR s.prefix LIKE ?)";
    $params[] = '%' . $search . '%';
    $params[] = '%' . $search . '%';
}

if ($statusFilter !== '') {
    $sql .= " AND s.is_active = ?";
    $params[] = (int)$statusFilter;
}

$sql .= " ORDER BY s.created_at DESC";

$stmt = $pdo->prepare($sql);
$stmt->execute($params);
$services = $stmt->fetchAll();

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

            <a href="services.php" class="admin-nav-item active">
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
                    SERVICE ADMINISTRATION
                </span>
                <h1>Manajemen Layanan</h1>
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
        <section class="service-page-intro">

            <div class="service-intro-icon">
                <i class="bi bi-building-fill-gear"></i>
            </div>

            <div>
                <h2>Kelola layanan pelayanan</h2>
                <p>
                    Atur kategori pelayanan, prefix nomor antrean,
                    deskripsi, dan status layanan pada JKNFlow.
                </p>
            </div>

            
<div class="service-intro-visual" aria-hidden="true">

    <div class="service-visual-orbit service-orbit-one"></div>
    <div class="service-visual-orbit service-orbit-two"></div>

    <!-- KARTU KATALOG LAYANAN -->
    <div class="service-visual-card">

        <div class="service-visual-header">
            <div>
                <span class="service-visual-live"></span>
                SERVICE CATALOG
            </div>
            <i class="bi bi-grid-1x2-fill"></i>
        </div>

        <div class="service-visual-item">
            <div class="service-visual-item-icon service-icon-blue">
                <i class="bi bi-building"></i>
            </div>
            <div class="service-visual-item-info">
                <strong>Administrasi</strong>
                <small>Service A</small>
            </div>
            <span class="service-visual-prefix">A</span>
        </div>

        <div class="service-visual-item">
            <div class="service-visual-item-icon service-icon-teal">
                <i class="bi bi-info-circle"></i>
            </div>
            <div class="service-visual-item-info">
                <strong>Informasi</strong>
                <small>Service B</small>
            </div>
            <span class="service-visual-prefix">B</span>
        </div>

        <div class="service-visual-item">
            <div class="service-visual-item-icon service-icon-purple">
                <i class="bi bi-clipboard2-check"></i>
            </div>
            <div class="service-visual-item-info">
                <strong>Konsultasi Umum</strong>
                <small>Service C</small>
            </div>
            <span class="service-visual-prefix">C</span>
        </div>

    </div>

    <div class="service-visual-sparkle sparkle-service-one">
        <i class="bi bi-stars"></i>
    </div>

    <div class="service-visual-sparkle sparkle-service-two">
        <i class="bi bi-plus-circle-fill"></i>
    </div>

</div>

        </section>

        <!-- STATISTICS -->
        <section class="service-stat-grid" data-live-region="service-stats">

            <div class="service-stat-card">

                <div class="service-stat-icon sv-blue">
                    <i class="bi bi-building"></i>
                </div>

                <div>
                    <small>Total Layanan</small>
                    <h3><?= (int)$totalServices ?></h3>
                </div>

            </div>

            <div class="service-stat-card">

                <div class="service-stat-icon sv-green">
                    <i class="bi bi-check-circle"></i>
                </div>

                <div>
                    <small>Layanan Aktif</small>
                    <h3><?= (int)$activeServices ?></h3>
                </div>

            </div>

            <div class="service-stat-card">

                <div class="service-stat-icon sv-orange">
                    <i class="bi bi-pause-circle"></i>
                </div>

                <div>
                    <small>Layanan Nonaktif</small>
                    <h3><?= (int)$inactiveServices ?></h3>
                </div>

            </div>

            <div class="service-stat-card">

                <div class="service-stat-icon sv-purple">
                    <i class="bi bi-ticket-perforated"></i>
                </div>

                <div>
                    <small>Antrean Hari Ini</small>
                    <h3><?= (int)$todayQueues ?></h3>
                </div>

            </div>

        </section>

        <!-- MANAGEMENT PANEL -->
        <section class="service-management-panel">

            <div class="service-panel-heading">

                <div>
                    <h3>Daftar Layanan</h3>
                    <p>Pengaturan layanan yang tersedia dalam simulasi</p>
                </div>

                <button
                    type="button"
                    class="service-add-button"
                    data-bs-toggle="modal"
                    data-bs-target="#addServiceModal"
                >
                    <i class="bi bi-plus-lg"></i>
                    Tambah Layanan
                </button>

            </div>

            <?php if ($message): ?>

                <div class="alert alert-<?= htmlspecialchars($messageType) ?> service-alert">
                    <?= htmlspecialchars($message) ?>
                </div>

            <?php endif; ?>

            <!-- FILTER -->
            <form method="GET" class="service-filter-form">

                <div class="service-search-box">

                    <i class="bi bi-search"></i>

                    <input
                        type="text"
                        name="search"
                        value="<?= htmlspecialchars($search) ?>"
                        placeholder="Cari nama atau prefix layanan..."
                    >

                </div>

                <select name="status" class="service-filter-select">

                    <option value="">Semua Status</option>

                    <option
                        value="1"
                        <?= $statusFilter === '1' ? 'selected' : '' ?>
                    >
                        Aktif
                    </option>

                    <option
                        value="0"
                        <?= $statusFilter === '0' ? 'selected' : '' ?>
                    >
                        Nonaktif
                    </option>

                </select>

                <button type="submit" class="service-filter-button">
                    Filter
                </button>

                <a href="services.php" class="service-reset-button">
                    Reset
                </a>

            </form>

            <!-- TABLE -->
            <div class="admin-table-wrapper">

                <table class="admin-table service-table">

                    <thead>

                        <tr>
                            <th>Layanan</th>
                            <th>Prefix</th>
                            <th>Deskripsi</th>
                            <th>Kuota Hari Ini</th>
                            <th>Jam Operasional</th>
                            <th>Status</th>
                            <th>Aksi</th>
                        </tr>

                    </thead>

                    <tbody data-live-region="service-rows">

                    <?php if (empty($services)): ?>

                        <tr>
                            <td colspan="7">

                                <div class="admin-empty">
                                    <i class="bi bi-building-x"></i>
                                    <span>Layanan tidak ditemukan.</span>
                                </div>

                            </td>
                        </tr>

                    <?php else: ?>

                        <?php foreach ($services as $service): ?>

                            <tr>

                                <td>

                                    <div class="service-table-profile">

                                        <div class="service-table-icon">
                                            <i class="bi bi-building"></i>
                                        </div>

                                        <strong>
                                            <?= htmlspecialchars($service['name']) ?>
                                        </strong>

                                    </div>

                                </td>

                                <td>

                                    <span class="service-prefix-badge">
                                        <?= htmlspecialchars($service['prefix']) ?>
                                    </span>

                                </td>

                                <td>

                                    <div class="service-description-cell">
                                        <?= htmlspecialchars(
                                            $service['description'] ?: 'Tidak ada deskripsi'
                                        ) ?>
                                    </div>

                                </td>

                                <td>

                                    <span class="service-queue-count">
                                        <i class="bi bi-ticket-perforated"></i>
                                        <?= (int)$service['today_count'] ?>
                                        / <?= $service['daily_queue_limit'] === null
                                            ? '∞'
                                            : (int)$service['daily_queue_limit'] ?>
                                    </span>

                                </td>

                                <td>
                                    <span class="service-description-cell">
                                        <?= $service['opening_time'] === null
                                            ? 'Tanpa batas waktu'
                                            : htmlspecialchars(substr($service['opening_time'], 0, 5) . '–' . substr($service['closing_time'], 0, 5) . ' WIB') ?>
                                    </span>
                                </td>

                                <td>

                                    <?php if ($service['is_active']): ?>

                                        <span class="service-active-status">
                                            <span></span>
                                            Aktif
                                        </span>

                                    <?php else: ?>

                                        <span class="service-inactive-status">
                                            <span></span>
                                            Nonaktif
                                        </span>

                                    <?php endif; ?>

                                </td>

                                <td>

                                    <div class="service-action-buttons">

                                        <button
                                            type="button"
                                            class="service-action-edit"
                                            title="Edit layanan"
                                            data-bs-toggle="modal"
                                            data-bs-target="#editServiceModal"
                                            data-id="<?= (int)$service['id'] ?>"
                                            data-name="<?= htmlspecialchars($service['name'], ENT_QUOTES) ?>"
                                            data-prefix="<?= htmlspecialchars($service['prefix'], ENT_QUOTES) ?>"
                                            data-description="<?= htmlspecialchars($service['description'] ?? '', ENT_QUOTES) ?>"
                                            data-daily-queue-limit="<?= $service['daily_queue_limit'] === null ? '' : (int)$service['daily_queue_limit'] ?>"
                                            data-opening-time="<?= $service['opening_time'] === null ? '' : htmlspecialchars(substr($service['opening_time'], 0, 5), ENT_QUOTES) ?>"
                                            data-closing-time="<?= $service['closing_time'] === null ? '' : htmlspecialchars(substr($service['closing_time'], 0, 5), ENT_QUOTES) ?>"
                                        >

                                            <i class="bi bi-pencil-square"></i>

                                        </button>

                                        <form method="POST" class="service-toggle-form">

                                            <input
                                                type="hidden"
                                                name="csrf_token"
                                                value="<?= htmlspecialchars($csrfToken) ?>"
                                            >

                                            <input
                                                type="hidden"
                                                name="action"
                                                value="toggle"
                                            >

                                            <input
                                                type="hidden"
                                                name="service_id"
                                                value="<?= (int)$service['id'] ?>"
                                            >

                                            <button
                                                type="button"
                                                class="<?= $service['is_active']
                                                    ? 'service-action-disable'
                                                    : 'service-action-enable' ?>"
                                                title="<?= $service['is_active']
                                                    ? 'Nonaktifkan layanan'
                                                    : 'Aktifkan layanan' ?>"
                                                data-bs-toggle="modal"
                                                data-bs-target="#serviceStatusModal"
                                                data-service-toggle
                                                data-service-name="<?= htmlspecialchars($service['name'], ENT_QUOTES, 'UTF-8') ?>"
                                                data-next-status="<?= $service['is_active'] ? 'nonaktif' : 'aktif' ?>"
                                            >

                                                <i class="bi <?= $service['is_active']
                                                    ? 'bi-pause-circle'
                                                    : 'bi-play-circle' ?>"></i>

                                            </button>

                                        </form>

                                    </div>

                                </td>

                            </tr>

                        <?php endforeach; ?>

                    <?php endif; ?>

                    </tbody>

                </table>

            </div>

            <div class="service-table-footer">

                <span>
                    Menampilkan <?= count($services) ?> layanan
                </span>

                <span>
                    JKNFlow Service Management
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

<!-- MODAL TAMBAH LAYANAN -->
<div class="modal fade" id="addServiceModal" tabindex="-1">

    <div class="modal-dialog modal-dialog-centered">

        <div class="modal-content service-modal-content">

            <div class="modal-header service-modal-header">

                <div>
                    <span class="service-modal-eyebrow">
                        SERVICE MANAGEMENT
                    </span>
                    <h5 class="modal-title">Tambah Layanan</h5>
                </div>

                <button
                    type="button"
                    class="btn-close"
                    data-bs-dismiss="modal"
                ></button>

            </div>

            <form method="POST">

                <div class="modal-body">

                    <input
                        type="hidden"
                        name="csrf_token"
                        value="<?= htmlspecialchars($csrfToken) ?>"
                    >

                    <input
                        type="hidden"
                        name="action"
                        value="create"
                    >

                    <div class="service-form-group">

                        <label>Nama Layanan</label>

                        <input
                            type="text"
                            name="name"
                            class="form-control"
                            placeholder="Contoh: Administrasi"
                            required
                        >

                    </div>

                    <div class="service-form-group">

                        <label>Prefix Antrean</label>

                        <input
                            type="text"
                            name="prefix"
                            class="form-control service-prefix-input"
                            placeholder="Contoh: A"
                            maxlength="5"
                            pattern="[A-Za-z0-9]{1,5}"
                            required
                        >

                        <small>
                            Maksimal 5 huruf atau angka. Prefix akan otomatis
                            dikonversi menjadi huruf kapital.
                        </small>

                    </div>

                    <div class="service-form-group">

                        <label>Batas Antrean per Hari</label>

                        <input
                            type="number"
                            name="daily_queue_limit"
                            class="form-control"
                            min="1"
                            max="5000"
                            step="1"
                            placeholder="Kosongkan untuk tanpa batas"
                        >

                        <small>Kuota berlaku untuk pendaftaran aktif dalam satu hari. Antrean yang dibatalkan tidak memakai kuota.</small>

                    </div>

                    <div class="service-form-group">

                        <label>Jam Operasional Harian (WIB)</label>
                        <div class="d-flex gap-2">
                            <input type="time" name="opening_time" class="form-control" aria-label="Jam buka layanan">
                            <input type="time" name="closing_time" class="form-control" aria-label="Jam tutup layanan">
                        </div>
                        <small>Isi kedua jam atau kosongkan keduanya untuk tanpa batas waktu. Jam tutup harus setelah jam buka.</small>

                    </div>

                    <div class="service-form-group">

                        <label>Deskripsi</label>

                        <textarea
                            name="description"
                            class="form-control"
                            rows="4"
                            placeholder="Jelaskan fungsi layanan..."
                        ></textarea>

                    </div>

                </div>

                <div class="modal-footer service-modal-footer">

                    <button
                        type="button"
                        class="service-cancel-button"
                        data-bs-dismiss="modal"
                    >
                        Batal
                    </button>

                    <button type="submit" class="service-save-button">

                        <i class="bi bi-check2-circle"></i>
                        Simpan Layanan

                    </button>

                </div>

            </form>

        </div>

    </div>

</div>

<!-- MODAL EDIT LAYANAN -->
<div class="modal fade" id="editServiceModal" tabindex="-1">

    <div class="modal-dialog modal-dialog-centered">

        <div class="modal-content service-modal-content">

            <div class="modal-header service-modal-header">

                <div>
                    <span class="service-modal-eyebrow">
                        SERVICE MANAGEMENT
                    </span>
                    <h5 class="modal-title">Edit Layanan</h5>
                </div>

                <button
                    type="button"
                    class="btn-close"
                    data-bs-dismiss="modal"
                ></button>

            </div>

            <form method="POST">

                <div class="modal-body">

                    <input
                        type="hidden"
                        name="csrf_token"
                        value="<?= htmlspecialchars($csrfToken) ?>"
                    >

                    <input
                        type="hidden"
                        name="action"
                        value="update"
                    >

                    <input
                        type="hidden"
                        name="service_id"
                        id="editServiceId"
                    >

                    <div class="service-form-group">

                        <label>Nama Layanan</label>

                        <input
                            type="text"
                            name="name"
                            id="editServiceName"
                            class="form-control"
                            required
                        >

                    </div>

                    <div class="service-form-group">

                        <label>Prefix Antrean</label>

                        <input
                            type="text"
                            name="prefix"
                            id="editServicePrefix"
                            class="form-control service-prefix-input"
                            maxlength="5"
                            pattern="[A-Za-z0-9]{1,5}"
                            required
                        >

                    </div>

                    <div class="service-form-group">

                        <label>Batas Antrean per Hari</label>

                        <input
                            type="number"
                            name="daily_queue_limit"
                            id="editServiceDailyQueueLimit"
                            class="form-control"
                            min="1"
                            max="5000"
                            step="1"
                            placeholder="Kosongkan untuk tanpa batas"
                        >

                        <small>Kosongkan untuk tanpa batas. Kuota berlaku untuk pendaftaran aktif hari ini.</small>

                    </div>

                    <div class="service-form-group">

                        <label>Jam Operasional Harian (WIB)</label>
                        <div class="d-flex gap-2">
                            <input type="time" name="opening_time" id="editServiceOpeningTime" class="form-control" aria-label="Jam buka layanan">
                            <input type="time" name="closing_time" id="editServiceClosingTime" class="form-control" aria-label="Jam tutup layanan">
                        </div>
                        <small>Isi kedua jam atau kosongkan keduanya untuk tanpa batas waktu. Jam tutup harus setelah jam buka.</small>

                    </div>

                    <div class="service-form-group">

                        <label>Deskripsi</label>

                        <textarea
                            name="description"
                            id="editServiceDescription"
                            class="form-control"
                            rows="4"
                        ></textarea>

                    </div>

                </div>

                <div class="modal-footer service-modal-footer">

                    <button
                        type="button"
                        class="service-cancel-button"
                        data-bs-dismiss="modal"
                    >
                        Batal
                    </button>

                    <button type="submit" class="service-save-button">

                        <i class="bi bi-save"></i>
                        Simpan Perubahan

                    </button>

                </div>

            </form>

        </div>

    </div>

</div>

<style>
/* JKNFlow custom confirmation modal: styling is kept in this page
   so no separate style.css edit is required for this feature. */
.service-status-modal .modal-dialog { max-width: 460px; }
.service-status-modal .modal-content {
    border: 0; border-radius: 23px; overflow: hidden; background: #fff;
    box-shadow: 0 25px 70px rgba(26,54,93,.20);
}
.service-status-modal .modal-body { position: relative; padding: 35px 32px 28px; }
.service-status-close { position: absolute; top: 21px; right: 21px; opacity: .45; }
.service-status-modal-icon {
    width: 64px; height: 64px; display: flex; align-items: center;
    justify-content: center; border-radius: 19px; font-size: 27px; margin-bottom: 22px;
}
.service-status-modal-icon.is-danger { background: #FFF0EF; color: #DC6262; }
.service-status-modal-icon.is-success { background: #E5F8EF; color: #16A085; }
.service-status-eyebrow {
    display: block; color: #8B9CB1; font-size: 9px; font-weight: 800;
    letter-spacing: 1.2px; margin-bottom: 8px;
}
.service-status-modal h5 {
    color: #263B56; font-size: 20px; font-weight: 800;
    letter-spacing: -.4px; margin: 0 0 10px;
}
.service-status-description { color: #8392A6; font-size: 11px; line-height: 1.8; margin-bottom: 22px; }
.service-status-preview {
    display: flex; align-items: center; gap: 11px; padding: 15px;
    background: #F7FAFE; border: 1px solid #EAF0F7; border-radius: 14px; margin-bottom: 15px;
}
.service-status-preview-icon {
    width: 42px; height: 42px; min-width: 42px; display: flex;
    align-items: center; justify-content: center; border-radius: 12px;
    background: #EAF4FF; color: #1677C8; font-size: 17px;
}
.service-status-preview-info { flex: 1; min-width: 0; }
.service-status-preview-info small {
    display: block; color: #94A3B8; font-size: 8px;
    font-weight: 800; letter-spacing: .6px; margin-bottom: 5px;
}
.service-status-preview-info strong {
    display: block; color: #33465E; font-size: 11px;
    font-weight: 800; overflow-wrap: anywhere;
}
.service-status-target {
    display: inline-flex; align-items: center; justify-content: center;
    padding: 7px 9px; border-radius: 7px; font-size: 8px;
    font-weight: 800; letter-spacing: .4px; white-space: nowrap;
}
.service-status-target.is-danger { background: #FFF0EF; color: #D45D5D; }
.service-status-target.is-success { background: #E5F8EF; color: #159779; }
.service-status-note {
    display: flex; align-items: flex-start; gap: 10px; padding: 13px 14px;
    border-radius: 12px; background: #F0F6FD; border: 1px solid #E2EDF8; margin-bottom: 25px;
}
.service-status-note > i { color: #2584D5; font-size: 14px; margin-top: 2px; }
.service-status-note p { color: #71859D; font-size: 9px; line-height: 1.8; margin: 0; }
.service-status-actions { display: flex; align-items: center; justify-content: flex-end; gap: 10px; }
.service-status-cancel, .service-status-confirm {
    display: inline-flex; align-items: center; justify-content: center; gap: 8px;
    padding: 11px 17px; border-radius: 10px; font-size: 10px;
    font-weight: 700; transition: .2s ease;
}
.service-status-cancel { border: 1px solid #E4EAF2; background: #fff; color: #75859A; }
.service-status-cancel:hover { background: #F5F8FC; }
.service-status-confirm { border: 0; color: #fff; }
.service-status-confirm.is-danger { background: #D95E5E; box-shadow: 0 6px 15px rgba(217,94,94,.17); }
.service-status-confirm.is-danger:hover { background: #C94C4C; transform: translateY(-1px); }
.service-status-confirm.is-success { background: #159A83; box-shadow: 0 6px 15px rgba(21,154,131,.17); }
.service-status-confirm.is-success:hover { background: #10836F; transform: translateY(-1px); }
@media (max-width: 480px) {
    .service-status-modal .modal-body { padding: 29px 21px 23px; }
    .service-status-modal h5 { font-size: 18px; }
    .service-status-preview { flex-wrap: wrap; }
    .service-status-target { margin-left: 53px; }
    .service-status-actions > button { flex: 1; }
}
</style>

<!-- CUSTOM SERVICE STATUS CONFIRMATION -->
<div
    class="modal fade service-status-modal"
    id="serviceStatusModal"
    tabindex="-1"
    aria-labelledby="serviceStatusTitle"
    aria-hidden="true"
>
    <div class="modal-dialog modal-dialog-centered">

        <div class="modal-content">

            <div class="modal-body">

                <button
                    type="button"
                    class="btn-close service-status-close"
                    data-bs-dismiss="modal"
                    aria-label="Tutup"
                ></button>

                <div
                    class="service-status-modal-icon is-danger"
                    id="serviceStatusIcon"
                >
                    <i class="bi bi-pause-circle-fill"></i>
                </div>

                <span class="service-status-eyebrow">
                    SERVICE MANAGEMENT
                </span>

                <h5 id="serviceStatusTitle">Nonaktifkan layanan?</h5>

                <p
                    class="service-status-description"
                    id="serviceStatusDescription"
                >
                    Apakah kamu yakin ingin menonaktifkan layanan ini?
                </p>

                <div class="service-status-preview">

                    <div class="service-status-preview-icon">
                        <i class="bi bi-building"></i>
                    </div>

                    <div class="service-status-preview-info">
                        <small>NAMA LAYANAN</small>
                        <strong id="serviceStatusName">-</strong>
                    </div>

                    <span
                        class="service-status-target is-danger"
                        id="serviceStatusTarget"
                    >
                        NONAKTIF
                    </span>

                </div>

                <div class="service-status-note">
                    <i class="bi bi-info-circle-fill"></i>
                    <p id="serviceStatusNote">
                        Perubahan status tidak menghapus data layanan
                        maupun riwayat antrean yang sudah tersimpan.
                    </p>
                </div>

                <div class="service-status-actions">

                    <button
                        type="button"
                        class="service-status-cancel"
                        data-bs-dismiss="modal"
                    >
                        Batal
                    </button>

                    <button
                        type="button"
                        class="service-status-confirm is-danger"
                        id="confirmServiceStatus"
                    >
                        <i class="bi bi-pause-circle"></i>
                        <span>Ya, nonaktifkan</span>
                    </button>

                </div>

            </div>

        </div>

    </div>
</div>

<script>
// ================================================
// EDIT SERVICE MODAL
// ================================================
const editServiceModal = document.getElementById('editServiceModal');

if (editServiceModal) {
    editServiceModal.addEventListener('show.bs.modal', function (event) {
        const button = event.relatedTarget;

        document.getElementById('editServiceId').value =
            button.getAttribute('data-id');

        document.getElementById('editServiceName').value =
            button.getAttribute('data-name');

        document.getElementById('editServicePrefix').value =
            button.getAttribute('data-prefix');

        document.getElementById('editServiceDescription').value =
            button.getAttribute('data-description');

        document.getElementById('editServiceDailyQueueLimit').value =
            button.getAttribute('data-daily-queue-limit') || '';

        document.getElementById('editServiceOpeningTime').value =
            button.getAttribute('data-opening-time') || '';

        document.getElementById('editServiceClosingTime').value =
            button.getAttribute('data-closing-time') || '';
    });
}

// ================================================
// CUSTOM SERVICE STATUS MODAL
// ================================================
const serviceStatusModal = document.getElementById('serviceStatusModal');
const confirmServiceStatus = document.getElementById('confirmServiceStatus');

let selectedServiceForm = null;

if (serviceStatusModal) {
    serviceStatusModal.addEventListener('show.bs.modal', function (event) {
        const button = event.relatedTarget;
        selectedServiceForm = button.closest('form');

        const serviceName = button.getAttribute('data-service-name') || 'Layanan';
        const nextStatus = button.getAttribute('data-next-status');

        const modalIcon = document.getElementById('serviceStatusIcon');
        const modalTitle = document.getElementById('serviceStatusTitle');
        const modalDescription = document.getElementById('serviceStatusDescription');
        const modalName = document.getElementById('serviceStatusName');
        const modalTarget = document.getElementById('serviceStatusTarget');
        const modalNote = document.getElementById('serviceStatusNote');

        modalName.textContent = serviceName;

        if (nextStatus === 'nonaktif') {
            modalIcon.className = 'service-status-modal-icon is-danger';
            modalIcon.innerHTML = '<i class="bi bi-pause-circle-fill"></i>';
            modalTitle.textContent = 'Nonaktifkan layanan?';
            modalDescription.textContent =
                'Apakah kamu yakin ingin menonaktifkan layanan ini?';
            modalTarget.textContent = 'NONAKTIF';
            modalTarget.className = 'service-status-target is-danger';
            modalNote.textContent =
                'Layanan akan ditandai nonaktif. Data layanan dan riwayat antrean yang sudah tersimpan tidak akan dihapus.';
            confirmServiceStatus.className = 'service-status-confirm is-danger';
            confirmServiceStatus.innerHTML =
                '<i class="bi bi-pause-circle"></i><span>Ya, nonaktifkan</span>';
        } else {
            modalIcon.className = 'service-status-modal-icon is-success';
            modalIcon.innerHTML = '<i class="bi bi-play-circle-fill"></i>';
            modalTitle.textContent = 'Aktifkan kembali layanan?';
            modalDescription.textContent =
                'Apakah kamu ingin mengaktifkan kembali layanan ini?';
            modalTarget.textContent = 'AKTIF';
            modalTarget.className = 'service-status-target is-success';
            modalNote.textContent =
                'Layanan akan kembali berstatus aktif dan dapat digunakan sesuai aturan pendaftaran antrean JKNFlow.';
            confirmServiceStatus.className = 'service-status-confirm is-success';
            confirmServiceStatus.innerHTML =
                '<i class="bi bi-check-circle-fill"></i><span>Ya, aktifkan</span>';
        }
    });
}

// Submit form hanya setelah Admin menekan tombol konfirmasi.
if (confirmServiceStatus) {
    confirmServiceStatus.addEventListener('click', function () {
        if (!selectedServiceForm) return;

        const formToSubmit = selectedServiceForm;
        selectedServiceForm = null;

        formToSubmit.requestSubmit();
    });
}
</script>

<?php require_once __DIR__ . '/../includes/footer.php'; ?>
