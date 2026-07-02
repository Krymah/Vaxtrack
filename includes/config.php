<?php
// =============================================
// VaxTrack Configuration File
// =============================================

// Start session if not already started.
// Force a project-local session directory to avoid XAMPP temp permission issues.
if (session_status() === PHP_SESSION_NONE) {
    $sessionCandidates = [
        dirname(__DIR__) . '/storage/sessions',
        dirname(__DIR__) . '/tmp/sessions',
        rtrim(sys_get_temp_dir(), "\\/") . '/vaxtrack_sessions',
    ];

    $sessionStarted = false;

    foreach ($sessionCandidates as $sessionDir) {
        if (!is_dir($sessionDir)) {
            @mkdir($sessionDir, 0777, true);
        }

        if (is_dir($sessionDir) && is_writable($sessionDir)) {
            ini_set('session.save_path', $sessionDir);
            session_save_path($sessionDir);
            if (@session_start()) {
                $sessionStarted = true;
                break;
            }
        }
    }

    // Final silent attempt to avoid warning output on UI.
    if (!$sessionStarted) {
        @session_start();
    }
}

// =============================================
// Database Configuration
// =============================================
define('DB_HOST', 'localhost');
define('DB_USER', 'root');
define('DB_PASS', '');
define('DB_NAME', 'vaxtrack_db');
define('DB_PORT', 3306); // MySQL default port

// Database connection charset
define('DB_CHARSET', 'utf8mb4');

// =============================================
// Application Configuration
// =============================================
define('APP_NAME', 'VaxTrack');
define('APP_VERSION', '1.0.0');
define('APP_URL', 'http://localhost/vaxtrack'); // Change to your domain
define('APP_ENV', 'development'); // development, staging, production

// Google Sign-In (Patient Portal)
define('GOOGLE_CLIENT_ID', '839276776512-d41mpgph36v43f5kq4m4vke83fsd8in3.apps.googleusercontent.com');
define('GOOGLE_ACCOUNT_EMAIL', 'Vaxtrackerrr@gmail.com');

// Timezone settings
date_default_timezone_set('Asia/Manila');

// Debug mode (set false in production)
define('DEBUG_MODE', true);
if (DEBUG_MODE) {
    error_reporting(E_ALL);
    ini_set('display_errors', 1);
} else {
    error_reporting(0);
    ini_set('display_errors', 0);
}


$mailConfig = [
    'driver' => getenv('VAXTRACK_MAIL_DRIVER') ?: 'smtp',
    'host' => getenv('VAXTRACK_MAIL_HOST') ?: 'smtp.gmail.com',
    'port' => (int) (getenv('VAXTRACK_MAIL_PORT') ?: 587),
    'username' => getenv('VAXTRACK_MAIL_USERNAME') ?: 'vaxtrackerrr@gmail.com',
    'password' => getenv('VAXTRACK_MAIL_PASSWORD') ?: '',
    'encryption' => getenv('VAXTRACK_MAIL_ENCRYPTION') ?: 'tls',
    'from_address' => getenv('VAXTRACK_MAIL_FROM') ?: 'vaxtrackerrr@gmail.com',
    'from_name' => getenv('VAXTRACK_MAIL_FROM_NAME') ?: APP_NAME,
];

$mailLocalFile = __DIR__ . '/mail.local.php';
if (is_readable($mailLocalFile)) {
    $mailOverrides = include $mailLocalFile;
    if (is_array($mailOverrides)) {
        $mailConfig = array_merge($mailConfig, $mailOverrides);
    }
}

define('MAIL_DRIVER', $mailConfig['driver']);
define('MAIL_HOST', $mailConfig['host']);
define('MAIL_PORT', (int) $mailConfig['port']);
define('MAIL_USERNAME', $mailConfig['username']);
define('MAIL_PASSWORD', $mailConfig['password']);
define('MAIL_ENCRYPTION', $mailConfig['encryption']);
define('MAIL_FROM_ADDRESS', $mailConfig['from_address']);
define('MAIL_FROM_NAME', $mailConfig['from_name']);
unset($mailConfig, $mailOverrides, $mailLocalFile);

// Alternative: Sendmail configuration
// define('MAIL_DRIVER', 'sendmail');
// define('MAIL_SENDMAIL_PATH', '/usr/sbin/sendmail -t -i');

// =============================================
// SMS Configuration
// =============================================
// For production, use actual SMS gateway (Twilio, Semaphore, etc.)
define('SMS_DRIVER', 'log'); // log, twilio, semaphore, africastalking

// Twilio configuration (if using Twilio)
define('TWILIO_ACCOUNT_SID', 'your_account_sid');
define('TWILIO_AUTH_TOKEN', 'your_auth_token');
define('TWILIO_PHONE_NUMBER', '+1234567890');

// Semaphore configuration (Philippines)
define('SEMAPHORE_API_KEY', 'your_semaphore_api_key');
define('SEMAPHORE_SENDER_NAME', 'VAXTRACK');

// Africa's Talking configuration
define('AFRICASTALKING_USERNAME', 'sandbox');
define('AFRICASTALKING_API_KEY', 'your_api_key');

