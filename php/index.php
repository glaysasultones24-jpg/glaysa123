<?php
session_start();

// Database connection
$conn = new mysqli('localhost', 'root', '', 'appointment_system');
if ($conn->connect_error) die('Connection failed: ' . $conn->connect_error);

$error = '';
$success = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $action = $_POST['action'] ?? 'login';

    // --- LOGIN LOGIC ---
if ($action === 'login') {
    if (isset($_SESSION['lockout_time']) && time() < $_SESSION['lockout_time']) {
        $seconds_left = $_SESSION['lockout_time'] - time();
        $error = "Too many failed attempts. Please wait " . $seconds_left . " seconds or reset your password.";
        // Trigger the overlay with the remaining time if they refresh
       echo "<script>document.addEventListener('DOMContentLoaded', function() { startCountdown(" . $_SESSION['lockout_time'] . "); });</script>";
    } else {
        $email = strtolower(trim($_POST['email']));
        $password = $_POST['password'];

        $stmt = $conn->prepare("SELECT * FROM users WHERE email=? LIMIT 1");
        $stmt->bind_param("s", $email);
        $stmt->execute();
        $res = $stmt->get_result();

        $login_success = false;
        if ($res && $res->num_rows === 1) {
            $user = $res->fetch_assoc();
            if (password_verify($password, $user['password'])) {
                $login_success = true;
                unset($_SESSION['login_attempts'], $_SESSION['lockout_time']);
                $_SESSION['user'] = $user;
                $role = $_SESSION['user']['role'];
                if ($role === 'admin') header('Location: admin_dashboard.php');
                elseif ($role === 'staff') header('Location: staff_dashboard.php');
                else header('Location: dashboard.php');
                exit;
            }
        }

        if (!$login_success) {
            $_SESSION['login_attempts'] = ($_SESSION['login_attempts'] ?? 0) + 1;
            
            if ($_SESSION['login_attempts'] >= 3) {
                $until = time() + 60;
                $_SESSION['lockout_time'] = $until;
                // Launch the countdown immediately
                echo "<script>document.addEventListener('DOMContentLoaded', function() { startCountdown($until); });</script>";
            } else {
                $remaining = 3 - $_SESSION['login_attempts'];
                $error = "Invalid email or password! ($remaining attempts left)";
            }
        }
    }
}

    // --- REGISTER LOGIC (From register.php) ---
    elseif ($action === 'register') {
        $name = htmlspecialchars(trim($_POST['name']));
        $birthday = $_POST['birthday'];
        $email = filter_var(trim($_POST['email']), FILTER_SANITIZE_EMAIL);
        $contact = htmlspecialchars(trim($_POST['contact']));
        $password = trim($_POST['password']);
        $confirm_password = trim($_POST['confirm_password'] ?? '');

        if (!preg_match("/^[A-Z][a-z'-]+( [A-Z][a-z'-]+)+$/", $name)) {
            $error = "Full name must have capitalized first and last name (e.g. Juan Dela Cruz)!";
        } elseif ($password !== $confirm_password) {
            $error = "Password and confirmation do not match.";
        } else {
            $check = $conn->prepare("SELECT id FROM users WHERE email = ?");
            $check->bind_param("s", $email);
            $check->execute();
            if ($check->get_result()->num_rows > 0) {
                $error = "This email is already registered.";
            } else {
                $hashedPassword = password_hash($password, PASSWORD_DEFAULT);
                $role = "User";
                $stmt = $conn->prepare("INSERT INTO users (name, birthday, email, contact, password, role) VALUES (?, ?, ?, ?, ?, ?)");
                $stmt->bind_param("ssssss", $name, $birthday, $email, $contact, $hashedPassword, $role);
                if ($stmt->execute()) { $success = "Registered successfully! You can now login."; }
                else { $error = "Registration failed."; }
            }
        }
    }

    // --- FORGOT PASSWORD LOGIC (From forgot_password.php) ---
    elseif ($action === 'forgot_password') {
        $email = filter_var(trim($_POST['email']), FILTER_SANITIZE_EMAIL);
        $name = htmlspecialchars(trim($_POST['name']));
        $contact = htmlspecialchars(trim($_POST['contact']));
        $newPassword = $_POST['new_password'];

        $stmt = $conn->prepare("SELECT * FROM users WHERE email=? AND name=? AND contact=?");
        $stmt->bind_param("sss", $email, $name, $contact);
        $stmt->execute();
        if ($stmt->get_result()->num_rows > 0) {
            $hashedPassword = password_hash($newPassword, PASSWORD_DEFAULT);
            $updateStmt = $conn->prepare("UPDATE users SET password=? WHERE email=?");
            $updateStmt->bind_param("ss", $hashedPassword, $email);
            $updateStmt->execute();
            $success = "Password updated successfully!";
        } else {
            $error = "No user found with matching details.";
        }
    }
}
?>

<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<title>Login | Church Appointment System</title>
<link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/css/bootstrap.min.css" rel="stylesheet">
<link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.4.0/css/all.min.css">
<style>
    /* --- REGISTRATION & FORGOT PASSWORD OVERLAY STYLES --- */

