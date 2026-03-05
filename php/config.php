<?php
/**
 * Centralized Configuration File
 * Store all sensitive and environment-specific settings
 */

// ===== DATABASE CONFIGURATION =====
define('DB_HOST', getenv('DB_HOST') ?: 'localhost');
define('DB_NAME', getenv('DB_NAME') ?: 'appointment_system');
define('DB_USER', getenv('DB_USER') ?: 'root');
define('DB_PASS', getenv('DB_PASS') ?: '');
define('DB_CHARSET', 'utf8mb4');

// ===== APPLICATION SETTINGS =====
define('APP_NAME', 'Church Appointment System');
define('APP_ENV', getenv('APP_ENV') ?: 'development');
define('APP_DEBUG', APP_ENV === 'development');
define('APP_URL', 'http://localhost/church_appointment');

// ===== SECURITY SETTINGS =====
define('SESSION_TIMEOUT', 3600); // 1 hour
define('PASSWORD_MIN_LENGTH', 8);
define('PASSWORD_REGEX', '/^(?=.*[a-z])(?=.*[A-Z])(?=.*\d)(?=.*[\W_]).{8,}$/');
define('CSRF_TOKEN_LENGTH', 32);
define('MAX_LOGIN_ATTEMPTS', 5);
define('LOGIN_ATTEMPT_TIMEOUT', 900); // 15 minutes

// ===== FILE UPLOAD SETTINGS =====
define('UPLOAD_DIR', __DIR__ . '/../uploads/');
define('MAX_UPLOAD_SIZE', 10 * 1024 * 1024); // 10 MB
define('ALLOWED_FILE_TYPES', ['pdf', 'jpg', 'jpeg', 'png', 'doc', 'docx']);

// ===== LOGGING =====
define('LOG_DIR', __DIR__ . '/../logs/');
define('LOG_LEVEL', APP_DEBUG ? 'DEBUG' : 'ERROR');

// ===== ROLES =====
define('ROLE_ADMIN', 'admin');
define('ROLE_STAFF', 'staff');
define('ROLE_USER', 'User');

// ===== SERVICE TYPES =====
define('SERVICE_TYPES', [
    'Wedding',
    'Regular Baptism',
    'Special Baptism',
    'Blessing',
    'Mass Intentions',
    'Pre-Cana Seminar',
    'Certificate Requesting',
    'Funeral'
]);

// Create necessary directories
if (!is_dir(LOG_DIR)) {
    mkdir(LOG_DIR, 0755, true);
}
if (!is_dir(UPLOAD_DIR)) {
    mkdir(UPLOAD_DIR, 0755, true);
}
?>
