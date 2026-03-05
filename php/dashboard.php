<?php
session_start();
include "db.php";

$showReminder = false;
if (!isset($_SESSION['show_reminder'])) {
    // First time visiting dashboard
    $showReminder = true;
    $_SESSION['show_reminder'] = true; // prevent showing again immediately
}

if (!isset($_SESSION['user']) || $_SESSION['user']['role'] !== 'user') {
    header("Location: index.php");
    exit;
}

$user = $_SESSION['user'];

// Chat unread count for this user
$msgCountRes = $conn->query("SELECT COUNT(*) AS cnt FROM chats WHERE receiver_id = " . intval($user['id']) . " AND is_read = 0");
$unreadChatCount = $msgCountRes ? $msgCountRes->fetch_assoc()['cnt'] : 0;


// ✅ Handle profile update if form is submitted
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $name = $_POST['name'];
    $email = $_POST['email'];
    $contact = $_POST['contact'];
    $birthday = $_POST['birthday'];

    $stmt = $conn->prepare("UPDATE users SET name=?, email=?, contact=?, birthday=? WHERE id=?");
    $stmt->bind_param("ssssi", $name, $email, $contact, $birthday, $user['id']);

    if ($stmt->execute()) {
        $_SESSION['user']['name'] = $name;
        $_SESSION['user']['email'] = $email;
        $_SESSION['user']['contact'] = $contact;
        $_SESSION['user']['birthday'] = $birthday;
        $_SESSION['success'] = "Profile updated successfully.";
    } else {
        $_SESSION['error'] = "Failed to update profile.";
    }

    header("Location: dashboard.php");
    exit;
}

// ✅ Fetch appointments and notifications AFTER handling profile update
$res = $conn->query("SELECT * FROM appointments WHERE user_id = " . intval($user['id']) . " ORDER BY appointment_date ASC");
$notifRes = $conn->query("SELECT * FROM notifications 
                          WHERE user_id=" . intval($user['id']) . " 
                          ORDER BY created_at DESC");

$notifCountRes = $conn->query("SELECT COUNT(*) AS cnt 
                               FROM notifications 
                               WHERE user_id=" . intval($user['id']) . " AND status = 0");
$notifCount = $notifCountRes ? $notifCountRes->fetch_assoc()['cnt'] : 0;
$notifRes = $conn->query("SELECT * FROM notifications 
                          WHERE user_id=" . intval($user['id']) . " 
                          ORDER BY created_at DESC");

$notifCountRes = $conn->query("SELECT COUNT(*) AS cnt 
                               FROM notifications 
                               WHERE user_id=" . intval($user['id']) . " AND status = 0");
$notifCount = $notifCountRes ? $notifCountRes->fetch_assoc()['cnt'] : 0;

?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8" />
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>User Dashboard</title>

    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/css/bootstrap.min.css" rel="stylesheet">
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.4.0/css/all.min.css">

   <style>
/* === GLOBAL BODY & BACKGROUND === */
body {
  position: relative;
  color: #DFD0B8;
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
  filter: blur(6px);
  transform: scale(1.1);
  z-index: -1;
}

/* === HEADER === */
.header {
  background-color: rgba(0, 0, 0, 0.85);
  color: #DFD0B8;
  padding: 20px 30px;
  display: flex;
  justify-content: space-between;
  align-items: center;
  position: sticky;
  top: 0;
  z-index: 1000;
  border-bottom: 2px solid #FFB800;
}
.header-title {
  font-size: 24px;
  font-weight: bold;
  color: #FFB800;
  letter-spacing: 1px;
}
.nav-links a {
  margin-left: 20px;
  color: #DFD0B8;
  text-decoration: none;
  font-weight: 500;
}
.nav-links a:hover {
  color: #948979;
  text-decoration: underline;
}

/* === CONTAINER & SECTIONS === */
.container {
  max-width: 900px;
  margin: 30px auto;
  background: linear-gradient(145deg, rgba(34, 40, 49, 0.95), rgba(20, 25, 32, 0.98));
  padding: 30px 35px;
  border-radius: 12px;
  box-shadow: 0 10px 30px rgba(0, 0, 0, 0.6);
  border: 1px solid rgba(255, 255, 255, 0.08);
}
h2, h3 { 
  margin-top: 0; 
  color: #FFB800; 
  font-size: 24px;
  border-bottom: 2px solid #FFB800;
  padding-bottom: 12px;
  letter-spacing: 0.5px;
}
ul { padding-left: 20px; }
li {
  margin-bottom: 12px;
  background: rgba(255, 255, 255, 0.03);
  padding: 18px 20px;
  border-left: 5px solid #5FD68D;
  border-radius: 8px;
  display: flex;
  justify-content: space-between;
  align-items: center;
  font-size: 16px;
  line-height: 1.8;
  color: #dfd0b8;
  transition: background 0.3s ease;
}
li:hover {
  background: rgba(255, 255, 255, 0.06);
}

/* === BADGES === */
.badge {
  padding: 10px 16px;
  border-radius: 6px;
  font-size: 16px;
  font-weight: 900;
  color: #222831;
  text-transform: uppercase;
  letter-spacing: 0.5px;
}
.badge-pending {
    background-color: #C0A96B;  /* Muted gold/tan */
    color: #222831;             /* Dark text for readability */
    font-weight: 600;
}

.badge-approved {
    background-color: #6AA57C;  /* Soft, muted green */
    color: #FFFFFF;             /* White text for contrast */
    font-weight: 600;
}

.badge-denied {
    background-color: #B85C5C;  /* Muted maroon */
    color: #FFFFFF;             /* White text for contrast */
    font-weight: 600;
}

.badge-not-paid {
    background-color: #A07C4B;  /* Soft brown/orange */
    color: #FFFFFF;             /* White text for contrast */
    font-weight: 700;
}
/* left side of appointment row: text + badge spacing */
.appt-left { display:flex; align-items:center; gap:14px; flex:1 1 auto; justify-content:space-between; }
.appt-info { flex: 1 1 auto; color: #dfd0b8; min-width:0; }
.appt-status { flex: 0 0 auto; margin-left: 16px; display: flex; align-items: center; }

/* === LINKS === */
a { color: #948979; text-decoration: none; font-weight: 500; }
a:hover { text-decoration: underline; }

/* === MENU BAR === */
.menu-bar { position: relative; display: inline-block; }
.menu-button {
  background: none;
  border: none;
  cursor: pointer;
  font-size: 24px;
  width: 30px;
  height: 24px;
  display: flex;
  flex-direction: column;
  justify-content: space-between;
}
.hamburger-icon, .hamburger-icon::before, .hamburger-icon::after {
  content: '';
  display: block;
  width: 30px;
  height: 3px;
  background: #DFD0B8;
  border-radius: 5px;
  transition: all 0.3s ease-in-out;
}
.hamburger-icon::before { transform: translateY(-8px); }
.hamburger-icon::after { transform: translateY(8px); }

.menu-content {
  display: none;
  position: absolute;
  background: rgba(34, 40, 49, 0.98);
  color: #DFD0B8;
  min-width: 160px;
  border-radius: 8px;
  right: 0;
  border: 1px solid #FFB800;
  box-shadow: 0 10px 25px rgba(0, 0, 0, 0.5);
}
.menu-bar.active .menu-content { display: block; }
.menu-content a {
  color: #DFD0B8;
  padding: 14px 16px;
  display: block;
  font-size: 16px;
}
.menu-content a:hover {
  background: #948979;
  color: #222831;
}

/* === TOP BAR BUTTONS === */
.top-bar {
  display: flex;
  align-items: center;
  margin-bottom: 20px;
  gap: 15px;
  flex-wrap: wrap;
}
.top-bar h2 { margin-right: auto; }
.top-bar a {
  background: #FFB800;
  color: #222831;
  padding: 14px 24px;
  border-radius: 8px;
  font-weight: 900;
  font-size: 16px;
  text-transform: uppercase;
  letter-spacing: 0.5px;
  transition: all 0.3s ease;
}
.top-bar a:hover { 
  background: #e6a200;
  transform: scale(1.05);
}

/* === SERVICE BOXES === */
.services-list { display: flex; flex-wrap: wrap; gap: 15px; }
.service-box {
  background: rgba(0, 0, 0, 0.4);
  padding: 22px 30px;
  border-radius: 8px;
  color: #DFD0B8;
  font-weight: 700;
  font-size: 18px;
  border: 2px solid #FFB800;
  transition: all 0.3s ease;
  cursor: pointer;
}
.service-box:hover { 
  background: #FFB800;
  color: #222831;
  transform: translateY(-2px);
  box-shadow: 0 6px 15px rgba(255, 184, 0, 0.3);
}

/* === NOTIFICATION DROPDOWN === */
/* === NOTIFICATION BELL === */
.notif-bell {
  position: relative;
  display: inline-flex;
  align-items: center;
  justify-content: center;
  margin-right: 25px;
  vertical-align: middle;
}

.notif-bell button {
  background: none;
  border: none;
  color: #DFD0B8;
  font-size: 20px;
  cursor: pointer;
  padding: 5px;
  transition: transform 0.2s ease, color 0.2s ease;
}

.notif-bell button:hover {
  color: #948979;
  transform: scale(1.1);
}

/* Notification Counter Badge */
.notif-count {
  position: absolute;
  top: 3px;
  right: 6px;
  background: #EF476F;
  color: #fff;
  font-size: 11px;
  padding: 2px 5px;
  border-radius: 50%;
  font-weight: bold;
  box-shadow: 0 0 6px rgba(239, 71, 111, 0.8);
}

/* Notification Dropdown Menu */
.notif-dropdown {
  display: none;
  position: absolute;
  top: 35px;
  right: 0;
  background: #2b2f35;
  color: #DFD0B8;
  min-width: 280px;
  max-height: 380px;
  overflow-y: auto;
  border-radius: 8px;
  box-shadow: 0 6px 15px rgba(0, 0, 0, 0.4);
  padding: 8px 0;
  z-index: 1000;
  animation: fadeInNotif 0.25s ease;
}

.notif-dropdown.show {
  display: block;
}

.notif-dropdown ul {
  list-style: none;
  padding: 0;
  margin: 0;
}

.notif-dropdown li {
  border-bottom: 1px solid rgba(255, 255, 255, 0.08);
}

.notif-dropdown li:last-child {
  border-bottom: none;
}

.notif-dropdown a {
  display: block;
  padding: 14px 18px;
  color: #DFD0B8;
  text-decoration: none;
  font-size: 16px;
  transition: all 0.2s ease;
}

.notif-dropdown a:hover {
  background: #948979;
  color: #222831;
  transform: translateX(3px);
  border-radius: 5px;
}

.notif-dropdown .time {
  display: block;
  font-size: 11px;
  color: #b4a393;
  margin-top: 4px;
}

/* Dropdown Animation */
@keyframes fadeInNotif {
  from { opacity: 0; transform: translateY(-10px); }
  to { opacity: 1; transform: translateY(0); }
}
/* === NOTIFICATION MODAL === */
#notifModal {
  display: none;
  position: fixed;
  inset: 0;
  background: rgba(0, 0, 0, 0.75);
  backdrop-filter: blur(4px);
  justify-content: center;
  align-items: center;
  z-index: 2500;
  padding: 20px;
}

/* Notification Modal Content */
#notifModal .modal-content {
  background: rgba(30, 34, 40, 0.95);
  width: 420px;
  max-width: 95%;
  border-radius: 12px;
  padding: 35px 30px;
  color: #DFD0B8;
  box-shadow: 0 16px 50px rgba(0, 0, 0, 0.6);
  animation: slideFadeIn 0.35s ease-out;
  text-align: center;
  position: relative;
  border: 1px solid rgba(255, 184, 0, 0.1);
  backdrop-filter: blur(10px);
}

/* Notification Close Button */
#notifModal .close-btn {
  position: absolute;
  top: 12px;
  right: 18px;
  font-size: 22px;
  font-weight: bold;
  color: #FFB800;
  cursor: pointer;
  transition: color 0.2s ease;
  background: none;
  border: none;
  padding: 0;
}

#notifModal .close-btn:hover {
  color: #FFD666;
}

/* Notification Modal Heading */
#notifModal h2 {
  font-size: 24px;
  margin: 0 0 20px 0;
  color: #FFB800;
  letter-spacing: 0.5px;
  font-weight: 700;
  border-bottom: 1px solid rgba(255, 184, 0, 0.1);
  padding-bottom: 15px;
}

/* Notification Message Content */
#notifMessage {
  font-size: 14px;
  line-height: 1.7;
  color: #DFD0B8;
  margin: 30px 0 25px 0;
  padding: 25px 20px;
  background: rgba(45, 52, 61, 0.5);
  border-left: 4px solid #FFB800;
  border-radius: 8px;
  letter-spacing: 0.3px;
  font-weight: 400;
  word-wrap: break-word;
  box-shadow: inset 0 2px 8px rgba(0, 0, 0, 0.2);
  text-align: left;
  white-space: pre-wrap;
  overflow-wrap: break-word;
}