/* The semi-transparent background for both modals */
.overlay {
    position: fixed;
    inset: 0;
    background: rgba(0, 0, 0, 0.85); /* Slightly darker than standard to focus on the form */
    backdrop-filter: blur(10px); /* Creates the modern blurred effect */
    display: none; /* Controlled by JavaScript openM() */
    justify-content: center;
    align-items: center;
    z-index: 10000; /* Ensures it sits above everything including the footer */
    padding: 20px;
}

/* The actual box containing the forms */
.modal-content-custom {
    background: rgba(30, 30, 30, 0.95);
    border: 1px solid rgba(255, 255, 255, 0.1);
    padding: 2.5rem;
    border-radius: 20px;
    width: 100%;
    max-width: 480px; /* Slightly wider to accommodate longer labels */
    position: relative;
    max-height: 90vh; /* Prevents box from being taller than the screen */
    overflow-y: auto; /* Adds scrollbar if content is too long */
    box-shadow: 0 20px 50px rgba(0, 0, 0, 0.8);
    animation: modalPop 0.3s ease-out; /* Smooth entry animation */
}

/* Modal Title */
.modal-content-custom h2 {
    text-align: center;
    color: #fff;
    font-weight: 700;
    margin-bottom: 1.5rem;
    font-size: 1.8rem;
}

/* Form layout inside modal */
.modal-content-custom form {
    display: flex;
    flex-direction: column;
    gap: 0.8rem;
}

/* Styling labels to match your index style */
.modal-content-custom label {
    font-size: 0.9rem;
    font-weight: 600;
    color: #f80; /* Light blue theme color */
    margin-bottom: -5px;
}

/* Modal Input Fields */
.modal-content-custom input {
    width: 100%;
    padding: 0.9rem 1rem;
    border-radius: 12px;
    border: 1px solid rgba(255, 255, 255, 0.1);
    background: rgba(216, 206, 206, 0.08);
    color: #fff;
    font-size: 1rem;
    transition: all 0.2s ease;
}

.modal-content-custom input:focus {
    background: rgba(218, 204, 204, 0.94);
    border-color: #1a8cff;
    outline: none;
    box-shadow: 0 0 8px rgba(26, 140, 255, 0.4);
}

/* The "X" Close Button */
.close-overlay {
    position: absolute;
    top: 20px;
    right: 20px;
    cursor: pointer;
    font-size: 1.4rem;
    color: #888;
    transition: color 0.2s ease;
}

.close-overlay:hover {
    color: #ff4d4d;
}

/* Specific Modal Button Styling */
.modal-content-custom  {
    margin-top: 1rem;
    padding: 1rem;
    font-size: 1.1rem;
    letter-spacing: 0.5px;
}

/* Entry Animation */
@keyframes modalPop {
    from {
        opacity: 0;
        transform: scale(0.9) translateY(20px);
    }
    to {
        opacity: 1;
        transform: scale(1) translateY(0);
    }
}

/* Scrollbar styling for the modal content */
.modal-content-custom::-webkit-scrollbar {
    width: 6px;
}
.modal-content-custom::-webkit-scrollbar-track {
    background: rgba(255, 255, 255, 0.05);
}
.modal-content-custom::-webkit-scrollbar-thumb {
    background: rgb(54, 52, 52);
    border-radius: 10px;
}

/* Custom adjustment for Date input (Birthday) */
input[type="date"]::-webkit-calendar-picker-indicator {
    filter: invert(1); /* Makes the calendar icon white */
    cursor: pointer;
}
/* RESET */
* {
    margin: 0;
    padding: 0;
    box-sizing: border-box;
    font-family: 'Segoe UI', sans-serif;
}

/* BODY */
body {
    min-height: 100vh;
    background: url("/church_appointment/image/church.jpg") center/cover fixed;
    color: #fff;
    display: flex;
    flex-direction: column;
    font-size: 18px;
}
body::before {
    content: "";
    position: fixed;
    inset: 0;
    background: rgba(0, 0, 0, .35);
    z-index: 0;
}

/* HEADER */
.header {
    text-align: center;
    padding: 1rem 1rem;
    font-size: 2.2rem;
    font-weight: 700;
    letter-spacing: 1px;
    text-shadow: 1px 1px 6px rgba(0, 0, 0, 0.7);
    z-index: 1;
    background: rgba(19, 14, 14, 0.85);
    color: #FFB800 !important;
    margin-bottom: 5px;
    border-bottom: 2px solid #FFB800;
}

/* ERROR */
.error {
    max-width: 480px;
    margin: 1rem auto;
    padding: 1rem;
    background: rgba(231, 76, 60, .85);
    border-radius: 10px;
    text-align: center;
    font-weight: bold;
    box-shadow: 0 4px 12px rgba(0, 0, 0, .4);
    z-index: 1;
}

/* MAIN CONTAINER */
.main-container {
    display: flex;
    justify-content: flex-end; /* push content to the right side */
    align-items: flex-start;
    gap: 2rem;
    padding: 2rem;
    min-height: 70vh; /* keep gallery below the fold */
    z-index: 1;
}

/* LEFT COLUMN (Books + Gallery) - now sized to act as the info-book column */
.left-column {
    display: flex;
    flex-direction: column;
    gap: 2rem;
    flex: 0 0 340px; /* fixed narrower column */
    max-width: 340px;
    order: 1;
    align-self: flex-start;
}

