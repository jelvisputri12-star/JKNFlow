<?php
require_once __DIR__ . '/includes/auth.php';
require_once __DIR__ . '/config/database.php';

// Jika pengguna belum login, arahkan kembali ke halaman login.
if (!isset($_SESSION['user_id'])) {
    header('Location: login.php');
    exit;
}

// Token untuk melindungi proses logout dari permintaan POST lintas situs.
if (empty($_SESSION['logout_csrf_token'])) {
    $_SESSION['logout_csrf_token'] = bin2hex(random_bytes(32));
}

$logoutError = '';
$fullName = $_SESSION['full_name'] ?? 'Pengguna';
$role = $_SESSION['role'] ?? '';

if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['confirm_logout'])) {
    $submittedToken = $_POST['csrf_token'] ?? '';
    $savedToken = $_SESSION['logout_csrf_token'] ?? '';

    if (!is_string($submittedToken) || $savedToken === '' || !hash_equals($savedToken, $submittedToken)) {
        $logoutError = 'Sesi konfirmasi tidak valid. Silakan coba kembali.';
    } else {
        $userId = (int) $_SESSION['user_id'];

        // Catat logout sebelum session dihapus. Kegagalan audit tidak boleh
        // membuat pengguna tertahan dan gagal logout.
        try {
            $auditStmt = $pdo->prepare(
                "INSERT INTO audit_logs
                    (user_id, action, entity_type, entity_id, details)
                 VALUES
                    (:user_id, :action, :entity_type, :entity_id, :details)"
            );

            $auditStmt->execute([
                ':user_id' => $userId,
                ':action' => 'logout',
                ':entity_type' => 'user',
                ':entity_id' => $userId,
                ':details' => $fullName . ' berhasil logout.'
            ]);
        } catch (Throwable $e) {
            error_log('JKNFlow audit logout gagal: ' . $e->getMessage());
        }

        destroyCurrentSession();

        header('Location: login.php?logged_out=1');
        exit;
    }
}

