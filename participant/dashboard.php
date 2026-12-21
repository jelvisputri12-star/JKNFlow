<?php
require_once __DIR__ . '/../includes/auth.php';
requireRole(['participant']);
require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../includes/request.php';

if (jknPostHasInvalidShape()) {
    http_response_code(400);
    exit('Format data permintaan tidak valid. Silakan muat ulang halaman.');
}

date_default_timezone_set('Asia/Jakarta');

$userId = (int)$_SESSION['user_id'];
$userName = $_SESSION['full_name'] ?? 'Peserta';
$userEmail = $_SESSION['email'] ?? '';
$today = date('Y-m-d');

// ==========================================================
// CSRF TOKEN
// ==========================================================
if (empty($_SESSION['csrf_token'])) {
    $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
}

$csrfToken = $_SESSION['csrf_token'];

// ==========================================================
// PROSES PENDAFTARAN ANTREAN
// ==========================================================
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['register_queue'])) {

    $submittedToken = $_POST['csrf_token'] ?? '';
    $serviceId = (int)($_POST['service_id'] ?? 0);

    if (
        !is_string($submittedToken) ||
        !hash_equals($csrfToken, $submittedToken)
    ) {
        $_SESSION['participant_flash'] = [
            'type' => 'danger',
            'message' => 'Permintaan tidak valid. Silakan muat ulang halaman.'
        ];

    } elseif ($serviceId <= 0) {

        $_SESSION['participant_flash'] = [
            'type' => 'danger',
            'message' => 'Silakan pilih layanan terlebih dahulu.'
        ];

    } else {

        try {
            $pdo->beginTransaction();

            // Kunci layanan untuk menjaga konsistensi nomor antrean.
            $serviceStmt = $pdo->prepare("
                SELECT id, name, prefix, daily_queue_limit, opening_time, closing_time
                FROM services
                WHERE id = ? AND is_active = 1
                FOR UPDATE
            ");

            $serviceStmt->execute([$serviceId]);
            $service = $serviceStmt->fetch(PDO::FETCH_ASSOC);

            if (!$service) {
                throw new Exception(
                    'Layanan tidak tersedia atau sudah tidak aktif.'
                );
            }

            // Cegah pendaftaran layanan yang sama dalam sehari.
            $duplicateStmt = $pdo->prepare("
                SELECT id
                FROM queues
                WHERE user_id = ?
                  AND service_id = ?
                  AND queue_date = ?
                LIMIT 1
            ");

            $duplicateStmt->execute([
                $userId,
                $serviceId,
                $today
            ]);

            if ($duplicateStmt->fetch()) {
                throw new Exception(
                    'Anda sudah mendaftar antrean untuk layanan ini hari ini.'
                );
            }

            if ($service['daily_queue_limit'] !== null) {
                $capacityStmt = $pdo->prepare("
                    SELECT COUNT(*)
                    FROM queues
                    WHERE service_id = ?
                      AND queue_date = ?
                      AND status <> 'cancelled'
                ");
                $capacityStmt->execute([$serviceId, $today]);
                $activeQueueCount = (int)$capacityStmt->fetchColumn();

                if ($activeQueueCount >= (int)$service['daily_queue_limit']) {
                    throw new Exception('Kuota antrean layanan ini hari ini sudah penuh. Silakan pilih layanan lain atau coba kembali besok.');
                }
            }

            if ($service['opening_time'] !== null && $service['closing_time'] !== null) {
                $currentWibTime = date('H:i:s');
                if ($currentWibTime < $service['opening_time'] || $currentWibTime >= $service['closing_time']) {
                    throw new Exception(
                        'Pendaftaran layanan ini hanya dibuka pukul '
                        . substr($service['opening_time'], 0, 5) . ' sampai '
                        . substr($service['closing_time'], 0, 5) . ' WIB.'
                    );
                }
            }

            // Ambil nomor antrean terakhir.
            $numberStmt = $pdo->prepare("
                SELECT COALESCE(MAX(queue_number), 0)
                FROM queues
                WHERE service_id = ?
                  AND queue_date = ?
            ");

            $numberStmt->execute([
                $serviceId,
                $today
            ]);

            $queueNumber = (int)$numberStmt->fetchColumn() + 1;

            // Bentuk kode antrean.
            $queueCode = $service['prefix'] . str_pad(
                (string)$queueNumber,
                3,
                '0',
                STR_PAD_LEFT
            );

            // Simpan antrean.
            $insertStmt = $pdo->prepare("
                INSERT INTO queues (
                    service_id,
                    user_id,
                    queue_date,
                    queue_number,
                    queue_code,
                    status
                ) VALUES (?, ?, ?, ?, ?, 'waiting')
            ");

            $insertStmt->execute([
                $serviceId,
                $userId,
                $today,
                $queueNumber,
                $queueCode
            ]);

            $pdo->commit();

            $_SESSION['participant_flash'] = [
                'type' => 'success',
                'message' => 'Pendaftaran berhasil! Nomor antrean Anda: ' . $queueCode
            ];

        } catch (Throwable $e) {

            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }

            error_log(
                'JKNFlow participant registration: ' . $e->getMessage()
            );

            $_SESSION['participant_flash'] = [
                'type' => 'danger',
                'message' => $e instanceof Exception
                    ? $e->getMessage()
                    : 'Pendaftaran antrean gagal. Silakan coba kembali.'
            ];
        }
    }

    header('Location: dashboard.php');
    exit;
}

// ==========================================================
// PROSES PEMBATALAN ANTREAN PESERTA
// Peserta hanya dapat membatalkan antrean miliknya yang masih
// menunggu pada hari ini. Baris dikunci agar status tidak berubah
// di antara pemeriksaan dan penyimpanan.
// ==========================================================
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['cancel_queue'])) {
    $submittedToken = $_POST['csrf_token'] ?? '';
    $queueId = filter_var($_POST['queue_id'] ?? null, FILTER_VALIDATE_INT);

    if (!is_string($submittedToken) || !hash_equals($csrfToken, $submittedToken)) {
        $_SESSION['participant_flash'] = [
            'type' => 'danger',
            'message' => 'Permintaan tidak valid. Silakan muat ulang halaman.'
        ];
    } elseif ($queueId === false || $queueId <= 0) {
        $_SESSION['participant_flash'] = [
            'type' => 'danger',
            'message' => 'Antrean yang dipilih tidak valid.'
        ];
    } else {
        try {
            $pdo->beginTransaction();

            $queueStmt = $pdo->prepare("
                SELECT q.id, q.queue_code, q.status, q.queue_date, s.name AS service_name
                FROM queues q
                JOIN services s ON s.id = q.service_id
                WHERE q.id = ? AND q.user_id = ?
                LIMIT 1
                FOR UPDATE
            ");
            $queueStmt->execute([$queueId, $userId]);
            $queue = $queueStmt->fetch(PDO::FETCH_ASSOC);

            if (!$queue) {
                throw new RuntimeException('Antrean tidak ditemukan atau bukan milik akun Anda.');
            }
            if ($queue['queue_date'] !== $today) {
                throw new RuntimeException('Antrean hanya dapat dibatalkan pada hari pendaftaran.');
            }
            if ($queue['status'] !== 'waiting') {
                throw new RuntimeException('Antrean hanya dapat dibatalkan selama masih menunggu.');
            }

            $updateStmt = $pdo->prepare("
                UPDATE queues
                SET status = 'cancelled'
                WHERE id = ? AND user_id = ? AND queue_date = ? AND status = 'waiting'
            ");
            $updateStmt->execute([$queueId, $userId, $today]);
            if ($updateStmt->rowCount() !== 1) {
                throw new RuntimeException('Status antrean berubah. Muat ulang halaman sebelum mencoba kembali.');
            }

            $note = 'Peserta membatalkan antrean ' . $queue['queue_code'] . '.';
            $queueLogStmt = $pdo->prepare("
                INSERT INTO queue_logs (queue_id, old_status, new_status, note, changed_by, created_at)
                VALUES (?, 'waiting', 'cancelled', ?, ?, NOW())
            ");
            $queueLogStmt->execute([$queueId, $note, $userId]);

            $auditStmt = $pdo->prepare("
                INSERT INTO audit_logs (user_id, action, entity_type, entity_id, details, created_at)
                VALUES (?, 'cancel_queue', 'queue', ?, ?, NOW())
            ");
            $auditStmt->execute([
                $userId,
                $queueId,
                'Peserta membatalkan antrean ' . $queue['queue_code'] . ' pada layanan ' . $queue['service_name'] . '.'
            ]);

            $pdo->commit();
            $_SESSION['participant_flash'] = [
                'type' => 'success',
                'message' => 'Antrean ' . $queue['queue_code'] . ' berhasil dibatalkan.'
            ];
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            if ($e instanceof RuntimeException) {
                $_SESSION['participant_flash'] = [
                    'type' => 'danger',
                    'message' => $e->getMessage()
                ];
            } else {
                error_log('JKNFlow participant cancellation: ' . $e->getMessage());
                $_SESSION['participant_flash'] = [
                    'type' => 'danger',
                    'message' => 'Pembatalan antrean gagal disimpan. Silakan coba kembali.'
                ];
            }
        }
    }

    header('Location: dashboard.php');
    exit;
}

// ==========================================================
// FLASH MESSAGE
// ==========================================================
$message = '';
$messageType = 'success';

if (isset($_SESSION['participant_flash'])) {

    $flash = $_SESSION['participant_flash'];

    $message = $flash['message'] ?? '';
    $messageType = $flash['type'] ?? 'success';

    unset($_SESSION['participant_flash']);
}

// ==========================================================
// HELPER FUNCTIONS
// ==========================================================
function participantEscape($value): string
{
    return htmlspecialchars(
        (string)$value,
        ENT_QUOTES,
        'UTF-8'
    );
}

function participantStatusLabel($status): string
{
    $labels = [
        'waiting' => 'Menunggu',
        'called' => 'Dipanggil',
        'in_progress' => 'Sedang Dilayani',
        'completed' => 'Selesai',
        'cancelled' => 'Dibatalkan'
    ];

    return $labels[$status] ?? 'Tidak diketahui';
}

function participantStatusClass($status): string
{
    $classes = [
        'waiting' => 'waiting',
        'called' => 'called',
        'in_progress' => 'progress',
        'completed' => 'completed',
        'cancelled' => 'cancelled'
    ];

    return $classes[$status] ?? 'unknown';
}

function participantQueueStep($status): int
{
    $steps = [
        'waiting' => 1,
        'called' => 2,
        'in_progress' => 3,
        'completed' => 4
    ];

    return $steps[$status] ?? 1;
}

// ==========================================================
// DATA LAYANAN AKTIF
// ==========================================================
$servicesStmt = $pdo->prepare("
    SELECT
        s.id,
        s.name,
        s.prefix,
        s.description,
        s.daily_queue_limit,
        s.opening_time,
        s.closing_time,
        (
            SELECT COUNT(*)
            FROM queues q
            WHERE q.service_id = s.id
              AND q.queue_date = ?
              AND q.status <> 'cancelled'
        ) AS today_active_count
    FROM services s
    WHERE s.is_active = 1
    ORDER BY s.name ASC
");

$servicesStmt->execute([$today]);
$services = $servicesStmt->fetchAll(PDO::FETCH_ASSOC);

// ==========================================================
// RIWAYAT ANTREAN
// ==========================================================
$historyStmt = $pdo->prepare("
    SELECT
        q.id,
        q.service_id,
        q.queue_number,
        q.queue_code,
        q.queue_date,
        q.status,
        q.created_at,
        q.called_at,
        q.started_at,
        q.completed_at,
        s.name AS service_name,
        s.prefix AS service_prefix
    FROM queues q
    JOIN services s ON s.id = q.service_id
    WHERE q.user_id = ?
    ORDER BY
        q.queue_date DESC,
        q.queue_number DESC
");

$historyStmt->execute([$userId]);
$history = $historyStmt->fetchAll(PDO::FETCH_ASSOC);

// ==========================================================
// ANTREAN HARI INI
// ==========================================================
$todayQueues = [];

foreach ($history as $queue) {

    if ($queue['queue_date'] === $today) {
        $todayQueues[] = $queue;
    }
}

// Statistik.
$todayTotal = count($todayQueues);
$todayWaiting = 0;
$todayCalled = 0;
$todayProgress = 0;
$todayCompleted = 0;
$todayCancelled = 0;

$activeQueues = [];

foreach ($todayQueues as $queue) {

    switch ($queue['status']) {

        case 'waiting':
            $todayWaiting++;
            $activeQueues[] = $queue;
            break;

        case 'called':
            $todayCalled++;
            $activeQueues[] = $queue;
            break;

        case 'in_progress':
            $todayProgress++;
            $activeQueues[] = $queue;
            break;

        case 'completed':
            $todayCompleted++;
            break;

        case 'cancelled':
            $todayCancelled++;
            break;
    }
}

$hasActiveQueue = !empty($activeQueues);


/* ==========================================================
   POSISI ANTREAN DAN ESTIMASI WAKTU TUNGGU
========================================================== */

require_once __DIR__ . '/../includes/queue_estimation.php';
$activeQueues = enrichParticipantQueueEstimates($pdo, $activeQueues, $today);

require_once __DIR__ . '/../includes/header.php';
?>

<style>
/* ==========================================================
   PARTICIPANT DASHBOARD
========================================================== */

.participant-page {
    min-height: calc(100vh - 70px);
    padding: 30px 0 55px;
    background: #F3F7FC;
}

.participant-container {
    width: min(1380px, 94%);
    margin: 0 auto;
}

/* TOPBAR */

.participant-topbar {
    display: flex;
    align-items: center;
    justify-content: space-between;
    gap: 18px;
    flex-wrap: wrap;
    margin-bottom: 25px;
}

.participant-brand {
    display: flex;
    align-items: center;
    gap: 12px;
}

.participant-brand-icon {
    width: 48px;
    height: 48px;
    display: grid;
    place-items: center;
    border-radius: 15px;
    color: #fff;
    background: linear-gradient(135deg, #288FE5, #1456B8);
    box-shadow: 0 8px 20px rgba(33,112,195,.2);
    font-size: 21px;
}

.participant-brand-name strong {
    display: block;
    color: #174678;
    font-size: 19px;
    font-weight: 850;
    letter-spacing: -.4px;
}

.participant-brand-name small {
    color: #8A9AAF;
    font-size: 10px;
    letter-spacing: .7px;
}

.participant-topbar-right {
    display: flex;
    align-items: center;
    gap: 13px;
}

.participant-date {
    display: flex;
    align-items: center;
    gap: 7px;
    padding: 10px 13px;
    border: 1px solid #E3EAF2;
    border-radius: 11px;
    background: #fff;
    color: #63768D;
    font-size: 11px;
    font-weight: 650;
}

.participant-logout {
    display: inline-flex;
    align-items: center;
    gap: 7px;
    padding: 10px 14px;
    border-radius: 11px;
    border: 1px solid #F2DDE0;
    color: #CF5360;
    background: #FFF7F7;
    text-decoration: none;
    font-size: 11px;
    font-weight: 750;
    transition: .2s ease;
}

.participant-logout:hover {
    color: #B83240;
    background: #FFEDEE;
}

.participant-account-switch {
    display: inline-flex;
    align-items: center;
    gap: 7px;
    padding: 10px 14px;
    border: 1px solid #D6E7F8;
    border-radius: 11px;
    background: #F5FAFF;
    color: #176EBB;
    text-decoration: none;
    font-size: 11px;
    font-weight: 750;
}

/* HERO */

.participant-hero {
    position: relative;
    overflow: hidden;
    display: flex;
    align-items: center;
    justify-content: space-between;
    gap: 25px;
    min-height: 225px;
    padding: 32px 38px;
    margin-bottom: 22px;
    border-radius: 23px;
    color: #fff;
    background: linear-gradient(
        120deg,
        #1456B8 0%,
        #1979D0 55%,
        #39A2E8 100%
    );
    box-shadow: 0 15px 35px rgba(25,103,183,.16);
}

.participant-hero::before {
    content: "";
    position: absolute;
    width: 310px;
    height: 310px;
    right: 8%;
    top: -190px;
    border: 1px solid rgba(255,255,255,.12);
    border-radius: 50%;
}

.participant-hero::after {
    content: "";
    position: absolute;
    width: 230px;
    height: 230px;
    right: -60px;
    bottom: -145px;
    border: 38px solid rgba(255,255,255,.07);
    border-radius: 50%;
}

.participant-hero-content {
    position: relative;
    z-index: 1;
    max-width: 650px;
}

.participant-hero-tag {
    display: inline-flex;
    align-items: center;
    gap: 7px;
    padding: 7px 11px;
    margin-bottom: 16px;
    border: 1px solid rgba(255,255,255,.2);
    border-radius: 30px;
    background: rgba(255,255,255,.12);
    color: #EAF6FF;
    font-size: 10px;
    font-weight: 750;
    letter-spacing: .6px;
}

.participant-hero h1 {
    margin: 0 0 9px;
    color: #fff;
    font-size: clamp(25px, 3vw, 34px);
    font-weight: 850;
    letter-spacing: -.8px;
}

.participant-hero p {
    max-width: 520px;
    margin: 0;
    color: rgba(255,255,255,.82);
    font-size: 13px;
    line-height: 1.8;
}
.participant-hero-account {
    display: block;
    margin-top: 9px;
    color: rgba(255,255,255,.78);
    font-size: 11px;
    overflow-wrap: anywhere;
}

.participant-hero-art {
    position: relative;
    z-index: 1;
    width: 150px;
    height: 150px;
    flex: 0 0 150px;
    display: grid;
    place-items: center;
    border: 1px solid rgba(255,255,255,.18);
    border-radius: 35px;
    background: rgba(255,255,255,.12);
    color: #fff;
    font-size: 68px;
    transform: rotate(4deg);
}

/* ALERT */

.participant-alert {
    display: flex;
    align-items: flex-start;
    gap: 11px;
    padding: 15px 17px;
    margin-bottom: 22px;
    border: 1px solid transparent;
    border-radius: 13px;
    font-size: 12px;
    line-height: 1.7;
}

.participant-alert.success {
    color: #15744F;
    border-color: #CDEDDD;
    background: #EDFAF4;
}

.participant-alert.danger {
    color: #B83E4D;
    border-color: #F3D5D9;
    background: #FFF3F4;
}

.participant-alert i {
    margin-top: 1px;
    font-size: 17px;
}


/* ==========================================================
   NOTIFIKASI ANTREAN DIPANGGIL
========================================================== */

.participant-call-notification {
    display: none;
    position: relative;
    overflow: hidden;
    padding: 22px;
    margin-bottom: 22px;
    border: 2px solid #B8E8D0;
    border-radius: 18px;
    background: linear-gradient(120deg, #ECFDF5, #DDF8EC);
    box-shadow: 0 8px 24px rgba(22, 163, 104, .10);
    animation: participantCallPulse 1.8s ease-in-out infinite;
}

.participant-call-notification.show {
    display: block;
}

.participant-call-notification-inner {
    display: flex;
    align-items: flex-start;
    gap: 16px;
}

.participant-call-notification-icon {
    width: 55px;
    height: 55px;
    flex: 0 0 55px;
    display: grid;
    place-items: center;
    border-radius: 16px;
    background: #16A36A;
    color: #fff;
    font-size: 25px;
}

.participant-call-notification-content {
    flex: 1;
}

.participant-call-notification h3 {
    margin: 0 0 7px;
    color: #11784D;
    font-size: 17px;
    font-weight: 850;
}

.participant-call-notification p {
    margin: 0;
    color: #38775A;
    font-size: 12px;
    line-height: 1.8;
}

.participant-call-notification-codes {
    display: flex;
    flex-wrap: wrap;
    gap: 10px;
    margin-top: 13px;
}

.participant-call-notification-code {
    display: inline-flex;
    align-items: center;
    gap: 8px;
    padding: 10px 15px;
    border-radius: 12px;
    background: #16A36A;
    color: #fff;
    font-size: 18px;
    font-weight: 850;
}

.participant-notification-toggle {
    margin-top: 12px;
    padding: 8px 12px;
    border: 1px solid #B9D5F4;
    border-radius: 10px;
    background: #EFF6FF;
    color: #1455A0;
    font: inherit;
    font-size: 12px;
    font-weight: 750;
    cursor: pointer;
}

.participant-notification-toggle:disabled {
    cursor: default;
    opacity: .75;
}

.participant-live-status {
    display: none;
    align-items: flex-start;
    gap: 12px;
    margin: 0 0 18px;
    padding: 14px 16px;
    border: 1px solid #B9D8F5;
    border-radius: 14px;
    background: #EFF7FF;
    color: #174B7E;
}

.participant-live-status.show { display: flex; }
.participant-live-status i { color: #16835F; font-size: 18px; }
.participant-live-status strong { display: block; margin-bottom: 2px; }
.participant-live-status span { font-size: 13px; }

@keyframes participantCallPulse {
    0%, 100% {
        box-shadow: 0 8px 24px rgba(22, 163, 104, .10);
    }
    50% {
        box-shadow: 0 8px 28px rgba(22, 163, 104, .20);
    }
}

@media (max-width: 600px) {
    .participant-call-notification {
        padding: 16px;
    }

    .participant-call-notification-inner {
        gap: 11px;
    }

    .participant-call-notification-icon {
        width: 43px;
        height: 43px;
        flex-basis: 43px;
        border-radius: 12px;
        font-size: 20px;
    }

    .participant-call-notification h3 {
        font-size: 15px;
    }

    .participant-call-notification-code {
        font-size: 15px;
    }
}

/* STATISTICS */

.participant-stats {
    display: grid;
    grid-template-columns: repeat(5, minmax(0, 1fr));
    gap: 15px;
    margin-bottom: 23px;
}

.participant-stat {
    display: flex;
    align-items: center;
    gap: 13px;
    padding: 19px;
    border: 1px solid #E6EDF5;
    border-radius: 16px;
    background: #fff;
    box-shadow: 0 5px 18px rgba(31,65,105,.035);
}

.participant-stat-icon {
    width: 45px;
    height: 45px;
    flex: 0 0 45px;
    display: grid;
    place-items: center;
    border-radius: 13px;
    font-size: 19px;
}

.participant-stat-icon.total {
    color: #2875C5;
    background: #EAF4FF;
}

.participant-stat-icon.waiting {
    color: #B98225;
    background: #FFF5E5;
}

.participant-stat-icon.progress {
    color: #7654C8;
    background: #F1ECFF;
}

.participant-stat-icon.completed {
    color: #15966A;
    background: #E8F8F1;
}

.participant-stat-icon.cancelled {
    color: #C2414B;
    background: #FEF2F2;
}

.participant-stat small {
    display: block;
    margin-bottom: 5px;
    color: #8493A6;
    font-size: 10px;
}

.participant-stat strong {
    display: block;
    color: #1D3B5F;
    font-size: 24px;
    line-height: 1;
    font-weight: 850;
}

/* MAIN GRID */

.participant-main-grid {
    display: grid;
    grid-template-columns: minmax(0, 1.08fr) minmax(320px, .92fr);
    gap: 20px;
    align-items: start;
}

.participant-panel {
    border: 1px solid #E5EDF5;
    border-radius: 19px;
    background: #fff;
    box-shadow: 0 6px 20px rgba(31,65,105,.035);
    overflow: hidden;
}

.participant-panel-heading {
    display: flex;
    align-items: center;
    justify-content: space-between;
    gap: 12px;
    padding: 21px 23px;
    border-bottom: 1px solid #EDF2F7;
}

.participant-panel-title {
    display: flex;
    align-items: center;
    gap: 11px;
}

.participant-panel-title-icon {
    width: 39px;
    height: 39px;
    display: grid;
    place-items: center;
    border-radius: 12px;
    color: #2479C8;
    background: #EAF4FF;
    font-size: 17px;
}

.participant-panel-heading h2 {
    margin: 0 0 4px;
    color: #1E3D63;
    font-size: 15px;
    font-weight: 800;
}

.participant-panel-heading p {
    margin: 0;
    color: #91A0B2;
    font-size: 10px;
}

.participant-panel-body {
    padding: 22px 23px;
}

/* FORM */

.participant-form-intro {
    margin-bottom: 20px;
    padding: 15px;
    border: 1px solid #E5F0FB;
    border-radius: 13px;
    background: #F5FAFF;
}

.participant-form-intro strong {
    display: block;
    margin-bottom: 5px;
    color: #245787;
    font-size: 12px;
}

.participant-form-intro p {
    margin: 0;
    color: #7D91A8;
    font-size: 11px;
    line-height: 1.7;
}

.participant-form-label {
    display: block;
    margin-bottom: 9px;
    color: #405772;
    font-size: 11px;
    font-weight: 750;
}

.participant-select {
    width: 100%;
    min-height: 48px;
    padding: 0 14px;
    border: 1px solid #DCE6F0;
    border-radius: 11px;
    outline: none;
    background: #fff;
    color: #344B65;
    font-family: inherit;
    font-size: 12px;
    transition: .2s ease;
}

.participant-select:focus {
    border-color: #5CA1E3;
    box-shadow: 0 0 0 3px rgba(45,132,210,.10);
}

.participant-service-info {
    display: flex;
    align-items: flex-start;
    gap: 11px;
    min-height: 70px;
    padding: 13px;
    margin-top: 13px;
    border: 1px dashed #DCE8F4;
    border-radius: 12px;
    background: #FBFDFF;
}

.participant-service-info-icon {
    width: 36px;
    height: 36px;
    flex: 0 0 36px;
    display: grid;
    place-items: center;
    border-radius: 10px;
    color: #2875C5;
    background: #EAF4FF;
}

.participant-service-info strong {
    display: block;
    margin-bottom: 4px;
    color: #3A5572;
    font-size: 11px;
}

.participant-service-info span {
    display: block;
    color: #8A9CAF;
    font-size: 10px;
    line-height: 1.6;
}

.participant-submit {
    width: 100%;
    min-height: 47px;
    display: flex;
    align-items: center;
    justify-content: center;
    gap: 9px;
    margin-top: 19px;
    border: 0;
    border-radius: 11px;
    color: #fff;
    background: linear-gradient(110deg, #1767BE, #288FE0);
    box-shadow: 0 8px 18px rgba(34,116,197,.16);
    font-family: inherit;
    font-size: 12px;
    font-weight: 800;
    cursor: pointer;
    transition: .2s ease;
}

.participant-submit:hover {
    filter: brightness(.96);
    transform: translateY(-1px);
    box-shadow: 0 11px 22px rgba(34,116,197,.2);
}

.participant-submit:disabled {
    opacity: .55;
    cursor: not-allowed;
    transform: none;
}

.participant-form-note {
    display: flex;
    align-items: flex-start;
    gap: 7px;
    margin-top: 14px;
    color: #96A4B5;
    font-size: 10px;
    line-height: 1.7;
}

.participant-form-note i {
    color: #4E9BD9;
    margin-top: 1px;
}

/* NO SERVICE */

.participant-no-service {
    padding: 24px 17px;
    border-radius: 13px;
    text-align: center;
    background: #FFF8E9;
    color: #96702C;
}

.participant-no-service i {
    display: block;
    margin-bottom: 9px;
    font-size: 27px;
}

.participant-no-service strong {
    display: block;
    margin-bottom: 5px;
    font-size: 12px;
}

.participant-no-service span {
    font-size: 10px;
    line-height: 1.6;
}

/* ACTIVE QUEUE */

.participant-active-list {
    display: flex;
    flex-direction: column;
    gap: 13px;
}

.participant-active-card {
    padding: 16px;
    border: 1px solid #E4EDF6;
    border-radius: 14px;
    background: #FBFDFF;
}

.participant-active-top {
    display: flex;
    justify-content: space-between;
    align-items: flex-start;
    gap: 10px;
    margin-bottom: 15px;
}

.participant-active-service {
    color: #8293A7;
    font-size: 10px;
}

.participant-active-code {
    display: block;
    margin-top: 4px;
    color: #176FC0;
    font-size: 22px;
    font-weight: 850;
    letter-spacing: .5px;
}

.participant-status {
    display: inline-flex;
    align-items: center;
    gap: 6px;
    padding: 7px 10px;
    border-radius: 20px;
    font-size: 9px;
    font-weight: 800;
    white-space: nowrap;
}

.participant-status::before {
    content: "";
    width: 6px;
    height: 6px;
    border-radius: 50%;
    background: currentColor;
}

.participant-status.waiting {
    color: #B98225;
    background: #FFF5E5;
}

.participant-status.called {
    color: #2875C5;
    background: #EAF4FF;
}

.participant-status.progress {
    color: #7654C8;
    background: #F1ECFF;
}

.participant-status.completed {
    color: #15966A;
    background: #E8F8F1;
}

.participant-status.unknown {
    color: #64748B;
    background: #F1F5F9;
}

.participant-status.cancelled {
    color: #C2414B;
    background: #FEF2F2;
}

.participant-cancel-form {
    margin-top: 8px;
}

.participant-cancel-button {
    display: inline-flex;
    align-items: center;
    gap: 6px;
    padding: 6px 10px;
    border: 1px solid #F3C4C7;
    border-radius: 8px;
    background: #FFF7F7;
    color: #B93843;
    font: inherit;
    font-size: 11px;
    font-weight: 700;
    cursor: pointer;
}

.participant-cancel-button:hover {
    background: #FEECEC;
}

.participant-receipt-button {
    border-color: #C9DFF3;
    background: #F2F8FE;
    color: #176EBB;
    text-decoration: none;
}

.participant-receipt-button:hover {
    background: #E5F2FE;
}

.participant-cancel-dialog {
    width: min(440px, calc(100% - 32px));
    padding: 0;
    border: 0;
    border-radius: 22px;
    color: #18324F;
    background: #FFFFFF;
    box-shadow: 0 24px 70px rgba(16, 38, 66, .24);
}

.participant-cancel-dialog::backdrop {
    background: rgba(17, 34, 55, .48);
    backdrop-filter: blur(3px);
}

.participant-cancel-dialog-content {
    padding: 30px;
    text-align: center;
}

.participant-cancel-dialog-icon {
    width: 58px;
    height: 58px;
    display: grid;
    place-items: center;
    margin: 0 auto 17px;
    border-radius: 18px;
    color: #C2414B;
    background: #FFF0F0;
    font-size: 25px;
}

.participant-cancel-dialog h2 {
    margin: 0 0 9px;
    color: #173A63;
    font-size: 21px;
    font-weight: 800;
}

.participant-cancel-dialog p {
    margin: 0;
    color: #718198;
    font-size: 13px;
    line-height: 1.65;
}

.participant-cancel-queue-code {
    display: inline-flex;
    margin: 18px 0 22px;
    padding: 9px 16px;
    border: 1px solid #E5EEF8;
    border-radius: 12px;
    color: #1767BE;
    background: #F5FAFF;
    font-size: 18px;
    font-weight: 800;
    letter-spacing: .5px;
}

.participant-cancel-dialog-actions {
    display: flex;
    justify-content: center;
    gap: 10px;
}

.participant-cancel-dialog-actions button {
    min-width: 125px;
    min-height: 43px;
    padding: 10px 16px;
    border-radius: 11px;
    font: inherit;
    font-size: 12px;
    font-weight: 800;
    cursor: pointer;
}

.participant-cancel-keep {
    border: 1px solid #DCE7F3;
    color: #52677F;
    background: #FFFFFF;
}

.participant-cancel-confirm {
    border: 1px solid #B93843;
    color: #FFFFFF;
    background: #C2414B;
}

.participant-cancel-confirm:hover {
    background: #A9343E;
}

@media (max-width: 480px) {
    .participant-cancel-dialog-content {
        padding: 25px 20px;
    }

    .participant-cancel-dialog-actions button {
        min-width: 0;
        flex: 1;
    }
}

/* PROGRESS */

.participant-progress {
    display: grid;
    grid-template-columns: repeat(4, 1fr);
    gap: 5px;
    margin: 12px 0 8px;
}

.participant-progress-step {
    height: 5px;
    border-radius: 10px;
    background: #E8EEF5;
}

.participant-progress-step.active {
    background: #3290D8;
}

.participant-progress-labels {
    display: flex;
    justify-content: space-between;
    gap: 5px;
    color: #9AA8B8;
    font-size: 8px;
}

/* POSITION & ESTIMATION */

.participant-wait-info {
    display: grid;
    grid-template-columns: 1fr 1fr;
    gap: 10px;
    margin-top: 16px;
}

.participant-wait-info[hidden] {
    display: none !important;
}

.participant-wait-box {
    padding: 14px;
    border: 1px solid #E4EDF6;
    border-radius: 13px;
    background: #fff;
}

.participant-wait-box.people {
    background: #FFF9EF;
    border-color: #F5E7C9;
}

.participant-wait-box.time {
    background: #F0F7FF;
    border-color: #DCEBFA;
}

.participant-wait-label {
    display: flex;
    align-items: center;
    gap: 6px;
    margin-bottom: 8px;
    color: #8192A6;
    font-size: 10px;
    font-weight: 700;
}

.participant-wait-box.people .participant-wait-label i {
    color: #C18A31;
}

.participant-wait-box.time .participant-wait-label i {
    color: #3285CC;
}

.participant-wait-value {
    color: #284764;
    font-size: 23px;
    font-weight: 850;
    line-height: 1.2;
}

.participant-wait-value small {
    font-size: 11px;
    font-weight: 650;
}

.participant-wait-caption {
    margin-top: 5px;
    color: #91A0B2;
    font-size: 9px;
    line-height: 1.6;
}

.participant-wait-note {
    display: flex;
    align-items: flex-start;
    gap: 7px;
    margin-top: 11px;
    color: #8A9CAF;
    font-size: 9px;
    line-height: 1.7;
}

.participant-wait-note i {
    color: #4E9BD9;
    margin-top: 1px;
}

/* TIME */

.participant-active-time {
    display: flex;
    align-items: center;
    gap: 6px;
    padding-top: 12px;
    margin-top: 13px;
    border-top: 1px solid #EAF0F6;
    color: #91A0B2;
    font-size: 10px;
}

/* EMPTY */

.participant-empty {
    padding: 28px 18px;
    text-align: center;
    border: 1px dashed #DDE7F0;
    border-radius: 13px;
    background: #FBFDFF;
}

.participant-empty-icon {
    width: 52px;
    height: 52px;
    display: grid;
    place-items: center;
    margin: 0 auto 12px;
    border-radius: 16px;
    background: #EEF5FC;
    color: #70A0CC;
    font-size: 22px;
}

.participant-empty strong {
    display: block;
    margin-bottom: 5px;
    color: #48617C;
    font-size: 12px;
}

.participant-empty p {
    max-width: 290px;
    margin: 0 auto;
    color: #96A4B5;
    font-size: 10px;
    line-height: 1.7;
}

/* HISTORY */

.participant-history-panel {
    margin-top: 21px;
}

.participant-history-count {
    padding: 6px 10px;
    border-radius: 20px;
    background: #F0F6FC;
    color: #5083B5;
    font-size: 10px;
    font-weight: 750;
}

.participant-table-wrap {
    overflow-x: auto;
}

.participant-table {
    width: 100%;
    min-width: 720px;
    border-collapse: collapse;
}

.participant-table th {
    padding: 14px 19px;
    color: #8495A9;
    background: #F8FAFD;
    border-bottom: 1px solid #EAF0F6;
    font-size: 9px;
    font-weight: 800;
    letter-spacing: .5px;
    text-align: left;
    text-transform: uppercase;
    white-space: nowrap;
}

.participant-table td {
    padding: 15px 19px;
    border-bottom: 1px solid #EFF3F7;
    color: #536980;
    font-size: 11px;
    vertical-align: middle;
}

.participant-table tbody tr:last-child td {
    border-bottom: 0;
}

.participant-table tbody tr:hover {
    background: #FBFDFF;
}

.participant-table-code {
    color: #176FC0;
    font-size: 13px;
    font-weight: 850;
}

.participant-table-sub {
    display: block;
    margin-top: 4px;
    color: #9AA8B8;
    font-size: 9px;
}

/* FOOTER */

.participant-footer {
    display: flex;
    justify-content: space-between;
    align-items: center;
    gap: 12px;
    flex-wrap: wrap;
    margin-top: 22px;
    padding: 17px 2px;
    color: #9AA8B8;
    font-size: 10px;
}

.participant-footer strong {
    color: #56718E;
}

/* RESPONSIVE */

@media (max-width: 1050px) {

    .participant-main-grid {
        grid-template-columns: 1fr;
    }

    .participant-stats {
        grid-template-columns: repeat(2, minmax(0, 1fr));
    }
}

@media (max-width: 600px) {

    .participant-page {
        padding-top: 19px;
    }

    .participant-container {
        width: 94%;
    }

    .participant-hero {
        min-height: 190px;
        padding: 25px 22px;
    }

    .participant-hero-art {
        width: 75px;
        height: 75px;
        flex-basis: 75px;
        border-radius: 20px;
        font-size: 33px;
    }

    .participant-hero h1 {
        font-size: 24px;
    }

    .participant-hero p {
        font-size: 11px;
    }

    .participant-stats {
        gap: 9px;
    }

    .participant-stat {
        gap: 9px;
        padding: 13px 10px;
    }

    .participant-stat-icon {
        width: 36px;
        height: 36px;
        flex-basis: 36px;
        font-size: 16px;
    }

    .participant-stat strong {
        font-size: 20px;
    }

    .participant-stat small {
        font-size: 9px;
    }

    .participant-panel-heading,
    .participant-panel-body {
        padding: 16px;
    }

    .participant-date {
        display: none;
    }

    .participant-brand-name strong {
        font-size: 17px;
    }

    .participant-topbar-right {
        gap: 8px;
    }
}

@media (max-width: 400px) {

    .participant-wait-info {
        grid-template-columns: 1fr;
    }
}
</style>

<main class="participant-page">

    <div class="participant-container">

        <!-- TOPBAR -->
        <header class="participant-topbar">

            <div class="participant-brand">

                <div class="participant-brand-icon">
                    <i class="bi bi-heart-pulse-fill"></i>
                </div>

                <div class="participant-brand-name">
                    <strong>JKNFlow</strong>
                    <small>DIGITAL HEALTH SERVICE</small>
                </div>

            </div>

            <div class="participant-topbar-right">

                <div class="participant-date">
                    <i class="bi bi-calendar3"></i>
                    <?= date('d F Y') ?>
                </div>

                <a href="../login.php" class="participant-account-switch">
                    <i class="bi bi-arrow-left-right"></i>
                    Ganti Akun
                </a>

                <a href="../logout.php" class="participant-logout">
                    <i class="bi bi-box-arrow-right"></i>
                    Logout
                </a>

            </div>

        </header>

        <!-- HERO -->
        <section class="participant-hero">

            <div class="participant-hero-content">

                <span class="participant-hero-tag">
                    <i class="bi bi-stars"></i>
                    PARTICIPANT WORKSPACE
                </span>

                <h1>
                    Halo, <?= participantEscape($userName) ?>!
                </h1>

                <p>
                    Selamat datang di JKNFlow. Daftarkan antrean layanan
                    dengan mudah dan pantau perkembangan pelayanan
                    Anda melalui satu dashboard.
                </p>
                <small class="participant-hero-account">
                    Akun aktif: <?= participantEscape($userEmail !== '' ? $userEmail : $userName) ?>
                </small>

            </div>

            <div class="participant-hero-art">
                <i class="bi bi-person-check-fill"></i>
            </div>

        </section>

        <!-- NOTIFICATION -->
        <?php if ($message !== ''): ?>

            <div class="participant-alert <?= participantEscape($messageType) ?>">

                <?php if ($messageType === 'success'): ?>
                    <i class="bi bi-check-circle-fill"></i>
                <?php else: ?>
                    <i class="bi bi-exclamation-circle-fill"></i>
                <?php endif; ?>

                <div>
                    <?= participantEscape($message) ?>
                </div>

            </div>

        <?php endif; ?>

        <!-- NOTIFIKASI ANTREAN DIPANGGIL -->
        <div
            id="participantCallNotification"
            class="participant-call-notification"
            role="alert"
            aria-live="assertive"
        >
            <div class="participant-call-notification-inner">

                <div class="participant-call-notification-icon">
                    <i class="bi bi-megaphone-fill"></i>
                </div>

                <div class="participant-call-notification-content">

                    <h3 id="participantCallTitle">
                        Nomor Antrean Anda Sedang Dipanggil!
                    </h3>

                    <p id="participantCallMessage">
                        Silakan menuju loket pelayanan sekarang.
                    </p>

                    <div
                        id="participantCallCodes"
                        class="participant-call-notification-codes"
                    ></div>

                </div>

            </div>
        </div>

        <div id="participantLiveStatus" class="participant-live-status" role="status" aria-live="polite">
            <i class="bi bi-check-circle-fill"></i>
            <div><strong>Pelayanan diperbarui</strong><span id="participantLiveStatusMessage"></span></div>
        </div>

        <!-- STATISTICS -->
        <section class="participant-stats">

            <article class="participant-stat">

                <div class="participant-stat-icon total">
                    <i class="bi bi-ticket-perforated-fill"></i>
                </div>

                <div>
                    <small>Antrean Hari Ini</small>
                    <strong id="participantTodayTotal"><?= $todayTotal ?></strong>
                </div>

            </article>

            <article class="participant-stat">

                <div class="participant-stat-icon waiting">
                    <i class="bi bi-hourglass-split"></i>
                </div>

                <div>
                    <small>Menunggu</small>
                    <strong id="participantTodayWaiting"><?= $todayWaiting ?></strong>
                </div>

            </article>

            <article class="participant-stat">

                <div class="participant-stat-icon progress">
                    <i class="bi bi-arrow-repeat"></i>
                </div>

                <div>
                    <small>Dalam Proses</small>
                    <strong id="participantTodayInProgress"><?= $todayCalled + $todayProgress ?></strong>
                </div>

            </article>

            <article class="participant-stat">

                <div class="participant-stat-icon completed">
                    <i class="bi bi-check-circle-fill"></i>
                </div>

                <div>
                    <small>Selesai</small>
                    <strong id="participantTodayCompleted"><?= $todayCompleted ?></strong>
                </div>

            </article>

            <article class="participant-stat">

                <div class="participant-stat-icon cancelled">
                    <i class="bi bi-x-circle-fill"></i>
                </div>

                <div>
                    <small>Dibatalkan</small>
                    <strong id="participantTodayCancelled"><?= $todayCancelled ?></strong>
                </div>

            </article>

        </section>

        <!-- MAIN GRID -->
        <section class="participant-main-grid">

            <!-- PENDAFTARAN -->
            <article class="participant-panel">

                <div class="participant-panel-heading">

                    <div class="participant-panel-title">

                        <div class="participant-panel-title-icon">
                            <i class="bi bi-calendar-plus"></i>
                        </div>

                        <div>
                            <h2>Pendaftaran Antrean</h2>
                            <p>Pilih layanan yang ingin Anda gunakan.</p>
                        </div>

                    </div>

                </div>

                <div class="participant-panel-body">

                    <div class="participant-form-intro">

                        <strong>
                            <i class="bi bi-info-circle me-1"></i>
                            Ambil nomor antrean secara online
                        </strong>

                        <p>
                            Pilih salah satu layanan yang tersedia.
                            Nomor antrean akan dibuat otomatis setelah
                            pendaftaran berhasil.
                        </p>

                    </div>

                    <?php if (empty($services)): ?>

                        <div class="participant-no-service">

                            <i class="bi bi-building-exclamation"></i>

                            <strong>Belum ada layanan aktif</strong>

                            <span>
                                Silakan kembali lagi nanti atau hubungi
                                petugas untuk mendapatkan informasi layanan.
                            </span>

                        </div>

                    <?php else: ?>

                        <form method="POST" id="participantQueueForm">

                            <input
                                type="hidden"
                                name="csrf_token"
                                value="<?= participantEscape($csrfToken) ?>"
                            >

                            <label
                                for="service_id"
                                class="participant-form-label"
                            >
                                Pilih Layanan
                            </label>

                            <select
                                name="service_id"
                                id="service_id"
                                class="participant-select"
                                required
                            >

                                <option value="">
                                    -- Pilih layanan tujuan --
                                </option>

                                <?php foreach ($services as $service): ?>

                                    <?php
                                        $serviceCapacityFull = $service['daily_queue_limit'] !== null
                                            && (int)$service['today_active_count'] >= (int)$service['daily_queue_limit'];
                                        $serviceOutsideHours = $service['opening_time'] !== null
                                            && (date('H:i:s') < $service['opening_time'] || date('H:i:s') >= $service['closing_time']);
                                        $capacityNote = $service['daily_queue_limit'] === null
                                            ? 'Tanpa batas antrean harian.'
                                            : 'Kuota hari ini: ' . (int)$service['today_active_count'] . ' dari ' . (int)$service['daily_queue_limit'] . '.';
                                        $hoursNote = $service['opening_time'] === null
                                            ? 'Tanpa batas waktu pendaftaran.'
                                            : 'Jam pendaftaran: ' . substr($service['opening_time'], 0, 5) . '–' . substr($service['closing_time'], 0, 5) . ' WIB.';
                                        $serviceUnavailable = $serviceCapacityFull || $serviceOutsideHours;
                                    ?>

                                    <option
                                        value="<?= (int)$service['id'] ?>"
                                        data-name="<?= participantEscape($service['name']) ?>"
                                        data-prefix="<?= participantEscape($service['prefix']) ?>"
                                        data-description="<?= participantEscape($service['description'] ?? '') ?>"
                                        data-capacity-note="<?= participantEscape($capacityNote) ?>"
                                        data-hours-note="<?= participantEscape($hoursNote) ?>"
                                        data-open-time="<?= $service['opening_time'] === null ? '' : participantEscape(substr($service['opening_time'], 0, 5)) ?>"
                                        data-close-time="<?= $service['closing_time'] === null ? '' : participantEscape(substr($service['closing_time'], 0, 5)) ?>"
                                        data-capacity-full="<?= $serviceCapacityFull ? '1' : '0' ?>"
                                        data-option-label="<?= participantEscape($service['name'] . ' (' . $service['prefix'] . ')') ?>"
                                        <?= $serviceUnavailable ? 'disabled' : '' ?>
                                    >
                                        <?= participantEscape($service['name']) ?>
                                        (<?= participantEscape($service['prefix']) ?>)
                                        <?= $serviceCapacityFull ? ' — Kuota penuh' : ($serviceOutsideHours ? ' — Tutup' : '') ?>
                                    </option>

                                <?php endforeach; ?>

                            </select>

                            <div class="participant-service-info">

                                <div class="participant-service-info-icon">
                                    <i class="bi bi-building-check"></i>
                                </div>

                                <div>

                                    <strong id="selectedServiceName">
                                        Informasi layanan
                                    </strong>

                                    <span id="selectedServiceDescription">
                                        Pilih layanan untuk melihat informasi
                                        layanan yang tersedia.
                                    </span>

                                </div>

                            </div>

                            <button
                                type="submit"
                                name="register_queue"
                                value="1"
                                class="participant-submit"
                                id="participantQueueSubmit"
                                disabled
                            >
                                <i class="bi bi-ticket-perforated-fill"></i>
                                Daftar Antrean
                                <i class="bi bi-arrow-right"></i>
                            </button>

                            <div class="participant-form-note">

                                <i class="bi bi-shield-check"></i>

                                <span>
                                    Setiap peserta hanya dapat mendaftar
                                    satu kali pada layanan yang sama
                                    dalam satu hari.
                                </span>

                            </div>

                        </form>

                    <?php endif; ?>

                </div>

            </article>

            <!-- ANTREAN AKTIF -->
            <article class="participant-panel">

                <div class="participant-panel-heading">

                    <div class="participant-panel-title">

                        <div class="participant-panel-title-icon">
                            <i class="bi bi-activity"></i>
                        </div>

                        <div>
                            <h2>Antrean Aktif Saya</h2>
                            <p>Perkembangan antrean Anda hari ini.</p>
                        </div>

                    </div>

                    <span class="participant-history-count" id="participantActiveCount">
                        <?= count($activeQueues) ?> aktif
                    </span>

                    <button type="button" class="participant-notification-toggle" id="participantNotificationToggle">
                        Aktifkan notifikasi
                    </button>

                </div>

                <div class="participant-panel-body">

                    <?php if (empty($activeQueues)): ?>

                        <div class="participant-empty">

                            <div class="participant-empty-icon">
                                <i class="bi bi-ticket-perforated"></i>
                            </div>

                            <strong>Belum ada antrean aktif</strong>

                            <p>
                                Antrean yang sudah Anda daftarkan hari ini
                                akan muncul di bagian ini.
                            </p>

                        </div>

                    <?php else: ?>

                        <div class="participant-active-list" id="participantActiveList">

                            <?php foreach ($activeQueues as $queue): ?>

                                <?php
                                    $currentStep = participantQueueStep(
                                        $queue['status']
                                    );
                                ?>

                                <div class="participant-active-card" data-queue-card="<?= (int)$queue['id'] ?>">

                                    <div class="participant-active-top">

                                        <div>

                                            <span class="participant-active-service">
                                                <?= participantEscape($queue['service_name']) ?>
                                            </span>

                                            <strong class="participant-active-code">
                                                <?= participantEscape($queue['queue_code']) ?>
                                            </strong>

                                        </div>

                                        <span class="participant-status <?= participantStatusClass($queue['status']) ?>" data-queue-status>
                                            <?= participantStatusLabel($queue['status']) ?>
                                        </span>

                                    </div>

                                    <!-- PROGRESS -->
                                    <div class="participant-progress">

                                        <?php for ($step = 1; $step <= 4; $step++): ?>

                                            <div class="participant-progress-step <?= $step <= $currentStep ? 'active' : '' ?>"></div>

                                        <?php endfor; ?>

                                    </div>

                                    <div class="participant-progress-labels">
                                        <span>Menunggu</span>
                                        <span>Dipanggil</span>
                                        <span>Dilayani</span>
                                        <span>Selesai</span>
                                    </div>

                                    <!-- POSISI DAN ESTIMASI -->
                                    <?php if ($queue['status'] === 'waiting'): ?>

                                        <div class="participant-wait-info" data-queue-wait-info>

                                            <!-- ANTREAN DI DEPAN -->
                                            <div class="participant-wait-box people">

                                                <div class="participant-wait-label">
                                                    <i class="bi bi-people-fill"></i>
                                                    Antrean di depan Anda
                                                </div>

                                                <div class="participant-wait-value">
                                                    <span data-people-ahead><?= (int)$queue['people_ahead'] ?></span>
                                                    <small>orang</small>
                                                </div>

                                                <div class="participant-wait-caption">
                                                    Orang yang masih menunggu
                                                    sebelum nomor Anda.
                                                </div>

                                            </div>

                                            <!-- ESTIMASI WAKTU -->
                                            <div class="participant-wait-box time">

                                                <div class="participant-wait-label">
                                                    <i class="bi bi-clock-fill"></i>
                                                    Estimasi waktu tunggu
                                                </div>

                                                <div class="participant-wait-value">
                                                    ~<span data-estimated-minutes><?= (int)$queue['estimated_minutes'] ?></span>
                                                    <small>menit</small>
                                                </div>

                                                <div class="participant-wait-caption">
                                                    Perkiraan waktu hingga
                                                    giliran Anda.
                                                </div>

                                            </div>

                                        </div>

                                    <?php endif; ?>

                                    <div class="participant-wait-note" data-queue-message>
                                        <i
                                            class="<?= $queue['status'] === 'called'
                                                ? 'bi bi-megaphone-fill'
                                                : ($queue['status'] === 'in_progress'
                                                    ? 'bi bi-heart-pulse-fill'
                                                    : 'bi bi-info-circle-fill') ?>"
                                            data-queue-message-icon
                                        ></i>
                                        <span data-queue-message-text><?php
                                            if ($queue['status'] === 'called') {
                                                echo 'Nomor Anda telah dipanggil. Silakan segera menuju layanan.';
                                            } elseif ($queue['status'] === 'in_progress') {
                                                echo 'Anda sedang dilayani oleh petugas.';
                                            } else {
                                                echo participantEscape($queue['estimate_note']);
                                            }
                                        ?></span>
                                    </div>

                                    <!-- WAKTU PENDAFTARAN -->
                                    <div class="participant-active-time">

                                        <i class="bi bi-clock"></i>

                                        Terdaftar pukul
                                        <?= $queue['created_at']
                                            ? date('H:i', strtotime($queue['created_at']))
                                            : '-' ?>

                                        <span class="ms-auto">
                                            <?= date(
                                                'd/m/Y',
                                                strtotime($queue['queue_date'])
                                            ) ?>
                                        </span>

                                    </div>

                                </div>

                            <?php endforeach; ?>

                        </div>

                    <?php endif; ?>

                </div>

            </article>

        </section>

        <!-- RIWAYAT -->
        <section class="participant-panel participant-history-panel">

            <div class="participant-panel-heading">

                <div class="participant-panel-title">

                    <div class="participant-panel-title-icon">
                        <i class="bi bi-clock-history"></i>
                    </div>

                    <div>
                        <h2>Riwayat Antrean Saya</h2>
                        <p>
                            Seluruh antrean milik akun aktif ini, termasuk riwayat sebelumnya.
                        </p>
                    </div>

                </div>

                <span class="participant-history-count">
                    <?= count($history) ?> riwayat
                </span>

            </div>

            <?php if (empty($history)): ?>

                <div class="participant-panel-body">

                    <div class="participant-empty">

                        <div class="participant-empty-icon">
                            <i class="bi bi-inbox"></i>
                        </div>

                        <strong>Belum ada riwayat pendaftaran</strong>

                        <p>
                            Riwayat antrean Anda akan tersimpan dan
                            ditampilkan di sini setelah melakukan pendaftaran.
                        </p>

                    </div>

                </div>

            <?php else: ?>

                <div class="participant-table-wrap">

                    <table class="participant-table">

                        <thead>

                            <tr>
                                <th>Nomor Antrean</th>
                                <th>Layanan</th>
                                <th>Tanggal</th>
                                <th>Waktu Daftar</th>
                                <th>Status</th>
                                <th>Struk</th>
                            </tr>

                        </thead>

                        <tbody>

                            <?php foreach ($history as $queue): ?>

                                <tr data-history-queue-id="<?= (int)$queue['id'] ?>">

                                    <td>

                                        <span class="participant-table-code">
                                            <?= participantEscape($queue['queue_code']) ?>
                                        </span>

                                        <small class="participant-table-sub">
                                            Nomor <?= (int)$queue['queue_number'] ?>
                                        </small>

                                    </td>

                                    <td>
                                        <?= participantEscape($queue['service_name']) ?>
                                    </td>

                                    <td>
                                        <?= date(
                                            'd M Y',
                                            strtotime($queue['queue_date'])
                                        ) ?>
                                    </td>

                                    <td>
                                        <?= $queue['created_at']
                                            ? date(
                                                'H:i',
                                                strtotime($queue['created_at'])
                                            )
                                            : '-' ?>
                                    </td>

                                    <td>

                                        <span class="participant-status <?= participantStatusClass($queue['status']) ?>" data-history-status>
                                            <?= participantStatusLabel($queue['status']) ?>
                                        </span>

                                        <?php if ($queue['status'] === 'waiting' && $queue['queue_date'] === $today): ?>
                                            <form method="POST" class="participant-cancel-form" data-queue-code="<?= participantEscape($queue['queue_code']) ?>">
                                                <input type="hidden" name="csrf_token" value="<?= participantEscape($csrfToken) ?>">
                                                <input type="hidden" name="queue_id" value="<?= (int)$queue['id'] ?>">
                                                <input type="hidden" name="cancel_queue" value="1">
                                                <button type="button" class="participant-cancel-button" data-open-cancel-dialog>
                                                    <i class="bi bi-x-circle"></i> Batalkan
                                                </button>
                                            </form>
                                        <?php endif; ?>

                                    </td>

                                    <td>
                                        <a class="participant-cancel-button participant-receipt-button" href="receipt.php?id=<?= (int)$queue['id'] ?>" target="_blank" rel="noopener">
                                            <i class="bi bi-file-earmark-pdf"></i> Unduh PDF
                                        </a>

                                    </td>

                                </tr>

                            <?php endforeach; ?>

                        </tbody>

                    </table>

                </div>

            <?php endif; ?>

        </section>

        <!-- FOOTER -->
        <footer class="participant-footer">

            <span>
                <i class="bi bi-shield-check me-1"></i>
                JKNFlow Independent Simulation Project
            </span>

            <strong>
                Digital Health Service · <?= date('Y') ?>
            </strong>

        </footer>

    </div>

</main>

<dialog class="participant-cancel-dialog" id="participantCancelDialog" aria-labelledby="participantCancelTitle" aria-describedby="participantCancelMessage">
    <div class="participant-cancel-dialog-content">
        <div class="participant-cancel-dialog-icon" aria-hidden="true">
            <i class="bi bi-exclamation-circle-fill"></i>
        </div>
        <h2 id="participantCancelTitle">Batalkan antrean?</h2>
        <p id="participantCancelMessage">Antrean ini akan ditandai sebagai dibatalkan dan tidak dapat dipulihkan.</p>
        <div class="participant-cancel-queue-code" id="participantCancelQueueCode">—</div>
        <div class="participant-cancel-dialog-actions">
            <button type="button" class="participant-cancel-keep" data-close-cancel-dialog autofocus>Kembali</button>
            <button type="button" class="participant-cancel-confirm" id="confirmCancelQueue">Ya, batalkan</button>
        </div>
    </div>
</dialog>

<script>
(function () {
    const dialog = document.getElementById('participantCancelDialog');
    const queueCode = document.getElementById('participantCancelQueueCode');
    const confirmButton = document.getElementById('confirmCancelQueue');
    let pendingForm = null;

    document.querySelectorAll('.participant-cancel-form').forEach(function (form) {
        const openButton = form.querySelector('[data-open-cancel-dialog]');
        openButton.addEventListener('click', function () {
            pendingForm = form;
            queueCode.textContent = form.dataset.queueCode || 'Antrean';
            dialog.showModal();
        });
    });

    document.querySelector('[data-close-cancel-dialog]').addEventListener('click', function () {
        pendingForm = null;
        dialog.close();
    });

    dialog.addEventListener('cancel', function () {
        pendingForm = null;
    });

    dialog.addEventListener('click', function (event) {
        if (event.target === dialog) {
            pendingForm = null;
            dialog.close();
        }
    });

    confirmButton.addEventListener('click', function () {
        if (!pendingForm) return;

        const formToSubmit = pendingForm;
        pendingForm = null;
        dialog.close();
        formToSubmit.submit();
    });
})();
</script>

<script>
(function () {

    const serviceSelect = document.getElementById('service_id');
    const serviceName = document.getElementById('selectedServiceName');
    const serviceDescription = document.getElementById(
        'selectedServiceDescription'
    );
    const submitButton = document.getElementById('participantQueueSubmit');

    if (!serviceSelect) {
        return;
    }

    function jakartaTime() {
        try {
            return new Intl.DateTimeFormat('en-GB', {
                timeZone: 'Asia/Jakarta',
                hour: '2-digit',
                minute: '2-digit',
                hourCycle: 'h23'
            }).format(new Date());
        } catch (error) {
            return new Date().toTimeString().slice(0, 5);
        }
    }

    function refreshServiceAvailability() {
        const now = jakartaTime();
        Array.from(serviceSelect.options).forEach(function (option) {
            if (!option.value) return;
            const openTime = option.dataset.openTime || '';
            const closeTime = option.dataset.closeTime || '';
            const outsideHours = openTime !== '' && (now < openTime || now >= closeTime);
            const capacityFull = option.dataset.capacityFull === '1';
            option.disabled = outsideHours || capacityFull;
            option.textContent = option.dataset.optionLabel
                + (capacityFull ? ' — Kuota penuh' : (outsideHours ? ' — Tutup' : ''));
        });

        const selectedOption = serviceSelect.options[serviceSelect.selectedIndex];
        const hasAvailableSelection = Boolean(
            selectedOption && selectedOption.value && !selectedOption.disabled
        );
        if (submitButton) submitButton.disabled = !hasAvailableSelection;

        if (!selectedOption || !selectedOption.value) {
            serviceName.textContent = 'Informasi layanan';
            serviceDescription.textContent =
                'Pilih layanan untuk melihat informasi layanan yang tersedia.';
            return;
        }

        const name = selectedOption.dataset.name || 'Layanan dipilih';
        const prefix = selectedOption.dataset.prefix || '-';
        const description = selectedOption.dataset.description || '';
        const notes = [
            description.trim() || 'Layanan tersedia untuk pendaftaran antrean hari ini.',
            selectedOption.dataset.capacityNote || '',
            selectedOption.dataset.hoursNote || ''
        ].filter(Boolean);
        if (selectedOption.disabled) {
            notes.push(selectedOption.dataset.capacityFull === '1'
                ? 'Kuota layanan hari ini sudah penuh.'
                : 'Pendaftaran saat ini di luar jam operasional.');
        }
        serviceName.textContent = name + ' · Prefix ' + prefix;
        serviceDescription.textContent = notes.join(' ');
    }

    serviceSelect.addEventListener('change', refreshServiceAvailability);
    document.addEventListener('jknflow:service-availability', refreshServiceAvailability);
    refreshServiceAvailability();
    window.setInterval(refreshServiceAvailability, 30000);

})();
</script>

<script>
(function () {

    const notification = document.getElementById(
        'participantCallNotification'
    );

    const notificationTitle = document.getElementById(
        'participantCallTitle'
    );

    const notificationMessage = document.getElementById(
        'participantCallMessage'
    );

    const notificationCodes = document.getElementById(
        'participantCallCodes'
    );

    if (!notification) {
        return;
    }

    const notificationToggle = document.getElementById('participantNotificationToggle');

    function updateNotificationToggle() {
        if (!notificationToggle) return;
        if (!('Notification' in window)) {
            notificationToggle.textContent = 'Notifikasi browser tidak didukung';
            notificationToggle.disabled = true;
        } else if (Notification.permission === 'granted') {
            notificationToggle.textContent = 'Notifikasi browser aktif';
            notificationToggle.disabled = true;
        } else if (Notification.permission === 'denied') {
            notificationToggle.textContent = 'Izinkan notifikasi di pengaturan browser';
            notificationToggle.disabled = true;
        }
    }

    if (notificationToggle) {
        updateNotificationToggle();
        notificationToggle.addEventListener('click', async function () {
            if (!('Notification' in window)) return;
            try {
                await Notification.requestPermission();
                updateNotificationToggle();
            } catch (error) {
                notificationToggle.textContent = 'Izin notifikasi tidak tersedia';
            }
        });
    }

    let previousCalledIds = null;
    let previousQueueStatuses = null;
    let audioContext = null;

    function showCompletedUpdates(previousStatuses, queues) {
        if (!previousStatuses) return;
        const completed = queues.filter(function (queue) {
            return queue.status === 'completed'
                && ['waiting', 'called', 'in_progress'].includes(previousStatuses[String(queue.id)]);
        });
        if (!completed.length) return;
        const banner = document.getElementById('participantLiveStatus');
        const message = document.getElementById('participantLiveStatusMessage');
        if (!banner || !message) return;
        message.textContent = completed.length === 1
            ? 'Antrean ' + completed[0].queue_code + ' telah selesai dilayani.'
            : completed.map(function (queue) { return queue.queue_code; }).join(', ') + ' telah selesai dilayani.';
        banner.classList.add('show');
        window.clearTimeout(banner.hideTimer);
        banner.hideTimer = window.setTimeout(function () { banner.classList.remove('show'); }, 9000);
    }

    const queueStatusInfo = {
        waiting: {
            label: 'Menunggu',
            className: 'waiting',
            step: 1,
            icon: 'bi bi-info-circle-fill',
            message: 'Estimasi waktu tunggu diperbarui berdasarkan kondisi antrean dan riwayat pelayanan.'
        },
        called: {
            label: 'Dipanggil',
            className: 'called',
            step: 2,
            icon: 'bi bi-megaphone-fill',
            message: 'Nomor Anda telah dipanggil. Silakan segera menuju layanan.'
        },
        in_progress: {
            label: 'Sedang Dilayani',
            className: 'progress',
            step: 3,
            icon: 'bi bi-heart-pulse-fill',
            message: 'Anda sedang dilayani oleh petugas.'
        },
        completed: {
            label: 'Selesai',
            className: 'completed',
            step: 4
        },
        cancelled: {
            label: 'Dibatalkan',
            className: 'cancelled',
            step: 0
        }
    };

    function updateDashboardQueueState(data) {
        const activeQueues = data.active_queues || [];
        const allQueues = data.all_queues || [];
        const activeIds = new Set(activeQueues.map(function (queue) {
            return String(queue.id);
        }));

        allQueues.forEach(function (queue) {
            const statusInfo = queueStatusInfo[queue.status];
            if (!statusInfo) return;

            const historyRow = document.querySelector(
                '[data-history-queue-id="' + String(queue.id) + '"]'
            );
            const historyStatus = historyRow && historyRow.querySelector('[data-history-status]');
            if (historyStatus) {
                historyStatus.className = 'participant-status ' + statusInfo.className;
                historyStatus.textContent = statusInfo.label;
            }

            if (historyRow && queue.status !== 'waiting') {
                const cancelForm = historyRow.querySelector('.participant-cancel-form');
                if (cancelForm) cancelForm.remove();
            }

            const card = document.querySelector(
                '[data-queue-card="' + String(queue.id) + '"]'
            );
            if (!card || !activeIds.has(String(queue.id))) return;

            const badge = card.querySelector('[data-queue-status]');
            if (badge) {
                badge.className = 'participant-status ' + statusInfo.className;
                badge.textContent = statusInfo.label;
            }

            card.querySelectorAll('.participant-progress-step').forEach(function (step, index) {
                step.classList.toggle('active', index < statusInfo.step);
            });

            const waitInfo = card.querySelector('[data-queue-wait-info]');
            if (waitInfo) {
                waitInfo.hidden = queue.status !== 'waiting';
                const peopleAhead = waitInfo.querySelector('[data-people-ahead]');
                const estimate = waitInfo.querySelector('[data-estimated-minutes]');
                if (peopleAhead) peopleAhead.textContent = String(queue.people_ahead || 0);
                if (estimate) estimate.textContent = String(queue.estimated_minutes || 0);
            }

            const message = card.querySelector('[data-queue-message-text]');
            const messageIcon = card.querySelector('[data-queue-message-icon]');
            const liveMessage = queue.status === 'waiting'
                ? (queue.estimate_note || statusInfo.message)
                : statusInfo.message;
            if (message && liveMessage) message.textContent = liveMessage;
            if (messageIcon && statusInfo.icon) messageIcon.className = statusInfo.icon;
        });

        const stats = data.stats || {};
        const statValues = {
            participantTodayTotal: stats.total,
            participantTodayWaiting: stats.waiting,
            participantTodayInProgress: (stats.called || 0) + (stats.in_progress || 0),
            participantTodayCompleted: stats.completed,
            participantTodayCancelled: stats.cancelled
        };
        Object.keys(statValues).forEach(function (id) {
            const element = document.getElementById(id);
            if (element && Number.isFinite(Number(statValues[id]))) {
                element.textContent = String(statValues[id]);
            }
        });

        const activeCount = document.getElementById('participantActiveCount');
        if (activeCount) activeCount.textContent = activeQueues.length + ' aktif';

        const activeList = document.getElementById('participantActiveList');
        if (activeList) {
            activeList.querySelectorAll('[data-queue-card]').forEach(function (card) {
                if (!activeIds.has(card.dataset.queueCard)) card.remove();
            });

            if (activeList.children.length === 0) {
                const emptyState = document.createElement('div');
                emptyState.className = 'participant-empty';
                emptyState.innerHTML = '<div class="participant-empty-icon"><i class="bi bi-ticket-perforated"></i></div><strong>Belum ada antrean aktif</strong><p>Antrean yang sudah Anda daftarkan hari ini akan muncul di bagian ini.</p>';
                activeList.replaceWith(emptyState);
            }
        }
    }

    // ======================================================
    // SUARA NOTIFIKASI
    // ======================================================

    function playNotificationSound() {

        try {

            const AudioContextClass =
                window.AudioContext || window.webkitAudioContext;

            if (!AudioContextClass) {
                return;
            }

            if (!audioContext) {
                audioContext = new AudioContextClass();
            }

            if (audioContext.state === 'suspended') {
                audioContext.resume();
            }

            const startTime = audioContext.currentTime;

            // Dua nada pendek.
            [880, 1174].forEach(function (frequency, index) {

                const oscillator = audioContext.createOscillator();
                const gain = audioContext.createGain();

                const time = startTime + (index * 0.22);

                oscillator.type = 'sine';
                oscillator.frequency.value = frequency;

                gain.gain.setValueAtTime(0.0001, time);
                gain.gain.exponentialRampToValueAtTime(
                    0.18,
                    time + 0.04
                );
                gain.gain.exponentialRampToValueAtTime(
                    0.0001,
                    time + 0.18
                );

                oscillator.connect(gain);
                gain.connect(audioContext.destination);

                oscillator.start(time);
                oscillator.stop(time + 0.20);

            });

        } catch (error) {

            console.warn('Suara notifikasi tidak tersedia.');

        }
    }

    // ======================================================
    // TAMPILKAN NOTIFIKASI
    // ======================================================

    function showNotification(queues, isNewCall) {

        if (!queues || queues.length === 0) {

            notification.classList.remove('show');

            return;
        }

        notification.classList.add('show');

        notificationTitle.textContent =
            queues.length > 1
                ? 'Beberapa Nomor Antrean Sedang Dipanggil!'
                : 'Nomor Antrean Anda Sedang Dipanggil!';

        notificationMessage.textContent =
            'Silakan segera menuju loket pelayanan. ' +
            'Petugas sedang memanggil nomor antrean Anda.';

        notificationCodes.replaceChildren();

        queues.forEach(function (queue) {

            const codeBox = document.createElement('div');

            codeBox.className =
                'participant-call-notification-code';

            const icon = document.createElement('i');

            icon.className = 'bi bi-megaphone-fill';

            const codeText = document.createElement('span');

            codeText.textContent = queue.queue_code;

            codeBox.appendChild(icon);
            codeBox.appendChild(codeText);

            notificationCodes.appendChild(codeBox);

        });

        // Bunyi hanya ketika ada pemanggilan baru.
        if (isNewCall) {
            playNotificationSound();
            if ('Notification' in window && Notification.permission === 'granted') {
                const codes = queues.map(function (queue) { return queue.queue_code; }).join(', ');
                const browserNotice = new Notification('Antrean Anda dipanggil', {
                    body: 'Nomor ' + codes + '. Silakan segera menuju layanan.',
                    icon: '../assets/img/login-illustration.png',
                    tag: 'jknflow-call-' + queues.map(function (queue) { return queue.id; }).join('-'),
                    requireInteraction: true
                });
                browserNotice.onclick = function () {
                    window.focus();
                    browserNotice.close();
                };
            }
        }
    }
    
    
    // Buka izin audio setelah interaksi pertama peserta.
    document.addEventListener('click', function unlockAudio() {

        try {

            const AudioContextClass =
                window.AudioContext || window.webkitAudioContext;

            if (AudioContextClass && !audioContext) {
                audioContext = new AudioContextClass();
            }

            if (audioContext && audioContext.state === 'suspended') {
                audioContext.resume();
            }

        } catch (error) {

            console.warn('Audio belum dapat diaktifkan.');

        }

    }, { once: true });

    // ======================================================
    // CEK STATUS ANTREAN
    // ======================================================

    async function checkCalledQueues() {

        try {

            const response = await fetch(
                'check_call.php?_=' + Date.now(),
                {
                    method: 'GET',
                    cache: 'no-store',
                    headers: {
                        'Accept': 'application/json'
                    }
                }
            );

            if (!response.ok) {
                throw new Error('Gagal memeriksa antrean.');
            }

            const data = await response.json();

            if (
                !data.success ||
                !Array.isArray(data.queues) ||
                !Array.isArray(data.active_queues) ||
                !Array.isArray(data.all_queues)
            ) {
                return;
            }

            const availability = data.service_availability || {};
            Object.keys(availability).forEach(function (serviceId) {
                const option = document.querySelector('#service_id option[value="' + serviceId + '"]');
                if (!option) return;
                const service = availability[serviceId];
                option.dataset.capacityFull = service.limit !== null && service.count >= service.limit ? '1' : '0';
                option.dataset.capacityNote = service.limit === null
                    ? 'Tanpa batas antrean harian.'
                    : 'Kuota hari ini: ' + service.count + ' dari ' + service.limit + '.';
                option.dataset.openTime = service.opening_time || '';
                option.dataset.closeTime = service.closing_time || '';
                option.dataset.hoursNote = service.opening_time
                    ? 'Jam pendaftaran: ' + service.opening_time + '–' + service.closing_time + ' WIB.'
                    : 'Tanpa batas waktu pendaftaran.';
            });
            document.dispatchEvent(new Event('jknflow:service-availability'));

            updateDashboardQueueState(data);

            showCompletedUpdates(previousQueueStatuses, data.all_queues);
            previousQueueStatuses = Object.fromEntries(data.all_queues.map(function (queue) {
                return [String(queue.id), queue.status];
            }));

            const queues = data.queues;

            const currentCalledIds = queues.map(function (queue) {
                return String(queue.id);
            });

            // Pemeriksaan pertama: tampilkan status yang sedang dipanggil,
            // tetapi tidak membunyikan suara saat halaman pertama dibuka.
            if (previousCalledIds === null) {

                previousCalledIds = currentCalledIds;

                showNotification(queues, false);

                return;
            }

            // Periksa apakah ada antrean baru yang dipanggil.
            const newCall = currentCalledIds.some(function (id) {

                return !previousCalledIds.includes(id);

            });

            previousCalledIds = currentCalledIds;

            showNotification(queues, newCall);

        } catch (error) {

            console.error(
                'Pemeriksaan notifikasi antrean gagal:',
                error
            );

        }
    }

    // Periksa segera setelah dashboard dimuat.
    checkCalledQueues();

    // Periksa setiap 5 detik tanpa reload halaman.
    setInterval(checkCalledQueues, 5000);

})();
</script>

<?php require_once __DIR__ . '/../includes/footer.php'; ?>