#notifMessage:hover {
  background: rgba(45, 52, 61, 0.7);
}

/* Notification Timestamp */
#notifTime {
  font-size: 13px;
  color: #948979;
  letter-spacing: 0.5px;
  font-style: italic;
  margin-top: 20px;
  padding-top: 18px;
  border-top: 1px solid rgba(255, 255, 255, 0.08);
}

/* Notification Modal Animation */
@keyframes slideFadeIn {
  from {
    opacity: 0;
    transform: translateY(-15px);
  }
  to {
    opacity: 1;
    transform: translateY(0);
  }
}

/* === PROFILE BUTTON (Header Icon) === */
.profile-menu { position: relative; display: inline-block; }
.profile-button {
  background: none;
  border: none;
  cursor: pointer;
  width: 42px;
  height: 42px;
  border-radius: 50%;
  overflow: hidden;
  transition: 0.3s;
}
.profile-button i {
  font-size: 36px;
  color: #DFD0B8;
  transition: color 0.3s ease;
}
.profile-button:hover { transform: scale(1.1); }
.profile-button:hover i { color: #948979; }
.profile-button::after {
  content: "";
  position: absolute;
  top: -4px; left: -4px;
  width: 50px; height: 50px;
  border: 2px solid #948979;
  border-radius: 50%;
  opacity: 0;
  transition: opacity 0.3s ease;
}
.profile-button:hover::after { opacity: 1; }

/* === PROFILE OVERLAY (MODAL) === */
.profile-overlay {
  display: none;
  position: fixed;
  inset: 0;
  background: rgba(0,0,0,0.55);
  backdrop-filter: blur(10px);
  justify-content: center;
  align-items: center;
  z-index: 3000;
}
.profile-card {
  background: linear-gradient(145deg, #2f3640, #1e2228);
  border: 1px solid #444;
  border-radius: 16px;
  width: 420px;
  max-width: 95%;
  padding: 35px 40px;
  text-align: center;
  color: #dfd0b8;
  box-shadow: 0 12px 30px rgba(0, 0, 0, 0.5);
  animation: fadeIn 0.3s ease-out;
  position: relative;
}
.close-profile {
  position: absolute;
  right: 18px;
  top: 12px;
  font-size: 24px;
  font-weight: bold;
  cursor: pointer;
  color: #dfd0b8;
  transition: color 0.2s ease;
}
.close-profile:hover { color: #ef476f; }
.profile-card h2 {
  margin-top: 10px;
  margin-bottom: 25px;
  font-size: 26px;
  color: #fff;
  border-bottom: 2px solid #948979;
  padding-bottom: 10px;
  letter-spacing: 0.5px;
}
.profile-card p {
  margin: 6px 0;
  font-size: 15px;
  color: #b4a393;
}
.profile-card .username {
  font-size: 22px;
  font-weight: bold;
  color: #fff;
  margin-bottom: 12px;
}
.edit-btn, .logout-btn {
  display: inline-block;
  margin: 15px 10px 0;
  padding: 12px 28px;
  border-radius: 8px;
  font-weight: 600;
  font-size: 16px;
  border: none;
  cursor: pointer;
  transition: background 0.3s ease, transform 0.1s ease;
}
.edit-btn {
  background: #948979;
  color: #222831;
}
.edit-btn:hover {
  background: #b4a393;
  transform: scale(1.05);
}
.logout-btn {
  background: #ef476f;
  color: #fff;
}
.logout-btn:hover {
  background: #d93d5e;
  transform: scale(1.05);
}
.profile-card input {
  width: 100%;
  padding: 14px 16px;
  margin: 10px 0 16px;
  border: none;
  border-radius: 6px;
  background: #2b2f35;
  color: #dfd0b8;
  font-size: 16px;
  outline: none;
}
.profile-card label {
  text-align: left;
  display: block;
  margin-top: 5px;
  color: #b4a393;
  font-size: 13px;
}
#changePasswordLink {
  color: #948979;
  font-size: 13px;
  text-decoration: none;
  margin-left: 4px;
}
#changePasswordLink:hover { text-decoration: underline; }

/* === ANIMATIONS === */
@keyframes fadeIn {
  from { opacity: 0; transform: translateY(-20px); }
  to { opacity: 1; transform: translateY(0); }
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

/* Profile View Container */
.profile-view {
  background: rgba(255, 255, 255, 0.04);
  border: 1px solid rgba(255, 255, 255, 0.08);
  border-radius: 14px;
  padding: 25px 30px;
  margin-bottom: 20px;
  text-align: left;
  box-shadow: inset 0 0 12px rgba(255, 255, 255, 0.03);
  transition: all 0.3s ease;
}

/* Name Section */
.profile-view .username {
  display: block;
  text-align: center;
  font-size: 23px;
  font-weight: 700;
  color: #ffffff;
  margin-bottom: 20px;
  text-transform: capitalize;
  letter-spacing: 0.5px;
}

/* Info Rows */
.profile-row {
  display: flex;
  align-items: center;
  justify-content: space-between;
  margin: 12px 0;
  padding: 10px 0;
  border-bottom: 1px dashed rgba(255, 255, 255, 0.1);
  transition: all 0.2s ease;
}

.profile-row:last-child {
  border-bottom: none;
}

/* Label & Value */
.profile-row strong {
  color: #dfd0b8;
  font-weight: 600;
  font-size: 14px;
  letter-spacing: 0.3px;
}

.profile-row span {
  color: #c8bca9;
  font-size: 15px;
}

/* Subtle Hover Effect */
.profile-row:hover {
  background: rgba(255, 255, 255, 0.03);
  border-radius: 8px;
  padding-left: 8px;
}

/* Password Row Special Style */
.profile-row.password-row {
  justify-content: flex-start;
  gap: 8px;
}

.profile-row.password-row span {
  flex: 1;
}

#changePasswordLink {
  color: #948979;
  font-size: 13px;
  text-decoration: none;
  font-weight: 500;
}
#changePasswordLink:hover {
  text-decoration: underline;
}

/* Add Icons (Optional aesthetic touch) */
.profile-row i {
  margin-right: 8px;
  color: #948979;
  font-size: 15px;
}
/* Dropdown inside services */
.dropdown {
    position: relative;
    cursor: pointer;
}
.dropdown-content {
    display: none;
    position: absolute;
    top: 100%;
    left: 0;
    background: #222831;
    border-radius: 6px;
    min-width: 180px;
    padding: 10px 0;
    z-index: 100;
    box-shadow: 0 4px 10px rgba(0,0,0,0.3);
    flex-direction: column;
}
.dropdown-content a {
    display: block;
    padding: 8px 20px;
    color: #DFD0B8;
    text-decoration: none;
    font-weight: 500;
}
.dropdown-content a:hover {
    background: #948979;
    color: #222831;
}
.dropdown:hover .dropdown-content {
    display: flex;
}
.modal-overlay {
    position: fixed;
    top: 0; left: 0;
    width: 100%; height: 100%;
    background: rgba(0,0,0,0.75);
    backdrop-filter: blur(4px);
    display: flex;
    justify-content: center;
    align-items: center;
    z-index: 99999;
}

.modal-box {
    background: rgba(30, 34, 40, 0.95);
    color: #DFD0B8;
    max-width: 420px;
    padding: 2rem;
    border-radius: 12px;
    text-align: center;
    box-shadow: 0 12px 40px rgba(0, 0, 0, 0.6);
    border: 1px solid rgba(255, 255, 255, 0.08);
    animation: slideUp 0.35s ease-out;
}

.modal-box h2 {
    color: #FFB800;
    font-size: 22px;
    margin: 0 0 18px 0;
    font-weight: 700;
    letter-spacing: 0.5px;
}

.modal-box p {
    color: #DFD0B8;
    font-size: 14px;
    line-height: 1.7;
    margin: 15px 0;
}

.close-btn {
    margin-top: 1.5rem;
    padding: 10px 24px;
    background: rgba(255, 184, 0, 0.1);
    color: #FFB800;
    border: 1px solid rgba(255, 184, 0, 0.3);
    border-radius: 8px;
    cursor: pointer;
    font-weight: 600;
    font-size: 14px;
    transition: all 0.3s ease;
}

.close-btn:hover {
    background: rgba(255, 184, 0, 0.2);
    border-color: #FFB800;
    transform: translateY(-2px);
}

@keyframes slideUp {
    from { opacity: 0; transform: translateY(20px); }
    to { opacity: 1; transform: translateY(0); }
}
/* Reminder Modal */
#reminderModal .modal-box {
    background: rgba(30, 34, 40, 0.98);
    color: #DFD0B8;
    max-width: 480px;
    padding: 30px 35px;
    border-radius: 14px;
    border: 1px solid rgba(255, 184, 0, 0.15);
    text-align: center;
    box-shadow: 0 15px 45px rgba(0, 0, 0, 0.7);
    animation: slideFadeIn 0.35s ease-out;
}