// Default SMS settings
define('SMS_SENDER_ID', 'VAXTRACK');

// =============================================
// Security Configuration
// =============================================
// Encryption key for sensitive data (change this!)
define('ENCRYPTION_KEY', 'your-32-character-encryption-key-here');
define('CSRF_PROTECTION', true); // Enable CSRF token validation
define('SESSION_TIMEOUT', 3600); // Session timeout in seconds (1 hour)
define('PASSWORD_HASH_ALGO', PASSWORD_BCRYPT); // Use bcrypt for password hashing
define('PASSWORD_COST', 12); // Bcrypt cost factor

// Rate limiting for API
define('RATE_LIMIT_ENABLED', true);
define('RATE_LIMIT_ATTEMPTS', 100); // Max attempts
define('RATE_LIMIT_DECAY', 60); // Time window in seconds

// =============================================
// Upload Configuration
// =============================================
define('UPLOAD_MAX_SIZE', 5242880); // 5MB in bytes
define('ALLOWED_EXTENSIONS', 'jpg,jpeg,png,pdf');
define('UPLOAD_PATH', dirname(__DIR__) . '/uploads/');

// =============================================
// Pagination Configuration
// =============================================
define('ITEMS_PER_PAGE', 15);
define('ADMIN_ITEMS_PER_PAGE', 25);

// =============================================
// Reminder Configuration
// =============================================
define('REMINDER_DAYS_BEFORE', 3); // Send reminder 3 days before schedule
define('REMINDER_TIME', '08:00'); // Send reminders at 8 AM
define('MAX_REMINDER_ATTEMPTS', 3); // Max retry attempts for failed reminders

// =============================================
// Cache Configuration
// =============================================
define('CACHE_ENABLED', false); // Enable caching for performance
define('CACHE_DRIVER', 'file'); // file, redis, memcached
define('CACHE_PATH', dirname(__DIR__) . '/cache/');
define('CACHE_EXPIRY', 3600); // Cache expiry in seconds

// =============================================
// Logging Configuration
// =============================================
define('LOG_ENABLED', true);
define('LOG_PATH', dirname(__DIR__) . '/logs/');
define('LOG_LEVEL', 'info'); // debug, info, warning, error

// =============================================
// Module Enable/Disable
// =============================================
define('ENABLE_SMS', false); // Set to true when SMS is configured
define('ENABLE_EMAIL', true); // Enable email notifications
define('ENABLE_AUTO_REMINDERS', true); // Enable automatic reminders
define('ENABLE_PATIENT_PORTAL', true); // Enable patient portal access
define('ENABLE_API', true); // Enable REST API

// =============================================
// Feature Flags
// =============================================
define('FEATURE_VACCINE_INVENTORY', true);
define('FEATURE_COVERAGE_REPORTS', true);
define('FEATURE_EXPORT_REPORTS', true);
define('FEATURE_MOBILE_RESPONSIVE', true);

// =============================================
// Backup Configuration
// =============================================
define('AUTO_BACKUP_ENABLED', false);
define('BACKUP_PATH', dirname(__DIR__) . '/backups/');
define('BACKUP_FREQUENCY', 'weekly'); // daily, weekly, monthly

// =============================================
// Helper Functions
// =============================================

/**
 * Get database connection with error handling
 * @return mysqli
 */
function getDBConnection() {
    static $connection = null;
    
    if ($connection === null) {
        $connection = new mysqli(DB_HOST, DB_USER, DB_PASS, DB_NAME, DB_PORT);
        
        if ($connection->connect_error) {
            if (DEBUG_MODE) {
                die("Connection failed: " . $connection->connect_error);
            } else {
                error_log("Database connection failed: " . $connection->connect_error);
                die("Database connection error. Please try again later.");
            }
        }
        
        $connection->set_charset(DB_CHARSET);
    }
    
    return $connection;
}

/**
 * Check if we're in development mode
 */
function isDevelopment() {
    return APP_ENV === 'development';
}

/**
 * Check if we're in production mode
 */
function isProduction() {
    return APP_ENV === 'production';
}

/**
 * Log debug messages
 */
if (!function_exists('debugLog')) {
    function debugLog($message, $type = 'info') {
        if (DEBUG_MODE && LOG_ENABLED) {
            $logEntry = date('Y-m-d H:i:s') . " [$type] " . print_r($message, true) . PHP_EOL;
            $logFile = LOG_PATH . 'debug.log';
            if (!file_exists(LOG_PATH)) {
                mkdir(LOG_PATH, 0755, true);
            }
            file_put_contents($logFile, $logEntry, FILE_APPEND);
        }
    }
}

/**
 * Get full URL for assets
 */
function assetUrl($path) {
    return APP_URL . '/assets/' . ltrim($path, '/');
}

/**
 * Generate CSRF token
 */
if (!function_exists('generateCSRFToken')) {
    function generateCSRFToken() {
        if (CSRF_PROTECTION) {
            if (!isset($_SESSION['csrf_token'])) {
                $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
            }
            return $_SESSION['csrf_token'];
        }
        return '';
    }
}

