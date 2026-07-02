<?php
require_once '../includes/config.php';
require_once '../includes/functions.php';

// Check if already logged in
if (isset($_SESSION['admin_logged_in']) && $_SESSION['admin_logged_in'] === true) {
    header('Location: dashboard.php');
    exit;
}

$error = '';
$success = '';

// Handle login attempt with better security
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    // CSRF Protection
    if (CSRF_PROTECTION && (!isset($_POST['csrf_token']) || !verifyCSRFToken($_POST['csrf_token']))) {
        $error = 'Invalid security token. Please try again.';
    } else {
        $username = sanitizeInput($_POST['username'] ?? '');
        $password = $_POST['password'] ?? '';

        $rate_limit_disabled = true;

        if (!$rate_limit_disabled && RATE_LIMIT_ENABLED) {
            $ip = $_SERVER['REMOTE_ADDR'];
            $attempt_key = 'login_attempts_' . $ip;
            if (!isset($_SESSION[$attempt_key])) {
                $_SESSION[$attempt_key] = 0;
            }
            if ($_SESSION[$attempt_key] >= 5) {
                $error = 'Too many failed attempts. Please try again after 15 minutes.';
            }
        }

        if (empty($error)) {
            try {
                $db = Database::getInstance()->getConnection();
                $check_column = $db->query("SHOW COLUMNS FROM users LIKE 'status'");
                $has_status = $check_column->num_rows > 0;

                if ($has_status) {
                    $stmt = $db->prepare("SELECT id, username, password, role, status FROM users WHERE username = ? AND role = 'admin' AND status = 'active'");
                } else {
                    $stmt = $db->prepare("SELECT id, username, password, role FROM users WHERE username = ? AND role = 'admin'");
                }

                $stmt->bind_param("s", $username);
                $stmt->execute();
                $result = $stmt->get_result();

                if ($row = $result->fetch_assoc()) {
                    if ($row['password'] === md5($password) || password_verify($password, $row['password'])) {
                        if ($row['password'] === md5($password)) {
                            $new_hash = password_hash($password, PASSWORD_BCRYPT);
                            $update_stmt = $db->prepare("UPDATE users SET password = ? WHERE id = ?");
                            $update_stmt->bind_param("si", $new_hash, $row['id']);
                            $update_stmt->execute();
                        }

                        $_SESSION['admin_logged_in'] = true;
                        $_SESSION['admin_id'] = $row['id'];
                        $_SESSION['admin_username'] = $row['username'];
                        $_SESSION['login_time'] = time();

                        if (!$rate_limit_disabled && RATE_LIMIT_ENABLED && isset($attempt_key)) {
                            unset($_SESSION[$attempt_key]);
                        }

                        session_regenerate_id(true);
                        header('Location: dashboard.php');
                        exit;
                    } else {
                        $error = 'Invalid username or password.';
                        if (!$rate_limit_disabled && RATE_LIMIT_ENABLED && isset($attempt_key)) {
                            $_SESSION[$attempt_key]++;
                        }
                    }
                } else {
                    $error = 'Invalid username or password.';
                    if (!$rate_limit_disabled && RATE_LIMIT_ENABLED && isset($attempt_key)) {
                        $_SESSION[$attempt_key]++;
                    }
                }
            } catch (Exception $e) {
                debugLog("Login error: " . $e->getMessage(), 'error');
                $error = 'An error occurred: ' . $e->getMessage();
            }
        }
    }
}

