<?php
require_once '../includes/config.php';
require_once '../includes/functions.php';

// Check authentication
if (!isset($_SESSION['admin_logged_in']) || $_SESSION['admin_logged_in'] !== true) {
    header('Location: index.php');
    exit;
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $name = sanitizeInput($_POST['name'] ?? '');
    $age = $_POST['age'] ?? 0;
    $phone = sanitizeInput($_POST['phone'] ?? '');
    $email = sanitizeInput($_POST['email'] ?? '');
    $address = sanitizeInput($_POST['address'] ?? '');
    $password = $_POST['password'] ?? 'password123';
    
    try {
        $db = Database::getInstance()->getConnection();
        
        // Check if email exists
        $check = $db->prepare("SELECT id FROM users WHERE username = ?");
        $check->bind_param("s", $email);
        $check->execute();
        
        if ($check->get_result()->num_rows > 0) {
            $_SESSION['error'] = 'Email already exists!';
        } else {
            // Create user
            $hashed_password = password_hash($password, PASSWORD_BCRYPT);
            $user_stmt = $db->prepare("INSERT INTO users (username, password, role, status) VALUES (?, ?, 'patient', 'active')");
            $user_stmt->bind_param("ss", $email, $hashed_password);
            
            if ($user_stmt->execute()) {
                $user_id = $db->insert_id;
                
                // Create patient
                $patient_stmt = $db->prepare("INSERT INTO patients (user_id, name, age, phone, email, address) VALUES (?, ?, ?, ?, ?, ?)");
                $patient_stmt->bind_param("isssss", $user_id, $name, $age, $phone, $email, $address);
                $patient_stmt->execute();
                
                $_SESSION['success'] = 'User added successfully!';
            }
        }
    } catch (Exception $e) {
        $_SESSION['error'] = 'Failed to add user.';
    }
    
    header('Location: users.php');
    exit;
}
?>