/**
 * Verify CSRF token
 */
if (!function_exists('verifyCSRFToken')) {
    function verifyCSRFToken($token) {
        if (!CSRF_PROTECTION) return true;
        return isset($_SESSION['csrf_token']) && hash_equals($_SESSION['csrf_token'], $token);
    }
}

/**
 * Sanitize input data
 */
if (!function_exists('sanitizeInput')) {
    function sanitizeInput($data) {
        $data = trim($data);
        $data = stripslashes($data);
        $data = htmlspecialchars($data, ENT_QUOTES, 'UTF-8');
        return $data;
    }
}

// ==================== EMAIL & SMS FUNCTIONS ====================

/**
 * Send email using configured driver
 */
if (!function_exists('sendEmail')) {
    function sendEmail($to, $subject, $body, $from = null) {
        if (!ENABLE_EMAIL) {
            if (function_exists('mailerSetError')) {
                mailerSetError('Email is disabled in configuration.');
            }
            return false;
        }

        $fromAddress = $from ?: MAIL_FROM_ADDRESS;
        $fromName = MAIL_FROM_NAME;

        if (MAIL_DRIVER === 'smtp' && file_exists(__DIR__ . '/mailer.php')) {
            require_once __DIR__ . '/mailer.php';
            return sendSmtpEmail($to, $subject, $body, $fromAddress, $fromName);
        }

        $headers = "MIME-Version: 1.0\r\n";
        $headers .= "Content-Type: text/html; charset=UTF-8\r\n";
        $headers .= "From: " . $fromName . " <" . $fromAddress . ">\r\n";

        return mail($to, $subject, $body, $headers);
    }
}

if (!function_exists('getLastMailError')) {
    function getLastMailError(): string
    {
        if (file_exists(__DIR__ . '/mailer.php')) {
            require_once __DIR__ . '/mailer.php';
            return mailerLastError();
        }
        return '';
    }
}

/**
 * Send SMS using configured gateway
 */
if (!function_exists('sendSMS')) {
    function sendSMS($phoneNumber, $message) {
        if (!ENABLE_SMS) {
            debugLog("SMS would be sent to $phoneNumber: $message", 'sms_simulated');
            return true;
        }
        
        switch (SMS_DRIVER) {
            case 'twilio':
                // Implement Twilio API call
                debugLog("Sending SMS via Twilio to $phoneNumber", 'sms');
                return true;
                
            case 'semaphore':
                // Implement Semaphore API (Popular in Philippines)
                $url = "https://api.semaphore.co/api/v4/messages";
                $data = [
                    'apikey' => SEMAPHORE_API_KEY,
                    'number' => $phoneNumber,
                    'message' => $message,
                    'sendername' => SEMAPHORE_SENDER_NAME
                ];
                // CURL implementation would go here
                debugLog("Sending SMS via Semaphore to $phoneNumber", 'sms');
                return true;
                
            case 'log':
            default:
                debugLog("SMS [$phoneNumber]: $message", 'sms_log');
                return true;
        }
    }
}

/**
 * Send vaccination reminder (wrapper function)
 */
if (!function_exists('sendVaccinationReminder')) {
    function sendVaccinationReminder($scheduleId, $patientId, $patientName, $patientEmail, $patientPhone, $vaccineName, $doseNumber, $scheduleDate) {
        $subject = "Vaccination Reminder - VaxTrack";
        $message = "<h3>Dear $patientName,</h3>
                    <p>This is a reminder for your upcoming vaccination:</p>
                    <ul>
                        <li><strong>Vaccine:</strong> $vaccineName</li>
                        <li><strong>Dose:</strong> $doseNumber</li>
                        <li><strong>Date:</strong> $scheduleDate</li>
                    </ul>
                    <p>Please don't forget to bring your vaccination card.</p>
                    <br>
                    <p>Thank you,<br>VaxTrack System</p>";
        
        $smsMessage = "VaxTrack Reminder: $patientName, your $vaccineName vaccine (Dose $doseNumber) is scheduled on $scheduleDate. Please don't forget!";
        
        $emailSent = sendEmail($patientEmail, $subject, $message);
        $smsSent = sendSMS($patientPhone, $smsMessage);
        
        return ['email' => $emailSent, 'sms' => $smsSent];
    }
}

// =============================================
// Auto-load configuration check
// =============================================

// Create required directories if they don't exist
$directories = [LOG_PATH, CACHE_PATH, BACKUP_PATH, UPLOAD_PATH];
foreach ($directories as $dir) {
    if (!empty($dir) && !file_exists($dir)) {
        mkdir($dir, 0755, true);
    }
}

// Validate critical configuration in production
if (isProduction()) {
    if (MAIL_USERNAME === 'your-email@gmail.com' || MAIL_PASSWORD === 'your-app-specific-password') {
        error_log("WARNING: Default email configuration used in production!");
    }
    
    if (ENCRYPTION_KEY === 'your-32-character-encryption-key-here') {
        error_log("WARNING: Default encryption key used in production!");
    }
}

debugLog("VaxTrack configuration loaded successfully", 'info');
?>