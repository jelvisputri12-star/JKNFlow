
<?php
require_once __DIR__ . '/includes/auth.php';
require_once __DIR__ . '/config/database.php';

$currentSessionName = isset($_SESSION['user_id'])
    ? (string)($_SESSION['full_name'] ?? 'Pengguna')
    : '';
$currentSessionEmail = isset($_SESSION['user_id'])
    ? (string)($_SESSION['email'] ?? '')
    : '';
$sessionExpiredNotice = isset($_GET['session_expired']) && $_GET['session_expired'] === '1';

$error = '';
$csrfToken = $_SESSION['login_csrf_token'] ?? '';
if (!is_string($csrfToken) || strlen($csrfToken) !== 64) {
    $csrfToken = bin2hex(random_bytes(32));
    $_SESSION['login_csrf_token'] = $csrfToken;
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $submittedToken = $_POST['csrf_token'] ?? '';
    $emailInput = $_POST['email'] ?? '';
    $password = $_POST['password'] ?? '';

    if (!is_string($submittedToken) || !hash_equals($csrfToken, $submittedToken)) {
        $error = 'Sesi login tidak valid. Silakan muat ulang halaman.';
    } elseif (!is_string($emailInput) || !is_string($password)) {
        $error = 'Email atau password tidak valid.';
    } else {
        // Email akun dinormalisasi agar login tidak sensitif pada kapitalisasi.
        $email = strtolower(trim($emailInput));
    }

    if ($error === '' && ($email === '' || $password === '')) {
        $error = 'Email dan password wajib diisi.';
    } elseif ($error === '' && (
        strlen($email) > 150 || strlen($password) > 4096
        || !filter_var($email, FILTER_VALIDATE_EMAIL)
    )) {
        $error = 'Email atau password tidak valid.';
    }

    if ($error === '') {
        $stmt = $pdo->prepare(
            "SELECT
                users.id,
                users.full_name,
                users.email,
                users.password,
                users.is_active,
                roles.name AS role
            FROM users
            JOIN roles ON users.role_id = roles.id
            WHERE LOWER(users.email) = LOWER(?)
            LIMIT 1"
        );

        $stmt->execute([$email]);
        $user = $stmt->fetch();

        if ($user && password_verify($password, (string)$user['password'])) {
            if ((int)$user['is_active'] !== 1) {
                $error = 'Akun Anda belum aktif. Silakan hubungi administrator.';
            } else {
                session_regenerate_id(true);
                $_SESSION = [];

                $_SESSION['user_id'] = $user['id'];
                $_SESSION['full_name'] = $user['full_name'];
                $_SESSION['email'] = $user['email'];
                $_SESSION['role'] = $user['role'];

                // Catat login berhasil ke audit_logs.
                // Jika pencatatan gagal, proses login tetap dilanjutkan.
                try {
                    $auditStmt = $pdo->prepare(
                        "INSERT INTO audit_logs
                            (user_id, action, entity_type, entity_id, details)
                         VALUES
                            (:user_id, :action, :entity_type, :entity_id, :details)"
                    );

                    $auditStmt->execute([
                        'user_id' => $user['id'],
                        'action' => 'login',
                        'entity_type' => 'user',
                        'entity_id' => $user['id'],
                        'details' => 'Pengguna berhasil login ke sistem.'
                    ]);
                } catch (PDOException $auditError) {
                    // Jangan gagalkan autentikasi hanya karena audit log bermasalah.
                    error_log('JKNFlow audit login gagal: ' . $auditError->getMessage());
                }

                header('Location: index.php');
                exit;
            }
        } else {
            $error = 'Email atau password salah.';
        }
    }
}

require_once __DIR__ . '/includes/header.php';
?>