#reminderModal .modal-box h2 {
    font-size: 24px;
    margin-bottom: 18px;
    color: #FFB800;
    font-weight: 700;
    letter-spacing: 0.5px;
}

#reminderModal .modal-box p {
    font-size: 15px;
    line-height: 1.8;
    color: #DFD0B8;
    margin: 18px 0;
}

#reminderModal .modal-box p strong {
    color: #FFB800;
    font-weight: 700;
}

#reminderModal .close-btn {
    background: rgba(255, 184, 0, 0.1);
    color: #FFB800;
    border: 1px solid rgba(255, 184, 0, 0.3);
    padding: 11px 26px;
    font-weight: 600;
    border-radius: 8px;
    margin-top: 18px;
    transition: all 0.3s ease;
}

#reminderModal .close-btn:hover {
    background: rgba(255, 184, 0, 0.2);
    border-color: #FFB800;
    color: #FFB800;
    transform: translateY(-2px);
}

/* === CANCEL CONFIRMATION MODAL === */
#cancelConfirmModal {
    display: none;
    position: fixed;
    inset: 0;
    background: rgba(0, 0, 0, 0.75);
    backdrop-filter: blur(4px);
    justify-content: center;
    align-items: center;
    z-index: 99999;
    padding: 20px;
}

#cancelConfirmModal .modal-box {
    background: rgba(30, 34, 40, 0.98);
    color: #DFD0B8;
    max-width: 420px;
    padding: 30px 35px;
    border-radius: 12px;
    border: 1px solid rgba(239, 71, 111, 0.2);
    text-align: center;
    box-shadow: 0 15px 45px rgba(0, 0, 0, 0.7);
    animation: slideUp 0.35s ease-out;
}

