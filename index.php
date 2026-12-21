<?php

require_once __DIR__ . '/includes/auth.php';

if (!isset($_SESSION['user_id'])) {
    header('Location: login.php');
    exit;
}

switch ($_SESSION['role']) {

    case 'admin':
        header('Location: admin/dashboard.php');
        break;

    case 'officer':
        header('Location: officer/dashboard.php');
        break;

    case 'participant':
        header('Location: participant/dashboard.php');
        break;

    default:
        destroyCurrentSession();
        header('Location: login.php');
        break;
}

exit;
