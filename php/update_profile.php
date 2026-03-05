<?php
session_start();
include "db.php";

// ✅ Check if user is logged in
if (!isset($_SESSION['user'])) {
    $_SESSION['error'] = "You must be logged in to update your profile.";
    header("Location: index.php");
    exit;
}

// ✅ Check if request method is POST
if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    $_SESSION['error'] = "Invalid request method.";
    header("Location: edit_profile.php");
    exit;
}

$user_id = $_SESSION['user']['id'];
$name = trim($_POST['name'] ?? '');
$email = trim($_POST['email'] ?? '');
$contact = trim($_POST['contact'] ?? '');

// ✅ Validate input
if (empty($name) || empty($email) || empty($contact)) {
    $_SESSION['error'] = "All fields are required.";
    header("Location: edit_profile.php");
    exit;
}

// ✅ Validate email format
if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
    $_SESSION['error'] = "Invalid email format.";
    header("Location: edit_profile.php");
    exit;
}

// ✅ Validate contact (basic check - numeric and length)
if (!preg_match('/^[0-9+\-\s()]+$/', $contact)) {
    $_SESSION['error'] = "Contact number must contain only numbers and symbols (+,-,spaces,parentheses).";
    header("Location: edit_profile.php");
    exit;
}

// ✅ Check if email already exists for other users
$stmt = $conn->prepare("SELECT id FROM users WHERE email = ? AND id != ?");
$stmt->bind_param("si", $email, $user_id);
$stmt->execute();
$result = $stmt->get_result();

if ($result->num_rows > 0) {
    $_SESSION['error'] = "Email address is already in use by another account.";
    $stmt->close();
    header("Location: edit_profile.php");
    exit;
}
$stmt->close();

// ✅ Update user profile in database
$stmt = $conn->prepare("UPDATE users SET name = ?, email = ?, contact = ? WHERE id = ?");
if (!$stmt) {
    $_SESSION['error'] = "Database error: " . $conn->error;
    header("Location: edit_profile.php");
    exit;
}

$stmt->bind_param("sssi", $name, $email, $contact, $user_id);
$success = $stmt->execute();
$stmt->close();

if ($success) {
    // ✅ Update session with new user data
    $_SESSION['user']['name'] = $name;
    $_SESSION['user']['email'] = $email;
    $_SESSION['user']['contact'] = $contact;
    $_SESSION['success'] = "Profile updated successfully!";
    
    // ✅ Redirect to appropriate dashboard based on user role
    $role = $_SESSION['user']['role'] ?? 'user';
    if ($role === 'admin') {
        header("Location: admin_dashboard.php");
    } elseif ($role === 'staff') {
        header("Location: staff_dashboard.php");
    } else {
        header("Location: dashboard.php");
    }
} else {
    $_SESSION['error'] = "Failed to update profile. Please try again.";
    header("Location: edit_profile.php");
}
exit;
?>
