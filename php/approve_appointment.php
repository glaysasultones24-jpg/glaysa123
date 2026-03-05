<?php
session_start();
include "db.php";

// Authorization: Only admin/staff can approve appointments
if (!isset($_SESSION['user']) || !in_array($_SESSION['user']['role'], ['admin', 'staff'])) {
    $_SESSION['error'] = "Unauthorized: Only admin/staff can approve appointments.";
    header("Location: index.php");
    exit;
}

$admin_id = $_SESSION['user']['id'];

// Handle GET request (old approve links) - kept for backward compatibility
if (isset($_GET['id']) && is_numeric($_GET['id'])) {
    $appointment_id = intval($_GET['id']);
    
    // Fetch appointment details for logging
    $stmt = $conn->prepare("SELECT user_id, type, appointment_date FROM appointments WHERE id = ?");
    $stmt->bind_param("i", $appointment_id);
    $stmt->execute();
    $result = $stmt->get_result();
    
    if ($result->num_rows > 0) {
        $appointment = $result->fetch_assoc();
        $user_id = $appointment['user_id'];
        
        // Update appointment status
        $update = $conn->prepare("UPDATE appointments SET approved=1 WHERE id=?");
        $update->bind_param("i", $appointment_id);
        $update->execute();
        $update->close();
        
        // Log the approval
        $action_desc = "APPROVED by admin - Type: {$appointment['type']}, Date: {$appointment['appointment_date']}";
        $log = $conn->prepare("INSERT INTO appointment_history (appointment_id, user_id, action) VALUES (?, ?, ?)");
        $log->bind_param("iis", $appointment_id, $user_id, $action_desc);
        if (!$log->execute()) {
            error_log("Failed to log appointment approval: " . $conn->error);
        }
        $log->close();
        
        $_SESSION['success'] = "Appointment approved successfully!";
    }
    $stmt->close();
    header("Location: admin_dashboard.php");
    exit;
}

// Handle POST request (approve/deny form)
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['appointment_id'], $_POST['action'])) {
    $appointment_id = intval($_POST['appointment_id']);
    $action = $_POST['action'];

    if (!in_array($action, ['approve', 'deny'])) {
        $_SESSION['error'] = "Invalid action.";
        header("Location: admin_dashboard.php");
        exit;
    }

    // Fetch appointment details for logging
    $stmt = $conn->prepare("SELECT user_id, type, appointment_date FROM appointments WHERE id = ?");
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

    if ($action === 'approve') {
        $approved_value = 1;
        $update_stmt = $conn->prepare("UPDATE appointments SET approved=? WHERE id=?");
        $update_stmt->bind_param("ii", $approved_value, $appointment_id);
        $update_stmt->execute();
        $update_stmt->close();
        
        // Log approval
        $action_desc = "APPROVED by admin - Type: {$appointment['type']}, Date: {$appointment['appointment_date']}";
        $_SESSION['success'] = "Appointment approved successfully!";
    } elseif ($action === 'deny') {
        $approved_value = 0;
        $update_stmt = $conn->prepare("UPDATE appointments SET approved=? WHERE id=?");
        $update_stmt->bind_param("ii", $approved_value, $appointment_id);
        $update_stmt->execute();
        $update_stmt->close();
        
        // Log denial
        $action_desc = "DENIED by admin - Type: {$appointment['type']}, Date: {$appointment['appointment_date']}";
        $_SESSION['success'] = "Appointment denied successfully!";
    }

    // Log the action
    $log = $conn->prepare("INSERT INTO appointment_history (appointment_id, user_id, action) VALUES (?, ?, ?)");
    $log->bind_param("iis", $appointment_id, $user_id, $action_desc);
    if (!$log->execute()) {
        error_log("Failed to log appointment action: " . $conn->error);
    }
    $log->close();

    header("Location: admin_dashboard.php");
    exit;
}
?>
