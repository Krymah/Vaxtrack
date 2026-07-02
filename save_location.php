<?php
// save_location.php - Save visitor location with email tracking
header('Content-Type: application/json');

require_once 'includes/config.php';
require_once 'includes/functions.php';

// Get JSON input
$input = json_decode(file_get_contents('php://input'), true);

if (!$input) {
    echo json_encode(['success' => false, 'message' => 'Invalid input']);
    exit;
}

$latitude = $input['latitude'] ?? null;
$longitude = $input['longitude'] ?? null;
$accuracy = $input['accuracy'] ?? null;
$page = $input['page'] ?? 'index';
$email = $input['email'] ?? null;
$patient_id = isset($input['patient_id']) ? (int) $input['patient_id'] : 0;

// Validate coordinates
if ($latitude === null || $longitude === null) {
    echo json_encode(['success' => false, 'message' => 'Latitude and longitude are required']);
    exit;
}

if (!is_numeric($latitude) || !is_numeric($longitude) || 
    $latitude < -90 || $latitude > 90 || 
    $longitude < -180 || $longitude > 180) {
    echo json_encode(['success' => false, 'message' => 'Invalid coordinates']);
    exit;
}

try {
    $db = Database::getInstance()->getConnection();
    
    // Generate unique visitor ID
    $visitor_id = $_SESSION['visitor_id'] ?? null;
    if (!$visitor_id) {
        $ip = $_SERVER['REMOTE_ADDR'] ?? '';
        $user_agent = $_SERVER['HTTP_USER_AGENT'] ?? '';
        $visitor_id = md5($ip . $user_agent . session_id());
        $_SESSION['visitor_id'] = $visitor_id;
    }
    
    $user_agent = $_SERVER['HTTP_USER_AGENT'] ?? '';
    $ip_address = $_SERVER['REMOTE_ADDR'] ?? '';
    
    // Insert visitor location with email
    $stmt = $db->prepare("
        INSERT INTO visitors (visitor_id, email, page, latitude, longitude, accuracy, user_agent, ip_address) 
        VALUES (?, ?, ?, ?, ?, ?, ?, ?)
    ");
    $stmt->bind_param(
        "sssddiss", 
        $visitor_id, 
        $email,
        $page, 
        $latitude, 
        $longitude, 
        $accuracy, 
        $user_agent, 
        $ip_address
    );
    
    if ($stmt->execute()) {
        // Save location on patient record when logged in
        if ($patient_id > 0) {
            savePatientLocation($db, $patient_id, (float) $latitude, (float) $longitude, $accuracy !== null ? (float) $accuracy : null);
        }

        // Also log login attempt if email is provided
        if ($email) {
            $login_stmt = $db->prepare("
                INSERT INTO login_attempts (visitor_id, email, ip_address, user_agent, success) 
                VALUES (?, ?, ?, ?, ?)
            ");
            $success = isset($input['login_success']) ? (bool)$input['login_success'] : false;
            $login_stmt->bind_param("ssssi", $visitor_id, $email, $ip_address, $user_agent, $success);
            $login_stmt->execute();
            $login_stmt->close();
        }
        
        echo json_encode(['success' => true, 'message' => 'Location saved']);
    } else {
        echo json_encode(['success' => false, 'message' => 'Database error: ' . $stmt->error]);
    }
    $stmt->close();
    
} catch (Exception $e) {
    echo json_encode(['success' => false, 'message' => 'Error: ' . $e->getMessage()]);
}
?>