/* MINI BOOK */
.info-text {
    width: 100%;
    background: rgba(0, 0, 0, .65);
    padding: 2rem;
    border-radius: 14px;
    box-shadow: 0 8px 25px rgba(0, 0, 0, .5);
    line-height: 1.7;
    position: relative;
    margin-left: -80px;
}

/* BOOK PAGES */
.info-text {
    width: 420px; /* slightly smaller than the form */
    background: rgba(0, 0, 0, .65);
    padding: 1.6rem;
    border-radius: 14px;
    box-shadow: 0 8px 25px rgba(0, 0, 0, 0.5);
    line-height: 1.6;
    position: relative;
    overflow: hidden; /* contain sliding pages */
    min-height: 320px; /* taller than before, similar to form but a bit smaller */
}

.book-page {
    position: absolute;
    inset: 0 0 0 0;
    padding: 0 0 2rem 0;
    opacity: 0;
    transform: translateX(10px);
    transition: transform 0.6s ease, opacity 0.6s ease;
}
.book-page.active {
    opacity: 1;
    transform: translateX(0);
    position: relative;
}

/* BOOK CONTROLS */
.book-controls {
    display: flex;
    justify-content: space-between;
    align-items: center;
    margin-top: 1rem;
    transition: transform .18s ease, opacity .18s ease;
}
.book-controls button {
    background: rgba(255, 255, 255, .15);
    border: none;
    color: #fff;
    padding: 6px 14px;
    border-radius: 8px;
    cursor: pointer;
}
.book-controls button:hover {
    background: rgba(255, 255, 255, .25);
}
#pageIndicator {
    font-size: .8rem;
    opacity: .9;
}

/* hide controls until hover, then "pop" them */
.info-text .book-controls {
    opacity: 0;
    transform: scale(0.92);
    pointer-events: none;
}
.info-text:hover .book-controls {
    opacity: 1;
    transform: scale(1);
    pointer-events: auto;
}

/* MINI BOOK ANIMATION */
@keyframes fadeSlide {
    from {opacity: 0; transform: translateX(10px);}
    to {opacity: 1; transform: translateX(0);}
}

/* IMAGE GALLERY BELOW BOOKS */
.image-gallery {
    display: grid;
    grid-template-columns: repeat(2, 1fr); /* 2 images per row */
    gap: 4rem;
    margin-top: 4rem;
}
.image-gallery img {
    width: 100%;
    border-radius: 12px;
    box-shadow: 0 6px 18px rgba(0, 0, 0, 0.5);
    transition: transform 0.3s ease, box-shadow 0.3s ease;
}
.image-gallery img:hover {
    transform: scale(1.05);
    box-shadow: 0 10px 25px rgba(0, 0, 0, 0.6);
}

/* FORM FIELDS */
.form-logo {
    text-align: center;
    margin-bottom: 1rem;
}

.form-logo i {
    font-size: 3.5rem; /* Large, elegant icon */
    color: #FFB800;    /* Matches your theme blue */
    text-shadow: 0 0 15px rgba(111, 193, 255, 0.4); /* Subtle glow */
}

.form-logo img {
    max-width: 120px; /* Adjust if using a physical image */
    height: auto;
    filter: drop-shadow(0 4px 8px rgba(0,0,0,0.5));
}

.form-container label {
    font-weight: 600;
    color: #e0e7ff;
    font-size: 1rem;
}
.form-container input {
    width: 100%;
    padding: 1rem 1.2rem; /* bigger input fields */
    border: none;
    border-radius: 14px; /* smoother radius */
    outline: none;
    font-size: 1.05rem;
    background: rgba(255, 255, 255, 0.2);
    color: #fff;
}
.form-container input:focus {
    background: rgba(255, 255, 255, 0.3);
}

/* PASSWORD CONTAINER */
.password-container {
    position: relative;
}
.password-container input {
    padding-right: 3rem; /* room for the toggle icon */
}
.password-container #togglePassword {
    position: absolute;
    right: 14px;
    top: 50%;
    transform: translateY(-50%);
    font-size: 1.1rem;
    color: #e6eefc;
    cursor: pointer;
    user-select: none;
    z-index: 2;
}

/* BUTTON */
button[type="submit"] {
    padding: 1rem 1.2rem; /* bigger button */
    background: #FFB800;
    color: #222831;
    font-size: 1.05rem;
    font-weight: 900;
    border: none;
    border-radius: 16px; /* bigger radius */
    cursor: pointer;
    transition: all 0.3s ease;
    text-transform: uppercase;
    box-shadow: 0 4px 15px rgba(255, 184, 0, 0.3);
}
button[type="submit"]:hover {
    background: #E6A200;
    box-shadow: 0 10px 20px rgba(0,0,0,0.4);
}

/* LINKS */
.form-container a {
    display: block;
    text-decoration: none;
    color: #a0d8ff;
    margin-top: .5rem;
    font-size: 0.95rem;
}
.form-container a:hover {
    color: #FFB800;
}

/* RESPONSIVE ADJUSTMENT */
@media(max-width: 1200px) {
    .main-container {
        flex-direction: column;
        align-items: center;
    }
    .left-column {
        flex: 1 1 auto;
        max-width: none;
        width: 100%;
        order: 0;
    }
    .form-container {
        max-width: 100%;
        width: 90%;
        order: 1;
    }
    .info-text {
        width: 100%;
        min-height: 260px;
        margin-left: 0 !important;
    }
}

