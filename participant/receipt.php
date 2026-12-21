<?php
require_once __DIR__ . '/../includes/auth.php';
requireRole(['participant']);
require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../includes/request.php';

$queueId = jknQueryInt('id', 0, 1);
if ($queueId <= 0) {
    http_response_code(400);
    exit('Nomor struk tidak valid.');
}

$stmt = $pdo->prepare("
    SELECT q.queue_code, q.queue_number, q.queue_date, q.created_at, q.status,
           s.name AS service_name, u.full_name
    FROM queues q
    JOIN services s ON s.id = q.service_id
    JOIN users u ON u.id = q.user_id
    WHERE q.id = ? AND q.user_id = ?
    LIMIT 1
");
$stmt->execute([$queueId, (int)$_SESSION['user_id']]);
$receipt = $stmt->fetch(PDO::FETCH_ASSOC);

if (!$receipt) {
    http_response_code(404);
    exit('Struk tidak ditemukan.');
}

$statusLabels = [
    'waiting' => 'Menunggu',
    'called' => 'Dipanggil',
    'in_progress' => 'Sedang Dilayani',
    'completed' => 'Selesai',
    'cancelled' => 'Dibatalkan',
];

function receiptPdfText(string $value): string
{
    $ascii = iconv('UTF-8', 'ASCII//TRANSLIT//IGNORE', $value);
    if ($ascii !== false) {
        $value = $ascii;
    }
    $value = preg_replace('/[^\x20-\x7E]/', '', $value) ?? '';
    return str_replace(['\\', '(', ')'], ['\\\\', '\\(', '\\)'], $value);
}

$date = date('d-m-Y', strtotime($receipt['queue_date']));
$time = $receipt['created_at'] ? date('H:i', strtotime($receipt['created_at'])) . ' WIB' : '-';
$statusLabel = $statusLabels[$receipt['status']] ?? 'Tidak diketahui';
$content = '';
$fillRect = static function (float $r, float $g, float $b, int $x, int $y, int $w, int $h) use (&$content): void {
    $content .= sprintf("%.3f %.3f %.3f rg %d %d %d %d re f\n", $r, $g, $b, $x, $y, $w, $h);
};
$strokeRect = static function (float $r, float $g, float $b, int $x, int $y, int $w, int $h) use (&$content): void {
    $content .= sprintf("%.3f %.3f %.3f RG 1 w %d %d %d %d re S\n", $r, $g, $b, $x, $y, $w, $h);
};
$drawText = static function (string $text, int $x, int $y, int $size = 11, bool $bold = false, array $color = [0.12, 0.20, 0.31]) use (&$content): void {
    $font = $bold ? 'F2' : 'F1';
    $content .= sprintf("%.3f %.3f %.3f rg BT /%s %d Tf %d %d Td (%s) Tj ET\n", $color[0], $color[1], $color[2], $font, $size, $x, $y, receiptPdfText($text));
};

// Kartu struk dengan header biru, nomor antrean yang menonjol, dan tabel detail.
$fillRect(0.94, 0.97, 1.00, 0, 0, 595, 842);
$fillRect(1.00, 1.00, 1.00, 45, 70, 505, 720);
$strokeRect(0.79, 0.86, 0.94, 45, 70, 505, 720);
$fillRect(0.08, 0.31, 0.62, 45, 690, 505, 100);
$fillRect(0.16, 0.57, 0.84, 45, 686, 505, 4);
$drawText('JKNFlow', 75, 748, 24, true, [1, 1, 1]);
$drawText('BUKTI PENDAFTARAN ANTREAN', 75, 722, 11, true, [0.84, 0.93, 1]);
$drawText('LAYANAN ANTREAN DIGITAL', 75, 704, 8, false, [0.84, 0.93, 1]);

$drawText('NOMOR ANTREAN', 75, 650, 9, true, [0.30, 0.42, 0.56]);
$fillRect(0.91, 0.96, 1.00, 75, 530, 445, 98);
$strokeRect(0.78, 0.88, 0.98, 75, 530, 445, 98);
$drawText((string)$receipt['queue_code'], 95, 566, 34, true, [0.07, 0.31, 0.63]);
$drawText('Nomor urut ' . (int)$receipt['queue_number'], 95, 544, 10, false, [0.30, 0.42, 0.56]);

$drawText('DETAIL PENDAFTARAN', 75, 503, 10, true, [0.08, 0.31, 0.62]);
$rows = [
    ['Nama peserta', (string)$receipt['full_name']],
    ['Layanan', (string)$receipt['service_name']],
    ['Tanggal antrean', $date],
    ['Waktu daftar', $time],
    ['Status', $statusLabel],
];
$rowY = 452;
foreach ($rows as $index => [$label, $value]) {
    $fillRect($index % 2 === 0 ? 0.95 : 0.98, $index % 2 === 0 ? 0.98 : 0.99, 1.00, 75, $rowY - 9, 445, 38);
    $drawText($label, 89, $rowY + 5, 9, false, [0.35, 0.45, 0.57]);
    $drawText($value, 260, $rowY + 4, 10, true, [0.10, 0.20, 0.32]);
    $rowY -= 42;
}
$fillRect(0.08, 0.31, 0.62, 75, 186, 445, 1);
$drawText('Simpan struk ini dan tunjukkan kepada petugas.', 75, 155, 10, true, [0.08, 0.31, 0.62]);
$drawText('Mohon datang sesuai antrean dan pantau panggilan petugas.', 75, 136, 9, false, [0.35, 0.45, 0.57]);
$drawText('Struk dibuat pada ' . date('d-m-Y H:i') . ' WIB', 75, 96, 8, false, [0.48, 0.56, 0.65]);

$objects = [
    '<< /Type /Catalog /Pages 2 0 R >>',
    '<< /Type /Pages /Kids [3 0 R] /Count 1 >>',
    '<< /Type /Page /Parent 2 0 R /MediaBox [0 0 595 842] /Resources << /Font << /F1 4 0 R /F2 5 0 R >> >> /Contents 6 0 R >>',
    '<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica >>',
    '<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica-Bold >>',
    '<< /Length ' . strlen($content) . " >>\nstream\n" . $content . "endstream",
];

$pdf = "%PDF-1.4\n%\xE2\xE3\xCF\xD3\n";
$offsets = [0];
foreach ($objects as $index => $object) {
    $offsets[] = strlen($pdf);
    $pdf .= ($index + 1) . " 0 obj\n" . $object . "\nendobj\n";
}
$xrefOffset = strlen($pdf);
$pdf .= "xref\n0 " . (count($objects) + 1) . "\n0000000000 65535 f \n";
for ($i = 1; $i <= count($objects); $i++) {
    $pdf .= sprintf("%010d 00000 n \n", $offsets[$i]);
}
$pdf .= "trailer\n<< /Size " . (count($objects) + 1) . " /Root 1 0 R >>\nstartxref\n$xrefOffset\n%%EOF";

$fileName = preg_replace('/[^A-Za-z0-9_-]/', '', $receipt['queue_code']) ?: 'antrean';
header('Content-Type: application/pdf');
header('Content-Disposition: attachment; filename="struk-' . $fileName . '.pdf"');
header('Content-Length: ' . strlen($pdf));
header('Cache-Control: private, no-store, max-age=0');
echo $pdf;
