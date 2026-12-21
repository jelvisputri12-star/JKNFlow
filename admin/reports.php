<?php
require_once __DIR__ . '/../includes/auth.php';
requireRole(['admin']);
require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../includes/request.php';

function reportEscape($value): string
{
    return htmlspecialchars((string)$value, ENT_QUOTES, 'UTF-8');
}

function reportDateIsValid(string $value): bool
{
    $date = DateTimeImmutable::createFromFormat('!Y-m-d', $value);
    return $date !== false && $date->format('Y-m-d') === $value;
}

function reportPdfText(string $text, float $x, float $top, string $font = 'F1', float $size = 7.2, string $color = '0.16 0.22 0.30'): string
{
    $encoded = iconv('UTF-8', 'Windows-1252//TRANSLIT//IGNORE', $text);
    if ($encoded === false) $encoded = '';
    $baseline = 595 - $top - $size;
    return sprintf(
        "BT /%s %.2F Tf %s rg 1 0 0 1 %.2F %.2F Tm <%s> Tj ET\n",
        $font,
        $size,
        $color,
        $x,
        $baseline,
        strtoupper(bin2hex($encoded))
    );
}

function reportPdfRect(float $x, float $top, float $width, float $height, string $color): string
{
    $bottom = 595 - $top - $height;
    return sprintf("%s rg %.2F %.2F %.2F %.2F re f\n", $color, $x, $bottom, $width, $height);
}

function reportPdfLine(float $x1, float $top1, float $x2, float $top2, string $color = '0.84 0.88 0.92'): string
{
    return sprintf("%s RG 0.45 w %.2F %.2F m %.2F %.2F l S\n", $color, $x1, 595 - $top1, $x2, 595 - $top2);
}

function reportPdfFit(string $value, int $maxCharacters): string
{
    $value = trim(preg_replace('/\s+/u', ' ', $value) ?? $value);
    $encoded = iconv('UTF-8', 'Windows-1252//TRANSLIT//IGNORE', $value);
    if ($encoded === false) $encoded = '';
    if (strlen($encoded) <= $maxCharacters) return $value;

    $shortened = substr($encoded, 0, max(0, $maxCharacters - 3));
    $utf8 = iconv('Windows-1252', 'UTF-8//IGNORE', $shortened);
    return ($utf8 === false ? $shortened : $utf8) . '...';
}