<main class="jf-login">

    <!-- BACKGROUND DECORATION -->
    <div class="jf-bg-orb jf-orb-one"></div>
    <div class="jf-bg-orb jf-orb-two"></div>
    <div class="jf-bg-orb jf-orb-three"></div>

    <!-- LEFT SIDE -->
    <section class="jf-left">

        <div class="jf-brand">
            <div class="jf-brand-icon">
                <i class="bi bi-heart-pulse-fill"></i>
            </div>

            <div>
                <h2>JKNFlow</h2>
                <span>Digital Health Service</span>
            </div>
        </div>

        <div class="jf-left-content">

            <div class="jf-tag">
                <span class="jf-tag-dot"></span>
                Queue Management & Monitoring
            </div>

            <h1>
                Better Service,<br>
                <span>Smarter Flow.</span>
            </h1>

            <p class="jf-description">
                Simulasi sistem pelayanan digital untuk
                mengelola antrean, memantau aktivitas,
                dan mengorganisasi proses pelayanan
                secara terstruktur.
            </p>

            <!-- ILLUSTRATION -->
            <div class="jf-illustration">

                <svg viewBox="0 0 600 390"
                     xmlns="http://www.w3.org/2000/svg"
                     role="img"
                     aria-label="Ilustrasi pelayanan digital">

                    <!-- DECORATIVE BACKGROUND -->
                    <circle cx="305" cy="180" r="155"
                            fill="#FFFFFF" opacity=".08"/>

                    <circle cx="305" cy="180" r="125"
                            fill="none"
                            stroke="#FFFFFF"
                            stroke-opacity=".20"
                            stroke-width="2"
                            stroke-dasharray="5 9"/>

                    <!-- FLOATING CROSS -->
                    <g opacity=".8">
                        <rect x="70" y="55" width="48" height="48"
                              rx="15" fill="#77D9FF"/>
                        <path d="M94 67 V91 M82 79 H106"
                              stroke="#FFFFFF"
                              stroke-width="7"
                              stroke-linecap="round"/>
                    </g>

                    <g opacity=".9">
                        <rect x="440" y="70" width="55" height="55"
                              rx="17" fill="#FFC857"/>
                        <path d="M467 83 V112 M452 97 H482"
                              stroke="#FFFFFF"
                              stroke-width="7"
                              stroke-linecap="round"/>
                    </g>

                    <!-- MONITOR -->
                    <rect x="365" y="135" width="165" height="115"
                          rx="19" fill="#FFFFFF"/>

                    <rect x="378" y="148" width="139" height="87"
                          rx="12" fill="#EAF6FF"/>

                    <path d="M390 192
                             H408
                             L421 176
                             L432 208
                             L445 178
                             L459 194
                             H475
                             L488 166
                             L501 197
                             H508"
                          fill="none"
                          stroke="#1684D8"
                          stroke-width="4"
                          stroke-linejoin="round"
                          stroke-linecap="round"/>

                    <rect x="410" y="250" width="75" height="12"
                          rx="6" fill="#B9D9F5"/>

                    <rect x="432" y="262" width="30" height="27"
                          rx="5" fill="#D8EDFF"/>

                    <rect x="410" y="286" width="75" height="10"
                          rx="5" fill="#FFFFFF" opacity=".7"/>

                    <!-- CHAIR -->
                    <rect x="120" y="235" width="120" height="100"
                          rx="24" fill="#1749A4"/>

                    <rect x="105" y="215" width="150" height="45"
                          rx="20" fill="#5AA8F3"/>

                    <rect x="122" y="325" width="16" height="40"
                          rx="5" fill="#1749A4"/>

                    <rect x="222" y="325" width="16" height="40"
                          rx="5" fill="#1749A4"/>

                    <!-- PERSON HEAD -->
                    <circle cx="270" cy="142" r="42"
                            fill="#F3C4A4"/>

                    <!-- HAIR -->
                    <path d="M228 139
                             C224 100 257 85 286 103
                             C303 115 310 130 302 150
                             L291 132
                             C277 127 264 125 248 138
                             L235 157 Z"
                          fill="#273C72"/>

                    <!-- BODY -->
                    <path d="M242 184
                             C216 193 208 225 218 262
                             L301 262
                             C308 224 299 195 279 184 Z"
                          fill="#FFFFFF"/>

                    <!-- SHIRT DETAIL -->
                    <path d="M254 187 L270 212 L285 187"
                          fill="none"
                          stroke="#D8EDFF"
                          stroke-width="4"/>

                    <!-- ARM LEFT -->
                    <path d="M226 205
                             L190 245
                             L222 274
                             L244 245"
                          fill="#F3C4A4"/>

                    <!-- ARM RIGHT -->
                    <path d="M290 204
                             L320 241
                             L347 222
                             L315 192"
                          fill="#F3C4A4"/>

                    <!-- CLIPBOARD -->
                    <rect x="318" y="200" width="48" height="65"
                          rx="9" fill="#FFC857"
                          transform="rotate(10 318 200)"/>

                    <rect x="326" y="211" width="33" height="44"
                          rx="5" fill="#FFFFFF"
                          transform="rotate(10 326 211)"/>

                    <path d="M332 224 L350 228 M330 234 L348 238 M328 244 L345 248"
                          stroke="#B8D6F1"
                          stroke-width="3"
                          stroke-linecap="round"/>

                    <!-- LEGS -->
                    <path d="M230 260
                             L280 260
                             L265 322
                             L230 322 Z"
                          fill="#1749A4"/>

                    <path d="M280 260
                             L300 260
                             L315 322
                             L280 322 Z"
                          fill="#2364C8"/>

                    <!-- SHOES -->
                    <path d="M230 320
                             L265 320
                             L278 338
                             L222 338
                             Q215 330 230 320"
                          fill="#102C70"/>

                    <path d="M280 320
                             L315 320
                             L330 338
                             L275 338
                             Q270 330 280 320"
                          fill="#102C70"/>

                    <!-- STETHOSCOPE -->
                    <path d="M250 205
                             C235 220 244 242 262 242
                             C277 242 284 231 284 220"
                          fill="none"
                          stroke="#159A83"
                          stroke-width="5"
                          stroke-linecap="round"/>

                    <circle cx="284" cy="220" r="9"
                            fill="#FFFFFF"
                            stroke="#159A83"
                            stroke-width="4"/>

                    <!-- FLOATING QUEUE CARD -->
                    <rect x="65" y="145" width="125" height="72"
                          rx="18" fill="#FFFFFF"/>

                    <circle cx="89" cy="174" r="12"
                            fill="#DFF7EE"/>

                    <path d="M83 174 L88 179 L96 169"
                          fill="none"
                          stroke="#159A83"
                          stroke-width="3"
                          stroke-linecap="round"/>

                    <rect x="108" y="168" width="60"
                          height="7" rx="3.5"
                          fill="#B9D9F5"/>

                    <rect x="108" y="182" width="45"
                          height="7" rx="3.5"
                          fill="#D5E8F8"/>

                    <rect x="80" y="196" width="88"
                          height="8" rx="4"
                          fill="#EAF6FF"/>

                    <!-- SMALL DECORATIONS -->
                    <circle cx="365" cy="95" r="8"
                            fill="#70E0C2"/>

                    <circle cx="150" cy="120" r="7"
                            fill="#FFC857"/>

                    <circle cx="530" cy="315" r="11"
                            fill="#70E0C2"/>

                    <circle cx="100" cy="300" r="8"
                            fill="#77D9FF"/>

                    <path d="M120 100 Q160 80 200 110"
                          stroke="#FFFFFF"
                          stroke-opacity=".6"
                          stroke-width="2"
                          stroke-dasharray="5 6"
                          fill="none"/>

                    <path d="M350 320 Q380 345 410 320"
                          stroke="#FFFFFF"
                          stroke-opacity=".6"
                          stroke-width="2"
                          stroke-dasharray="5 6"
                          fill="none"/>

                </svg>

            </div>

            <!-- FEATURE CHIPS -->
            <div class="jf-features">

                <div class="jf-feature">
                    <i class="bi bi-ticket-perforated-fill"></i>
                    <span>Digital Queue</span>
                </div>

                <div class="jf-feature">
                    <i class="bi bi-graph-up-arrow"></i>
                    <span>Monitoring</span>
                </div>

                <div class="jf-feature">
                    <i class="bi bi-shield-check"></i>
                    <span>Role Access</span>
                </div>

            </div>

        </div>

        <div class="jf-left-footer">
            <i class="bi bi-shield-check"></i>
            Independent Simulation Project
        </div>

    </section>

    <!-- RIGHT SIDE -->
    <section class="jf-right">

        <div class="jf-form-decoration jf-form-circle"></div>
        <div class="jf-form-decoration jf-form-ring"></div>

        <div class="jf-form-card">

            <div class="jf-form-brand">
                <div class="jf-form-brand-icon">
                    <i class="bi bi-person-lock"></i>
                </div>
                <span>ACCOUNT ACCESS</span>
            </div>

            <h1>
                Hello,<br>
                Welcome Back
            </h1>

            <p class="jf-form-subtitle">
                Masuk ke akun Anda untuk melanjutkan
                aktivitas di JKNFlow.
            </p>

            <?php if ($sessionExpiredNotice): ?>
                <div class="alert alert-warning" role="status">
                    Sesi berakhir karena akun dinonaktifkan atau data aksesnya berubah. Silakan login kembali.
                </div>
            <?php endif; ?>

            <?php if ($currentSessionName !== ''): ?>
                <div class="alert alert-info" role="status">
                    Anda sedang masuk sebagai <strong><?= htmlspecialchars($currentSessionName, ENT_QUOTES, 'UTF-8') ?></strong>
                    <?php if ($currentSessionEmail !== ''): ?>
                        (<?= htmlspecialchars($currentSessionEmail, ENT_QUOTES, 'UTF-8') ?>)
                    <?php endif; ?>.
                    Masukkan kredensial akun lain untuk beralih akun. Sesi hanya akan berganti jika login berhasil.
                </div>
            <?php endif; ?>

            <?php if ($error): ?>
                <div class="alert alert-danger">
                    <i class="bi bi-exclamation-circle me-2"></i>
                    <?= htmlspecialchars($error) ?>
                </div>
            <?php endif; ?>

            <form method="POST" class="jf-form">

                <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrfToken, ENT_QUOTES, 'UTF-8') ?>">

                <div class="jf-field">

                    <label for="email">Email Address</label>

                    <div class="jf-input">
                        <i class="bi bi-envelope"></i>

                        <input
                            id="email"
                            type="email"
                            name="email"
                            placeholder="Masukkan email"
                            autocomplete="username"
                            maxlength="150"
                            required
                        >
                    </div>

                </div>

                <div class="jf-field">

                    <label for="password">Password</label>

                    <div class="jf-input">
                        <i class="bi bi-lock"></i>

                        <input
                            id="password"
                            type="password"
                            name="password"
                            placeholder="Masukkan password"
                            autocomplete="current-password"
                            maxlength="4096"
                            required
                        >

                        <button
                            type="button"
                            class="jf-password-toggle"
                            id="togglePassword"
                            aria-label="Tampilkan password"
                        >
                            <i class="bi bi-eye"></i>
                        </button>
                    </div>

                </div>

                <button type="submit" class="jf-login-button">
                    LOGIN NOW
                    <i class="bi bi-arrow-right"></i>
                </button>

                <div class="text-center mt-4" style="font-size:13px;color:#8094ae;">
                    Belum punya akun?
                        <a
                     href="register.php"
                        style="color:#1678d5;font-weight:700;text-decoration:none;"
                        >
                    Daftar sekarang
                        </a>
                </div>
            </form>

            <div class="jf-disclaimer">
                <i class="bi bi-info-circle"></i>

                <p>
                    JKNFlow merupakan aplikasi simulasi
                    independen, bukan sistem resmi BPJS
                    Kesehatan dan tidak terintegrasi
                    dengan sistem BPJS Kesehatan.
                </p>
            </div>

            <div class="jf-form-footer">
                JKNFlow · Service Flow & Monitoring System
            </div>

        </div>

    </section>

</main>

<?php require_once __DIR__ . '/includes/footer.php'; ?>