$csrf_token = generateCSRFToken();
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0, viewport-fit=cover">
    <title>Admin Login — VaxTrack</title>
    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <link href="https://fonts.googleapis.com/css2?family=Syne:wght@700;800&family=DM+Sans:wght@300;400;500;600&display=swap" rel="stylesheet">
    <link href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.10.0/font/bootstrap-icons.css" rel="stylesheet">
    <style>
        *, *::before, *::after { box-sizing: border-box; margin: 0; padding: 0; }

        :root {
            --bg:        #0F1623;
            --bg-2:      #161E2E;
            --bg-card:   rgba(255,255,255,0.04);
            --border:    rgba(255,255,255,0.08);
            --border-focus: rgba(139,143,199,0.6);
            --teal:      #00C9A7;
            --teal-dim:  rgba(0,201,167,0.12);
            --lavender:  #8B8FC7;
            --lavender-dim: rgba(139,143,199,0.12);
            --red:       #FF4D6D;
            --white:     #FFFFFF;
            --muted:     rgba(255,255,255,0.40);
            --text:      rgba(255,255,255,0.88);
        }

        html, body {
            height: 100%;
            background: var(--bg);
            color: var(--text);
            font-family: 'DM Sans', sans-serif;
            font-weight: 400;
            overflow-x: hidden;
        }

        /* ── Page grid — left brand / right form ── */
        .page {
            min-height: 100vh;
            display: grid;
            grid-template-columns: 1fr 1fr;
        }

        /* ── Left panel ── */
        .left {
            position: relative;
            display: flex;
            flex-direction: column;
            justify-content: center;
            padding: 60px 56px 60px 64px;
            background: var(--bg);
            overflow: hidden;
        }

        .left::before {
            content: '';
            position: absolute;
            inset: 0;
            background:
                radial-gradient(ellipse 60% 50% at 20% 80%, rgba(0,201,167,0.06) 0%, transparent 70%),
                radial-gradient(ellipse 50% 40% at 80% 20%, rgba(139,143,199,0.08) 0%, transparent 70%);
            pointer-events: none;
        }

        .eyebrow {
            display: inline-flex;
            align-items: center;
            gap: 8px;
            font-size: 11px;
            font-weight: 600;
            letter-spacing: 0.15em;
            text-transform: uppercase;
            color: var(--lavender);
            margin-bottom: 28px;
        }
        .eyebrow span {
            display: inline-block;
            width: 24px;
            height: 1.5px;
            background: var(--lavender);
        }

        .brand {
            font-family: 'Syne', sans-serif;
            font-size: clamp(48px, 5vw, 72px);
            font-weight: 800;
            line-height: 1;
            letter-spacing: -0.03em;
            color: var(--white);
            margin-bottom: 8px;
        }
        .brand em { font-style: normal; color: var(--teal); }

        .tagline {
            font-size: 16px;
            font-weight: 300;
            color: var(--muted);
            line-height: 1.6;
            max-width: 360px;
            margin-bottom: 48px;
        }

        /* ECG line */
        .ecg-wrap {
            margin-bottom: 48px;
            position: relative;
            overflow: hidden;
            border-radius: 4px;
        }
        .ecg-svg {
            width: 200%;
            height: 52px;
            display: block;
            animation: ecgScroll 3s linear infinite;
        }
        @keyframes ecgScroll {
            from { transform: translateX(0); }
            to   { transform: translateX(-50%); }
        }
        .ecg-line {
            fill: none;
            stroke: var(--lavender);
            stroke-width: 2;
            stroke-linecap: round;
            stroke-linejoin: round;
            filter: drop-shadow(0 0 6px rgba(139,143,199,0.65));
        }
        .ecg-wrap::before,
        .ecg-wrap::after {
            content: '';
            position: absolute;
            top: 0; bottom: 0;
            width: 48px;
            z-index: 2;
            pointer-events: none;
        }
        .ecg-wrap::before { left: 0;  background: linear-gradient(to right, var(--bg), transparent); }
        .ecg-wrap::after  { right: 0; background: linear-gradient(to left, var(--bg), transparent); }

        /* Info cards */
        .info-cards {
            display: flex;
            flex-direction: column;
            gap: 12px;
        }
        .info-card {
            display: flex;
            align-items: center;
            gap: 14px;
            padding: 14px 16px;
            border: 1px solid var(--border);
            border-radius: 14px;
            background: var(--bg-card);
            font-size: 13px;
            color: rgba(255,255,255,0.6);
        }
        .info-card-icon {
            width: 36px;
            height: 36px;
            border-radius: 10px;
            background: var(--lavender-dim);
            color: var(--lavender);
            display: flex;
            align-items: center;
            justify-content: center;
            font-size: 16px;
            flex-shrink: 0;
        }
        .info-card strong { color: var(--white); display: block; font-size: 13px; font-weight: 600; margin-bottom: 1px; }

        .left-footer {
            position: absolute;
            bottom: 28px;
            left: 64px;
            font-size: 11.5px;
            color: rgba(255,255,255,0.18);
            display: flex;
            align-items: center;
            gap: 6px;
        }
        .left-footer i { color: var(--red); font-size: 10px; }

        /* ── Right panel (form) ── */
        .right {
            background: var(--bg-2);
            border-left: 1px solid var(--border);
            display: flex;
            flex-direction: column;
            align-items: center;
            justify-content: center;
            padding: 60px 56px;
            position: relative;
            overflow: hidden;
        }

        .right::before {
            content: '';
            position: absolute;
            top: -120px; right: -120px;
            width: 380px; height: 380px;
            border-radius: 50%;
            background: radial-gradient(circle, rgba(139,143,199,0.06) 0%, transparent 70%);
            pointer-events: none;
        }

        /* Back link */
        .back-link {
            position: absolute;
            top: 28px;
            left: 32px;
            display: inline-flex;
            align-items: center;
            gap: 8px;
            font-size: 12.5px;
            font-weight: 500;
            color: var(--muted);
            text-decoration: none;
            transition: color 0.2s;
        }
        .back-link:hover { color: var(--white); }
        .back-link i { font-size: 14px; }

        /* Form card */
        .form-card {
            width: 100%;
            max-width: 400px;
        }

        .form-head {
            margin-bottom: 36px;
        }
        .form-eyebrow {
            font-size: 11px;
            font-weight: 600;
            letter-spacing: 0.14em;
            text-transform: uppercase;
            color: var(--lavender);
            margin-bottom: 10px;
        }
        .form-title {
            font-family: 'Syne', sans-serif;
            font-size: 28px;
            font-weight: 800;
            color: var(--white);
            line-height: 1.15;
            margin-bottom: 6px;
        }
        .form-subtitle {
            font-size: 13.5px;
            color: var(--muted);
        }

        /* Alert */
        .alert-box {
            display: flex;
            align-items: flex-start;
            gap: 10px;
            padding: 13px 16px;
            border-radius: 12px;
            font-size: 13px;
            margin-bottom: 24px;
            animation: slideDown 0.3s ease;
        }
        .alert-box.error   { background: rgba(255,77,109,0.12); border: 1px solid rgba(255,77,109,0.3); color: #ff8fa3; }
        .alert-box.success { background: rgba(0,201,167,0.1);   border: 1px solid rgba(0,201,167,0.3);  color: var(--teal); }
        .alert-box i { flex-shrink: 0; margin-top: 1px; }

        @keyframes slideDown {
            from { opacity: 0; transform: translateY(-8px); }
            to   { opacity: 1; transform: translateY(0); }
        }

        /* Demo hint */
        .demo-hint {
            display: flex;
            align-items: flex-start;
            gap: 10px;
            padding: 13px 16px;
            border-radius: 12px;
            font-size: 13px;
            margin-bottom: 24px;
            background: rgba(0,201,167,0.07);
            border: 1px solid rgba(0,201,167,0.2);
            color: rgba(255,255,255,0.55);
        }
        .demo-hint i { color: var(--teal); flex-shrink: 0; margin-top: 1px; }
        .demo-hint strong { color: var(--teal); }

        /* Fields */
        .field {
            position: relative;
            margin-bottom: 16px;
        }
        .field-label {
            display: block;
            font-size: 12px;
            font-weight: 600;
            letter-spacing: 0.05em;
            color: var(--muted);
            margin-bottom: 8px;
            text-transform: uppercase;
        }
        .field-inner {
            position: relative;
        }
        .field-icon {
            position: absolute;
            left: 16px;
            top: 50%;
            transform: translateY(-50%);
            color: var(--muted);
            font-size: 15px;
            pointer-events: none;
            transition: color 0.2s;
            z-index: 1;
        }
        .field-input {
            width: 100%;
            background: rgba(255,255,255,0.04);
            border: 1px solid var(--border);
            border-radius: 12px;
            padding: 13px 44px;
            font-family: 'DM Sans', sans-serif;
            font-size: 14.5px;
            color: var(--white);
            outline: none;
            transition: border-color 0.2s, background 0.2s, box-shadow 0.2s;
            -webkit-appearance: none;
        }
        .field-input::placeholder { color: rgba(255,255,255,0.22); }
        .field-input:focus {
            border-color: var(--lavender);
            background: rgba(139,143,199,0.06);
            box-shadow: 0 0 0 3px rgba(139,143,199,0.12);
        }
        .field-input:focus + .field-icon,
        .field-inner:focus-within .field-icon { color: var(--lavender); }

        .toggle-pw {
            position: absolute;
            right: 14px;
            top: 50%;
            transform: translateY(-50%);
            background: none;
            border: none;
            color: var(--muted);
            cursor: pointer;
            padding: 4px;
            font-size: 15px;
            transition: color 0.2s;
            z-index: 2;
        }
        .toggle-pw:hover { color: var(--lavender); }

        /* Remember row */
        .remember-row {
            display: flex;
            align-items: center;
            justify-content: space-between;
            margin-bottom: 24px;
            margin-top: 4px;
        }
        .check-label {
            display: flex;
            align-items: center;
            gap: 8px;
            font-size: 13px;
            color: var(--muted);
            cursor: pointer;
            user-select: none;
        }
        .check-label input[type="checkbox"] {
            width: 16px;
            height: 16px;
            accent-color: var(--lavender);
            cursor: pointer;
        }
        .forgot-link {
            font-size: 13px;
            color: var(--lavender);
            text-decoration: none;
            transition: color 0.2s;
        }
        .forgot-link:hover { color: var(--white); }

        /* Submit button */
        .btn-submit {
            width: 100%;
            padding: 14px;
            border-radius: 12px;
            border: none;
            background: var(--lavender);
            color: var(--white);
            font-family: 'DM Sans', sans-serif;
            font-size: 14.5px;
            font-weight: 600;
            cursor: pointer;
            transition: background 0.2s, transform 0.15s, box-shadow 0.2s;
            display: flex;
            align-items: center;
            justify-content: center;
            gap: 8px;
        }
        .btn-submit:hover {
            background: #9fa3d5;
            box-shadow: 0 6px 20px rgba(139,143,199,0.3);
            transform: translateY(-1px);
        }
        .btn-submit:active { transform: translateY(0); }
        .btn-submit:disabled { opacity: 0.6; cursor: not-allowed; transform: none; }

        /* Divider */
        .divider {
            display: flex;
            align-items: center;
            gap: 12px;
            margin: 24px 0;
            color: var(--muted);
            font-size: 11px;
            letter-spacing: 0.08em;
            text-transform: uppercase;
        }
        .divider::before, .divider::after {
            content: '';
            flex: 1;
            height: 1px;
            background: var(--border);
        }

        /* Patient portal link */
        .portal-switch {
            display: flex;
            align-items: center;
            justify-content: center;
            gap: 10px;
            padding: 13px 16px;
            border: 1px solid var(--border);
            border-radius: 12px;
            background: var(--bg-card);
            text-decoration: none;
            transition: border-color 0.2s, background 0.2s;
        }
        .portal-switch:hover {
            border-color: rgba(0,201,167,0.4);
            background: rgba(0,201,167,0.05);
        }
        .portal-switch-icon {
            width: 32px;
            height: 32px;
            border-radius: 8px;
            background: var(--teal-dim);
            color: var(--teal);
            display: flex;
            align-items: center;
            justify-content: center;
            font-size: 14px;
        }
        .portal-switch-text { font-size: 13px; color: var(--muted); }
        .portal-switch-text strong { display: block; color: var(--white); font-weight: 600; font-size: 13px; }
        .portal-switch i.arrow { margin-left: auto; color: var(--muted); font-size: 14px; }

        /* Security badges */
        .security-row {
            display: flex;
            justify-content: center;
            gap: 20px;
            margin-top: 28px;
            padding-top: 20px;
            border-top: 1px solid var(--border);
        }
        .sec-badge {
            display: flex;
            align-items: center;
            gap: 5px;
            font-size: 11px;
            color: rgba(255,255,255,0.25);
        }
        .sec-badge i { font-size: 11px; }

        /* Spinner */
        .spinner {
            width: 16px; height: 16px;
            border: 2px solid rgba(255,255,255,0.3);
            border-top-color: white;
            border-radius: 50%;
            animation: spin 0.7s linear infinite;
            display: none;
        }
        @keyframes spin { to { transform: rotate(360deg); } }

        /* Fade-up animation */
        .fade-up {
            opacity: 0;
            transform: translateY(20px);
            animation: fadeUp 0.5s cubic-bezier(.4,0,.2,1) forwards;
        }
        .fade-up:nth-child(1) { animation-delay: 0.05s; }
        .fade-up:nth-child(2) { animation-delay: 0.12s; }
        .fade-up:nth-child(3) { animation-delay: 0.19s; }
        .fade-up:nth-child(4) { animation-delay: 0.26s; }
        .fade-up:nth-child(5) { animation-delay: 0.33s; }
        .fade-up:nth-child(6) { animation-delay: 0.40s; }
        .fade-up:nth-child(7) { animation-delay: 0.47s; }
        @keyframes fadeUp {
            to { opacity: 1; transform: translateY(0); }
        }

        /* Modal */
        .modal-overlay {
            position: fixed;
            inset: 0;
            background: rgba(0,0,0,0.6);
            backdrop-filter: blur(6px);
            z-index: 1000;
            display: none;
            align-items: center;
            justify-content: center;
        }
        .modal-overlay.open { display: flex; }
        .modal-box {
            background: var(--bg-2);
            border: 1px solid var(--border);
            border-radius: 20px;
            padding: 32px;
            width: 100%;
            max-width: 400px;
            margin: 20px;
            animation: popIn 0.25s cubic-bezier(.4,0,.2,1);
        }
        @keyframes popIn {
            from { opacity: 0; transform: scale(0.95) translateY(8px); }
            to   { opacity: 1; transform: scale(1) translateY(0); }
        }
        .modal-title {
            font-family: 'Syne', sans-serif;
            font-size: 18px;
            font-weight: 700;
            color: var(--white);
            margin-bottom: 8px;
        }
        .modal-desc { font-size: 13.5px; color: var(--muted); margin-bottom: 24px; line-height: 1.55; }
        .modal-actions { display: flex; gap: 10px; }
        .btn-modal-cancel {
            flex: 1; padding: 11px; border-radius: 10px;
            border: 1px solid var(--border); background: var(--bg-card);
            color: var(--muted); font-family: 'DM Sans', sans-serif;
            font-size: 13.5px; font-weight: 500; cursor: pointer;
            transition: border-color 0.2s, color 0.2s;
        }
        .btn-modal-cancel:hover { border-color: rgba(255,255,255,0.2); color: var(--white); }
        .btn-modal-confirm {
            flex: 1; padding: 11px; border-radius: 10px;
            border: none; background: var(--lavender);
            color: var(--white); font-family: 'DM Sans', sans-serif;
            font-size: 13.5px; font-weight: 600; cursor: pointer;
            transition: background 0.2s;
        }
        .btn-modal-confirm:hover { background: #9fa3d5; }

        /* Forgot pw field */
        .modal-field {
            margin-bottom: 20px;
        }
        .modal-field label {
            display: block;
            font-size: 11.5px;
            font-weight: 600;
            letter-spacing: 0.06em;
            text-transform: uppercase;
            color: var(--muted);
            margin-bottom: 8px;
        }
        .modal-field input {
            width: 100%;
            background: rgba(255,255,255,0.04);
            border: 1px solid var(--border);
            border-radius: 10px;
            padding: 11px 14px;
            font-family: 'DM Sans', sans-serif;
            font-size: 14px;
            color: var(--white);
            outline: none;
            transition: border-color 0.2s;
        }
        .modal-field input:focus { border-color: var(--lavender); }
        .modal-field input::placeholder { color: rgba(255,255,255,0.2); }

        /* ── Responsive ── */
        @media (max-width: 900px) {
            .page { grid-template-columns: 1fr; }
            .left {
                padding: 48px 28px 40px;
                align-items: center;
                text-align: center;
            }
            .eyebrow { justify-content: center; }
            .tagline { max-width: 100%; }
            .left-footer { left: 50%; transform: translateX(-50%); white-space: nowrap; }
            .right {
                border-left: none;
                border-top: 1px solid var(--border);
                padding: 48px 24px 60px;
            }
            .back-link { top: 20px; left: 20px; }
        }

        @media (prefers-reduced-motion: reduce) {
            .ecg-svg { animation: none; }
            .fade-up  { animation: none; opacity: 1; transform: none; }
        }
    </style>
</head>
<body>

<!-- ── Back Confirm Modal ── -->
<div class="modal-overlay" id="backModal">
    <div class="modal-box">
        <div class="modal-title">Leave this page?</div>
        <div class="modal-desc">You'll be taken back to the VaxTrack main portal. Any unsaved input will be lost.</div>
        <div class="modal-actions">
            <button class="btn-modal-cancel" onclick="closeModal('backModal')">Stay here</button>
            <button class="btn-modal-confirm" onclick="window.location.href='../index.php'">Yes, go back</button>
        </div>
    </div>
</div>

<!-- ── Forgot Password Modal ── -->
<div class="modal-overlay" id="forgotModal">
    <div class="modal-box">
        <div class="modal-title">Reset Password</div>
        <div class="modal-desc">Enter your admin email address and we'll send you reset instructions.</div>
        <div class="modal-field">
            <label>Email Address</label>
            <input type="email" id="resetEmail" placeholder="admin@vaxtrack.com">
        </div>
        <div class="modal-actions">
            <button class="btn-modal-cancel" onclick="closeModal('forgotModal')">Cancel</button>
            <button class="btn-modal-confirm" onclick="sendResetLink()">Send Reset Link</button>
        </div>
    </div>
</div>

<div class="page">

    <!-- ── LEFT ── -->
    <div class="left">
        <div class="eyebrow fade-up"><span></span> Admin Access</div>

        <h1 class="brand fade-up">Vax<em>Track</em></h1>

        <p class="tagline fade-up">
            Secure administrator portal for managing patients, vaccines, schedules, and system-wide reports.
        </p>

        <!-- ECG line (lavender tint for admin) -->
        <div class="ecg-wrap fade-up">
            <svg class="ecg-svg" viewBox="0 0 960 60" xmlns="http://www.w3.org/2000/svg" preserveAspectRatio="none">
                <path class="ecg-line" d="
                    M0,30
                    L55,30
                    C60,30 62,30 64,28 C66,26 67,24 68,22 C69,20 70,22 71,24 C72,26 73,28 75,30
                    L105,30
                    C108,30 109,30 110,27 C111,24 111,20 112,10 C112,4  113,2  114,30
                    C115,58 115,56 116,50 C117,44 118,38 120,34 C121,31 122,30 125,30
                    C128,30 130,30 133,32 C136,34 137,36 139,38 C141,40 142,39 143,37
                    C144,35 145,32 147,30
                    L240,30
                    C243,30 245,30 247,28 C249,26 250,24 251,22 C252,20 253,22 254,24 C255,26 256,28 258,30
                    L288,30
                    C291,30 292,30 293,27 C294,24 294,20 295,10 C295,4  296,2  297,30
                    C298,58 298,56 299,50 C300,44 301,38 303,34 C304,31 305,30 308,30
                    C311,30 313,30 316,32 C319,34 320,36 322,38 C324,40 325,39 326,37
                    C327,35 328,32 330,30
                    L420,30
                    C423,30 425,30 427,28 C429,26 430,24 431,22 C432,20 433,22 434,24 C435,26 436,28 438,30
                    L468,30
                    C471,30 472,30 473,27 C474,24 474,20 475,10 C475,4  476,2  477,30
                    C478,58 478,56 479,50 C480,44 480,38 481,34
                    M480,30
                    L535,30
                    C540,30 542,30 544,28 C546,26 547,24 548,22 C549,20 550,22 551,24 C552,26 553,28 555,30
                    L585,30
                    C588,30 589,30 590,27 C591,24 591,20 592,10 C592,4  593,2  594,30
                    C595,58 595,56 596,50 C597,44 598,38 600,34 C601,31 602,30 605,30
                    C608,30 610,30 613,32 C616,34 617,36 619,38 C621,40 622,39 623,37
                    C624,35 625,32 627,30
                    L720,30
                    C723,30 725,30 727,28 C729,26 730,24 731,22 C732,20 733,22 734,24 C735,26 736,28 738,30
                    L768,30
                    C771,30 772,30 773,27 C774,24 774,20 775,10 C775,4  776,2  777,30
                    C778,58 778,56 779,50 C780,44 781,38 783,34 C784,31 785,30 788,30
                    C791,30 793,30 796,32 C799,34 800,36 802,38 C804,40 805,39 806,37
                    C807,35 808,32 810,30
                    L900,30
                    C903,30 905,30 907,28 C909,26 910,24 911,22 C912,20 913,22 914,24 C915,26 916,28 918,30
                    L948,30
                    C951,30 952,30 953,27 C954,24 954,20 955,10 C955,4  956,2  957,30
                    C958,58 958,56 959,50 C960,44 960,38 961,34
                "/>
            </svg>
        </div>

        <!-- Feature cards -->
        <div class="info-cards">
            <div class="info-card fade-up">
                <div class="info-card-icon"><i class="bi bi-people-fill"></i></div>
                <div><strong>Patient Records</strong> Full CRUD management of patient vaccination data</div>
            </div>
            <div class="info-card fade-up">
                <div class="info-card-icon"><i class="bi bi-bar-chart-fill"></i></div>
                <div><strong>Coverage Analytics</strong> Real-time reports and immunization coverage stats</div>
            </div>
            <div class="info-card fade-up">
                <div class="info-card-icon"><i class="bi bi-bell-fill"></i></div>
                <div><strong>Reminders & Alerts</strong> Automated SMS/email notifications for due doses</div>
            </div>
        </div>

        <div class="left-footer">
            <i class="bi bi-heart-fill"></i> VaxTrack — Ensuring Community Health Through Technology
        </div>
    </div>

    <!-- ── RIGHT ── -->
    <div class="right">

        <a href="#" class="back-link" onclick="openModal('backModal'); return false;">
            <i class="bi bi-arrow-left"></i> Back to Main
        </a>

        <div class="form-card">

            <div class="form-head fade-up">
                <div class="form-eyebrow">Administrator</div>
                <div class="form-title">Sign in to<br>your account</div>
                <div class="form-subtitle">Restricted to authorized admin users only</div>
            </div>

            <!-- Demo hint -->
            <div class="demo-hint fade-up">
                <i class="bi bi-info-circle-fill"></i>
                <div>Demo — Username: <strong>admin</strong> &nbsp;·&nbsp; Password: <strong>admin123</strong></div>
            </div>

            <?php if ($error): ?>
            <div class="alert-box error fade-up">
                <i class="bi bi-exclamation-triangle-fill"></i>
                <?php echo htmlspecialchars($error); ?>
            </div>
            <?php endif; ?>

            <?php if ($success): ?>
            <div class="alert-box success fade-up">
                <i class="bi bi-check-circle-fill"></i>
                <?php echo htmlspecialchars($success); ?>
            </div>
            <?php endif; ?>

            <form method="POST" action="" id="loginForm">
                <input type="hidden" name="csrf_token" value="<?php echo $csrf_token; ?>">

                <div class="field fade-up">
                    <label class="field-label" for="username">Username</label>
                    <div class="field-inner">
                        <i class="bi bi-person-fill field-icon"></i>
                        <input
                            class="field-input"
                            type="text"
                            id="username"
                            name="username"
                            placeholder="Enter your username"
                            required
                            autocomplete="username"
                            value="<?php echo isset($_POST['username']) ? htmlspecialchars($_POST['username']) : ''; ?>"
                        >
                    </div>
                </div>

                <div class="field fade-up">
                    <label class="field-label" for="password">Password</label>
                    <div class="field-inner">
                        <i class="bi bi-lock-fill field-icon"></i>
                        <input
                            class="field-input"
                            type="password"
                            id="password"
                            name="password"
                            placeholder="Enter your password"
                            required
                            autocomplete="current-password"
                            style="padding-right: 48px;"
                        >
                        <button type="button" class="toggle-pw" onclick="togglePassword()" aria-label="Toggle password">
                            <i class="bi bi-eye-slash" id="toggleIcon"></i>
                        </button>
                    </div>
                </div>

                <div class="remember-row fade-up">
                    <label class="check-label">
                        <input type="checkbox" id="rememberMe" name="remember_me">
                        Remember me
                    </label>
                    <a href="#" class="forgot-link" onclick="openModal('forgotModal'); return false;">Forgot password?</a>
                </div>

                <button type="submit" class="btn-submit fade-up" id="submitBtn">
                    <div class="spinner" id="spinner"></div>
                    <i class="bi bi-box-arrow-in-right" id="submitIcon"></i>
                    <span id="submitText">Sign In to Dashboard</span>
                </button>

            </form>

            <div class="divider fade-up">or</div>

            <a href="../patient/portal.php" class="portal-switch fade-up">
                <div class="portal-switch-icon"><i class="bi bi-person-badge-fill"></i></div>
                <div class="portal-switch-text">
                    <strong>Patient Portal</strong>
                    Switch to patient access
                </div>
                <i class="bi bi-arrow-right arrow"></i>
            </a>

            <div class="security-row fade-up">
                <div class="sec-badge"><i class="bi bi-shield-check"></i> Secure Login</div>
                <div class="sec-badge"><i class="bi bi-lock"></i> SSL Encrypted</div>
                <div class="sec-badge"><i class="bi bi-clock"></i> <?php echo defined('SESSION_TIMEOUT') ? SESSION_TIMEOUT/60 : '30'; ?> min session</div>
            </div>

        </div>
    </div>

</div>

<script>
    // Focus username on load
    document.getElementById('username')?.focus();

    // Password toggle
    function togglePassword() {
        const pw = document.getElementById('password');
        const icon = document.getElementById('toggleIcon');
        if (pw.type === 'password') {
            pw.type = 'text';
            icon.classList.replace('bi-eye-slash', 'bi-eye');
        } else {
            pw.type = 'password';
            icon.classList.replace('bi-eye', 'bi-eye-slash');
        }
    }

    // Modals
    function openModal(id) {
        document.getElementById(id).classList.add('open');
    }
    function closeModal(id) {
        document.getElementById(id).classList.remove('open');
    }
    // Close on overlay click
    document.querySelectorAll('.modal-overlay').forEach(el => {
        el.addEventListener('click', function(e) {
            if (e.target === this) closeModal(this.id);
        });
    });

    // Forgot password send
    function sendResetLink() {
        const email = document.getElementById('resetEmail').value.trim();
        if (!email) { document.getElementById('resetEmail').focus(); return; }
        closeModal('forgotModal');
        // Demo only — wire to your backend
        alert('Password reset link sent to ' + email + ' (demo)');
    }

    // Submit loading state
    let submitted = false;
    document.getElementById('loginForm')?.addEventListener('submit', function(e) {
        if (submitted) { e.preventDefault(); return; }
        submitted = true;
        const btn = document.getElementById('submitBtn');
        document.getElementById('spinner').style.display = 'block';
        document.getElementById('submitIcon').style.display = 'none';
        document.getElementById('submitText').textContent = 'Signing in…';
        btn.disabled = true;
    });
</script>

</body>
</html>