#cancelConfirmModal h2 {
    color: #EF476F;
    font-size: 24px;
    margin: 0 0 18px 0;
    font-weight: 700;
    letter-spacing: 0.5px;
}

#cancelConfirmModal p {
    color: #DFD0B8;
    font-size: 15px;
    line-height: 1.8;
    margin: 20px 0 30px 0;
}

.cancel-buttons {
    display: flex;
    gap: 12px;
    justify-content: center;
}

.cancel-btn-confirm, .cancel-btn-cancel {
    padding: 11px 24px;
    border: none;
    border-radius: 8px;
    font-weight: 600;
    font-size: 14px;
    cursor: pointer;
    transition: all 0.3s ease;
}

.cancel-btn-confirm {
    background: rgba(239, 71, 111, 0.2);
    color: #EF476F;
    border: 1px solid rgba(239, 71, 111, 0.3);
}

.cancel-btn-confirm:hover {
    background: rgba(239, 71, 111, 0.3);
    border-color: #EF476F;
    transform: translateY(-2px);
}

.cancel-btn-cancel {
    background: rgba(255, 184, 0, 0.1);
    color: #FFB800;
    border: 1px solid rgba(255, 184, 0, 0.3);
}

.cancel-btn-cancel:hover {
    background: rgba(255, 184, 0, 0.2);
    border-color: #FFB800;
    transform: translateY(-2px);
}

/* Keep fade-in animation */
@keyframes slideFadeIn {
  from { opacity: 0; transform: translateY(-15px); }
  to { opacity: 1; transform: translateY(0); }
}

/* RESPONSIVE - TABLET */
@media (max-width: 1024px) {
  .container {
    max-width: 100%;
    padding: 20px;
    margin: 15px auto;
  }
  .header {
    padding: 15px 20px;
    flex-direction: column;
    gap: 10px;
  }
  .header-title {
    font-size: 20px;
  }
  .nav-links a {
    margin-left: 10px;
    font-size: 14px;
  }
  .top-bar {
    flex-direction: column;
  }
  .services-list {
    gap: 10px;
  }
  .service-box {
    flex: 1 1 48%;
    font-size: 14px;
    padding: 16px 20px;
  }
}

/* RESPONSIVE - MOBILE */
@media (max-width: 768px) {
  body {
    font-size: 14px;
  }
  .header {
    padding: 12px 15px;
    border-bottom: 1px solid #FFB800;
  }
  .header-title {
    font-size: 18px;
  }
  .nav-links {
    display: none;
  }
  .nav-links a {
    display: block;
    margin: 10px 0;
    font-size: 12px;
  }
  .container {
    max-width: 100%;
    padding: 15px;
    margin: 10px auto;
    border-radius: 8px;
  }
  .top-bar {
    flex-direction: column;
    align-items: stretch;
  }
  .top-bar a {
    width: 100%;
    text-align: center;
    padding: 12px 16px;
    font-size: 14px;
  }
  .services-list {
    gap: 8px;
  }
  .service-box {
    flex: 1 1 100%;
    font-size: 12px;
    padding: 14px 16px;
  }
  h2, h3 {
    font-size: 18px;
    padding-bottom: 8px;
  }
  li {
    flex-direction: column;
    align-items: flex-start;
    gap: 10px;
    padding: 12px 15px;
    font-size: 13px;
  }
  .appt-left {
    flex-direction: column;
    gap: 8px;
  }
  .badge {
    padding: 8px 12px;
    font-size: 11px;
  }
  .profile-card {
    width: 90% !important;
    max-width: 95vw !important;
  }
  .profile-row {
    flex-direction: column;
    align-items: flex-start;
  }
}

/* RESPONSIVE - SMALL MOBILE */
@media (max-width: 480px) {
  .header {
    padding: 10px 12px;
  }
  .header-title {
    font-size: 16px;
  }
  .container {
    padding: 12px;
    margin: 8px auto;
  }
  .top-bar a {
    padding: 10px 12px;
    font-size: 12px;
  }
  .service-box {
    font-size: 11px;
    padding: 10px 12px;
  }
  h2, h3 {
    font-size: 16px;
  }
  li {
    font-size: 12px;
    padding: 10px 12px;
  }
  .appt-info {
    font-size: 12px;
  }
}

</style>
</head>
<body>
<?php if ($showReminder): ?>
<div id="reminderModal" class="modal-overlay" role="dialog" aria-modal="true">
    <div class="modal-box">
        <h2>📌 Important Reminder</h2>
        <p>
            After booking an appointment and once it gets <strong>approved</strong>, you must pay a <strong>50% downpayment</strong> within <strong>48 hours</strong>.
            Failure to do so will result in your appointment being <strong>denied</strong>.
        </p>
        <div style="text-align:center; margin-top:12px;">
            <button id="closeReminder" class="close-btn">Close</button>
        </div>
    </div>
</div>
<?php endif; ?>

<!-- Cancel Confirmation Modal -->
<div id="cancelConfirmModal" class="modal-overlay">
    <div class="modal-box">
        <h2>⚠️ Cancel Appointment</h2>
        <p>Are you sure you want to cancel this appointment? This action cannot be undone.</p>
        <div class="cancel-buttons">
            <button class="cancel-btn-confirm" id="confirmCancelBtn">Yes, Cancel</button>
            <button class="cancel-btn-cancel" id="closeCancelBtn">No, Keep It</button>
        </div>
    </div>
</div>

<!-- Header -->
<div class="header">
    <div style="display:flex; align-items:center; gap:15px;">
        
        <!-- Profile Menu -->
        <div class="profile-menu">
            <button class="profile-button" id="profileBtn">
                <i class="fa-solid fa-user-circle"></i>
            </button>

            <!-- Profile Overlay -->