@media(max-width: 768px) {
    .header {
        font-size: 1.5rem;
        padding: 1.5rem;
    }
    .main-container {
        padding: 1rem;
        gap: 1rem;
    }
    .form-container {
        width: 100%;
        padding: 1.5rem;
    }
    .image-gallery {
        grid-template-columns: 1fr;
        gap: 1.5rem;
    }
    .info-text {
        width: 100%;
        margin-left: 0 !important;
    }
    footer {
        padding: 1.5rem 0.5rem;
    }
}

/* FOOTER */
footer {
    width: 100%;
    margin-top: 50px; /* Space between content and footer */
    background: rgba(0, 0, 0, 0.85) !important; /* Match Dashboard background */
    border-top: 1px solid rgba(255, 184, 0, 0.2);
    backdrop-filter: blur(10px);
    color: #f1f1f1;
    padding: 1.5rem 2rem 1rem 2rem; /* Reduced top padding from 3rem to 1.5rem */
    display: flex;
    flex-direction: column;
    align-items: center;
    z-index: 10;
}
/* Layout for the main footer content */
.footer-content {
    display: flex;
    justify-content: space-between;
    width: 100%;
    max-width: 1100px;
    margin-bottom: 1rem; /* Reduced from 2rem */
    gap: 1.5rem;
    flex-wrap: wrap;
}
/* Individual footer columns */
.footer-section {
    flex: 1;
    min-width: 250px;
}

.footer-section h4 {
    color: #a0d8ff; /* Theme accent color */
    font-size: 1.1rem;
    margin-bottom: 1.2rem;
    text-transform: uppercase;
    letter-spacing: 1px;
}

.footer-section p {
    font-size: 0.9rem;
    color: #ccc;
    margin-bottom: 0.8rem;
    display: flex;
    align-items: center;
    gap: 10px;
}

.footer-section i {
    color: #6fc1ff; /* Icon color accent */
    width: 20px;
    text-align: center;
}

/* Redesigned Developer Section */
.developer-credits {
    width: 100%;
    max-width: 1100px;
    padding-top: 1.5rem;
    border-top: 1px solid rgba(255, 255, 255, 0.05);
    display: flex;
    flex-direction: column;
    align-items: center;
}

.footer-title {
    color: #FFB800; /* Gold Title */
    font-size: 10px;
    margin-bottom: 4px;
    text-transform: uppercase;
    letter-spacing: 1px;
}
/* Container for the sliding names */
.developer-carousel {
    background: rgba(255, 255, 255, 0.01);
    border: 1px solid rgba(255, 184, 0, 0.1);
    height: 30px; /* Reduced from 40px */
    width: 250px; /* Narrowed width */
    margin: 5px auto; 
    overflow: hidden;
    border-radius: 15px;
    position: relative;
}

/* The track that move the names */
.carousel-container {
    display: flex;
    transition: transform 0.8s cubic-bezier(0.4, 0, 0.2, 1); /* Smoother movement */
}

/* Individual slide styling */
.carousel-slide {
    min-width: 100%;
    height: 30px; /* Match the new carousel height */
    line-height: 30px; /* Vertically centers the text */
    text-align: center;
    font-size: 0.85rem; /* Slightly smaller text */
    color: #dfd0b8;
}
/* RESPONSIVE */
@media(max-width:900px) {
    footer {
        padding: 2rem 1rem;
    }
    .developer-credits {
        padding: 0.8rem 0;
    }
    .developer-carousel {
        height: 24px;
    }
}
/* TUTORIAL BUTTON */
.btn-tutorial {
    position: fixed;       /* Keeps it in place when scrolling */
    top: 20px;             /* Distance from top */
    left: 20px;            /* Distance from left */
    z-index: 9999;         /* High number so it stays above images/text */
    padding: 10px 18px;
    background: #FFB800;   /* Dashboard Gold */
    color: #222831;        /* Dashboard Dark Charcoal text */
    border: none;
    border-radius: 10px;
    font-weight: bold;
    font-size: 1.1rem;
    box-shadow: 0 4px 15px rgba(0, 0, 0, 0.3);
    transition: transform 0.2s, background 0.3s;
    cursor: pointer;
}

.btn-tutorial:hover {
    transform: scale(1.05);
    background: #E6A200;   /* Slightly darker gold on hover */
}
/* TUTORIAL OVERLAY */
#tutorialOverlay {
    position: fixed;
    inset: 0;
    background: rgba(0, 0, 0, 0.8);
    backdrop-filter: blur(8px);
    display: flex; /* Changed via JS to flex */
    justify-content: center;
    align-items: center;
    z-index: 9999;
    padding: 20px;
    display: none; 
}

/* Make the overall container wider to allow bigger images */
.tutorial-content {
    background: rgba(30, 30, 30, 0.95); /* Slightly more solid for better focus */
    border: 1px solid rgba(255, 255, 255, 0.1);
    border-radius: 20px;
    width: 95%;
    max-width: 1100px; /* Increased width */
    padding: 40px;
    position: relative;
    color: white;
    max-height: 85vh;
    overflow-y: auto;
}