function reportBuildPdf(array $rows, string $dateFrom, string $dateTo, string $serviceName, string $officerName, string $statusName, array $statusLabels): string
{
    $columnWidths = [58, 55, 120, 135, 120, 52, 52, 52, 52, 98];
    $columnHeaders = ['Tanggal', 'Nomor', 'Layanan', 'Peserta', 'Petugas', 'Daftar', 'Panggil', 'Mulai', 'Selesai', 'Status'];
    $chunks = array_chunk($rows, 26);
    if (!$chunks) $chunks = [[]];

    $pageContents = [];
    foreach ($chunks as $pageIndex => $pageRows) {
        $content = reportPdfText('Laporan Antrean JKNFlow', 24, 22, 'F2', 17, '0.09 0.28 0.53');
        $content .= reportPdfText(
            'Periode ' . date('d/m/Y', strtotime($dateFrom)) . ' - ' . date('d/m/Y', strtotime($dateTo)) . ' | ' . count($rows) . ' antrean',
            24,
            47,
            'F1',
            9,
            '0.30 0.39 0.50'
        );

        $filters = [];
        if ($serviceName !== '') $filters[] = 'Layanan: ' . $serviceName;
        if ($officerName !== '') $filters[] = 'Petugas: ' . $officerName;
        if ($statusName !== '') $filters[] = 'Status: ' . $statusName;
        $filterText = $filters ? implode(' | ', $filters) : 'Filter: Semua layanan, petugas, dan status';
        $content .= reportPdfText(reportPdfFit($filterText, 145), 24, 64, 'F1', 8, '0.37 0.46 0.57');
        $content .= reportPdfText('Dibuat ' . date('d/m/Y H:i') . ' WIB', 650, 25, 'F1', 7, '0.43 0.51 0.60');

        $tableX = 24;
        $tableTop = 91;
        $headerHeight = 22;
        $rowHeight = 17;
        $tableWidth = array_sum($columnWidths);
        $content .= reportPdfRect($tableX, $tableTop, $tableWidth, $headerHeight, '0.91 0.95 0.99');

        $x = $tableX;
        foreach ($columnHeaders as $index => $heading) {
            $content .= reportPdfText($heading, $x + 4, $tableTop + 7, 'F2', 7.2, '0.17 0.31 0.46');
            $x += $columnWidths[$index];
        }
        $content .= reportPdfLine($tableX, $tableTop + $headerHeight, $tableX + $tableWidth, $tableTop + $headerHeight, '0.68 0.78 0.88');

        foreach ($pageRows as $rowIndex => $row) {
            $rowTop = $tableTop + $headerHeight + ($rowIndex * $rowHeight);
            if ($rowIndex % 2 === 1) {
                $content .= reportPdfRect($tableX, $rowTop, $tableWidth, $rowHeight, '0.975 0.985 0.995');
            }

            $values = [
                date('d/m/Y', strtotime($row['queue_date'])),
                (string)$row['queue_code'],
                (string)$row['service_name'],
                (string)$row['participant_name'],
                (string)($row['officer_name'] ?: 'Belum ditugaskan'),
                $row['created_at'] ? date('H:i', strtotime($row['created_at'])) : '-',
                $row['called_at'] ? date('H:i', strtotime($row['called_at'])) : '-',
                $row['started_at'] ? date('H:i', strtotime($row['started_at'])) : '-',
                $row['completed_at'] ? date('H:i', strtotime($row['completed_at'])) : '-',
                $statusLabels[$row['status']] ?? (string)$row['status']
            ];

            $x = $tableX;
            foreach ($values as $index => $value) {
                $maxCharacters = (int)floor(($columnWidths[$index] - 8) / 3.9);
                $fittedValue = reportPdfFit($value, $maxCharacters);
                $content .= reportPdfText($fittedValue, $x + 4, $rowTop + 5, 'F1', 6.8);
                $x += $columnWidths[$index];
            }
            $content .= reportPdfLine($tableX, $rowTop + $rowHeight, $tableX + $tableWidth, $rowTop + $rowHeight);
        }

        $content .= reportPdfLine(24, 566, 818, 566);
        $content .= reportPdfText('JKNFlow adalah proyek simulasi independen untuk portofolio pengembangan perangkat lunak.', 24, 574, 'F1', 7, '0.43 0.51 0.60');
        $content .= reportPdfText('Halaman ' . ($pageIndex + 1) . ' dari ' . count($chunks), 744, 574, 'F1', 7, '0.43 0.51 0.60');
        $pageContents[] = $content;
    }

    $objects = [
        1 => '<< /Type /Catalog /Pages 2 0 R >>',
        2 => '',
        3 => '<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica /Encoding /WinAnsiEncoding >>',
        4 => '<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica-Bold /Encoding /WinAnsiEncoding >>'
    ];
    $pageReferences = [];
    foreach ($pageContents as $content) {
        $pageObjectId = count($objects) + 1;
        $contentObjectId = $pageObjectId + 1;
        $pageReferences[] = $pageObjectId . ' 0 R';
        $objects[$pageObjectId] = '<< /Type /Page /Parent 2 0 R /MediaBox [0 0 842 595] /Resources << /Font << /F1 3 0 R /F2 4 0 R >> >> /Contents ' . $contentObjectId . ' 0 R >>';
        $objects[$contentObjectId] = '<< /Length ' . strlen($content) . ">>\nstream\n" . $content . "endstream";
    }
    $objects[2] = '<< /Type /Pages /Kids [' . implode(' ', $pageReferences) . '] /Count ' . count($pageReferences) . ' >>';
    ksort($objects);

    $pdf = "%PDF-1.4\n";
    $offsets = [0];
    foreach ($objects as $objectId => $body) {
        $offsets[$objectId] = strlen($pdf);
        $pdf .= $objectId . " 0 obj\n" . $body . "\nendobj\n";
    }
    $xrefOffset = strlen($pdf);
    $size = count($objects) + 1;
    $pdf .= "xref\n0 " . $size . "\n0000000000 65535 f \n";
    for ($objectId = 1; $objectId < $size; $objectId++) {
        $pdf .= sprintf('%010d 00000 n ', $offsets[$objectId]) . "\n";
    }
    $pdf .= "trailer\n<< /Size " . $size . " /Root 1 0 R >>\nstartxref\n" . $xrefOffset . "\n%%EOF";
    return $pdf;
}

