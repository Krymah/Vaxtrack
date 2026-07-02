<?php
require_once '../includes/config.php';
require_once '../includes/db.php';
require_once '../includes/functions.php';

header('Content-Type: application/json');
header('Access-Control-Allow-Origin: *');
header('Access-Control-Allow-Methods: GET, POST, PUT, DELETE');
header('Access-Control-Allow-Headers: Content-Type');

$action = $_GET['action'] ?? '';
$response = ['success' => false, 'message' => 'Invalid action'];

try {
    $db = Database::getInstance()->getConnection();
    
    switch ($action) {
        // ==================== PATIENT MANAGEMENT ====================
        case 'get_patients':
            $search = $_GET['search'] ?? '';
            $sql = "SELECT p.*, 
                    GROUP_CONCAT(DISTINCT v.name) as vaccines 
                    FROM patients p 
                    LEFT JOIN patient_vaccines pv ON p.id = pv.patient_id 
                    LEFT JOIN vaccines v ON pv.vaccine_id = v.id";
            if ($search) {
                $sql .= " WHERE p.name LIKE '%$search%' OR p.phone LIKE '%$search%' OR p.email LIKE '%$search%'";
            }
            $sql .= " GROUP BY p.id ORDER BY p.created_at DESC";
            $result = $db->query($sql);
            $patients = $result->fetch_all(MYSQLI_ASSOC);
            $response = ['success' => true, 'patients' => $patients];
            break;
            
        case 'get_patient':
            $id = $_GET['id'] ?? 0;
            $stmt = $db->prepare("SELECT * FROM patients WHERE id = ?");
            $stmt->bind_param("i", $id);
            $stmt->execute();
            $patient = $stmt->get_result()->fetch_assoc();
            $response = ['success' => true, 'patient' => $patient];
            break;
            
        case 'save_patient':
            $data = $_POST;
            if (empty($data['id'])) {
                $success = addPatient($data);
                $response = ['success' => $success, 'message' => $success ? 'Patient added successfully' : 'Failed to add patient'];
            } else {
                $success = updatePatient($data['id'], $data);
                $response = ['success' => $success, 'message' => $success ? 'Patient updated successfully' : 'Failed to update patient'];
            }
            break;
            
        case 'delete_patient':
            $id = $_POST['id'] ?? 0;
            $success = deletePatient($id);
            $response = ['success' => $success, 'message' => $success ? 'Patient deleted successfully' : 'Failed to delete patient'];
            break;
            
        // ==================== VACCINE MANAGEMENT ====================
        case 'get_vaccines':
            $result = $db->query("SELECT * FROM vaccines ORDER BY name");
            $vaccines = $result->fetch_all(MYSQLI_ASSOC);
            $response = ['success' => true, 'vaccines' => $vaccines];
            break;
            
        case 'get_vaccine':
            $id = $_GET['id'] ?? 0;
            $stmt = $db->prepare("SELECT * FROM vaccines WHERE id = ?");
            $stmt->bind_param("i", $id);
            $stmt->execute();
            $vaccine = $stmt->get_result()->fetch_assoc();
            $response = ['success' => true, 'vaccine' => $vaccine];
            break;
            
        case 'save_vaccine':
            $data = json_decode(file_get_contents('php://input'), true);
            if (empty($data['id'])) {
                $stmt = $db->prepare("INSERT INTO vaccines (name, doses_required, stock, description) VALUES (?, ?, ?, ?)");
                $stmt->bind_param("siis", $data['name'], $data['doses_required'], $data['stock'], $data['description']);
                $success = $stmt->execute();
                $response = ['success' => $success, 'message' => $success ? 'Vaccine added' : 'Add failed'];
            } else {
                $stmt = $db->prepare("UPDATE vaccines SET name=?, doses_required=?, stock=?, description=? WHERE id=?");
                $stmt->bind_param("siisi", $data['name'], $data['doses_required'], $data['stock'], $data['description'], $data['id']);
                $success = $stmt->execute();
                $response = ['success' => $success, 'message' => $success ? 'Vaccine updated' : 'Update failed'];
            }
            break;
            
        case 'delete_vaccine':
            $data = json_decode(file_get_contents('php://input'), true);
            $id = $data['id'] ?? 0;
            $stmt = $db->prepare("DELETE FROM vaccines WHERE id = ?");
            $stmt->bind_param("i", $id);
            $success = $stmt->execute();
            $response = ['success' => $success, 'message' => $success ? 'Vaccine deleted' : 'Delete failed'];
            break;
            
        case 'update_vaccine_stock':
            $data = json_decode(file_get_contents('php://input'), true);
            $stmt = $db->prepare("UPDATE vaccines SET stock = stock + ? WHERE id = ?");
            $stmt->bind_param("ii", $data['quantity'], $data['id']);
            $success = $stmt->execute();
            $response = ['success' => $success, 'message' => $success ? 'Stock updated' : 'Update failed'];
            break;
            
        // ==================== SCHEDULE MANAGEMENT ====================
        case 'get_schedules':
            $date = $_GET['date'] ?? null;
            $sql = "SELECT s.*, p.name as patient_name, p.phone, p.email, v.name as vaccine_name 
                    FROM schedules s 
                    JOIN patients p ON s.patient_id = p.id 
                    JOIN vaccines v ON s.vaccine_id = v.id";
            if ($date) {
                $sql .= " WHERE s.schedule_date = '$date'";
            }
            $sql .= " ORDER BY s.schedule_date ASC";
            $result = $db->query($sql);
            $schedules = $result->fetch_all(MYSQLI_ASSOC);
            $response = ['success' => true, 'schedules' => $schedules];
            break;
            
        case 'get_schedule':
            $id = $_GET['id'] ?? 0;
            $stmt = $db->prepare("SELECT s.*, p.name as patient_name, v.name as vaccine_name 
                                  FROM schedules s 
                                  JOIN patients p ON s.patient_id = p.id 
                                  JOIN vaccines v ON s.vaccine_id = v.id 
                                  WHERE s.id = ?");
            $stmt->bind_param("i", $id);
            $stmt->execute();
            $schedule = $stmt->get_result()->fetch_assoc();
            $response = ['success' => true, 'schedule' => $schedule];
            break;
            
        case 'save_schedule':
            $data = json_decode(file_get_contents('php://input'), true);
            if (empty($data['id'])) {
                $stmt = $db->prepare("INSERT INTO schedules (patient_id, vaccine_id, dose_number, schedule_date, status) VALUES (?, ?, ?, ?, ?)");
                $stmt->bind_param("iiiss", $data['patient_id'], $data['vaccine_id'], $data['dose_number'], $data['schedule_date'], $data['status']);
                $success = $stmt->execute();
                $response = ['success' => $success, 'message' => $success ? 'Schedule added' : 'Add failed'];
            } else {
                $stmt = $db->prepare("UPDATE schedules SET patient_id=?, vaccine_id=?, dose_number=?, schedule_date=?, status=? WHERE id=?");
                $stmt->bind_param("iiissi", $data['patient_id'], $data['vaccine_id'], $data['dose_number'], $data['schedule_date'], $data['status'], $data['id']);
                $success = $stmt->execute();
                $response = ['success' => $success, 'message' => $success ? 'Schedule updated' : 'Update failed'];
            }
            break;
            
        case 'delete_schedule':
            $data = json_decode(file_get_contents('php://input'), true);
            $id = $data['id'] ?? 0;
            $stmt = $db->prepare("DELETE FROM schedules WHERE id = ?");
            $stmt->bind_param("i", $id);
            $success = $stmt->execute();
            $response = ['success' => $success, 'message' => $success ? 'Schedule deleted' : 'Delete failed'];
            break;
            
        case 'update_schedule_status':
            $data = json_decode(file_get_contents('php://input'), true);
            $stmt = $db->prepare("UPDATE schedules SET status = ? WHERE id = ?");
            $stmt->bind_param("si", $data['status'], $data['id']);
            $success = $stmt->execute();
            $response = ['success' => $success, 'message' => $success ? 'Status updated' : 'Update failed'];
            break;
            
        // ==================== REMINDERS ====================
        case 'send_reminder':
            $data = json_decode(file_get_contents('php://input'), true);
            $schedule_id = $data['schedule_id'] ?? 0;
            $success = sendReminder($schedule_id);
            $response = ['success' => $success, 'message' => $success ? 'Reminder sent successfully' : 'Failed to send reminder'];
            break;
            
        case 'get_reminders':
            $schedule_id = $_GET['schedule_id'] ?? 0;
            if ($schedule_id) {
                $stmt = $db->prepare("SELECT * FROM reminders WHERE schedule_id = ? ORDER BY sent_at DESC");
                $stmt->bind_param("i", $schedule_id);
                $stmt->execute();
                $reminders = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
            } else {
                $result = $db->query("SELECT r.*, s.patient_id, p.name as patient_name 
                                      FROM reminders r 
                                      JOIN schedules s ON r.schedule_id = s.id 
                                      JOIN patients p ON s.patient_id = p.id 
                                      ORDER BY r.sent_at DESC LIMIT 50");
                $reminders = $result->fetch_all(MYSQLI_ASSOC);
            }
            $response = ['success' => true, 'reminders' => $reminders];
            break;
            
        case 'send_bulk_reminders':
            $result = $db->query("SELECT id FROM schedules WHERE schedule_date = CURDATE() AND status = 'scheduled' AND reminder_sent = FALSE");
            $schedules = $result->fetch_all(MYSQLI_ASSOC);
            $sent = 0;
            foreach ($schedules as $schedule) {
                if (sendReminder($schedule['id'])) {
                    $sent++;
                }
            }
            $response = ['success' => true, 'message' => "Sent $sent reminders", 'total' => count($schedules)];
            break;
            
        // ==================== REPORTS & STATISTICS ====================
        case 'dashboard_stats':
            $stats = [];
            
            // Total patients
            $result = $db->query("SELECT COUNT(*) as total FROM patients");
            $stats['total_patients'] = $result->fetch_assoc()['total'];
            
            // Total vaccine doses in stock
            $result = $db->query("SELECT SUM(stock) as total FROM vaccines");
            $stats['total_doses'] = $result->fetch_assoc()['total'] ?? 0;
            
            // Upcoming appointments (next 7 days)
            $result = $db->query("SELECT COUNT(*) as upcoming FROM schedules WHERE schedule_date BETWEEN CURDATE() AND DATE_ADD(CURDATE(), INTERVAL 7 DAY) AND status = 'scheduled'");
            $stats['upcoming'] = $result->fetch_assoc()['upcoming'];
            
            // Coverage rate (fully vaccinated patients)
            $result = $db->query("SELECT COUNT(DISTINCT p.id) as total, 
                                  COUNT(DISTINCT CASE WHEN pv.status = 'completed' THEN p.id END) as fully 
                                  FROM patients p 
                                  LEFT JOIN patient_vaccines pv ON p.id = pv.patient_id");
            $row = $result->fetch_assoc();
            $stats['coverage_rate'] = $row['total'] > 0 ? round(($row['fully'] / $row['total']) * 100, 2) : 0;
            
            // Recent patients
            $recent = $db->query("SELECT p.*, v.name as vaccine_name, pv.status 
                                  FROM patients p 
                                  LEFT JOIN patient_vaccines pv ON p.id = pv.patient_id 
                                  LEFT JOIN vaccines v ON pv.vaccine_id = v.id 
                                  GROUP BY p.id ORDER BY p.created_at DESC LIMIT 5");
            $stats['recent_patients'] = $recent->fetch_all(MYSQLI_ASSOC);
            
            $response = ['success' => true, 'stats' => $stats];
            break;
            
        case 'coverage_report':
            $result = $db->query("
                SELECT 
                    COUNT(DISTINCT p.id) as total_patients,
                    COUNT(DISTINCT CASE WHEN pv.status = 'completed' THEN p.id END) as fully_vaccinated,
                    COUNT(DISTINCT CASE WHEN pv.status = 'partial' THEN p.id END) as partial,
                    COUNT(DISTINCT CASE WHEN pv.status = 'pending' THEN p.id END) as pending
                FROM patients p
                LEFT JOIN patient_vaccines pv ON p.id = pv.patient_id
            ");
            $report = $result->fetch_assoc();
            $report['coverage_percent'] = $report['total_patients'] > 0 
                ? round(($report['fully_vaccinated'] / $report['total_patients']) * 100, 2) 
                : 0;
            
            // Vaccine-wise coverage
            $vaccine_stats = $db->query("
                SELECT v.name, 
                       COUNT(DISTINCT pv.patient_id) as patients_vaccinated,
                       v.doses_required
                FROM vaccines v
                LEFT JOIN patient_vaccines pv ON v.id = pv.vaccine_id AND pv.status = 'completed'
                GROUP BY v.id
            ");
            $report['vaccine_breakdown'] = $vaccine_stats->fetch_all(MYSQLI_ASSOC);
            
            $response = ['success' => true, 'report' => $report];
            break;
            
        // ==================== PATIENT PORTAL ====================
        case 'patient_status':
            $search = $_GET['search'] ?? '';
            
            if (empty($search)) {
                $response = ['success' => false, 'message' => 'Please provide phone number or email'];
                break;
            }
            
            $stmt = $db->prepare("SELECT * FROM patients WHERE phone = ? OR email = ?");
            $stmt->bind_param("ss", $search, $search);
            $stmt->execute();
            $patient = $stmt->get_result()->fetch_assoc();
            
            if ($patient) {
                $vaccine_stmt = $db->prepare("
                    SELECT pv.*, v.name as vaccine_name, v.doses_required 
                    FROM patient_vaccines pv 
                    JOIN vaccines v ON pv.vaccine_id = v.id 
                    WHERE pv.patient_id = ?
                    ORDER BY pv.dose_number
                ");
                $vaccine_stmt->bind_param("i", $patient['id']);
                $vaccine_stmt->execute();
                $vaccines = $vaccine_stmt->get_result()->fetch_all(MYSQLI_ASSOC);
                
                // Get upcoming schedules
                $schedule_stmt = $db->prepare("
                    SELECT s.*, v.name as vaccine_name 
                    FROM schedules s 
                    JOIN vaccines v ON s.vaccine_id = v.id 
                    WHERE s.patient_id = ? AND s.schedule_date >= CURDATE() AND s.status = 'scheduled'
                    ORDER BY s.schedule_date ASC LIMIT 3
                ");
                $schedule_stmt->bind_param("i", $patient['id']);
                $schedule_stmt->execute();
                $upcoming = $schedule_stmt->get_result()->fetch_all(MYSQLI_ASSOC);
                
                $response = ['success' => true, 'patient' => $patient, 'vaccines' => $vaccines, 'upcoming' => $upcoming];
            } else {
                $response = ['success' => false, 'message' => 'Patient not found with that phone number or email'];
            }
            break;
            
        case 'register_patient':
            $data = json_decode(file_get_contents('php://input'), true);
            
            // Validate required fields
            if (empty($data['name']) || empty($data['email']) || empty($data['phone']) || empty($data['password'])) {
                $response = ['success' => false, 'message' => 'Please fill in all required fields'];
                break;
            }
            
            // Check if email exists
            $check = $db->prepare("SELECT id FROM users WHERE username = ?");
            $check->bind_param("s", $data['email']);
            $check->execute();
            
            if ($check->get_result()->num_rows > 0) {
                $response = ['success' => false, 'message' => 'Email already registered'];
                break;
            }
            
            // Check if phone exists
            $check_phone = $db->prepare("SELECT id FROM patients WHERE phone = ?");
            $check_phone->bind_param("s", $data['phone']);
            $check_phone->execute();
            
            if ($check_phone->get_result()->num_rows > 0) {
                $response = ['success' => false, 'message' => 'Phone number already registered'];
                break;
            }
            
            // Create user account
            $hashed_password = password_hash($data['password'], PASSWORD_BCRYPT);
            $user_stmt = $db->prepare("INSERT INTO users (username, password, role, status) VALUES (?, ?, 'patient', 'active')");
            $user_stmt->bind_param("ss", $data['email'], $hashed_password);
            
            if ($user_stmt->execute()) {
                $user_id = $db->insert_id;
                
                // Create patient record - FIXED: removed space in bind_param
                $patient_stmt = $db->prepare("INSERT INTO patients (user_id, name, age, phone, email, address) VALUES (?, ?, ?, ?, ?, ?)");
                // Correct bind_param types: i = integer, s = string (6 parameters total: 1 integer + 5 strings)
                $patient_stmt->bind_param("isssss", $user_id, $data['name'], $data['age'], $data['phone'], $data['email'], $data['address']);
                
                if ($patient_stmt->execute()) {
                    $response = ['success' => true, 'message' => 'Account created successfully', 'patient_id' => $db->insert_id];
                } else {
                    $response = ['success' => false, 'message' => 'Failed to create patient record: ' . $db->error];
                    // Rollback user creation
                    $db->query("DELETE FROM users WHERE id = $user_id");
                }
            } else {
                $response = ['success' => false, 'message' => 'Failed to create user account: ' . $db->error];
            }
            break;
            
        // ==================== USER MANAGEMENT (ADMIN) ====================
        case 'get_users':
            $result = $db->query("
                SELECT u.*, p.name, p.phone, p.email as patient_email, p.age, p.address 
                FROM users u 
                LEFT JOIN patients p ON u.id = p.user_id 
                WHERE u.role != 'admin' OR u.role IS NULL
                ORDER BY u.created_at DESC
            ");
            $users = $result->fetch_all(MYSQLI_ASSOC);
            $response = ['success' => true, 'users' => $users];
            break;
            
        case 'get_user':
            $id = $_GET['id'] ?? 0;
            $user_stmt = $db->prepare("SELECT * FROM users WHERE id = ?");
            $user_stmt->bind_param("i", $id);
            $user_stmt->execute();
            $user = $user_stmt->get_result()->fetch_assoc();
            
            $patient_stmt = $db->prepare("SELECT * FROM patients WHERE user_id = ?");
            $patient_stmt->bind_param("i", $id);
            $patient_stmt->execute();
            $patient = $patient_stmt->get_result()->fetch_assoc();
            
            $response = ['success' => true, 'user' => $user, 'patient' => $patient];
            break;
            
        case 'toggle_user_status':
            $data = json_decode(file_get_contents('php://input'), true);
            $new_status = $data['status'] === 'active' ? 'inactive' : 'active';
            $stmt = $db->prepare("UPDATE users SET status = ? WHERE id = ?");
            $stmt->bind_param("si", $new_status, $data['user_id']);
            $success = $stmt->execute();
            $response = ['success' => $success, 'message' => $success ? 'Status updated' : 'Update failed'];
            break;
            
        case 'delete_user':
            $data = json_decode(file_get_contents('php://input'), true);
            $id = $data['id'] ?? 0;
            
            // First delete patient record if exists
            $patient_stmt = $db->prepare("DELETE FROM patients WHERE user_id = ?");
            $patient_stmt->bind_param("i", $id);
            $patient_stmt->execute();
            
            // Then delete user
            $stmt = $db->prepare("DELETE FROM users WHERE id = ? AND role != 'admin'");
            $stmt->bind_param("i", $id);
            $success = $stmt->execute();
            $response = ['success' => $success, 'message' => $success ? 'User deleted' : 'Delete failed'];
            break;
            
        case 'reset_user_password':
            $data = json_decode(file_get_contents('php://input'), true);
            $new_password = password_hash('password123', PASSWORD_BCRYPT);
            $stmt = $db->prepare("UPDATE users SET password = ? WHERE id = ?");
            $stmt->bind_param("si", $new_password, $data['user_id']);
            $success = $stmt->execute();
            $response = ['success' => $success, 'message' => $success ? 'Password reset to: password123' : 'Reset failed'];
            break;
            
        // ==================== PATIENT VACCINE RECORDS ====================
        case 'get_patient_vaccines':
            $patient_id = $_GET['patient_id'] ?? 0;
            $stmt = $db->prepare("
                SELECT pv.*, v.name as vaccine_name, v.doses_required 
                FROM patient_vaccines pv 
                JOIN vaccines v ON pv.vaccine_id = v.id 
                WHERE pv.patient_id = ?
                ORDER BY pv.dose_number
            ");
            $stmt->bind_param("i", $patient_id);
            $stmt->execute();
            $vaccines = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
            $response = ['success' => true, 'vaccines' => $vaccines];
            break;
            
        case 'save_patient_vaccine':
            $data = json_decode(file_get_contents('php://input'), true);
            $stmt = $db->prepare("INSERT INTO patient_vaccines (patient_id, vaccine_id, dose_number, administered_date, next_dose_date, status) VALUES (?, ?, ?, ?, ?, ?)");
            $stmt->bind_param("iiisss", $data['patient_id'], $data['vaccine_id'], $data['dose_number'], $data['administered_date'], $data['next_dose_date'], $data['status']);
            $success = $stmt->execute();
            $response = ['success' => $success, 'message' => $success ? 'Vaccine record added' : 'Add failed'];
            break;
            
        case 'update_patient_vaccine':
            $data = json_decode(file_get_contents('php://input'), true);
            $stmt = $db->prepare("UPDATE patient_vaccines SET status = ?, administered_date = ?, next_dose_date = ? WHERE id = ?");
            $stmt->bind_param("sssi", $data['status'], $data['administered_date'], $data['next_dose_date'], $data['id']);
            $success = $stmt->execute();
            $response = ['success' => $success, 'message' => $success ? 'Vaccine record updated' : 'Update failed'];
            break;
            
        // ==================== EXPORT REPORTS ====================
        case 'export_patients_csv':
            $result = $db->query("SELECT id, name, age, phone, email, address, created_at FROM patients ORDER BY created_at DESC");
            $patients = $result->fetch_all(MYSQLI_ASSOC);
            
            header('Content-Type: text/csv');
            header('Content-Disposition: attachment; filename="patients_' . date('Y-m-d') . '.csv"');
            
            $output = fopen('php://output', 'w');
            fputcsv($output, ['ID', 'Name', 'Age', 'Phone', 'Email', 'Address', 'Registered Date']);
            
            foreach ($patients as $patient) {
                fputcsv($output, $patient);
            }
            fclose($output);
            exit;
            break;
            
        default:
            $response = ['success' => false, 'message' => 'Unknown action: ' . $action];
            break;
    }
    
} catch (Exception $e) {
    debugLog("API Error: " . $e->getMessage(), 'error');
    $response = ['success' => false, 'message' => 'Server error: ' . $e->getMessage()];
}

echo json_encode($response);
?>