<?php

// Bootstrap admin hanya boleh dijalankan dari terminal, bukan melalui web.
if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit('Not Found');
}

require_once __DIR__ . '/config/database.php';

$email = 'admin@jknflow.test';

// Periksa apakah akun admin sudah ada
$stmt = $pdo->prepare(
    "SELECT id FROM users WHERE email = ?"
);

$stmt->execute([$email]);

if ($stmt->fetch()) {
    exit("Akun admin sudah tersedia.");
}

// Ambil ID role admin
$stmt = $pdo->prepare(
    "SELECT id FROM roles WHERE name = 'admin'"
);

$stmt->execute();

$role = $stmt->fetch();

if (!$role) {
    exit("Role admin belum tersedia.");
}

// Password awal acak agar skrip setup tidak membuat kredensial bawaan.
$plainPassword = bin2hex(random_bytes(18));
$password = password_hash($plainPassword, PASSWORD_DEFAULT);

// Menyimpan akun ke database
$stmt = $pdo->prepare(
    "INSERT INTO users
    (role_id, full_name, email, password, is_active)
    VALUES (?, ?, ?, ?, 1)"
);

$stmt->execute([
    $role['id'],
    'Administrator JKNFlow',
    $email,
    $password
]);

echo "Akun admin berhasil dibuat.\n";
echo "Email: $email\n";
echo "Password awal: $plainPassword\n";
echo "Simpan password ini sekarang; password tidak dicatat ke database sebagai teks biasa.\n";
