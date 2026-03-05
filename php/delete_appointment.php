<?php
session_start();
include "db.php";

// Authorization: Only admin/staff can delete appointments (based on role)
if (!isset($_SESSION['user']) || !in_array($_SESSION['user']['role'], ['admin', 'staff'])) {
    $_SESSION['error'] = "Unauthorized: Only admin can delete appointments.";
    header("Location: index.php");
    exit;
}

if (!isset($_GET['id']) || !is_numeric($_GET['id'])) {
    $_SESSION['error'] = "Invalid appointment ID.";
    header("Location: admin_dashboard.php");
    exit;
}

$appointment_id = intval($_GET['id']);
$admin_id = $_SESSION['user']['id'];

// Fetch appointment details before deleting (for logging)
$stmt = $conn->prepare("SELECT id, user_id, type, appointment_date FROM appointments WHERE id = ?");
$stmt->bind_param("i", $appointment_id);
$stmt->execute();
$result = $stmt->get_result();

if ($result->num_rows === 0) {
    $_SESSION['error'] = "Appointment not found.";
    header("Location: admin_dashboard.php");
    exit;
}

$appointment = $result->fetch_assoc();
$user_id = $appointment['user_id'];
$stmt->close();

// Log the deletion to appointment history
$action_desc = "DELETED by admin - Type: {$appointment['type']}, Date: {$appointment['appointment_date']}";
$log_stmt = $conn->prepare("INSERT INTO appointment_history (appointment_id, user_id, action) VALUES (?, ?, ?)");
$log_stmt->bind_param("iis", $appointment_id, $user_id, $action_desc);
if (!$log_stmt->execute()) {
    error_log("Failed to log appointment deletion: " . $conn->error);
}
$log_stmt->close();

// Delete the appointment with prepared statement
$delete_stmt = $conn->prepare("DELETE FROM appointments WHERE id = ?");
$delete_stmt->bind_param("i", $appointment_id);
if ($delete_stmt->execute()) {
    $_SESSION['success'] = "Appointment deleted successfully. Action has been recorded.";
} else {
    $_SESSION['error'] = "Failed to delete appointment.";
}
$delete_stmt->close();

header("Location: admin_dashboard.php");
exit;
?>