/* Change to a larger grid or single column on smaller screens */
.tutorial-grid {
    display: grid;
    grid-template-columns: 1fr 1fr; /* Two large columns */
    gap: 30px;
    margin-top: 20px;
}

/* Stack steps vertically with large images */
.step-card {
    background: rgba(255, 255, 255, 0.03);
    padding: 20px;
    border-radius: 15px;
    display: flex;
    flex-direction: column; /* Image on top of text for maximum width */
    align-items: center;
    text-align: center;
    gap: 15px;
    border: 1px solid rgba(255, 255, 255, 0.05);
}

/* Make the images significantly larger */
.step-card img {
    width: 100%; /* Spans the full width of the card */
    max-width: 400px; /* Limits size so it doesn't get blurry */
    height: auto;
    object-fit: contain;
    border-radius: 10px;
    box-shadow: 0 5px 15px rgba(0,0,0,0.5);
    border: 1px solid rgba(255,255,255,0.1);
}

.step-card h5 {
    color: #a0d8ff;
    font-size: 1.2rem;
    margin-top: 10px;
}

/* Mobile Responsive: Stack everything in 1 column */
@media (max-width: 768px) {
    .tutorial-grid {
        grid-template-columns: 1fr;
    }
    .tutorial-content {
        padding: 20px;
    }
}
/* STICKY CANCEL BUTTON */
/* REFINED CLOSE ICON */
.btn-cancel {
    position: absolute;
    top: 15px;    /* Moved inside the box slightly for a cleaner look */
    right: 15px;
    background: rgba(124, 114, 114, 0.9); /* Subtle transparency */
    color: white;
    border: none; /* Removed the heavy white border */
    width: 32px;  /* Smaller, more elegant size */
    height: 32px;
    border-radius: 50%;
    display: flex;
    align-items: center;
    justify-content: center;
    font-size: 1rem; /* Scaled down the X icon */
    cursor: pointer;
    box-shadow: 0 2px 8px rgba(0,0,0,0.3);
    transition: all 0.2s ease;
    z-index: 10000;
}

.btn-cancel:hover {
    background: #ff1a1a;
    transform: rotate(90deg); /* Playful little rotation on hover */
    box-shadow: 0 4px 12px rgba(0,0,0,0.4);
}
/* Fixes the "Double Icon" and alignment issues */
input::-ms-reveal,
input::-ms-clear {
    display: none; /* Removes the browser's default eye */
}

.input-group-custom {
    position: relative; /* Acts as an anchor for the absolute icon */
    width: 100%;
}

.input-group-custom i {
    position: absolute;
    right: 15px;
    top: 50%;
    transform: translateY(-50%); /* Centers eye vertically */
    cursor: pointer;
    color: #15171a;
    z-index: 10;
}

.input-group-custom input {
    padding-right: 45px !important; /* Prevents text overlapping the eye */
}
/* FORM CONTAINER - Removing fixed heights and adding gap to prevent intersection */
.form-container {
    max-width: 400px;
    width: 100%;
    background: rgba(14, 13, 13, 0.9); 
    padding: 2.5rem 2rem; 
    border-radius: 20px;
    box-shadow: 0 12px 30px rgba(218, 103, 8, 0.7);
    border: 1px solid rgba(255, 255, 255, 0.15);
    display: flex;
    flex-direction: column;
    gap: 1rem; /* This creates automatic spacing between all children */
    order: 2;
}

/* LOGO AREA - Gold Church Icon */
.logo-area {
    text-align: center;
    margin-bottom: 0.2rem;
}

