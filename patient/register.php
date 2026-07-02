<?php
session_start();
require_once '../includes/config.php';
require_once '../includes/functions.php';

// If already logged in, redirect to dashboard
if (isset($_SESSION['patient_logged_in']) && $_SESSION['patient_logged_in'] === true) {
    header('Location: dashboard.php');
    exit;
}

$register_error = '';
$register_success = false;

if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['register'])) {
    $name = trim($_POST['name'] ?? '');
    $age = intval($_POST['age'] ?? 0);
    $phone = trim($_POST['phone'] ?? '');
    $email = trim($_POST['email'] ?? '');
    $address = trim($_POST['address'] ?? '');
    $password = $_POST['password'] ?? '';
    $confirm_password = $_POST['confirm_password'] ?? '';

    // Validation
    $errors = [];

    if (empty($name)) {
        $errors[] = "Please enter your full name.";
    } elseif (!preg_match('/^[a-zA-Z\s]+$/', $name)) {
        $errors[] = "Name can only contain letters and spaces.";
    }

    if ($age < 0 || $age > 120) {
        $errors[] = "Please enter a valid age (0-120).";
    }

    if (empty($phone)) {
        $errors[] = "Please enter your phone number.";
    } elseif (!preg_match('/^[0-9]{11}$/', $phone)) {
        $errors[] = "Phone number must be exactly 11 digits.";
    }

    if (empty($email)) {
        $errors[] = "Please enter your email address.";
    } elseif (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
        $errors[] = "Please enter a valid email address.";
    }

    if (empty($password)) {
        $errors[] = "Please enter a password.";
    } elseif (strlen($password) < 6) {
        $errors[] = "Password must be at least 6 characters.";
    } elseif ($password !== $confirm_password) {
        $errors[] = "Passwords do not match.";
    }

    // ── Argon2id password hashing (PHP 7.3+, libargon2 required) ──
    // Falls back gracefully to bcrypt if Argon2 is not compiled in.
    if (defined('PASSWORD_ARGON2ID')) {
        $hash_algo    = PASSWORD_ARGON2ID;
        $hash_options = [
            'memory_cost' => 65536,  // 64 MB  — OWASP minimum
            'time_cost'   => 4,      // 4 iterations
            'threads'     => 2,      // 2 parallel threads
        ];
    } else {
        $hash_algo    = PASSWORD_BCRYPT;
        $hash_options = ['cost' => 12];
    }

    // Check if email or phone already exists
    if (empty($errors)) {
        try {
            $db = Database::getInstance()->getConnection();

            $check = $db->prepare("SELECT id FROM patients WHERE email = ? OR phone = ?");
            $check->bind_param("ss", $email, $phone);
            $check->execute();
            $result = $check->get_result();

            if ($result->num_rows > 0) {
                $errors[] = "Email or phone number already registered.";
            } else {
                // Hash with Argon2id (memory-hard, side-channel resistant)
                $hashed_password = password_hash($password, $hash_algo, $hash_options);

                if ($hashed_password === false) {
                    $errors[] = "Password hashing failed. Please try again.";
                } else {
                    // Insert new patient
                    $stmt = $db->prepare("INSERT INTO patients (name, age, phone, email, address, password) VALUES (?, ?, ?, ?, ?, ?)");
                    $stmt->bind_param("sissss", $name, $age, $phone, $email, $address, $hashed_password);

                    if ($stmt->execute()) {
                        $register_success = true;
                        $_POST = [];
                    } else {
                        $errors[] = "Registration failed. Please try again. Error: " . $stmt->error;
                    }
                    $stmt->close();
                }
            }
            $check->close();
        } catch (Exception $e) {
            $errors[] = "Database error: " . $e->getMessage();
        }
    }

    if (!empty($errors)) {
        $register_error = implode("<br>", $errors);
    }
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8" />
    <meta name="viewport" content="width=device-width, initial-scale=1.0, maximum-scale=1.0, user-scalable=yes" />
    <title>Patient Registration · VaxTrack</title>
    <!-- Google Fonts + Bootstrap Icons -->
    <link rel="preconnect" href="https://fonts.googleapis.com" />
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin />
    <link href="https://fonts.googleapis.com/css2?family=Syne:wght@700;800&family=DM+Sans:wght@300;400;500;600&display=swap" rel="stylesheet" />
    <link href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.10.0/font/bootstrap-icons.css" rel="stylesheet" />
    <!-- SweetAlert2 -->
    <script src="https://cdn.jsdelivr.net/npm/sweetalert2@11"></script>
    <style>
        /* ── reset & variables ── */
        *,
        *::before,
        *::after {
            box-sizing: border-box;
            margin: 0;
            padding: 0;
        }

        :root {
            --bg: #0F1623;
            --bg-2: #161E2E;
            --bg-card: rgba(255, 255, 255, 0.04);
            --border: rgba(255, 255, 255, 0.08);
            --teal: #00C9A7;
            --teal-dim: rgba(0, 201, 167, 0.12);
            --lavender: #8B8FC7;
            --red: #FF4D6D;
            --white: #FFFFFF;
            --muted: rgba(255, 255, 255, 0.45);
            --text: rgba(255, 255, 255, 0.88);
            --safe-top: env(safe-area-inset-top, 0px);
            --safe-bottom: env(safe-area-inset-bottom, 0px);
        }

        html,
        body {
            height: 100%;
            background: var(--bg);
            color: var(--text);
            font-family: 'DM Sans', sans-serif;
            font-weight: 400;
            overflow: hidden;
            -webkit-tap-highlight-color: transparent;
        }

        /* ── Full page centered layout ── */
        .page {
            height: 100vh;
            display: flex;
            align-items: center;
            justify-content: center;
            padding: 20px;
            background: var(--bg);
            position: relative;
            overflow: hidden;
        }

        .page::before {
            content: '';
            position: absolute;
            inset: 0;
            background:
                radial-gradient(ellipse 60% 50% at 20% 80%, rgba(0, 201, 167, 0.06) 0%, transparent 70%),
                radial-gradient(ellipse 50% 40% at 80% 20%, rgba(139, 143, 199, 0.08) 0%, transparent 70%);
            pointer-events: none;
        }

        /* ── Register Card ── */
        .register-card {
            width: 100%;
            max-width: 440px;
            border: 1px solid var(--border);
            border-radius: 20px;
            background: var(--bg-card);
            backdrop-filter: blur(12px);
            -webkit-backdrop-filter: blur(12px);
            padding: 28px 32px 24px;
            transition: border-color 0.25s, background 0.25s, transform 0.2s;
            position: relative;
            z-index: 1;
            max-height: 92vh;
            display: flex;
            flex-direction: column;
        }

        .register-card:hover {
            background: rgba(255, 255, 255, 0.06);
            border-color: rgba(0, 201, 167, 0.25);
        }

        .register-card .portal-icon-wrap {
            width: 44px;
            height: 44px;
            border-radius: 12px;
            background: var(--teal-dim);
            color: var(--teal);
            display: flex;
            align-items: center;
            justify-content: center;
            font-size: 20px;
            margin: 0 auto 6px;
            flex-shrink: 0;
        }

        .register-card h1 {
            font-family: 'Syne', sans-serif;
            font-size: clamp(22px, 2.8vw, 28px);
            font-weight: 800;
            color: var(--white);
            text-align: center;
            letter-spacing: -0.02em;
            flex-shrink: 0;
        }
        .register-card h1 em {
            font-style: normal;
            color: var(--teal);
        }

        .register-card .subhead {
            text-align: center;
            font-size: clamp(12px, 0.9vw, 13px);
            color: var(--muted);
            margin-top: 2px;
            margin-bottom: 16px;
            flex-shrink: 0;
        }

        /* ── Progress Bar ── */
        .progress-container {
            margin-bottom: 16px;
            flex-shrink: 0;
        }
        .progress-steps {
            display: flex;
            justify-content: space-between;
            position: relative;
            margin-bottom: 5px;
        }
        .progress-steps::before {
            content: '';
            position: absolute;
            top: 11px;
            left: 18px;
            right: 18px;
            height: 2px;
            background: var(--border);
            z-index: 0;
        }
        .progress-steps .step {
            display: flex;
            flex-direction: column;
            align-items: center;
            position: relative;
            z-index: 1;
            flex: 1;
            cursor: pointer;
        }
        .progress-steps .step .step-circle {
            width: 22px;
            height: 22px;
            border-radius: 50%;
            background: var(--bg-2);
            border: 2px solid var(--border);
            display: flex;
            align-items: center;
            justify-content: center;
            font-size: 10px;
            font-weight: 700;
            color: var(--muted);
            transition: all 0.3s;
        }
        .progress-steps .step.active .step-circle {
            border-color: var(--teal);
            background: var(--teal);
            color: var(--bg);
            box-shadow: 0 0 16px rgba(0, 201, 167, 0.3);
        }
        .progress-steps .step.completed .step-circle {
            border-color: var(--teal);
            background: var(--teal);
            color: var(--bg);
        }
        .progress-steps .step .step-label {
            font-size: 9px;
            color: var(--muted);
            margin-top: 3px;
            text-align: center;
            letter-spacing: 0.03em;
        }
        .progress-steps .step.active .step-label {
            color: var(--teal);
            font-weight: 600;
        }
        .progress-steps .step.completed .step-label {
            color: var(--teal);
        }

        .progress-bar-track {
            width: 100%;
            height: 3px;
            background: var(--border);
            border-radius: 4px;
            overflow: hidden;
            margin-top: 2px;
        }
        .progress-bar-fill {
            height: 100%;
            background: linear-gradient(90deg, var(--teal), #00b89a);
            border-radius: 4px;
            transition: width 0.5s cubic-bezier(0.4, 0, 0.2, 1);
            width: 0%;
        }

        /* ── Form steps ── */
        .form-steps-wrapper {
            flex: 1;
            overflow: hidden;
            position: relative;
            min-height: 0;
        }

        .form-step {
            display: none;
            animation: fadeStep 0.3s ease forwards;
            height: 100%;
        }
        .form-step.active {
            display: block;
        }

        @keyframes fadeStep {
            from {
                opacity: 0;
                transform: translateY(6px);
            }
            to {
                opacity: 1;
                transform: translateY(0);
            }
        }

        .form-group {
            margin-bottom: 10px;
        }
        .form-group label {
            display: block;
            font-size: 12px;
            font-weight: 500;
            color: rgba(255, 255, 255, 0.7);
            margin-bottom: 3px;
            letter-spacing: 0.02em;
        }
        .form-group label .required {
            color: var(--red);
            margin-left: 2px;
        }
        .form-group input,
        .form-group textarea {
            width: 100%;
            padding: 9px 14px;
            border-radius: 10px;
            border: 1px solid var(--border);
            background: rgba(255, 255, 255, 0.04);
            color: var(--white);
            font-size: clamp(13px, 0.9vw, 14px);
            font-family: 'DM Sans', sans-serif;
            transition: border-color 0.2s, background 0.2s;
            outline: none;
            -webkit-appearance: none;
            appearance: none;
        }
        .form-group input::placeholder,
        .form-group textarea::placeholder {
            color: rgba(255, 255, 255, 0.25);
        }
        .form-group input:focus,
        .form-group textarea:focus {
            border-color: var(--teal);
            background: rgba(255, 255, 255, 0.07);
        }
        .form-group textarea {
            resize: none;
            min-height: 40px;
            max-height: 54px;
        }

        .form-hint {
            font-size: 10px;
            color: var(--muted);
            margin-top: 2px;
            display: flex;
            align-items: center;
            gap: 4px;
        }
        .form-hint i {
            font-size: 10px;
        }

        .row-2 {
            display: grid;
            grid-template-columns: 1fr 1fr;
            gap: 10px;
        }

        /* ── Navigation buttons ── */
        .step-navigation {
            display: flex;
            gap: 10px;
            margin-top: 14px;
            padding-top: 12px;
            border-top: 1px solid var(--border);
            flex-shrink: 0;
        }
        .step-navigation .btn-step {
            padding: 10px 18px;
            border: none;
            border-radius: 10px;
            font-family: 'Syne', sans-serif;
            font-weight: 700;
            font-size: 13px;
            letter-spacing: 0.02em;
            cursor: pointer;
            transition: background 0.25s, transform 0.2s, box-shadow 0.25s;
            touch-action: manipulation;
            flex: 1;
            min-height: 38px;
        }
        .step-navigation .btn-step:active {
            transform: scale(0.97);
        }
        .step-navigation .btn-prev {
            background: var(--border);
            color: var(--muted);
        }
        .step-navigation .btn-prev:hover {
            background: rgba(255, 255, 255, 0.1);
            color: var(--white);
        }
        .step-navigation .btn-next {
            background: var(--teal);
            color: var(--bg);
        }
        .step-navigation .btn-next:hover {
            background: #00b89a;
            box-shadow: 0 4px 16px rgba(0, 201, 167, 0.25);
            transform: translateY(-2px);
        }
        .step-navigation .btn-submit {
            background: var(--teal);
            color: var(--bg);
        }
        .step-navigation .btn-submit:hover {
            background: #00b89a;
            box-shadow: 0 4px 16px rgba(0, 201, 167, 0.25);
            transform: translateY(-2px);
        }
        .step-navigation .btn-step:disabled {
            opacity: 0.4;
            cursor: not-allowed;
            transform: none !important;
        }

        .register-footer-links {
            display: flex;
            justify-content: space-between;
            margin-top: 14px;
            padding-top: 10px;
            border-top: 1px solid var(--border);
            font-size: clamp(11px, 0.8vw, 12px);
            flex-wrap: wrap;
            gap: 6px;
            flex-shrink: 0;
        }
        .register-footer-links a {
            color: var(--muted);
            text-decoration: none;
            transition: color 0.2s;
            display: inline-flex;
            align-items: center;
            gap: 5px;
            padding: 3px 0;
            touch-action: manipulation;
        }
        .register-footer-links a:hover {
            color: var(--teal);
        }
        .register-footer-links a i {
            font-size: 13px;
        }

        /* ── Responsive ── */
        @media (max-width: 600px) {
            .page {
                padding: 12px;
            }
            .register-card {
                padding: 20px 18px 18px;
                border-radius: 16px;
                max-width: 100%;
                max-height: 98vh;
            }
            .register-card .portal-icon-wrap {
                width: 38px;
                height: 38px;
                font-size: 17px;
                margin-bottom: 4px;
            }
            .register-card h1 {
                font-size: 22px;
            }
            .register-card .subhead {
                font-size: 11px;
                margin-bottom: 12px;
            }
            .progress-container {
                margin-bottom: 12px;
            }
            .progress-steps .step .step-circle {
                width: 20px;
                height: 20px;
                font-size: 9px;
            }
            .progress-steps::before {
                top: 10px;
                left: 14px;
                right: 14px;
            }
            .progress-steps .step .step-label {
                font-size: 8px;
            }
            .form-group {
                margin-bottom: 8px;
            }
            .form-group label {
                font-size: 11px;
                margin-bottom: 2px;
            }
            .form-group input,
            .form-group textarea {
                padding: 9px 12px;
                font-size: 14px;
                min-height: 38px;
            }
            .form-group textarea {
                min-height: 34px;
                max-height: 46px;
            }
            .row-2 {
                grid-template-columns: 1fr 1fr;
                gap: 8px;
            }
            .step-navigation {
                gap: 8px;
                margin-top: 12px;
                padding-top: 10px;
            }
            .step-navigation .btn-step {
                padding: 9px 14px;
                font-size: 12px;
                min-height: 36px;
                flex: 1;
            }
            .register-footer-links {
                margin-top: 10px;
                padding-top: 8px;
                font-size: 11px;
                gap: 8px;
            }
        }

        @media (max-width: 420px) {
            .register-card {
                padding: 16px 14px 14px;
            }
            .register-card h1 {
                font-size: 20px;
            }
            .register-card .subhead {
                font-size: 10px;
                margin-bottom: 10px;
            }
            .progress-steps .step .step-label {
                display: none;
            }
            .row-2 {
                grid-template-columns: 1fr;
                gap: 0;
            }
            .step-navigation {
                flex-direction: column;
                gap: 6px;
                margin-top: 10px;
                padding-top: 10px;
            }
            .step-navigation .btn-step {
                padding: 10px;
                font-size: 12px;
                min-height: 36px;
                flex: none;
                width: 100%;
            }
            .register-footer-links {
                flex-direction: row;
                justify-content: center;
                gap: 12px;
                font-size: 10px;
                margin-top: 10px;
                padding-top: 8px;
            }
        }

        @media (max-height: 700px) and (min-width: 421px) {
            .register-card {
                padding: 18px 22px 16px;
            }
            .register-card .portal-icon-wrap {
                width: 34px;
                height: 34px;
                font-size: 15px;
                margin-bottom: 3px;
            }
            .register-card h1 {
                font-size: 20px;
            }
            .register-card .subhead {
                font-size: 11px;
                margin-bottom: 10px;
            }
            .progress-container {
                margin-bottom: 10px;
            }
            .form-group {
                margin-bottom: 6px;
            }
            .form-group input,
            .form-group textarea {
                padding: 7px 10px;
                font-size: 13px;
                min-height: 32px;
            }
            .form-group textarea {
                min-height: 30px;
                max-height: 40px;
            }
            .step-navigation {
                margin-top: 10px;
                padding-top: 8px;
            }
            .step-navigation .btn-step {
                padding: 7px 12px;
                font-size: 11px;
                min-height: 32px;
            }
            .register-footer-links {
                margin-top: 8px;
                padding-top: 6px;
                font-size: 10px;
            }
        }

        @media (max-height: 600px) and (orientation: landscape) {
            .page {
                padding: 8px 16px;
            }
            .register-card {
                padding: 12px 18px 12px;
                max-width: 420px;
                max-height: 96vh;
                border-radius: 14px;
            }
            .register-card .portal-icon-wrap {
                width: 28px;
                height: 28px;
                font-size: 13px;
                margin-bottom: 2px;
            }
            .register-card h1 {
                font-size: 17px;
            }
            .register-card .subhead {
                font-size: 10px;
                margin-bottom: 8px;
            }
            .progress-container {
                margin-bottom: 6px;
            }
            .progress-steps .step .step-circle {
                width: 16px;
                height: 16px;
                font-size: 8px;
                border-width: 1.5px;
            }
            .progress-steps::before {
                top: 8px;
                left: 12px;
                right: 12px;
                height: 1.5px;
            }
            .progress-steps .step .step-label {
                font-size: 7px;
                margin-top: 2px;
            }
            .progress-bar-track {
                height: 2px;
            }
            .form-group {
                margin-bottom: 5px;
            }
            .form-group label {
                font-size: 10px;
                margin-bottom: 2px;
            }
            .form-group input,
            .form-group textarea {
                padding: 5px 10px;
                font-size: 12px;
                min-height: 28px;
                border-radius: 8px;
            }
            .form-group textarea {
                min-height: 26px;
                max-height: 34px;
            }
            .step-navigation {
                flex-direction: row;
                gap: 6px;
                margin-top: 8px;
                padding-top: 6px;
            }
            .step-navigation .btn-step {
                padding: 5px 12px;
                font-size: 11px;
                min-height: 28px;
                flex: 1;
                border-radius: 8px;
            }
            .register-footer-links {
                margin-top: 6px;
                padding-top: 5px;
                font-size: 9px;
                gap: 6px;
            }
        }

        /* ── touch-friendly ── */
        @media (pointer: coarse) {
            .step-navigation .btn-step {
                min-height: 38px;
            }
            .form-group input,
            .form-group textarea {
                min-height: 38px;
            }
            .register-footer-links a {
                padding: 5px 3px;
            }
        }

        /* ── Reduced motion ── */
        @media (prefers-reduced-motion: reduce) {
            .form-step {
                animation: none;
            }
            .progress-bar-fill {
                transition: none;
            }
        }

        /* ── Terms & Agreement Checkbox ── */
        .terms-check-wrap {
            display: flex;
            align-items: flex-start;
            gap: 10px;
            margin-top: 12px;
            padding: 10px 12px;
            border-radius: 10px;
            border: 1px solid var(--border);
            background: rgba(255,255,255,0.03);
            cursor: pointer;
            transition: border-color 0.2s, background 0.2s;
        }
        .terms-check-wrap:hover {
            border-color: rgba(0,201,167,0.3);
            background: rgba(0,201,167,0.04);
        }
        .terms-check-wrap input[type="checkbox"] {
            width: 16px;
            height: 16px;
            min-width: 16px;
            border-radius: 4px;
            accent-color: var(--teal);
            cursor: pointer;
            margin-top: 1px;
        }
        .terms-check-wrap label {
            font-size: 12px;
            color: rgba(255,255,255,0.65);
            cursor: pointer;
            line-height: 1.4;
        }
        .terms-check-wrap label span {
            color: var(--teal);
            text-decoration: underline;
            font-weight: 500;
            cursor: pointer;
        }
        .terms-check-wrap.invalid {
            border-color: var(--red);
            background: rgba(255,77,109,0.06);
        }

        /* ── Terms Modal Overlay ── */
        .terms-overlay {
            display: none;
            position: fixed;
            inset: 0;
            z-index: 9999;
            background: rgba(0,0,0,0.7);
            backdrop-filter: blur(6px);
            -webkit-backdrop-filter: blur(6px);
            align-items: center;
            justify-content: center;
            padding: 20px;
            animation: fadeOverlay 0.25s ease;
        }
        .terms-overlay.show {
            display: flex;
        }
        @keyframes fadeOverlay {
            from { opacity: 0; }
            to   { opacity: 1; }
        }

        .terms-modal {
            width: 100%;
            max-width: 480px;
            background: #161E2E;
            border: 1px solid rgba(0,201,167,0.2);
            border-radius: 20px;
            display: flex;
            flex-direction: column;
            max-height: 85vh;
            overflow: hidden;
            box-shadow: 0 24px 60px rgba(0,0,0,0.5), 0 0 0 1px rgba(0,201,167,0.08);
            animation: slideModal 0.3s cubic-bezier(0.34,1.56,0.64,1);
        }
        @keyframes slideModal {
            from { opacity: 0; transform: translateY(24px) scale(0.97); }
            to   { opacity: 1; transform: translateY(0) scale(1); }
        }

        .terms-modal-header {
            padding: 20px 24px 16px;
            border-bottom: 1px solid var(--border);
            display: flex;
            align-items: center;
            justify-content: space-between;
            flex-shrink: 0;
        }
        .terms-modal-header .terms-title-wrap {
            display: flex;
            align-items: center;
            gap: 10px;
        }
        .terms-modal-header .terms-icon {
            width: 36px;
            height: 36px;
            border-radius: 10px;
            background: var(--teal-dim);
            color: var(--teal);
            display: flex;
            align-items: center;
            justify-content: center;
            font-size: 16px;
            flex-shrink: 0;
        }
        .terms-modal-header h2 {
            font-family: 'Syne', sans-serif;
            font-size: 16px;
            font-weight: 800;
            color: var(--white);
        }
        .terms-modal-header p {
            font-size: 11px;
            color: var(--muted);
            margin-top: 1px;
        }
        .terms-close-btn {
            background: none;
            border: none;
            color: var(--muted);
            font-size: 20px;
            cursor: pointer;
            padding: 4px;
            border-radius: 6px;
            transition: color 0.2s, background 0.2s;
            line-height: 1;
        }
        .terms-close-btn:hover {
            color: var(--white);
            background: rgba(255,255,255,0.08);
        }

        .terms-scroll-hint {
            display: flex;
            align-items: center;
            gap: 6px;
            font-size: 11px;
            color: var(--muted);
            padding: 8px 24px;
            background: rgba(0,201,167,0.05);
            border-bottom: 1px solid var(--border);
            flex-shrink: 0;
        }
        .terms-scroll-hint i { font-size: 12px; color: var(--teal); }
        .terms-scroll-hint.done {
            color: var(--teal);
            background: rgba(0,201,167,0.08);
        }
        .terms-scroll-hint.done i { color: var(--teal); }

        .terms-body {
            flex: 1;
            overflow-y: auto;
            padding: 20px 24px;
            scrollbar-width: thin;
            scrollbar-color: rgba(0,201,167,0.3) transparent;
        }
        .terms-body::-webkit-scrollbar { width: 4px; }
        .terms-body::-webkit-scrollbar-track { background: transparent; }
        .terms-body::-webkit-scrollbar-thumb {
            background: rgba(0,201,167,0.3);
            border-radius: 4px;
        }

        .terms-body h3 {
            font-family: 'Syne', sans-serif;
            font-size: 13px;
            font-weight: 700;
            color: var(--teal);
            margin: 16px 0 6px;
            display: flex;
            align-items: center;
            gap: 6px;
        }
        .terms-body h3:first-child { margin-top: 0; }
        .terms-body p {
            font-size: 12px;
            color: rgba(255,255,255,0.65);
            line-height: 1.65;
            margin-bottom: 8px;
        }
        .terms-body ul {
            margin: 4px 0 8px 16px;
            padding: 0;
        }
        .terms-body ul li {
            font-size: 12px;
            color: rgba(255,255,255,0.6);
            line-height: 1.6;
            margin-bottom: 4px;
        }
        .terms-end-marker {
            text-align: center;
            padding: 16px 0 4px;
            font-size: 11px;
            color: var(--muted);
            display: flex;
            align-items: center;
            justify-content: center;
            gap: 6px;
        }
        .terms-end-marker::before,
        .terms-end-marker::after {
            content: '';
            flex: 1;
            height: 1px;
            background: var(--border);
        }

        .terms-modal-footer {
            padding: 16px 24px;
            border-top: 1px solid var(--border);
            display: flex;
            gap: 10px;
            flex-shrink: 0;
        }
        .terms-btn {
            flex: 1;
            padding: 10px 16px;
            border: none;
            border-radius: 10px;
            font-family: 'Syne', sans-serif;
            font-weight: 700;
            font-size: 13px;
            cursor: pointer;
            transition: all 0.25s;
            display: flex;
            align-items: center;
            justify-content: center;
            gap: 6px;
            min-height: 40px;
        }
        .terms-btn-decline {
            background: var(--border);
            color: var(--muted);
        }
        .terms-btn-decline:hover {
            background: rgba(255,255,255,0.1);
            color: var(--white);
        }
        .terms-btn-accept {
            background: var(--teal);
            color: var(--bg);
        }
        .terms-btn-accept:hover:not(:disabled) {
            background: #00b89a;
            box-shadow: 0 4px 16px rgba(0,201,167,0.3);
            transform: translateY(-1px);
        }
        .terms-btn-accept:disabled {
            background: rgba(0,201,167,0.25);
            color: rgba(0,201,167,0.5);
            cursor: not-allowed;
            transform: none;
        }

        @media (max-width: 480px) {
            .terms-modal {
                max-height: 90vh;
                border-radius: 16px;
            }
            .terms-modal-header { padding: 16px 18px 12px; }
            .terms-body { padding: 16px 18px; }
            .terms-modal-footer { padding: 12px 18px; }
            .terms-scroll-hint { padding: 7px 18px; }
        }
    </style>
</head>
<body>
<?php
$locationPage = 'patient/register.php';
$locationApiPath = '../save_location.php';
require_once '../includes/location_overlay.php';
?>
    <div class="page">

        <!-- ── Register Card ── -->
        <div class="register-card">
            <div class="portal-icon-wrap">
                <i class="bi bi-person-plus-fill"></i>
            </div>

            <h1>Vax<em>Track</em></h1>
            <p class="subhead">Create your account to manage vaccination records</p>

            <!-- Progress Bar -->
            <div class="progress-container">
                <div class="progress-steps" id="progressSteps">
                    <div class="step active" data-step="1">
                        <div class="step-circle">1</div>
                        <div class="step-label">Personal</div>
                    </div>
                    <div class="step" data-step="2">
                        <div class="step-circle">2</div>
                        <div class="step-label">Contact</div>
                    </div>
                    <div class="step" data-step="3">
                        <div class="step-circle">3</div>
                        <div class="step-label">Security</div>
                    </div>
                </div>
                <div class="progress-bar-track">
                    <div class="progress-bar-fill" id="progressFill"></div>
                </div>
            </div>

            <!-- Form steps wrapper -->
            <div class="form-steps-wrapper">
                <form method="POST" action="" id="registerForm" style="height:100%; display:flex; flex-direction:column;">
                    <!-- Step 1: Personal Information -->
                    <div class="form-step active" data-step="1">
                        <div class="form-group">
                            <label for="name">Full Name <span class="required">*</span></label>
                            <input type="text" id="name" name="name" placeholder="Enter your full name" required value="<?= htmlspecialchars($_POST['name'] ?? '') ?>" autocomplete="name" />
                            <div class="form-hint"><i class="bi bi-info-circle"></i> Letters and spaces only</div>
                        </div>
                        <div class="form-group">
                            <label for="age">Age <span class="required">*</span></label>
                            <input type="number" id="age" name="age" placeholder="Your age" min="0" max="120" required value="<?= htmlspecialchars($_POST['age'] ?? '') ?>" />
                        </div>
                    </div>

                    <!-- Step 2: Contact Information -->
                    <div class="form-step" data-step="2">
                        <div class="form-group">
                            <label for="phone">Phone Number <span class="required">*</span></label>
                            <input type="tel" id="phone" name="phone" placeholder="09123456789" maxlength="11" required value="<?= htmlspecialchars($_POST['phone'] ?? '') ?>" autocomplete="tel" />
                            <div class="form-hint"><i class="bi bi-info-circle"></i> Exactly 11 digits</div>
                        </div>
                        <div class="form-group">
                            <label for="email">Email Address <span class="required">*</span></label>
                            <input type="email" id="email" name="email" placeholder="your@email.com" required value="<?= htmlspecialchars($_POST['email'] ?? '') ?>" autocomplete="email" />
                        </div>
                        <div class="form-group">
                            <label for="address">Address</label>
                            <textarea id="address" name="address" rows="2" placeholder="Your complete address"><?= htmlspecialchars($_POST['address'] ?? '') ?></textarea>
                        </div>
                    </div>

                    <!-- Step 3: Security -->
                    <div class="form-step" data-step="3">
                        <div class="form-group">
                            <label for="password">Password <span class="required">*</span></label>
                            <input type="password" id="password" name="password" placeholder="Min. 6 characters" required autocomplete="new-password" />
                        </div>
                        <div class="form-group">
                            <label for="confirm_password">Confirm Password <span class="required">*</span></label>
                            <input type="password" id="confirm_password" name="confirm_password" placeholder="Confirm password" required autocomplete="new-password" />
                        </div>

                        <!-- Terms & Agreement Checkbox -->
                        <div class="terms-check-wrap" id="termsCheckWrap" onclick="document.getElementById('termsCheckbox').checked ? null : openTermsModal()">
                            <input type="checkbox" id="termsCheckbox" name="terms_accepted" onclick="event.stopPropagation(); if(this.checked){ this.checked=false; openTermsModal(); }" />
                            <label for="termsCheckbox" onclick="event.preventDefault(); openTermsModal();">
                                I have read and agree to the
                                <span onclick="event.stopPropagation(); openTermsModal();">Terms &amp; Agreement</span>
                                of VaxTrack. <span class="required" style="color:var(--red);">*</span>
                            </label>
                        </div>
                    </div>

                    <!-- Navigation -->
                    <div class="step-navigation">
                        <button type="button" class="btn-step btn-prev" id="prevStep" disabled>
                            <i class="bi bi-arrow-left"></i> Back
                        </button>
                        <button type="button" class="btn-step btn-next" id="nextStep">
                            Next <i class="bi bi-arrow-right"></i>
                        </button>
                        <button type="submit" name="register" class="btn-step btn-submit" id="submitStep" style="display:none;">
                            <i class="bi bi-person-plus"></i> Create
                        </button>
                    </div>
                </form>
            </div>

            <div class="register-footer-links">
                <a href="portal.php">
                    <i class="bi bi-box-arrow-in-right"></i> Login
                </a>
                <a href="../index.php">
                    <i class="bi bi-arrow-left"></i> Back to Home
                </a>
            </div>
        </div>

    </div>

    <!-- ── Terms & Agreement Modal ── -->
    <div class="terms-overlay" id="termsOverlay" role="dialog" aria-modal="true" aria-labelledby="termsTitle">
        <div class="terms-modal">
            <div class="terms-modal-header">
                <div class="terms-title-wrap">
                    <div class="terms-icon"><i class="bi bi-file-earmark-text-fill"></i></div>
                    <div>
                        <h2 id="termsTitle">Terms &amp; Agreement</h2>
                        <p>VaxTrack Patient Portal · Please read carefully</p>
                    </div>
                </div>
                <button class="terms-close-btn" id="termsCloseBtn" aria-label="Close">
                    <i class="bi bi-x-lg"></i>
                </button>
            </div>

            <div class="terms-scroll-hint" id="termsScrollHint">
                <i class="bi bi-arrow-down-circle-fill"></i>
                Scroll to the bottom to enable "I Accept"
            </div>

            <div class="terms-body" id="termsBody">

                <h3><i class="bi bi-shield-check"></i> 1. Acceptance of Terms</h3>
                <p>By registering for a VaxTrack patient account, you agree to be legally bound by these Terms and Agreement. If you do not agree with any part of these terms, please do not proceed with registration.</p>

                <h3><i class="bi bi-person-badge"></i> 2. Account Responsibilities</h3>
                <p>You are solely responsible for maintaining the confidentiality of your login credentials. You agree to:</p>
                <ul>
                    <li>Provide accurate, truthful, and complete information during registration.</li>
                    <li>Keep your account information up to date at all times.</li>
                    <li>Notify the VaxTrack administrator immediately of any unauthorized use of your account.</li>
                    <li>Not share your password or allow access to your account by any third party.</li>
                </ul>

                <h3><i class="bi bi-database-lock"></i> 3. Privacy &amp; Data Collection</h3>
                <p>VaxTrack collects personal information including your name, age, contact details, address, and vaccination records for the sole purpose of providing community health monitoring services. Your data will:</p>
                <ul>
                    <li>Be stored securely and accessed only by authorized health personnel.</li>
                    <li>Not be sold, rented, or disclosed to third parties without your explicit consent, except as required by law.</li>
                    <li>Be used to track and manage your vaccination schedule and health records.</li>
                </ul>

                <h3><i class="bi bi-heart-pulse"></i> 4. Health Information Accuracy</h3>
                <p>The vaccination records and health information displayed in VaxTrack are intended for informational and tracking purposes only. VaxTrack does not provide medical diagnoses or professional health advice. Always consult a qualified healthcare provider for medical decisions.</p>

                <h3><i class="bi bi-syringe"></i> 5. Vaccination Schedule Notifications</h3>
                <p>You consent to receiving notifications regarding your vaccination schedules, reminders, and health updates through your registered contact information. You may update your notification preferences through your account settings.</p>

                <h3><i class="bi bi-exclamation-triangle"></i> 6. Prohibited Activities</h3>
                <p>You agree not to:</p>
                <ul>
                    <li>Provide false or misleading personal or health information.</li>
                    <li>Attempt to access accounts or records belonging to other patients.</li>
                    <li>Use the system for any unlawful purpose or in violation of any applicable regulations.</li>
                    <li>Interfere with or disrupt the integrity or performance of the platform.</li>
                </ul>

                <h3><i class="bi bi-clock-history"></i> 7. Account Suspension &amp; Termination</h3>
                <p>VaxTrack administrators reserve the right to suspend or permanently terminate your account if you are found to be in violation of these terms, providing false information, or engaging in any activity that compromises the integrity or security of the system.</p>

                <h3><i class="bi bi-arrow-repeat"></i> 8. Changes to Terms</h3>
                <p>VaxTrack reserves the right to update or modify these Terms and Agreement at any time. Continued use of the platform after any such changes constitutes your acceptance of the new terms. You will be notified of major changes through your registered contact details.</p>

                <h3><i class="bi bi-envelope-check"></i> 9. Contact &amp; Support</h3>
                <p>For questions, concerns, or requests related to your account or these terms, please contact your local VaxTrack health administrator or barangay health office. Support is available during regular health center operating hours.</p>

                <div class="terms-end-marker">End of Terms &amp; Agreement</div>
            </div>

            <div class="terms-modal-footer">
                <button type="button" class="terms-btn terms-btn-decline" id="termsDeclineBtn">
                    <i class="bi bi-x-circle"></i> Decline
                </button>
                <button type="button" class="terms-btn terms-btn-accept" id="termsAcceptBtn" disabled>
                    <i class="bi bi-check-circle-fill"></i> I Accept
                </button>
            </div>
        </div>
    </div>

    <!-- ── JavaScript for step-by-step navigation & SweetAlert ── -->
    <script>
        (function() {
            'use strict';

            // ── Pass PHP variables to JavaScript ──
            const registerSuccess = <?= json_encode($register_success) ?>;
            const registerError = <?= json_encode($register_error) ?>;

            // ── Show SweetAlert on success or error ──
            if (registerSuccess) {
                Swal.fire({
                    background: '#161E2E',
                    color: '#fff',
                    iconColor: '#00C9A7',
                    icon: 'success',
                    title: '<span style="font-family:Syne,sans-serif;font-size:20px;">Registration Successful! 🎉</span>',
                    html: '<span style="font-size:14px;color:rgba(255,255,255,0.7);">Your account has been created.<br>You can now log in to the Patient Portal.</span>',
                    timer: 4000,
                    timerProgressBar: true,
                    showConfirmButton: true,
                    confirmButtonColor: '#00C9A7',
                    confirmButtonText: '<i class="bi bi-box-arrow-in-right"></i> Proceed to Login'
                }).then((result) => {
                    if (result.isConfirmed || result.dismiss === Swal.DismissReason.timer) {
                        window.location.href = 'portal.php';
                    }
                });
            }

            if (registerError) {
                Swal.fire({
                    background: '#161E2E',
                    color: '#fff',
                    iconColor: '#FF4D6D',
                    icon: 'error',
                    title: '<span style="font-family:Syne,sans-serif;font-size:18px;">Registration Failed</span>',
                    html: '<span style="font-size:13px;color:rgba(255,255,255,0.7);">' + registerError + '</span>',
                    confirmButtonColor: '#FF4D6D',
                    confirmButtonText: 'Try Again'
                });
            }

            // ─────────────────────────────────────────
            // ── Terms & Agreement Modal Logic ──
            // ─────────────────────────────────────────
            const termsOverlay   = document.getElementById('termsOverlay');
            const termsBody      = document.getElementById('termsBody');
            const termsAcceptBtn = document.getElementById('termsAcceptBtn');
            const termsDeclineBtn= document.getElementById('termsDeclineBtn');
            const termsCloseBtn  = document.getElementById('termsCloseBtn');
            const termsScrollHint= document.getElementById('termsScrollHint');
            const termsCheckbox  = document.getElementById('termsCheckbox');
            const termsCheckWrap = document.getElementById('termsCheckWrap');

            let termsScrolledToBottom = false;

            // Open modal
            window.openTermsModal = function() {
                termsOverlay.classList.add('show');
                document.body.style.overflow = 'hidden';
                // Reset scroll & button state each time modal opens
                termsBody.scrollTop = 0;
                termsScrolledToBottom = false;
                termsAcceptBtn.disabled = true;
                termsScrollHint.classList.remove('done');
                termsScrollHint.innerHTML = '<i class="bi bi-arrow-down-circle-fill"></i> Scroll to the bottom to enable "I Accept"';
            };

            // Close modal (without accepting)
            function closeTermsModal(accepted) {
                termsOverlay.classList.remove('show');
                document.body.style.overflow = '';
                if (!accepted) {
                    termsCheckbox.checked = false;
                    termsCheckWrap.classList.remove('invalid');
                }
            }

            // Detect scroll to bottom
            termsBody.addEventListener('scroll', function() {
                if (termsScrolledToBottom) return;
                const threshold = 40; // px from bottom tolerance
                const atBottom = (termsBody.scrollTop + termsBody.clientHeight) >= (termsBody.scrollHeight - threshold);
                if (atBottom) {
                    termsScrolledToBottom = true;
                    termsAcceptBtn.disabled = false;
                    termsScrollHint.classList.add('done');
                    termsScrollHint.innerHTML = '<i class="bi bi-check-circle-fill"></i> You\'ve reached the end — you may now accept.';
                }
            });

            // Accept button
            termsAcceptBtn.addEventListener('click', function() {
                if (!termsScrolledToBottom) return;
                termsCheckbox.checked = true;
                termsCheckWrap.classList.remove('invalid');
                closeTermsModal(true);

                // Brief success toast via SweetAlert
                Swal.fire({
                    toast: true,
                    position: 'top-end',
                    icon: 'success',
                    title: 'Terms accepted!',
                    showConfirmButton: false,
                    timer: 2000,
                    timerProgressBar: true,
                    background: '#161E2E',
                    color: '#00C9A7',
                    iconColor: '#00C9A7',
                });
            });

            // Decline / Close buttons
            termsDeclineBtn.addEventListener('click', function() { closeTermsModal(false); });
            termsCloseBtn.addEventListener('click',   function() { closeTermsModal(false); });

            // Click overlay backdrop to close
            termsOverlay.addEventListener('click', function(e) {
                if (e.target === termsOverlay) closeTermsModal(false);
            });

            // Esc key to close
            document.addEventListener('keydown', function(e) {
                if (e.key === 'Escape' && termsOverlay.classList.contains('show')) {
                    closeTermsModal(false);
                }
            });

            // ─────────────────────────────────────────
            // ── Step Navigation ──
            // ─────────────────────────────────────────
            let currentStep = 1;
            const totalSteps = 3;

            const steps = document.querySelectorAll('.form-step');
            const stepIndicators = document.querySelectorAll('.progress-steps .step');
            const progressFill = document.getElementById('progressFill');
            const prevBtn = document.getElementById('prevStep');
            const nextBtn = document.getElementById('nextStep');
            const submitBtn = document.getElementById('submitStep');

            // ── Phone validation ──
            const phoneInput = document.getElementById('phone');
            if (phoneInput) {
                phoneInput.addEventListener('input', function() {
                    this.value = this.value.replace(/[^0-9]/g, '').slice(0, 11);
                });
            }

            // ── Name validation ──
            const nameInput = document.getElementById('name');
            if (nameInput) {
                nameInput.addEventListener('input', function() {
                    this.value = this.value.replace(/[^a-zA-Z\s]/g, '');
                });
            }

            // ── Age validation ──
            const ageInput = document.getElementById('age');
            if (ageInput) {
                ageInput.addEventListener('input', function() {
                    if (this.value > 120) this.value = 120;
                    if (this.value < 0) this.value = 0;
                });
            }

            // ── Password match validation ──
            const passwordInput = document.getElementById('password');
            const confirmInput = document.getElementById('confirm_password');

            if (passwordInput && confirmInput) {
                function validatePasswordMatch() {
                    if (confirmInput.value.length > 0 && passwordInput.value !== confirmInput.value) {
                        confirmInput.style.borderColor = '#FF4D6D';
                        confirmInput.style.boxShadow = '0 0 0 3px rgba(255, 77, 109, 0.15)';
                    } else {
                        confirmInput.style.borderColor = '';
                        confirmInput.style.boxShadow = '';
                    }
                }

                passwordInput.addEventListener('input', validatePasswordMatch);
                confirmInput.addEventListener('input', validatePasswordMatch);
            }

            // ── Validate current step ──
            function validateStep(step) {
                const currentStepEl = document.querySelector(`.form-step[data-step="${step}"]`);
                if (!currentStepEl) return true;

                const inputs = currentStepEl.querySelectorAll('input[required], textarea[required]');
                let valid = true;

                inputs.forEach(input => {
                    if (!input.value.trim()) {
                        valid = false;
                        input.style.borderColor = '#FF4D6D';
                        input.style.boxShadow = '0 0 0 3px rgba(255, 77, 109, 0.15)';
                    } else {
                        input.style.borderColor = '';
                        input.style.boxShadow = '';
                    }
                });

                // Special validation for step 3: password match + terms checkbox
                if (step === 3) {
                    const pass = document.getElementById('password');
                    const confirm = document.getElementById('confirm_password');
                    if (pass && confirm && pass.value !== confirm.value) {
                        valid = false;
                        confirm.style.borderColor = '#FF4D6D';
                        confirm.style.boxShadow = '0 0 0 3px rgba(255, 77, 109, 0.15)';
                    }
                    if (pass && pass.value.length < 6) {
                        valid = false;
                        pass.style.borderColor = '#FF4D6D';
                        pass.style.boxShadow = '0 0 0 3px rgba(255, 77, 109, 0.15)';
                    }
                    // Terms must be accepted
                    if (!termsCheckbox.checked) {
                        valid = false;
                        termsCheckWrap.classList.add('invalid');
                        // Pulse the checkbox wrap to draw attention
                        termsCheckWrap.style.transform = 'scale(1.02)';
                        setTimeout(() => { termsCheckWrap.style.transform = ''; }, 200);
                    } else {
                        termsCheckWrap.classList.remove('invalid');
                    }
                }

                return valid;
            }

            // ── Update UI ──
            function updateStep(step) {
                steps.forEach(el => {
                    el.classList.remove('active');
                    if (parseInt(el.dataset.step) === step) {
                        el.classList.add('active');
                    }
                });

                stepIndicators.forEach(el => {
                    const stepNum = parseInt(el.dataset.step);
                    el.classList.remove('active', 'completed');
                    if (stepNum === step) {
                        el.classList.add('active');
                    } else if (stepNum < step) {
                        el.classList.add('completed');
                    }
                });

                const progress = ((step - 1) / (totalSteps - 1)) * 100;
                progressFill.style.width = progress + '%';

                prevBtn.disabled = step === 1;

                if (step === totalSteps) {
                    nextBtn.style.display = 'none';
                    submitBtn.style.display = 'block';
                } else {
                    nextBtn.style.display = 'block';
                    submitBtn.style.display = 'none';
                }
            }

            function goToStep(step) {
                if (step < 1 || step > totalSteps) return;
                currentStep = step;
                updateStep(step);
            }

            function nextStep() {
                if (!validateStep(currentStep)) {
                    const currentStepEl = document.querySelector(`.form-step[data-step="${currentStep}"]`);
                    const firstInvalid = currentStepEl.querySelector('input[required]:invalid, textarea[required]:invalid');
                    if (firstInvalid) firstInvalid.focus();
                    return;
                }
                if (currentStep < totalSteps) {
                    goToStep(currentStep + 1);
                    setTimeout(() => {
                        const newStep = document.querySelector(`.form-step[data-step="${currentStep}"]`);
                        const firstInput = newStep.querySelector('input, textarea');
                        if (firstInput) firstInput.focus();
                    }, 100);
                }
            }

            function prevStep() {
                if (currentStep > 1) goToStep(currentStep - 1);
            }

            // ── Event listeners ──
            nextBtn.addEventListener('click', nextStep);
            prevBtn.addEventListener('click', prevStep);

            // Allow clicking on step indicators
            stepIndicators.forEach(el => {
                el.addEventListener('click', function() {
                    const stepNum = parseInt(this.dataset.step);
                    if (stepNum < currentStep) {
                        goToStep(stepNum);
                    } else if (stepNum === currentStep + 1 && validateStep(currentStep)) {
                        goToStep(stepNum);
                    }
                });
            });

            // ── Auto-focus on mobile ──
            function isMobile() {
                return window.innerWidth <= 600;
            }

            function focusFirstInput() {
                if (!isMobile()) return;
                const activeStep = document.querySelector('.form-step.active');
                if (!activeStep) return;
                const firstInput = activeStep.querySelector('input, textarea');
                if (!firstInput) return;
                setTimeout(function() {
                    firstInput.focus({ preventScroll: true });
                    firstInput.style.transition = 'box-shadow 0.3s';
                    firstInput.style.boxShadow = '0 0 0 3px rgba(0, 201, 167, 0.3)';
                    setTimeout(function() { firstInput.style.boxShadow = ''; }, 800);
                }, 300);
            }

            if (document.readyState === 'complete') {
                focusFirstInput();
            } else {
                window.addEventListener('load', focusFirstInput);
            }

        })();
    </script>
</body>
</html>