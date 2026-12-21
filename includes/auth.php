<?php

function startSecureSession(): void
{
    if (session_status() === PHP_SESSION_ACTIVE) {
        return;
    }

    $cookieParams = session_get_cookie_params();
    $isHttps = (!empty($_SERVER['HTTPS']) && strtolower((string)$_SERVER['HTTPS']) !== 'off')
        || (int)($_SERVER['SERVER_PORT'] ?? 0) === 443;

    ini_set('session.use_strict_mode', '1');
    ini_set('session.use_only_cookies', '1');
    ini_set('session.use_trans_sid', '0');

    session_set_cookie_params([
        'lifetime' => 0,
        'path' => $cookieParams['path'] !== '' ? $cookieParams['path'] : '/',
        'domain' => $cookieParams['domain'],
        'secure' => $isHttps,
        'httponly' => true,
        'samesite' => 'Lax'
    ]);

    session_start();
}

function destroyCurrentSession(): void
{
    if (session_status() !== PHP_SESSION_ACTIVE) {
        return;
    }

    $_SESSION = [];
    if (ini_get('session.use_cookies')) {
        $cookieParams = session_get_cookie_params();
        setcookie(session_name(), '', [
            'expires' => time() - 42000,
            'path' => $cookieParams['path'] !== '' ? $cookieParams['path'] : '/',
            'domain' => $cookieParams['domain'],
            'secure' => $cookieParams['secure'],
            'httponly' => $cookieParams['httponly'],
            'samesite' => $cookieParams['samesite'] ?? 'Lax'
        ]);
    }

    session_destroy();
}

startSecureSession();

function requireLogin(): void
{
    if (!isset($_SESSION['user_id'])) {
        header('Location: /JKNFlow/login.php');
        exit;
    }
}

function requireRole(array $allowedRoles): void
{
    requireLogin();

    if (!isset($_SESSION['role']) || !in_array($_SESSION['role'], $allowedRoles, true)) {
        http_response_code(403);
        exit('403 - Akses ditolak.');
    }

    // Role dan status sesi harus tetap sesuai dengan data akun terkini.
    if (isset($GLOBALS['pdo']) && $GLOBALS['pdo'] instanceof PDO) {
        $authPdo = $GLOBALS['pdo'];
    } else {
        require_once __DIR__ . '/../config/database.php';
        if (!isset($pdo) || !($pdo instanceof PDO)) {
            http_response_code(503);
            exit('Layanan autentikasi sementara tidak tersedia.');
        }
        $GLOBALS['pdo'] = $pdo;
        $authPdo = $pdo;
    }

    $userId = filter_var($_SESSION['user_id'], FILTER_VALIDATE_INT);
    if ($userId === false || $userId <= 0) {
        destroyCurrentSession();
        header('Location: /JKNFlow/login.php?session_expired=1');
        exit;
    }

    $accountStmt = $authPdo->prepare("
        SELECT u.full_name, u.email, u.is_active, r.name AS role
        FROM users u
        JOIN roles r ON r.id = u.role_id
        WHERE u.id = ?
        LIMIT 1
    ");
    $accountStmt->execute([$userId]);
    $account = $accountStmt->fetch(PDO::FETCH_ASSOC);

    if (
        !$account
        || (int)$account['is_active'] !== 1
        || $account['role'] !== $_SESSION['role']
        || !in_array($account['role'], $allowedRoles, true)
    ) {
        destroyCurrentSession();
        header('Location: /JKNFlow/login.php?session_expired=1');
        exit;
    }

    // Sinkronkan profil yang mungkin baru diedit Admin.
    $_SESSION['full_name'] = $account['full_name'];
    $_SESSION['email'] = $account['email'];
}
