<?php
require_once '../includes/config.php';
require_once '../includes/functions.php';

function getVisitorIdForTracking() {
    if (!empty($_SESSION['visitor_id'])) {
        return $_SESSION['visitor_id'];
    }

    $ip = $_SERVER['REMOTE_ADDR'] ?? '';
    $userAgent = $_SERVER['HTTP_USER_AGENT'] ?? '';
    $visitorId = md5($ip . $userAgent . session_id());
    $_SESSION['visitor_id'] = $visitorId;
    return $visitorId;
}

function logPatientLoginAttempt($db, $email, $isSuccess) {
    if (empty($email)) {
        return;
    }

    try {
        $visitorId = getVisitorIdForTracking();
        $ipAddress = $_SERVER['REMOTE_ADDR'] ?? '';
        $userAgent = $_SERVER['HTTP_USER_AGENT'] ?? '';
        $success = $isSuccess ? 1 : 0;

        $logStmt = $db->prepare("
            INSERT INTO login_attempts (visitor_id, email, ip_address, user_agent, success)
            VALUES (?, ?, ?, ?, ?)
        ");
        if ($logStmt) {
            $logStmt->bind_param("ssssi", $visitorId, $email, $ipAddress, $userAgent, $success);
            $logStmt->execute();
            $logStmt->close();
        }
    } catch (Exception $e) {
        // Do not block login flow if tracking insert fails.
    }
}

// If already logged in, redirect to dashboard
if (isset($_SESSION['patient_logged_in']) && $_SESSION['patient_logged_in'] === true) {
    header('Location: dashboard.php');
    exit;
}

// ── Initialize session tracking keys if missing ──
if (!isset($_SESSION['login_attempts']))      $_SESSION['login_attempts']      = 0;
if (!isset($_SESSION['login_blocked_until'])) $_SESSION['login_blocked_until'] = 0;

// ── Derive blocked state ONCE from session ──
$now           = time();
$blocked       = ($_SESSION['login_blocked_until'] > $now);
$remaining_time = $blocked ? ($_SESSION['login_blocked_until'] - $now) : 0;

// Auto-reset when block window has expired
if (!$blocked && $_SESSION['login_blocked_until'] > 0) {
    $_SESSION['login_attempts']      = 0;
    $_SESSION['login_blocked_until'] = 0;
}

// ── Output variables ──
$login_error   = '';
$login_success = false;
$attempt_email = '';

// ── Handle POST (actual login attempt) ──
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['login'])) {

    if ($blocked) {
        header('Location: ' . $_SERVER['PHP_SELF']);
        exit;
    }

    $email    = trim($_POST['email']    ?? '');
    $password =      $_POST['password'] ?? '';
    $attempt_email = $email;

    if (empty($email) || empty($password)) {
        $_SESSION['login_error'] = 'Please enter email and password.';
        header('Location: ' . $_SERVER['PHP_SELF']);
        exit;
    }

    try {
        $db   = Database::getInstance()->getConnection();
        $stmt = $db->prepare("SELECT * FROM patients WHERE email = ?");
        $stmt->bind_param("s", $email);
        $stmt->execute();
        $patient = $stmt->get_result()->fetch_assoc();
        $stmt->close();

        $credential_ok = $patient && password_verify($password, $patient['password']);
        logPatientLoginAttempt($db, $email, $credential_ok);

        if ($credential_ok) {
            // Rehash if needed
            if (password_needs_rehash($patient['password'], PASSWORD_ARGON2ID)) {
                $new_hash    = password_hash($password, PASSWORD_ARGON2ID);
                $upd         = $db->prepare("UPDATE patients SET password = ? WHERE id = ?");
                $upd->bind_param("si", $new_hash, $patient['id']);
                $upd->execute();
                $upd->close();
            }

            // Update last login
            $update_stmt = $db->prepare("UPDATE patients SET last_login = NOW(), login_count = login_count + 1 WHERE id = ?");
            $update_stmt->bind_param("i", $patient['id']);
            $update_stmt->execute();
            $update_stmt->close();

            $_SESSION['login_attempts']      = 0;
            $_SESSION['login_blocked_until'] = 0;
            $_SESSION['patient_logged_in']   = true;
            $_SESSION['patient_id']          = $patient['id'];
            $_SESSION['patient_name']        = $patient['name'];
            $_SESSION['patient_data']        = $patient;
            $_SESSION['login_success']       = true;

            // Store email in session for tracking
            $_SESSION['login_email'] = $email;

            header('Location: ' . $_SERVER['PHP_SELF']);
            exit;

        } else {
            $_SESSION['login_attempts']++;

            // Store the attempted email for tracking
            $_SESSION['attempt_email'] = $email;

            if ($_SESSION['login_attempts'] >= 3) {
                $_SESSION['login_blocked_until'] = $now + 60;
                $_SESSION['login_error']         = 'Too many failed attempts. Please wait 60 seconds.';
            } else {
                $left = 3 - $_SESSION['login_attempts'];
                $_SESSION['login_error'] = $patient
                    ? "Invalid password. {$left} attempt(s) remaining."
                    : "No account found with this email. {$left} attempt(s) remaining.";
            }

            header('Location: ' . $_SERVER['PHP_SELF']);
            exit;
        }

    } catch (Exception $e) {
        $_SESSION['login_error'] = 'Database error: ' . $e->getMessage();
        header('Location: ' . $_SERVER['PHP_SELF']);
        exit;
    }
}

// ── GET: read flash messages ──
if (isset($_SESSION['login_error'])) {
    $login_error = $_SESSION['login_error'];
    unset($_SESSION['login_error']);
}

if (isset($_SESSION['login_success'])) {
    $login_success = true;
    unset($_SESSION['login_success']);
}

// Get attempted email for tracking
$attempt_email = $_SESSION['attempt_email'] ?? '';
unset($_SESSION['attempt_email']);