.logo-area i {
    font-size: 2.8rem; /* Compact size */
    background: linear-gradient(135deg, #ffd700, #daa520); /* Gold Gradient */
    -webkit-background-clip: text;
    -webkit-text-fill-color: transparent;
    filter: drop-shadow(0 0 10px rgba(218, 165, 32, 0.4));
}

/* COMPACT GOLD PRIMARY BUTTON */
.btn-primary-custom, 
button[type="submit"] {
    width: 100%;
    padding: 0.75rem 1rem; /* Smaller padding */
    margin-top: 0.5rem;
    background: linear-gradient(135deg, #ffd700, #daa520);
    color: #1a1a1a; /* Dark text for better contrast on gold */
    font-size: 0.95rem;
    font-weight: 700;
    text-transform: uppercase;
    letter-spacing: 0.5px;
    border: none;
    border-radius: 12px;
    cursor: pointer;
    transition: all 0.3s ease;
    box-shadow: 0 3px 10px rgba(218, 165, 32, 0.2);
}

.btn-primary-custom:hover, 
button[type="submit"]:hover {
    background: linear-gradient(135deg, #daa520, #ffd700);
    transform: translateY(-2px);
    box-shadow: 0 5px 15px rgba(218, 165, 32, 0.3);
}

/* Ensure the Header doesn't push elements out */
.form-container h3 {
    text-align: center;
    margin: 0;
    font-size: 1.4rem;
    color: #fff;
}
/* ACTIVE STATE (CLICK) */
.btn-primary-custom:active, 
button[type="submit"]:active {
    transform: translateY(0);
}
</style>
</head>
<body>

<div class="header">Church Appointment System</div>

<?php if(!empty($error)): ?>
<div class="error"><?= htmlspecialchars($error) ?></div>
<?php endif; ?>

<div class="main-container">

    <!-- LEFT COLUMN: BOOK + IMAGE GALLERY -->
    <div class="left-column">

        <!-- MINI BOOK -->
        <div class="info-text book">
            <div class="book-page active">
                <h3>Welcome to St. Therese Church</h3>
                <p>
                    St. Therese Church in Lahug, Cebu City is dedicated to St. Thérèse of the Child Jesus, 
                    affectionately known as “The Little Flower.” The church has been a spiritual haven for 
                    thousands of parishioners, offering a peaceful atmosphere for prayer, reflection, and 
                    community gatherings. Our mission is to nurture faith, provide guidance, and foster 
                    charitable activities that benefit the local community.
                </p>
            </div>
            <div class="book-page">
                <h3>History</h3>
                <p>
                    Established decades ago, St. Therese Church was founded to serve the growing Catholic 
                    population in Lahug. Over the years, it has hosted countless sacraments, celebrations, 
                    and community events. The church architecture combines traditional design with modern 
                    comforts, symbolizing our respect for heritage while embracing contemporary worship needs.
                </p>
            </div>
            <div class="book-page">
                <h3>Services</h3>
                <p>
                    The church provides regular Holy Masses, Baptism, Weddings, Funerals, and Pre-Cana 
                    seminars. We also conduct catechism classes, youth group activities, and spiritual retreats 
                    to strengthen the faith of our parishioners. Each service is guided by compassion, 
                    community, and a commitment to spiritual growth.
                </p>
            </div>
            <div class="book-page">
                <h3>Community Mission</h3>
                <p>
                    Beyond religious activities, St. Therese Church actively participates in community outreach, 
                    charity drives, and educational programs. Our parishioners are encouraged to volunteer, 
                    share their talents, and support local families in need. We believe that faith is best lived 
                    through love and service to others.
                </p>
            </div>
            <div class="book-page">
                <h3>Location Map</h3>
                <iframe src="https://www.google.com/maps?q=St.+Therese+Church+Lahug+Cebu&output=embed" 
                    width="100%" height="220" style="border:none;border-radius:12px;"></iframe>
            </div>

            <div class="book-controls">
                <button type="button" onclick="prevPage()">◀ Prev</button>
                <span id="pageIndicator">1 / 5</span>
                <button type="button" onclick="nextPage()">Next ▶</button>
            </div>
        </div>

    </div>

    <!-- LOGIN FORM -->

    <div class="form-container">
    <form method="POST">
        <input type="hidden" name="action" value="login">
        
        <div class="form-logo">
            <i class="fas fa-church"></i> 
            </div>

        <h3>Login</h3>
        <label>Email</label>
            <input type="email" name="email" required>
            <label>Password</label>
<div class="input-group-custom">
    <input type="password" name="password" id="login_pw" required>
    <i class="fas fa-eye" onclick="togglePW('login_pw')"></i>
</div>
            <button type="submit" class="btn-primary-custom">Login</button>
            <div class="text-center mt-3">
                <a href="javascript:void(0)" onclick="openM('registerModal')" class="text-info text-decoration-none d-block">Create an account</a>
                <a href="javascript:void(0)" onclick="openM('forgotModal')" class="text-info text-decoration-none">Forgot password?</a>
            </div>
        </form>
    </div>
</div>

<div id="lockoutOverlay" class="overlay" style="display: none;">
    <div class="modal-content-custom text-center">
        <button class="btn-cancel" onclick="closeM('lockoutOverlay')">
            <i class="fa-solid fa-xmark"></i>
        </button>

        <i class="fas fa-user-lock mb-3" style="font-size: 4rem; color: #ff4d4d;"></i>
        <h2 style="color: #ff4d4d;">Access Restricted</h2>
        <p>You have entered the wrong credentials 3 times.</p>
        <p>Please wait <strong id="timerDisplay">60</strong> seconds.</p>
        
        <button type="button" class="btn-primary-custom" onclick="openM('forgotModal'); closeM('lockoutOverlay')">
            FORGOT PASSWORD?
        </button>
    </div>
</div>

<div id="registerModal" class="overlay">
    <div class="modal-content-custom">
        <i class="fas fa-times close-overlay" onclick="closeM('registerModal')"></i>
        <h2 class="mb-3">Register</h2>
        <form method="POST" onsubmit="return validateReg()">
            <input type="hidden" name="action" value="register">
            <label>Full Name</label>
            <input type="text" name="name" placeholder="Juan Dela Cruz" required>
            <label>Birthday</label>
            <input type="date" name="birthday" required>
            <label>Email</label>
            <input type="email" name="email" required>
            <label>Contact Number</label>
            <input type="tel" name="contact" placeholder="09123456789" required>
            <label>Password</label>
<div class="input-group-custom">
    <input type="password" id="reg_pw" name="password" required>
    <i class="fas fa-eye" onclick="togglePW('reg_pw')"></i>
</div>

<label>Confirm Password</label>
<div class="input-group-custom">
    <input type="password" id="reg_cpw" name="confirm_password" required>
    <i class="fas fa-eye" onclick="togglePW('reg_cpw')"></i>
</div>
            <button type="submit" class="btn-primary-custom">Create Account</button>
        </form>
    </div>
</div>

<div id="forgotModal" class="overlay">
    <div class="modal-content-custom">
        <i class="fas fa-times close-overlay" onclick="closeM('forgotModal')"></i>
        <h2 class="mb-3">Reset Password</h2>
        <form method="POST" onsubmit="return validateForgot()">
            <input type="hidden" name="action" value="forgot_password">
            <label>Full Name</label>
            <input type="text" name="name" required>
            <label>Email</label>
            <input type="email" name="email" required>
            <label>Contact Number</label>
            <input type="tel" name="contact" required>
            <label>New Password</label>
<div class="input-group-custom">
    <input type="password" name="new_password" id="forgot_pw" required>
    <i class="fas fa-eye" onclick="togglePW('forgot_pw')"></i>
</div>

<label>Confirm New Password</label>
<div class="input-group-custom">
    <input type="password" name="confirm_password" id="forgot_cpw" required>
    <i class="fas fa-eye" onclick="togglePW('forgot_cpw')"></i>
</div>
            
            <button type="submit" class="btn-primary-custom">Update Password</button>
        </form>
    </div>
</div>

<!-- IMAGE GALLERY (moved below main content so user scrolls to it) -->
<div style="padding:2rem; max-width:1100px; margin: 0 auto;">
    <div class="image-gallery" style="margin-top:1.5rem;">
        <img src="/church_appointment/image/night.jpeg" alt="Night View">
        <img src="/church_appointment/image/pader.jpg" alt="Pader">
        <img src="/church_appointment/image/Father.jpg" alt="Father">
        <img src="/church_appointment/image/fafa.jpg" alt="Fafa">
        <img src="/church_appointment/image/mister.jpg" alt="Mister">
        <img src="/church_appointment/image/new.jpg" alt="New">
        <img src="/church_appointment/image/blessing.jpg" alt="Blessing">
        <img src="/church_appointment/image/fathers.jpg" alt="fathers">
    </div>
</div>
<button class="btn-tutorial" onclick="openTutorial()">Tutorial</button>

<div id="tutorialOverlay">
    <div class="tutorial-content">
        <button class="btn-cancel" onclick="closeTutorial()">
    <i class="fa-solid fa-xmark"></i>
</button>
        <h2 class="text-center mb-4">Church Appointment System Tutorial</h2>
        
        <div class="tutorial-grid">
            <div class="step-card">
                <img src="/church_appointment/image/First step.png" alt="Step 1">
                <div>
                    <h5>Step 1: Create an Account</h5>
                    <p class="small opacity-75">Click 'Create an account' to register your details.</p>
                </div>
            </div>
            <div class="step-card">
                <img src="/church_appointment/image/5th step.png" alt="Step 2">
                <div>
                    <h5>Step 2: Browse Services</h5>
                    <p class="small opacity-75">Look through the available church services and schedules.</p>
                </div>
            </div>
            <div class="step-card">
                <img src="/church_appointment/image/6th tep.png" alt="Step 3">
                <div>
                    <h5>Step 3: Book Appointment</h5>
                    <p class="small opacity-75">Select a date and submit your appointment request.</p>
                </div>
            </div>
            <div class="step-card">
                <img src="/church_appointment/image/approval.png" alt="Step 4">
                <div>
                    <h5>Step 4: Wait for Approval</h5>
                    <p class="small opacity-75">Our staff will review and confirm your schedule.</p>
                </div>
            </div>
        </div>
    </div>
</div>

<footer>
    <div class="footer-content">
        <div class="footer-section">
            <h4>About St. Therese</h4>
            <p style="line-height: 1.6;">Dedicated to providing a spiritual haven for prayer and community reflection in the heart of Cebu City.</p>
        </div>

        <div class="footer-section">
            <h4>Contact Us</h4>
            <p><i class="fas fa-location-dot"></i> Edison cor. Pasteur Sts., Lahug, Cebu City</p>
            <p><i class="fas fa-phone"></i> (032) 233-4964 | 0915 120 1783</p>
            <p><i class="fas fa-envelope"></i> teresitasanta689@yahoo.com</p>
        </div>

        <div class="footer-section">
            <h4>Quick Links</h4>
            <p><a href="javascript:void(0)" onclick="openM('registerModal')">Create Account</a></p>
            <p><a href="javascript:void(0)" onclick="openTutorial()">System Tutorial</a></p>
        </div>
    </div>

    <div class="developer-credits">
        <div class="footer-title">Developed by Team</div>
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
        <p style="font-size: 0.7rem; margin-top: 15px; color: #444;">&copy; 2024 Church Appointment System. All Rights Reserved.</p>
    </div>
</footer>

<script>
    
    function closeM(id) { 
    document.getElementById(id).style.display = 'none'; 
    // If the lockout overlay is closed, stop the timer interval
    if(id === 'lockoutOverlay') {
        clearInterval(lockoutTimer);
    }
}

function startCountdown(endTimeTimestamp) {
    const overlay = document.getElementById('lockoutOverlay');
    const display = document.getElementById('timerDisplay');
    
    overlay.style.display = 'flex'; 

    // Store the interval in the global variable
    lockoutTimer = setInterval(function() {
        const now = Math.floor(Date.now() / 1000);
        const distance = endTimeTimestamp - now;

        if (distance <= 0) {
            clearInterval(lockoutTimer);
            display.innerHTML = "0";
            overlay.style.display = 'none'; 
            window.location.href = "index.php"; // Refresh to clear lockout session
        } else {
            display.innerHTML = distance;
        }
    }, 1000);
}
     // MODAL LOGIC
    function openM(id) { document.getElementById(id).style.display = 'flex'; }
    function closeM(id) { document.getElementById(id).style.display = 'none'; }

    // PASSWORD TOGGLE
   function togglePW(id) {
    const input = document.getElementById(id);
    const icon = input.nextElementSibling; // This grabs the <i> icon right after the input

    if (input.type === "password") {
        input.type = "text";
        icon.classList.replace("fa-eye", "fa-eye-slash");
    } else {
        input.type = "password";
        icon.classList.replace("fa-eye-slash", "fa-eye");
    }
}

    // REGISTRATION VALIDATION (Original register.php Logic)
    function validateReg() {
        const name = document.getElementsByName('name')[0].value;
        const pw = document.getElementById('reg_pw').value;
        const cpw = document.getElementById('reg_cpw').value;
        
        const nameRegex = /^[A-Z][a-z'-]+( [A-Z][a-z'-]+)+$/;
        if (!nameRegex.test(name)) {
            alert("Full name must have capitalized first and last name (e.g. Juan Dela Cruz)!");
            return false;
        }
        if (pw !== cpw) {
            alert("Passwords do not match!");
            return false;
        }
        const pwRegex = /^(?=.*[a-z])(?=.*[A-Z])(?=.*\d)(?=.*[\W_]).{8,}$/;
        if (!pwRegex.test(pw)) {
            alert("Password must be at least 8 characters with uppercase, lowercase, number, and special character.");
            return false;
        }
        return true;
    }

    // FORGOT PW VALIDATION (Original forgot_password.php Logic)
    function validateForgot() {
        const contact = document.querySelector('#forgotModal [name="contact"]').value;
        const phoneRegex = /^(09|\+639)\d{9}$/;
        if (!phoneRegex.test(contact)) {
            alert("Invalid Philippine phone number format (09XXXXXXXXX).");
            return false;
        }
        return true;
    }

// MINI BOOK SLIDESHOW
let currentPage = 0;
const pages = document.querySelectorAll('.book-page');
const indicator = document.getElementById('pageIndicator');
const infoText = document.querySelector('.info-text');
function showPage(i){
    pages.forEach((p, idx)=>{
        p.classList.toggle('active', idx===i);
    });
    indicator.textContent = `${i+1} / ${pages.length}`;
}
function nextPage(){ currentPage = (currentPage+1) % pages.length; showPage(currentPage); }
function prevPage(){ currentPage = (currentPage-1 + pages.length) % pages.length; showPage(currentPage); }
showPage(currentPage);

// autoplay every 5s, pause on hover
let autoSlide = setInterval(nextPage, 5000);
if (infoText) {
    infoText.addEventListener('mouseenter', ()=>{
        clearInterval(autoSlide);
    });
    infoText.addEventListener('mouseleave', ()=>{
        clearInterval(autoSlide);
        autoSlide = setInterval(nextPage, 5000);
    });
}

// wire prev/next buttons to reset timer when used
const prevBtn = document.querySelector('.book-controls button[onclick="prevPage()"]');
const nextBtn = document.querySelector('.book-controls button[onclick="nextPage()"]');
if (prevBtn) prevBtn.addEventListener('click', ()=>{ prevPage(); clearInterval(autoSlide); autoSlide = setInterval(nextPage,5000); });
if (nextBtn) nextBtn.addEventListener('click', ()=>{ nextPage(); clearInterval(autoSlide); autoSlide = setInterval(nextPage,5000); });

// PASSWORD TOGGLE (swap eye icon)
const togglePassword = document.getElementById('togglePassword');
const passwordInput = document.getElementById('password');
if (togglePassword && passwordInput) {
    togglePassword.addEventListener('click', () => {
        const isPassword = passwordInput.type === 'password';
        passwordInput.type = isPassword ? 'text' : 'password';
        togglePassword.classList.toggle('fa-eye');
        togglePassword.classList.toggle('fa-eye-slash');
    });
}

// DEVELOPER CAROUSEL
let index=0;
const track=document.getElementById('carouselTrack');
const total = track ? track.children.length : 0;
if (track && total) setInterval(()=>{ index=(index+1)%total; track.style.transform=`translateX(-${index*100}%)`; },3000);

// Function to show tutorial
function openTutorial() {
    document.getElementById('tutorialOverlay').style.display = 'flex';
}

// Function to close tutorial
function closeTutorial() {
    document.getElementById('tutorialOverlay').style.display = 'none';
    // Set the flag so it doesn't show again
    localStorage.setItem('church_tutorial_seen', 'true');
}

// Automatically open tutorial on page load ONLY IF not seen before
window.onload = function() {
    const hasSeenTutorial = localStorage.getItem('church_tutorial_seen');
    
    if (!hasSeenTutorial) {
        // Small delay to ensure styles are loaded
        setTimeout(openTutorial, 500); 
    }
};

</script>
<script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/js/bootstrap.bundle.min.js"></script>
</body>
</html>