$safeName = htmlspecialchars($fullName, ENT_QUOTES, 'UTF-8');
$safeRole = htmlspecialchars(ucfirst($role ?: 'Pengguna'), ENT_QUOTES, 'UTF-8');
$csrfToken = htmlspecialchars($_SESSION['logout_csrf_token'], ENT_QUOTES, 'UTF-8');
?>
<!DOCTYPE html>
<html lang="id">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Konfirmasi Logout | JKNFlow</title>

    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.8/dist/css/bootstrap.min.css" rel="stylesheet">
    <link href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.3/font/bootstrap-icons.min.css" rel="stylesheet">
    <link rel="stylesheet" href="assets/css/style.css">

    <style>
        * {
            box-sizing: border-box;
            font-family: 'Segoe UI', Arial, sans-serif !important;
        }

        body {
            min-height: 100vh;
            margin: 0;
            display: flex;
            align-items: center;
            justify-content: center;
            padding: 24px;
            overflow-x: hidden;
            background:
                radial-gradient(circle at 12% 15%, rgba(74, 166, 239, .13), transparent 28%),
                radial-gradient(circle at 88% 82%, rgba(33, 150, 243, .12), transparent 28%),
                linear-gradient(135deg, #F5FAFF 0%, #EAF4FF 50%, #F8FBFF 100%);
            font-family: 'Segoe UI', Arial, sans-serif !important;
        }

        .logout-decoration {
            position: fixed;
            border-radius: 50%;
            pointer-events: none;
            z-index: 0;
        }

        .logout-decoration.one {
            width: 240px;
            height: 240px;
            top: -90px;
            right: -55px;
            border: 1px solid rgba(22, 132, 216, .14);
        }

        .logout-decoration.two {
            width: 170px;
            height: 170px;
            bottom: -70px;
            left: -45px;
            background: rgba(119, 217, 255, .12);
        }

        .logout-card {
            position: relative;
            z-index: 1;
            width: 100%;
            max-width: 465px;
            padding: 42px 38px 34px;
            text-align: center;
            background: rgba(255, 255, 255, .96);
            border: 1px solid #E1EDF8;
            border-radius: 26px;
            box-shadow: 0 22px 65px rgba(24, 78, 130, .12);
        }

        .logout-brand {
            display: inline-flex;
            align-items: center;
            gap: 10px;
            margin-bottom: 30px;
            color: #1749A4;
            text-align: left;
        }

        .logout-brand-icon {
            width: 43px;
            height: 43px;
            display: flex;
            align-items: center;
            justify-content: center;
            border-radius: 13px;
            color: white;
            background: linear-gradient(135deg, #1684D8, #1749A4);
            font-size: 20px;
        }

        .logout-brand strong {
            display: block;
            font-size: 18px;
            line-height: 1.2;
            font-weight: 800;
        }

        .logout-brand small {
            display: block;
            margin-top: 3px;
            color: #8294A8;
            font-size: 10px;
        }

        .logout-icon {
            width: 84px;
            height: 84px;
            display: flex;
            align-items: center;
            justify-content: center;
            margin: 0 auto 22px;
            border-radius: 25px;
            color: #1677C8;
            background: linear-gradient(145deg, #EAF5FF, #DCEEFF);
            box-shadow: inset 0 0 0 1px #D5E9FC;
            font-size: 37px;
        }

        .logout-card h1 {
            margin: 0 0 10px;
            color: #153D75;
            font-size: 25px;
            font-weight: 800;
            letter-spacing: -.4px;
        }

        .logout-description {
            margin: 0 auto 23px;
            max-width: 330px;
            color: #718096;
            font-size: 14px;
            line-height: 1.7;
        }

        .logout-user {
            display: flex;
            align-items: center;
            gap: 12px;
            margin: 0 0 25px;
            padding: 13px 15px;
            text-align: left;
            border: 1px solid #E7EFF8;
            border-radius: 15px;
            background: #F8FBFF;
        }

        .logout-user-avatar {
            width: 42px;
            height: 42px;
            display: flex;
            align-items: center;
            justify-content: center;
            flex-shrink: 0;
            border-radius: 13px;
            color: #1677C8;
            background: #E5F2FF;
            font-size: 19px;
        }

        .logout-user-name {
            color: #263F5C;
            font-size: 13px;
            font-weight: 750;
        }

        .logout-user-role {
            margin-top: 3px;
            color: #8797A9;
            font-size: 11px;
        }

        .logout-actions {
            display: grid;
            grid-template-columns: 1fr 1fr;
            gap: 11px;
        }

        .logout-btn {
            min-height: 47px;
            display: inline-flex;
            align-items: center;
            justify-content: center;
            gap: 8px;
            border-radius: 12px;
            font-size: 13px;
            font-weight: 750;
            text-decoration: none;
            transition: .2s ease;
        }

        .logout-btn-cancel {
            color: #526579;
            background: #F1F5F9;
            border: 1px solid #E2E8F0;
        }

        .logout-btn-cancel:hover {
            color: #334155;
            background: #E7EEF5;
            transform: translateY(-1px);
        }

        .logout-btn-confirm {
            color: white;
            background: linear-gradient(135deg, #1684D8, #125EB2);
            border: 0;
            box-shadow: 0 7px 16px rgba(22, 119, 200, .20);
            cursor: pointer;
        }

        .logout-btn-confirm:hover {
            color: white;
            background: linear-gradient(135deg, #1175C5, #0D4F9C);
            transform: translateY(-1px);
            box-shadow: 0 9px 20px rgba(22, 119, 200, .25);
        }

        .logout-note {
            margin: 22px 0 0;
            color: #9AA9B8;
            font-size: 11px;
        }

        @media (max-width: 480px) {
            .logout-card { padding: 34px 22px 27px; border-radius: 22px; }
            .logout-card h1 { font-size: 22px; }
            .logout-actions { grid-template-columns: 1fr; }
        }
    </style>
</head>
<body>
    <div class="logout-decoration one"></div>
    <div class="logout-decoration two"></div>

    <main class="logout-card">
        <div class="logout-brand">
            <div class="logout-brand-icon"><i class="bi bi-heart-pulse-fill"></i></div>
            <div>
                <strong>JKNFlow</strong>
                <small>Digital Health Service</small>
            </div>
        </div>

        <div class="logout-icon">
            <i class="bi bi-box-arrow-right"></i>
        </div>

        <h1>Yakin ingin logout?</h1>
        <p class="logout-description">
            Apakah Anda yakin ingin keluar dari JKNFlow? Pastikan aktivitas Anda sudah selesai sebelum mengakhiri sesi.
        </p>

        <div class="logout-user">
            <div class="logout-user-avatar"><i class="bi bi-person-fill"></i></div>
            <div>
                <div class="logout-user-name"><?= $safeName ?></div>
                <div class="logout-user-role">Akun <?= $safeRole ?></div>
            </div>
        </div>

        <?php if ($logoutError !== ''): ?>
            <div class="alert alert-danger text-start py-2 small" role="alert">
                <i class="bi bi-exclamation-circle me-1"></i>
                <?= htmlspecialchars($logoutError, ENT_QUOTES, 'UTF-8') ?>
            </div>
        <?php endif; ?>

        <form method="POST" action="logout.php">
            <input type="hidden" name="csrf_token" value="<?= $csrfToken ?>">
            <div class="logout-actions">
                <a href="index.php" class="logout-btn logout-btn-cancel">
                    <i class="bi bi-arrow-left"></i>
                    Batal
                </a>

                <button type="submit" name="confirm_logout" value="1" class="logout-btn logout-btn-confirm">
                    <i class="bi bi-box-arrow-right"></i>
                    Ya, Logout
                </button>
            </div>
        </form>

        <p class="logout-note">
            <i class="bi bi-shield-check me-1"></i>
            Sesi akun akan diakhiri dengan aman.
        </p>
    </main>
</body>
</html>
