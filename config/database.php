<?php

// Gunakan WIB secara konsisten di seluruh modul, termasuk tanggal laporan
// yang dihitung oleh PHP sebelum query database dijalankan.
date_default_timezone_set('Asia/Jakarta');

$host = 'localhost';
$dbname = 'jknflow_db';
$username = 'root';
$password = '';

try {
    $pdo = new PDO(
        "mysql:host=$host;dbname=$dbname;charset=utf8mb4",
        $username,
        $password
    );

    $pdo->setAttribute(
        PDO::ATTR_ERRMODE,
        PDO::ERRMODE_EXCEPTION
    );

    $pdo->setAttribute(
        PDO::ATTR_DEFAULT_FETCH_MODE,
        PDO::FETCH_ASSOC
    );

    // Samakan CURDATE(), NOW(), dan kolom TIMESTAMP dengan zona PHP.
    $pdo->exec("SET time_zone = '+07:00'");

} catch (PDOException $e) {
    exit("Koneksi database gagal.");
}
