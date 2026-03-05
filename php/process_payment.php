<?php
session_start();
include "db.php";

if (!isset($_SESSION['user']) || $_SESSION['user']['role'] !== 'staff') {
    exit("Unauthorized");
}

$appointment_id = intval($_GET['id']);
$status_type = $_GET['status']; // Full, Half, or Reject

if ($appointment_id > 0) {
    if ($status_type === 'Reject') {
        // If rejected, we mark the appointment as deleted so it disappears
        $conn->query("UPDATE appointments SET is_deleted = 1 WHERE id = $appointment_id");
    } else {
        // Update the payment status (e.g., 'Full Paid' or 'Half Paid')
        $new_status = $status_type . " Paid";
        $stmt = $conn->prepare("UPDATE appointments SET payment_status = ? WHERE id = ?");
        $stmt->bind_param("si", $new_status, $appointment_id);
        $stmt->execute();

        // Also update the transaction record to 'completed' if one exists
        $conn->query("UPDATE transactions SET status = 'completed' WHERE appointment_id = $appointment_id");
    }
}

// Redirect back to the dashboard
header("Location: staff_dashboard.php?msg=StatusUpdated");
exit;