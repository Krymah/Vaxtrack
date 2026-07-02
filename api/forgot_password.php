<?php
header('Content-Type: application/json');
header('Cache-Control: no-store, no-cache, must-revalidate');

require_once '../includes/config.php';
require_once '../includes/functions.php';

$db = Database::getInstance()->getConnection();

function jsonOut(array $payload, int $code = 200): void
{
    http_response_code($code);
    echo json_encode($payload);
    exit;
}

function ensureResetTable(mysqli $db): void
{
    $db->query("
        CREATE TABLE IF NOT EXISTS password_reset_tokens (
            id INT AUTO_INCREMENT PRIMARY KEY,
            patient_id INT NOT NULL,
            email VARCHAR(100) NOT NULL,
            otp_code VARCHAR(6) NOT NULL,
            verified TINYINT(1) DEFAULT 0,
            expires_at DATETIME NOT NULL,
            created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
            INDEX idx_email (email),
            INDEX idx_expires (expires_at)
        )
    ");
}

function readBody(): array
{
    $raw = file_get_contents('php://input');
    $data = json_decode($raw, true);
    return is_array($data) ? $data : array_merge($_POST, $_GET);
}

ensureResetTable($db);

$action = $_GET['action'] ?? '';
$data = readBody();
if (empty($action) && isset($data['action'])) {
    $action = $data['action'];
}

switch ($action) {
    case 'send_otp':
        $email = strtolower(trim($data['email'] ?? ''));
        if ($email === '' || !filter_var($email, FILTER_VALIDATE_EMAIL)) {
            jsonOut(['success' => false, 'message' => 'Please enter a valid email address.'], 400);
        }

        $stmt = $db->prepare('SELECT id, name, email FROM patients WHERE LOWER(email) = ? LIMIT 1');
        $stmt->bind_param('s', $email);
        $stmt->execute();
        $patient = $stmt->get_result()->fetch_assoc();

        if (!$patient) {
            jsonOut([
                'success' => false,
                'message' => "This Email isn't part of our System, Please use the registered one",
            ], 404);
        }

        $otp = str_pad((string) random_int(0, 999999), 6, '0', STR_PAD_LEFT);
        $expires = date('Y-m-d H:i:s', time() + 600);

        $del = $db->prepare('DELETE FROM password_reset_tokens WHERE patient_id = ? OR email = ?');
        $del->bind_param('is', $patient['id'], $email);
        $del->execute();

        $ins = $db->prepare('INSERT INTO password_reset_tokens (patient_id, email, otp_code, verified, expires_at) VALUES (?, ?, ?, 0, ?)');
        $ins->bind_param('isss', $patient['id'], $email, $otp, $expires);
        if (!$ins->execute()) {
            jsonOut(['success' => false, 'message' => 'Could not create reset request. Please try again.'], 500);
        }

        require_once __DIR__ . '/../includes/mailer.php';

        $sent = sendOtpEmail($patient['email'], $patient['name'], $otp);

        if (!$sent) {
            $mailErr = mailerLastError();
            if ($mailErr !== '') {
                debugLog('Forgot password email failed: ' . $mailErr, 'error');
            }
            jsonOut(['success' => false, 'message' => 'Could not send verification email. Please try again later.'], 500);
        }

        jsonOut([
            'success' => true,
            'message' => 'A 6-digit verification code was sent to ' . $patient['email'] . '. Please check your inbox and spam folder.',
            'email' => $patient['email'],
        ]);
        break;

    case 'verify_otp':
        $email = strtolower(trim($data['email'] ?? ''));
        $otp = trim($data['otp'] ?? '');

        if ($email === '' || !preg_match('/^\d{6}$/', $otp)) {
            jsonOut(['success' => false, 'message' => 'Please enter the 6-digit code.'], 400);
        }

        $stmt = $db->prepare("
            SELECT id, patient_id FROM password_reset_tokens
            WHERE LOWER(email) = ? AND otp_code = ? AND verified = 0 AND expires_at > NOW()
            ORDER BY created_at DESC LIMIT 1
        ");
        $stmt->bind_param('ss', $email, $otp);
        $stmt->execute();
        $token = $stmt->get_result()->fetch_assoc();

        if (!$token) {
            jsonOut(['success' => false, 'message' => 'Invalid or expired verification code.'], 400);
        }

        $upd = $db->prepare('UPDATE password_reset_tokens SET verified = 1 WHERE id = ?');
        $upd->bind_param('i', $token['id']);
        $upd->execute();

        jsonOut(['success' => true, 'message' => 'Code verified. You may now set a new password.']);
        break;

    case 'reset_password':
        $email = strtolower(trim($data['email'] ?? ''));
        $otp = trim($data['otp'] ?? '');
        $password = $data['password'] ?? '';
        $confirm = $data['confirm_password'] ?? '';

        if ($email === '' || !preg_match('/^\d{6}$/', $otp)) {
            jsonOut(['success' => false, 'message' => 'Invalid reset session. Please start again.'], 400);
        }
        if (strlen($password) < 6) {
            jsonOut(['success' => false, 'message' => 'Password must be at least 6 characters.'], 400);
        }
        if ($password !== $confirm) {
            jsonOut(['success' => false, 'message' => 'Passwords do not match.'], 400);
        }

        $stmt = $db->prepare("
            SELECT prt.id, prt.patient_id FROM password_reset_tokens prt
            WHERE LOWER(prt.email) = ? AND prt.otp_code = ? AND prt.verified = 1 AND prt.expires_at > NOW()
            ORDER BY prt.created_at DESC LIMIT 1
        ");
        $stmt->bind_param('ss', $email, $otp);
        $stmt->execute();
        $token = $stmt->get_result()->fetch_assoc();

        if (!$token) {
            jsonOut(['success' => false, 'message' => 'Reset session expired. Please request a new code.'], 400);
        }

        $hash = password_hash($password, PASSWORD_DEFAULT);
        $upd = $db->prepare('UPDATE patients SET password = ? WHERE id = ?');
        $upd->bind_param('si', $hash, $token['patient_id']);
        if (!$upd->execute()) {
            jsonOut(['success' => false, 'message' => 'Failed to update password.'], 500);
        }

        $del = $db->prepare('DELETE FROM password_reset_tokens WHERE patient_id = ?');
        $del->bind_param('i', $token['patient_id']);
        $del->execute();

        jsonOut(['success' => true, 'message' => 'Password updated successfully. You can now sign in.']);
        break;

    default:
        jsonOut(['success' => false, 'message' => 'Invalid action'], 400);
}
