<?php
session_start();
include "db.php";

// --- Staff Authentication ---
if (!isset($_SESSION['user']) || $_SESSION['user']['role'] !== 'staff') {
    header("Location: index.php");
    exit;
}

$staffId   = $_SESSION['user']['id'];
$staffName = htmlspecialchars($_SESSION['user']['name']);
$staffEmail = htmlspecialchars($_SESSION['user']['email']);
$message = '';
$user_id = $_SESSION['user']['id'];
$msgCountRes = $conn->query("SELECT COUNT(*) AS cnt FROM chats WHERE (receiver_id = $user_id OR receiver_id = 0) AND is_read = 0");
$unreadMsgCount = $msgCountRes ? $msgCountRes->fetch_assoc()['cnt'] : 0;
// --- Handle password change ---
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['change_password'])) {
    $current = $_POST['current_password'];
    $new = $_POST['new_password'];
    $confirm = $_POST['confirm_password'];

    $stmt = $conn->prepare("SELECT password FROM users WHERE id=?");
    $stmt->bind_param("i", $staffId);
    $stmt->execute();
    $stmt->bind_result($hash);
    $stmt->fetch();
    $stmt->close();

    $verified = false;
    if ($hash !== null && $hash !== '') {
        // Prefer password_verify for modern hashes
        if (password_verify($current, $hash)) {
            $verified = true;
        } else {
            // Support legacy SHA256 hashes (if any). If matches, allow and re-hash below.
            if (hash('sha256', $current) === $hash) {
                $verified = true;
            }
        }
    }

    if (!$verified) {
        $message = "Current password is incorrect.";
   } elseif ($new !== $confirm) {
    $message = "New password and confirmation do not match.";
} elseif (strlen($new) < 8) {
    $message = "New password must be at least 8 characters long.";
} else {
        // Store new password with password_hash
        $newHash = password_hash($new, PASSWORD_DEFAULT);
        $stmt = $conn->prepare("UPDATE users SET password=? WHERE id=?");
        $stmt->bind_param("si", $newHash, $staffId);
        $stmt->execute();
        $stmt->close();
        $message = "Password updated successfully!";
    }
}

$sql = "SELECT a.id, a.user_id, a.type, a.appointment_date, a.assigned_slot, a.payment_status, a.price, u.name,
               s.slot_datetime AS slot_datetime, s.is_booked AS slot_is_booked
        FROM appointments a
        JOIN users u ON a.user_id = u.id
        LEFT JOIN available_slots s ON a.assigned_slot = s.id
        WHERE a.is_deleted = 0
        GROUP BY a.id
        ORDER BY a.appointment_date DESC";
$res = $conn->query($sql);
$appointments = $res ? $res->fetch_all(MYSQLI_ASSOC) : [];

// Pending transactions per appointment (include recent references)
$pendingMap = [];
$pendingTotal = 0;
$pRes = $conn->query("SELECT appointment_id, COUNT(*) AS cnt, GROUP_CONCAT(CONCAT(id,'::',reference,'::',created_at) ORDER BY created_at DESC SEPARATOR '|') AS refs FROM transactions WHERE status='pending' GROUP BY appointment_id");
if ($pRes) {
    while ($p = $pRes->fetch_assoc()) {
        $aid = intval($p['appointment_id']);
        $pendingMap[$aid] = [
            'count' => intval($p['cnt']),
            'refs' => $p['refs'] ?? ''
        ];
        $pendingTotal += intval($p['cnt']);
    }
}

// NOTE: Payment status will be controlled from `transactions_review.php`.
// If there are pending transaction submissions for an appointment we will
// show a Pending indicator and link staff to the transactions review page.

// --- Fetch available slots ---
$slotsRes = $conn->query("SELECT * FROM available_slots WHERE is_deleted=0 ORDER BY slot_datetime ASC");
$slots = $slotsRes ? $slotsRes->fetch_all(MYSQLI_ASSOC) : [];

// --- Fetch slot services ---
$slotServices = [];
$slotSrvRes = $conn->query("SELECT slot_id, service_type FROM slot_services");
if ($slotSrvRes) {
    while ($s = $slotSrvRes->fetch_assoc()) {
        $slotServices[$s['slot_id']][] = $s['service_type'];
    }
}

// --- Service Types ---
$serviceTypes = [
    "Wedding","Regular Baptism","Special Baptism",
    "Blessing","Mass Intentions","Pre-Cana Seminar","Certificate Releasing","Funeral","Certificate Requesting"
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
// --- Updated Fetch for Transactions/Walk-ins ---
$transSql = "SELECT 
                a.id AS appointment_id, 
                a.type, 
                a.price AS total_amount, 
                u.name AS user_name, 
                t.reference,
                t.amount AS submitted_amount, -- This shows what they typed in the form
                t.id AS trans_id,
                (SELECT COALESCE(SUM(amount), 0) 
                 FROM transactions 
                 WHERE appointment_id = a.id AND status = 'completed') AS paid_amount
             FROM appointments a
             JOIN users u ON a.user_id = u.id
             LEFT JOIN transactions t ON a.id = t.appointment_id AND t.status = 'pending'
             WHERE a.payment_status = 'Not Paid' 
                OR t.status = 'pending'
             GROUP BY a.id, t.id
             ORDER BY a.id DESC";
$transRes = $conn->query($transSql);
// --- Handle Mark as Fully Paid ---
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['mark_fully_paid'])) {
    $appt_id = intval($_POST['appointment_id']);
    
    // 1. Update the payment_status in the appointments table
    $updateStmt = $conn->prepare("UPDATE appointments SET payment_status = 'Full Paid' WHERE id = ?");
    $updateStmt->bind_param("i", $appt_id);
    
    if ($updateStmt->execute()) {
        // Optional: If you want to automatically record a transaction for the remaining balance here, 
        // you would add another INSERT query to your transactions table.
        $message = "Appointment #$appt_id successfully updated to Full Paid.";
    } else {
        $message = "Error updating payment status.";
    }
    $updateStmt->close();

    // 2. Refresh the page to reflect changes in the "Status & Payment Info" column
    header("Location: staff_dashboard.php");
    exit;
}
// --- Handle Mark as Partial Paid ---
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['mark_partial_paid'])) {
    $appt_id = intval($_POST['appointment_id']);
    
    // Update the payment_status in the appointments table to 'Partial Paid'
    $updateStmt = $conn->prepare("UPDATE appointments SET payment_status = 'Partial Paid' WHERE id = ?");
    $updateStmt->bind_param("i", $appt_id);
    
    if ($updateStmt->execute()) {
        $message = "Appointment #$appt_id updated to Partial Paid.";
    } else {
        $message = "Error updating payment status.";
    }
    $updateStmt->close();

    header("Location: staff_dashboard.php");
    exit;
}
?>

