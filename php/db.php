<?php
$host = 'localhost';
$db = 'appointment_system';
$user = 'root';
$pass = ''; // change if using password

$conn = new mysqli($host, $user, $pass, $db);
if ($conn->connect_error) {
    die("Connection failed: " . $conn->connect_error);
}

// --- Settings and Transactions helpers ---
function ensure_settings_table($conn) {
    $conn->query("CREATE TABLE IF NOT EXISTS settings (
        `id` INT NOT NULL AUTO_INCREMENT PRIMARY KEY,
        `skey` VARCHAR(191) NOT NULL UNIQUE,
        `svalue` TEXT DEFAULT NULL
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;");
}

function getSetting($conn, $key, $default = null) {
    ensure_settings_table($conn);
    $stmt = $conn->prepare("SELECT svalue FROM settings WHERE skey = ? LIMIT 1");
    if (!$stmt) return $default;
    $stmt->bind_param("s", $key);
    $stmt->execute();
    $stmt->bind_result($val);
    if ($stmt->fetch()) {
        $stmt->close();
        return $val;
    }
    $stmt->close();
    return $default;
}

function setSetting($conn, $key, $value) {
    ensure_settings_table($conn);
    $stmt = $conn->prepare("INSERT INTO settings (skey, svalue) VALUES (?, ?) ON DUPLICATE KEY UPDATE svalue = VALUES(svalue)");
    if (!$stmt) return false;
    $stmt->bind_param("ss", $key, $value);
    $res = $stmt->execute();
    $stmt->close();
    return $res;
}

function ensure_transactions_table($conn) {
    $conn->query("CREATE TABLE IF NOT EXISTS transactions (
        `id` INT NOT NULL AUTO_INCREMENT PRIMARY KEY,
        `appointment_id` INT NOT NULL,
        `user_id` INT NOT NULL,
        `amount` DECIMAL(10,2) NOT NULL,
        `method` VARCHAR(50) DEFAULT 'online',
        `status` VARCHAR(50) DEFAULT 'completed',
        `reference` VARCHAR(255) DEFAULT NULL,
        `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP()
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;");
}

function recordTransaction($conn, $appointment_id, $user_id, $amount, $method = 'online', $status = 'completed', $reference = null) {
    ensure_transactions_table($conn);
    $stmt = $conn->prepare("INSERT INTO transactions (appointment_id, user_id, amount, method, status, reference) VALUES (?, ?, ?, ?, ?, ?)");
    if (!$stmt) return false;
    $stmt->bind_param("iidsss", $appointment_id, $user_id, $amount, $method, $status, $reference);
    $res = $stmt->execute();
    $stmt->close();
    return $res;
}

function getTransactionSum($conn, $appointment_id) {
    ensure_transactions_table($conn);
    $stmt = $conn->prepare("SELECT COALESCE(SUM(amount),0) FROM transactions WHERE appointment_id = ? AND status = 'completed'");
    if (!$stmt) return 0;
    $stmt->bind_param("i", $appointment_id);
    $stmt->execute();
    $stmt->bind_result($sum);
    $stmt->fetch();
    $stmt->close();
    return floatval($sum);
}

function getLastTransaction($conn, $appointment_id) {
    ensure_transactions_table($conn);
    $stmt = $conn->prepare("SELECT id, appointment_id, user_id, amount, method, status, reference, created_at FROM transactions WHERE appointment_id = ? ORDER BY created_at DESC LIMIT 1");
    if (!$stmt) return null;
    $stmt->bind_param("i", $appointment_id);
    $stmt->execute();
    $res = $stmt->get_result();
    $row = $res->fetch_assoc();
    $stmt->close();
    return $row ?: null;
}

function getAppointmentReference($conn, $appointment_id) {
    // ensure column exists (best-effort)
    $conn->query("ALTER TABLE appointments ADD COLUMN IF NOT EXISTS payment_reference VARCHAR(191) DEFAULT NULL;");

    $stmt = $conn->prepare("SELECT payment_reference FROM appointments WHERE id = ? LIMIT 1");
    if (!$stmt) return null;
    $stmt->bind_param("i", $appointment_id);
    $stmt->execute();
    $stmt->bind_result($ref);
    if ($stmt->fetch()) {
        $stmt->close();
        if ($ref && trim($ref) !== '') return $ref;
    } else {
        $stmt->close();
    }

    // generate a friendly reference and save it
    $newRef = 'OR-' . date('Ymd') . '-' . str_pad((string)$appointment_id, 4, '0', STR_PAD_LEFT);
    $up = $conn->prepare("UPDATE appointments SET payment_reference = ? WHERE id = ?");
    if ($up) {
        $up->bind_param("si", $newRef, $appointment_id);
        $up->execute();
        $up->close();
    }
    return $newRef;
}
?>
