<?php
/**
 * Security and Validation Helpers
 * Provides reusable functions for input validation and security
 */

/**
 * Validate email format
 */
function isValidEmail($email) {
    return filter_var($email, FILTER_VALIDATE_EMAIL) !== false;
}

/**
 * Validate password strength
 */
function isValidPassword($password) {
    return strlen($password) >= PASSWORD_MIN_LENGTH && 
           preg_match(PASSWORD_REGEX, $password);
}

/**
 * Validate full name format (Capitalized First and Last name)
 */
function isValidFullName($name) {
    return preg_match("/^[A-Z][a-z'-]+( [A-Z][a-z'-]+)+$/", trim($name));
}

/**
 * Validate phone number (Philippine format)
 */
function isValidPhoneNumber($phone) {
    return preg_match("/^(09|\+639)\d{9}$/", preg_replace('/\D/', '', $phone));
}

/**
 * Validate contact number (flexible format)
 */
function isValidContactNumber($contact) {
    return preg_match("/^[0-9+\-() ]+$/", $contact) && strlen(preg_replace('/\D/', '', $contact)) >= 7;
}

/**
 * Sanitize HTML input
 */
function sanitizeInput($input) {
    return htmlspecialchars(trim($input), ENT_QUOTES, 'UTF-8');
}

/**
 * Sanitize email
 */
function sanitizeEmail($email) {
    return filter_var(trim($email), FILTER_SANITIZE_EMAIL);
}

/**
 * Validate date format (YYYY-MM-DD)
 */
function isValidDate($date) {
    $d = DateTime::createFromFormat('Y-m-d', $date);
    return $d && $d->format('Y-m-d') === $date;
}

/**
 * Validate date is in future
 */
function isFutureDate($date) {
    return strtotime($date) > time();
}

/**
 * Validate date is at least N days in future
 */
function isFutureDateWithMinDays($date, $minDays) {
    $minDate = new DateTime();
    $minDate->modify("+{$minDays} days");
    $compareDate = DateTime::createFromFormat('Y-m-d', $date);
    return $compareDate && $compareDate >= $minDate;
}

/**
 * Hash a password using bcrypt
 */
function hashPassword($password) {
    return password_hash($password, PASSWORD_BCRYPT, ['cost' => 12]);
}

/**
 * Verify a password
 */
function verifyPassword($password, $hash) {
    return password_verify($password, $hash);
}

/**
 * Generate CSRF token
 */
function generateCsrfToken() {
    if (empty($_SESSION['csrf_token'])) {
        $_SESSION['csrf_token'] = bin2hex(random_bytes(CSRF_TOKEN_LENGTH));
    }
    return $_SESSION['csrf_token'];
}

/**
 * Validate CSRF token
 */
function validateCsrfToken($token) {
    return !empty($_SESSION['csrf_token']) && hash_equals($_SESSION['csrf_token'], $token ?? '');
}

/**
 * Generate secure random string
 */
function generateSecureToken($length = 32) {
    return bin2hex(random_bytes($length / 2));
}

/**
 * Check if uploaded file is valid
 */
function isValidUploadedFile($file, $maxSize = null, $allowedTypes = null) {
    global $logger;
    
    $maxSize = $maxSize ?: MAX_UPLOAD_SIZE;
    $allowedTypes = $allowedTypes ?: ALLOWED_FILE_TYPES;
    
    if (!isset($file['tmp_name']) || !is_uploaded_file($file['tmp_name'])) {
        return false;
    }

    if ($file['size'] > $maxSize) {
        $logger->warning("File upload exceeds max size", ['size' => $file['size'], 'allowed' => $maxSize]);
        return false;
    }

    $ext = strtolower(pathinfo($file['name'], PATHINFO_EXTENSION));
    if (!in_array($ext, $allowedTypes)) {
        $logger->warning("Invalid file type uploaded", ['type' => $ext]);
        return false;
    }

    return true;
}

/**
 * Safely move uploaded file
 */
