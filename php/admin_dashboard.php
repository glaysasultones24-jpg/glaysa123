<?php
session_start();
include "db.php";

// ===== CHECK ADMIN =====
// ===== CHECK ADMIN =====
if (!isset($_SESSION['user']) || $_SESSION['user']['role'] !== 'admin') {
    header("Location: index.php");
    exit;
}

$adminMessage = '';
$manageOpen = false;
$adminId = $_SESSION['user']['id'] ?? null;

// small helper to log actions
function log_action($conn, $adminId, $action_type, $target_table, $target_id) {
    $ts = date('Y-m-d H:i:s');
    $stmtLog = $conn->prepare("INSERT INTO action_history (admin_id, action_type, target_table, target_id, timestamp) VALUES (?, ?, ?, ?, ?)");
    if ($stmtLog) {
        $stmtLog->bind_param("issis", $adminId, $action_type, $target_table, $target_id, $ts);
        $stmtLog->execute();
        $stmtLog->close();
    }
}
if(isset($_POST['update'])){
    $stmt = $conn->prepare("UPDATE fixed_schedules SET time_slot=? WHERE id=?");
    $stmt->bind_param("si", $_POST['time_slot'], $_POST['id']);
    $stmt->execute();
}

if(isset($_POST['toggle'])){
    $stmt = $conn->prepare("
        UPDATE fixed_schedules 
        SET is_active = IF(is_active=1,0,1)
        WHERE id=?
    ");
    $stmt->bind_param("i", $_POST['id']);
    $stmt->execute();
}

// ===== HANDLE GET ACTIONS (Delete / Approve / ) =====
if (isset($_GET['action'], $_GET['id'])) {
    $action = $_GET['action'];
    $id = intval($_GET['id']);

    if ($action === 'delete') {
        // Optionally free booked slot
        $stmtSlot = $conn->prepare("SELECT assigned_slot FROM appointments WHERE id=?");
        $stmtSlot->bind_param("i", $id);
        $stmtSlot->execute();
        $stmtSlot->bind_result($assigned_slot);
        $stmtSlot->fetch();
        $stmtSlot->close();

        if (!empty($assigned_slot)) {
            $stmtFree = $conn->prepare("UPDATE available_slots SET is_booked=0 WHERE id=?");
            $stmtFree->bind_param("i", $assigned_slot);
            $stmtFree->execute();
            $stmtFree->close();
        }

        // Soft-delete appointment
        $stmt = $conn->prepare("UPDATE appointments SET is_deleted=1 WHERE id=?");
        $stmt->bind_param("i", $id);
        $stmt->execute();
        $stmt->close();

        // Log action
        if ($adminId) log_action($conn, $adminId, 'delete', 'appointments', $id);

        header("Location: admin_dashboard.php");
        exit;
    }

    elseif ($action === 'approve' || $action === 'reject') {
        $approved = ($action === 'approve') ? 1 : 0;
        $stmt = $conn->prepare("UPDATE appointments SET approved=? WHERE id=?");
        $stmt->bind_param("ii", $approved, $id);
        $stmt->execute();
        $stmt->close();

        // Log action type as approve / deny
        if ($adminId) log_action($conn, $adminId, ($approved ? 'approve' : 'deny'), 'appointments', $id);

        // If admin rejected the appointment, ensure payment status and any pending transactions
        // reflect the rejection so both staff and user dashboards show the updated state.
        if ($approved === 0) {
            // reset appointment payment status
            $upd = $conn->prepare("UPDATE appointments SET payment_status = 'Not Paid' WHERE id = ?");
            if ($upd) { $upd->bind_param("i", $id); $upd->execute(); $upd->close(); }

            // mark any pending transactions for this appointment as rejected
            $u2 = $conn->prepare("UPDATE transactions SET status='rejected' WHERE appointment_id = ? AND status = 'pending'");
            if ($u2) { $u2->bind_param("i", $id); $u2->execute(); $u2->close(); }

            // notify the appointment owner about rejection
            $uid = null;
            $snu = $conn->prepare("SELECT user_id FROM appointments WHERE id = ? LIMIT 1");
            if ($snu) { $snu->bind_param("i", $id); $snu->execute(); $snu->bind_result($uid); $snu->fetch(); $snu->close(); }
            if ($uid) {
                $notifMsg = "Your appointment #$id has been rejected by admin. Payment status reset to Not Paid.";
                $nstmt = $conn->prepare("INSERT INTO notifications (user_id, staff_id, message, is_read, created_at, status) VALUES (?, ?, ?, 0, NOW(), 0)");
                if ($nstmt) { $nstmt->bind_param("iis", $uid, $adminId, $notifMsg); $nstmt->execute(); $nstmt->close(); }
            }
        }

        header("Location: admin_dashboard.php");
        exit;
    }
}

// ===== SERVICE TYPES =====
$serviceTypes = [
    "Wedding",
    "Regular Baptism",
    "Special Baptism",
    "Blessing",
    "Mass Intentions",
    "Pre-Cana Seminar",
    "Certificate Releasing",
    "Funeral"
];

// --- Fetch survey summary ---
$ratingRes = $conn->query("
    SELECT rating, COUNT(*) AS total 
    FROM surveys 
    GROUP BY rating 
    ORDER BY rating ASC
");

$ratingLabels = [];
$ratingData = [];
if ($ratingRes) {
    while ($r = $ratingRes->fetch_assoc()) {
        $ratingLabels[] = $r['rating'];
        $ratingData[] = $r['total'];
    }
}

// Helpful yes/no summary
$helpRes = $conn->query("
    SELECT helpful, COUNT(*) AS total 
    FROM surveys 
    GROUP BY helpful
");

$helpfulLabels = [];
$helpfulData = [];
if ($helpRes) {
    while ($h = $helpRes->fetch_assoc()) {
        $helpfulLabels[] = $h['helpful'];
        $helpfulData[] = $h['total'];
    }
}

// Recent comments (limit 10)
$recentComments = [];
$cRes = $conn->query("
    SELECT s.comments, s.rating, s.helpful, u.name AS user_name, s.created_at 
    FROM surveys s
    JOIN users u ON s.user_id = u.id
    ORDER BY s.created_at DESC
    LIMIT 10
");

if ($cRes) {
    $recentComments = $cRes->fetch_all(MYSQLI_ASSOC);
}


// ===== HANDLE POST REQUESTS =====
if ($_SERVER['REQUEST_METHOD'] === 'POST') {

    // --- TOGGLE ONLINE PAYMENT (admin control) ---
    if (isset($_POST['toggle_online_payment'])) {
        $newVal = isset($_POST['online_payment_value']) && $_POST['online_payment_value'] === '1' ? '1' : '0';
        if (setSetting($conn, 'online_payment_enabled', $newVal)) {
            $adminMessage = "<span style='color:lightgreen;'>Online payment " . ($newVal === '1' ? 'enabled' : 'disabled') . " successfully.</span>";
            if ($adminId) log_action($conn, $adminId, ($newVal === '1' ? 'enable_online_payment' : 'disable_online_payment'), 'settings', 0);
        } else {
            $adminMessage = "<span style='color:red;'>Failed to update online payment setting.</span>";
        }
        // refresh local var for page render
        $onlinePaymentEnabled = intval($newVal);
    }

    // --- ADD USER ---
    if (isset($_POST['add_user'])) {
        $newName = trim($_POST['name']);
        $newEmail = strtolower(trim($_POST['email']));
        $newPassword = $_POST['password'];
        $newRole = strtolower(trim($_POST['role']));
        $contact = trim($_POST['contact'] ?? '');
        $birthday = $_POST['birthday'] ?? '2000-01-01';

        // Validate fullname - require at least first and last name, each starting with a capital letter
        if (empty($newName)) {
            $adminMessage = '<span style="color:red;">Full name is required.</span>';
        } else {
            $nameParts = preg_split('/\s+/', $newName, -1, PREG_SPLIT_NO_EMPTY);
            if (count($nameParts) < 2) {
                $adminMessage = '<span style="color:red;">Please enter at least a first name and a last name.</span>';
            } else {
                $bad = false;
                foreach ($nameParts as $part) {
                    $firstChar = mb_substr($part, 0, 1, 'UTF-8');
                    if ($firstChar !== mb_strtoupper($firstChar, 'UTF-8')) {
                        $bad = true;
                        break;
                    }
                }
                if ($bad) {
                    $adminMessage = '<span style="color:red;">Each name part must start with a capital letter (e.g. Juan Dela Cruz).</span>';
                }
            }
        }

        // Only continue other validations if the name passed
        if (empty($adminMessage)) {
            if (!filter_var($newEmail, FILTER_VALIDATE_EMAIL)) {
                $adminMessage = '<span style="color:red;">Invalid email address.</span>';
            } elseif (strlen($newPassword) < 6) {
                $adminMessage = '<span style="color:red;">Password must be at least 6 characters.</span>';
            } elseif (!in_array($newRole, ['admin','staff'])) {
                $adminMessage = '<span style="color:red;">Invalid role selected.</span>';
            } else {
                $stmtCheck = $conn->prepare("SELECT id FROM users WHERE email=? LIMIT 1");
                $stmtCheck->bind_param("s", $newEmail);
                $stmtCheck->execute();
                $stmtCheck->store_result();

                if ($stmtCheck->num_rows > 0) {
                    $adminMessage = '<span style="color:red;">Email already exists.</span>';
                } else {
                    // Use password_hash for modern password storage
                    $hashedPassword = password_hash($newPassword, PASSWORD_DEFAULT);
                    $createdAt = date('Y-m-d H:i:s');
                    $stmt = $conn->prepare("INSERT INTO users (name, birthday, email, password, role, contact, created_at) VALUES (?, ?, ?, ?, ?, ?, ?)");
                    $stmt->bind_param("sssssss", $newName, $birthday, $newEmail, $hashedPassword, $newRole, $contact, $createdAt);
                    $stmt->execute();
                    $newUserId = $conn->insert_id;
                    $stmt->close();
                    $adminMessage = "<span class='add-success'>$newRole account successfully added.</span>";

                    // Log create user
                    if ($adminId) log_action($conn, $adminId, 'create_user', 'users', $newUserId);
                }
                $stmtCheck->close();
            }
        }
        // Keep Manage Users panel open so admin sees results
        $manageOpen = true;
    }

    // --- RESET PASSWORD ---
    elseif (isset($_POST['reset_password']) && isset($_POST['user_id'])) {
        $userId = intval($_POST['user_id']);
        $tempPassword = bin2hex(random_bytes(4)); // 8 characters temp password
        $hashedTemp = password_hash($tempPassword, PASSWORD_DEFAULT);

        $stmt = $conn->prepare("UPDATE users SET password=? WHERE id=?");
        $stmt->bind_param("si", $hashedTemp, $userId);
        $stmt->execute();
        $stmt->close();

        $adminMessage = "<span style='color:lightgreen;'>Temporary password for user ID $userId is <strong>$tempPassword</strong>. Inform the user to reset it.</span>";
        $manageOpen = true;

        // Log reset password
        if ($adminId) log_action($conn, $adminId, 'reset_password', 'users', $userId);
    }

    // --- NEW APPOINTMENT (ADMIN ENTRY) ---
    elseif (isset($_POST['submit_appointment'])) {
        $user_id = $_SESSION['user']['id'];
        $type = $_POST['appointment_type'] ?? '';
        $appointment_date = $_POST['appointment_date'] ?? '';

        $extra_info_array = [];
        if ($type === 'Funeral') {
            $extra_info_array['deceased_name']  = $_POST['deceased_name'] ?? '';
            $extra_info_array['family_contact'] = $_POST['family_contact'] ?? '';
            $extra_info_array['death_date']     = $_POST['death_date'] ?? '';
            $extra_info_array['funeral_date']   = $_POST['funeral_date'] ?? '';
        }
        $extra_info_json = json_encode($extra_info_array);

        $uploaded_files = [];
        if (!empty($_FILES['requirements']['tmp_name'][0])) {
            foreach ($_FILES['requirements']['tmp_name'] as $index => $tmp) {
                $filename = "uploads/" . time() . "_" . basename($_FILES['requirements']['name'][$index]);
                if (move_uploaded_file($tmp, $filename)) $uploaded_files[] = $filename;
            }
        }
        $requirements_json = json_encode($uploaded_files);

        $stmt = $conn->prepare("INSERT INTO appointments (user_id, type, appointment_date, extra_info, requirements, created_at) VALUES (?, ?, ?, ?, ?, ?)");
        $createdAt = date('Y-m-d H:i:s');
        $stmt->bind_param("isssss", $user_id, $type, $appointment_date, $extra_info_json, $requirements_json, $createdAt);
        $stmt->execute();
        $newAppId = $conn->insert_id;
        $stmt->close();
        $adminMessage = "<span style='color:lightgreen;'>Appointment successfully created.</span>";

        // Log appointment creation
        if ($adminId) log_action($conn, $adminId, 'create_appointment', 'appointments', $newAppId);
    }
}
// ===== FETCH DATA =====
$res = $conn->query("
    SELECT a.*, u.name, s.slot_datetime
    FROM appointments a
    JOIN users u ON a.user_id = u.id
    LEFT JOIN available_slots s ON a.assigned_slot = s.id
    WHERE a.is_deleted = 0
    GROUP BY a.id
    ORDER BY a.appointment_date DESC
");

$slots = $conn->query("SELECT * FROM available_slots WHERE is_deleted=0 ORDER BY slot_datetime ASC");

$slotServices = [];
$servicesRes = $conn->query("SELECT slot_id, service_type FROM slot_services");
while ($srv = $servicesRes->fetch_assoc()) {
    $slotServices[$srv['slot_id']][] = $srv['service_type'];
}

// ===== ADMIN PROFILE (for topbar) =====
$admin = $_SESSION['user'] ?? null;
$adminName  = htmlspecialchars($admin['name'] ?? 'Admin');
$adminEmail = htmlspecialchars($admin['email'] ?? '');
$adminRole  = htmlspecialchars($admin['role'] ?? 'admin');
$adminInitial = !empty($admin['name']) ? mb_strtoupper(mb_substr($admin['name'], 0, 1)) : 'A';

// Make add-user panel message consistent with earlier variable
$addUserMessage = $adminMessage;

// Online payment setting (0/1)
$onlinePaymentEnabled = 0;
try {
    $val = getSetting($conn, 'online_payment_enabled', '0');
    $onlinePaymentEnabled = intval($val);
} catch (Exception $e) {
    $onlinePaymentEnabled = 0;
}

// Logic to handle multiple insertions
if (isset($_POST['add_custom_slot'])) {
    $svc = $_POST['service_type'];
    $days = $_POST['days'] ?? []; // Array of selected days
    $times = $_POST['times'] ?? []; // Array of selected times
    $bapType = ($svc === 'Baptism') ? $_POST['baptism_type'] : null;

    if (empty($days) || empty($times)) {
        $adminMessage = "Error: Please select at least one day and one time.";
    } else {
        $count = 0;
        $stmt = $conn->prepare("INSERT INTO custom_slots (service_type, slot_date, slot_time, baptism_type) VALUES (?, ?, ?, ?)");
        
        foreach ($days as $dayName) {
            // Convert Day Name (e.g., 'Monday') to the next occurring date for that day
            $date = date('Y-m-d', strtotime("next $dayName"));
            
            foreach ($times as $time) {
                $stmt->bind_param("ssss", $svc, $date, $time, $bapType);
                $stmt->execute();
                $count++;
            }
        }
        $adminMessage = "Successfully added $count slots!";
        $stmt->close();
    }
}
// logic for admin_dashboard.php
if (isset($_POST['apply_schedule'])) {
    $service = $_POST['service_type'];
    $bapType = ($service === 'Baptism') ? $_POST['baptism_type'] : null;
    $selectedDays = $_POST['days'] ?? [];
    $selectedTimes = $_POST['times'] ?? [];

    if (!empty($selectedDays) && !empty($selectedTimes)) {
        // Clear existing overrides for these specific days to "Edit" them
        foreach ($selectedDays as $day) {
            $stmt = $conn->prepare("DELETE FROM service_overrides WHERE service_type = ? AND day_name = ? AND (baptism_type = ? OR baptism_type IS NULL)");
            $stmt->bind_param("sss", $service, $day, $bapType);
            $stmt->execute();

            // Insert new edited slots
            foreach ($selectedTimes as $time) {
                $ins = $conn->prepare("INSERT INTO service_overrides (service_type, day_name, time_slot, baptism_type) VALUES (?, ?, ?, ?)");
                $ins->bind_param("ssss", $service, $day, $time, $bapType);
                $ins->execute();
            }
        }
        $adminMessage = "Schedule updated successfully!";
    }
}

// 2. Action History Data
$historySql = "SELECT ah.*, admin.name AS admin_name, u.name AS target_user_name 
               FROM action_history ah 
               LEFT JOIN users admin ON ah.admin_id = admin.id 
               LEFT JOIN users u ON ah.target_table = 'users' AND ah.target_id = u.id
               ORDER BY ah.timestamp DESC LIMIT 50";
$historyRes = $conn->query($historySql);

// --- 1. COUNT TOTAL USERS ---
$userCountRes = $conn->query("SELECT COUNT(*) as total FROM users WHERE role = 'user'");
$totalUsers = ($userCountRes) ? $userCountRes->fetch_assoc()['total'] : 0;

// --- 2. FETCH ALL TRANSACTIONS ---
// Find the transaction SQL and add: WHERE a.is_deleted = 0
$transSql = "SELECT t.*, u.name AS user_name, a.type AS service_type, a.price AS total_price 
             FROM transactions t 
             JOIN users u ON t.user_id = u.id 
             JOIN appointments a ON t.appointment_id = a.id
             WHERE a.is_deleted = 0 
             ORDER BY t.id DESC";
$transRes = $conn->query($transSql);

// Find the section where you handle $_GET['action']
if (isset($_GET['action']) && isset($_GET['id'])) {
    $id = intval($_GET['id']);
    $action = $_GET['action'];

    if ($action === 'restore_appointment') {
        $conn->query("UPDATE appointments SET is_deleted = 0 WHERE id = $id");
        echo "success"; // This tells the JS to stay on the page
        exit;
    } elseif ($action === 'perm_delete') {
        $conn->query("DELETE FROM appointments WHERE id = $id");
        echo "success";
        exit;
    }
}
?>

<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<title>Admin Panel</title>
<link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/css/bootstrap.min.css" rel="stylesheet">
<link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.5.0/css/all.min.css">
<link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.4.2/css/all.min.css">
<style>
/* ===================== GENERAL RESET ===================== */
* {
    margin: 0;
    padding: 0;
    box-sizing: border-box;
    font-family: 'Segoe UI', Tahoma, Geneva, Verdana, sans-serif;
}

body {
    background: url("../image/st therese.jpg") no-repeat center center fixed;
    background-size: cover;
    color: #fff;
    line-height: 1.8;
    padding: 20px;
}

body::before {
    content: "";
    position: fixed;
    top: 0;
    left: 0;
    width: 100%;
    height: 100%;
    background: url("../image/st therese.jpg") no-repeat center center fixed;
    background-size: cover;
    filter: blur(8px);
    z-index: -1;
}
/* Requirements / View Document links */
.req-link {
    color: #fff;           /* white text */
    text-decoration: underline; /* optional, to show it's clickable */
}

.req-link:hover {
    color: #ccc;           /* slightly lighter on hover */
}


/* ===================== TOP BAR ===================== */
.topbar {
    display: flex;
    justify-content: space-between;
    align-items: center;
    padding: 16px 24px;
    background: rgba(0, 0, 0, 0.85);
    backdrop-filter: blur(10px);
    gap: 18px;
    position: sticky;
    top: 0;
    z-index: 1000;
    border-bottom: 3px solid #FFB800;
    color: #fff;
    flex-wrap: wrap;
}

.topbar a, .topbar button {
    color: #222831;
    text-decoration: none;
    background: #FFB800;
    border: none;
    border-radius: 8px;
    cursor: pointer;
    font-weight: 900;
    padding: 12px 20px;
    font-size: 16px;
    transition: all 0.3s ease;
    text-transform: uppercase;
    letter-spacing: 0.5px;
}

.topbar a:hover, .topbar button:hover {
    background: #e6a200;
    transform: scale(1.05);
}

.trash-link {
    color: #222831 !important;
}

/* Slightly lower the logout button for visual offset */
.topbar .logout-btn {
    transform: translateY(4px);
    transition: transform 0.2s ease;
}

/* ===================== PROFILE OVERLAY ===================== */
/* ===================== PROFILE OVERLAY ===================== */
.profile-overlay {
    display: none; /* Controlled by JS */
    position: fixed;
    top: 0; left: 0;
    width: 100%; height: 100%;
    background: rgba(0, 0, 0, 0.85);
    backdrop-filter: blur(10px);
    justify-content: center;
    align-items: center;
    z-index: 2000;
}

.profile-card {
    background: linear-gradient(145deg, #2f3640, #1e2228);
    border: 2px solid #FFB800;
    border-radius: 16px;
    width: 450px;
    max-width: 95%;
    max-height: 90vh; /* Prevents card from going off screen */
    overflow-y: auto;
    padding: 40px;
    text-align: center;
    color: #dfd0b8;
    box-shadow: 0 20px 50px rgba(0, 0, 0, 0.8);
    position: relative;
    display: flex;
    flex-direction: column;
    align-items: center;
    transition: all 0.3s ease;
}

/* Close Button */
.profile-card .close-btn {
    position: absolute;
    top: 15px; right: 20px;
    background: transparent;
    border: none;
    color: #FFB800;
    font-size: 24px;
    cursor: pointer;
    line-height: 1;
    transition: 0.3s;
}

.profile-card .close-btn:hover {
    color: #ef476f;
    transform: scale(1.2) rotate(90deg);
}

.profile-avatar {
    color: #948979;
    margin-bottom: 10px;
}

.profile-card h3 {
    margin: 10px 0;
    font-size: 24px;
    color: #FFB800;
}

.profile-info {
    width: 100%;
    background: rgba(255, 255, 255, 0.03);
    padding: 15px;
    border-radius: 10px;
    margin-bottom: 20px;
    text-align: left;
}

.profile-info div {
    margin: 5px 0;
    font-size: 14px;
}

.profile-info strong { color: #FFB800; margin-right: 5px; }

/* Password Form Styling */
#passwordForm {
    display: flex;
    flex-direction: column;
    gap: 15px;
    width: 100%;
    margin: 20px 0;
    text-align: left;
}

#passwordForm label {
    color: #FFB800;
    font-size: 13px;
    font-weight: 600;
    margin-bottom: -10px;
}

#passwordForm input {
    background: rgba(0, 0, 0, 0.2);
    border: 1px solid #444;
    border-radius: 8px;
    padding: 12px;
    color: #fff;
    width: 100%;
}

#passwordForm input:focus {
    border-color: #FFB800;
    outline: none;
}

/* Action Buttons */
.btn-action {
    background: #FFB800;
    color: #1e2228;
    width: 100%;
    padding: 14px;
    border: none;
    border-radius: 10px;
    cursor: pointer;
    font-weight: 900;
    text-transform: uppercase;
    transition: 0.3s;
    margin-top: 10px;
}

.btn-action:hover {
    background: #e6a200;
    transform: translateY(-2px);
}

.logout-btn {
    background: #ef476f !important;
    color: #fff !important;
    margin-top: 20px;
}

/* Custom Scrollbar for the card */
.profile-card::-webkit-scrollbar { width: 5px; }
.profile-card::-webkit-scrollbar-thumb { background: #FFB800; border-radius: 10px; }
/* ===================== NAVIGATION ===================== */
.admin-nav {
    display: flex;
    gap: 20px;
    padding: 10px 20px;
    background: rgba(0,0,0,0.5);
    backdrop-filter: blur(8px);
    justify-content: flex-end; /* Align items to the right */
}

.admin-nav a {
    color: #fff;
    text-decoration: none;
    font-weight: 500;
    padding: 6px 12px;
    border-radius: 6px;
    transition: background 0.3s;
}

.admin-nav a:hover {
    background: rgba(255,255,255,0.2);
}

/* ===================== ADD USER PANEL ===================== */
.add-admin {
    background: linear-gradient(145deg, rgba(34, 40, 49, 0.98), rgba(20, 25, 32, 0.95));
    padding: 28px 32px;
    margin: 25px auto;
    max-width: 500px;
    border-radius: 12px;
    border: 1px solid #FFB800;
    box-shadow: 0 10px 30px rgba(0, 0, 0, 0.6);
}

.add-admin form {
    display: flex;
    flex-direction: column;
    gap: 12px;
}

.add-admin input, .add-admin select, .add-admin button {
    padding: 16px 18px;
    border-radius: 8px;
    border: 2px solid #FFB800;
    font-size: 18px;
}

/* Light color for Add buttons */
.add-admin button {
    background: #f0f0f0;
    color: #333;
    cursor: pointer;
    transition: background 0.3s;
}

.add-admin button:hover {
    background: #e0e0e0;
}

/* ===================== MANAGE USERS TABLE ===================== */
.manage-users table {
    width: 100%;
    border-collapse: collapse;
}

.manage-users th, .manage-users td {
    border: 1px solid #555;
    padding: 16px 18px;
    text-align: left;
    color: #fff;
    font-size: 16px;
}

/* ===================== ACTION BUTTONS (LIGHT COLOR) ===================== */
.reset-btn,
.actions a.btn-details,
.actions a {
    padding: 10px 14px;
    background: #f0f0f0;  /* light gray background */
    color: #333;           /* dark text for contrast */
    border: none;
    border-radius: 6px;
    cursor: pointer;
    font-size: 16px;
    text-decoration: none;
    display: inline-block;
    transition: background 0.3s, color 0.3s;
    margin: 4px;
}

.reset-btn:hover,
.actions a.btn-details:hover,
.actions a:hover {
    background: #e0e0e0;   /* slightly darker on hover */
    color: #000;
}

/* ===================== TABLES ===================== */
table {
    width: 95%;
    margin: 25px auto;
    border-collapse: collapse;
    background: linear-gradient(145deg, rgba(34, 40, 49, 0.98), rgba(20, 25, 32, 0.95));
    border-radius: 12px;
    overflow: hidden;
    box-shadow: 0 12px 35px rgba(0, 0, 0, 0.7);
}
/* ===================== SCHEDULE MANAGEMENT COLORS ===================== */
table tr td span.approved,
table tr td span.denied {
    font-weight: 200;
    color: #fff;
    padding: 4px 8px;
    border-radius: 6px;
}

table tr td span.approved {
    background-color: #00b894; /* same green as appointments */
}

table tr td span.denied {
    background-color: #d63031; /* same red as appointments */
}

/* Make Schedule Management action links match appointment buttons */
table tr td a {
    padding: 6px 10px;
    background: #f0f0f0;
    color: #333;
    border-radius: 6px;
    text-decoration: none;
    font-weight: 500;
    transition: background 0.3s, color 0.3s;
}

table tr td a:hover {
    background: #e0e0e0;
    color: #000;
}


th, td {
    padding: 20px 24px;
    border-bottom: 1px solid rgba(255, 255, 255, 0.1);
    text-align: left;
    color: #dfd0b8;
    font-size: 18px;
    letter-spacing: 0.3px;
}

th {
    background: #FFB800;
    color: #222831;
    font-weight: 900;
    text-transform: uppercase;
    letter-spacing: 0.5px;
}

tr:nth-child(even) {
    background: rgba(255,255,255,0.05);
}

/* ===== YEAR SECTIONS ===== */
.year-section {
    margin: 25px auto;
    width: 95%;
    border-radius: 12px;
    overflow: hidden;
    background: linear-gradient(145deg, rgba(34, 40, 49, 0.98), rgba(20, 25, 32, 0.95));
    border: 1px solid rgba(255, 255, 255, 0.08);
}

.year-header {
    background: linear-gradient(145deg, #FFB800, #e6a200);
    padding: 18px 24px;
    cursor: pointer;
    display: flex;
    align-items: center;
    gap: 12px;
    user-select: none;
    transition: background 0.3s ease;
}

.year-header:hover {
    background: linear-gradient(145deg, #e6a200, #d49000);
}

.year-header h4 {
    margin: 0;
    color: #222831;
    font-size: 22px;
    font-weight: 900;
    letter-spacing: 0.5px;
}

.year-toggle {
    display: inline-block;
    transition: transform 0.3s ease;
    font-size: 16px;
    color: #fff;
}

.year-section.collapsed .year-toggle {
    transform: rotate(-90deg);
}

.year-section.collapsed .year-table {
    display: none !important;
}
.year-table tr:nth-child(odd) {
    background-color: rgba(0,0,0,0.25); /* darker row for contrast */
}       
.year-table tr:nth-child(even) {
    background-color: rgba(255,255,255,0.04); /* subtle lighter row (not bright white) */
}
.year-table tr:hover {
    background-color: rgba(255,255,255,0.10); /* clearer hover highlight */
}
.appointment-count {
    font-size: 18px;
    color: rgba(255, 255, 255, 0.9);
    font-weight: 900;
}

/* ===================== STATUS BADGES ===================== */
.pending { color: #D4A961; font-weight: 900; font-size: 18px; }
.approved { color: #5FD68D; font-weight: 900; font-size: 18px; }
.denied { color: #D66B5F; font-weight: 900; font-size: 18px; }

.payment-full { color: #5FD68D; font-weight: 900; font-size: 18px; }    /* soft green */
.payment-half { color: #D4A961; font-weight: 900; font-size: 18px; }    /* soft orange */
.payment-notpaid { color: #D66B5F; font-weight: bold; } /* soft red */

.status-badge { padding: 6px 12px; border-radius: 6px; color: #fff; font-weight: bold; font-size: 16px; }
.approved-badge { background: #16a085; }  /* teal */
.pending-badge { background: #f39c12; color: #111; } /* orange with dark text */
.denied-badge { background: #e74c3c; }    /* red */

/* Add-user success message styling */
.add-success {
    display: inline-block;
    background: #b7f5b0; /* light green */
    color: #000;          /* black text */
    padding: 6px 10px;
    border-radius: 8px;
    font-weight: 600;
}

/* Password field with toggle (icon button) */
.password-field { display: flex; gap: 8px; align-items: center; position: relative; }
.password-field input[type="password"], .password-field input[type="text"] { flex: 1; padding-right: 44px; }
.pwd-toggle {
    position: absolute;
    right: 10px;
    top: 50%;
    transform: translateY(-50%);
    background: transparent; /* no green background */
    color: #000; /* black icon */
    border: none;
    width: 28px;
    height: 28px;
    display: inline-flex;
    align-items: center;
    justify-content: center;
    cursor: pointer;
    padding: 0;
}
.pwd-toggle i { font-size: 16px; }

/* ===================== DETAILS MODAL ===================== */
.details-modal {
    display: none; /* hidden by default */
    position: fixed;
    z-index: 3000;
    left: 0;
    top: 0;
    width: 100%;
    height: 100%;
    background: rgba(0,0,0,0.7);
    justify-content: center;
    align-items: center;
}

.details-content {
    background: linear-gradient(145deg, rgba(34, 40, 49, 0.98), rgba(20, 25, 32, 0.95));
    padding: 35px 40px;
    width: 600px;
    max-width: 95%;
    border-radius: 14px;
    max-height: 90%;
    overflow-y: auto;
    color: #dfd0b8;
    border: 1px solid #FFB800;
    position: relative;
    box-shadow: 0 15px 45px rgba(0, 0, 0, 0.8);
}
.details-content .close-btn {
    position: absolute;
    top: 15px;
    right: 20px;
    background: none;
    border: none;
    font-size: 24px;
    color: #FFB800;
    cursor: pointer;
}

.details-content h2 {
    color: #FFB800;
    font-size: 26px;
    margin-bottom: 25px;
    border-bottom: 2px solid #FFB800;
    padding-bottom: 15px;
    text-align: center;
}

.details-grid {
    display: grid;
    grid-template-columns: 1fr 2fr;
    gap: 16px;
    margin-bottom: 20px;
    font-size: 18px;
}

.details-label { font-weight: 700; color: #FFB800; font-size: 18px; }
.details-value { color: #dfd0b8; font-size: 18px; }

.details-content button {
    display: block;
    margin: 0 auto;
    padding: 12px 18px;
    border: none;
    border-radius: 8px;
    background: #f0f0f0;
    color: #333;
    cursor: pointer;
    font-size: 16px;
    font-weight: 600;
}

.details-content button:hover {
    background: #e0e0e0;
}

.search-bar {
    width: 95%;
    margin: 25px auto;
    text-align: center;
}

.search-bar h3 {
    color: #FFB800;
    font-size: 26px;
    border-bottom: 2px solid #FFB800;
    padding-bottom: 15px;
    margin-bottom: 20px;
    letter-spacing: 0.5px;
}

.search-bar input {
    width: 350px;
    max-width: 95%;
    padding: 14px 18px;
    border-radius: 8px;
    border: 2px solid #FFB800;
    font-size: 16px;
    background: rgba(255, 255, 255, 0.95);
    color: #222831;
}

/* ===================== RESPONSIVE ===================== */
@media (max-width: 768px) {
    .details-grid {
        grid-template-columns: 1fr;
    }

    .topbar {
        flex-direction: column;
        align-items: flex-start;
    }

    .admin-nav {
        flex-direction: column;
        gap: 10px;
    }

    .search-bar input {
        width: 100%;
    }
}

/* ===================== ADD USER PANEL (TOGGLE STYLE) ===================== */
.btn-toggle {
    background: #bb1717;
    color: #333;
    border: none;
    border-radius: 6px;
    padding: 8px 16px;
    cursor: pointer;
    font-weight: 500;
    transition: background 0.3s;
}

.btn-toggle:hover {
    background: #d60b0b;
}

.add-user-panel form {
    display: flex;
    flex-direction: column;
    gap: 12px;
}

.add-user-panel input, .add-user-panel select, .add-user-panel button {
    padding: 12px 14px;
    border-radius: 6px;
    border: 1px solid #ccc;
    font-size: 16px;
}

/* Light color for Add User buttons */
/* ===================== ADD USER ACCOUNT BUTTON STYLE ===================== */
.add-user-panel button,
.add-admin button {
    background: #00b894;        /* unified green color */
    color: #fff;
    border: none;
    border-radius: 6px;
    padding: 10px 14px;
    font-weight: 600;
    cursor: pointer;
    font-size: 14px;
    transition: background 0.3s ease, transform 0.2s ease;
}

.add-user-panel button:hover,
.add-admin button:hover {
    background: #019870;        /* darker green on hover */
    transform: scale(1.03);
}


/* Hide Manage Users and Add User Account by default */
.manage-users,
.add-user-panel {
    max-height: 0 !important;
    overflow: hidden !important;
    margin: 10px auto; /* center by default */
    transition: max-height 0.5s ease;
    display: none; /* hidden until opened */
}

/* Show when toggled */
.manage-users.open,
.add-user-panel.open {
    display: block;
    max-height: 1200px !important;
}
/* Make add-user panel narrower and centered when visible */
.add-user-panel {
    width: 480px;
    max-width: 95%;
    background: rgba(34,40,49,0.95);
    padding: 18px;
    border-radius: 10px;
    box-shadow: 0 8px 20px rgba(0,0,0,0.45);
}

.add-user-panel h3 {
    margin-top: 0;
    color: #fff;
    text-align: center;
}
/* ===== SURVEY AREA ===== */
.survey-area {
    display: flex;
    gap: 20px;
    flex-wrap: wrap;
    justify-content: space-between;
    margin: 30px 0;
}

/* Card base style */
.survey-card {
    background: linear-gradient(145deg, rgba(34,40,49,0.98), rgba(20,25,32,0.95));
    border-radius: 15px;    
    padding: 30px 35px;
    flex: 1 1 300px;
    border: 1px solid rgba(255, 255, 255, 0.08);
    box-shadow: 0 10px 30px rgba(0, 0, 0, 0.6);
    color: #dfd0b8;
    transition: all 0.3s ease;
}

.survey-card:hover {
    transform: translateY(-8px);
    box-shadow: 0 15px 40px rgba(0, 0, 0, 0.8);
    border-color: #FFB800;
}

.survey-card h4 {
    font-size: 22px;
    margin-bottom: 20px;
    border-bottom: 2px solid #FFB800;
    padding-bottom: 15px;
    color: #FFB800;
    font-weight: 900;
    letter-spacing: 0.5px;
}

/* Chart styling */
.chart-card canvas {
    display: block;
    margin: 0 auto;
    max-width: 100%;
    height: 200px !important;
}

/* Feedback card specific */
.feedback-card {
    flex: 1 1 100%;
    max-height: 300px;
    overflow-y: auto;
    padding: 20px;
    background: linear-gradient(145deg, rgba(45,52,61,0.9), rgba(34,40,49,0.95));
}

.recent-comments {
    display: flex;
    flex-direction: column;
    gap: 12px;
}

.comment-item {
    padding: 12px 15px;
    background: rgba(0,184,148,0.05);
    border-left: 4px solid #00b894;
    border-radius: 10px;
    transition: background 0.3s ease;
}

.comment-item:hover {
    background: rgba(0,184,148,0.15);
}

.comment-text {
    margin-top: 6px;
    color: #ddd;
    line-height: 1.5;
}

.comment-item .small {
    font-size: 12px;
    color: #aaa;
}

/* Responsive */
@media(max-width:768px){
    .survey-area {
        flex-direction: column;
    }

    .feedback-card {
        max-height: 400px;
    }
}
/* ===== SMALL SLIDE FOOTER ===== */
.developer-footer {
  background: rgba(0,0,0,0.7);
  border-top: 1px solid rgba(255,255,255,0.15);
  padding: 6px 10px;
  text-align: center;
  font-size: 11px;
}

.footer-title {
  font-size: 10px;
  color: #aaa;
  margin-bottom: 4px;
  letter-spacing: 1px;
  text-transform: uppercase;
}

.developer-carousel {
  overflow: hidden;
  position: relative;
  height: 18px;
}

.carousel-container {
  display: flex;
  transition: transform 0.5s ease;
}

.carousel-slide {
  min-width: 100%;
  text-align: center;
  font-weight: 500;
  color: #f1f1f1;
}
/* ===== SCHEDULE DISPLAY ===== */
.schedule-display { margin: 20px 0; }
.schedule-grid { display: grid; grid-template-columns: repeat(auto-fit, minmax(280px, 1fr)); gap: 20px; margin-top: 20px; }
.schedule-card {
    background: linear-gradient(145deg, rgba(34,40,49,0.98), rgba(20,25,32,0.95));
    border: 2px solid rgba(255, 184, 0, 0.3);
    border-radius: 12px;
    padding: 24px 28px;
    box-shadow: 0 8px 20px rgba(0,0,0,0.5);
    transition: all 0.3s ease;
    color: #dfd0b8;
}

.schedule-card:hover {
    transform: translateY(-6px);
    box-shadow: 0 14px 35px rgba(255, 184, 0, 0.15);
    border-color: #FFB800;
}

.schedule-card h4 { 
    color: #FFB800; 
    margin: 0 0 18px 0; 
    font-size: 20px;
    font-weight: 900;
    letter-spacing: 0.5px;
}
.schedule-card p { 
    color: #dfd0b8; 
    margin: 10px 0; 
    line-height: 1.8; 
    font-size: 17px;
}
.schedule-card strong { 
    color: #FFB800;
    font-weight: 900;
}

/* RESPONSIVE - TABLET & MOBILE */
@media (max-width: 1024px) {
    body {
        padding: 10px;
    }
    .topbar {
        flex-direction: column;
        gap: 10px;
    }
    table {
        width: 100%;
        margin: 15px auto;
        font-size: 14px;
    }
    table th, table td {
        padding: 8px;
        font-size: 12px;
    }
    .search-bar input {
        width: 90%;
        font-size: 14px;
    }
}

@media (max-width: 768px) {
    body {
        padding: 8px;
        font-size: 13px;
    }
    .topbar {
        flex-direction: column;
        align-items: stretch;
        gap: 8px;
    }
    .topbar > div {
        display: flex;
        flex-direction: column;
        gap: 8px;
    }
    .topbar a, .topbar button {
        width: 100%;
        padding: 10px;
        font-size: 12px;
    }
    table {
        width: 100%;
        margin: 10px auto;
        font-size: 12px;
    }
    table th, table td {
        padding: 6px;
        font-size: 11px;
    }
    .survey-area {
        flex-direction: column;
        gap: 15px;
    }
    .survey-card {
        flex: 1 1 100%;
        padding: 20px;
    }
    .details-grid {
        grid-template-columns: 1fr;
    }
    .details-content {
        width: 95%;
        padding: 20px;
    }
    .search-bar {
        width: 100%;
        margin: 15px 0;
    }
    .search-bar input {
        width: 100%;
        font-size: 13px;
    }
    .add-user-panel {
        width: 95%;
        padding: 15px;
        margin: 10px auto;
    }
    .schedule-grid {
        grid-template-columns: 1fr;
    }
}

@media (max-width: 480px) {
    body {
        padding: 5px;
        font-size: 12px;
    }
    .topbar {
        padding: 8px;
    }
    .topbar a, .topbar button {
        font-size: 11px;
        padding: 8px;
    }
    table {
        font-size: 10px;
    }
    table th, table td {
        padding: 4px;
        font-size: 9px;
    }
    .survey-card h4 {
        font-size: 16px;
    }
    .details-content h2 {
        font-size: 18px;
    }
    .details-label, .details-value {
        font-size: 14px;
    }
}
/* Container for the Add Slot Section */
.add-slot-container {
    background: #ffffff;
    border-radius: 8px;
    padding: 25px;
    margin: 20px 0;
    box-shadow: 0 4px 6px rgba(0,0,0,0.1);
    border: 1px solid #e0e0e0;
}

.add-slot-container h3 {
    margin-top: 0;
    color: #333;
    font-size: 1.25rem;
    border-bottom: 2px solid #4CAF50;
    padding-bottom: 10px;
    margin-bottom: 20px;
}

/* Flexbox Layout for the Form */
.slot-form {
    display: flex;
    flex-wrap: wrap;
    gap: 20px;
    align-items: flex-end;
}

.form-group {
    display: flex;
    flex-direction: column;
    gap: 8px;
    flex: 1;
    min-width: 200px;
}

.form-group label {
    font-weight: 600;
    font-size: 0.9rem;
    color: #555;
}

/* Input & Select Styling */
.slot-form select, 
.slot-form input {
    padding: 10px;
    border: 1px solid #ccc;
    border-radius: 4px;
    font-size: 14px;
    transition: border-color 0.3s;
}

.slot-form select:focus, 
.slot-form input:focus {
    border-color: #4CAF50;
    outline: none;
}

/* Button Styling */
.btn-add-slot {
    background-color: #4CAF50;
    color: white;
    padding: 11px 25px;
    border: none;
    border-radius: 4px;
    cursor: pointer;
    font-weight: bold;
    font-size: 14px;
    transition: background 0.3s ease;
    height: 40px;
}

.btn-add-slot:hover {
    background-color: #45a049;
}

/* Validation Alert Styles */
.admin-alert {
    padding: 15px;
    margin-bottom: 20px;
    border-radius: 4px;
}
.alert-success { background-color: #dff0d8; color: #3c763d; border: 1px solid #d6e9c6; }
.alert-error { background-color: #f2dede; color: #a94442; border: 1px solid #ebccd1; }
/* Container for multiple selection chips */
.checkbox-group {
    display: flex;
    flex-wrap: wrap;
    gap: 8px;
    margin-top: 5px;
}

/* Hide actual checkbox but style the label like a button */
.checkbox-group input[type="checkbox"] {
    display: none;
}

.checkbox-group label {
    padding: 8px 15px;
    border: 1px solid #ddd;
    border-radius: 20px;
    cursor: pointer;
    font-size: 13px;
    background: #f9f9f9;
    transition: all 0.2s ease;
    user-select: none;
}

.checkbox-group input[type="checkbox"]:checked + label {
    background-color: #4CAF50;
    color: white;
    border-color: #4CAF50;
}

.form-section-title {
    font-weight: bold;
    display: block;
    margin-bottom: 10px;
    color: #444;
}
/* Card Container */
.schedule-manager-card {
    background: #ffffff;
    border-radius: 12px;
    padding: 30px;
    margin: 25px 0;
    box-shadow: 0 10px 25px rgba(0,0,0,0.05);
    border: 1px solid #edf2f7;
    font-family: 'Segoe UI', Roboto, Helvetica, Arial, sans-serif;
}

.schedule-header {
    border-bottom: 2px solid #f1f5f9;
    margin-bottom: 25px;
    padding-bottom: 15px;
}

.schedule-header h3 {
    color: #1a202c;
    font-size: 1.5rem;
    margin: 0;
    letter-spacing: -0.5px;
}

.section-label {
    display: block;
    font-size: 0.85rem;
    font-weight: 700;
    text-transform: uppercase;
    color: #718096;
    margin-bottom: 12px;
    letter-spacing: 1px;
}

/* Choice Grid */
.selection-grid {
    display: flex;
    flex-wrap: wrap;
    gap: 10px;
    margin-bottom: 25px;
}

/* Hidden Native Checkbox */
.selection-grid input[type="checkbox"] {
    display: none;
}

/* Professional Chip Style */
.selection-grid label {
    display: inline-block;
    padding: 10px 20px;
    background: #f8fafc;
    border: 1px solid #e2e8f0;
    border-radius: 8px;
    color: #4a5568;
    font-size: 0.9rem;
    font-weight: 600;
    cursor: pointer;
    transition: all 0.2s ease;
    text-align: center;
    min-width: 100px;
}

.selection-grid label:hover {
    border-color: #4CAF50;
    background: #f0fff4;
}

.selection-grid input[type="checkbox"]:checked + label {
    background-color: #4CAF50;
    color: white;
    border-color: #45a049;
    box-shadow: 0 4px 12px rgba(76, 175, 80, 0.2);
}

/* Action Button */
.btn-submit-slots {
    background: #2d3748;
    color: white;
    padding: 14px 40px;
    border: none;
    border-radius: 8px;
    font-weight: 700;
    text-transform: uppercase;
    letter-spacing: 1px;
    cursor: pointer;
    transition: background 0.3s;
    width: 100%;
    margin-top: 10px;
}

.btn-submit-slots:hover {
    background: #1a202c;
}

.service-select {
    width: 100%;
    max-width: 400px;
    padding: 12px;
    border-radius: 8px;
    border: 1px solid #e2e8f0;
    margin-bottom: 25px;
    font-size: 1rem;
}
/* Container styling */
.admin-card-container {
    background: #ffffff;
    border-radius: 12px;
    border: 1px solid #e2e8f0;
    box-shadow: 0 4px 20px rgba(0, 0, 0, 0.03);
    overflow: hidden;
    margin: 30px 0;
}

.card-header-gradient {
    background: #1e293b; /* Dark Slate */
    padding: 20px 25px;
    border-bottom: 1px solid #e2e8f0;
}

.card-header-gradient h3 {
    color: #ffffff;
    margin: 0;
    font-size: 1.25rem;
    font-weight: 600;
    letter-spacing: 0.5px;
}

.card-body {
    padding: 25px;
}

.section-title {
    font-size: 0.75rem;
    font-weight: 800;
    color: #64748b;
    text-transform: uppercase;
    letter-spacing: 1.5px;
    margin-bottom: 15px;
    display: flex;
    align-items: center;
}

.section-title::after {
    content: "";
    flex: 1;
    height: 1px;
    background: #f1f5f9;
    margin-left: 15px;
}

/* The Selection Grid */
.modern-grid {
    display: grid;
    grid-template-columns: repeat(auto-fill, minmax(110px, 1fr));
    gap: 12px;
    margin-bottom: 30px;
}

.grid-item {
    position: relative;
}

.grid-item input[type="checkbox"] {
    position: absolute;
    opacity: 0;
    cursor: pointer;
    height: 0; width: 0;
}

.grid-item label {
    display: block;
    padding: 12px 10px;
    background: #ffffff;
    border: 2px solid #f1f5f9;
    border-radius: 10px;
    color: #475569;
    font-size: 0.85rem;
    font-weight: 600;
    text-align: center;
    cursor: pointer;
    transition: all 0.2s cubic-bezier(0.4, 0, 0.2, 1);
}

.grid-item input[type="checkbox"]:checked + label {
    background: #ecfdf5;
    border-color: #10b981;
    color: #065f46;
    transform: translateY(-2px);
    box-shadow: 0 4px 12px rgba(16, 185, 129, 0.15);
}

/* Service Dropdown */
.modern-select {
    width: 100%;
    padding: 12px 15px;
    border-radius: 8px;
    border: 2px solid #f1f5f9;
    font-size: 1rem;
    color: #1e293b;
    background-color: #f8fafc;
    margin-bottom: 25px;
    transition: border-color 0.2s;
}

.modern-select:focus {
    border-color: #10b981;
    outline: none;
}

/* Submit Button */
.btn-primary-action {
    background: #10b981;
    color: white;
    width: 100%;
    padding: 15px;
    border-radius: 10px;
    border: none;
    font-weight: 700;
    font-size: 1rem;
    text-transform: uppercase;
    letter-spacing: 1px;
    cursor: pointer;
    transition: background 0.3s;
}

.btn-primary-action:hover {
    background: #059669;
}
.editor-card {
    background: #ffffff;
    border-radius: 15px;
    box-shadow: 0 10px 40px rgba(0,0,0,0.1);
    margin: 30px auto;
    overflow: hidden;
    border: 1px solid #e1e8ed;
}

.editor-header {
    background: #2c3e50;
    color: white;
    padding: 20px 30px;
    display: flex;
    justify-content: space-between;
    align-items: center;
}

.editor-header h3 { margin: 0; font-size: 1.2rem; letter-spacing: 1px; }

.editor-body { padding: 30px; }

.control-group { margin-bottom: 25px; }

.control-label {
    font-weight: 800;
    color: #34495e;
    text-transform: uppercase;
    font-size: 0.75rem;
    margin-bottom: 15px;
    display: block;
    letter-spacing: 1px;
}

/* Grid for Days/Times */
.selection-grid {
    display: grid;
    grid-template-columns: repeat(auto-fill, minmax(110px, 1fr));
    gap: 10px;
}

.selection-grid input[type="checkbox"] { display: none; }

.selection-grid label {
    display: block;
    padding: 12px;
    background: #f8f9fa;
    border: 2px solid #e9ecef;
    border-radius: 8px;
    text-align: center;
    font-weight: 600;
    cursor: pointer;
    transition: all 0.2s ease;
    color: #7f8c8d;
}

.selection-grid input[type="checkbox"]:checked + label {
    background: #27ae60;
    border-color: #2ecc71;
    color: white;
    box-shadow: 0 4px 10px rgba(46, 204, 113, 0.3);
}

.btn-update {
    background: #2980b9;
    color: white;
    border: none;
    padding: 15px 30px;
    border-radius: 8px;
    font-weight: 700;
    width: 100%;
    cursor: pointer;
    font-size: 1rem;
    transition: background 0.3s;
}
.btn-update:hover { background: #2471a3; }
/* Sidebar Menu Styles */
.menu-btn {
    position: fixed;
    top: 20px;
    left: 20px;
    font-size: 24px;
    background: #007bff;
    color: white;
    padding: 10px 15px;
    border-radius: 5px;
    cursor: pointer;
    z-index: 1001; /* Above everything */
    box-shadow: 0 4px 6px rgba(0,0,0,0.1);
}

.sidebar-menu {
    height: 100%;
    width: 0; /* Hidden by default */
    position: fixed;
    z-index: 1000;
    top: 0;
    left: 0;
    background-color: #343a40;
    overflow-x: hidden;
    transition: 0.4s;
    padding-top: 80px;
    box-shadow: 2px 0 10px rgba(0,0,0,0.3);
}

.sidebar-menu .closebtn {
    position: absolute;
    top: 15px;
    right: 25px;
    font-size: 36px;
    color: #fff;
    text-decoration: none;
}

.sidebar-content {
    padding: 20px;
    display: flex;
    flex-direction: column;
    gap: 15px;
}

/* Make existing buttons look like menu items */
.sidebar-content .btn, 
.sidebar-content .editor-card {
    width: 100%;
    margin-bottom: 10px;
    text-align: left;
    display: block;
}

.sidebar-content .editor-card {
    background: #495057;
    color: white;
    padding: 15px;
    border-radius: 8px;
}
/* General Overlay Style */
.overlay-container {
    display: none;
    position: fixed;
    top: 0; left: 0;
    width: 100%; height: 100%;
    background: rgba(0, 0, 0, 0.9);
    backdrop-filter: blur(8px);
    z-index: 3000;
    overflow-y: auto;
    padding: 40px 20px;
}

.overlay-content {
    background: #1e2228;
    border: 2px solid #FFB800;
    border-radius: 12px;
    max-width: 1000px;
    margin: 0 auto;
    padding: 30px;
    position: relative;
}

.overlay-close {
    position: absolute;
    top: 15px; right: 20px;
    font-size: 30px;
    color: #FFB800;
    cursor: pointer;
}

/* Specific table styles for overlays */
.overlay-table {
    width: 100%;
    color: #dfd0b8;
    border-collapse: collapse;
}
.overlay-table th { background: #FFB800; color: #222831; padding: 12px; }
.overlay-table td { padding: 12px; border-bottom: 1px solid #444; }
/* Full-Screen Overlay Container */
.overlay-system {
    display: none;
    position: fixed;
    top: 0; left: 0;
    width: 100%; height: 100%;
    background: rgba(0, 0, 0, 0.9);
    backdrop-filter: blur(10px);
    z-index: 5000;
    overflow-y: auto;
    padding: 40px 20px;
}

.overlay-body {
    background: #1e2228;
    border: 2px solid #FFB800;
    border-radius: 12px;
    max-width: 1100px;
    margin: 0 auto;
    padding: 30px;
    position: relative;
    box-shadow: 0 0 30px rgba(0,0,0,0.5);
}

.overlay-close-btn {
    position: absolute;
    top: 15px; right: 20px;
    font-size: 30px;
    color: #FFB800;
    cursor: pointer;
}

.overlay-table {
    width: 100%;
    border-collapse: collapse;
    margin-top: 20px;
}

.overlay-table th { background: #FFB800; color: #222831; padding: 12px; }
.overlay-table td { padding: 12px; border-bottom: 1px solid #444; color: #dfd0b8; }
/* Grid for Days and Times */
.selection-grid-container {
    display: grid;
    grid-template-columns: repeat(auto-fill, minmax(110px, 1fr));
    gap: 10px;
    background: #2c313c;
    padding: 15px;
    border-radius: 8px;
}

.time-grid {
    grid-template-columns: repeat(auto-fill, minmax(90px, 1fr));
}

.grid-checkbox-item {
    position: relative;
}

.grid-checkbox-item input[type="checkbox"] {
    display: none; /* Hide actual checkbox */
}

.grid-checkbox-item label {
    display: block;
    background: #222831;
    color: #dfd0b8;
    padding: 10px;
    text-align: center;
    border-radius: 5px;
    cursor: pointer;
    border: 1px solid #444;
    font-size: 12px;
    font-weight: bold;
    transition: all 0.2s ease;
}

.grid-checkbox-item input[type="checkbox"]:checked + label {
    background: #FFB800;
    color: #000;
    border-color: #fff;
    box-shadow: 0 0 10px rgba(255, 184, 0, 0.4);
}

.grid-checkbox-item label:hover {
    border-color: #FFB800;
}
/* Sidebar Container */
.sidebar {
    height: 100%;
    width: 0; 
    position: fixed;
    z-index: 6000; 
    top: 0;
    left: 0;
    background-color: #1a1e23;
    overflow-x: hidden;
    transition: 0.3s;
    padding-top: 60px;
    box-shadow: 5px 0 15px rgba(0,0,0,0.5);
    border-right: 2px solid #FFB800;
}

.sidebar-header {
    padding: 20px;
    text-align: center;
    color: #FFB800;
    font-weight: 900;
    border-bottom: 1px solid #333;
    margin-bottom: 20px;
    letter-spacing: 1px;
}

.sidebar-content button, .sidebar-content a {
    padding: 15px 25px;
    text-decoration: none;
    font-size: 14px;
    color: #dfd0b8;
    display: block;
    width: 100%;
    background: none;
    border: none;
    text-align: left;
    transition: 0.2s;
    cursor: pointer;
}

.sidebar-content button i, .sidebar-content a i {
    margin-right: 15px;
    width: 20px;
    text-align: center;
}

.sidebar-content button:hover, .sidebar-content a:hover {
    background-color: #FFB800;
    color: #222831;
    font-weight: bold;
}

.sidebar .closebtn {
    position: absolute;
    top: 10px;
    right: 25px;
    font-size: 36px;
    color: #FFB800;
    text-decoration: none;
}
.cancel-link {
    background: transparent;
    border: none;
    color: #b4a393; /* Muted color */
    cursor: pointer;
    font-size: 13px;
    margin-top: 10px;
    text-decoration: underline;
    transition: color 0.3s;
}

.cancel-link:hover {
    color: #ef476f; /* Turns reddish on hover to indicate "stop/cancel" */
}
</style>
<script src="https://cdn.jsdelivr.net/npm/chart.js"></script>
</head>
<body>
<div id="mySidebar" class="sidebar">
    <a href="javascript:void(0)" class="closebtn" onclick="toggleNav()">&times;</a>
    
    <div class="sidebar-header">
        <i class="fas fa-user-shield"></i>
        <span>ADMIN MENU</span>
    </div>

    <div class="sidebar-content">
        <button onclick="openOverlay('scheduleEditorOverlay')"><i class="fas fa-clock"></i> Live Editor</button>
        <button onclick="openOverlay('advancedSchedulerOverlay')"><i class="fas fa-calendar-alt"></i> Slot Scheduler</button>
        <button onclick="openOverlay('trashOverlay')"><i class="fas fa-trash"></i> Trash Bin</button>
        <button onclick="openOverlay('historyOverlay')"><i class="fas fa-history"></i> Action History</button>
        
        <hr style="border-color: #444; margin: 15px 0;">
        
        <a href="#" id="toggleUsersBtn"><i class="fas fa-users"></i> Manage Users</a>
        <a href="#" id="toggleAddUserBtn"><i class="fas fa-user-plus"></i> Add User Account</a>
    </div>
</div>

<!-- ===== TOP BAR ===== -->
<div class="topbar" style="display:flex; justify-content:space-between; align-items:center; padding:10px 20px; background:#222831; border-bottom: 2px solid #FFB800; position: sticky; top: 0; z-index: 1000;">
    
    <div style="display:flex; align-items:center; gap:20px;">
        <button onclick="toggleNav()" style="background:none; border:none; color:#FFB800; font-size:24px; cursor:pointer; padding:0;">
            <i class="fas fa-bars"></i>
        </button>
        
        <button onclick="openOverlay('transOverlay')" class="transactions-link" style="background:#FFB800; color:#222831; padding:10px 15px; border-radius:8px; font-weight:900; border:none; cursor:pointer; display: flex; align-items: center; gap: 8px;">
    <i class="fas fa-file-invoice-dollar"></i> TRANSACTIONS
</button>
    </div>

    <div style="display:flex; align-items:center; gap:25px;">
        <div style="display:flex; align-items:center; border-left: 1px solid rgba(255,255,255,0.2); padding-left: 20px;">
            <span style="color:#bbb; font-size: 10px; font-weight: bold; text-transform: uppercase; margin-right: 10px;">Payments:</span>
            <form method="post" style="display:flex; align-items: center; margin:0;">
                <input type="hidden" name="toggle_online_payment" value="1">
                <input type="hidden" name="online_payment_value" value="<?= $onlinePaymentEnabled ? '0' : '1' ?>">
                <button type="submit" style="background:none; border:none; cursor:pointer; display:flex; align-items:center; gap:5px; padding:0;">
                    <i class="fa-solid <?= $onlinePaymentEnabled ? 'fa-toggle-on' : 'fa-toggle-off' ?>" 
                       style="font-size: 26px; color: <?= $onlinePaymentEnabled ? '#00ffcc' : '#ee5253' ?>;"></i>
                    <span style="font-size: 11px; font-weight: 900; color: <?= $onlinePaymentEnabled ? '#00ffcc' : '#ee5253' ?>;"><?= $onlinePaymentEnabled ? 'ON' : 'OFF' ?></span>
                </button>
            </form>
        </div>

        <div class="admin-profile-container">
            <button class="profile-button" onclick="toggleProfileOverlay()" 
                    style="background:none; border:none; cursor:pointer; color:#FFB800; padding:0; transition: transform 0.2s ease; display: block;"
                    onmouseover="this.style.transform='scale(1.1)'" 
                    onmouseout="this.style.transform='scale(1)'">
                <i class="fa-solid fa-circle-user" style="font-size: 32px;"></i>
            </button>
        </div>
    </div>
</div>

<!-- ===== PROFILE OVERLAY ===== -->
<div class="profile-overlay" id="profileOverlay">
    <div class="profile-card">
        <button class="close-btn" onclick="toggleProfileOverlay()">✖</button>

        <!-- Avatar -->
        <div class="profile-avatar">
    <i class="fa-solid fa-user-circle fa-3x"></i>
</div>

        <h3><?= htmlspecialchars($admin['name']) ?></h3>
        <p class="email"><?= htmlspecialchars($admin['email']) ?></p>

        <!-- Profile Info -->
        <div class="profile-info">
            <div><strong>Role:</strong> <?= ucfirst($admin['role']) ?></div>
            <div><strong>Contact:</strong> <?= htmlspecialchars($admin['contact'] ?? 'N/A') ?></div>
            <div><strong>Joined:</strong> <?= htmlspecialchars($admin['created_at'] ?? 'Unknown') ?></div>
        </div>

        <hr>

        <!-- Change Password -->
       <button type="button" class="btn-action" id="changePassBtn" onclick="togglePasswordForm()">
    Change Password
</button>

<form id="passwordForm" method="POST" action="change_password.php" style="display:none;">
    <label for="old_pwd">Current Password</label>
    <input type="password" id="old_pwd" name="old_password" required>
    
    <label for="new_pwd">New Password</label>
    <input type="password" id="new_pwd" name="new_password" required>
    
    <button type="submit" class="btn-action">Update Password</button>
    
    <button type="button" class="cancel-link" onclick="togglePasswordForm()">
        Cancel - Keep current password
    </button>
</form>
        <!-- Logout -->
        <a href="logout.php" class="btn-action logout-btn">Logout</a>
    </div>
</div>

<div class="admin-nav">
    <a href="#appointmentsSection">All Appointments</a>
    <a href="#fixedscheduleSection">Fixed Service Schedules</a>
    <a href="#reportsSection">Reports & Analytics</a>
</div>

<?php
// ===== FETCH ALL USERS =====
$usersRes = $conn->query("SELECT id, name, email, role, contact, birthday, created_at FROM users ORDER BY created_at DESC");
?>

<!-- Manage Users Panel -->
<div id="manageUsersPanel" class="manage-users <?= $manageOpen ? 'open' : '' ?>">
    <h3>Manage Users</h3>
    <?php if(!empty($adminMessage)): ?>
        <p style='text-align:center;'><?= $adminMessage ?></p>
    <?php endif; ?>
    <table>
        <tr>
            <th>ID</th>
            <th>Name</th>
            <th>Email</th>
            <th>Role</th>
            <th>Contact</th>
            <th>Birthday</th>
            <th>Actions</th>
        </tr>
        <?php while($user = $usersRes->fetch_assoc()): ?>
        <tr>
            <td><?= $user['id'] ?></td>
            <td><?= htmlspecialchars($user['name']) ?></td>
            <td><?= htmlspecialchars($user['email']) ?></td>
            <td><?= htmlspecialchars(ucfirst($user['role'])) ?></td>
            <td><?= htmlspecialchars($user['contact']) ?></td>
            <td><?= htmlspecialchars($user['birthday']) ?></td>
            <td>
                <form method="POST">
                    <input type="hidden" name="user_id" value="<?= $user['id'] ?>">
                    <button type="submit" name="reset_password" class="reset-btn" onclick="return confirm('Generate a temporary password for <?= htmlspecialchars($user['name']) ?>?');">
                        Reset Password
                    </button>
                </form>
            </td>
        </tr>
        <?php endwhile; ?>
    </table>
</div>
<div id="addUserPanel" class="add-user-panel">
    <h3>Add User Account</h3>
    <?php if($addUserMessage): ?>
        <p style="text-align:center;"><?= $addUserMessage ?></p>
    <?php endif; ?>
    <form method="post" autocomplete="off">
        <input 
    type="text" 
    name="name" 
    placeholder="Full Name" 
    pattern="[A-Z][a-z'-]+( [A-Z][a-z'-]+)+" 
    title="Full name must have capitalized first and last name (e.g. Juan Dela Cruz)" 
    autocomplete="name" 
    required
>

<input 
    type="email" 
    name="email" 
    placeholder="Email" 
    autocomplete="email" 
    required
>
        <div class="password-field">
            <input id="addPassword" type="password" name="password" placeholder="Password" required>
            <button type="button" class="pwd-toggle" id="addPwdToggle" aria-label="Show password"><i class="fa-solid fa-eye"></i></button>
        </div>
        <select name="role" required>
            <option value="admin">Admin</option>
            <option value="staff">Staff</option>
        </select>
        <button type="submit" name="add_user">Add Account</button>
    </form>
</div>

<script>
const toggleBtn = document.getElementById('toggleUsersBtn');
const managePanel = document.getElementById('manageUsersPanel');

if (toggleBtn) {
    toggleBtn.addEventListener('click', (e) => {
        e.preventDefault();
        if (managePanel) managePanel.classList.toggle('open');
    });
}
// Password show/hide for add-user form (toggles eye icon)
const pwdInput = document.getElementById('addPassword');
const pwdToggle = document.getElementById('addPwdToggle');
if (pwdToggle && pwdInput) {
    pwdToggle.addEventListener('click', () => {
        if (pwdInput.type === 'password') {
            pwdInput.type = 'text';
            pwdToggle.innerHTML = '<i class="fa-solid fa-eye-slash"></i>';
            pwdToggle.setAttribute('aria-label','Hide password');
        } else {
            pwdInput.type = 'password';
            pwdToggle.innerHTML = '<i class="fa-solid fa-eye"></i>';
            pwdToggle.setAttribute('aria-label','Show password');
        }
    });
}
</script>

    <!-- Search Bar -->
    <div class="search-bar">
    <h3 id="appointmentsSection">All Appointments</h3>
    <input type="text" id="searchInput" onkeyup="filterTable()" placeholder="Search by Parishioner ID or user name...">

    <?php 
    // Group appointments by year
    $res->data_seek(0); // Reset result pointer
    $appointmentsByYear = [];
    $parishionerId = 1;
    
    while ($row = $res->fetch_assoc()) {
        $appointmentDate = $row['appointment_date'];
        $year = substr($appointmentDate, 0, 4);
        
        if (!isset($appointmentsByYear[$year])) {
            $appointmentsByYear[$year] = [];
        }
        $row['parishionerId'] = $parishionerId;
        $appointmentsByYear[$year][] = $row;
        $parishionerId++;
    }
    
    // Sort years in descending order
    krsort($appointmentsByYear);
    
    // Display appointments grouped by year
    foreach ($appointmentsByYear as $year => $appointments): 
    ?>
    
    <!-- Year Section -->
    <div class="year-section collapsed" data-year="<?= htmlspecialchars($year) ?>">
        <div class="year-header" onclick="toggleYearSection(this)">
            <span class="year-toggle">▼</span>
            <h4><?= $year ?> <span class="appointment-count">(<?= count($appointments) ?> appointments)</span></h4>
        </div>
        
        <table class="appointmentsTable year-table" style="display: table;">
    <tr>
        <th>User</th>
        <th>Type</th>
        <th>Requested Date</th>
        <th>Status</th>
        <th>Payment Info</th>
        <th>Actions</th>
    </tr>
    <?php foreach ($appointments as $row): ?>
    <?php 
    if (($row['is_deleted'] ?? 0) == 1) continue; 

    $formattedId = str_pad($row['parishionerId'], 3, "0", STR_PAD_LEFT); 
    $paymentStatus = $row['payment_status'] ?? 'Not Paid';
    $totalPrice = floatval($row['price'] ?? 0);

    // Calculate actual paid amount from transactions table
    $paidRes = $conn->query("SELECT SUM(amount) as paid FROM transactions WHERE appointment_id = " . intval($row['id']) . " AND status = 'completed'");
    $actualPaid = floatval($paidRes->fetch_assoc()['paid'] ?? 0);

    $displayPaid = ($paymentStatus === 'Full Paid') ? $totalPrice : $actualPaid;
    $displayRemaining = $totalPrice - $displayPaid;
    ?>
    <tr data-parishioner="<?= $formattedId ?>">
        <td><?= $formattedId ?> - <?= htmlspecialchars($row['name']) ?></td>
        <td><?= htmlspecialchars($row['type']) ?></td>
        <td><?= htmlspecialchars($row['appointment_date']) ?></td>
        <td>
            </td>
        <td>
            <span class="payment-status <?= ($paymentStatus === 'Full Paid') ? 'payment-full' : (($paymentStatus === 'Half Paid') ? 'payment-half' : 'payment-notpaid') ?>">
                <?= htmlspecialchars($paymentStatus) ?>
            </span>
            <div style="font-size: 0.8em; margin-top: 5px;">
                <div style="color: #28a745;">Paid: ₱<?= number_format($displayPaid, 2) ?></div>
                <div style="color: #d9534f;">Rem: ₱<?= number_format($displayRemaining, 2) ?></div>
            </div>
        </td>
        <td class="actions">
            <a href="javascript:void(0);" class="btn-details" onclick="showDetails(<?= $row['id'] ?>)">Details</a>
            
            <?php if (is_null($row['approved'])): ?>
                <a href="?action=approve&id=<?= $row['id'] ?>" style="color:#28a745; margin-right:5px;" onclick="return confirm('Approve?');">Approve</a>
                <a href="?action=reject&id=<?= $row['id'] ?>" style="color:#ff4757; margin-right:5px;" onclick="return confirm('Reject?');">Reject</a>
            <?php endif; ?>

            <a href="?action=trash&id=<?= $row['id'] ?>" onclick="return confirm('Move to Trashbin?');">
               <i class="fa-solid fa-trash" style="color: #999; margin-left: 10px;"></i>
            </a>
        </td>
    </tr>
            <!-- Details Modal -->
            <div id="detailsModal-<?= $row['id'] ?>" class="details-modal">
                <div class="details-content">
                    <h2>Appointment Details</h2>
                    <div class="details-grid">
                        <div class="detail-label">Parishioner Name:</div>
                        <div class="detail-value"><?= htmlspecialchars($row['name']) ?></div>
                        <div class="detail-label">Service Type:</div>
                        <div class="detail-value"><?= htmlspecialchars($row['type']) ?></div>
                        <div class="detail-label">Requested Date:</div>
                        <div class="detail-value"><?= htmlspecialchars($row['appointment_date']) ?></div>
                        <div class="detail-label">Status:</div>
                        <div class="detail-value">
                            <?php
                                if (is_null($row['approved'])) echo '<span class="pending">Pending</span>';
                                elseif ($row['approved'] == 0) echo '<span class="denied">Denied</span>';
                                else {
                                    if ($paymentRaw === 'Full Paid') echo '<span class="approved">Complete</span>';
                                    elseif ($paymentRaw === 'Half Paid') echo '<span class="pending">Processing</span>';
                                    elseif ($hoursDiff > 48) echo '<span class="denied">Denied</span>';
                                    else echo '<span class="pending">Pending Payment</span>';
                                }
                            ?>
                        </div>
                        <div class="detail-label">Payment Status:</div>
                        <div class="detail-value">
                            <?php 
                                $paymentStatus = $row['payment_status'] ?? 'Not Paid';
                                $class = $paymentStatus === 'Full Paid' ? 'payment-full' : 
                                         ($paymentStatus === 'Half Paid' ? 'payment-half' : 'payment-notpaid');
                            ?>
                            <span class="payment-status <?= $class ?>"><?= htmlspecialchars($paymentStatus) ?></span>
                        </div>
                        <div class="detail-label">Extra Information:</div>
                        <div class="detail-value">
                            <?php 
                                if (!empty($row['extra_info'])) {
                                    $extra = json_decode($row['extra_info'], true);
                                    if (is_array($extra)) {
                                        echo "<ul>";
                                        foreach ($extra as $key => $value) {
                                            echo "<li><strong>" . htmlspecialchars(ucwords(str_replace('_',' ',$key))) . ":</strong> " . htmlspecialchars($value) . "</li>";
                                        }
                                        echo "</ul>";
                                    } else echo "<p>" . htmlspecialchars($row['extra_info']) . "</p>";
                                } else echo "<p><em>None</em></p>";
                            ?>
                        </div>
                        <div class="detail-label">Requirements:</div>
                        <div class="detail-value">
                            <?php
                            $requirements = !empty($row['requirements']) ? json_decode($row['requirements'], true) : [];
                            if ($requirements && is_array($requirements)) {
                                echo "<ul>";
                                foreach ($requirements as $file) {
                                    echo "<li><a class='req-link' href='" . htmlspecialchars($file) . "' target='_blank'>View Document</a></li>";
                                }
                                echo "</ul>";
                            } else {
                                echo "<p><em>None</em></p>";
                            }
                            ?>
                        </div>
                    </div>
                    <button class="close-btn" onclick="closeDetails(<?= $row['id'] ?>)">✖</button>
                </div>
            </div>
            <?php endforeach; ?>
        </table>
    </div>
    <?php endforeach; ?>
    
  

    <!-- Slots Table -->
    <h3 id="fixedscheduleSection">Fixed Service Schedules</h3>
<div class="schedule-display">
    <div class="schedule-grid">
        <div class="schedule-card">
            <h4>Wedding</h4>
            <p><strong>Days:</strong> Monday to Saturday</p>
            <p><strong>Times:</strong> 9:00 AM, 10:30 AM, 1:00 PM, 2:30 PM, 4:00 PM</p>
            <p><strong>Min Advance:</strong> 3 weeks</p>
        </div>
        <div class="schedule-card">
            <h4>Funeral</h4>
            <p><strong>Days:</strong> Monday to Saturday, Sunday (limited)</p>
            <p><strong>Mon-Sat:</strong> 9:00 AM, 10:00 AM, 11:00 AM, 1:00 PM, 2:00 PM, 3:00 PM</p>
            <p><strong>Sunday:</strong> 12:00 PM, 12:45 PM, 1:30 PM</p>
        </div>
        <div class="schedule-card">
            <h4>Blessing</h4>
            <p><strong>Days:</strong> Any day (Mon-Sun)</p>
            <p><strong>Times:</strong> 9:00 AM, 10:00 AM, 11:00 AM, 1:00 PM, 2:00 PM, 3:00 PM, 4:00 PM</p>
            <p><strong>Min Advance:</strong> 3 weeks</p>
        </div>
        <div class="schedule-card">
            <h4>Baptism - Regular</h4>
            <p><strong>Days:</strong> Sundays only</p>
            <p><strong>Times:</strong> 8:30 AM, 9:30 AM, 10:30 AM, 11:30 AM</p>
        </div>
        <div class="schedule-card">
            <h4>Baptism - Special</h4>
            <p><strong>Days:</strong> Any day (Mon-Sun)</p>
            <p><strong>Times:</strong> 9:00 AM, 10:00 AM, 11:00 AM, 2:00 PM, 3:00 PM, 4:00 PM</p>
        </div>
        <div class="schedule-card">
            <h4>Pre-Cana Seminar</h4>
            <p><strong>Days:</strong> 2nd & 4th Saturday only</p>
            <p><strong>Times:</strong> 7:00 AM - 5:00 PM</p>
            <p><strong>Max:</strong> 10 couples per day</p>
        </div>
    </div>
</div>

<div id="scheduleEditorOverlay" class="overlay-system">
    <div class="overlay-body">
        <span class="overlay-close-btn" onclick="closeOverlay('scheduleEditorOverlay')">&times;</span>
        <h2 style="color:#FFB800; border-bottom: 1px solid #444; padding-bottom:10px;">
            <i class="fas fa-clock"></i> Live Schedule Editor
        </h2>
        
        <form method="POST" class="editor-body">
            <div class="control-group" style="margin-bottom:20px;">
                <label style="display:block; margin-bottom:8px; color:#FFB800;">1. Select Service</label>
                <select name="service_type" class="modern-select" onchange="toggleBapType(this.value, 'editor')" style="width:100%; padding:10px; background:#222831; color:white; border:1px solid #FFB800;">
                    <option value="Wedding">Wedding Service</option>
                    <option value="Funeral">Funeral Service</option>
                    <option value="Blessing">House/Object Blessing</option>
                    <option value="Baptism">Baptism Ceremony</option>
                </select>
            </div>

            <div id="bap_type_container_editor" style="display:none; margin-bottom:20px;">
                <label style="display:block; margin-bottom:8px;">Baptism Sub-Type</label>
                <select name="baptism_type" style="width:100%; padding:10px; background:#222831; color:white; border:1px solid #FFB800;">
                    <option value="Regular">Regular</option>
                    <option value="Special">Special</option>
                </select>
            </div>

            <label style="display:block; margin-bottom:10px; color:#FFB800;">2. Select Active Days (Multiple)</label>
            <div class="selection-grid-container">
                <?php 
                $days = ['MONDAY', 'TUESDAY', 'WEDNESDAY', 'THURSDAY', 'FRIDAY', 'SATURDAY', 'SUNDAY'];
                foreach($days as $day): ?>
                    <div class="grid-checkbox-item">
                        <input type="checkbox" name="days[]" value="<?= $day ?>" id="edit_<?= $day ?>">
                        <label for="edit_<?= $day ?>"><?= $day ?></label>
                    </div>
                <?php endforeach; ?>
            </div>

            <label style="display:block; margin-top:20px; margin-bottom:10px; color:#FFB800;">3. Select Time Slots (8 AM - 8 PM)</label>
            <div class="selection-grid-container time-grid">
                <?php 
                for($h = 8; $h <= 20; $h++): 
                    $time24 = sprintf('%02d:00', $h);
                    $time12 = date("h:i A", strtotime($time24));
                ?>
                    <div class="grid-checkbox-item">
                        <input type="checkbox" name="times[]" value="<?= $time24 ?>" id="edit_t_<?= $h ?>">
                        <label for="edit_t_<?= $h ?>"><?= $time12 ?></label>
                    </div>
                <?php endfor; ?>
            </div>

            <button type="submit" name="apply_schedule" class="btn-primary-action" style="width:100%; margin-top:25px; background:#FFB800; color:#000; font-weight:bold; padding:15px; border:none; border-radius:8px; cursor:pointer;">
                UPDATE LIVE BOOKING CALENDAR
            </button>
        </form>
    </div>
</div>

<div id="advancedSchedulerOverlay" class="overlay-system">
    <div class="overlay-body">
        <span class="overlay-close-btn" onclick="closeOverlay('advancedSchedulerOverlay')">&times;</span>
        <h2 style="color:#FFB800; border-bottom: 1px solid #444; padding-bottom:10px;">
            <i class="fas fa-calendar-alt"></i> Advanced Slot Scheduler
        </h2>
        
        <form method="POST">
            <div class="section-title" style="color:#FFB800; margin:15px 0;">Step 1: Service Category</div>
            <select name="service_type" class="modern-select" required onchange="toggleBapType(this.value, 'scheduler')" style="width:100%; padding:10px; background:#222831; color:white; border:1px solid #FFB800;">
                <option value="Wedding">WEDDING SERVICE</option>
                <option value="Funeral">FUNERAL SERVICE</option>
                <option value="Blessing">HOUSE/OBJECT BLESSING</option>
                <option value="Baptism">BAPTISM CEREMONY</option>
            </select>

            <div id="bap_type_container_scheduler" style="display:none; margin-top: 15px;">
                 <select name="baptism_type" class="modern-select" style="width:100%; padding:10px; background:#222831; color:white; border:1px solid #FFB800;">
                    <option value="Regular">REGULAR BAPTISM</option>
                    <option value="Special">SPECIAL BAPTISM</option>
                </select>
            </div>

            <div class="section-title" style="color:#FFB800; margin:15px 0;">Step 2: Operating Days</div>
            <div class="selection-grid-container">
                <?php foreach($days as $day): ?>
                    <div class="grid-checkbox-item">
                        <input type="checkbox" name="days[]" value="<?= ucfirst(strtolower($day)) ?>" id="sched_<?= $day ?>">
                        <label for="sched_<?= $day ?>"><?= $day ?></label>
                    </div>
                <?php endforeach; ?>
            </div>

            <div class="section-title" style="color:#FFB800; margin:15px 0;">Step 3: Available Windows (8 AM - 8 PM)</div>
            <div class="selection-grid-container time-grid">
                <?php 
                for($h = 8; $h <= 20; $h++): 
                    $time24 = sprintf('%02d:00', $h);
                    $time12 = date("h:i A", strtotime($time24));
                ?>
                    <div class="grid-checkbox-item">
                        <input type="checkbox" name="times[]" value="<?= $time24 ?>" id="sched_t_<?= $h ?>">
                        <label for="sched_t_<?= $h ?>"><?= $time12 ?></label>
                    </div>
                <?php endfor; ?>
            </div>

            <button type="submit" name="add_custom_slot" class="btn-primary-action" style="width:100%; margin-top:25px; background:#FFB800; color:#000; font-weight:bold; padding:15px; border:none; border-radius:8px; cursor:pointer;">
                GENERATE AND SAVE SLOTS
            </button>
        </form>
    </div>
</div>

<!-- Reports & Analytics -->
<div class="reports-section" id="reportsSection">
    <h3>Reports & Analytics</h3>

    <?php
    // --- Booking Summary ---
    $bookingSummary = $conn->query("
        SELECT type, 
        COUNT(*) AS total,  
        SUM(CASE WHEN approved = 1 THEN 1 ELSE 0 END) AS approved_count,
        SUM(CASE WHEN approved IS NULL THEN 1 ELSE 0 END) AS pending_count,
        SUM(CASE WHEN approved = 0 THEN 1 ELSE 0 END) AS denied_count
        FROM appointments
        WHERE is_deleted = 0
        GROUP BY type
    ");
    

    // --- Payment Summary ---
    $paymentSummary = $conn->query("
        SELECT 
            SUM(CASE WHEN payment_status = 'Full Paid' THEN 1 ELSE 0 END) AS full_paid,
            SUM(CASE WHEN payment_status = 'Half Paid' THEN 1 ELSE 0 END) AS half_paid,
            SUM(CASE WHEN payment_status IS NULL OR payment_status = 'Not Paid' THEN 1 ELSE 0 END) AS not_paid
        FROM appointments
    ");

    // --- Attendance Summary ---
    $attendanceSummary = $conn->query("
        SELECT appointment_date,
        COUNT(*) AS scheduled,
        SUM(CASE WHEN approved = 1 THEN 1 ELSE 0 END) AS attended,
        SUM(CASE WHEN approved != 1 THEN 1 ELSE 0 END) AS no_show
        FROM appointments
        WHERE is_deleted = 0
        GROUP BY appointment_date
    ");
    ?>
    <h4>Booking Summary</h4>
    <table>
        <tr>
            <th>Service Type</th>
            <th>Total Bookings</th>
            <th>Approved</th>
            <th>Pending</th>
            <th>Denied</th>
        </tr>
        <?php while($row = $bookingSummary->fetch_assoc()): ?>
        <tr>
            <td><?= htmlspecialchars($row['type']) ?></td>
            <td><?= $row['total'] ?></td>
            <td><span class="status-badge approved-badge"><?= $row['approved_count'] ?></span></td>
            <td><span class="status-badge pending-badge"><?= $row['pending_count'] ?></span></td>
            <td><span class="status-badge denied-badge"><?= $row['denied_count'] ?></span></td>
        </tr>
        <?php endwhile; ?>
    </table>

    <h4>Payment Summary</h4>
    <?php $p = $paymentSummary->fetch_assoc(); ?>
    <table>
        <tr>
            <th>Full Paid</th>
            <th>Half Paid</th>
            <th>Not Paid</th>
        </tr>
        <tr>
            <td><span class="payment-status payment-full"><?= $p['full_paid'] ?></span></td>
            <td><span class="payment-status payment-half"><?= $p['half_paid'] ?></span></td>
            <td><span class="payment-status payment-notpaid"><?= $p['not_paid'] ?></span></td>
        </tr>
    </table>

    <h4>Attendance Summary</h4>
    <table>
        <tr>
            <th>Date</th>
            <th>Scheduled</th>
            <th>Attended</th>
            <th>No-show</th>
        </tr>
        <?php while($row = $attendanceSummary->fetch_assoc()): ?>
        <tr>
            <td><?= htmlspecialchars($row['appointment_date']) ?></td>
            <td><?= $row['scheduled'] ?></td>
            <td><?= $row['attended'] ?></td>
            <td><?= $row['no_show'] ?></td>
        </tr>
        <?php endwhile; ?>
    </table>
    <!-- Survey summary area (place near top of container) -->
<div class="survey-area">
    <div class="survey-card chart-card">
        <h4>Ratings (All time)</h4>
        <div class="chart-stat" id="avgRatingStat"></div>
        <canvas id="staffRatingChart"></canvas>
    </div>

    <div class="survey-card chart-card">
        <h4>Helpful (Yes / No)</h4>
        <div class="chart-stat" id="helpfulStat"></div>
        <canvas id="staffHelpfulChart"></canvas>
    </div>

    <div class="survey-card feedback-card">
        <h4>Recent Feedback</h4>
        <div class="recent-comments">
            <?php if (empty($recentComments)): ?>
                <p><em>No recent feedback.</em></p>
            <?php else: ?>
                <?php foreach($recentComments as $c): ?>
                    <div class="comment-item">
                        <strong><?= htmlspecialchars($c['user_name']) ?></strong>
                        <div class="small"><?= htmlspecialchars($c['created_at']) ?> • Rating: <?= intval($c['rating']) ?> • Helpful: <?= htmlspecialchars($c['helpful']) ?></div>
                        <div class="comment-text"><?= nl2br(htmlspecialchars($c['comments'])) ?></div>
                    </div>
                <?php endforeach; ?>
            <?php endif; ?>
        </div>
    </div>
</div>
</div>

<div id="trashOverlay" class="overlay-container">
    <div class="overlay-content" style="max-width: 800px;">
        <span class="overlay-close" onclick="location.reload();">&times;</span>
        <h2 style="color:#FFB800;">Trash Bin (Deleted Appointments)</h2>
        
        <table class="overlay-table">
            <thead>
                <tr>
                    <th>Name</th>
                    <th>Type</th>
                    <th>Actions</th>
                </tr>
            </thead>
            <tbody id="trashTableBody">
                <?php 
                // FETCHING WITH JOIN TO GET NAMES
                $delApps = $conn->query("
                    SELECT a.id, a.type, u.name 
                    FROM appointments a 
                    LEFT JOIN users u ON a.user_id = u.id 
                    WHERE a.is_deleted = 1
                ");

                if ($delApps && $delApps->num_rows > 0):
                    while ($app = $delApps->fetch_assoc()): ?>
                    <tr id="trash-row-<?= $app['id'] ?>">
                        <td><?= htmlspecialchars($app['name'] ?? 'Guest User') ?></td>
                        <td><?= htmlspecialchars($app['type']) ?></td>
                        <td>
                            <button onclick="handleTrash(<?= $app['id'] ?>, 'restore_appointment')" 
                                    style="background:#28a745; color:white; border:none; padding:8px 12px; border-radius:4px; cursor:pointer;">
                                Restore
                            </button>
                            <button onclick="handleTrash(<?= $app['id'] ?>, 'perm_delete')" 
                                    style="background:#dc3545; color:white; border:none; padding:8px 12px; border-radius:4px; cursor:pointer; margin-left:5px;">
                                Delete Permanently
                            </button>
                        </td>
                    </tr>
                    <?php endwhile; 
                else: ?>
                    <tr><td colspan="3" style="text-align:center; color:#888; padding: 20px;">Trash bin is empty.</td></tr>
                <?php endif; ?>
            </tbody>
        </table>
    </div>
</div>

<div id="historyOverlay" class="overlay-container">
    <div class="overlay-content">
        <span class="overlay-close" onclick="closeOverlay('historyOverlay')">&times;</span>
        <h2 style="color:#FFB800;">Recent Admin Actions</h2>
        <table class="overlay-table">
            <tr><th>Admin</th><th>Action</th><th>Target</th><th>Timestamp</th></tr>
            <?php while($row = $historyRes->fetch_assoc()): ?>
            <tr>
                <td><?= htmlspecialchars($row['admin_name']) ?></td>
                <td><?= htmlspecialchars($row['action_type']) ?></td>
                <td><?= htmlspecialchars($row['target_table']) ?> (ID: <?= $row['target_id'] ?>)</td>
                <td><?= $row['timestamp'] ?></td>
            </tr>
            <?php endwhile; ?>
        </table>
    </div>
</div>

<div id="transOverlay" class="overlay-system">
    <div class="overlay-body" style="max-width: 1000px;">
        <span class="overlay-close-btn" onclick="closeOverlay('transOverlay')">&times;</span>
        <h2 style="color:#FFB800;">Transaction History</h2>
        
        <p style="color: #fff;">Total Registered Users: <strong><?= $totalUsers ?></strong></p>

        <table class="overlay-table">
            <thead>
                <tr>
                    <th>User</th>
                    <th>Service</th>
                    <th>Total Price</th>
                    <th>Amount Paid</th>
                    <th>Remaining Balance</th>
                    <th>Status</th>
                </tr>
            </thead>
            <tbody>
                <?php while($tx = $transRes->fetch_assoc()): 
                    $totalPrice = floatval($tx['total_price']);
                    $amountPaid = floatval($tx['amount']);
                    $balance = $totalPrice - $amountPaid;
                ?>
                <tr>
                    <td><?= htmlspecialchars($tx['user_name']) ?></td>
                    <td><?= htmlspecialchars($tx['service_type']) ?></td>
                    <td>₱<?= number_format($totalPrice, 2) ?></td>
                    <td style="color:#00ffcc;">₱<?= number_format($amountPaid, 2) ?></td>
                    
                    <td>₱<?= number_format($balance, 2) ?></td>
                    
                    <td>
                        <?php if ($balance <= 0): ?>
                            <span style="background:#28a745; color:#fff; padding:4px 10px; border-radius:4px; font-weight:bold; font-size:12px;">
                                COMPLETE
                            </span>
                        <?php else: ?>
                            <span style="background:#dc3545; color:#fff; padding:4px 10px; border-radius:4px; font-weight:bold; font-size:12px;">
                                INCOMPLETE
                            </span>
                        <?php endif; ?>
                    </td>
                </tr>
                <?php endwhile; ?>
            </tbody>
        </table>
    </div>
</div>

<script>
    function handleTrash(id, action) {
    if (action === 'perm_delete' && !confirm('Are you sure you want to delete this permanently?')) return;

    fetch(`admin_dashboard.php?action=${action}&id=${id}`)
        .then(response => response.text())
        .then(data => {
            if (data.trim() === "success") {
                const row = document.getElementById(`trash-row-${id}`);
                if (row) row.remove();
                
                const tbody = document.getElementById('trashTableBody');
                if (tbody.children.length === 0) {
                    tbody.innerHTML = '<tr><td colspan="3" style="text-align:center; color:#888; padding: 20px;">Trash bin is empty.</td></tr>';
                }
            }
        });
}
    function openOverlay(id) {
    document.getElementById(id).style.display = 'block';
    document.body.style.overflow = 'hidden'; // Prevent main page scrolling
}

function closeOverlay(id) {
    document.getElementById(id).style.display = 'none';
    document.body.style.overflow = 'auto'; // Restore scrolling
}
    function openOverlay(id) {
    document.getElementById(id).style.display = 'block';
    document.body.style.overflow = 'hidden'; // Prevent scrolling background
}

function closeOverlay(id) {
    document.getElementById(id).style.display = 'none';
    document.body.style.overflow = 'auto';
}
/* Replace simple charts with the polished charts used in staff dashboard (avg stat, center text, data labels, polling).
   Uses the server-side arrays: $ratingLabels, $ratingData, $helpfulLabels, $helpfulData
*/
const staffRatingLabels = <?= json_encode($ratingLabels) ?>;
const staffRatingData = <?= json_encode($ratingData) ?>;
const staffHelpfulLabels = <?= json_encode($helpfulLabels) ?>;
const staffHelpfulData = <?= json_encode($helpfulData) ?>;

document.addEventListener('DOMContentLoaded', function() {
    const rCtx = document.getElementById('staffRatingChart').getContext('2d');
    const hCtx = document.getElementById('staffHelpfulChart').getContext('2d');

    // Normalize rating data to ensure 1..5 keys exist
    const ratingCounts = { '1':0,'2':0,'3':0,'4':0,'5':0 };
    for(let i=0;i<staffRatingLabels.length;i++){
        const lbl = String(staffRatingLabels[i]);
        ratingCounts[lbl] = Number(staffRatingData[i]) || 0;
    }
    const ratingLabelsFull = ['1','2','3','4','5'];
    const ratingDataFull = ratingLabelsFull.map(l => ratingCounts[l]);

    // Compute totals and average
    const totalRatings = ratingDataFull.reduce((a,b)=>a+b,0);
    const weightedSum = ratingDataFull.reduce((acc, cnt, idx) => acc + cnt * (idx+1), 0); // idx+1 => rating value
    const avgRating = totalRatings ? (weightedSum / totalRatings) : 0;
    // show avg stat
    const avgStatEl = document.getElementById('avgRatingStat');
    avgStatEl.innerHTML = `<div class="big">${avgRating ? avgRating.toFixed(1) : '—'}</div><div style="color:#ddd">Average rating • ${totalRatings} responses</div>`;

    // Colors per rating from red -> green
    const ratingColors = [
        '#ff6b6b', // 1
        '#f39c12', // 2
        '#f1c40f', // 3
        '#2ecc71', // 4
        '#00b894'  // 5
    ];

    // Plugin to draw values and percentage over bars
    const dataLabelsPlugin = {
        id: 'dataLabels',
        afterDatasetsDraw(chart, args, options) {
            const {ctx, data, chartArea: {top, right, bottom, left, width, height}} = chart;
            ctx.save();
            chart.data.datasets.forEach((dataset, dsIndex) => {
                chart.getDatasetMeta(dsIndex).data.forEach((bar, index) => {
                    const value = dataset.data[index];
                    if (value === 0) return; // skip zeros to reduce clutter
                    const x = bar.x;
                    const y = bar.y;
                    ctx.fillStyle = '#fff';
                    ctx.font = '600 12px "Segoe UI", Tahoma, sans-serif';
                    ctx.textAlign = 'center';
                    ctx.textBaseline = 'bottom';
                    // Draw main value
                    ctx.fillText(value, x, y - 6);
                    // Draw percentage below value
                    const total = dataset.data.reduce((a,b)=>a+b,0);
                    const percent = total ? ((value / total) * 100).toFixed(0) + '%' : '';
                    ctx.font = '500 11px "Segoe UI", Tahoma, sans-serif';
                    ctx.fillStyle = 'rgba(255,255,255,0.8)';
                    ctx.fillText(percent, x, y + 10);
                });
            });
            ctx.restore();
        }
    };

    // ===== RATING BAR CHART =====
    window.ratingChart = new Chart(rCtx, {
        type: 'bar',
        data: {
            labels: ratingLabelsFull,
            datasets: [{
                label: 'Ratings Count',
                data: ratingDataFull,
                backgroundColor: ratingColors,
                borderColor: '#222',
                borderWidth: 1,
                borderRadius: 8
            }]
        },
        options: {
            responsive: true,
            maintainAspectRatio: false,
            animation: { duration: 900 },
            plugins: {
                legend: { display: false },
                tooltip: {
                    callbacks: {
                        label: function(context) {
                            const total = context.dataset.data.reduce((a,b)=>a+b,0);
                            const percent = total ? ((context.raw/total)*100).toFixed(1) : 0;
                            return ` ${context.label} stars: ${context.raw} (${percent}%)`;
                        }
                    }
                }
            },
            scales: {
                y: { 
                    beginAtZero:true, 
                    ticks:{ color:'#fff', precision:0 },
                    grid: { color: 'rgba(255,255,255,0.06)' }
                },
                x: { 
                    ticks:{ color:'#fff', font:{weight:'700'} },
                    grid: { display:false }
                }
            }
        },
        plugins: [dataLabelsPlugin]
    });

    // ===== HELPFUL DOUGHNUT CHART WITH CENTER TEXT =====
    // Normalize helpful data
    const helpfulCounts = { 'yes':0, 'no':0 };
    for(let i=0;i<staffHelpfulLabels.length;i++){
        const lbl = String(staffHelpfulLabels[i]).toLowerCase();
        helpfulCounts[lbl] = Number(staffHelpfulData[i]) || 0;
    }
    const helpfulDataFull = [helpfulCounts['yes'], helpfulCounts['no']];
    const totalHelpful = helpfulDataFull.reduce((a,b)=>a+b,0);
    const yesPercent = totalHelpful ? Math.round((helpfulDataFull[0]/totalHelpful)*100) : 0;

    const helpfulCenterPlugin = {
        id: 'helpfulCenterText',
        beforeDraw(chart) {
            const {ctx, width, height} = chart;
            ctx.save();
            ctx.font = '600 20px "Segoe UI", Tahoma, sans-serif';
            ctx.fillStyle = '#fff';
            ctx.textAlign = 'center';
            ctx.textBaseline = 'middle';
            const centerX = width / 2;
            const centerY = height / 2 - 8;
            ctx.fillText(`${yesPercent}%`, centerX, centerY);
            ctx.font = '500 12px "Segoe UI", Tahoma, sans-serif';
            ctx.fillStyle = 'rgba(255,255,255,0.85)';
            ctx.fillText('Recommend', centerX, centerY + 20);
            ctx.restore();
        }
    };

    // show helpful stat
    const helpfulStatEl = document.getElementById('helpfulStat');
    helpfulStatEl.innerHTML = `<div class="big">${totalHelpful ? yesPercent + '%' : '—'}</div><div style="color:#ddd">${totalHelpful} responses • Yes recommend</div>`;

    window.helpfulChart = new Chart(hCtx, {
        type: 'doughnut',
        data: {
            labels: ['Yes','No'],
            datasets: [{
                data: helpfulDataFull,
                backgroundColor: ['#00b894','#ff6b6b'],
                borderColor: '#222',
                borderWidth: 2
            }]
        },
        options: {
            responsive: true,
            maintainAspectRatio: false,
            cutout: '65%',
            animation: { animateScale:true, duration:800 },
            plugins: {
                legend: { position:'bottom', labels:{ color:'#fff', font:{size:13} } },
                tooltip: {
                    callbacks: {
                        label: function(context) {
                            const total = context.dataset.data.reduce((a,b)=>a+b,0);
                            const percent = total ? ((context.raw/total)*100).toFixed(1) : 0;
                            return `${context.label}: ${context.raw} (${percent}%)`;
                        }
                    }
                }
            }
        },
        plugins: [helpfulCenterPlugin]
    });

    // ===== POLLING UPDATE FUNCTION =====
    setInterval(()=> {
        fetch('surveys_api.php', { cache:'no-store' })
            .then(r => r.json())
            .then(json => {
                if(!json) return;
                // update ratings
                const ratingsObj = json.ratings || {};
                // build array for 1..5
                const newRatings = [ (ratingsObj['1']||0), (ratingsObj['2']||0), (ratingsObj['3']||0), (ratingsObj['4']||0), (ratingsObj['5']||0) ];
                ratingChart.data.datasets[0].data = newRatings;
                ratingChart.update();

                // update avg stat
                const total = newRatings.reduce((a,b)=>a+b,0);
                const weighted = newRatings.reduce((acc, cnt, idx) => acc + cnt * (idx+1), 0);
                const avg = total ? (weighted/total) : 0;
                avgStatEl.innerHTML = `<div class="big">${avg ? avg.toFixed(1) : '—'}</div><div style="color:#ddd">${total} responses • Average rating</div>`;

                // update helpful
                const helpfulObj = json.helpful || {};
                const newHelpful = [ (helpfulObj['yes']||0), (helpfulObj['no']||0) ];
                helpfulChart.data.datasets[0].data = newHelpful;
                helpfulChart.update();

                const totalHelp = newHelpful.reduce((a,b)=>a+b,0);
                const yesPct = totalHelp ? Math.round((newHelpful[0]/totalHelp)*100) : 0;
                helpfulStatEl.innerHTML = `<div class="big">${totalHelp ? yesPct + '%' : '—'}</div><div style="color:#ddd">${totalHelp} responses • Yes recommend</div>`;

                // update recent comments if provided
                if (json.recent) {
                    const container = document.querySelector('.recent-comments');
                    if (container) {
                        if (json.recent.length === 0) {
                            container.innerHTML = '<p><em>No survey comments yet.</em></p>';
                        } else {
                            const html = json.recent.map(c => {
                                const user = c.user_name || 'Anonymous';
                                const time = c.created_at || '';
                                const comments = (c.comments || '').replace(/\n/g, '<br>');
                                return `<div class="comment-item"><strong>${escapeHtml(user)}</strong><div class="small">${escapeHtml(time)} • Rating: ${c.rating} • Helpful: ${escapeHtml(c.helpful)}</div><div class="comment-text">${comments}</div></div>`;
                            }).join('');
                            container.innerHTML = html;
                        }
                    }
                }

            }).catch(err => {
                console.warn('Polling error', err);
            });
    }, 30000);

    function escapeHtml(str) {
        return String(str).replace(/&/g,'&amp;').replace(/</g,'&lt;').replace(/>/g,'&gt;').replace(/"/g,'&quot;').replace(/'/g,'&#039;');
    }

});
</script>

<script>
// Set min datetime to current datetime
const toggleAddUserBtn = document.getElementById('toggleAddUserBtn');
const addUserPanel = document.getElementById('addUserPanel');

if (toggleAddUserBtn) {
    toggleAddUserBtn.addEventListener('click', (e) => {
        e.preventDefault();
        if (addUserPanel) addUserPanel.classList.toggle('open');
        // Optional: scroll into view when opened
        if (addUserPanel && addUserPanel.classList.contains('open')) {
            addUserPanel.scrollIntoView({ behavior: 'smooth' });
        }
    });
}

function toggleProfileOverlay() {
    const overlay = document.getElementById('profileOverlay');
    overlay.style.display = overlay.style.display === 'flex' ? 'none' : 'flex';
}
function togglePasswordForm() {
    const form = document.getElementById('passwordForm');
    const mainBtn = document.getElementById('changePassBtn');

    if (form.style.display === 'none' || form.style.display === '') {
        // Opening the form
        form.style.display = 'flex';
        mainBtn.style.display = 'none';
    } else {
        // Closing the form (Canceling)
        form.style.display = 'none';
        mainBtn.style.display = 'block';
        
        // Optional: Clear the inputs if they typed something then canceled
        form.reset(); 
    }
}

function toggleProfileOverlay() {
    const overlay = document.getElementById('profileOverlay');
    const isOpening = overlay.style.display !== 'flex';
    overlay.style.display = isOpening ? 'flex' : 'none';
    document.body.style.overflow = isOpening ? 'hidden' : 'auto';
}
function showDetails(id) {
    const modal = document.getElementById('detailsModal-' + id);
    modal.style.display = 'flex'; // show as flex for proper centering
}

function closeDetails(id) {
    const modal = document.getElementById('detailsModal-' + id);
    modal.style.display = 'none';
}

function toggleYearSection(headerElement) {
    const yearSection = headerElement.closest('.year-section');
    yearSection.classList.toggle('collapsed');
}

// Persist open year sections in sessionStorage so admin actions keep sections open
document.addEventListener('DOMContentLoaded', function(){
    try {
        const raw = sessionStorage.getItem('openYears');
        const openYears = raw ? JSON.parse(raw) : [];
        openYears.forEach(y => {
            const sec = document.querySelector('.year-section[data-year="'+y+'"]');
            if (sec) sec.classList.remove('collapsed');
        });

        // When admin clicks an action link, remember the year of that row
        document.querySelectorAll('a[data-action]').forEach(a => {
            a.addEventListener('click', function(){
                const row = this.closest('tr');
                const yearSection = this.closest('.year-section');
                if (!yearSection) return;
                const y = yearSection.getAttribute('data-year');
                const raw2 = sessionStorage.getItem('openYears');
                const arr = raw2 ? JSON.parse(raw2) : [];
                if (!arr.includes(y)) arr.push(y);
                sessionStorage.setItem('openYears', JSON.stringify(arr));
            });
        });

        // When a year header is clicked manually, toggle persistence
        document.querySelectorAll('.year-header').forEach(h => {
            h.addEventListener('click', function(){
                const sec = this.closest('.year-section');
                const y = sec.getAttribute('data-year');
                const raw3 = sessionStorage.getItem('openYears');
                let arr = raw3 ? JSON.parse(raw3) : [];
                if (sec.classList.contains('collapsed')) {
                    // collapsing -> remove from storage
                    arr = arr.filter(x => x !== y);
                } else {
                    // expanding -> ensure stored
                    if (!arr.includes(y)) arr.push(y);
                }
                sessionStorage.setItem('openYears', JSON.stringify(arr));
            });
        });
    } catch (e) { console.warn('year persistence error', e); }
});

// Optional: click outside modal content to close
window.addEventListener('click', function(e) {
    if (e.target.classList.contains('details-modal')) {
        e.target.style.display = 'none';
    }
});


function filterTable() {
    // 1. Get the search input value
    let input = document.getElementById("searchInput");
    let filter = input.value.toLowerCase();
    
    // 2. Target all year sections (divs containing headers and tables)
    let sections = document.querySelectorAll(".year-section");

    sections.forEach(section => {
        let table = section.querySelector(".year-table");
        if (!table) return;

        let tr = table.getElementsByTagName("tr");
        let sectionHasMatch = false;

        // 3. Loop through all table rows (skipping the header row at index 0)
        for (let i = 1; i < tr.length; i++) {
            // Get columns: Parishioner Name (index 0), Service (index 1), ID (if applicable)
            let tdName = tr[i].getElementsByTagName("td")[0];
            let tdService = tr[i].getElementsByTagName("td")[1];
            let tdId = tr[i].getElementsByTagName("td")[tr[i].cells.length - 1]; // Assuming ID is last or elsewhere

            if (tdName || tdService) {
                let nameText = tdName.textContent || tdName.innerText;
                let serviceText = tdService.textContent || tdService.innerText;
                let idText = tdId ? (tdId.textContent || tdId.innerText) : "";

                // Check if search term exists in Name, Service, or ID
                if (
                    nameText.toLowerCase().indexOf(filter) > -1 || 
                    serviceText.toLowerCase().indexOf(filter) > -1 ||
                    idText.toLowerCase().indexOf(filter) > -1
                ) {
                    tr[i].style.display = ""; // Show row
                    sectionHasMatch = true;
                } else {
                    tr[i].style.display = "none"; // Hide row
                }
            }
        }

        // 4. Hide the entire Year Section (Header + Table) if no rows match
        if (sectionHasMatch) {
            section.style.display = "";
        } else {
            section.style.display = "none";
        }
    });
}
</script>
<footer class="developer-footer">
    <div class="footer-title">Developed by</div>
    <div class="developer-carousel">
        <div class="carousel-container" id="carouselTrack">
            <div class="carousel-slide">Rivera Stella Grace</div>
            <div class="carousel-slide">Mangyao June Chrysler</div>
            <div class="carousel-slide">Gensis Nina Carla</div>
            <div class="carousel-slide">Clemenia Reynaldo</div>
            <div class="carousel-slide">Gonzales Jessa</div>
            <div class="carousel-slide">Taguik Jessica</div>
        </div>
    </div>
</footer>

<script>
let index = 0;
const track = document.getElementById('carouselTrack');
const total = track.children.length;

setInterval(() => {
  index = (index + 1) % total;
  track.style.transform = `translateX(-${index * 100}%)`;
}, 3000);

function toggleBapType(val, context) {
    let targetId = (context === 'editor') ? 'bap_type_container_editor' : 'bap_type_container_scheduler';
    let container = document.getElementById(targetId);
    if(container) {
        container.style.display = (val === 'Baptism') ? 'block' : 'none';
    }
}

function openOverlay(id) {
    var sidebar = document.getElementById("mySidebar");
    sidebar.style.width = "0"; // Auto-close sidebar
    document.getElementById(id).style.display = 'block';
    document.body.style.overflow = 'hidden';
}
function closeOverlay(id) {
    document.getElementById(id).style.display = 'none';
    document.body.style.overflow = 'auto';
}
function toggleNav() {
    var sidebar = document.getElementById("mySidebar");
    if (sidebar.style.width === "280px") {
        sidebar.style.width = "0";
    } else {
        sidebar.style.width = "280px";
    }
}

// Close sidebar if user clicks on a link inside it
document.querySelectorAll('.sidebar-content a, .sidebar-content button').forEach(item => {
    item.addEventListener('click', () => {
        // Optional: Close menu after clicking an action
        // toggleNav(); 
    });
});
</script>
<script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/js/bootstrap.bundle.min.js"></script>
</body>
</html>