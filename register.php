
<?php
require_once __DIR__ . '/includes/auth.php';
require_once __DIR__ . '/config/database.php';

if (isset($_SESSION['user_id'])) {
    header('Location: index.php');
    exit;
}

if (empty($_SESSION['register_csrf'])) {
    $_SESSION['register_csrf'] = bin2hex(random_bytes(32));
}

$message = '';
$messageType = '';
$fullName = '';
$email = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $csrf = $_POST['csrf_token'] ?? '';
    $fullNameInput = $_POST['full_name'] ?? '';
    $emailInput = $_POST['email'] ?? '';
    $passwordInput = $_POST['password'] ?? '';
    $confirmPasswordInput = $_POST['confirm_password'] ?? '';
    $fullName = is_string($fullNameInput) ? trim($fullNameInput) : '';
    $email = is_string($emailInput) ? strtolower(trim($emailInput)) : '';
    $password = is_string($passwordInput) ? $passwordInput : '';
    $confirmPassword = is_string($confirmPasswordInput) ? $confirmPasswordInput : '';

    try {
        if (!is_string($csrf) || !hash_equals($_SESSION['register_csrf'], $csrf)) {
            throw new Exception('Permintaan tidak valid. Silakan muat ulang halaman.');
        }

        if (!is_string($fullNameInput) || !is_string($emailInput) || !is_string($passwordInput) || !is_string($confirmPasswordInput)) {
            throw new Exception('Format data pendaftaran tidak valid.');
        }

        if ($fullName === '' || $email === '' || $password === '' || $confirmPassword === '') {
            throw new Exception('Semua kolom wajib diisi.');
        }

        if (strlen($fullName) < 3) {
            throw new Exception('Nama minimal 3 karakter.');
        }

        if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
            throw new Exception('Format email tidak valid.');
        }

        if (strlen($email) > 150 || strlen($password) > 4096) {
            throw new Exception('Panjang data melebihi batas yang diperbolehkan.');
        }

        if (strlen($password) < 8) {
            throw new Exception('Password minimal 8 karakter.');
        }

        if ($password !== $confirmPassword) {
            throw new Exception('Konfirmasi password tidak cocok.');
        }

        $checkEmail = $pdo->prepare("
            SELECT id FROM users WHERE LOWER(email) = LOWER(?) LIMIT 1
        ");
        $checkEmail->execute([$email]);

        if ($checkEmail->fetch()) {
            throw new Exception('Email sudah terdaftar. Silakan gunakan email lain.');
        }

        $roleStmt = $pdo->prepare("
            SELECT id FROM roles WHERE name = 'participant' LIMIT 1
        ");
        $roleStmt->execute();
        $participantRole = $roleStmt->fetch();

        if (!$participantRole) {
            throw new Exception('Role peserta tidak ditemukan pada database.');
        }

        $hashedPassword = password_hash($password, PASSWORD_DEFAULT);

        $pdo->beginTransaction();

        $insertUser = $pdo->prepare("
            INSERT INTO users (role_id, full_name, email, password, is_active)
            VALUES (?, ?, ?, ?, 1)
        ");

        $insertUser->execute([
            $participantRole['id'],
            $fullName,
            $email,
            $hashedPassword
        ]);

        $newUserId = (int)$pdo->lastInsertId();

        $auditStmt = $pdo->prepare("
            INSERT INTO audit_logs
                (user_id, action, entity_type, entity_id, details, created_at)
            VALUES (?, ?, ?, ?, ?, NOW())
        ");

        $auditStmt->execute([
            $newUserId,
            'register',
            'user',
            $newUserId,
            'Pengguna mendaftarkan akun peserta baru.'
        ]);

        $pdo->commit();

        $message = 'Pendaftaran berhasil! Silakan login menggunakan akun Anda.';
        $messageType = 'success';

        $_SESSION['register_csrf'] = bin2hex(random_bytes(32));

    } catch (Exception $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }

        $message = $e->getMessage();
        $messageType = 'danger';
    }
}

require_once __DIR__ . '/includes/header.php';
?>

<style>
/* PENYESUAIAN REGISTER - TETAP MENGGUNAKAN STYLE LOGIN */
.jf-register-card {
    max-width: 540px;
}

.jf-register-card h1 {
    margin-bottom: 10px;
}

.jf-register-card .jf-form-subtitle {
    margin-bottom: 20px;
}

.jf-register-card .jf-field {
    margin-bottom: 15px;
}

.jf-register-hint {
    display: block;
    color: #7d92ae;
    font-size: 11px;
    margin-top: 6px;
}

.jf-register-login-link {
    text-align: center;
    color: #8094ae;
    font-size: 13px;
    margin-top: 20px;
}

.jf-register-login-link a {
    color: #1678d5;
    font-weight: 700;
    text-decoration: none;
}

.jf-register-login-link a:hover {
    text-decoration: underline;
}

@media(max-width:900px) {
    .jf-register-card {
        max-width: 600px;
    }
}
</style>

<main class="jf-login">

    <div class="jf-bg-orb jf-orb-one"></div>
    <div class="jf-bg-orb jf-orb-two"></div>
    <div class="jf-bg-orb jf-orb-three"></div>

    <!-- PANEL KIRI -->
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
                Digital Queue Registration
            </div>

            <h1>
                Start Your Journey,<br>
                <span>Better Service.</span>
            </h1>

            <p class="jf-description">
                Buat akun JKNFlow untuk mendaftar antrean layanan,
                memantau status pelayanan, dan menikmati pengalaman
                pengelolaan antrean digital yang lebih terstruktur.
            </p>

            <!-- ILUSTRASI YANG SAMA DENGAN LOGIN -->
            <div class="jf-illustration">

                <svg viewBox="0 0 600 390"
                     xmlns="http://www.w3.org/2000/svg"
                     role="img"
                     aria-label="Ilustrasi pelayanan digital">

                    <circle cx="305" cy="180" r="155"
                            fill="#FFFFFF" opacity=".08"/>

                    <circle cx="305" cy="180" r="125"
                            fill="none"
                            stroke="#FFFFFF"
                            stroke-opacity=".20"
                            stroke-width="2"
                            stroke-dasharray="5 9"/>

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

                    <rect x="365" y="135" width="165" height="115"
                          rx="19" fill="#FFFFFF"/>

                    <rect x="378" y="148" width="139" height="87"
                          rx="12" fill="#EAF6FF"/>

                    <path d="M390 192 H408 L421 176 L432 208
                             L445 178 L459 194 H475 L488 166
                             L501 197 H508"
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

                    <rect x="120" y="235" width="120" height="100"
                          rx="24" fill="#1749A4"/>

                    <rect x="105" y="215" width="150" height="45"
                          rx="20" fill="#5AA8F3"/>

                    <rect x="122" y="325" width="16" height="40"
                          rx="5" fill="#1749A4"/>

                    <rect x="222" y="325" width="16" height="40"
                          rx="5" fill="#1749A4"/>

                    <circle cx="270" cy="142" r="42"
                            fill="#F3C4A4"/>

                    <path d="M228 139
                             C224 100 257 85 286 103
                             C303 115 310 130 302 150
                             L291 132
                             C277 127 264 125 248 138
                             L235 157 Z"
                          fill="#273C72"/>

                    <path d="M242 184
                             C216 193 208 225 218 262
                             L301 262
                             C308 224 299 195 279 184 Z"
                          fill="#FFFFFF"/>

                    <path d="M254 187 L270 212 L285 187"
                          fill="none"
                          stroke="#D8EDFF"
                          stroke-width="4"/>

                    <path d="M226 205 L190 245 L222 274 L244 245"
                          fill="#F3C4A4"/>

                    <path d="M290 204 L320 241 L347 222 L315 192"
                          fill="#F3C4A4"/>

                    <rect x="318" y="200" width="48" height="65"
                          rx="9" fill="#FFC857"
                          transform="rotate(10 318 200)"/>

                    <rect x="326" y="211" width="33" height="44"
                          rx="5" fill="#FFFFFF"
                          transform="rotate(10 326 211)"/>

                    <path d="M332 224 L350 228 M330 234 L348 238
                             M328 244 L345 248"
                          stroke="#B8D6F1"
                          stroke-width="3"
                          stroke-linecap="round"/>

                    <path d="M230 260 L280 260 L265 322 L230 322 Z"
                          fill="#1749A4"/>

                    <path d="M280 260 L300 260 L315 322 L280 322 Z"
                          fill="#2364C8"/>

                    <path d="M230 320 L265 320 L278 338 L222 338
                             Q215 330 230 320"
                          fill="#102C70"/>

                    <path d="M280 320 L315 320 L330 338 L275 338
                             Q270 330 280 320"
                          fill="#102C70"/>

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

    <!-- PANEL KANAN -->
    <section class="jf-right">

        <div class="jf-form-decoration jf-form-circle"></div>
        <div class="jf-form-decoration jf-form-ring"></div>

        <div class="jf-form-card jf-register-card">

            <div class="jf-form-brand">
                <div class="jf-form-brand-icon">
                    <i class="bi bi-person-plus-fill"></i>
                </div>

                <span>ACCOUNT REGISTRATION</span>
            </div>

            <h1>Create Account</h1>

            <p class="jf-form-subtitle">
                Daftarkan akun Anda untuk mulai menggunakan
                layanan antrean digital JKNFlow.
            </p>

            <?php if ($message !== ''): ?>

                <div class="alert alert-<?= htmlspecialchars($messageType) ?> mb-3">

                    <i class="bi <?= $messageType === 'success'
                        ? 'bi-check-circle-fill'
                        : 'bi-exclamation-circle-fill' ?> me-2"></i>

                    <?= htmlspecialchars($message) ?>

                    <?php if ($messageType === 'success'): ?>
                        <div class="mt-3">
                            <a href="login.php" class="btn btn-sm btn-success">
                                Login Sekarang
                            </a>
                        </div>
                    <?php endif; ?>

                </div>

            <?php endif; ?>

            <?php if ($messageType !== 'success'): ?>

            <form method="POST" class="jf-form" autocomplete="on">

                <input type="hidden"
                       name="csrf_token"
                       value="<?= htmlspecialchars($_SESSION['register_csrf']) ?>">

                <!-- NAMA -->
                <div class="jf-field">

                    <label for="full_name">Nama</label>

                    <div class="jf-input">
                        <i class="bi bi-person"></i>

                        <input
                            id="full_name"
                            type="text"
                            name="full_name"
                            placeholder="Masukkan nama lengkap"
                            value="<?= htmlspecialchars($fullName, ENT_QUOTES, 'UTF-8') ?>"
                            autocomplete="name"
                            maxlength="150"
                            required
                        >
                    </div>

                </div>

                <!-- EMAIL -->
                <div class="jf-field">

                    <label for="email">Email Address</label>

                    <div class="jf-input">
                        <i class="bi bi-envelope"></i>

                        <input
                            id="email"
                            type="email"
                            name="email"
                            placeholder="contoh: nama@gmail.com"
                            value="<?= htmlspecialchars($email, ENT_QUOTES, 'UTF-8') ?>"
                            autocomplete="email"
                            maxlength="150"
                            required
                        >
                    </div>

                    <small class="jf-register-hint">
                        <i class="bi bi-info-circle me-1"></i>
                        Contoh email: nama@gmail.com
                    </small>

                </div>

                <!-- PASSWORD -->
                <div class="jf-field">

                    <label for="registerPassword">Password</label>

                    <div class="jf-input">
                        <i class="bi bi-lock"></i>

                        <input
                            id="registerPassword"
                            type="password"
                            name="password"
                            placeholder="Minimal 8 karakter"
                            autocomplete="new-password"
                            minlength="8"
                            maxlength="4096"
                            required
                        >

                        <button
                            type="button"
                            class="jf-password-toggle"
                            onclick="togglePassword('registerPassword', this)"
                            aria-label="Tampilkan password"
                        >
                            <i class="bi bi-eye"></i>
                        </button>
                    </div>

                </div>

                <!-- KONFIRMASI PASSWORD -->
                <div class="jf-field">

                    <label for="registerConfirmPassword">
                        Konfirmasi Password
                    </label>

                    <div class="jf-input">
                        <i class="bi bi-lock-fill"></i>

                        <input
                            id="registerConfirmPassword"
                            type="password"
                            name="confirm_password"
                            placeholder="Ulangi password"
                            autocomplete="new-password"
                            minlength="8"
                            maxlength="4096"
                            required
                        >

                        <button
                            type="button"
                            class="jf-password-toggle"
                            onclick="togglePassword('registerConfirmPassword', this)"
                            aria-label="Tampilkan konfirmasi password"
                        >
                            <i class="bi bi-eye"></i>
                        </button>
                    </div>

                </div>

                <button type="submit" class="jf-login-button">
                    CREATE ACCOUNT
                    <i class="bi bi-arrow-right"></i>
                </button>

            </form>

            <?php endif; ?>

            <div class="jf-register-login-link">
                Sudah memiliki akun?
                <a href="login.php">Login sekarang</a>
            </div>

            <div class="jf-disclaimer">
                <i class="bi bi-info-circle"></i>

                <p>
                    JKNFlow merupakan aplikasi simulasi independen,
                    bukan sistem resmi BPJS Kesehatan dan tidak
                    terintegrasi dengan sistem BPJS Kesehatan.
                </p>
            </div>

            <div class="jf-form-footer">
                JKNFlow · Service Flow & Monitoring System
            </div>

        </div>

    </section>

</main>

<script>
function togglePassword(inputId, button) {
    const input = document.getElementById(inputId);
    const icon = button.querySelector('i');

    if (input.type === 'password') {
        input.type = 'text';
        icon.classList.remove('bi-eye');
        icon.classList.add('bi-eye-slash');
    } else {
        input.type = 'password';
        icon.classList.remove('bi-eye-slash');
        icon.classList.add('bi-eye');
    }
}
</script>

<?php require_once __DIR__ . '/includes/footer.php'; ?>
