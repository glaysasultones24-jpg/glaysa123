<?php
// Returns available/booked slots for a given date and service type.
date_default_timezone_set('Asia/Manila');
session_start();
include "db.php";
include "service_schedules.php";

header('Content-Type: application/json');

if (!isset($_GET['date'])) {
    echo json_encode(['error' => 'Missing date']);
    exit;
}

$date = $_GET['date'];
$exclude = isset($_GET['exclude_id']) && is_numeric($_GET['exclude_id']) ? intval($_GET['exclude_id']) : 0;
$type = isset($_GET['type']) ? trim($_GET['type']) : '';
$baptism_type = isset($_GET['baptism']) ? trim($_GET['baptism']) : null;

// Get fixed schedule times for the service (if defined)
$times = [];
if ($type) {
    $times = getTimeSlots($type, $baptism_type, $date);
}

// Find booked times on that date (excluding a specific appointment id if provided)
$date_start = $date . ' 00:00:00';
$date_end = $date . ' 23:59:59';

if ($exclude) {
    if ($type) {
        $stmt = $conn->prepare("SELECT appointment_date FROM appointments WHERE appointment_date BETWEEN ? AND ? AND id != ? AND type = ? AND is_deleted = 0");
        $stmt->bind_param('ssis', $date_start, $date_end, $exclude, $type);
    } else {
        $stmt = $conn->prepare("SELECT appointment_date FROM appointments WHERE appointment_date BETWEEN ? AND ? AND id != ? AND is_deleted = 0");
        $stmt->bind_param('ssi', $date_start, $date_end, $exclude);
    }
} else {
    if ($type) {
        $stmt = $conn->prepare("SELECT appointment_date FROM appointments WHERE appointment_date BETWEEN ? AND ? AND type = ? AND is_deleted = 0");
        $stmt->bind_param('sss', $date_start, $date_end, $type);
    } else {
        $stmt = $conn->prepare("SELECT appointment_date FROM appointments WHERE appointment_date BETWEEN ? AND ? AND is_deleted = 0");
        $stmt->bind_param('ss', $date_start, $date_end);
    }
}

$stmt->execute();
$res = $stmt->get_result();
$booked = [];
while($r = $res->fetch_assoc()) {
    $booked[] = substr($r['appointment_date'], 11, 5);
}
$stmt->close();

// Additionally return available_slots rows for services that use slot pool
$slotRows = [];
$slotStmt = $conn->prepare("SELECT s.id, s.slot_datetime, s.is_booked FROM available_slots s JOIN slot_services ss ON ss.slot_id = s.id WHERE ss.service_type = ? ORDER BY s.slot_datetime ASC");
if ($slotStmt) {
    $slotStmt->bind_param('s', $type);
    $slotStmt->execute();
    $sr = $slotStmt->get_result();
    while($row = $sr->fetch_assoc()) {
        // only include slots on the requested date
        if (substr($row['slot_datetime'],0,10) === $date) {
            $slotRows[] = [
                'id' => intval($row['id']),
                'slot_datetime' => $row['slot_datetime'],
                'is_booked' => intval($row['is_booked']) ? true : false
            ];
        }
    }
    $slotStmt->close();
}

echo json_encode(['bookedSlots' => array_values(array_unique($booked)), 'times' => $times, 'slotRows' => $slotRows]);
exit;

?>