$today = date('Y-m-d');
$dateFrom = jknQueryDate('date_from', date('Y-m-d', strtotime('-6 days')));
$dateTo = jknQueryDate('date_to', $today);
if (!reportDateIsValid($dateFrom)) $dateFrom = date('Y-m-d', strtotime('-6 days'));
if (!reportDateIsValid($dateTo)) $dateTo = $today;
if ($dateFrom > $dateTo) {
    [$dateFrom, $dateTo] = [$dateTo, $dateFrom];
}

$services = $pdo->query("SELECT id, name FROM services ORDER BY name ASC")->fetchAll();
$officers = $pdo->query("
    SELECT u.id, u.full_name
    FROM users u
    JOIN roles r ON r.id = u.role_id
    WHERE r.name = 'officer'
    ORDER BY u.full_name ASC
")->fetchAll();

$serviceFilter = jknQueryString('service', '', 20);
$serviceIds = array_map('strval', array_column($services, 'id'));
if ($serviceFilter !== '' && !in_array($serviceFilter, $serviceIds, true)) {
    $serviceFilter = '';
}

$officerFilter = jknQueryString('officer', '', 20);
$officerIds = array_map('strval', array_column($officers, 'id'));
if ($officerFilter !== '' && !in_array($officerFilter, $officerIds, true)) {
    $officerFilter = '';
}

$allowedStatuses = ['waiting', 'called', 'in_progress', 'completed', 'cancelled'];
$statusFilter = jknQueryString('status', '', 30);
if ($statusFilter !== '' && !in_array($statusFilter, $allowedStatuses, true)) {
    $statusFilter = '';
}
$statusLabels = [
    'waiting' => 'Menunggu',
    'called' => 'Dipanggil',
    'in_progress' => 'Sedang Dilayani',
    'completed' => 'Selesai',
    'cancelled' => 'Dibatalkan'
];

$sql = "
    SELECT
        q.id, q.queue_number, q.queue_code, q.queue_date, q.status,
        q.created_at, q.called_at, q.started_at, q.completed_at,
        s.name AS service_name,
        p.full_name AS participant_name,
        o.full_name AS officer_name
    FROM queues q
    JOIN services s ON s.id = q.service_id
    JOIN users p ON p.id = q.user_id
    LEFT JOIN users o ON o.id = q.officer_id
    WHERE q.queue_date BETWEEN :date_from AND :date_to
";
$params = ['date_from' => $dateFrom, 'date_to' => $dateTo];
if ($serviceFilter !== '') {
    $sql .= ' AND q.service_id = :service_id';
    $params['service_id'] = (int)$serviceFilter;
}
if ($officerFilter !== '') {
    $sql .= ' AND q.officer_id = :officer_id';
    $params['officer_id'] = (int)$officerFilter;
}
if ($statusFilter !== '') {
    $sql .= ' AND q.status = :status';
    $params['status'] = $statusFilter;
}
$sql .= "
    ORDER BY q.queue_date DESC, s.name ASC, q.queue_number ASC
";
$stmt = $pdo->prepare($sql);
$stmt->execute($params);
$rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

$filterValues = [
    'date_from' => $dateFrom,
    'date_to' => $dateTo,
    'service' => $serviceFilter,
    'officer' => $officerFilter,
    'status' => $statusFilter
];
$filterQuery = http_build_query($filterValues);

if (($_GET['export'] ?? '') === 'pdf') {
    $serviceName = $serviceFilter !== ''
        ? (string)(array_column($services, 'name', 'id')[(int)$serviceFilter] ?? '')
        : '';
    $officerName = $officerFilter !== ''
        ? (string)(array_column($officers, 'full_name', 'id')[(int)$officerFilter] ?? '')
        : '';
    $statusName = $statusFilter !== '' ? $statusLabels[$statusFilter] : '';
    $pdf = reportBuildPdf($rows, $dateFrom, $dateTo, $serviceName, $officerName, $statusName, $statusLabels);
    $filename = 'laporan-antrean-' . $dateFrom . '-sampai-' . $dateTo . '.pdf';
    header('Content-Type: application/pdf');
    header('Content-Disposition: attachment; filename="' . $filename . '"');
    header('Content-Length: ' . strlen($pdf));
    header('Cache-Control: no-store, no-cache, must-revalidate');
    echo $pdf;
    exit;
}

if (($_GET['export'] ?? '') === 'excel') {
    $filename = 'laporan-antrean-' . $dateFrom . '-sampai-' . $dateTo . '.csv';
    header('Content-Type: text/csv; charset=UTF-8');
    header('Content-Disposition: attachment; filename="' . $filename . '"');
    header('Cache-Control: no-store, no-cache, must-revalidate');

    $output = fopen('php://output', 'wb');
    fwrite($output, "\xEF\xBB\xBF"); // BOM agar Excel mengenali UTF-8.
    $headers = ['Tanggal', 'Nomor Antrean', 'Layanan', 'Peserta', 'Petugas', 'Waktu Daftar', 'Waktu Dipanggil', 'Mulai Dilayani', 'Selesai Dilayani', 'Status'];
    fputcsv($output, $headers, ',', '"', '');

    foreach ($rows as $row) {
        $values = [
            $row['queue_date'],
            $row['queue_code'],
            $row['service_name'],
            $row['participant_name'],
            $row['officer_name'] ?: 'Belum ditugaskan',
            $row['created_at'],
            $row['called_at'] ?: '-',
            $row['started_at'] ?: '-',
            $row['completed_at'] ?: '-',
            $statusLabels[$row['status']] ?? $row['status']
        ];

        // Cegah nilai teks dari database diperlakukan sebagai rumus Excel.
        foreach ($values as &$value) {
            $value = (string)$value;
            if (preg_match('/^[\s]*[=+@-]/u', $value)) {
                $value = "'" . $value;
            }
        }
        unset($value);
        fputcsv($output, $values, ',', '"', '');
    }
    fclose($output);
    exit;
}

require_once __DIR__ . '/../includes/header.php';
?>

<div class="admin-layout">
    <aside class="admin-sidebar">
        <div class="admin-brand">
            <div class="admin-brand-icon"><i class="bi bi-heart-pulse-fill"></i></div>
            <div><strong>JKNFlow</strong><small>Admin Panel</small></div>
        </div>
        <div class="admin-sidebar-label">MENU UTAMA</div>
        <nav class="admin-nav">
            <a href="dashboard.php" class="admin-nav-item"><i class="bi bi-grid-1x2-fill"></i><span>Dashboard</span></a>
            <a href="users.php" class="admin-nav-item"><i class="bi bi-people-fill"></i><span>Manajemen Pengguna</span></a>
            <a href="services.php" class="admin-nav-item"><i class="bi bi-building"></i><span>Manajemen Layanan</span></a>
            <a href="queues.php" class="admin-nav-item"><i class="bi bi-ticket-perforated"></i><span>Monitoring Antrean</span></a>
            <a href="analytics.php" class="admin-nav-item"><i class="bi bi-bar-chart-line-fill"></i><span>Analytics</span></a>
            <a href="reports.php" class="admin-nav-item active"><i class="bi bi-file-earmark-spreadsheet"></i><span>Laporan Antrean</span></a>
        </nav>
        <div class="admin-sidebar-label">SISTEM</div>
        <nav class="admin-nav">
            <a href="display.php" class="admin-nav-item"><i class="bi bi-display"></i><span>Display Antrean</span></a>
            <a href="audit.php" class="admin-nav-item"><i class="bi bi-clock-history"></i><span>Audit Trail</span></a>
        </nav>
        <div class="admin-sidebar-bottom">
            <div class="admin-sidebar-profile">
                <div class="admin-avatar"><i class="bi bi-person-fill"></i></div>
                <div class="admin-profile-text"><strong><?= reportEscape($_SESSION['full_name'] ?? 'Administrator') ?></strong><small>Administrator</small></div>
            </div>
            <a href="../logout.php" class="admin-logout"><i class="bi bi-box-arrow-right"></i> Logout</a>
        </div>
    </aside>

    <main class="admin-main queue-report-main">
        <header class="admin-topbar report-toolbar">
            <div>
                <span class="admin-topbar-label">LAPORAN PELAYANAN</span>
                <h1>Laporan Antrean</h1>
            </div>
            <div class="report-actions">
                <a class="report-export-button excel" href="?<?= reportEscape($filterQuery) ?>&amp;export=excel">
                    <i class="bi bi-file-earmark-spreadsheet"></i> Ekspor Excel
                </a>
                <a class="report-export-button pdf" href="?<?= reportEscape($filterQuery) ?>&amp;export=pdf">
                    <i class="bi bi-file-earmark-pdf"></i> Unduh PDF
                </a>
            </div>
        </header>

        <section class="report-filter-panel">
            <div class="report-section-heading">
                <div><h2>Atur laporan</h2><p>Gunakan filter untuk memilih data yang ingin ditinjau atau diekspor.</p></div>
                <span class="report-result-count" data-live-region="report-count"><strong><?= number_format(count($rows)) ?></strong> antrean</span>
            </div>
            <form method="GET" class="report-filter-grid">
                <label>Tanggal mulai<input type="date" name="date_from" value="<?= reportEscape($dateFrom) ?>" required></label>
                <label>Tanggal akhir<input type="date" name="date_to" value="<?= reportEscape($dateTo) ?>" required></label>
                <label>Layanan
                    <select name="service"><option value="">Semua layanan</option>
                        <?php foreach ($services as $service): ?>
                            <option value="<?= (int)$service['id'] ?>" <?= $serviceFilter === (string)$service['id'] ? 'selected' : '' ?>><?= reportEscape($service['name']) ?></option>
                        <?php endforeach; ?>
                    </select>
                </label>
                <label>Petugas
                    <select name="officer"><option value="">Semua petugas</option>
                        <?php foreach ($officers as $officer): ?>
                            <option value="<?= (int)$officer['id'] ?>" <?= $officerFilter === (string)$officer['id'] ? 'selected' : '' ?>><?= reportEscape($officer['full_name']) ?></option>
                        <?php endforeach; ?>
                    </select>
                </label>
                <label>Status
                    <select name="status"><option value="">Semua status</option>
                        <?php foreach ($allowedStatuses as $status): ?>
                            <option value="<?= reportEscape($status) ?>" <?= $statusFilter === $status ? 'selected' : '' ?>><?= reportEscape($statusLabels[$status]) ?></option>
                        <?php endforeach; ?>
                    </select>
                </label>
                <div class="report-filter-actions">
                    <button type="submit"><i class="bi bi-funnel"></i> Terapkan filter</button>
                    <a href="reports.php">Reset</a>
                </div>
            </form>
        </section>

        <section class="report-table-panel">
            <div class="report-table-wrap">
                <table class="admin-table report-table">
                    <thead><tr><th>Tanggal</th><th>Nomor</th><th>Layanan</th><th>Peserta</th><th>Petugas</th><th>Daftar</th><th>Dipanggil</th><th>Mulai</th><th>Selesai</th><th>Status</th></tr></thead>
                    <tbody data-live-region="report-rows">
                    <?php if (empty($rows)): ?>
                        <tr><td colspan="10"><div class="admin-empty"><i class="bi bi-inbox"></i><span>Tidak ada antrean yang cocok dengan filter ini.</span></div></td></tr>
                    <?php else: ?>
                        <?php foreach ($rows as $row): ?>
                            <tr>
                                <td><?= reportEscape(date('d/m/Y', strtotime($row['queue_date']))) ?></td>
                                <td><strong><?= reportEscape($row['queue_code']) ?></strong></td>
                                <td><?= reportEscape($row['service_name']) ?></td>
                                <td><?= reportEscape($row['participant_name']) ?></td>
                                <td><?= reportEscape($row['officer_name'] ?: 'Belum ditugaskan') ?></td>
                                <td><?= reportEscape($row['created_at'] ? date('H:i', strtotime($row['created_at'])) : '-') ?></td>
                                <td><?= reportEscape($row['called_at'] ? date('H:i', strtotime($row['called_at'])) : '-') ?></td>
                                <td><?= reportEscape($row['started_at'] ? date('H:i', strtotime($row['started_at'])) : '-') ?></td>
                                <td><?= reportEscape($row['completed_at'] ? date('H:i', strtotime($row['completed_at'])) : '-') ?></td>
                                <td><span class="report-status report-status-<?= reportEscape($row['status']) ?>"><?= reportEscape($statusLabels[$row['status']] ?? $row['status']) ?></span></td>
                            </tr>
                        <?php endforeach; ?>
                    <?php endif; ?>
                    </tbody>
                </table>
            </div>
            <p class="report-print-footnote">JKNFlow adalah proyek simulasi independen untuk portofolio pengembangan perangkat lunak.</p>
        </section>
        <footer class="admin-page-footer"><span><i class="bi bi-shield-check"></i> JKNFlow Independent Simulation</span><span>&copy; <?= date('Y') ?> JKNFlow</span></footer>
    </main>
</div>

<?php require_once __DIR__ . '/../includes/footer.php'; ?>