<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<title>Staff Dashboard</title>
<link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/css/bootstrap.min.css" rel="stylesheet">
<link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.5.0/css/all.min.css">
<style>
/* --- Global Accessibility Overhaul --- */
* { 
    margin: 0; 
    padding: 0; 
    box-sizing: border-box; 
    font-family: 'Segoe UI', Tahoma, Geneva, Verdana, sans-serif; 
}
body {
  position: relative;
  color: #fff;
  font-family: 'Segoe UI', Tahoma, Geneva, Verdana, sans-serif;
  margin: 0;
  padding: 0;
  z-index: 1;
  overflow-x: hidden;
  overflow-y: auto;
}

body::before {
  content: "";
  position: fixed;
  inset: 0;
  background: url("../image/st therese.jpg") no-repeat center center fixed;
  background-size: cover;
  filter: blur(6px); /* Same blur as User Dashboard */
  transform: scale(1.1); /* Prevents white edges from blur */
  z-index: -1;
}
/* --- Search Bar: Large Click Area --- */
.search-bar {
    width: 95%;
    margin: 30px auto;
    text-align: right;
    padding: 10px 20px;
}

.search-bar input {
    width: 350px; /* Wider for shaky hands */
    padding: 15px 20px; /* Thick padding */
    border-radius: 10px;
    border: 2px solid #FFB800; 
    background: rgba(255, 255, 255, 1); /* Solid white for extreme contrast */
    font-size: 18px; 
    color: #000;
    transition: all 0.3s ease;
    box-shadow: 0 4px 15px rgba(0,0,0,0.4);
}

.search-bar input:focus {
    outline: none;
    border-color: #FFB800;
    box-shadow: 0 0 12px rgba(255, 184, 0, 0.8);
}

.search-bar input::placeholder {
    color: #666;
}

/* --- Survey Area & Large Cards --- */
.survey-area {
    display: flex;
    gap: 30px; 
    flex-wrap: wrap;
    justify-content: space-between;
    margin: 40px 0;
}

.survey-card {
    background: linear-gradient(145deg, rgba(20,25,32,0.98), rgba(45,52,61,0.98));
    border-radius: 15px;
    padding: 35px; /* Deep internal padding */
    flex: 1 1 350px;
    box-shadow: 0 10px 30px rgba(0, 0, 0, 0.6);
    color: #fff;
    transition: transform 0.3s ease, box-shadow 0.3s ease;
    border: 1px solid rgba(255,255,255,0.1);
}

.survey-card:hover {
    transform: translateY(-5px);
    box-shadow: 0 15px 35px rgba(0, 0, 0, 0.8);
}

.survey-card h4 {
    font-size: 1.6rem; 
    margin-bottom: 20px;
    border-bottom: 2px solid #FFB800; 
    padding-bottom: 12px;
}

/* --- Charts: Lightning Green --- */
.chart-card .chart-stat {
    display: flex;
    align-items: center;
    gap: 15px;
    margin-bottom: 15px;
}

.chart-card .chart-stat .big {
    font-size: 42px; /* Huge numbers */
    font-weight: 800;
    color: #5FD68D; /* Soft warm green */
    text-shadow: 0 0 10px rgba(95, 214, 141, 0.2);
}

.chart-card canvas {
    display: block;
    margin: 0 auto;
    max-width: 100%;
    height: 280px !important; /* Taller charts */
}

/* --- Feedback: High Contrast Row separation --- */
.feedback-card {
    flex: 1 1 100%;
    max-height: 450px; 
    overflow-y: auto;
    padding: 30px;
    background: linear-gradient(145deg, rgba(34,40,49,0.95), rgba(20,25,32,0.98));
}

.recent-comments {
    display: flex;
    flex-direction: column;
    gap: 15px;
}

.comment-item {
    padding: 20px 25px; 
    background: rgba(255, 255, 255, 0.05);
    border-left: 6px solid #5FD68D; /* Soft green */
    border-radius: 12px;
    transition: background 0.3s ease;
}

.comment-item:hover {
    background: rgba(0, 184, 148, 0.15);
}

.comment-text {
    margin-top: 10px;
    color: #eee;
    line-height: 1.7;
    font-size: 18px;
}

.comment-item .small {
    font-size: 14px;
    color: #bbb;
}

/* --- Topbar: Maximum Button Size --- */
.topbar {
    display: flex;
    justify-content: space-between;
    align-items: center;
    padding: 15px 30px;
    background: rgba(0,0,0,0.85); 
    backdrop-filter: blur(15px);
    gap: 15px;
    position: sticky;
    top: 0;
    z-index: 1000;
    border-bottom: 2px solid #FFB800;
}

.topbar .transactions-link {
    color: #000;
    background: #FFB800;
    text-decoration: none;
    padding: 12px 25px; 
    border-radius: 8px;
    font-weight: 700;
    font-size: 18px;
    box-shadow: 0 4px 10px rgba(0,0,0,0.3);
}

