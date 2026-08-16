<?php
require_once 'db.php';

// ==================== VISITOR TRACKING FUNCTIONS ====================

/**
 * Save visitor location to database
 */
function saveVisitorLocation($latitude, $longitude, $accuracy = null, $page = 'index') {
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
    
    $stmt = $db->prepare("
        INSERT INTO visitors (visitor_id, page, latitude, longitude, accuracy, user_agent, ip_address) 
        VALUES (?, ?, ?, ?, ?, ?, ?)
    ");
    $stmt->bind_param(
        "ssddiss", 
        $visitor_id, 
        $page, 
        $latitude, 
        $longitude, 
        $accuracy, 
        $user_agent, 
        $ip_address
    );
    
    return $stmt->execute();
}

/**
 * Get all visitor locations for monitoring
 */
function getVisitorLocations($limit = 500) {
    $db = Database::getInstance()->getConnection();
    $stmt = $db->prepare("
        SELECT id, visitor_id, page, latitude, longitude, accuracy, 
               user_agent, ip_address, visited_at 
        FROM visitors 
        ORDER BY visited_at DESC 
        LIMIT ?
    ");
    $stmt->bind_param("i", $limit);
    $stmt->execute();
    return $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
}

/**
 * Get visitor statistics
 */
function getVisitorStats() {
    $db = Database::getInstance()->getConnection();
    $stats = [];
    
    // Total visitors
    $result = $db->query("SELECT COUNT(DISTINCT visitor_id) as total FROM visitors");
    $stats['total_visitors'] = $result->fetch_assoc()['total'] ?? 0;
    
    // Total visits
    $result = $db->query("SELECT COUNT(*) as total FROM visitors");
    $stats['total_visits'] = $result->fetch_assoc()['total'] ?? 0;
    
    // Visitors by page
    $result = $db->query("
        SELECT page, COUNT(*) as count 
        FROM visitors 
        GROUP BY page
    ");
    $stats['by_page'] = $result->fetch_all(MYSQLI_ASSOC);
    
    // Recent visitors (last 24 hours)
    $result = $db->query("
        SELECT COUNT(DISTINCT visitor_id) as recent 
        FROM visitors 
        WHERE visited_at >= DATE_SUB(NOW(), INTERVAL 24 HOUR)
    ");
    $stats['recent_24h'] = $result->fetch_assoc()['recent'] ?? 0;
    
    return $stats;
}

/**
 * Get visitors by location (cluster for map)
 */
function getVisitorsByLocation() {
    $db = Database::getInstance()->getConnection();
    $result = $db->query("
        SELECT 
            latitude, 
            longitude, 
            COUNT(*) as count,
            GROUP_CONCAT(DISTINCT page) as pages
        FROM visitors 
        GROUP BY latitude, longitude
        ORDER BY count DESC
    ");
    return $result->fetch_all(MYSQLI_ASSOC);
}

// ==================== PATIENT FUNCTIONS ====================

function getPatients($search = '') {
    $db = Database::getInstance()->getConnection();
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
    return $result->fetch_all(MYSQLI_ASSOC);
}

function getPatient($id) {
    $db = Database::getInstance()->getConnection();
    $stmt = $db->prepare("SELECT * FROM patients WHERE id = ?");
    $stmt->bind_param("i", $id);
    $stmt->execute();
    return $stmt->get_result()->fetch_assoc();
}

function addPatient($data) {
    $db = Database::getInstance()->getConnection();
    $stmt = $db->prepare("INSERT INTO patients (name, age, phone, email, address) VALUES (?, ?, ?, ?, ?)");
    $stmt->bind_param("sisss", $data['name'], $data['age'], $data['phone'], $data['email'], $data['address']);
    return $stmt->execute();
}

function updatePatient($id, $data) {
    $db = Database::getInstance()->getConnection();
    $stmt = $db->prepare("UPDATE patients SET name=?, age=?, phone=?, email=?, address=? WHERE id=?");
    $stmt->bind_param("sisssi", $data['name'], $data['age'], $data['phone'], $data['email'], $data['address'], $id);
    return $stmt->execute();
}

function deletePatient($id) {
    $db = Database::getInstance()->getConnection();
    $stmt = $db->prepare("DELETE FROM patients WHERE id=?");
    $stmt->bind_param("i", $id);
    return $stmt->execute();
}

// ==================== VACCINE FUNCTIONS ====================

function getVaccines() {
    $db = Database::getInstance()->getConnection();
    $result = $db->query("SELECT * FROM vaccines ORDER BY name");
    return $result->fetch_all(MYSQLI_ASSOC);
}

function getVaccine($id) {
    $db = Database::getInstance()->getConnection();
    $stmt = $db->prepare("SELECT * FROM vaccines WHERE id = ?");
    $stmt->bind_param("i", $id);
    $stmt->execute();
    return $stmt->get_result()->fetch_assoc();
}

function addVaccine($data) {
    $db = Database::getInstance()->getConnection();
    $stmt = $db->prepare("INSERT INTO vaccines (name, doses_required, stock, description) VALUES (?, ?, ?, ?)");
    $stmt->bind_param("siis", $data['name'], $data['doses_required'], $data['stock'], $data['description']);
    return $stmt->execute();
}

function updateVaccine($id, $data) {
    $db = Database::getInstance()->getConnection();
    $stmt = $db->prepare("UPDATE vaccines SET name=?, doses_required=?, stock=?, description=? WHERE id=?");
    $stmt->bind_param("siisi", $data['name'], $data['doses_required'], $data['stock'], $data['description'], $id);
    return $stmt->execute();
}

function deleteVaccine($id) {
    $db = Database::getInstance()->getConnection();
    $stmt = $db->prepare("DELETE FROM vaccines WHERE id=?");
    $stmt->bind_param("i", $id);
    return $stmt->execute();
}

function updateVaccineStock($id, $quantity) {
    $db = Database::getInstance()->getConnection();
    $stmt = $db->prepare("UPDATE vaccines SET stock = stock + ? WHERE id = ?");
    $stmt->bind_param("ii", $quantity, $id);
    return $stmt->execute();
}

function getLowStockVaccines($threshold = 100) {
    $db = Database::getInstance()->getConnection();
    $stmt = $db->prepare("SELECT * FROM vaccines WHERE stock <= ? ORDER BY stock ASC");
    $stmt->bind_param("i", $threshold);
    $stmt->execute();
    return $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
}

// ==================== SCHEDULE FUNCTIONS ====================

function getSchedules($date = null) {
    $db = Database::getInstance()->getConnection();
    $sql = "SELECT s.*, p.name as patient_name, p.phone, p.email, v.name as vaccine_name 
            FROM schedules s 
            JOIN patients p ON s.patient_id = p.id 
            JOIN vaccines v ON s.vaccine_id = v.id";
    if ($date) {
        $sql .= " WHERE s.schedule_date = '$date'";
    }
    $sql .= " ORDER BY s.schedule_date ASC";
    $result = $db->query($sql);
    return $result->fetch_all(MYSQLI_ASSOC);
}

function getSchedule($id) {
    $db = Database::getInstance()->getConnection();
    $stmt = $db->prepare("SELECT s.*, p.name as patient_name, p.phone, p.email, v.name as vaccine_name 
                          FROM schedules s 
                          JOIN patients p ON s.patient_id = p.id 
                          JOIN vaccines v ON s.vaccine_id = v.id 
                          WHERE s.id = ?");
    $stmt->bind_param("i", $id);
    $stmt->execute();
    return $stmt->get_result()->fetch_assoc();
}

function addSchedule($data) {
    $db = Database::getInstance()->getConnection();
    $stmt = $db->prepare("INSERT INTO schedules (patient_id, vaccine_id, dose_number, schedule_date, status) VALUES (?, ?, ?, ?, ?)");
    $stmt->bind_param("iiiss", $data['patient_id'], $data['vaccine_id'], $data['dose_number'], $data['schedule_date'], $data['status']);
    return $stmt->execute();
}

function updateSchedule($id, $data) {
    $db = Database::getInstance()->getConnection();
    $stmt = $db->prepare("UPDATE schedules SET patient_id=?, vaccine_id=?, dose_number=?, schedule_date=?, status=? WHERE id=?");
    $stmt->bind_param("iiissi", $data['patient_id'], $data['vaccine_id'], $data['dose_number'], $data['schedule_date'], $data['status'], $id);
    return $stmt->execute();
}

function deleteSchedule($id) {
    $db = Database::getInstance()->getConnection();
    $stmt = $db->prepare("DELETE FROM schedules WHERE id=?");
    $stmt->bind_param("i", $id);
    return $stmt->execute();
}

function updateScheduleStatus($id, $status) {
    $db = Database::getInstance()->getConnection();
    $stmt = $db->prepare("UPDATE schedules SET status = ? WHERE id = ?");
    $stmt->bind_param("si", $status, $id);
    return $stmt->execute();
}

function getUpcomingSchedules($days = 7) {
    $db = Database::getInstance()->getConnection();
    $stmt = $db->prepare("
        SELECT s.*, p.name as patient_name, p.phone, p.email, v.name as vaccine_name 
        FROM schedules s 
        JOIN patients p ON s.patient_id = p.id 
        JOIN vaccines v ON s.vaccine_id = v.id 
        WHERE s.schedule_date BETWEEN CURDATE() AND DATE_ADD(CURDATE(), INTERVAL ? DAY) 
        AND s.status = 'scheduled'
        ORDER BY s.schedule_date ASC
    ");
    $stmt->bind_param("i", $days);
    $stmt->execute();
    return $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
}

// ==================== REMINDER FUNCTIONS ====================

function sendReminder($schedule_id) {
    // Get schedule details
    $db = Database::getInstance()->getConnection();
    $stmt = $db->prepare("
        SELECT s.*, p.name as patient_name, p.phone, p.email, p.age, v.name as vaccine_name 
        FROM schedules s 
        JOIN patients p ON s.patient_id = p.id 
        JOIN vaccines v ON s.vaccine_id = v.id 
        WHERE s.id = ?
    ");
    $stmt->bind_param("i", $schedule_id);
    $stmt->execute();
    $schedule = $stmt->get_result()->fetch_assoc();
    
    if (!$schedule) return false;
    
    $emailSent = false;
    $smsSent = false;
    
    // Send email if configured
    if (ENABLE_EMAIL && !empty($schedule['email'])) {
        $subject = "Vaccination Reminder - VaxTrack";
        $htmlMessage = "
            <html>
            <head><title>Vaccination Reminder</title></head>
            <body>
                <h3>Dear {$schedule['patient_name']},</h3>
                <p>This is a friendly reminder about your upcoming vaccination:</p>
                <table border='0' cellpadding='10'>
                    <tr><td><strong>Vaccine:</strong></td><td>{$schedule['vaccine_name']}</td></tr>
                    <tr><td><strong>Dose Number:</strong></td><td>{$schedule['dose_number']}</td></tr>
                    <tr><td><strong>Scheduled Date:</strong></td><td>{$schedule['schedule_date']}</td></tr>
                </table>
                <p>Please bring your vaccination card and arrive on time.</p>
                <br>
                <p>Thank you,<br>VaxTrack System</p>
            </body>
            </html>
        ";
        $emailSent = sendEmail($schedule['email'], $subject, $htmlMessage);
    }
    
    // Send SMS if configured
    if (ENABLE_SMS && !empty($schedule['phone'])) {
        $smsMessage = "VaxTrack: {$schedule['patient_name']}, your {$schedule['vaccine_name']} vaccine (Dose {$schedule['dose_number']}) is on {$schedule['schedule_date']}.";
        $smsSent = sendSMS($schedule['phone'], $smsMessage);
    }
    
    // Log reminder
    $log_stmt = $db->prepare("INSERT INTO reminders (schedule_id, type, status) VALUES (?, 'email', ?)");
    $status = ($emailSent || $smsSent) ? 'sent' : 'failed';
    $log_stmt->bind_param("is", $schedule_id, $status);
    $log_stmt->execute();
    
    // Update reminder sent flag
    $update_stmt = $db->prepare("UPDATE schedules SET reminder_sent = TRUE WHERE id = ?");
    $update_stmt->bind_param("i", $schedule_id);
    $update_stmt->execute();
    
    return ($emailSent || $smsSent);
}

function sendBulkReminders() {
    $db = Database::getInstance()->getConnection();
    $result = $db->query("SELECT id FROM schedules WHERE schedule_date = CURDATE() AND status = 'scheduled' AND reminder_sent = FALSE");
    $schedules = $result->fetch_all(MYSQLI_ASSOC);
    $sent = 0;
    foreach ($schedules as $schedule) {
        if (sendReminder($schedule['id'])) {
            $sent++;
        }
    }
    return ['sent' => $sent, 'total' => count($schedules)];
}

function getReminders($schedule_id = null) {
    $db = Database::getInstance()->getConnection();
    if ($schedule_id) {
        $stmt = $db->prepare("SELECT * FROM reminders WHERE schedule_id = ? ORDER BY sent_at DESC");
        $stmt->bind_param("i", $schedule_id);
        $stmt->execute();
        return $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
    } else {
        $result = $db->query("
            SELECT r.*, s.patient_id, p.name as patient_name, v.name as vaccine_name
            FROM reminders r 
            JOIN schedules s ON r.schedule_id = s.id 
            JOIN patients p ON s.patient_id = p.id
            JOIN vaccines v ON s.vaccine_id = v.id
            ORDER BY r.sent_at DESC LIMIT 50
        ");
        return $result->fetch_all(MYSQLI_ASSOC);
    }
}

// ==================== DASHBOARD & REPORT FUNCTIONS ====================

function getDashboardStats() {
    $db = Database::getInstance()->getConnection();
    $stats = [];
    
    // Total patients
    $result = $db->query("SELECT COUNT(*) as total FROM patients");
    $stats['total_patients'] = $result->fetch_assoc()['total'];
    
    // Total vaccine doses in stock
    $result = $db->query("SELECT SUM(stock) as total FROM vaccines");
    $stats['total_doses'] = $result->fetch_assoc()['total'] ?? 0;
    
    // Upcoming appointments (next 7 days)
    $result = $db->query("SELECT COUNT(*) as upcoming FROM schedules WHERE schedule_date >= CURDATE() AND schedule_date <= DATE_ADD(CURDATE(), INTERVAL 7 DAY) AND status = 'scheduled'");
    $stats['upcoming'] = $result->fetch_assoc()['upcoming'];
    
    // Coverage rate (fully vaccinated patients)
    $result = $db->query("
        SELECT 
            COUNT(DISTINCT p.id) as total, 
            COUNT(DISTINCT CASE WHEN pv.status = 'completed' THEN p.id END) as fully 
        FROM patients p 
        LEFT JOIN patient_vaccines pv ON p.id = pv.patient_id
    ");
    $row = $result->fetch_assoc();
    $stats['coverage_rate'] = $row['total'] > 0 ? round(($row['fully'] / $row['total']) * 100, 2) : 0;
    
    // Recent patients
    $recent = $db->query("
        SELECT p.*, v.name as vaccine_name, pv.status 
        FROM patients p 
        LEFT JOIN patient_vaccines pv ON p.id = pv.patient_id 
        LEFT JOIN vaccines v ON pv.vaccine_id = v.id 
        GROUP BY p.id 
        ORDER BY p.created_at DESC LIMIT 5
    ");
    $stats['recent_patients'] = $recent->fetch_all(MYSQLI_ASSOC);
    
    return $stats;
}

function getCoverageReport() {
    $db = Database::getInstance()->getConnection();
    
    // Overall statistics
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
    
    // Vaccine-wise breakdown
    $vaccine_stats = $db->query("
        SELECT 
            v.name, 
            v.doses_required,
            COUNT(DISTINCT pv.patient_id) as patients_vaccinated,
            SUM(CASE WHEN pv.status = 'completed' THEN 1 ELSE 0 END) as completed_doses
        FROM vaccines v
        LEFT JOIN patient_vaccines pv ON v.id = pv.vaccine_id
        GROUP BY v.id
    ");
    $report['vaccine_breakdown'] = $vaccine_stats->fetch_all(MYSQLI_ASSOC);
    
    // Monthly trend
    $monthly = $db->query("
        SELECT 
            DATE_FORMAT(created_at, '%Y-%m') as month,
            COUNT(*) as registrations
        FROM patients
        WHERE created_at >= DATE_SUB(NOW(), INTERVAL 6 MONTH)
        GROUP BY DATE_FORMAT(created_at, '%Y-%m')
        ORDER BY month DESC
    ");
    $report['monthly_trend'] = $monthly->fetch_all(MYSQLI_ASSOC);
    
    return $report;
}

function getVaccinationCoverageByAge() {
    $db = Database::getInstance()->getConnection();
    $result = $db->query("
        SELECT 
            CASE 
                WHEN age < 18 THEN 'Minor (<18)'
                WHEN age BETWEEN 18 AND 30 THEN 'Young Adult (18-30)'
                WHEN age BETWEEN 31 AND 50 THEN 'Adult (31-50)'
                WHEN age BETWEEN 51 AND 65 THEN 'Senior (51-65)'
                ELSE 'Elderly (65+)'
            END as age_group,
            COUNT(DISTINCT p.id) as total,
            COUNT(DISTINCT CASE WHEN pv.status = 'completed' THEN p.id END) as vaccinated,
            ROUND(COUNT(DISTINCT CASE WHEN pv.status = 'completed' THEN p.id END) * 100.0 / COUNT(DISTINCT p.id), 2) as percentage
        FROM patients p
        LEFT JOIN patient_vaccines pv ON p.id = pv.patient_id
        WHERE p.age IS NOT NULL
        GROUP BY age_group
        ORDER BY 
            CASE age_group
                WHEN 'Minor (<18)' THEN 1
                WHEN 'Young Adult (18-30)' THEN 2
                WHEN 'Adult (31-50)' THEN 3
                WHEN 'Senior (51-65)' THEN 4
                ELSE 5
            END
    ");
    return $result->fetch_all(MYSQLI_ASSOC);
}

// ==================== PATIENT VACCINE RECORDS ====================

function getPatientVaccines($patient_id) {
    $db = Database::getInstance()->getConnection();
    $stmt = $db->prepare("
        SELECT pv.*, v.name as vaccine_name, v.doses_required 
        FROM patient_vaccines pv 
        JOIN vaccines v ON pv.vaccine_id = v.id 
        WHERE pv.patient_id = ?
        ORDER BY pv.dose_number
    ");
    $stmt->bind_param("i", $patient_id);
    $stmt->execute();
    return $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
}

function addPatientVaccine($data) {
    $db = Database::getInstance()->getConnection();
    $stmt = $db->prepare("INSERT INTO patient_vaccines (patient_id, vaccine_id, dose_number, administered_date, next_dose_date, status) VALUES (?, ?, ?, ?, ?, ?)");
    $stmt->bind_param("iiisss", $data['patient_id'], $data['vaccine_id'], $data['dose_number'], $data['administered_date'], $data['next_dose_date'], $data['status']);
    return $stmt->execute();
}

function updatePatientVaccine($id, $data) {
    $db = Database::getInstance()->getConnection();
    $stmt = $db->prepare("UPDATE patient_vaccines SET status = ?, administered_date = ?, next_dose_date = ? WHERE id = ?");
    $stmt->bind_param("sssi", $data['status'], $data['administered_date'], $data['next_dose_date'], $id);
    return $stmt->execute();
}

// ==================== USER MANAGEMENT ====================

function getUsers() {
    $db = Database::getInstance()->getConnection();
    $result = $db->query("
        SELECT u.*, p.name, p.phone, p.email as patient_email, p.age, p.address 
        FROM users u 
        LEFT JOIN patients p ON u.id = p.user_id 
        WHERE u.role != 'admin' OR u.role IS NULL
        ORDER BY u.created_at DESC
    ");
    return $result->fetch_all(MYSQLI_ASSOC);
}

function getUser($id) {
    $db = Database::getInstance()->getConnection();
    $stmt = $db->prepare("SELECT * FROM users WHERE id = ?");
    $stmt->bind_param("i", $id);
    $stmt->execute();
    return $stmt->get_result()->fetch_assoc();
}

function toggleUserStatus($user_id, $current_status) {
    $db = Database::getInstance()->getConnection();
    $new_status = $current_status === 'active' ? 'inactive' : 'active';
    $stmt = $db->prepare("UPDATE users SET status = ? WHERE id = ?");
    $stmt->bind_param("si", $new_status, $user_id);
    return $stmt->execute();
}

function deleteUser($id) {
    $db = Database::getInstance()->getConnection();
    // First delete patient record
    $patient_stmt = $db->prepare("DELETE FROM patients WHERE user_id = ?");
    $patient_stmt->bind_param("i", $id);
    $patient_stmt->execute();
    
    // Then delete user
    $stmt = $db->prepare("DELETE FROM users WHERE id = ? AND role != 'admin'");
    $stmt->bind_param("i", $id);
    return $stmt->execute();
}

function resetUserPassword($user_id) {
    $db = Database::getInstance()->getConnection();
    $new_password = password_hash('password123', PASSWORD_BCRYPT);
    $stmt = $db->prepare("UPDATE users SET password = ? WHERE id = ?");
    $stmt->bind_param("si", $new_password, $user_id);
    return $stmt->execute();
}

// ==================== PATIENT PORTAL ====================

function getPatientByPhoneOrEmail($search) {
    $db = Database::getInstance()->getConnection();
    $stmt = $db->prepare("SELECT * FROM patients WHERE phone = ? OR email = ?");
    $stmt->bind_param("ss", $search, $search);
    $stmt->execute();
    return $stmt->get_result()->fetch_assoc();
}

function registerPatient($data) {
    $db = Database::getInstance()->getConnection();
    
    // Check if email exists
    $check = $db->prepare("SELECT id FROM users WHERE username = ?");
    $check->bind_param("s", $data['email']);
    $check->execute();
    
    if ($check->get_result()->num_rows > 0) {
        return ['success' => false, 'message' => 'Email already registered'];
    }
    
    // Create user account
    $hashed_password = password_hash($data['password'], PASSWORD_BCRYPT);
    $user_stmt = $db->prepare("INSERT INTO users (username, password, role, status) VALUES (?, ?, 'patient', 'active')");
    $user_stmt->bind_param("ss", $data['email'], $hashed_password);
    
    if ($user_stmt->execute()) {
        $user_id = $db->insert_id;
        
        // Create patient record
        $patient_stmt = $db->prepare("INSERT INTO patients (user_id, name, age, phone, email, address) VALUES (?, ?, ?, ?, ?, ?)");
        $patient_stmt->bind_param("isiss s", $user_id, $data['name'], $data['age'], $data['phone'], $data['email'], $data['address']);
        
        if ($patient_stmt->execute()) {
            return ['success' => true, 'message' => 'Account created successfully', 'patient_id' => $db->insert_id];
        } else {
            return ['success' => false, 'message' => 'Failed to create patient record'];
        }
    } else {
        return ['success' => false, 'message' => 'Failed to create user account'];
    }
}

// ==================== HELPER FUNCTIONS ====================

if (!function_exists('sanitizeInput')) {
    function sanitizeInput($data) {
        $data = trim($data);
        $data = stripslashes($data);
        $data = htmlspecialchars($data, ENT_QUOTES, 'UTF-8');
        return $data;
    }
}

if (!function_exists('generateCSRFToken')) {
    function generateCSRFToken() {
        if (defined('CSRF_PROTECTION') && CSRF_PROTECTION) {
            if (!isset($_SESSION['csrf_token'])) {
                $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
            }
            return $_SESSION['csrf_token'];
        }
        return '';
    }
}

if (!function_exists('verifyCSRFToken')) {
    function verifyCSRFToken($token) {
        if (!defined('CSRF_PROTECTION') || !CSRF_PROTECTION) return true;
        return isset($_SESSION['csrf_token']) && hash_equals($_SESSION['csrf_token'], $token);
    }
}

// ==================== PATIENT ARCHIVE & HISTORY ====================

function ensurePatientExtraColumns(mysqli $db): void {
    $cols = [];
    $res = $db->query("SHOW COLUMNS FROM patients");
    while ($res && ($c = $res->fetch_assoc())) {
        $cols[$c['Field']] = true;
    }
    if (!isset($cols['archived_to_schedule'])) {
        $db->query("ALTER TABLE patients ADD COLUMN archived_to_schedule TINYINT(1) NOT NULL DEFAULT 0");
    }
    if (!isset($cols['archived_at'])) {
        $db->query("ALTER TABLE patients ADD COLUMN archived_at DATETIME NULL");
    }
    if (!isset($cols['latitude'])) {
        $db->query("ALTER TABLE patients ADD COLUMN latitude DECIMAL(10,8) NULL");
    }
    if (!isset($cols['longitude'])) {
        $db->query("ALTER TABLE patients ADD COLUMN longitude DECIMAL(11,8) NULL");
    }
    if (!isset($cols['location_updated_at'])) {
        $db->query("ALTER TABLE patients ADD COLUMN location_updated_at DATETIME NULL");
    }
}

function reactivatePatientFromArchive(mysqli $db, int $patient_id): bool {
    ensurePatientExtraColumns($db);
    $stmt = $db->prepare("UPDATE patients SET archived_to_schedule = 0, archived_at = NULL WHERE id = ? AND archived_to_schedule = 1");
    $stmt->bind_param("i", $patient_id);
    return $stmt->execute();
}

function archivePatientToSchedule(mysqli $db, int $patient_id, int $vaccine_id): bool {
    ensurePatientExtraColumns($db);

    $upd = $db->prepare("UPDATE patient_vaccines SET status = 'completed' WHERE patient_id = ? AND vaccine_id = ?");
    $upd->bind_param("ii", $patient_id, $vaccine_id);
    $upd->execute();

    $sched = $db->prepare("UPDATE schedules SET status = 'completed' WHERE patient_id = ? AND vaccine_id = ? AND status = 'scheduled'");
    $sched->bind_param("ii", $patient_id, $vaccine_id);
    $sched->execute();

    $archive = $db->prepare("UPDATE patients SET archived_to_schedule = 1, archived_at = NOW() WHERE id = ?");
    $archive->bind_param("i", $patient_id);
    return $archive->execute();
}

function getPatientVaccinationHistory(mysqli $db, int $patient_id): array {
    ensurePatientExtraColumns($db);

    $pstmt = $db->prepare("SELECT id, name, age, phone, email, address, archived_to_schedule, archived_at, latitude, longitude, location_updated_at FROM patients WHERE id = ?");
    $pstmt->bind_param("i", $patient_id);
    $pstmt->execute();
    $patient = $pstmt->get_result()->fetch_assoc();

    if (!$patient) {
        return ['patient' => null, 'vaccines' => []];
    }

    $vstmt = $db->prepare("
        SELECT pv.vaccine_id, pv.dose_number, pv.administered_date, pv.next_dose_date, pv.status,
               v.name AS vaccine_name, v.doses_required
        FROM patient_vaccines pv
        JOIN vaccines v ON pv.vaccine_id = v.id
        WHERE pv.patient_id = ?
        ORDER BY v.name, pv.dose_number
    ");
    $vstmt->bind_param("i", $patient_id);
    $vstmt->execute();
    $rows = $vstmt->get_result()->fetch_all(MYSQLI_ASSOC);

    $grouped = [];
    foreach ($rows as $row) {
        $vid = (int) $row['vaccine_id'];
        if (!isset($grouped[$vid])) {
            $grouped[$vid] = [
                'vaccine_id' => $vid,
                'vaccine_name' => $row['vaccine_name'],
                'doses_required' => (int) $row['doses_required'],
                'doses' => [],
                'is_complete' => false,
            ];
        }
        $grouped[$vid]['doses'][] = [
            'dose_number' => (int) $row['dose_number'],
            'administered_date' => $row['administered_date'],
            'next_dose_date' => $row['next_dose_date'],
            'status' => $row['status'],
        ];
    }

    foreach ($grouped as &$vac) {
        $vac['is_complete'] = count($vac['doses']) >= $vac['doses_required'] && $vac['doses_required'] > 0;
    }
    unset($vac);

    return [
        'patient' => $patient,
        'vaccines' => array_values($grouped),
    ];
}

function savePatientLocation(mysqli $db, int $patient_id, float $latitude, float $longitude, ?float $accuracy = null): bool {
    ensurePatientExtraColumns($db);
    $stmt = $db->prepare("UPDATE patients SET latitude = ?, longitude = ?, location_updated_at = NOW() WHERE id = ?");
    $stmt->bind_param("ddi", $latitude, $longitude, $patient_id);
    return $stmt->execute();
}

// ==================== EXPORT FUNCTIONS ====================

function exportPatientsToCSV() {
    $patients = getPatients();
    $filename = 'patients_export_' . date('Y-m-d') . '.csv';
    
    header('Content-Type: text/csv');
    header('Content-Disposition: attachment; filename="' . $filename . '"');
    
    $output = fopen('php://output', 'w');
    fputcsv($output, ['ID', 'Name', 'Age', 'Phone', 'Email', 'Address', 'Registered Date']);
    
    foreach ($patients as $patient) {
        fputcsv($output, [
            $patient['id'],
            $patient['name'],
            $patient['age'],
            $patient['phone'],
            $patient['email'],
            $patient['address'],
            $patient['created_at']
        ]);
    }
    fclose($output);
    exit;
}

function exportVaccinesToCSV() {
    $vaccines = getVaccines();
    $filename = 'vaccines_export_' . date('Y-m-d') . '.csv';
    
    header('Content-Type: text/csv');
    header('Content-Disposition: attachment; filename="' . $filename . '"');
    
    $output = fopen('php://output', 'w');
    fputcsv($output, ['ID', 'Name', 'Doses Required', 'Stock', 'Description']);
    
    foreach ($vaccines as $vaccine) {
        fputcsv($output, [
            $vaccine['id'],
            $vaccine['name'],
            $vaccine['doses_required'],
            $vaccine['stock'],
            $vaccine['description']
        ]);
    }
    fclose($output);
    exit;
}
?>