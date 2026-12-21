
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
$message = '';
$messageType = 'success';

// Helper untuk audit log
function writeUserAudit($pdo, $action, $entityId, $details)
{
    $stmt = $pdo->prepare("
        INSERT INTO audit_logs
        (user_id, action, entity_type, entity_id, details, created_at)
        VALUES (?, ?, ?, ?, ?, NOW())
    ");

    $stmt->execute([
        $_SESSION['user_id'],
        $action,
        'user',
        $entityId,
        $details
    ]);
}

// Proses form
if ($_SERVER['REQUEST_METHOD'] === 'POST') {

    $submittedToken = $_POST['csrf_token'] ?? '';
    if (!is_string($submittedToken) || !hash_equals($csrfToken, $submittedToken)) {
        http_response_code(403);
        exit('Permintaan tidak valid. Silakan refresh halaman.');
    }

    $action = $_POST['action'] ?? '';

    try {

        // TAMBAH PENGGUNA
        if ($action === 'create') {

            $fullName = trim($_POST['full_name'] ?? '');
            $email = strtolower(trim($_POST['email'] ?? ''));
            $password = $_POST['password'] ?? '';
            $roleId = (int)($_POST['role_id'] ?? 0);

            if ($fullName === '' || $email === '' || $password === '') {
                throw new Exception('Semua data wajib diisi.');
            }

            if (strlen($fullName) > 100 || strlen($email) > 150 || strlen($password) > 4096) {
                throw new Exception('Nama, email, atau password melebihi batas panjang yang diperbolehkan.');
            }

            if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
                throw new Exception('Format email tidak valid.');
            }

            if (strlen($password) < 8) {
                throw new Exception('Password minimal 8 karakter.');
            }

            // Admin tidak boleh membuat akun admin melalui form ini
            $roleStmt = $pdo->prepare("
                SELECT id, name
                FROM roles
                WHERE id = ?
                AND name IN ('officer', 'participant')
            ");
            $roleStmt->execute([$roleId]);
            $role = $roleStmt->fetch();

            if (!$role) {
                throw new Exception('Role yang dipilih tidak valid.');
            }

            $checkEmail = $pdo->prepare("
                SELECT id
                FROM users
                WHERE LOWER(email) = LOWER(?)
                LIMIT 1
            ");
            $checkEmail->execute([$email]);

            if ($checkEmail->fetch()) {
                throw new Exception('Email sudah digunakan.');
            }

            $hashedPassword = password_hash(
                $password,
                PASSWORD_DEFAULT
            );

            // Simpan data dan audit dalam satu transaksi agar keduanya konsisten.
            $pdo->beginTransaction();

            $stmt = $pdo->prepare("
                INSERT INTO users
                (role_id, full_name, email, password, is_active)
                VALUES (?, ?, ?, ?, 1)
            ");

            $stmt->execute([
                $roleId,
                $fullName,
                $email,
                $hashedPassword
            ]);

            $newUserId = (int)$pdo->lastInsertId();

            writeUserAudit(
                $pdo,
                'create_user',
                $newUserId,
                'Admin menambahkan akun baru. Nama: ' . $fullName
                . '; email: ' . $email
                . '; role: ' . $role['name']
                . '; status: aktif.'
            );

            $pdo->commit();

            $_SESSION['flash_message'] = 'Pengguna berhasil ditambahkan.';
            $_SESSION['flash_type'] = 'success';

            header('Location: users.php');
            exit;
        }

        // EDIT PENGGUNA
        elseif ($action === 'update') {

            $userId = (int)($_POST['user_id'] ?? 0);
            $fullName = trim($_POST['full_name'] ?? '');
            $email = strtolower(trim($_POST['email'] ?? ''));
            $roleId = (int)($_POST['role_id'] ?? 0);
            $newPassword = $_POST['password'] ?? '';

            if ($userId <= 0 || $fullName === '' || $email === '') {
                throw new Exception('Data pengguna tidak lengkap.');
            }

            if (strlen($fullName) > 100 || strlen($email) > 150 || strlen($newPassword) > 4096) {
                throw new Exception('Nama, email, atau password melebihi batas panjang yang diperbolehkan.');
            }

            if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
                throw new Exception('Format email tidak valid.');
            }

            if ($userId === (int)$_SESSION['user_id']) {
                throw new Exception(
                    'Akun Admin yang sedang login tidak dapat diubah melalui halaman ini.'
                );
            }

            $roleStmt = $pdo->prepare("
                SELECT id, name
                FROM roles
                WHERE id = ?
                AND name IN ('officer', 'participant')
            ");
            $roleStmt->execute([$roleId]);
            $role = $roleStmt->fetch();

            if (!$role) {
                throw new Exception('Role yang dipilih tidak valid.');
            }

            $checkEmail = $pdo->prepare("
                SELECT id
                FROM users
                WHERE LOWER(email) = LOWER(?)
                AND id <> ?
                LIMIT 1
            ");
            $checkEmail->execute([$email, $userId]);

            if ($checkEmail->fetch()) {
                throw new Exception('Email sudah digunakan akun lain.');
            }

            $checkUser = $pdo->prepare("
                SELECT
                    u.id,
                    u.full_name,
                    u.email,
                    u.role_id,
                    r.name AS role_name
                FROM users u
                JOIN roles r ON u.role_id = r.id
                WHERE u.id = ?
                LIMIT 1
            ");
            $checkUser->execute([$userId]);
            $existingUser = $checkUser->fetch();

            if (!$existingUser) {
                throw new Exception('Pengguna tidak ditemukan.');
            }

            if ($newPassword !== '' && strlen($newPassword) < 8) {
                throw new Exception('Password baru minimal 8 karakter.');
            }

            // Perubahan akun dan catatan audit harus berhasil bersama-sama.
            $pdo->beginTransaction();

            if ($newPassword !== '') {

                $hashedPassword = password_hash(
                    $newPassword,
                    PASSWORD_DEFAULT
                );

                $stmt = $pdo->prepare("
                    UPDATE users
                    SET full_name = ?,
                        email = ?,
                        role_id = ?,
                        password = ?,
                        updated_at = NOW()
                    WHERE id = ?
                ");

                $stmt->execute([
                    $fullName,
                    $email,
                    $roleId,
                    $hashedPassword,
                    $userId
                ]);

            } else {

                $stmt = $pdo->prepare("
                    UPDATE users
                    SET full_name = ?,
                        email = ?,
                        role_id = ?,
                        updated_at = NOW()
                    WHERE id = ?
                ");

                $stmt->execute([
                    $fullName,
                    $email,
                    $roleId,
                    $userId
                ]);
            }

            $changes = [
                'nama: "' . $existingUser['full_name'] . '" menjadi "' . $fullName . '"',
                'email: "' . $existingUser['email'] . '" menjadi "' . $email . '"',
                'role: "' . $existingUser['role_name'] . '" menjadi "' . $role['name'] . '"'
            ];

            if ($newPassword !== '') {
                $changes[] = 'password turut diperbarui (nilai password tidak disimpan di log)';
            }

            writeUserAudit(
                $pdo,
                'update_user',
                $userId,
                'Admin memperbarui akun pengguna ID #' . $userId . '. '
                . implode('; ', $changes) . '.'
            );

            $pdo->commit();

            $_SESSION['flash_message'] = 'Data pengguna berhasil diperbarui.';
            $_SESSION['flash_type'] = 'success';

            header('Location: users.php');
            exit;
        }

        // AKTIF / NONAKTIF
        elseif ($action === 'toggle') {

            $userId = (int)($_POST['user_id'] ?? 0);

            if ($userId === (int)$_SESSION['user_id']) {
                throw new Exception(
                    'Akun Admin yang sedang login tidak dapat dinonaktifkan.'
                );
            }

            $stmt = $pdo->prepare("
                SELECT id, full_name, email, is_active
                FROM users
                WHERE id = ?
                LIMIT 1
            ");
            $stmt->execute([$userId]);
            $targetUser = $stmt->fetch();

            if (!$targetUser) {
                throw new Exception('Pengguna tidak ditemukan.');
            }

            $newStatus = $targetUser['is_active'] ? 0 : 1;

            $pdo->beginTransaction();

            $stmt = $pdo->prepare("
                UPDATE users
                SET is_active = ?,
                    updated_at = NOW()
                WHERE id = ?
            ");
            $stmt->execute([$newStatus, $userId]);

            writeUserAudit(
                $pdo,
                $newStatus ? 'activate_user' : 'deactivate_user',
                $userId,
                'Admin mengubah status akun pengguna "' . $targetUser['full_name']
                . '" (' . $targetUser['email'] . ') dari '
                . ($targetUser['is_active'] ? 'aktif' : 'nonaktif')
                . ' menjadi ' . ($newStatus ? 'aktif' : 'nonaktif') . '.'
            );

            $pdo->commit();

            $_SESSION['flash_message'] = $newStatus
                ? 'Akun berhasil diaktifkan.'
                : 'Akun berhasil dinonaktifkan.';

            $_SESSION['flash_type'] = 'success';

            header('Location: users.php');
            exit;
        }

        else {
            throw new Exception('Aksi tidak dikenal.');
        }

    } catch (Throwable $e) {

        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }

        error_log('JKNFlow user management error: ' . $e->getMessage());

        $_SESSION['flash_message'] = $e->getMessage();
        $_SESSION['flash_type'] = 'danger';

        header('Location: users.php');
        exit;
    }
}

// Pesan flash
if (isset($_SESSION['flash_message'])) {
    $message = $_SESSION['flash_message'];
    $messageType = $_SESSION['flash_type'] ?? 'success';

    unset(
        $_SESSION['flash_message'],
        $_SESSION['flash_type']
    );
}

// Daftar role
$roles = $pdo->query("
    SELECT id, name
    FROM roles
    WHERE name IN ('officer', 'participant')
    ORDER BY id
")->fetchAll();

// Statistik
$totalUsers = $pdo->query("
    SELECT COUNT(*) FROM users
")->fetchColumn();

$activeUsers = $pdo->query("
    SELECT COUNT(*) FROM users
    WHERE is_active = 1
")->fetchColumn();

$officerCount = $pdo->query("
    SELECT COUNT(*)
    FROM users u
    JOIN roles r ON u.role_id = r.id
    WHERE r.name = 'officer'
")->fetchColumn();

$participantCount = $pdo->query("
    SELECT COUNT(*)
    FROM users u
    JOIN roles r ON u.role_id = r.id
    WHERE r.name = 'participant'
")->fetchColumn();

// Filter pencarian
$search = jknQueryString('search');
$roleFilter = jknQueryString('role', '', 30);
$statusFilter = jknQueryString('status', '', 10);

$sql = "
    SELECT
        u.id,
        u.full_name,
        u.email,
        u.is_active,
        u.created_at,
        r.name AS role_name,
        r.id AS role_id
    FROM users u
    JOIN roles r ON u.role_id = r.id
    WHERE r.name IN ('officer', 'participant')
";

$params = [];

if ($search !== '') {
    $sql .= " AND (u.full_name LIKE ? OR u.email LIKE ?)";
    $params[] = '%' . $search . '%';
    $params[] = '%' . $search . '%';
}

if ($roleFilter !== '') {
    $sql .= " AND r.name = ?";
    $params[] = $roleFilter;
}

if ($statusFilter !== '') {
    $sql .= " AND u.is_active = ?";
    $params[] = (int)$statusFilter;
}

$sql .= " ORDER BY u.created_at DESC";

$stmt = $pdo->prepare($sql);
$stmt->execute($params);
$users = $stmt->fetchAll();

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

            <a href="users.php" class="admin-nav-item active">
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
                    ADMINISTRATION
                </span>
                <h1>Manajemen Pengguna</h1>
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
        <section class="user-page-intro">

            <div class="user-intro-icon">
                <i class="bi bi-people-fill"></i>
            </div>

            <div>
                <h2>Kelola akun pengguna</h2>
                <p>
                    Tambahkan, perbarui, dan kelola akses Petugas
                    serta Peserta dalam sistem JKNFlow.
                </p>
            </div>

            
<div class="user-intro-visual" aria-hidden="true">

    <!-- ORBIT DECORATION -->
    <div class="user-visual-orbit user-orbit-one"></div>
    <div class="user-visual-orbit user-orbit-two"></div>

    <!-- MAIN USER CARD -->
    <div class="user-visual-card">

        <div class="user-visual-header">
            <div>
                <span class="user-visual-live"></span>
                USER DIRECTORY
            </div>
            <i class="bi bi-people-fill"></i>
        </div>

        <!-- OFFICER -->
        <div class="user-visual-item">

            <div class="user-visual-avatar avatar-officer">
                <i class="bi bi-person-workspace"></i>
            </div>

            <div class="user-visual-info">
                <strong>Petugas 01</strong>
                <small>Officer Account</small>
            </div>

            <span class="user-visual-active"></span>

        </div>

        <!-- PARTICIPANT -->
        <div class="user-visual-item">

            <div class="user-visual-avatar avatar-participant">
                <i class="bi bi-person-fill"></i>
            </div>

            <div class="user-visual-info">
                <strong>Peserta 01</strong>
                <small>Participant Account</small>
            </div>

            <span class="user-visual-active"></span>

        </div>

    </div>

    <!-- DECORATIONS -->
    <div class="user-visual-sparkle user-sparkle-one">
        <i class="bi bi-stars"></i>
    </div>

    <div class="user-visual-sparkle user-sparkle-two">
        <i class="bi bi-plus-circle-fill"></i>
    </div>

</div>

        </section>

        <!-- STATS -->
        <section class="user-stat-grid" data-live-region="user-stats">

            <div class="user-stat-card">

                <div class="user-stat-icon us-blue">
                    <i class="bi bi-people"></i>
                </div>

                <div>
                    <small>Total Pengguna</small>
                    <h3><?= (int)$totalUsers ?></h3>
                </div>

            </div>

            <div class="user-stat-card">

                <div class="user-stat-icon us-green">
                    <i class="bi bi-person-check"></i>
                </div>

                <div>
                    <small>Pengguna Aktif</small>
                    <h3><?= (int)$activeUsers ?></h3>
                </div>

            </div>

            <div class="user-stat-card">

                <div class="user-stat-icon us-purple">
                    <i class="bi bi-person-workspace"></i>
                </div>

                <div>
                    <small>Petugas</small>
                    <h3><?= (int)$officerCount ?></h3>
                </div>

            </div>

            <div class="user-stat-card">

                <div class="user-stat-icon us-orange">
                    <i class="bi bi-person-vcard"></i>
                </div>

                <div>
                    <small>Peserta</small>
                    <h3><?= (int)$participantCount ?></h3>
                </div>

            </div>

        </section>

        <!-- TABLE PANEL -->
        <section class="user-management-panel">

            <div class="user-panel-heading">

                <div>
                    <h3>Daftar Pengguna</h3>
                    <p>Data akun Petugas dan Peserta</p>
                </div>

                <button
                    type="button"
                    class="user-add-button"
                    data-bs-toggle="modal"
                    data-bs-target="#addUserModal"
                >
                    <i class="bi bi-plus-lg"></i>
                    Tambah Pengguna
                </button>

            </div>

            <?php if ($message): ?>
                <div class="alert alert-<?= htmlspecialchars($messageType) ?> user-alert">
                    <?= htmlspecialchars($message) ?>
                </div>
            <?php endif; ?>

            <!-- FILTER -->
            <form method="GET" class="user-filter-form">

                <div class="user-search-box">
                    <i class="bi bi-search"></i>

                    <input
                        type="text"
                        name="search"
                        value="<?= htmlspecialchars($search) ?>"
                        placeholder="Cari nama atau email..."
                    >
                </div>

                <select name="role" class="user-filter-select">
                    <option value="">Semua Role</option>

                    <option
                        value="officer"
                        <?= $roleFilter === 'officer' ? 'selected' : '' ?>
                    >
                        Petugas
                    </option>

                    <option
                        value="participant"
                        <?= $roleFilter === 'participant' ? 'selected' : '' ?>
                    >
                        Peserta
                    </option>
                </select>

                <select name="status" class="user-filter-select">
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

                <button type="submit" class="user-filter-button">
                    Filter
                </button>

                <a href="users.php" class="user-reset-button">
                    Reset
                </a>

            </form>

            <!-- TABLE -->
            <div class="admin-table-wrapper">

                <table class="admin-table user-table">

                    <thead>
                        <tr>
                            <th>Pengguna</th>
                            <th>Email</th>
                            <th>Role</th>
                            <th>Status</th>
                            <th>Terdaftar</th>
                            <th>Aksi</th>
                        </tr>
                    </thead>

                    <tbody data-live-region="user-rows">

                    <?php if (empty($users)): ?>

                        <tr>
                            <td colspan="6">
                                <div class="admin-empty">
                                    <i class="bi bi-person-x"></i>
                                    <span>Pengguna tidak ditemukan.</span>
                                </div>
                            </td>
                        </tr>

                    <?php else: ?>

                        <?php foreach ($users as $user): ?>

                            <tr>

                                <td>
                                    <div class="user-table-profile">

                                        <div class="user-table-avatar">
                                            <i class="bi bi-person-fill"></i>
                                        </div>

                                        <strong>
                                            <?= htmlspecialchars($user['full_name']) ?>
                                        </strong>

                                    </div>
                                </td>

                                <td>
                                    <?= htmlspecialchars($user['email']) ?>
                                </td>

                                <td>

                                    <?php if ($user['role_name'] === 'officer'): ?>

                                        <span class="user-role role-officer">
                                            <i class="bi bi-person-workspace"></i>
                                            Petugas
                                        </span>

                                    <?php else: ?>

                                        <span class="user-role role-participant">
                                            <i class="bi bi-person-vcard"></i>
                                            Peserta
                                        </span>

                                    <?php endif; ?>

                                </td>

                                <td>

                                    <?php if ($user['is_active']): ?>

                                        <span class="user-active-status">
                                            <span></span>
                                            Aktif
                                        </span>

                                    <?php else: ?>

                                        <span class="user-inactive-status">
                                            <span></span>
                                            Nonaktif
                                        </span>

                                    <?php endif; ?>

                                </td>

                                <td>
                                    <?= $user['created_at']
                                        ? date('d/m/Y', strtotime($user['created_at']))
                                        : '-' ?>
                                </td>

                                <td>

                                    <div class="user-action-buttons">

                                        <button
                                            type="button"
                                            class="user-action-edit"
                                            title="Edit pengguna"
                                            data-bs-toggle="modal"
                                            data-bs-target="#editUserModal"
                                            data-id="<?= (int)$user['id'] ?>"
                                            data-name="<?= htmlspecialchars($user['full_name'], ENT_QUOTES) ?>"
                                            data-email="<?= htmlspecialchars($user['email'], ENT_QUOTES) ?>"
                                            data-role="<?= (int)$user['role_id'] ?>"
                                        >
                                            <i class="bi bi-pencil-square"></i>
                                        </button>

                                        <form method="POST" class="user-toggle-form">

                                            <input type="hidden" name="csrf_token"
                                                value="<?= htmlspecialchars($csrfToken) ?>">

                                            <input type="hidden" name="action" value="toggle">

                                            <input type="hidden" name="user_id"
                                                value="<?= (int)$user['id'] ?>">

                                            <button
                                                type="button"
                                                class="<?= $user['is_active']
                                                    ? 'user-action-disable'
                                                    : 'user-action-enable' ?>"
                                                title="<?= $user['is_active']
                                                    ? 'Nonaktifkan akun'
                                                    : 'Aktifkan akun' ?>"
                                                data-bs-toggle="modal"
                                                data-bs-target="#userStatusModal"
                                                data-user-toggle
                                                data-user-name="<?= htmlspecialchars($user['full_name'], ENT_QUOTES, 'UTF-8') ?>"
                                                data-next-status="<?= $user['is_active'] ? 'nonaktif' : 'aktif' ?>"
                                            >

                                                <i class="bi <?= $user['is_active']
                                                    ? 'bi-person-dash'
                                                    : 'bi-person-check' ?>"></i>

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

            <div class="user-table-footer">
                <span>
                    Menampilkan <?= count($users) ?> pengguna
                </span>

                <span>
                    JKNFlow User Management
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

<!-- MODAL TAMBAH -->
<div class="modal fade" id="addUserModal" tabindex="-1">

    <div class="modal-dialog modal-dialog-centered">

        <div class="modal-content user-modal-content">

            <div class="modal-header user-modal-header">

                <div>
                    <span class="user-modal-eyebrow">USER MANAGEMENT</span>
                    <h5 class="modal-title">Tambah Pengguna</h5>
                </div>

                <button type="button" class="btn-close"
                    data-bs-dismiss="modal"></button>

            </div>

            <form method="POST">

                <div class="modal-body">

                    <input type="hidden" name="csrf_token"
                        value="<?= htmlspecialchars($csrfToken) ?>">

                    <input type="hidden" name="action" value="create">

                    <div class="user-form-group">

                        <label>Nama Lengkap</label>

                        <input type="text" name="full_name"
                            class="form-control"
                            placeholder="Masukkan nama lengkap"
                            maxlength="100"
                            required>

                    </div>

                    <div class="user-form-group">

                        <label>Email</label>

                        <input type="email" name="email"
                            class="form-control"
                            placeholder="nama@email.com"
                            maxlength="150"
                            required>

                    </div>

                    <div class="user-form-group">

                        <label>Role</label>

                        <select name="role_id" class="form-select" required>

                            <option value="">Pilih role</option>

                            <?php foreach ($roles as $role): ?>

                                <option value="<?= (int)$role['id'] ?>">
                                    <?= $role['name'] === 'officer'
                                        ? 'Petugas'
                                        : 'Peserta' ?>
                                </option>

                            <?php endforeach; ?>

                        </select>

                    </div>

                    <div class="user-form-group">

                        <label>Password</label>

                        <input type="password" name="password"
                            class="form-control"
                            placeholder="Minimal 8 karakter"
                            minlength="8"
                            required>

                        <small>
                            Password akan disimpan dalam bentuk hash.
                        </small>

                    </div>

                </div>

                <div class="modal-footer user-modal-footer">

                    <button type="button" class="user-cancel-button"
                        data-bs-dismiss="modal">
                        Batal
                    </button>

                    <button type="submit" class="user-save-button">
                        <i class="bi bi-check2-circle"></i>
                        Simpan Pengguna
                    </button>

                </div>

            </form>

        </div>

    </div>

</div>

<!-- MODAL EDIT -->
<div class="modal fade" id="editUserModal" tabindex="-1">

    <div class="modal-dialog modal-dialog-centered">

        <div class="modal-content user-modal-content">

            <div class="modal-header user-modal-header">

                <div>
                    <span class="user-modal-eyebrow">USER MANAGEMENT</span>
                    <h5 class="modal-title">Edit Pengguna</h5>
                </div>

                <button type="button" class="btn-close"
                    data-bs-dismiss="modal"></button>

            </div>

            <form method="POST">

                <div class="modal-body">

                    <input type="hidden" name="csrf_token"
                        value="<?= htmlspecialchars($csrfToken) ?>">

                    <input type="hidden" name="action" value="update">

                    <input type="hidden" name="user_id" id="editUserId">

                    <div class="user-form-group">

                        <label>Nama Lengkap</label>

                        <input type="text" name="full_name"
                            id="editUserName"
                            maxlength="100"
                            class="form-control" required>

                    </div>

                    <div class="user-form-group">

                        <label>Email</label>

                        <input type="email" name="email"
                            id="editUserEmail"
                            maxlength="150"
                            class="form-control" required>

                    </div>

                    <div class="user-form-group">

                        <label>Role</label>

                        <select name="role_id"
                            id="editUserRole"
                            class="form-select" required>

                            <?php foreach ($roles as $role): ?>

                                <option value="<?= (int)$role['id'] ?>">
                                    <?= $role['name'] === 'officer'
                                        ? 'Petugas'
                                        : 'Peserta' ?>
                                </option>

                            <?php endforeach; ?>

                        </select>

                    </div>

                    <div class="user-form-group">

                        <label>Password Baru <span>(Opsional)</span></label>

                        <input type="password" name="password"
                            class="form-control"
                            minlength="8"
                            placeholder="Kosongkan jika tidak ingin mengubah">

                        <small>
                            Jika diisi, password minimal 8 karakter.
                        </small>

                    </div>

                </div>

                <div class="modal-footer user-modal-footer">

                    <button type="button" class="user-cancel-button"
                        data-bs-dismiss="modal">
                        Batal
                    </button>

                    <button type="submit" class="user-save-button">
                        <i class="bi bi-save"></i>
                        Simpan Perubahan
                    </button>

                </div>

            </form>

        </div>

    </div>

</div>

<style>
/* JKNFlow - custom confirmation for user status */
.user-status-modal .modal-dialog { max-width: 455px; }
.user-status-modal .modal-content {
    border: 0;
    border-radius: 23px;
    overflow: hidden;
    background: #fff;
    box-shadow: 0 25px 70px rgba(26,54,93,.20);
}
.user-status-modal .modal-body { position: relative; padding: 35px 32px 28px; }
.user-status-close { position: absolute; top: 21px; right: 21px; opacity: .45; }
.user-status-icon {
    width: 64px; height: 64px;
    display: flex; align-items: center; justify-content: center;
    border-radius: 19px; font-size: 27px; margin-bottom: 21px;
    transition: background .2s ease, color .2s ease;
}
.user-status-icon.is-danger { background: #FFF0EF; color: #D95E5E; }
.user-status-icon.is-success { background: #E5F8EF; color: #159A83; }
.user-status-eyebrow {
    display: block; color: #8B9CB1; font-size: 9px; font-weight: 800;
    letter-spacing: 1.2px; margin-bottom: 8px;
}
.user-status-modal h5 {
    color: #263B56; font-size: 20px; font-weight: 800;
    letter-spacing: -.4px; margin: 0 0 10px;
}
.user-status-description { color: #8392A6; font-size: 12px; line-height: 1.8; margin-bottom: 22px; }
.user-status-preview {
    display: flex; align-items: center; gap: 11px; padding: 15px;
    background: #F7FAFE; border: 1px solid #EAF0F7;
    border-radius: 14px; margin-bottom: 15px;
}
.user-status-preview-icon {
    width: 42px; height: 42px; min-width: 42px;
    display: flex; align-items: center; justify-content: center;
    border-radius: 12px; background: #EAF4FF; color: #1677C8; font-size: 17px;
}
.user-status-preview-info { flex: 1; min-width: 0; }
.user-status-preview-info small {
    display: block; color: #94A3B8; font-size: 8px;
    font-weight: 800; letter-spacing: .6px; margin-bottom: 5px;
}
.user-status-preview-info strong {
    display: block; color: #33465E; font-size: 12px;
    font-weight: 800; overflow-wrap: anywhere;
}
.user-status-target {
    display: inline-flex; align-items: center; justify-content: center;
    padding: 7px 9px; border-radius: 7px; font-size: 8px;
    font-weight: 800; letter-spacing: .4px; white-space: nowrap;
}
.user-status-target.is-danger { background: #FFF0EF; color: #D45D5D; }
.user-status-target.is-success { background: #E5F8EF; color: #159779; }
.user-status-note {
    display: flex; align-items: flex-start; gap: 10px;
    padding: 13px 14px; border-radius: 12px;
    background: #F0F6FD; border: 1px solid #E2EDF8; margin-bottom: 25px;
}
.user-status-note > i { color: #2584D5; font-size: 14px; margin-top: 2px; }
.user-status-note p { color: #71859D; font-size: 10px; line-height: 1.8; margin: 0; }
.user-status-actions { display: flex; align-items: center; justify-content: flex-end; gap: 10px; }
.user-status-cancel, .user-status-confirm {
    display: inline-flex; align-items: center; justify-content: center; gap: 8px;
    padding: 11px 17px; border-radius: 10px; font-size: 11px;
    font-weight: 700; transition: .2s ease;
}
.user-status-cancel { border: 1px solid #E4EAF2; background: #fff; color: #75859A; }
.user-status-cancel:hover { background: #F5F8FC; }
.user-status-confirm { border: 0; color: #fff; }
.user-status-confirm.is-danger { background: #D95E5E; box-shadow: 0 6px 15px rgba(217,94,94,.17); }
.user-status-confirm.is-danger:hover { background: #C94C4C; transform: translateY(-1px); }
.user-status-confirm.is-success { background: #159A83; box-shadow: 0 6px 15px rgba(21,154,131,.17); }
.user-status-confirm.is-success:hover { background: #10836F; transform: translateY(-1px); }
@media (max-width: 480px) {
    .user-status-modal .modal-body { padding: 29px 21px 23px; }
    .user-status-modal h5 { font-size: 18px; }
    .user-status-preview { flex-wrap: wrap; }
    .user-status-target { margin-left: 53px; }
    .user-status-actions > button { flex: 1; }
}
</style>

<!-- CUSTOM USER STATUS CONFIRMATION -->
<div
    class="modal fade user-status-modal"
    id="userStatusModal"
    tabindex="-1"
    aria-labelledby="userStatusTitle"
    aria-hidden="true"
>
    <div class="modal-dialog modal-dialog-centered">
        <div class="modal-content">
            <div class="modal-body">

                <button type="button" class="btn-close user-status-close"
                    data-bs-dismiss="modal" aria-label="Tutup"></button>

                <div class="user-status-icon is-danger" id="userStatusIcon">
                    <i class="bi bi-person-dash-fill"></i>
                </div>

                <span class="user-status-eyebrow">USER MANAGEMENT</span>

                <h5 id="userStatusTitle">Nonaktifkan akun pengguna?</h5>

                <p class="user-status-description" id="userStatusDescription">
                    Apakah kamu yakin ingin menonaktifkan akun ini?
                </p>

                <div class="user-status-preview">
                    <div class="user-status-preview-icon">
                        <i class="bi bi-person-fill"></i>
                    </div>
                    <div class="user-status-preview-info">
                        <small>AKUN PENGGUNA</small>
                        <strong id="userStatusName">-</strong>
                    </div>
                    <span class="user-status-target is-danger" id="userStatusTarget">
                        NONAKTIF
                    </span>
                </div>

                <div class="user-status-note">
                    <i class="bi bi-info-circle-fill"></i>
                    <p id="userStatusNote">
                        Pengguna tidak dapat masuk ke JKNFlow selama akunnya dinonaktifkan.
                        Data dan riwayat aktivitas tetap tersimpan.
                    </p>
                </div>

                <div class="user-status-actions">
                    <button type="button" class="user-status-cancel" data-bs-dismiss="modal">
                        Batal
                    </button>
                    <button type="button" class="user-status-confirm is-danger" id="confirmUserStatus">
                        <i class="bi bi-person-dash-fill"></i>
                        <span>Ya, nonaktifkan akun</span>
                    </button>
                </div>

            </div>
        </div>
    </div>
</div>

<script>
const editUserModal = document.getElementById('editUserModal');

if (editUserModal) {

    editUserModal.addEventListener('show.bs.modal', function (event) {

        const button = event.relatedTarget;

        document.getElementById('editUserId').value =
            button.getAttribute('data-id');

        document.getElementById('editUserName').value =
            button.getAttribute('data-name');

        document.getElementById('editUserEmail').value =
            button.getAttribute('data-email');

        document.getElementById('editUserRole').value =
            button.getAttribute('data-role');

    });

}

// Custom confirmation for activate/deactivate user.
const userStatusModal = document.getElementById('userStatusModal');
const confirmUserStatus = document.getElementById('confirmUserStatus');
let selectedUserForm = null;

if (userStatusModal) {
    userStatusModal.addEventListener('show.bs.modal', function (event) {
        const trigger = event.relatedTarget;
        if (!trigger) return;

        selectedUserForm = trigger.closest('form');

        const userName = trigger.getAttribute('data-user-name') || 'pengguna ini';
        const nextStatus = trigger.getAttribute('data-next-status');
        const isDeactivating = nextStatus === 'nonaktif';

        const icon = document.getElementById('userStatusIcon');
        const title = document.getElementById('userStatusTitle');
        const description = document.getElementById('userStatusDescription');
        const name = document.getElementById('userStatusName');
        const target = document.getElementById('userStatusTarget');
        const note = document.getElementById('userStatusNote');

        name.textContent = userName;

        if (isDeactivating) {
            icon.className = 'user-status-icon is-danger';
            icon.innerHTML = '<i class="bi bi-person-dash-fill"></i>';
            title.textContent = 'Nonaktifkan akun pengguna?';
            description.textContent = 'Kamu akan menonaktifkan akses akun ' + userName + ' ke JKNFlow.';
            target.textContent = 'NONAKTIF';
            target.className = 'user-status-target is-danger';
            note.textContent = 'Pengguna tidak dapat masuk selama akun dinonaktifkan. Data dan riwayat aktivitas tetap tersimpan dan akun dapat diaktifkan kembali.';
            confirmUserStatus.className = 'user-status-confirm is-danger';
            confirmUserStatus.innerHTML = '<i class="bi bi-person-dash-fill"></i><span>Ya, nonaktifkan akun</span>';
        } else {
            icon.className = 'user-status-icon is-success';
            icon.innerHTML = '<i class="bi bi-person-check-fill"></i>';
            title.textContent = 'Aktifkan kembali akun?';
            description.textContent = 'Kamu akan mengaktifkan kembali akses akun ' + userName + ' ke JKNFlow.';
            target.textContent = 'AKTIF';
            target.className = 'user-status-target is-success';
            note.textContent = 'Pengguna dapat kembali masuk dan menggunakan JKNFlow sesuai role yang dimiliki. Riwayat aktivitas sebelumnya tetap tersimpan.';
            confirmUserStatus.className = 'user-status-confirm is-success';
            confirmUserStatus.innerHTML = '<i class="bi bi-person-check-fill"></i><span>Ya, aktifkan akun</span>';
        }
    });

    userStatusModal.addEventListener('hidden.bs.modal', function () {
        selectedUserForm = null;
    });
}

if (confirmUserStatus) {
    confirmUserStatus.addEventListener('click', function () {
        if (!selectedUserForm) return;

        const formToSubmit = selectedUserForm;
        selectedUserForm = null;
        formToSubmit.requestSubmit();
    });
}
</script>

<?php require_once __DIR__ . '/../includes/footer.php'; ?>