<div class="profile-overlay" id="profileOverlay">
    <div class="profile-card" style="width:500px; max-width:95%; padding:35px;">
        <span class="close-profile">&times;</span>
        <h2 style="font-size:26px; margin-bottom:20px;">Profile</h2>

        <!-- View Mode -->
        <div class="profile-view">
  <span class="username"><?= htmlspecialchars($user['name']) ?></span>

  <div class="profile-row">
    <strong>Email</strong>
    <span><?= htmlspecialchars($user['email']) ?></span>
  </div>

  <div class="profile-row">
    <strong>Contact</strong>
    <span><?= htmlspecialchars($user['contact']) ?></span>
  </div>

  <div class="profile-row">
    <strong>Birthday</strong>
    <span><?= htmlspecialchars($user['birthday']) ?></span>
  </div>

  <div class="profile-row">
    <strong>Age</strong>
    <span>
      <?php 
        $birthDate = new DateTime($user['birthday']);
        $today = new DateTime("today");
        echo $birthDate->diff($today)->y . " years old";
      ?>
    </span>
  </div>

  <div class="profile-row password-row">
    <strong>Password</strong>
    <span>••••••••</span>
    <a href="#" id="changePasswordLink">Change</a>
  </div>

  <div class="profile-actions">
    <button class="edit-btn" id="editProfileBtn">Edit Info</button>
    <a href="logout.php" class="logout-btn">Logout</a>
  </div>
</div>

<!-- Edit Profile Form (hidden at first) -->
<div id="profileEdit" style="display:none;">
  <form method="post" action="update_profile.php">
    
    <label for="profile_name">Name</label>
    <input type="text" id="profile_name" name="name" 
           value="<?= htmlspecialchars($user['name']) ?>" 
           autocomplete="name" required>

    <label for="profile_email">Email</label>
    <input type="email" id="profile_email" name="email" 
           value="<?= htmlspecialchars($user['email']) ?>" 
           autocomplete="email" required>

    <label for="profile_contact">Contact</label>
    <input type="text" id="profile_contact" name="contact" 
           value="<?= htmlspecialchars($user['contact']) ?>" 
           autocomplete="tel">

   <label for="profile_birthday">Birthday</label>
<input type="date" 
       id="profile_birthday" 
       name="birthday" 
       value="<?= htmlspecialchars($user['birthday']) ?>" 
       autocomplete="on">

    <button type="submit" class="edit-btn">Save</button>
    <button type="button" class="logout-btn" id="cancelEditBtn">Cancel</button>
  </form>
</div>

        <!-- Change Password Form -->
        <form method="POST" action="change_password.php" style="display:none;" id="changePasswordForm">
    
    <div style="margin-bottom: 15px;">
        <label for="current_password">Current Password</label>
        <input type="password" 
               id="current_password" 
               name="current_password" 
               autocomplete="current-password" 
               required>
    </div>

    <div style="margin-bottom: 15px;">
        <label for="new_password">New Password</label>
        <input type="password" 
               id="new_password" 
               name="new_password" 
               autocomplete="new-password" 
               required>
    </div>

    <div style="margin-bottom: 15px;">
        <label for="confirm_password">Confirm New Password</label>
        <input type="password" 
               id="confirm_password" 
               name="confirm_password" 
               autocomplete="new-password" 
               required>
    </div>

    <button type="submit" class="edit-btn">Update Password</button>
    <button type="button" class="logout-btn" id="cancelPasswordBtn">Cancel</button>
</form>
    </div>
</div>

        </div>
        
        <!-- System Title -->
        <div class="header-title">Church Appointment System</div>
    </div>
    
    <!-- Navigation Links -->
    <div class="nav-links">
        <!-- Notification Bell -->
        <div class="notif-bell">
            <button id="notifBtn">
                <i class="fa-solid fa-bell"></i>
                <?php if ($notifCount > 0): ?>
                    <span class="notif-count"><?= $notifCount ?></span>
                <?php endif; ?>
            </button>
            <div class="notif-dropdown" id="notifDropdown">
                <?php if ($notifRes->num_rows === 0): ?>
                    <p class="empty">No new notifications.</p>
                <?php else: ?>
                    <ul>
                        <?php 
                        $notifRes->data_seek(0); 
                        while ($n = $notifRes->fetch_assoc()): ?>
                            <li class="<?= $n['status'] == 0 ? 'unread' : 'read' ?>">
                                <a href="#" class="openNotif" 
                                   data-id="<?= $n['id'] ?>"
                                   data-message="<?= htmlspecialchars($n['message'], ENT_QUOTES) ?>" 
                                   data-time="<?= date("F j, Y, g:i A", strtotime($n['created_at'])) ?>">
                                   <?= htmlspecialchars(mb_strimwidth($n['message'], 0, 40, "...")) ?>
                                   <div class="time"><?= date("M j, g:i A", strtotime($n['created_at'])) ?></div>
                                </a>
                            </li>
                        <?php endwhile; ?>
                    </ul>
                <?php endif; ?>
            </div>
        </div>

        <a href="#home">Home</a>
        <a href="#history">About</a>
        <a href="#services">Services</a>
        <a href="#mass">Mass Schedule</a>
        <a href="#contacts">Contacts</a>
    </div>
</div>

<!-- Dashboard -->
<div class="container" id="home">
    
    
    <div class="top-bar">
        <h2>Welcome <?= htmlspecialchars($user['name']) ?></h2>
        <a href="appointment_history.php">History</a>
    </div>

    <?php
    if (isset($_SESSION['success'])) {
        echo '<div id="success-message" style="background:#06D6A0;color:#222831;padding:10px;margin-bottom:15px;border-radius:5px;transition:opacity 0.5s ease;">' . 
             htmlspecialchars($_SESSION['success']) . '</div>';
        unset($_SESSION['success']);
    }
    if (isset($_SESSION['error'])) {
        echo '<div style="background:#EF476F;color:#fff;padding:10px;margin-bottom:15px;border-radius:5px;">' . 
             htmlspecialchars($_SESSION['error']) . '</div>';
        unset($_SESSION['error']);
    }
    ?>

    <!-- ========== Notification Modal ========== -->
    <div id="notifModal" class="modal">
        <div class="modal-content">
            <span class="close-btn">&times;</span>
            <h2>Notification</h2>
            <div id="notifMessage"></div>
            <div id="notifTime" class="time"></div>
        </div>
    </div>
    <!-- ========================================= -->

    <h3>Your Appointments</h3>

    <?php if ($res->num_rows === 0): ?>
      <p>No appointments found.</p>
    <?php else: ?>
    <ul>
        <?php 
    while ($row = $res->fetch_assoc()):
        // Check if appointment is older than 48 hours and still pending
        if (is_null($row['approved'])) {
            $created = isset($row['created_at']) ? strtotime($row['created_at']) : time();
            $now = time();
            if (($now - $created) > 48 * 3600) {
                // Auto-update status to denied
                $stmt = $conn->prepare("UPDATE appointments SET approved = 0 WHERE id = ?");
                $stmt->bind_param("i", $row['id']);
                $stmt->execute();
                $row['approved'] = 0; // update local variable so badge shows Denied
            }
        }
    ?>
            <li>
                <?php
                    // Build display parts
                    $displayParts = [];
                    if (!empty($row['type'])) $displayParts[] = htmlspecialchars($row['type']);
                    $apptDate = $row['appointment_date'] ?? '';
                    $formattedDate = $apptDate ? date("F j, Y, g:i A", strtotime($apptDate)) : 'TBA';
                    $displayParts[] = $formattedDate;

                    // determine badge HTML
                    $payment_status = isset($row['payment_status']) ? $row['payment_status'] : 'Not Paid';
                    $rejectedCount = 0; $pendingCount = 0;
                    $rejectedStmt = $conn->prepare("SELECT COUNT(*) FROM transactions WHERE appointment_id = ? AND status = 'rejected'");
                    if ($rejectedStmt) { $rejectedStmt->bind_param("i", $row['id']); $rejectedStmt->execute(); $rejectedStmt->bind_result($rejectedCount); $rejectedStmt->fetch(); $rejectedStmt->close(); }
                    $pendingStmt = $conn->prepare("SELECT COUNT(*) FROM transactions WHERE appointment_id = ? AND status = 'pending'");
                    if ($pendingStmt) { $pendingStmt->bind_param("i", $row['id']); $pendingStmt->execute(); $pendingStmt->bind_result($pendingCount); $pendingStmt->fetch(); $pendingStmt->close(); }

                    $badgeHtml = '';
                    if ($rejectedCount > 0) {
                        $badgeHtml = '<span class="badge badge-denied">Payment rejected</span>';
                    } elseif ($pendingCount > 0) {
                        $badgeHtml = '<span class="badge badge-pending">Payment submitted (pending)</span>';
                    } else {
                        if ($payment_status === 'Half Paid') $badgeHtml = '<span class="badge badge-approved">Half paid (submitted)</span>';
                        elseif ($payment_status === 'Full Paid') $badgeHtml = '<span class="badge badge-approved">Full paid (submitted)</span>';
                        elseif ($payment_status === 'Not Paid') $badgeHtml = '<span class="badge badge-not-paid">Not yet paid</span>';
                    }
                ?>
                <div class="appt-left">
                    <div class="appt-info"><?php echo implode(' - ', $displayParts); ?></div>
                    <div class="appt-status"><?php echo $badgeHtml; ?></div>
                </div>
                <?php
                  // Only allow editing/cancelling while payment is pending
                  $allowActions = ($pendingCount > 0);
                ?>
                <?php if ($allowActions): ?>
                <div class="menu-bar">
                  <button class="menu-button" aria-label="Toggle menu">
                    <span class="hamburger-icon"></span>
                  </button>
                  <div class="menu-content">
                    <a href="edit_appointment.php?id=<?= intval($row['id']) ?>">Edit</a>
                    <a href="#" onclick="openCancelConfirm(<?= intval($row['id']) ?>); return false;">Cancel</a>
                  </div>
                </div>
                <?php endif; ?>
            </li>
        <?php endwhile; ?>
    </ul>
    <?php endif; ?>

    <a href="add_appointment.php" class="add-appointment">+ Add Appointment</a>
