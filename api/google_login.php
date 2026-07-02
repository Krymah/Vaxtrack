<?php
header('Content-Type: application/json');
header('Cache-Control: no-store, no-cache, must-revalidate');

require_once '../includes/config.php';
require_once '../includes/functions.php';
require_once '../includes/google_auth.php';

function googleLoginOut(array $payload, int $code = 200): void
{
    http_response_code($code);
    echo json_encode($payload);
    exit;
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    googleLoginOut(['success' => false, 'message' => 'Invalid request method.'], 405);
}

$raw = file_get_contents('php://input');
$data = json_decode($raw, true);
$credential = trim($data['credential'] ?? '');

if ($credential === '') {
    googleLoginOut(['success' => false, 'message' => 'Missing Google sign-in token.'], 400);
}

$googleUser = verifyGoogleIdToken($credential);
if (!$googleUser) {
    googleLoginOut(['success' => false, 'message' => 'Google sign-in could not be verified. Please try again.'], 401);
}

try {
    $db = Database::getInstance()->getConnection();
    $email = $googleUser['email'];

    $stmt = $db->prepare('SELECT * FROM patients WHERE LOWER(email) = ? LIMIT 1');
    $stmt->bind_param('s', $email);
    $stmt->execute();
    $patient = $stmt->get_result()->fetch_assoc();
    $stmt->close();

    if (!$patient) {
        googleLoginOut([
            'success' => false,
            'message' => 'No VaxTrack account found for this Google email. Please register first using the same email address.',
        ], 404);
    }

    $update = $db->prepare('UPDATE patients SET last_login = NOW(), login_count = login_count + 1 WHERE id = ?');
    $update->bind_param('i', $patient['id']);
    $update->execute();
    $update->close();

    $_SESSION['login_attempts'] = 0;
    $_SESSION['login_blocked_until'] = 0;
    $_SESSION['patient_logged_in'] = true;
    $_SESSION['patient_id'] = $patient['id'];
    $_SESSION['patient_name'] = $patient['name'];
    $_SESSION['patient_data'] = $patient;
    $_SESSION['login_email'] = $email;
    $_SESSION['login_method'] = 'google';

    googleLoginOut([
        'success' => true,
        'message' => 'Signed in with Google successfully.',
        'redirect' => '../patient/dashboard.php',
    ]);
} catch (Exception $e) {
    debugLog('Google login error: ' . $e->getMessage(), 'error');
    googleLoginOut(['success' => false, 'message' => 'An error occurred during sign-in. Please try again.'], 500);
}