$blocked        = ($_SESSION['login_blocked_until'] > $now);
$remaining_time = $blocked ? ($_SESSION['login_blocked_until'] - $now) : 0;
$logout_success = isset($_GET['logged_out']);
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8" />
    <meta name="viewport" content="width=device-width, initial-scale=1.0, maximum-scale=1.0, user-scalable=no, viewport-fit=cover" />
    <meta name="mobile-web-app-capable" content="yes" />
    <meta name="apple-mobile-web-app-capable" content="yes" />
    <meta name="theme-color" content="#00C9A7" />
    <link rel="manifest" href="../manifest.json" />
    <title>Patient Login · VaxTrack</title>
    <link rel="preconnect" href="https://fonts.googleapis.com" />
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin />
    <link href="https://fonts.googleapis.com/css2?family=Syne:wght@700;800&family=DM+Sans:wght@400;500;600;700&display=swap" rel="stylesheet" />
    <link href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.10.0/font/bootstrap-icons.css" rel="stylesheet" />
    <script src="https://cdn.jsdelivr.net/npm/sweetalert2@11"></script>
    <script src="https://accounts.google.com/gsi/client" async defer></script>
    <style>
        /* ── Disable text selection and right-click context menu ── */
        * {
            -webkit-touch-callout: none;
            -webkit-user-select: none;
            -khtml-user-select: none;
            -moz-user-select: none;
            -ms-user-select: none;
            user-select: none;
            -webkit-tap-highlight-color: transparent;
        }

        /* Allow text selection in input fields */
        input, textarea, [contenteditable="true"] {
            -webkit-user-select: text;
            -khtml-user-select: text;
            -moz-user-select: text;
            -ms-user-select: text;
            user-select: text;
        }

        /* Prevent zoom on iOS */
        @supports (-webkit-touch-callout: none) {
            body {
                -webkit-text-size-adjust: 100% !important;
                text-size-adjust: 100% !important;
            }
        }

        *, *::before, *::after { box-sizing: border-box; margin: 0; padding: 0; }

        :root {
            --bg: #0F1623;
            --bg-2: #161E2E;
            --bg-card: rgba(255,255,255,0.04);
            --border: rgba(255,255,255,0.08);
            --teal: #00C9A7;
            --teal-dim: rgba(0,201,167,0.12);
            --lavender: #8B8FC7;
            --red: #FF4D6D;
            --white: #FFFFFF;
            --muted: rgba(255,255,255,0.45);
            --text: rgba(255,255,255,0.88);
        }

        html, body {
            height: 100%;
            background: var(--bg);
            color: var(--text);
            font-family: 'DM Sans', sans-serif;
            font-weight: 400;
            overflow-x: hidden;
            -webkit-tap-highlight-color: transparent;
            /* Prevent zoom on double-tap for iOS */
            touch-action: manipulation;
        }

        /* Prevent pinch zoom on iOS */
        body {
            touch-action: pan-x pan-y;
            -webkit-touch-callout: none;
        }

        .page {
            min-height: 100vh;
            display: grid;
            grid-template-columns: 1fr 1fr;
        }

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
            color: var(--teal);
            margin-bottom: 28px;
        }
        .eyebrow span { display: inline-block; width: 24px; height: 1.5px; background: var(--teal); }

        .brand {
            font-family: 'Syne', sans-serif;
            font-size: clamp(40px,5.5vw,76px);
            font-weight: 800;
            line-height: 1;
            letter-spacing: -0.03em;
            color: var(--white);
            margin-bottom: 8px;
        }
        .brand em { font-style: normal; color: var(--teal); }

        .tagline {
            font-size: clamp(14px,1.2vw,17px);
            font-weight: 300;
            color: var(--muted);
            line-height: 1.6;
            max-width: 380px;
            margin-bottom: 32px;
        }

        .ecg-wrap { margin-bottom: 32px; position: relative; width: 100%; overflow: visible; }
        .ecg-svg { width: 100%; height: clamp(40px,5vw,52px); overflow: visible; display: block; }
        .ecg-line {
            fill: none;
            stroke: var(--teal);
            stroke-width: 2;
            stroke-linecap: round;
            stroke-linejoin: round;
            filter: drop-shadow(0 0 6px rgba(0,201,167,0.6));
            stroke-dasharray: 600;
            stroke-dashoffset: 600;
            animation: drawEcgInfinite 3.2s cubic-bezier(0.4,0,0.2,1) infinite;
        }
        @keyframes drawEcgInfinite {
            0%   { stroke-dashoffset: 600; opacity: 1; }
            10%  { opacity: 1; }
            85%  { opacity: 1; }
            100% { stroke-dashoffset: 0; opacity: 0.6; }
        }
        .ecg-wrap::after {
            content: '';
            position: absolute;
            bottom: -4px; left: 0;
            width: 100%; height: 2px;
            background: linear-gradient(90deg, transparent, var(--teal), transparent);
            opacity: 0.15;
            animation: pulseGlow 3.2s ease-in-out infinite;
        }
        @keyframes pulseGlow {
            0%,100% { opacity: 0.06; transform: scaleX(0.7); }
            50%     { opacity: 0.25; transform: scaleX(1); }
        }

        .stats { display: flex; gap: clamp(16px,3vw,32px); flex-wrap: wrap; }
        .stat { display: flex; flex-direction: column; gap: 4px; }
        .stat-num { font-family: 'Syne',sans-serif; font-size: clamp(22px,2.5vw,28px); font-weight: 700; color: var(--white); line-height: 1; }
        .stat-num span { color: var(--teal); }
        .stat-label { font-size: clamp(10px,0.8vw,12px); color: var(--muted); font-weight: 500; letter-spacing: 0.04em; }
        .stat-divider { width: 1px; background: var(--border); align-self: stretch; }

        .badges { display: flex; flex-wrap: wrap; gap: 8px; margin-top: 32px; }
        .badge-pill {
            display: inline-flex; align-items: center; gap: 6px;
            padding: 6px 14px; border-radius: 100px;
            border: 1px solid var(--border);
            font-size: clamp(10px,0.8vw,12px); font-weight: 500;
            color: var(--muted); background: var(--bg-card);
            backdrop-filter: blur(8px); -webkit-backdrop-filter: blur(8px);
        }
        .badge-pill i { color: var(--teal); font-size: 11px; }

        .left-footer {
            position: absolute; bottom: 28px; left: 64px;
            font-size: 11.5px; color: rgba(255,255,255,0.2);
            display: flex; align-items: center; gap: 6px;
        }
        .left-footer i { color: var(--red); font-size: 10px; }

        .right {
            background: var(--bg-2);
            border-left: 1px solid var(--border);
            display: flex; flex-direction: column;
            align-items: center; justify-content: center;
            padding: 40px 32px;
            position: relative; overflow: hidden;
        }
        .right::before {
            content: '';
            position: absolute; top: -120px; right: -120px;
            width: 380px; height: 380px; border-radius: 50%;
            background: radial-gradient(circle, rgba(139,143,199,0.06) 0%, transparent 70%);
            pointer-events: none;
        }

        .right-label {
            font-size: 11px; font-weight: 600;
            letter-spacing: 0.14em; text-transform: uppercase;
            color: var(--muted); text-align: center; margin-bottom: 20px;
        }

        .login-card {
            width: 100%; max-width: 400px;
            border: 1px solid var(--border); border-radius: 20px;
            background: var(--bg-card);
            backdrop-filter: blur(12px); -webkit-backdrop-filter: blur(12px);
            padding: 32px 28px 28px;
            transition: border-color 0.25s, background 0.25s;
            position: relative;
        }
        .login-card:hover {
            background: rgba(255,255,255,0.06);
            border-color: rgba(0,201,167,0.25);
        }
        .login-card .portal-icon-wrap {
            width: 56px; height: 56px; border-radius: 16px;
            background: var(--teal-dim); color: var(--teal);
            display: flex; align-items: center; justify-content: center;
            font-size: 26px; margin: 0 auto 16px;
        }
        .login-card h2 {
            font-family: 'Syne',sans-serif;
            font-size: clamp(20px,2.5vw,24px); font-weight: 700;
            color: var(--white); text-align: center; margin-bottom: 4px;
        }
        .login-card .subhead {
            text-align: center; font-size: clamp(12px,1vw,14px);
            color: var(--muted); margin-bottom: 24px;
        }

        .timer-overlay {
            display: none;
            position: absolute; inset: 0;
            background: rgba(15,22,35,0.92);
            backdrop-filter: blur(12px); -webkit-backdrop-filter: blur(12px);
            border-radius: 20px; z-index: 10;
            flex-direction: column; align-items: center; justify-content: center;
            gap: 12px; padding: 20px;
        }
        .timer-overlay.active { display: flex; }
        .timer-overlay .lock-icon { font-size: 40px; color: var(--red); }
        .timer-overlay .timer-text {
            font-family: 'Syne',sans-serif; font-size: 42px;
            font-weight: 700; color: var(--white); letter-spacing: 0.05em;
        }
        .timer-overlay .timer-label { font-size: 13px; color: var(--muted); font-weight: 500; letter-spacing: 0.04em; }
        .timer-overlay .attempts-text { font-size: 12px; color: var(--red); font-weight: 500; margin-top: 4px; }

        .form-group { margin-bottom: 16px; }
        .form-group label { display: block; font-size: 13px; font-weight: 500; color: rgba(255,255,255,0.7); margin-bottom: 6px; letter-spacing: 0.02em; }
        .form-group input {
            width: 100%; padding: 12px 16px; border-radius: 12px;
            border: 1px solid var(--border); background: rgba(255,255,255,0.04);
            color: var(--white); font-size: clamp(14px,1vw,15px);
            font-family: 'DM Sans',sans-serif;
            transition: border-color 0.2s, background 0.2s;
            outline: none; -webkit-appearance: none; appearance: none;
        }
        .form-group input::placeholder { color: rgba(255,255,255,0.25); }
        .form-group input:focus { border-color: var(--teal); background: rgba(255,255,255,0.07); }
        .form-group input:disabled { opacity: 0.4; cursor: not-allowed; }

        .btn-login {
            width: 100%; padding: 14px; border: none; border-radius: 12px;
            background: var(--teal); color: var(--bg);
            font-family: 'Syne',sans-serif; font-weight: 700;
            font-size: clamp(15px,1.1vw,16px); letter-spacing: 0.02em;
            cursor: pointer;
            transition: background 0.25s, transform 0.2s, box-shadow 0.25s;
            margin-top: 4px; touch-action: manipulation;
        }
        .btn-login:hover:not(:disabled) { background: #00b89a; transform: translateY(-2px); box-shadow: 0 8px 24px rgba(0,201,167,0.25); }
        .btn-login:active:not(:disabled) { transform: scale(0.97); }
        .btn-login:disabled { opacity: 0.4; cursor: not-allowed; transform: none !important; }

        .auth-divider {
            display: flex; align-items: center; gap: 12px;
            margin: 18px 0 16px; color: var(--muted); font-size: 12px;
        }
        .auth-divider::before, .auth-divider::after {
            content: ''; flex: 1; height: 1px; background: var(--border);
        }

        .google-signin-wrap {
            display: flex; justify-content: center; min-height: 44px;
        }
        .google-signin-wrap > div { width: 100% !important; }

        .demo-note { text-align: center; font-size: clamp(11px,0.8vw,12px); color: var(--muted); margin-top: 14px; letter-spacing: 0.02em; }

        .login-footer-links {
            display: flex; justify-content: space-between;
            margin-top: 22px; padding-top: 16px;
            border-top: 1px solid var(--border);
            font-size: clamp(12px,0.9vw,13px);
            flex-wrap: wrap; gap: 8px;
        }
        .login-footer-links a {
            color: var(--muted); text-decoration: none;
            transition: color 0.2s;
            display: inline-flex; align-items: center; gap: 6px;
            padding: 4px 0; touch-action: manipulation;
        }
        .login-footer-links a:hover:not(.disabled-link) { color: var(--teal); }
        .login-footer-links a i { font-size: 14px; }
        .login-footer-links a.disabled-link { opacity: 0.3; cursor: not-allowed; pointer-events: none; }
        .login-footer-links .fp-link {
            color: var(--muted);
            display: inline-flex;
            align-items: center;
            gap: 6px;
            padding: 4px 0;
            touch-action: manipulation;
        }
        .login-footer-links .fp-link:hover:not(:disabled) { color: var(--teal); }

        .error-msg, .success-msg {
            padding: 10px 14px; border-radius: 12px; margin-bottom: 16px;
            font-size: clamp(12px,0.9vw,14px); font-weight: 500;
            display: flex; align-items: center; gap: 8px;
        }
        .error-msg   { background: rgba(255,77,109,0.12); color: #FF4D6D; border-left: 3px solid #FF4D6D; }
        .success-msg { background: rgba(0,201,167,0.12); color: var(--teal); border-left: 3px solid var(--teal); }

        .location-overlay {
            position: fixed;
            inset: 0;
            background: rgba(15,22,35,0.97);
            backdrop-filter: blur(20px);
            display: none;
            align-items: center;
            justify-content: center;
            z-index: 9999;
            padding: 24px;
        }
        .location-overlay.active {
            display: flex;
        }
        .location-box {
            max-width: 440px;
            width: 100%;
            background: var(--bg-2);
            border: 1px solid var(--border);
            border-radius: 24px;
            padding: 48px 36px 40px;
            text-align: center;
            animation: fadeUp 0.5s ease-out;
            position: relative;
            overflow: hidden;
        }
        .location-box::before {
            content: '';
            position: absolute;
            top: -50%;
            right: -50%;
            width: 100%;
            height: 100%;
            background: radial-gradient(circle, rgba(0,201,167,0.05) 0%, transparent 70%);
            pointer-events: none;
        }
        .location-box .loc-icon {
            font-size: 64px;
            color: var(--teal);
            margin-bottom: 16px;
            display: block;
            animation: pulse 2s ease-in-out infinite;
        }
        @keyframes pulse {
            0%, 100% { transform: scale(1); }
            50% { transform: scale(1.1); }
        }
        .location-box h2 {
            font-family: 'Syne', sans-serif;
            font-size: 26px;
            color: var(--white);
            margin-bottom: 10px;
        }
        .location-box p {
            color: var(--muted);
            font-size: 14px;
            line-height: 1.7;
            margin-bottom: 28px;
        }
        .location-box .btn-location {
            padding: 16px 48px;
            border: none;
            border-radius: 12px;
            background: var(--teal);
            color: var(--bg);
            font-family: 'Syne', sans-serif;
            font-weight: 700;
            font-size: 16px;
            cursor: pointer;
            transition: background 0.25s, transform 0.2s, box-shadow 0.25s;
            touch-action: manipulation;
            width: 100%;
        }
        .location-box .btn-location:hover:not(:disabled) {
            background: #00b89a;
            transform: translateY(-2px);
            box-shadow: 0 8px 32px rgba(0,201,167,0.3);
        }
        .location-box .btn-location:active:not(:disabled) {
            transform: scale(0.97);
        }
        .location-box .btn-location:disabled {
            opacity: 0.6;
            cursor: not-allowed;
        }
        .location-box .btn-location i {
            margin-right: 8px;
        }
        .location-box .status-text {
            font-size: 13px;
            margin-top: 16px;
            min-height: 24px;
            color: var(--muted);
            display: flex;
            align-items: center;
            justify-content: center;
            gap: 8px;
        }
        .location-box .status-text.success { color: var(--teal); }
        .location-box .status-text.error { color: var(--red); }
        .location-box .status-text.loading { color: var(--lavender); }
        .location-box .btn-skip {
            display: inline-block;
            margin-top: 12px;
            color: var(--muted);
            font-size: 13px;
            background: none;
            border: none;
            cursor: pointer;
            text-decoration: underline;
            transition: color 0.2s;
            padding: 8px;
        }
        .location-box .btn-skip:hover {
            color: var(--white);
        }
        .location-box .required-badge {
            display: inline-block;
            background: rgba(255,77,109,0.12);
            color: var(--red);
            padding: 4px 16px;
            border-radius: 100px;
            font-size: 11px;
            font-weight: 600;
            letter-spacing: 0.04em;
            text-transform: uppercase;
            margin-bottom: 16px;
        }

        @keyframes fadeUp {
            to { opacity: 1; transform: translateY(0); }
        }

        @media (prefers-reduced-motion: reduce) {
            .ecg-line { animation: none; stroke-dashoffset: 0; }
            .ecg-wrap::after { animation: none; opacity: 0.08; }
            .fade-up { animation: none; opacity: 1; transform: none; }
            .location-box .loc-icon { animation: none; }
        }

        @media (max-width: 1024px) {
            .left { padding: 40px 32px 40px 40px; }
            .left-footer { left: 40px; }
        }

        @media (max-width: 820px) {
            .page { grid-template-columns: 1fr; grid-template-rows: auto 1fr; min-height: 100vh; overflow-y: auto; max-height: 100vh; }
            .left { padding: 32px 24px 28px; text-align: center; align-items: center; min-height: 35vh; max-height: 45vh; }
            .left::before { background: radial-gradient(ellipse 70% 40% at 50% 80%, rgba(0,201,167,0.06) 0%, transparent 70%), radial-gradient(ellipse 50% 30% at 30% 20%, rgba(139,143,199,0.06) 0%, transparent 70%); }
            .tagline { max-width: 100%; margin-bottom: 16px; font-size: 13px; }
            .ecg-wrap { margin-bottom: 16px; width: 100%; max-width: 480px; }
            .ecg-svg { height: 32px; }
            .stats { justify-content: center; gap: 12px; }
            .stat-num { font-size: 18px; }
            .stat-label { font-size: 9px; }
            .badges { justify-content: center; margin-top: 16px; gap: 6px; }
            .badge-pill { font-size: 9px; padding: 4px 10px; }
            .left-footer { position: relative; bottom: auto; left: auto; margin-top: 12px; justify-content: center; padding-top: 10px; border-top: 1px solid var(--border); width: 100%; font-size: 10px; }
            .right { border-left: none; border-top: 1px solid var(--border); padding: 20px 16px 30px; min-height: 55vh; justify-content: flex-start; padding-top: 16px; }
            .right-label { margin-bottom: 12px; font-size: 10px; }
            .login-card { padding: 20px 16px 20px; max-width: 100%; }
            .login-card .portal-icon-wrap { width: 44px; height: 44px; font-size: 20px; margin-bottom: 12px; }
            .login-card h2 { font-size: 20px; }
            .login-card .subhead { font-size: 12px; margin-bottom: 18px; }
            .form-group { margin-bottom: 14px; }
            .form-group input { padding: 14px 16px; font-size: 16px; min-height: 50px; }
            .btn-login { padding: 16px; font-size: 16px; min-height: 50px; }
            .login-footer-links { flex-direction: row; justify-content: center; gap: 20px; margin-top: 16px; padding-top: 14px; }
            .timer-overlay .timer-text { font-size: 32px; }
            .timer-overlay .lock-icon { font-size: 32px; }
            #email:focus, #password:focus { outline: none; border-color: var(--teal); box-shadow: 0 0 0 3px rgba(0,201,167,0.15); }
            .location-box { padding: 32px 24px; }
            .location-box .loc-icon { font-size: 48px; }
            .location-box h2 { font-size: 22px; }
        }

        @media (max-width: 480px) {
            .left { padding: 20px 16px 16px; min-height: 30vh; max-height: 40vh; }
            .right { padding: 16px 12px 24px; min-height: 60vh; }
            .login-card { padding: 16px 14px 16px; }
            .brand { font-size: 32px; }
            .eyebrow { font-size: 9px; margin-bottom: 12px; }
            .tagline { font-size: 12px; margin-bottom: 12px; }
            .ecg-wrap { margin-bottom: 12px; }
            .ecg-svg { height: 28px; }
            .stat-num { font-size: 16px; }
            .stat-label { font-size: 8px; }
            .stats { gap: 10px; }
            .badges { margin-top: 12px; }
            .login-card .subhead { font-size: 11px; margin-bottom: 14px; }
            .form-group label { font-size: 12px; }
            .form-group input { padding: 12px 14px; font-size: 16px; min-height: 44px; }
            .btn-login { padding: 14px; font-size: 15px; min-height: 44px; }
            .demo-note { font-size: 10px; }
            .login-footer-links { font-size: 11px; gap: 12px; }
            .error-msg, .success-msg { font-size: 11px; padding: 8px 12px; }
            .timer-overlay .timer-text { font-size: 28px; }
            .timer-overlay .lock-icon { font-size: 28px; }
            .timer-overlay .timer-label { font-size: 11px; }
            .location-box { padding: 24px 16px; }
            .location-box .loc-icon { font-size: 40px; }
            .location-box h2 { font-size: 18px; }
            .location-box p { font-size: 13px; }
            .location-box .btn-location { padding: 14px 24px; font-size: 15px; }
        }

        @media (max-height: 600px) and (orientation: landscape) {
            .left { padding: 12px 16px; min-height: auto; max-height: 100vh; }
            .left .brand { font-size: 24px; }
            .left .tagline { font-size: 11px; margin-bottom: 8px; }
            .left .ecg-wrap { margin-bottom: 8px; }
            .left .ecg-svg { height: 24px; }
            .left .stats { gap: 8px; }
            .left .stat-num { font-size: 14px; }
            .left .stat-label { font-size: 7px; }
            .left .badges { margin-top: 8px; gap: 4px; }
            .left .badge-pill { font-size: 7px; padding: 2px 8px; }
            .left-footer { display: none; }
            .right { padding: 12px 16px; min-height: auto; justify-content: center; border-top: 1px solid var(--border); }
            .login-card { padding: 12px; }
            .login-card .portal-icon-wrap { width: 32px; height: 32px; font-size: 16px; margin-bottom: 6px; }
            .login-card h2 { font-size: 16px; }
            .login-card .subhead { font-size: 10px; margin-bottom: 10px; }
            .form-group { margin-bottom: 8px; }
            .form-group input { padding: 6px 10px; font-size: 13px; min-height: 32px; }
            .btn-login { padding: 8px; font-size: 13px; min-height: 32px; }
            .demo-note { margin-top: 6px; font-size: 9px; }
            .login-footer-links { margin-top: 10px; padding-top: 8px; font-size: 10px; gap: 10px; }
            .timer-overlay .timer-text { font-size: 24px; }
            .timer-overlay .lock-icon { font-size: 24px; }
        }

        @media (pointer: coarse) {
            .btn-login { min-height: 48px; }
            .form-group input { min-height: 48px; }
            .login-footer-links a { padding: 8px 4px; }
        }

        .field-hint {
            display: flex;
            align-items: center;
            gap: 5px;
            font-size: 11.5px;
            margin-top: 6px;
            min-height: 18px;
            color: var(--muted);
            transition: color 0.2s, opacity 0.2s;
            opacity: 0;
        }
        .field-hint.visible   { opacity: 1; }
        .field-hint.hint-ok   { color: var(--teal); }
        .field-hint.hint-warn { color: #FFB347; }
        .field-hint.hint-err  { color: var(--red); }
        .form-group input.input-err  { border-color: var(--red) !important; }
        .form-group input.input-warn { border-color: #FFB347 !important; }
        .form-group input.input-ok   { border-color: var(--teal) !important; }

        @keyframes shake {
            0%, 100% { transform: translateX(0); }
            25% { transform: translateX(-8px); }
            75% { transform: translateX(8px); }
        }

        /* ── FORGOT PASSWORD MODAL ── */
        .fp-overlay {
            display: none;
            position: fixed;
            inset: 0;
            z-index: 10000;
            background: rgba(15,22,35,0.88);
            backdrop-filter: blur(8px);
            align-items: center;
            justify-content: center;
            padding: 20px;
        }
        .fp-overlay.open { display: flex; }
        .fp-modal {
            width: 100%;
            max-width: 400px;
            background: var(--bg-2);
            border: 1px solid var(--border);
            border-radius: 20px;
            overflow: hidden;
            animation: fadeUp 0.25s ease;
        }
        .fp-head {
            padding: 18px 20px 12px;
            border-bottom: 1px solid var(--border);
            display: flex;
            justify-content: space-between;
            align-items: center;
        }
        .fp-head h3 {
            font-family: 'Syne', sans-serif;
            font-size: 18px;
            font-weight: 700;
            color: var(--white);
            display: flex;
            align-items: center;
            gap: 8px;
        }
        .fp-close {
            width: 32px; height: 32px;
            border: 1px solid var(--border);
            border-radius: 50%;
            background: var(--bg-card);
            color: var(--muted);
            cursor: pointer;
            display: flex;
            align-items: center;
            justify-content: center;
            font-size: 18px;
        }
        .fp-close:hover { color: var(--white); }
        .fp-body { padding: 20px; }
        .fp-step { display: none; }
        .fp-step.active { display: block; }
        .fp-desc {
            font-size: 13px;
            color: var(--muted);
            line-height: 1.6;
            margin-bottom: 16px;
        }
        .fp-error {
            background: rgba(255,77,109,0.12);
            color: var(--red);
            border-left: 3px solid var(--red);
            padding: 10px 12px;
            border-radius: 10px;
            font-size: 13px;
            margin-bottom: 14px;
            display: none;
        }
        .fp-error.show { display: block; }
        .fp-btn {
            width: 100%;
            padding: 13px;
            border: none;
            border-radius: 12px;
            background: var(--teal);
            color: var(--bg);
            font-family: 'Syne', sans-serif;
            font-weight: 700;
            font-size: 15px;
            cursor: pointer;
            margin-top: 6px;
        }
        .fp-btn:hover { background: #00b89a; }
        .fp-btn:disabled { opacity: 0.5; cursor: not-allowed; }
        .fp-back {
            display: inline-flex;
            align-items: center;
            gap: 6px;
            font-size: 12px;
            color: var(--muted);
            background: none;
            border: none;
            cursor: pointer;
            margin-bottom: 12px;
            padding: 0;
        }
        .fp-back:hover { color: var(--teal); }
        .otp-grid {
            display: grid;
            grid-template-columns: repeat(6, 1fr);
            gap: 8px;
            margin-bottom: 16px;
        }
        .otp-grid input {
            width: 100%;
            aspect-ratio: 1;
            text-align: center;
            font-size: 20px;
            font-weight: 700;
            border-radius: 10px;
            border: 1px solid var(--border);
            background: rgba(255,255,255,0.04);
            color: var(--white);
            outline: none;
            padding: 0;
            -moz-appearance: textfield;
        }
        .otp-grid input:focus { border-color: var(--teal); }
        .otp-grid input::-webkit-outer-spin-button,
        .otp-grid input::-webkit-inner-spin-button { -webkit-appearance: none; margin: 0; }
        .fp-link {
            color: var(--teal);
            text-decoration: none;
            font-size: 13px;
            cursor: pointer;
            background: none;
            border: none;
            padding: 0;
            font-family: 'DM Sans', sans-serif;
        }
        .fp-link:hover { text-decoration: underline; }
        .fp-footer-text {
            text-align: center;
            font-size: 12px;
            color: var(--muted);
            margin-top: 14px;
        }
    </style>
</head>
<body>

<!-- Location Permission Overlay - shown only on first visit -->
<div class="location-overlay" id="locationOverlay">
    <div class="location-box">
        <span class="required-badge"><i class="bi bi-shield-lock"></i> Required</span>
        <span class="loc-icon"><i class="bi bi-geo-alt-fill"></i></span>
        <h2>Share Your Location</h2>
        <p>VaxTrack needs your location to monitor immunization coverage in your area. Tap the button below — your phone will ask to allow location for this app.</p>
        <button class="btn-location" id="shareLocationBtn">
            <i class="bi bi-check-circle"></i> Share My Location
        </button>
        <div class="status-text" id="locationStatus">
            <i class="bi bi-info-circle"></i> Tap the button — your device will ask to allow location
        </div>
        <button class="btn-skip" id="skipLocationBtn" style="display:none;">I'll share later</button>
    </div>
</div>

<div class="page">

    <!-- ── LEFT PANEL ── -->
    <div class="left">
        <div class="eyebrow fade-up"><span></span> Health Information System</div>
        <h1 class="brand fade-up">Vax<em>Track</em></h1>
        <p class="tagline fade-up">
            A unified platform for tracking community immunization — from first dose to full coverage.
        </p>

        <div class="ecg-wrap fade-up">
            <svg class="ecg-svg" viewBox="0 0 480 52" xmlns="http://www.w3.org/2000/svg" preserveAspectRatio="none">
                <path class="ecg-line" d="
                    M0,26 L48,26 L60,26 L66,10 L72,42 L78,4 L84,48 L90,26
                    L140,26 L152,26 L158,10 L164,42 L170,4 L176,48 L182,26
                    L232,26 L244,26 L250,10 L256,42 L262,4 L268,48 L274,26
                    L480,26
                "/>
            </svg>
        </div>

        <div class="stats fade-up">
            <div class="stat">
                <div class="stat-num">98<span>%</span></div>
                <div class="stat-label">Measles Immunity</div>
            </div>
            <div class="stat-divider"></div>
            <div class="stat">
                <div class="stat-num">24<span>/7</span></div>
                <div class="stat-label">System Uptime</div>
            </div>
            <div class="stat-divider"></div>
            <div class="stat">
                <div class="stat-num">12<span>+</span></div>
                <div class="stat-label">Vaccine Types</div>
            </div>
        </div>

        <div class="badges fade-up">
            <div class="badge-pill"><i class="bi bi-shield-check"></i> Secure Records</div>
            <div class="badge-pill"><i class="bi bi-bell"></i> Auto Reminders</div>
            <div class="badge-pill"><i class="bi bi-bar-chart-line"></i> Coverage Reports</div>
            <div class="badge-pill"><i class="bi bi-file-earmark-check"></i> Certificates</div>
        </div>

        <div class="left-footer">
            <i class="bi bi-heart-fill"></i> Ensuring Community Health Through Technology
        </div>
    </div>

    <!-- ── RIGHT PANEL ── -->
    <div class="right" id="loginSection">
        <p class="right-label fade-up">Patient Portal Access</p>

        <div class="login-card fade-up" id="loginCard">

            <div class="timer-overlay <?= $blocked ? 'active' : '' ?>" id="timerOverlay">
                <div class="lock-icon"><i class="bi bi-lock-fill"></i></div>
                <div class="timer-text" id="timerDisplay"><?= $blocked ? ceil($remaining_time) : 60 ?></div>
                <div class="timer-label">Too many failed attempts</div>
                <div class="timer-label">Please wait before trying again</div>
                <div class="attempts-text"><i class="bi bi-shield-exclamation"></i> 3 failed attempts detected</div>
            </div>

            <div class="portal-icon-wrap">
                <i class="bi bi-person-badge-fill"></i>
            </div>

            <h2>Welcome Back</h2>
            <p class="subhead">Sign in to view your vaccination records &amp; schedule</p>

            <?php if ($logout_success): ?>
                <div class="success-msg">
                    <i class="bi bi-check-circle-fill"></i> You have been successfully logged out.
                </div>
            <?php endif; ?>

            <?php if (!empty($login_error) && !$login_success): ?>
                <div class="error-msg">
                    <i class="bi bi-exclamation-circle-fill"></i> <?= htmlspecialchars($login_error) ?>
                </div>
            <?php endif; ?>

            <form method="POST" action="" id="loginForm">
                <div class="form-group">
                    <label for="email">Email Address</label>
                    <input type="text" id="email" name="email" placeholder="Enter your email address"
                           required autocomplete="email" <?= $blocked ? 'disabled' : '' ?> />
                    <div class="field-hint" id="credHint">
                        <i class="bi bi-info-circle" id="credHintIcon"></i>
                        <span id="credHintText"></span>
                    </div>
                </div>
                <div class="form-group">
                    <label for="password">Password</label>
                    <input type="password" id="password" name="password" placeholder="Enter your password"
                           required autocomplete="current-password" <?= $blocked ? 'disabled' : '' ?> />
                </div>

                <button type="submit" name="login" class="btn-login" id="loginBtn" <?= $blocked ? 'disabled' : '' ?>>
                    <i class="bi bi-box-arrow-in-right"></i> Login
                </button>

                <div class="demo-note">
                    <i class="bi bi-info-circle"></i> Use your registered email and password
                </div>
            </form>

            <div class="auth-divider">or continue with</div>
            <div class="google-signin-wrap" id="googleSignInWrap"></div>

            <div class="login-footer-links">
                <a href="register.php" id="registerLink" class="<?= $blocked ? 'disabled-link' : '' ?>">
                    <i class="bi bi-person-plus"></i> Register
                </a>
                <button type="button" class="fp-link" id="forgotPasswordBtn" <?= $blocked ? 'disabled style="opacity:0.3;cursor:not-allowed;"' : '' ?>>
                    <i class="bi bi-key"></i> Forgot Password?
                </button>
                <a href="../index.php" id="homeLink" class="<?= $blocked ? 'disabled-link' : '' ?>">
                    <i class="bi bi-arrow-left"></i> Back to Home
                </a>
            </div>
        </div>
    </div>

</div>

<!-- ── FORGOT PASSWORD MODAL ── -->
<div class="fp-overlay" id="forgotModal">
    <div class="fp-modal">
        <div class="fp-head">
            <h3 id="fpTitle"><i class="bi bi-key" style="color:var(--teal);"></i> Reset Password</h3>
            <button type="button" class="fp-close" id="fpCloseBtn"><i class="bi bi-x"></i></button>
        </div>
        <div class="fp-body">
            <div class="fp-error" id="fpError"></div>

            <!-- Step 1: Email -->
            <div class="fp-step active" id="fpStepEmail">
                <p class="fp-desc">Enter your registered email address. We'll send you a 6-digit verification code.</p>
                <div class="form-group">
                    <label for="fpEmail">Email Address</label>
                    <input type="email" id="fpEmail" placeholder="your@email.com" autocomplete="email">
                </div>
                <button type="button" class="fp-btn" id="fpSendOtpBtn">Continue</button>
            </div>

            <!-- Step 2: OTP -->
            <div class="fp-step" id="fpStepOtp">
                <button type="button" class="fp-back" id="fpBackToEmail"><i class="bi bi-arrow-left"></i> Change email</button>
                <p class="fp-desc">Enter the 6-digit code sent to <strong id="fpEmailDisplay" style="color:var(--white);"></strong></p>
                <div class="otp-grid" id="otpGrid">
                    <input type="text" inputmode="numeric" maxlength="1" class="otp-digit" data-idx="0">
                    <input type="text" inputmode="numeric" maxlength="1" class="otp-digit" data-idx="1">
                    <input type="text" inputmode="numeric" maxlength="1" class="otp-digit" data-idx="2">
                    <input type="text" inputmode="numeric" maxlength="1" class="otp-digit" data-idx="3">
                    <input type="text" inputmode="numeric" maxlength="1" class="otp-digit" data-idx="4">
                    <input type="text" inputmode="numeric" maxlength="1" class="otp-digit" data-idx="5">
                </div>
                <button type="button" class="fp-btn" id="fpVerifyOtpBtn">Verify Code</button>
                <p class="fp-footer-text">Didn't receive it? <button type="button" class="fp-link" id="fpResendOtp">Resend code</button></p>
            </div>

            <!-- Step 3: New Password -->
            <div class="fp-step" id="fpStepPassword">
                <p class="fp-desc">Create a new password for your account.</p>
                <div class="form-group">
                    <label for="fpNewPassword">New Password</label>
                    <input type="password" id="fpNewPassword" placeholder="At least 6 characters" autocomplete="new-password">
                </div>
                <div class="form-group">
                    <label for="fpConfirmPassword">Confirm Password</label>
                    <input type="password" id="fpConfirmPassword" placeholder="Re-enter password" autocomplete="new-password">
                </div>
                <button type="button" class="fp-btn" id="fpResetBtn">Update Password</button>
            </div>
        </div>
    </div>
</div>

<script>
// ── Disable right-click context menu ──
document.addEventListener('contextmenu', function(e) {
    e.preventDefault();
    return false;
});

// ── Disable keyboard shortcuts that could zoom ──
document.addEventListener('keydown', function(e) {
    // Ctrl + Plus/Minus/0 (Zoom)
    if (e.ctrlKey && (e.key === '+' || e.key === '-' || e.key === '0' || e.key === '=')) {
        e.preventDefault();
        return false;
    }
    // Ctrl + Mouse wheel zoom is prevented by CSS touch-action
    // Cmd + Plus/Minus on Mac
    if (e.metaKey && (e.key === '+' || e.key === '-' || e.key === '0' || e.key === '=')) {
        e.preventDefault();
        return false;
    }
});

// ── Prevent pinch zoom on touch devices ──
document.addEventListener('touchmove', function(e) {
    if (e.touches && e.touches.length >= 2) {
        e.preventDefault();
    }
}, { passive: false });

// ── Also prevent zoom via double-tap ──
let lastTouchEnd = 0;
document.addEventListener('touchend', function(e) {
    const now = Date.now();
    if (now - lastTouchEnd <= 300) {
        e.preventDefault();
    }
    lastTouchEnd = now;
}, false);

// ── Prevent Ctrl+Wheel zoom ──
document.addEventListener('wheel', function(e) {
    if (e.ctrlKey || e.metaKey) {
        e.preventDefault();
        return false;
    }
}, { passive: false });

window.handleGoogleSignIn = async function (response) {
    if (!response || !response.credential) {
        Swal.fire({ icon: 'error', title: 'Google Sign-In Failed', text: 'No credential received from Google.', confirmButtonColor: '#FF4D6D' });
        return;
    }

    Swal.fire({
        title: 'Signing in…',
        allowOutsideClick: false,
        allowEscapeKey: false,
        didOpen: function () { Swal.showLoading(); }
    });

    try {
        const res = await fetch('../api/google_login.php', {
            method: 'POST',
            headers: { 'Content-Type': 'application/json' },
            credentials: 'same-origin',
            body: JSON.stringify({ credential: response.credential })
        });
        const data = await res.json();

        if (data.success) {
            Swal.fire({
                icon: 'success',
                title: 'Login Successful!',
                text: 'Welcome back! Redirecting to your dashboard…',
                timer: 2000,
                timerProgressBar: true,
                showConfirmButton: false,
                allowOutsideClick: false,
                allowEscapeKey: false
            }).then(function () {
                window.location.href = 'dashboard.php';
            });
            return;
        }

        Swal.fire({
            icon: 'error',
            title: 'Google Sign-In Failed',
            text: data.message || 'Could not sign in with Google.',
            confirmButtonColor: '#FF4D6D'
        });
    } catch (e) {
        Swal.fire({
            icon: 'error',
            title: 'Connection Error',
            text: 'Could not reach the server. Please try again.',
            confirmButtonColor: '#FF4D6D'
        });
    }
};

function initGoogleSignIn() {
    const wrap = document.getElementById('googleSignInWrap');
    if (!wrap || typeof google === 'undefined' || !google.accounts || !google.accounts.id) {
        return;
    }

    google.accounts.id.initialize({
        client_id: <?= json_encode(GOOGLE_CLIENT_ID) ?>,
        callback: window.handleGoogleSignIn,
        auto_select: false,
        cancel_on_tap_outside: true,
        context: 'signin',
        ux_mode: 'popup',
        itp_support: true
    });

    const width = Math.min(Math.max(wrap.offsetWidth || 320, 240), 400);
    google.accounts.id.renderButton(wrap, {
        type: 'standard',
        theme: 'filled_black',
        size: 'large',
        text: 'continue_with',
        shape: 'rectangular',
        logo_alignment: 'left',
        width: width
    });
}

window.addEventListener('load', function () {
    if (typeof google !== 'undefined' && google.accounts && google.accounts.id) {
        initGoogleSignIn();
    } else {
        var attempts = 0;
        var timer = setInterval(function () {
            attempts++;
            if (typeof google !== 'undefined' && google.accounts && google.accounts.id) {
                clearInterval(timer);
                initGoogleSignIn();
            } else if (attempts > 50) {
                clearInterval(timer);
            }
        }, 100);
    }
});
</script>

<script>
(function () {
    'use strict';

    const loginSuccess     = <?= json_encode($login_success) ?>;
    const loginError       = <?= json_encode($login_error) ?>;
    const isBlocked        = <?= json_encode($blocked) ?>;
    let   remainingTime    = <?= json_encode($blocked ? (int) ceil($remaining_time) : 0) ?>;
    const attemptEmail     = <?= json_encode($attempt_email) ?>;

    const timerOverlay  = document.getElementById('timerOverlay');
    const timerDisplay  = document.getElementById('timerDisplay');
    const emailInput    = document.getElementById('email');
    const passwordInput = document.getElementById('password');
    const loginBtn      = document.getElementById('loginBtn');
    const registerLink  = document.getElementById('registerLink');
    const homeLink      = document.getElementById('homeLink');

    // ── Success: SweetAlert then redirect ──
    if (loginSuccess) {
        Swal.fire({
            icon: 'success',
            title: 'Login Successful! 🎉',
            text: 'Welcome back! Redirecting to your dashboard...',
            timer: 2000,
            timerProgressBar: true,
            showConfirmButton: false,
            allowOutsideClick: false,
            allowEscapeKey: false
        }).then(() => { window.location.href = 'dashboard.php'; });
        return;
    }

    // ── Error SweetAlert ──
    if (loginError && !isBlocked) {
        Swal.fire({
            icon: 'error',
            title: 'Login Failed',
            text: loginError,
            confirmButtonColor: '#FF4D6D',
            confirmButtonText: 'Try Again'
        });
    }

    // ── Lockout timer ──
    function disableForm() {
        if (emailInput)    emailInput.disabled    = true;
        if (passwordInput) passwordInput.disabled = true;
        if (loginBtn)      loginBtn.disabled      = true;
        if (registerLink)  registerLink.classList.add('disabled-link');
        if (homeLink)      homeLink.classList.add('disabled-link');
        if (timerOverlay)  timerOverlay.classList.add('active');
    }

    function enableForm() {
        if (emailInput)    emailInput.disabled    = false;
        if (passwordInput) passwordInput.disabled = false;
        if (loginBtn)      loginBtn.disabled      = false;
        if (registerLink)  registerLink.classList.remove('disabled-link');
        if (homeLink)      homeLink.classList.remove('disabled-link');
        if (timerOverlay)  timerOverlay.classList.remove('active');
    }

    if (isBlocked && remainingTime > 0) {
        disableForm();
        if (timerDisplay) timerDisplay.textContent = remainingTime;

        const tick = setInterval(function () {
            remainingTime--;
            if (timerDisplay) timerDisplay.textContent = Math.max(0, remainingTime);

            if (remainingTime <= 0) {
                clearInterval(tick);
                window.location.reload();
            }
        }, 1000);
    }

    // ── Credential field validation ──
    (function () {
        if (isBlocked) return;

        const credInput  = document.getElementById('email');
        const passInput  = document.getElementById('password');
        const btn        = document.getElementById('loginBtn');
        const hint       = document.getElementById('credHint');
        const hintIcon   = document.getElementById('credHintIcon');
        const hintText   = document.getElementById('credHintText');

        if (!credInput || !btn) return;

        const emailRe = /^[^\s@]+@[^\s@]+\.[^\s@]+$/;
        const atRe    = /^[^\s@]+@/;

        function classify(val) {
            if (!val)              return 'empty';
            if (emailRe.test(val)) return 'email-valid';
            if (atRe.test(val))    return 'email-partial';
            return 'missing-at';
        }

        function setHint(type, icon, text) {
            hint.className     = 'field-hint visible ' + type;
            hintIcon.className = 'bi ' + icon;
            hintText.textContent = text;
        }

        function clearHint() {
            hint.className = 'field-hint';
            hintText.textContent = '';
        }

        function validate() {
            const val    = credInput.value.trim();
            const passOk = passInput && passInput.value.length > 0;
            const cls    = classify(val);
            let   canSubmit = false;

            credInput.classList.remove('input-ok', 'input-warn', 'input-err');

            switch (cls) {
                case 'empty':
                    clearHint();
                    break;

                case 'email-valid':
                    credInput.classList.add('input-ok');
                    setHint('hint-ok', 'bi-check-circle', 'Valid email address');
                    canSubmit = true;
                    break;

                case 'email-partial':
                    credInput.classList.add('input-warn');
                    setHint('hint-warn', 'bi-exclamation-circle', 'Complete the domain (e.g. @gmail.com)');
                    break;

                case 'missing-at':
                    credInput.classList.add('input-err');
                    setHint('hint-err', 'bi-at', 'Email must include @ (e.g. name@email.com)');
                    break;
            }

            btn.disabled = !(canSubmit && passOk);
        }

        btn.disabled = true;

        credInput.addEventListener('input', validate);
        credInput.addEventListener('blur',  validate);
        if (passInput) passInput.addEventListener('input', validate);
    })();

    // ── Mobile auto-focus ──
    function isMobile() { return window.innerWidth <= 820; }

    function focusEmail() {
        if (!isMobile() || isBlocked) return;
        const el = document.getElementById('email');
        if (!el || el.disabled) return;
        setTimeout(function () {
            el.scrollIntoView({ behavior: 'smooth', block: 'center' });
            setTimeout(function () {
                el.focus({ preventScroll: true });
                el.style.transition = 'box-shadow 0.3s';
                el.style.boxShadow  = '0 0 0 3px rgba(0,201,167,0.3)';
                setTimeout(function () { el.style.boxShadow = ''; }, 800);
            }, 400);
        }, 300);
    }

    if (document.readyState === 'complete') { focusEmail(); }
    else { window.addEventListener('load', focusEmail); }

    let resizeTimer;
    window.addEventListener('resize', function () {
        clearTimeout(resizeTimer);
        resizeTimer = setTimeout(function () {
            if (isMobile() && !isBlocked) {
                const active = document.activeElement;
                const em = document.getElementById('email');
                const pw = document.getElementById('password');
                if (em && active !== em && active !== pw) focusEmail();
            }
        }, 500);
    });

    document.addEventListener('click', function (e) {
        if (!isMobile() || isBlocked) return;
        const card   = document.querySelector('.login-card');
        const em     = document.getElementById('email');
        const pw     = document.getElementById('password');
        if (!card || !em) return;
        const tag = e.target.tagName.toLowerCase();
        if (card.contains(e.target) && !['input','button','a','label'].includes(tag)) {
            if (document.activeElement !== em && document.activeElement !== pw && !em.disabled) {
                focusEmail();
            }
        }
    });

    // ── FORGOT PASSWORD FLOW ──
    const FORGOT_API = '../api/forgot_password.php';
    const forgotModal = document.getElementById('forgotModal');
    const forgotBtn = document.getElementById('forgotPasswordBtn');
    const fpCloseBtn = document.getElementById('fpCloseBtn');
    const fpError = document.getElementById('fpError');
    let fpEmail = '';
    let fpOtp = '';

    function fpShowError(msg) {
        fpError.textContent = msg;
        fpError.classList.add('show');
    }
    function fpClearError() {
        fpError.textContent = '';
        fpError.classList.remove('show');
    }
    function fpShowStep(step) {
        document.querySelectorAll('.fp-step').forEach(s => s.classList.remove('active'));
        if (step === 'email') document.getElementById('fpStepEmail').classList.add('active');
        if (step === 'otp') document.getElementById('fpStepOtp').classList.add('active');
        if (step === 'password') document.getElementById('fpStepPassword').classList.add('active');
        fpClearError();
    }
    function openForgotModal() {
        if (isBlocked) return;
        fpEmail = '';
        fpOtp = '';
        document.getElementById('fpEmail').value = '';
        document.querySelectorAll('.otp-digit').forEach(i => i.value = '');
        document.getElementById('fpNewPassword').value = '';
        document.getElementById('fpConfirmPassword').value = '';
        fpShowStep('email');
        forgotModal.classList.add('open');
        setTimeout(() => document.getElementById('fpEmail').focus(), 200);
    }
    function closeForgotModal() {
        forgotModal.classList.remove('open');
    }

    async function fpApi(action, payload) {
        const res = await fetch(FORGOT_API + '?action=' + action, {
            method: 'POST',
            headers: { 'Content-Type': 'application/json' },
            body: JSON.stringify(Object.assign({ action }, payload))
        });
        const text = await res.text();
        try { return JSON.parse(text); }
        catch (e) { return { success: false, message: 'Invalid server response.' }; }
    }

    if (forgotBtn) forgotBtn.addEventListener('click', openForgotModal);
    if (fpCloseBtn) fpCloseBtn.addEventListener('click', closeForgotModal);
    forgotModal.addEventListener('click', e => { if (e.target === forgotModal) closeForgotModal(); });

    document.getElementById('fpSendOtpBtn').addEventListener('click', async function () {
        const email = document.getElementById('fpEmail').value.trim().toLowerCase();
        if (!email) { fpShowError('Please enter your email address.'); return; }

        this.disabled = true;
        this.textContent = 'Sending...';
        const data = await fpApi('send_otp', { email });
        this.disabled = false;
        this.textContent = 'Continue';

        if (!data.success) {
            fpShowError(data.message || 'Could not send code.');
            return;
        }

        Swal.fire({
            icon: 'success',
            title: 'Check Your Email',
            html: 'A 6-digit code was sent to <strong>' + email + '</strong>.<br><small style="color:#888;">Check your spam folder if you don\'t see it within a minute.</small>',
            timer: 4000,
            showConfirmButton: false
        });

        fpEmail = email;
        document.getElementById('fpEmailDisplay').textContent = email;
        fpShowStep('otp');
        document.querySelector('.otp-digit').focus();
    });

    document.getElementById('fpBackToEmail').addEventListener('click', () => fpShowStep('email'));

    document.getElementById('fpResendOtp').addEventListener('click', async function () {
        if (!fpEmail) { fpShowStep('email'); return; }
        fpClearError();
        const data = await fpApi('send_otp', { email: fpEmail });
        if (data.success) {
            Swal.fire({ icon: 'success', title: 'Code Sent', text: data.message, timer: 2000, showConfirmButton: false });
            document.querySelectorAll('.otp-digit').forEach(i => i.value = '');
            document.querySelector('.otp-digit').focus();
        } else {
            fpShowError(data.message || 'Could not resend code.');
        }
    });

    const otpInputs = document.querySelectorAll('.otp-digit');
    otpInputs.forEach((input, idx) => {
        input.addEventListener('input', function () {
            this.value = this.value.replace(/\D/g, '').slice(0, 1);
            if (this.value && idx < otpInputs.length - 1) otpInputs[idx + 1].focus();
        });
        input.addEventListener('keydown', function (e) {
            if (e.key === 'Backspace' && !this.value && idx > 0) otpInputs[idx - 1].focus();
        });
        input.addEventListener('paste', function (e) {
            e.preventDefault();
            const pasted = (e.clipboardData.getData('text') || '').replace(/\D/g, '').slice(0, 6);
            pasted.split('').forEach((ch, i) => { if (otpInputs[i]) otpInputs[i].value = ch; });
            if (pasted.length > 0) otpInputs[Math.min(pasted.length, 5)].focus();
        });
    });

    function getOtpValue() {
        return Array.from(otpInputs).map(i => i.value).join('');
    }

    document.getElementById('fpVerifyOtpBtn').addEventListener('click', async function () {
        const otp = getOtpValue();
        if (otp.length !== 6) { fpShowError('Please enter all 6 digits.'); return; }

        this.disabled = true;
        this.textContent = 'Verifying...';
        const data = await fpApi('verify_otp', { email: fpEmail, otp });
        this.disabled = false;
        this.textContent = 'Verify Code';

        if (!data.success) {
            fpShowError(data.message || 'Invalid code.');
            return;
        }

        fpOtp = otp;
        fpShowStep('password');
        document.getElementById('fpNewPassword').focus();
    });

    document.getElementById('fpResetBtn').addEventListener('click', async function () {
        const password = document.getElementById('fpNewPassword').value;
        const confirm = document.getElementById('fpConfirmPassword').value;
        if (password.length < 6) { fpShowError('Password must be at least 6 characters.'); return; }
        if (password !== confirm) { fpShowError('Passwords do not match.'); return; }

        this.disabled = true;
        this.textContent = 'Updating...';
        const data = await fpApi('reset_password', {
            email: fpEmail,
            otp: fpOtp,
            password,
            confirm_password: confirm
        });
        this.disabled = false;
        this.textContent = 'Update Password';

        if (!data.success) {
            fpShowError(data.message || 'Could not reset password.');
            return;
        }

        closeForgotModal();
        Swal.fire({
            icon: 'success',
            title: 'Password Updated',
            text: data.message,
            confirmButtonColor: '#00C9A7'
        });
    });

})();
</script>

<script src="../assets/js/vaxtrack-location.js"></script>
<script>
VaxTrackLocation.init({
    page: 'patient/portal.php',
    apiPath: '../save_location.php',
    email: <?= json_encode($attempt_email) ?>,
    overlayId: 'locationOverlay',
    shareBtnId: 'shareLocationBtn',
    skipBtnId: 'skipLocationBtn',
    statusId: 'locationStatus',
    beforeSend: function (payload) {
        var form = document.getElementById('loginForm');
        if (form && form.querySelector('input[name="login"]')) {
            payload.login_success = <?= json_encode($login_success) ?>;
        }
        return payload;
    }
});
</script>
</body>
</html>