</div>

<!-- About -->
<div class="container" id="history">
   <h3>About Church</h3>
   <p>
     The Archdiocesan Shrine of St. Therese of the Child Jesus, more commonly known as St. Therese Parish in Lahug, stands as a strong witness of faith and community in Cebu City. The first chapel was built in 1938, but during the Second World War it was destroyed and left in ruins, even serving for years as a stable and shelter for livestock.
   </p>
   <p>
     In 1959, through the faith and determination of the local community, the rebuilding of the chapel began. On March 19, 1959, the Feast of St. Joseph, the first postwar Mass was celebrated in a temporary structure. The new chapel was blessed on March 19, 1961 by Archbishop Julio Rosales, and just a few years later, on February 1, 1964, it was officially elevated into a parish under the patronage of St. Therese of the Child Jesus.
   </p>
   <p>
     Since then, St. Therese Parish has continued to grow as a vibrant center of Catholic life. Today, the parish offers daily and Sunday Masses in both English and Cebuano, regular confession schedules, and serves as a beloved venue for weddings and other sacraments.
   </p>
   <p>
     As the number of parishioners continues to increase, the community has embarked on a major renovation project to expand and strengthen the church, ensuring that it will continue to serve as a spiritual home for future generations.
   </p>
</div>

<!-- Services Section -->
<div class="container" id="services">
    <h3>Our Services</h3>
    <div class="services-list">
        <a href="add_appointment.php?type=Wedding" class="service-box">Wedding</a>
        <a href="add_appointment.php?type=Blessing" class="service-box">Blessing</a>
        <a href="add_appointment.php?type=Funeral" class="service-box">Funeral</a>
        
        <div class="service-box dropdown">
            Baptism
            <div class="dropdown-content">
                <a href="add_appointment.php?type=Regular Baptism" id="regularBaptismBtn">Regular Baptism</a>
                <a href="add_appointment.php?type=Special Baptism" id="specialBaptismBtn">Special Baptism</a>
            </div>
        </div>

        <a href="add_appointment.php?type=Certificate Requesting" class="service-box">Certificate Requesting</a>
        <a href="add_appointment.php?type=Pre-Cana Seminar" class="service-box">Pre-Cana Seminar</a>
    </div>
</div>



<!-- Regular Baptism -->
<div class="container" id="regular-baptism">
    <h3>Regular Baptism</h3>
    <p><strong>Registration Fee:</strong> Php 500 (2 Sponsors Free)</p>
    <p><strong>Excess Sponsors Fee:</strong> Php 150 each</p>
    <p><strong>Schedule:</strong> Sunday</p>
    <ul>
        <li>8:30 – 9:00 AM: Registration</li>
        <li>9:30 – 10:30 AM: Seminar (Parents & Sponsors)</li>
        <li>10:30 – 11:30 AM: Mass</li>
        <li>11:30 – 1:00 PM: Baptism</li>
    </ul>
    <p><strong>Requirements:</strong></p>
    <ul>
        <li>Child’s Birth Certificate (photocopy)</li>
        <li>Parish Permit for Non-Parishioners</li>
    </ul>
    <p><strong>Guidelines:</strong></p>
    <ul>
        <li>Registration is on the day (Sunday)</li>
        <li>Parents, Sponsors, Guests must wear proper attire</li>
        <li>Sponsors must be Catholic</li>
    </ul>
    <a href="add_appointment.php?type=Regular Baptism" class="book-btn">Book Now</a>
</div>

<!-- Confession Schedule -->
<div class="container" id="confession">
    <h3>Confession Schedule</h3>
    <p><strong>Days:</strong> Wednesday and Friday</p>
    <ul>
        <li>10:00 AM – 11:00 AM</li>
        <li>4:00 PM – 5:00 PM</li>
    </ul>
</div>

<!-- Pre-Cana Seminar -->
<div class="container" id="precana">
    <h3>Pre-Cana Seminar</h3>
    <p><strong>Schedule:</strong> Every 2nd and 4th Saturday of the month</p>
    <p><strong>Time:</strong> 7:00 AM – 5:00 PM</p>
    <p><em>(By reservation only – slots must be booked in advance)</em></p>
    <a href="add_appointment.php?type=Pre-Cana Seminar" class="book-btn">Book Pre-Cana Slot</a>
</div>



<!-- Certificate -->
<div class="container" id="certificate">
    <h3>Baptismal / Confirmation Certificate</h3>
    <p><strong>Releasing of Certificate:</strong> The day after request</p>
    <p><strong>Releasing Period:</strong> 1:00 PM – 3:00 PM</p>
    <p>Ang Baptismal o Confirmation certificate mahimong makuha sa sunod adlaw human gihimo ang request sa opisina.</p>
    <a href="add_appointment.php?type=Certificate Releasing" class="book-btn">Request Certificate</a>
</div>