function moveUploadedFile($tmpFile, $filename) {
    global $logger;
    
    if (!is_uploaded_file($tmpFile)) {
        $logger->error("Invalid upload attempt", ['file' => $filename]);
        return false;
    }

    $destination = UPLOAD_DIR . basename($filename);
    
    // Ensure destination is within upload directory (prevent directory traversal)
    $realPath = realpath(dirname($destination));
    $uploadRealPath = realpath(UPLOAD_DIR);
    
    if ($realPath !== $uploadRealPath) {
        $logger->security("Directory traversal attempt detected", ['file' => $filename]);
        return false;
    }

    if (move_uploaded_file($tmpFile, $destination)) {
        chmod($destination, 0644);
        return $destination;
    }

    return false;
}

/**
 * Get client IP address (with proxy checking)
 */
function getClientIp() {
    $ipKeys = ['HTTP_CF_CONNECTING_IP', 'HTTP_X_FORWARDED_FOR', 'REMOTE_ADDR'];
    
    foreach ($ipKeys as $key) {
        if (!empty($_SERVER[$key])) {
            $ips = explode(',', $_SERVER[$key]);
            $ip = trim($ips[0]);
            
            if (filter_var($ip, FILTER_VALIDATE_IP, 
                FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) !== false) {
                return $ip;
            }
        }
    }
    
    return $_SERVER['REMOTE_ADDR'] ?? 'unknown';
}

/**
 * Rate limiter - check if user exceeded attempt limit
 */
function isRateLimited($key, $maxAttempts = 5, $timeWindow = 900) {
    global $logger;
    
    $sessionKey = "rate_limit_" . $key;
    
    if (empty($_SESSION[$sessionKey])) {
        $_SESSION[$sessionKey] = ['attempts' => 0, 'first_attempt' => time()];
    }

    $elapsed = time() - $_SESSION[$sessionKey]['first_attempt'];
    
    // Reset if time window expired
    if ($elapsed > $timeWindow) {
        $_SESSION[$sessionKey] = ['attempts' => 1, 'first_attempt' => time()];
        return false;
    }

    $_SESSION[$sessionKey]['attempts']++;
    
    if ($_SESSION[$sessionKey]['attempts'] > $maxAttempts) {
        $logger->security("Rate limit exceeded", [
            'key' => $key,
            'ip' => getClientIp(),
            'attempts' => $_SESSION[$sessionKey]['attempts']
        ]);
        return true;
    }

    return false;
}

/**
 * Clear rate limit for key
 */
function clearRateLimit($key) {
    $sessionKey = "rate_limit_" . $key;
    unset($_SESSION[$sessionKey]);
}

/**
 * Check if user is authenticated
 */
function isAuthenticated() {
    return isset($_SESSION['user']) && !empty($_SESSION['user']['id']);
}

/**
 * Check if user has required role(s)
 */
function hasRole($roles) {
    if (!isAuthenticated()) {
        return false;
    }

    $userRole = $_SESSION['user']['role'] ?? null;
    $roles = is_array($roles) ? $roles : [$roles];
    
    return in_array($userRole, $roles, true);
}

/**
 * Require authentication - redirect if not logged in
 */
function requireAuth() {
    if (!isAuthenticated()) {
        $_SESSION['redirect_after_login'] = $_SERVER['REQUEST_URI'];
        header('Location: index.php');
        exit;
    }
}

/**
 * Require specific role(s) - redirect if insufficient permissions
 */
function requireRole($roles) {
    requireAuth();
    
    if (!hasRole($roles)) {
        http_response_code(403);
        die('Access denied. Insufficient permissions.');
    }
}

/**
 * Escape JSON to prevent HTML/JS injection
 */
function escapeJson($value) {
    return json_encode($value, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_QUOT);
}

/**
 * Validate JSON
 */
function isValidJson($string) {
    json_decode($string);
    return json_last_error() === JSON_ERROR_NONE;
}
?>
