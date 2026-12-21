<?php

// Tool ini hanya untuk diagnosis lokal melalui CLI; jangan expose data sesi ke web.
if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit('Not Found');
}

require_once __DIR__ . '/includes/auth.php';

echo '<h2>Debug Session JKNFlow</h2>';
echo '<pre>';

echo 'User ID: ';
var_dump($_SESSION['user_id'] ?? null);

echo 'Nama: ';
var_dump($_SESSION['full_name'] ?? null);

echo 'Role: ';
var_dump($_SESSION['role'] ?? null);

echo '</pre>';