<!-- Mass Schedule -->
<div class="container" id="mass">
    <h3>Mass Schedule</h3>
    
    
    <ul>
      
        <li><strong>Monday to Friday:</strong>
            <ul>
                <li>6:30 AM – English (FB Live)</li>
                <li>12:15 Noon – English</li>
                <li>5:30 PM – Cebuano</li>
            </ul>
        </li>
        <li><strong>Saturday:</strong>
            <ul>
                <li>6:30 AM – English (FB Live)</li>
                <li>5:30 PM – Cebuano</li>
            </ul>
        </li>
        <li><strong>Sunday Morning:</strong>
            <ul>
                <li>5:30 AM – Cebuano</li>
                <li>7:00 AM – Cebuano (FB Live)</li>
                <li>7:00 AM – Cebuano (FB Live)</li>
                <li>9:00 AM – English</li>
                <li>10:30 AM – English</li>
            </ul>
        </li>
        
        <li><strong>Sunday Afternoon:</strong>
            <ul>
                <li>2:30 PM – English</li>
                <li>4:00 PM – English (FB Live)</li>
                <li>5:30 PM – Cebuano</li>
                <li>7:00 PM – English</li>
            </ul>
        </li>
    </ul>
</div>

<footer id="contacts" class="container">
    <h3>Contact Us</h3>
    <p>📍 Edison cor. Pasteur Sts., Lahug, Cebu City</p>
    <p><strong>Landline Numbers:</strong><br>
      (032) 233-4964<br>
      (032) 239-4396
    </p>
    <p><strong>Mobile Numbers:</strong><br>
      0915 120 1783 (Globe)<br>
      0947 690 2118 (Smart)
    </p>
    <p>✉️ teresitasanta689@yahoo.com</p>
    <p>🕒 Office Hours: Mon–Fri, 8:00 AM – 5:00 PM</p>
</footer>

<script>
document.addEventListener("DOMContentLoaded", function() {
    const modal = document.getElementById("reminderModal");
    const closeBtn = document.getElementById("closeReminder");

    if (modal) {
        // Auto close after 10 seconds
        setTimeout(() => {
            modal.style.display = "none";
        }, 10000);

        closeBtn.addEventListener("click", () => {
            modal.style.display = "none";
        });
    }
});

// Cancel Confirmation Modal
let appointmentIdToCancel = null;

function openCancelConfirm(appointmentId) {
    appointmentIdToCancel = appointmentId;
    document.getElementById('cancelConfirmModal').style.display = 'flex';
}

function closeCancelConfirm() {
    document.getElementById('cancelConfirmModal').style.display = 'none';
    appointmentIdToCancel = null;
}

function confirmCancel() {
    if (appointmentIdToCancel) {
        window.location.href = 'cancel_appointment.php?id=' + appointmentIdToCancel;
    }
}

// Event listeners for cancel modal
document.addEventListener('DOMContentLoaded', function() {
    const cancelModal = document.getElementById('cancelConfirmModal');
    const confirmCancelBtn = document.getElementById('confirmCancelBtn');
    const closeCancelBtn = document.getElementById('closeCancelBtn');

    if (confirmCancelBtn) {
        confirmCancelBtn.addEventListener('click', confirmCancel);
    }

    if (closeCancelBtn) {
        closeCancelBtn.addEventListener('click', closeCancelConfirm);
    }

    // Close modal when clicking outside of it
    if (cancelModal) {
        cancelModal.addEventListener('click', function(event) {
            if (event.target === cancelModal) {
                closeCancelConfirm();
            }
        });
    }
});
</script>

<script>

  // Baptism dropdown buttons
const regularBaptismBtn = document.getElementById("regularBaptismBtn");
const specialBaptismBtn = document.getElementById("specialBaptismBtn");

regularBaptismBtn.addEventListener("click", (e) => {
    e.preventDefault();
    // Notify if another member has the same schedule
    alert("Notice: Another member is scheduled at the same time. Please coordinate.");
    // Redirect to booking page
    window.location.href = "add_appointment.php?type=Regular Baptism";
});

specialBaptismBtn.addEventListener("click", (e) => {
    e.preventDefault();
    // Redirect to special baptism booking page
    window.location.href = "add_appointment.php?type=Special Baptism";
});

    // ====== SMOOTH SCROLL ======
document.querySelectorAll('.nav-links a').forEach(link => {
    link.addEventListener('click', e => {
        const targetId = link.getAttribute('href');
        if (targetId.startsWith('#')) {
            e.preventDefault();
            const section = document.querySelector(targetId);
            if (section) {
                window.scrollTo({
                    top: section.offsetTop - 60,
                    behavior: 'smooth'
                });
            }
        }
    });
});

// ====== MENU TOGGLE ======
document.querySelectorAll('.menu-button').forEach(button => {
    button.addEventListener('click', () => {
        const menuBar = button.closest('.menu-bar');
        document.querySelectorAll('.menu-bar.active').forEach(bar => {
            if (bar !== menuBar) bar.classList.remove('active');
        });
        menuBar.classList.toggle('active');
    });
});
document.addEventListener('click', e => {
    document.querySelectorAll('.menu-bar.active').forEach(menuBar => {
        if (!menuBar.contains(e.target)) menuBar.classList.remove('active');
    });
});

// ====== NOTIFICATIONS ======
const notifBtn = document.getElementById("notifBtn");
const notifDropdown = document.getElementById("notifDropdown");
const notifModal = document.getElementById("notifModal");
const notifMessage = document.getElementById("notifMessage");
const notifTime = document.getElementById("notifTime");
const notifCount = document.querySelector(".notif-count");
const notifCloseBtn = notifModal.querySelector(".close-btn");

notifBtn.addEventListener("click", e => {
    e.stopPropagation();
    notifDropdown.classList.toggle("show");
});

document.addEventListener("click", e => {
    if (!e.target.closest(".notif-bell")) notifDropdown.classList.remove("show");
});

document.querySelectorAll(".openNotif").forEach(link => {
    link.addEventListener("click", e => {
        e.preventDefault();
        notifMessage.textContent = link.dataset.message;
        notifTime.textContent = "Sent on " + link.dataset.time;
        notifModal.style.display = "flex";

        // AJAX mark as read
        fetch("mark_as_read.php", {
            method: "POST",
            headers: {"Content-Type": "application/x-www-form-urlencoded"},
            body: "id=" + link.dataset.id
        }).then(res => res.text()).then(() => {
            if (notifCount) {
                let count = parseInt(notifCount.textContent);
                if (count > 0) {
                    notifCount.textContent = count - 1;
                    if (count - 1 <= 0) notifCount.style.display = "none";
                }
            }
            link.parentElement.style.opacity = "0.5";
        });
    });
});

// Close notification modal
notifCloseBtn.onclick = () => notifModal.style.display = "none";
window.onclick = e => { if (e.target === notifModal) notifModal.style.display = "none"; };

// ====== PROFILE MENU & OVERLAY ======
const profileBtn = document.getElementById("profileBtn");
const profileOverlay = document.getElementById("profileOverlay");
const closeProfile = profileOverlay.querySelector(".close-profile");
const profileView = profileOverlay.querySelector(".profile-view");
const profileEdit = document.getElementById("profileEdit");
const editBtn = document.getElementById("editProfileBtn");
const cancelEditBtn = document.getElementById("cancelEditBtn");
const changePasswordLink = document.getElementById("changePasswordLink");
const changePasswordForm = document.getElementById("changePasswordForm");
const cancelPasswordBtn = document.getElementById("cancelPasswordBtn");

// Utility function to reset overlay
function resetProfileOverlay() {
    profileView.style.display = "block";
    if (profileEdit) profileEdit.style.display = "none";
    if (changePasswordForm) changePasswordForm.style.display = "none";
    profileOverlay.style.display = "none";
}