.topbar .transactions-link:hover { background: #e6a200; }

.topbar .logo { font-weight: 700; font-size: 1.5rem; }

.topbar button {
    color: #FFB800;
    background: transparent;
    border: none;
    font-size: 2.2rem; 
    cursor: pointer;
    padding: 10px;
    border-radius: 10px;
}

/* --- Profile Overlay --- */
.profile-overlay {
    display: none;
    position: fixed;
    inset: 0;
    background: rgba(0, 0, 0, 0.4); /* Subtle dark tint over the blur */
    backdrop-filter: blur(5px); /* Extra layer of blur for the 'focus' look */
    justify-content: center;
    align-items: center;
    z-index: 3000;
    padding: 20px;
}

.profile-overlay.open { display: flex; }

.profile-card {
    background: linear-gradient(145deg, #2f3640, #1e2228);
    border: 1px solid #444;
    border-radius: 20px;
    width: 480px;
    max-width: 100%;
    padding: 45px;
    text-align: center;
    color: #dfd0b8;
    box-shadow: 0 12px 40px rgba(0, 0, 0, 0.7);
    display: flex;
    flex-direction: column;
    align-items: center;
    position: relative;
}
.profile-card .close-btn {
    position: absolute;
    top: 15px;
    right: 20px;
    background: transparent; /* Removes the white/default background */
    border: none;
    color: #FFB800; /* Gold color to match theme */
    font-size: 24px;
    cursor: pointer;
    padding: 5px;
    line-height: 1;
    transition: all 0.3s ease;
}

.profile-card .close-btn:hover {
    color: #ee5253; /* Turns red on hover for clarity */
    transform: scale(1.2);
}

.profile-avatar { width: 110px; height: 110px; margin-bottom: 20px; }
.profile-avatar i { font-size: 90px; color: #FFB800; }

.profile-card h3 {
    margin: 15px 0;
    font-size: 30px;
    color: #fff;
    border-bottom: 3px solid #948979;
    padding-bottom: 12px;
}

.profile-card .email, .profile-card .profile-info div { font-size: 17px; color: #b4a393; margin-bottom: 5px; }

.profile-card .btn-action {
    background: #948979;
    color: #222831;
    width: 100%;
    padding: 15px 25px;
    border: none;
    border-radius: 10px;
    cursor: pointer;
    font-weight: 700;
    font-size: 18px;
    transition: background 0.3s ease, transform 0.1s ease;
    margin-top: 12px;
}

.profile-card .logout-btn { background: #ef476f; color: #fff; margin-top: 20px; }
.close-btn { position: absolute; top: 15px; right: 20px; font-size: 24px; color: #fff; cursor: pointer; }

/* --- Modals --- */
.modal {
    display: none;
    position: fixed;
    inset: 0;
    background: rgba(0,0,0,0.85);
    justify-content: center;
    align-items: center;
    z-index: 3000;
    padding: 20px;
}

.modal.open { display: flex; }

.modal-content {
    background: rgba(34,40,49,0.98);
    padding: 45px;
    border-radius: 15px;
    width: 450px;
    position: relative;
    color: #fff;
    border: 1px solid #FFB800;
}

.close-modal { position: absolute; top: 15px; right: 20px; font-size: 2rem; color: #FFB800; }

/* --- Navigation & Container --- */
.admin-nav {
    display: flex;
    gap: 15px;
    padding: 15px 25px;
    background: rgba(0,0,0,0.5);
    backdrop-filter: blur(8px);
    margin-top: 20px;
    border-radius: 10px;
}

.admin-nav a, .admin-nav button {
    color: #000;
    font-weight: 700;
    padding: 12px 22px;
    border-radius: 8px;
    background: #FFB800;
    font-size: 18px;
    cursor: pointer;
    border: none;
}

.container {
    max-width: 1500px;
    margin: 40px auto 120px;
    background-color: rgba(0,0,0,0.8);
    padding: 50px; /* Massive padding for focus */
    border-radius: 20px;
    box-shadow: 0 10px 40px rgba(0,0,0,0.7);
    font-size: 18px; 
}

/* --- Tables: Elder Friendly Spacing --- */
table { 
    width: 100%; 
    border-collapse: separate; 
    border-spacing: 0 12px; /* Gap between rows */
    margin-bottom: 50px; 
    color: #fff; 
}

th, td { padding: 15px 22px; text-align: left; }

th { 
    background: #FFB800; 
    color: #000; 
    font-weight: 500; 
    font-size: 20px; 
    text-transform: uppercase;
}

td { 
    background: rgba(34, 40, 49, 0.95); 
    border-bottom: 1px solid #444; 
    font-size: 20px; 
    letter-spacing: 0.3px;
}

/* Keep user name in a single line and align cells vertically */
.appointmentsTable { table-layout: fixed; }
.appointmentsTable td { vertical-align: middle; }
.appointmentsTable td:nth-child(1) { width: 28%; white-space: nowrap; overflow: hidden; text-overflow: ellipsis; }
.appointmentsTable td:nth-child(2) { width: 20%; }
.appointmentsTable td:nth-child(3) { width: 22%; }
.appointmentsTable td:nth-child(4) { width: 12%; }
.appointmentsTable td:nth-child(5) { width: 18%; }

tr:nth-child(even) td { background: rgba(255,255,255,0.05); }

.status span { padding: 12px 24px; border-radius: 12px; font-weight: 800; font-size: 18px; }
.pending { background-color: #ff6b6b; color: #fff; }
.approved { background-color: #00ffcc; color: #000; }
.denied { background-color: #ee5253; color: #fff; }

.payment-full { color: #5FD68D; font-weight: 900; font-size: 22px; }
.payment-half { color: #fcbf49; font-weight: 900; font-size: 22px; }
.payment-notpaid { color: #D66B5F; font-weight: 900; font-size: 22px; }

/* --- Schedules --- */
.schedule-display { margin: 30px 0; }
.schedule-grid { display: grid; grid-template-columns: repeat(auto-fit, minmax(320px, 1fr)); gap: 30px; }
.schedule-card { 
    background: rgba(255, 255, 255, 0.05); 
    border: 3px solid #948979; 
    border-radius: 15px; 
    padding: 30px; 
}

.schedule-card h4 { color: #FFB800; margin-bottom: 15px; font-size: 22px; }
.schedule-card p { color: #DFD0B8; margin: 10px 0; line-height: 1.8; font-size: 17px; }

/* --- Responsive & Footer --- */
@media(max-width:768px){ 
    .admin-nav { flex-direction: column; } 
    .container { padding: 25px; }
    .search-bar input { width: 100%; }
}

.developer-footer {
  background: rgba(0,0,0,0.8);
  border-top: 1px solid rgba(255,255,255,0.15);
  padding: 15px 10px;
  text-align: center;
  font-size: 14px;
}

.footer-title { font-size: 12px; color: #FFB800; margin-bottom: 8px; text-transform: uppercase; }
.developer-carousel { overflow: hidden; position: relative; height: 25px; }
.carousel-container { display: flex; transition: transform 0.5s ease; }
.carousel-slide { min-width: 100%; text-align: center; font-weight: 700; color: #f1f1f1; }
/* YEAR SECTION */
.year-section {
    margin-bottom: 25px;
    border-radius: 12px;
    overflow: hidden;
    background: rgba(255,255,255,0.05);
    border: 1px solid rgba(255,255,255,0.1);
}

.year-header {
    display: flex;
    align-items: center;
    gap: 12px;
    padding: 18px 22px;
    background: linear-gradient(135deg, #FFB800, #e6a200);
    color: #000;
    font-weight: 800;
    cursor: pointer;
    transition: 0.3s ease;
}

.year-header:hover {
    background: linear-gradient(135deg, #ffd24d, #FFB800);
}

.year-toggle {
    font-size: 18px;
    transition: transform 0.3s ease;
}

.year-title {
    font-size: 20px;
}

.appointment-count {
    margin-left: auto;
    font-size: 16px;
}

/* ENHANCED RESPONSIVE - MOBILE & TABLET */
@media (max-width: 1024px) {
    body { padding: 10px; }
    .container { max-width: 95%; padding: 30px 20px; }
    table { font-size: 14px; }
    th, td { padding: 15px 12px; font-size: 13px; }
}

@media (max-width: 768px) {
    body { padding: 5px; font-size: 13px; }
    .container { max-width: 95%; padding: 20px 15px; margin: 30px auto 80px; }
    .topbar { flex-direction: column; gap: 8px; }
    .topbar > div { display: flex; flex-direction: column; gap: 8px; }
    .topbar a { width: 100%; padding: 10px; font-size: 12px; text-align: center; }
    table { width: 100%; font-size: 11px; }
    th, td { padding: 10px 8px; font-size: 11px; }
    .search-bar { width: 95%; margin: 20px auto; }
    .schedule-grid { grid-template-columns: 1fr; gap: 15px; }
    .schedule-card { padding: 15px; }
    .schedule-card h4 { font-size: 16px; }
    .admin-nav { flex-direction: column; }
    .admin-nav a, .admin-nav button { width: 100%; padding: 10px; font-size: 14px; }
    h2, h3 { font-size: 16px; }
}

@media (max-width: 480px) {
    body { padding: 3px; font-size: 11px; }
    .container { padding: 15px 10px; }
    .topbar { gap: 6px; }
    table { font-size: 10px; }
    th, td { padding: 8px 5px; font-size: 9px; }
    .schedule-card { padding: 10px; }
    .year-header { padding: 12px 15px; }
}
/* Enhanced Password Modal Styling */
#passwordModal .modal-content {
    background: #1e2228;
    border: 2px solid #FFB800;
    border-radius: 15px;
    padding: 30px;
    width: 100%;
    max-width: 400px; /* Slimmer, more professional width */
    box-shadow: 0 15px 35px rgba(0, 0, 0, 0.8);
}

#passwordModal h3 {
    color: #FFB800;
    text-align: center;
    margin-bottom: 25px;
    font-size: 24px;
    font-weight: 700;
}

#passwordModal form {
    display: flex;
    flex-direction: column;
    gap: 15px; /* Consistent spacing between rows */
}

#passwordModal label {
    color: #dfd0b8;
    font-size: 14px;
    margin-bottom: -10px; /* Pull label closer to its input */
    font-weight: 600;
}

#passwordModal input {
    background: rgba(255, 255, 255, 0.05);
    border: 1px solid #444;
    border-radius: 8px;
    padding: 12px;
    color: #fff;
    font-size: 16px;
    transition: border-color 0.3s ease;
}

#passwordModal input:focus {
    outline: none;
    border-color: #FFB800;
    background: rgba(255, 255, 255, 0.1);
}

#passwordModal button[type="submit"] {
    background: #FFB800;
    color: #000;
    border: none;
    padding: 14px;
    border-radius: 8px;
    font-weight: 800;
    font-size: 16px;
    margin-top: 10px;
    cursor: pointer;
    transition: transform 0.2s, background 0.3s;
}

#passwordModal button[type="submit"]:hover {
    background: #e6a200;
    transform: translateY(-2px);
}

#passwordModal button[type="submit"]:active {
    transform: translateY(0);
}
.badge-partial-paid {
    background-color: #fcbf49;  /* Amber/Orange color */
    color: #222831;
    font-weight: 700;
}
</style>
<script src="https://cdn.jsdelivr.net/npm/chart.js"></script>
</head>
<body>

<!-- TOPBAR -->
<div class="topbar">
    <div style="display:flex; gap:12px; align-items:center;">
        <a href="#appointments" class="transactions-link" style="color:#000;text-decoration:none;font-weight:600;padding:8px 14px;border-radius:8px;background:#FFB800;border:none;cursor:pointer;box-shadow:0 4px 10px rgba(0,0,0,0.2);">Appointments</a>
        <a href="#schedule" class="transactions-link" style="color:#000;text-decoration:none;font-weight:600;padding:8px 14px;border-radius:8px;background:#FFB800;border:none;cursor:pointer;box-shadow:0 4px 10px rgba(0,0,0,0.2);">Fixed Schedule</a>
       <button onclick="openOverlay('transOverlay')" class="transactions-link" style="background:#FFB800; color:#222831; padding:10px 15px; border-radius:8px; font-weight:900; border:none; cursor:pointer; display: inline-flex; align-items: center; gap: 8px;">
    <i class="fas fa-file-invoice-dollar"></i> PENDING TRANSACTIONS
</button>
    </div>
    <div><button onclick="toggleProfile()"><i class="fa-solid fa-user-circle fa-lg"></i></button></div>
</div>

<!-- PROFILE MODAL -->
<div class="profile-overlay" id="profileOverlay">
    <div class="profile-card">
        <button class="close-btn" onclick="toggleProfile()">&times;</button>
        <div class="profile-avatar"><i class="fa-solid fa-user-circle"></i></div>
        <h3><?= $staffName ?></h3>
        <div class="email"><?= $staffEmail ?></div>
        <button class="btn-action" onclick="openModal()">Change Password</button>
        <a href="logout.php" class="btn-action logout-btn">Logout</a>
    </div>
</div>

<!-- PASSWORD MODAL -->
<div class="modal" id="passwordModal">
    <div class="modal-content">
        <span class="close-modal" onclick="closeModal()">&times;</span>
        <h3>Change Password</h3>
        <?php if($message): ?>
        <p style="text-align:center;color:<?= strpos($message,'success')!==false?'lightgreen':'#ff6b6b' ?>"><?= $message ?></p>
        <?php endif; ?>
        <form method="post">
            <input type="hidden" name="change_password" value="1">
            <label>Current Password</label>
            <input type="password" name="current_password" required>
            <label>New Password</label>
            <input type="password" name="new_password" required>
            <label>Confirm New Password</label>
            <input type="password" name="confirm_password" required>
            <button type="submit">Update Password</button>
        </form>
    </div>
</div>

<div id="transOverlay" class="overlay-system" style="display:none; position:fixed; top:0; left:0; width:100%; height:100%; background:rgba(0,0,0,0.8); z-index:9999; overflow-y:auto;">
    <div class="overlay-body" style="background:#1a1e23; margin:5% auto; width:90%; max-width:1000px; padding:30px; border-radius:12px; position:relative; border: 1px solid #FFB800;">
        <span class="overlay-close-btn" onclick="closeOverlay('transOverlay')" style="position:absolute; right:20px; top:10px; font-size:30px; color:#FFB800; cursor:pointer;">&times;</span>
        
        <h2 style="color:#FFB800; border-bottom: 1px solid #444; padding-bottom:15px; margin-bottom:20px;">
            <i class="fas fa-file-invoice-dollar"></i> Payment Approvals
        </h2>
        
        <div style="overflow-x: auto;">
            <table style="width:100%; border-collapse: collapse; color:#dfd0b8;">
               <thead>
    <tr style="background:rgba(255,184,0,0.1); color:#FFB800; text-align:left;">
        <th style="padding:12px;">Appt #</th>
        <th style="padding:12px;">Customer</th>
        <th style="padding:12px;">Total Fee</th>
        <th style="padding:12px;">Amount to Verify</th>
        <th style="padding:12px;">Reference</th>
        <th style="padding:12px;">Action</th>
    </tr>
</thead>
<tbody>
    <?php while($row = $transRes->fetch_assoc()): 
        $balance = $row['total_amount'] - $row['paid_amount'];
        $submitted = $row['submitted_amount'] ?? 0;
    ?>
    <tr>
    <td style="padding:12px;">#<?= $row['appointment_id'] ?></td>
    <td style="padding:12px;"><?= htmlspecialchars($row['user_name']) ?></td>
    <td style="padding:12px;">₱<?= number_format($row['total_amount'], 2) ?></td>
    
    <td style="padding:12px; color:#FFB800; font-weight:bold;">
        ₱<?= number_format($submitted, 2) ?>
    </td>

    <td style="padding:12px;">
        <?= !empty($row['reference']) ? 
            '<strong>' . htmlspecialchars($row['reference']) . '</strong>' : 
            '<span style="color:#888;">₱0.00 (Walk-in)</span>' ?>
    </td>
    
   <td style="padding:12px;">
    <div style="display:flex; gap:8px;">
        <a href="process_payment.php?id=<?= $row['appointment_id'] ?>&status=Full" 
           class="btn btn-success btn-sm" 
           style="padding: 5px 10px; border-radius: 4px; text-decoration: none;"
           onclick="return confirm('Are you sure you want to ACCEPT this payment?')">
           Accept
        </a>

        <a href="process_payment.php?id=<?= $row['appointment_id'] ?>&status=Reject" 
           class="btn btn-danger btn-sm" 
           style="padding: 5px 10px; border-radius: 4px; text-decoration: none;"
           onclick="return confirm('Are you sure you want to REJECT this payment?')">
           Reject
        </a>
    </div>
</td>
</tr>
    <?php endwhile; ?>
</tbody>
            </table>
        </div>
    </div>
</div>

<!-- MAIN CONTAINER -->
<div class="container">
<h2>Welcome, <?= $staffName ?>!</h2>
<!-- APPOINTMENTS -->
<h3 id="appointments">All Appointments</h3>
<div class="search-bar">
    <input type="text" id="appointmentSearch" placeholder="Search appointments by user, service, or date...">
    <i class="fa fa-search"></i>
</div>

<?php
// at top after your other logic
$survey_notice = '';
if (isset($_GET['survey_submitted']) && $_GET['survey_submitted'] == '1') {
    $survey_notice = "New survey submitted.";
}
?>
<?php if ($survey_notice): ?>
    <div style="background:#00b894;color:#051017;padding:12px;border-radius:8px;margin-bottom:16px;font-weight:700; text-align:center;">
        <?= htmlspecialchars($survey_notice) ?>
    </div>
<?php endif; ?>

<?php if(empty($appointments)): ?>
    <p style="text-align:center; color:lightyellow;">No appointments found.</p>
<?php else: ?>
    <?php
    // Group appointments by year for cleaner staff view
    $appointmentsByYear = [];
    foreach ($appointments as $a) {
        $year = !empty($a['appointment_date']) ? substr($a['appointment_date'],0,4) : date('Y');
        $appointmentsByYear[$year][] = $a;
    }
    krsort($appointmentsByYear);
    ?>

    <?php foreach ($appointmentsByYear as $year => $group): ?>
        <div class="year-section collapsed" data-year="<?= htmlspecialchars($year) ?>">
            <div class="year-header" onclick="toggleYearSection(this)">
    <span class="year-toggle">►</span>
    <span class="year-title"><?= htmlspecialchars($year) ?></span>
    <span class="appointment-count">(<?= count($group) ?> appointments)</span>
</div>
<table class="appointmentsTable year-table" style="display: none; margin-bottom:20px;">
    <tr>
        <th>User</th>
        <th>Service</th>
        <th>Requested Date</th>
        <th>Status & Payment Info</th> 
        <th>Payment Action</th> 
        <th>Notify</th>
    </tr>
     <?php foreach ($group as $row): ?>
    <?php
        $totalPrice = floatval($row['price'] ?? 0);
        $paidRes = $conn->query(
            "SELECT SUM(amount) AS paid
             FROM transactions
             WHERE appointment_id = " . intval($row['id']) . "
               AND status = 'completed'"
        );
        $paidData = $paidRes->fetch_assoc();
        $actualPaid = floatval($paidData['paid'] ?? 0);

        if ($row['payment_status'] === 'Full Paid') {
            $displayPaid      = $totalPrice;
            $displayRemaining = 0;
        } else {
            $displayPaid      = $actualPaid;
            $displayRemaining = $totalPrice - $actualPaid;
        }
    ?>
    <tr>
        <td><?= htmlspecialchars($row['name']) ?></td>
        <td><?= htmlspecialchars($row['type']) ?></td>
        <td><?= htmlspecialchars($row['appointment_date']) ?></td>

        <!-- status/amount column: only numbers -->
        <td class="status">
            <div style="font-size:0.85em; margin-top:10px;
                        padding:5px; border-radius:5px;
                        background:rgba(255,255,255,0.05);">
                <div style="color:#5FD68D;">
                    <strong>Paid:</strong> ₱<?= number_format($displayPaid,2) ?>
                </div>
                <div style="color:#ff6b6b;">
                    <strong>Rem:</strong> ₱<?= number_format($displayRemaining,2) ?>
                </div>
            </div>
        </td>

        <!-- action column derives its own label -->
        <td>
            <?php
                if (!empty($pendingMap[intval($row['id'])])) {
                    echo '<span style="background:#ff6b6b;color:#fff;
                                      padding:8px 14px;border-radius:14px;
                                      font-weight:800;font-size:16px;
                                      display:inline-block;">⏳ Pending</span>';
                } else {
                    if ($displayRemaining <= 0) {
                        echo '<span class="payment-full"
                                  style="padding:5px 10px;border-radius:8px;
                                         display:inline-block;font-size:14px;">
                                  Full Paid
                              </span>';
                    } elseif ($displayPaid > 0) {
                        echo '<span class="payment-half"
                                  style="padding:5px 10px;border-radius:8px;
                                         display:inline-block;font-size:14px;">
                                  Partial Paid
                              </span>';
                    } else {
                        echo '<span class="payment-notpaid"
                                  style="padding:5px 10px;border-radius:8px;
                                         display:inline-block;font-size:14px;">
                                  Not Paid
                              </span>';
                    }

                    if ($displayRemaining > 0) {
                        echo '<form method="POST" style="margin-top:8px;">
                                <input type="hidden" name="appointment_id"
                                       value="'.intval($row['id']).'">
                                <button type="submit" name="mark_fully_paid"
                                        style="background:#28a745;color:#fff;
                                               border:none;padding:5px 10px;
                                               border-radius:5px;font-size:12px;
                                               cursor:pointer;"
                                        onclick="return confirm(\'Mark as Fully Paid?\')">
                                    Click Full Paid
                                </button>
                              </form>';
                    }
                }
            ?>
        </td>
        <td>
            <form class="notify-form" method="post" action="send_notification.php">
                <input type="hidden" name="user_id" value="<?= $row['user_id'] ?>">
                <input type="hidden" name="appointment_id" value="<?= $row['id'] ?>">
                <select name="message" onchange="toggleCustomMessage(this, 'customMessageStaff<?= $row['id'] ?>')">
                    <option value="">Choose...</option>
                    <option value="1">💰 Payment Reminder</option>
                    <option value="2">✅ Booking Confirmation</option>
                    <option value="custom">Optional</option>
                </select>
                <button type="submit" style="margin-top:5px;">Send</button>
            </form>
        </td>
    </tr>
    <?php endforeach; ?>
</table>
        </div>
    <?php endforeach; ?>
<?php endif; ?>

<hr style="margin:40px 0; border-color:#948979;" id="schedule">

<!-- FIXED SCHEDULE DISPLAY -->
<h3>Fixed Service Schedule</h3>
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

<!-- Survey summary area (place near top of container) -->
<div class="survey-area">
    <div class="survey-card chart-card">
        <h4>Ratings (All time)</h4>
        <div class="chart-stat" id="avgRatingStat">
            <!-- JS will populate -->
        </div>
        <canvas id="staffRatingChart"></canvas>
    </div>

    <div class="survey-card chart-card">
        <h4>Helpful (Yes / No)</h4>
        <div class="chart-stat" id="helpfulStat">
            <!-- JS will populate -->
        </div>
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

<style>
    .chat-btn {
    position: fixed;
    bottom: 30px;
    right: 30px;
    background: #FFB800;
    color: #222831;
    width: 65px;
    height: 65px;
    border-radius: 50%;
    display: flex;
    justify-content: center;
    align-items: center;
    font-size: 26px;
    cursor: pointer;
    z-index: 10000;
    box-shadow: 0 4px 15px rgba(0,0,0,0.5);
    transition: transform 0.2s ease;
    position: relative;
}
.chat-badge {
    position: absolute;
    top: -4px;
    right: -4px;
    background: #ff6b6b;
    color: #fff;
    font-size: 12px;
    font-weight: 700;
    padding: 2px 6px;
    border-radius: 12px;
    display: inline-block;
}

.chat-btn:hover {
    transform: scale(1.1);
}
    /* Wider window for staff to fit the user list */
 .chat-window {
    position: fixed;
    bottom: 100px;
    right: 30px;
    width: 500px;
    height: 450px;
    background: rgba(34, 40, 49, 0.9); /* Transparent background */
    backdrop-filter: blur(15px); /* Add blur behind the window */
    border: 1px solid rgba(255, 184, 0, 0.3); /* Softer border */
    border-radius: 15px;
    z-index: 9999;
    overflow: hidden;
    box-shadow: 0 10px 30px rgba(0,0,0,0.6);
    display: flex;
    flex-direction: column;
    visibility: hidden;
    opacity: 0;
    transform: translateY(20px);
    transition: all 0.3s ease;

}  .chat-header {
    background: #FFB800;
    color: #000;
    padding: 12px 15px;
    font-weight: bold;
    display: flex;
    justify-content: space-between;
    box-shadow: 0 2px 10px rgba(0,0,0,0.2); /* Add depth */
}
.chat-window.open {
    visibility: visible;
    opacity: 1;
    transform: translateY(0);
}
    .chat-container { display: flex; height: 100%; }
    
    /* User List Sidebar */
    .user-sidebar {
    width: 180px;
    background: rgba(26, 30, 36, 0.8);
    border-right: 1px solid rgba(255, 255, 255, 0.1);
    overflow-y: auto;
}
    .user-sidebar-header { padding: 10px; font-size: 12px; color: #FFB800; text-transform: uppercase; border-bottom: 1px solid #444; }
    .user-item { padding: 10px 12px; color: #fff; cursor: pointer; font-size: 13px; border-bottom: 1px solid #2a2f35; transition: 0.12s; display:flex; justify-content:space-between; align-items:center; }
    .user-item:hover { background: rgba(255,255,255,0.02); }
    .user-item.active { background: #FFB800; color: #000; }
    .user-left { display:flex; align-items:center; gap:8px; }
    .user-name { font-weight:600; }
    .user-right { min-width:32px; display:flex; align-items:center; justify-content:flex-end; }
    .user-unread { background:#ff6b6b;color:#fff;padding:2px 8px;border-radius:12px;font-size:12px;font-weight:700; }

/* Notify form inside table */
.notify-form { display:flex; flex-direction:column; gap:8px; max-width:260px; }
.notify-form select, .notify-form input[type="text"] {
    background: #1f2327;
    color: #fff;
    border: 1px solid rgba(255,255,255,0.06);
    padding: 8px 10px;
    border-radius: 8px;
    font-size: 14px;
    outline: none;
}
.notify-form select:focus, .notify-form input[type="text"]:focus { box-shadow: 0 0 0 3px rgba(255,184,0,0.08); border-color: rgba(255,184,0,0.2); }
.notify-form button { background:#FFB800; color:#000; border:none; padding:8px 12px; border-radius:8px; font-weight:800; cursor:pointer; }
.notify-form button:hover { background:#e6a200; }

/* Staff chat window polished */
#staffChatWindow { box-shadow: 0 20px 40px rgba(0,0,0,0.6); }
#chat-header { font-size:16px; padding:12px 14px; }
#chat-msgs-staff { background: linear-gradient(180deg, rgba(0,0,0,0.02), transparent); padding:12px; }
.msg { max-width:75%; padding:10px 12px; border-radius:14px; margin:6px 0; display:inline-block; }
.sent { background:#FFB800; color:#000; align-self:flex-end; border-bottom-right-radius:4px; }
.received { background:#2f3438; color:#DFD0B8; align-self:flex-start; border-bottom-left-radius:4px; }
.chat-footer input { padding:10px 12px; border-radius:10px; border:1px solid rgba(255,255,255,0.04); }
.chat-footer button { background:#FFB800; border-radius:10px; padding:8px 10px; border:none; color:#000; }

/* Make small screens hide sidebar (improved) */
@media (max-width:700px) {
    #staffChatWindow { width: calc(100% - 40px); right:20px; left:20px; }
    #user-list { display:none; }
}

    /* Main Chat Area */
    .chat-main { flex: 1; display: flex; flex-direction: column; }
    .chat-header { background: #FFB800; color: #000; padding: 10px; font-weight: bold; display: flex; justify-content: space-between; }
    #chat-msgs { flex: 1; padding: 15px; overflow-y: auto; display: flex; flex-direction: column; gap: 8px; background: rgba(0,0,0,0.05); }
    .msg { padding: 8px 12px; border-radius: 10px; max-width: 85%; font-size: 13px; }
    .sent { background: #FFB800; color: #000; align-self: flex-end; }
    .received { background: #393E46; color: #DFD0B8; align-self: flex-start; }
    .chat-footer { display: flex; padding: 10px; border-top: 1px solid #444; }
    .chat-footer input { flex: 1; background: transparent; border: none; color: #fff; outline: none; }
</style>

<div class="chat-btn" onclick="toggleStaffChat()" style="position:fixed; bottom:30px; right:30px; background:#FFB800; color:#222831; width:60px; height:60px; border-radius:50%; display:flex; justify-content:center; align-items:center; cursor:pointer; z-index:9999;">
    <i class="fas fa-comment-dots"></i>
    <?php if(isset($unreadMsgCount) && $unreadMsgCount > 0): ?>
        <span id="staffChatBadge" class="chat-badge"><?= $unreadMsgCount ?></span>
    <?php endif; ?>
</div>
<div id="staffChatWindow" style="display:none; position:fixed; bottom:100px; right:30px; width:500px; height:450px; background:#222831; border:2px solid #FFB800; border-radius:15px; z-index:9999; overflow:hidden;">
    <div style="display:flex; height:100%;">
        <div id="user-list" style="width:180px; background:#1a1e24; border-right:1px solid #444; overflow-y:auto; padding:10px;"></div>
        <div style="flex:1; display:flex; flex-direction:column;">
            <div id="chat-header" style="background:#FFB800; color:#000; padding:10px; font-weight:bold;">Select a User</div>
            <div id="chat-msgs-staff" style="flex:1; padding:15px; overflow-y:auto; display:flex; flex-direction:column; gap:8px;"></div>
            <div style="display:flex; padding:10px; border-top:1px solid #444;">
                <input type="text" id="staffInput" placeholder="Reply..." style="flex:1; background:transparent; border:none; color:#fff; outline:none;">
                <button onclick="sendStaffChat()" style="background:none; border:none; color:#FFB800; cursor:pointer;"><i class="fas fa-paper-plane"></i></button>
            </div>
        </div>
    </div>
</div>

<script>
let activeUid = null;
function toggleStaffChat() {
    const win = document.getElementById('staffChatWindow');
    win.style.display = (win.style.display === 'flex') ? 'none' : 'flex';
    if(win.style.display === 'flex') {
        fetchUsers();
        updateStaffBadge();
    }
}

function updateStaffBadge() {
    fetch('chat_handler.php?unread_count=1')
        .then(r => r.text())
        .then(cnt => {
            const n = Number(cnt);
            let badge = document.getElementById('staffChatBadge');
            const btn = document.querySelector('.chat-btn');
            if (n > 0) {
                // create badge if missing
                if (!badge && btn) {
                    badge = document.createElement('span');
                    badge.id = 'staffChatBadge';
                    badge.className = 'chat-badge';
                    btn.appendChild(badge);
                }
                if (badge) {
                    badge.textContent = n;
                    badge.style.display = 'inline-block';
                }
            } else {
                // remove badge when no unread messages
                if (badge && badge.parentNode) badge.parentNode.removeChild(badge);
            }
        })
        .catch(() => {});
}
function fetchUsers() {
    fetch('chat_handler.php?fetch_users=1').then(r => r.text()).then(html => { document.getElementById('user-list').innerHTML = html; });
}
function selectUser(id, name) {
    activeUid = id;
    document.getElementById('chat-header').innerText = "Chatting with: " + name;
    loadStaffMsgs();
}
function loadStaffMsgs() {
    if(!activeUid) return;
    fetch(`chat_handler.php?fetch_msg=1&receiver_id=${activeUid}`).then(r => r.text()).then(html => {
        const box = document.getElementById('chat-msgs-staff');
        box.innerHTML = html;
        box.scrollTop = box.scrollHeight;
        updateStaffBadge();
    });
}
function sendStaffChat() {
    const input = document.getElementById('staffInput');
    if(!activeUid || !input.value.trim()) return;
    const fd = new FormData();
    fd.append('send_msg', 1); fd.append('message', input.value); fd.append('receiver_id', activeUid);
    fetch('chat_handler.php', { method: 'POST', body: fd }).then(() => { input.value = ''; loadStaffMsgs(); });
}
setInterval(() => { if(document.getElementById('staffChatWindow').style.display === 'flex') { loadStaffMsgs(); fetchUsers(); } updateStaffBadge(); }, 3000);
</script>
<script>
    function toggleCustomMessage(select, inputId) {
    const input = document.getElementById(inputId);
    if(select.value === 'custom') {
        input.style.display = 'block';
        input.focus();
    } else {
        input.style.display = 'none';
        input.value = '';
    }
}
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
    const ratingChart = new Chart(rCtx, {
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

    const helpfulStatEl = document.getElementById('helpfulStat');
    helpfulStatEl.innerHTML = `<div class="big">${totalHelpful ? yesPercent + '%' : '—'}</div><div style="color:#ddd">${totalHelpful} responses • Yes recommend</div>`;

    const helpfulChart = new Chart(hCtx, {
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
            }).catch(err => {
                console.warn('Polling error', err);
            });
    }, 30000);

});
</script>

<script>
// Set min datetime to current datetime
const slotInput = document.getElementById('new_slot');
if(slotInput){
    const now = new Date();

    // Format as YYYY-MM-DDTHH:MM
    function formatDateTime(date) {
        const yyyy = date.getFullYear();
        const mm = String(date.getMonth()+1).padStart(2,'0');
        const dd = String(date.getDate()).padStart(2,'0');
        const hh = String(date.getHours()).padStart(2,'0');
        const min = String(date.getMinutes()).padStart(2,'0');
        return `${yyyy}-${mm}-${dd}T${hh}:${min}`;
    }

    // Minimum datetime is now
    slotInput.min = formatDateTime(now);

    // Optional: prevent selecting time outside 9am-2pm on submit
    slotInput.addEventListener('change', function() {
        const dt = new Date(this.value);
        const hours = dt.getHours();
        if (hours < 9 || hours > 14) {
            alert("Please select a time between 9:00 AM and 2:00 PM.");
            this.value = "";
        }
    });
}

// Profile toggle
function toggleProfile() { document.getElementById('profileOverlay').classList.toggle('open'); }

// Password modal
function openModal() { document.getElementById('passwordModal').classList.add('open'); }
function closeModal() { document.getElementById('passwordModal').classList.remove('open'); }
window.addEventListener('click', function(e){ if(e.target === document.getElementById('passwordModal')) closeModal(); });

// Add Slot toggle
function togglePanel(id) {
    const panel = document.getElementById(id);
    panel.classList.toggle('open');
    
    // Optional: Scroll into view when opened
    if (panel.classList.contains('open')) {
        panel.scrollIntoView({ behavior: 'smooth', block: 'start' });
    }
}
// Appointment Search Filter (FIXED)
document.getElementById('appointmentSearch').addEventListener('keyup', function() {
    const filter = this.value.toLowerCase();
    const tables = document.querySelectorAll('.appointmentsTable');

    tables.forEach(table => {
        const rows = table.querySelectorAll('tr');

        rows.forEach((row, index) => {
            if (index === 0) return; // Skip header row
            const text = row.textContent.toLowerCase();
            row.style.display = text.includes(filter) ? '' : 'none';
        });
    });
});
function toggleYearSection(header) {
    const section = header.closest('.year-section');
    const table = section.querySelector('.year-table');
    const toggleIcon = header.querySelector('.year-toggle');

    const isHidden = table.style.display === 'none';

    table.style.display = isHidden ? 'table' : 'none';
    toggleIcon.textContent = isHidden ? '▼' : '►';
}
</script>
</div> <!-- end .container, footer moved outside of table -->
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

function openOverlay(id) {
    document.getElementById(id).style.display = 'block';
    document.body.style.overflow = 'hidden'; // Prevents background scrolling
}

function closeOverlay(id) {
    document.getElementById(id).style.display = 'none';
    document.body.style.overflow = 'auto'; // Restores scrolling
}

// Close overlay if user clicks outside the box
window.onclick = function(event) {
    if (event.target.className === 'overlay-system') {
        event.target.style.display = "none";
        document.body.style.overflow = 'auto';
    }
}

</script>
<script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/js/bootstrap.bundle.min.js"></script>
</body>
</html>