// Open profile overlay
profileBtn.addEventListener("click", (e) => {
    e.stopPropagation();
    profileOverlay.style.display = "flex";
});

// Close profile overlay
closeProfile.addEventListener("click", resetProfileOverlay);

// Switch to edit profile
if (editBtn && profileEdit) {
    editBtn.addEventListener("click", () => {
        profileView.style.display = "none";
        profileEdit.style.display = "block";
    });
}

// Cancel edit profile
if (cancelEditBtn) {
    cancelEditBtn.addEventListener("click", () => {
        profileEdit.style.display = "none";
        profileView.style.display = "block";
    });
}

// Switch to change password
if (changePasswordLink && changePasswordForm) {
    changePasswordLink.addEventListener("click", (e) => {
        e.preventDefault();
        profileView.style.display = "none";
        changePasswordForm.style.display = "block";
    });
}

// Cancel password change
if (cancelPasswordBtn) {
    cancelPasswordBtn.addEventListener("click", () => {
        changePasswordForm.style.display = "none";
        profileView.style.display = "block";
    });
}

// Close overlay if clicking outside content
profileOverlay.addEventListener("click", (e) => {
    if (e.target === profileOverlay) resetProfileOverlay();
});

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
<style>
    .chat-btn {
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
        position: fixed; bottom: 30px; right: 30px;
        background: #FFB800; color: #222831;
        width: 60px; height: 60px; border-radius: 50%;
        display: flex; justify-content: center; align-items: center;
        font-size: 24px; cursor: pointer; z-index: 9999;
        box-shadow: 0 4px 15px rgba(0,0,0,0.5);
    }
    .chat-window {
        display: none; position: fixed; bottom: 100px; right: 30px;
        width: 320px; height: 420px; background: #222831;
        border: 2px solid #FFB800; border-radius: 15px;
        flex-direction: column; z-index: 9999; overflow: hidden;
        box-shadow: 0 10px 25px rgba(0,0,0,0.5);
    }
    .chat-header { background: #FFB800; color: #000; padding: 12px; font-weight: bold; display: flex; justify-content: space-between; align-items: center; }
    #chat-msgs { flex: 1; padding: 15px; overflow-y: auto; display: flex; flex-direction: column; gap: 10px; background: rgba(0,0,0,0.1); }
    .msg { padding: 8px 12px; border-radius: 10px; max-width: 85%; font-size: 14px; }
    .sent { background: #FFB800; color: #000; align-self: flex-end; border-bottom-right-radius: 2px; }
    .received { background: #393E46; color: #DFD0B8; align-self: flex-start; border-bottom-left-radius: 2px; }
    .chat-footer { display: flex; padding: 12px; border-top: 1px solid #444; background: #1b1f25; }
    .chat-footer input { flex: 1; background: transparent; border: none; color: #fff; outline: none; }
</style>

<div class="chat-btn" onclick="toggleChat()" style="position:fixed; bottom:30px; right:30px; background:#FFB800; color:#222831; width:60px; height:60px; border-radius:50%; display:flex; justify-content:center; align-items:center; cursor:pointer; z-index:9999;">
    <i class="fas fa-comment-dots"></i>
    <?php if(
        isset($unreadChatCount) && $unreadChatCount > 0
    ): ?>
        <span id="chatBadge" class="chat-badge"><?= $unreadChatCount ?></span>
    <?php endif; ?>
</div>
<div id="chatWindow" style="display:none; position:fixed; bottom:100px; right:30px; width:320px; height:420px; background:#222831; border:2px solid #FFB800; border-radius:15px; flex-direction:column; z-index:9999; overflow:hidden;">
    <div style="background:#FFB800; color:#000; padding:12px; font-weight:bold; display:flex; justify-content:space-between;"><span>Support Chat</span><span onclick="toggleChat()" style="cursor:pointer">&times;</span></div>
    <div id="chat-msgs" style="flex:1; padding:15px; overflow-y:auto; display:flex; flex-direction:column; gap:10px; background:rgba(0,0,0,0.1);"></div>
    <div style="display:flex; padding:12px; border-top:1px solid #444;">
        <input type="text" id="chatInput" placeholder="Type a message..." style="flex:1; background:transparent; border:none; color:#fff; outline:none;">
        <button onclick="sendChat()" style="background:none; border:none; color:#FFB800; cursor:pointer;"><i class="fas fa-paper-plane"></i></button>
    </div>
</div>

<script>
let targetId = 0;
const currentUserId = <?= intval($user['id']) ?>;
// if the url provides a private staff link, use it
const urlParams = new URLSearchParams(window.location.search);
const linkTarget = Number(urlParams.get('chat_with') || 0);
if (linkTarget > 0) targetId = linkTarget;

function toggleChat() {
  const win = document.getElementById('chatWindow');
  win.style.display = (win.style.display === 'flex') ? 'none' : 'flex';
  if(win.style.display === 'flex') loadMsgs();
}
function loadMsgs() {
  fetch(`chat_handler.php?fetch_msg=1&receiver_id=${targetId}`).then(r => r.text()).then(html => {
    const box = document.getElementById('chat-msgs');
    box.innerHTML = html;
    box.scrollTop = box.scrollHeight;
    updateChatBadge();
  });
}

function updateChatBadge() {
  fetch('chat_handler.php?unread_count=1')
    .then(r => r.text())
    .then(cnt => {
      const badge = document.getElementById('chatBadge');
      if (!badge) return;
      const n = Number(cnt);
      if (n > 0) {
        badge.textContent = n;
        badge.style.display = 'inline-block';
      } else {
        badge.style.display = 'none';
      }
    });
}
function sendChat() {
  const input = document.getElementById('chatInput');
  if(!input.value.trim()) return;
  // ensure assignment check then send
  fetch(`chat_handler.php?get_assignment=1&user_id=${currentUserId}`).then(r=>r.text()).then(t => {
    const assigned = Number(t) || 0;
    const fd = new FormData();
    fd.append('send_msg', 1);
    fd.append('message', input.value);
    fd.append('receiver_id', assigned || targetId || 0);
    fetch('chat_handler.php', { method: 'POST', body: fd }).then(() => { input.value = ''; loadMsgs(); });
  });
}
setInterval(() => { if(document.getElementById('chatWindow').style.display === 'flex') loadMsgs(); updateChatBadge(); }, 3000);
</script>

<script>
// Auto-hide success message after 5 seconds
const successMsg = document.getElementById('success-message');
if (successMsg) {
    setTimeout(() => {
        successMsg.style.opacity = '0';
        successMsg.style.pointerEvents = 'none';
    }, 5000);
}

// Carousel animation
let index = 0;
const track = document.getElementById('carouselTrack');
const total = track.children.length;

setInterval(() => {
  index = (index + 1) % total;
  track.style.transform = `translateX(-${index * 100}%)`;
}, 3000);
</script>
<script>
// Move chat and profile overlays to document.body to ensure fixed positioning works reliably
function ensureFixed(id) {
  try {
    const el = document.getElementById(id);
    if (!el) return;
    if (el.parentElement !== document.body) document.body.appendChild(el);
    el.style.position = 'fixed';
    el.style.zIndex = 99999;
  } catch(e){console.warn('ensureFixed error', id, e);}
}
document.addEventListener('DOMContentLoaded', function(){
  ensureFixed('profileOverlay');
  ensureFixed('chatWindow');
});
</script>
<script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/js/bootstrap.bundle.min.js"></script>
</body>
</html>