<?php
session_start();
include "db.php";
// scheduling helpers (fixed schedules, slot availability)
include "service_schedules.php";

if (!isset($_SESSION['user']) || $_SESSION['user']['role'] !== 'user') {
    header("Location: index.php");
    exit;
}

$user = $_SESSION['user'];

// Get appointment ID from query param (support both id and appointment_id for compatibility)
$appointment_id = null;
if (isset($_GET['id']) && is_numeric($_GET['id'])) {
    $appointment_id = intval($_GET['id']);
} elseif (isset($_GET['appointment_id']) && is_numeric($_GET['appointment_id'])) {
    $appointment_id = intval($_GET['appointment_id']);
}
if (!$appointment_id) {
    die("Invalid appointment ID.");
}

// Fetch the appointment and verify ownership
$stmt = $conn->prepare("SELECT * FROM appointments WHERE id = ? AND user_id = ?");
$stmt->bind_param("ii", $appointment_id, $user['id']);
$stmt->execute();
$result = $stmt->get_result();

if ($result->num_rows === 0) {
    die("Appointment not found or you don't have permission.");
}

$appointment = $result->fetch_assoc();

// Function to fetch booked slots on a date (exclude current appointment)
// determine service type/baptism subtype for current appointment
$serviceType = $appointment['type'] ?? '';
$baptismType = null;
if (stripos($serviceType, 'Baptism') !== false) {
    // either "Regular Baptism" or "Special Baptism" stored in DB
    $baptismType = stripos($serviceType, 'Regular') !== false ? 'Regular' : 'Special';
    $serviceType = 'Baptism';
}

// helper that returns booked slots for a given date AND SERVICE, excluding current appt
function getBookedSlots($conn, $date, $serviceType, $baptismType = null, $exclude_appointment_id = null) {
    $date_start = $date . ' 00:00:00';
    $date_end = $date . ' 23:59:59';

    // restrict to service type (and baptism type when applicable)
    if ($exclude_appointment_id) {
        $sql = "SELECT TIME(appointment_date) as time FROM appointments WHERE appointment_date BETWEEN ? AND ? AND id != ? AND type = ?";
        $stmt = $conn->prepare($sql);
        $stmt->bind_param("ssis", $date_start, $date_end, $exclude_appointment_id, $serviceType);
    } else {
        $sql = "SELECT TIME(appointment_date) as time FROM appointments WHERE appointment_date BETWEEN ? AND ? AND type = ?";
        $stmt = $conn->prepare($sql);
        $stmt->bind_param("sss", $date_start, $date_end, $serviceType);
    }

    $stmt->execute();
    $result = $stmt->get_result();
    $booked_slots = [];
    while ($row = $result->fetch_assoc()) {
        $booked_slots[] = substr($row['time'], 0, 5); // "HH:MM"
    }
    return $booked_slots;
}

// Define available time slots (change these as needed)
// establish available slots based on fixed schedule for current appointment
$available_slots = getTimeSlots($serviceType, $baptismType, $current_date ?? null);

$error = '';
$success = '';

// Handle form submission
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $type = trim($_POST['type'] ?? '');
    $date = $_POST['date'] ?? '';
    $time = $_POST['time'] ?? '';

    if (!$type || !$date || !$time) {
        $error = "Please fill all fields.";
    } else {
        $selected_datetime = date("Y-m-d H:i:s", strtotime("$date $time"));
        $now = new DateTime();
        $selected_dt_obj = new DateTime($selected_datetime);

        if ($selected_dt_obj < $now) {
            $error = "Selected date/time must be in the future.";
        } else {
            // if user changed the service type, compute new service/baptism values for validation
            $checkService = $type;
            $checkBaptism = null;
            if (stripos($checkService, 'Baptism') !== false) {
                $checkBaptism = stripos($checkService, 'Regular') !== false ? 'Regular' : 'Special';
                $checkService = 'Baptism';
            }
            $booked_slots = getBookedSlots($conn, $date, $checkService, $checkBaptism, $appointment_id);
            if (in_array($time, $booked_slots)) {
                $error = "Selected time slot is no longer available. Please choose another.";
            } else {
                // Attempt to find a matching pool slot in `available_slots` for this service & datetime
                $target_slot_id = 0;
                $slot_datetime = $selected_datetime; // 'YYYY-MM-DD HH:MM:SS'

                // Determine API service name for slot_services lookup
                $lookupService = $type;
                if (stripos($lookupService, 'Baptism') !== false) $lookupService = 'Baptism';

                $stmtSlotFind = $conn->prepare("SELECT s.id, s.is_booked FROM available_slots s JOIN slot_services ss ON ss.slot_id = s.id WHERE s.slot_datetime = ? AND ss.service_type = ? LIMIT 1");
                if ($stmtSlotFind) {
                    $stmtSlotFind->bind_param('ss', $slot_datetime, $lookupService);
                    $stmtSlotFind->execute();
                    $resSlot = $stmtSlotFind->get_result();
                    if ($rowSlot = $resSlot->fetch_assoc()) {
                        $target_slot_id = intval($rowSlot['id']);
                        $slot_is_booked = intval($rowSlot['is_booked']);
                    }
                    $stmtSlotFind->close();
                }

                // If a pool slot exists, perform transactional swap (free previous, assign new)
                if ($target_slot_id) {
                    $conn->begin_transaction();
                    try {
                        // Lock appointment row
                        $stmtLock = $conn->prepare("SELECT assigned_slot, user_id FROM appointments WHERE id = ? FOR UPDATE");
                        $stmtLock->bind_param('i', $appointment_id);
                        $stmtLock->execute();
                        $stmtLock->bind_result($prev_assigned_slot, $appt_user_id);
                        $stmtLock->fetch();
                        $stmtLock->close();

                        if ($appt_user_id != $user['id']) throw new Exception('Permission error.');

                        // Lock target slot
                        $stmtLockSlot = $conn->prepare("SELECT is_booked FROM available_slots WHERE id = ? FOR UPDATE");
                        $stmtLockSlot->bind_param('i', $target_slot_id);
                        $stmtLockSlot->execute();
                        $stmtLockSlot->bind_result($cur_is_booked);
                        if (!$stmtLockSlot->fetch()) {
                            $stmtLockSlot->close();
                            throw new Exception('Selected slot not found.');
                        }
                        $stmtLockSlot->close();

                        if (intval($cur_is_booked) === 1 && intval($prev_assigned_slot) !== $target_slot_id) {
                            throw new Exception('Selected slot is already booked.');
                        }

                        // Free previous slot if exists and different
                        if (!empty($prev_assigned_slot) && intval($prev_assigned_slot) !== $target_slot_id) {
                            $stmtFree = $conn->prepare("UPDATE available_slots SET is_booked = 0 WHERE id = ?");
                            $stmtFree->bind_param('i', $prev_assigned_slot);
                            $stmtFree->execute();
                            $stmtFree->close();
                        }

                        // Update appointment date and assigned_slot
                        $stmtUpdateAppt = $conn->prepare("UPDATE appointments SET type = ?, appointment_date = ?, approved = NULL, assigned_slot = ? WHERE id = ? AND user_id = ?");
                        $stmtUpdateAppt->bind_param('ssiii', $type, $selected_datetime, $target_slot_id, $appointment_id, $user['id']);
                        if (!$stmtUpdateAppt->execute() || $stmtUpdateAppt->affected_rows === 0) {
                            $stmtUpdateAppt->close();
                            throw new Exception('Failed to update appointment with slot.');
                        }
                        $stmtUpdateAppt->close();

                        // Mark new slot as booked
                        $stmtBook = $conn->prepare("UPDATE available_slots SET is_booked = 1 WHERE id = ?");
                        $stmtBook->bind_param('i', $target_slot_id);
                        $stmtBook->execute();
                        $stmtBook->close();

                        // Log history
                        $action_desc = "Updated appointment: type changed to '$type', date/time changed to '$selected_datetime' (slot id {$target_slot_id})";
                        $log_stmt = $conn->prepare("INSERT INTO appointment_history (appointment_id, user_id, action) VALUES (?, ?, ?)");
                        $log_stmt->bind_param("iis", $appointment_id, $user['id'], $action_desc);
                        $log_stmt->execute();
                        $log_stmt->close();

                        $conn->commit();
                        $_SESSION['success'] = "Appointment updated successfully!";
                        header("Location: dashboard.php");
                        exit;
                    } catch (Exception $e) {
                        $conn->rollback();
                        $error = "Failed to assign slot: " . $e->getMessage();
                    }
                } else {
                    // No pool slot: free previous assigned_slot (if any), then update appointment_date and clear assigned_slot
                    $conn->begin_transaction();
                    try {
                        // Lock appointment row
                        $stmtLock = $conn->prepare("SELECT assigned_slot, user_id FROM appointments WHERE id = ? FOR UPDATE");
                        $stmtLock->bind_param('i', $appointment_id);
                        $stmtLock->execute();
                        $stmtLock->bind_result($prev_assigned_slot, $appt_user_id);
                        $stmtLock->fetch();
                        $stmtLock->close();

                        if ($appt_user_id != $user['id']) throw new Exception('Permission error.');

                        if (!empty($prev_assigned_slot)) {
                            $stmtFree = $conn->prepare("UPDATE available_slots SET is_booked = 0 WHERE id = ?");
                            $stmtFree->bind_param('i', $prev_assigned_slot);
                            $stmtFree->execute();
                            $stmtFree->close();
                        }

                        $stmtUpdate = $conn->prepare("UPDATE appointments SET type = ?, appointment_date = ?, approved = NULL, assigned_slot = NULL WHERE id = ? AND user_id = ?");
                        $stmtUpdate->bind_param('ssii', $type, $selected_datetime, $appointment_id, $user['id']);
                        if (!$stmtUpdate->execute()) {
                            $stmtUpdate->close();
                            throw new Exception('Failed to update appointment.');
                        }
                        $stmtUpdate->close();

                        $action_desc = "Updated appointment: type changed to '$type', date/time changed to '$selected_datetime'";
                        $log_stmt = $conn->prepare("INSERT INTO appointment_history (appointment_id, user_id, action) VALUES (?, ?, ?)");
                        $log_stmt->bind_param("iis", $appointment_id, $user['id'], $action_desc);
                        $log_stmt->execute();
                        $log_stmt->close();

                        $conn->commit();
                        $_SESSION['success'] = "Appointment updated successfully!";
                        header("Location: dashboard.php");
                        exit;
                    } catch (Exception $e) {
                        $conn->rollback();
                        $error = "Failed to update appointment: " . $e->getMessage();
                    }
                }
            }
        }
    }
}

$current_date = date("Y-m-d", strtotime($appointment['appointment_date']));
$current_time = date("H:i", strtotime($appointment['appointment_date']));
$booked_slots = getBookedSlots($conn, $current_date, $serviceType, $baptismType, $appointment_id);
?>

<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8" />

    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.4.0/css/all.min.css">
    <title>Edit Appointment</title>
    <style>
     /* ===== BODY & CONTAINER ===== */
body {
    background: url("../image/st therese.jpg") no-repeat center center fixed;
    background-size: cover;
    color: #DFD0B8;
    font-family: 'Segoe UI', Tahoma, Geneva, Verdana, sans-serif;
    margin: 0; 
    padding: 0;
}

.container {
    max-width: 650px;
    margin: 40px auto;
    background: rgba(57, 62, 70, 0.95);
    padding: 30px 25px;
    border-radius: 12px;
    box-shadow: 0 0 25px rgba(0,0,0,0.4);
}

h2 {
    margin-top: 0;
    margin-bottom: 25px;
    color: #DFD0B8;
    text-align: center;
    font-size: 20px;
}

/* ===== FORM ELEMENTS ===== */
label {
    display: block;
    margin-bottom: 8px;
    font-weight: 600;
}

input[type="date"],
select {
    width: 100%;
    padding: 12px 15px;
    margin-bottom: 20px;
    border: none;
    border-radius: 8px;
    background-color: #222831;
    color: #DFD0B8;
    font-size: 16px;
}

select option {
    background-color: #222831;
    color: #DFD0B8;
}

/* ===== BUTTON ===== */
button {
    background-color: #1aa4db;
    color: #e3e6e7;
    border: none;
    padding: 14px 25px;
    border-radius: 8px;
    font-size: 16px;
    font-weight: 700;
    cursor: pointer;
    width: 100%;
    transition: background-color 0.3s ease;
}

button:hover {
    background-color: #b4a393;
}

/* ===== MESSAGES ===== */
.message {
    text-align: center;
    margin-bottom: 20px;
    padding: 14px;
    border-radius: 8px;
    font-weight: bold;
}
.error { background-color: #EF476F; color: #fff; }
.success { background-color: #06D6A0; color: #222831; }

/* ===== BACK LINK ===== */
.back-link {
    margin-top: 15px;
    text-align: center;
}
.back-link a {
    color: #948979;
    text-decoration: none;
    font-weight: 600;
}
.back-link a:hover { text-decoration: underline; }

/* ===== SLOT LABELS ===== */
.slots-list {
    display: flex;
    flex-wrap: wrap;
    gap: 12px;
    margin-bottom: 25px;
}
.slot-option { flex: 1 1 30%; }
.slot-option input[type="radio"] { display: none; }
.slot-label {
    display: block;
    padding: 14px 18px;
    background-color: #222831;
    border-radius: 8px;
    text-align: center;
    font-weight: 600;
    cursor: pointer;
    color: #DFD0B8;
    user-select: none;
    transition: all 0.25s ease;
    border: 2px solid transparent;
}
.slot-option input[type="radio"]:checked + .slot-label {
    background-color: #06D6A0;
    color: #222831;
    border-color: #06D6A0;
}
.slot-label.disabled {
    background-color: #444c55;
    color: #7a7a7a;
    cursor: not-allowed;
    border-color: transparent;
}

/* ===== CALENDAR ===== */
.calendar-container {
    background: #393E46;
    border-radius: 12px;
    padding: 25px;
    margin: 25px 0;
    border: 1px solid #948979;
}

.calendar-header {
    display: flex;
    justify-content: space-between;
    align-items: center;
    margin-bottom: 20px;
}
.calendar-header h3 {
    margin: 0;
    font-size: 20px;
    font-weight: 700;
    color: #DFD0B8;
}
/* ===== PROFESSIONAL CALENDAR NAV ===== */
.calendar-nav {
    display: flex;
    justify-content: flex-end;
    gap: 10px;
}

.calendar-nav button {
    background-color: #1aa4db;  /* Primary blue */
    color: #fff;
    border: none;
    padding: 8px 14px;
    border-radius: 6px;
    font-weight: 600;
    font-size: 14px;
    cursor: pointer;
    transition: all 0.25s ease-in-out;
    display: flex;
    align-items: center;
    gap: 6px;
}

.calendar-nav button:hover {
    background-color: #0b7bbd;  /* Darker blue on hover */
    transform: translateY(-2px);
}

.calendar-nav button:active {
    background-color: #094d70; /* Even darker for click */
    transform: translateY(0);
}

.calendar-nav button i {
    font-size: 14px;
}

/* optional: remove default focus outline */
.calendar-nav button:focus {
    outline: none;
    box-shadow: 0 0 5px rgba(255,255,255,0.5);
}

.calendar-grid {
    display: grid;
    grid-template-columns: repeat(7, 1fr);
    gap: 12px;
    margin-top: 10px;
}
.weekday-header {
    background: #222831;
    color: #DFD0B8;
    padding: 12px 0;
    text-align: center;
    font-weight: bold;
    font-size: 16px;
    border-radius: 6px;
    border: 1px solid #948979;
}

.calendar-day {
    min-height: 120px;
    border-radius: 8px;
    border: 2px solid #948979;
    cursor: pointer;
    transition: all 0.3s ease;
    display: flex;
    flex-direction: column;
    justify-content: center;
    align-items: center;
    font-weight: bold;
    font-size: 10px;
    color: #DFD0B8;
    background-color: #222831;
}
.calendar-day.available { background-color: #4CAF50; color: #fff; border-color: #45a049; }
.calendar-day.available:hover { background-color: #06D6A0; color: #222831; }
.calendar-day.selected { background-color: #FFB800; color: #000; border-color: #FFA500; box-shadow: 0 0 10px rgba(255,184,0,0.5);}
.calendar-day.unavailable { background-color: #CCCCCC; color: #666; border-color: #999; cursor: not-allowed; opacity: 0.6; }
.calendar-day.empty { background: transparent; border: none; cursor: default; }

.calendar-day-number { font-weight: bold; font-size: 20px; }
.calendar-day-status { font-size: 14px; opacity: 0.9; margin-top: 6px; }

/* ===== SLOTS DISPLAY ===== */
.slots-container {
    background: #222831;
    padding: 22px;
    border-radius: 8px;
    margin-top: 20px;
}
.slots-header {
    color: #DFD0B8;
    font-weight: bold;
    margin-bottom: 15px;
    font-size: 10px;
}
.time-slots {
    display: grid;
    grid-template-columns: repeat(auto-fit, minmax(130px, 1fr));
    gap: 12px;
}
.time-slot {
    padding: 14px;
    border-radius: 8px;
    text-align: center;
    cursor: pointer;
    transition: all 0.3s ease;
    font-weight: bold;
    border: 2px solid transparent;
}
.time-slot.available { background-color: #4CAF50; color: #fff; }
.time-slot.available:hover { background-color: #06D6A0; color: #222831; }
.time-slot.selected { background-color: #b46b26; color: #000; border-color: #FFA500; box-shadow: 0 0 10px rgba(255,184,0,0.5); }
.time-slot.booked { background-color: #CCCCCC; color: #666; cursor: not-allowed; opacity: 0.6; }

/* ===== FOOTER ===== */
.footer-title { font-size: 11px; color: #aaa; margin-bottom: 4px; letter-spacing: 1px; text-transform: uppercase; }
.developer-footer { background: rgba(0,0,0,0.7); border-top: 1px solid rgba(255,255,255,0.15); padding: 6px 10px; text-align: center; font-size: 11px; }
.developer-carousel { overflow: hidden; position: relative; height: 18px; }
.carousel-container { display: flex; transition: transform 0.5s ease; }
.carousel-slide { min-width: 100%; text-align: center; font-weight: 500; color: #f1f1f1; }
    </style>
</head>
<body>

<div class="container">
    <h2>Edit Appointment</h2>

    <?php if ($error): ?>
        <div class="message error"><?= htmlspecialchars($error) ?></div>
    <?php endif; ?>

    <?php if ($success): ?>
        <div class="message success"><?= htmlspecialchars($success) ?></div>
    <?php endif; ?>

    <form method="POST" id="editForm" action="">
        <label for="type">Appointment Type</label>
        <select name="type" id="type" required>
            <?php
            // full list mirrors service_prices and allows regular/special baptism variants
            $types = ['Wedding', 'Regular Baptism', 'Special Baptism', 'Blessing', 'Funeral', 'Certificate Requesting', 'Pre-Cana Seminar'];
            foreach ($types as $t):
                $selected = ($appointment['type'] === $t) ? 'selected' : '';
                echo "<option value=\"$t\" $selected>$t</option>";
            endforeach;
            ?>
        </select>

        <!-- calendar selector replaced the flat date/time inputs -->
        <div class="calendar-container" id="edit-calendar">
            <div class="calendar-header">
                <h3 id="calendar-title">Select Date &amp; Time</h3>
                <div class="calendar-nav">
    <button type="button" id="prev-month">
        <i class="fa fa-chevron-left"></i> Prev
    </button>
    <button type="button" id="next-month">
        Next <i class="fa fa-chevron-right"></i>
    </button>
</div>
            </div>
            <div class="calendar-grid" id="calendar-grid"></div>
            <div id="slots-display"></div>
        </div>

        <!-- preserve hidden inputs for server processing -->
        <input type="hidden" name="date" id="date_input" value="<?= htmlspecialchars($current_date) ?>">
        <input type="hidden" name="time" id="time_input" value="<?= htmlspecialchars($current_time) ?>">

        <button type="submit">Update Appointment</button>
    </form>

    <div class="back-link">
        <a href="dashboard.php">← Back to Dashboard</a>
    </div>
</div>

<!-- calendar widget behavior for edit page -->
<script>
let currentMonth = new Date();
currentMonth.setDate(1); // first day of current month
let selectedDate = "<?= $current_date ?>";
let selectedTime = "<?= $current_time ?>";
// convert appointment type to calendar API service parameter
// return api parameters based on selected appointment type string
function getApiParams() {
    const raw = document.getElementById('type').value;
    console.log("Selected appointment type:", raw);

    let apiService = raw;
    let baptismType = null;

    if (raw.indexOf('Baptism') !== -1) {
        apiService = 'Baptism';
        baptismType = raw.indexOf('Regular') !== -1 ? 'Regular' : 'Special';
    }

    console.log("Sending to API:", apiService, baptismType);

    return { apiService, baptismType };
}

function updateCalendar() {
    const year = currentMonth.getFullYear();
    const month = String(currentMonth.getMonth() + 1).padStart(2, '0');
    const monthStr = `${year}-${month}`;

    document.getElementById('calendar-title').textContent =
        `${currentMonth.toLocaleString('default', { month: 'long', year: 'numeric' })}`;

    const params = getApiParams();
    let url = `calendar_api.php?action=get_month_availability&service=${encodeURIComponent(params.apiService)}&month=${monthStr}`;
    if (params.baptismType) url += `&baptism_type=${encodeURIComponent(params.baptismType)}`;
    fetch(url)
    .then(r => r.json())
    .then(data => {
        console.log("Calendar API response:", data);
        if (!data.success) {
            console.error("API error:", data);
            return;
        }
        renderCalendar(data.calendar);
    })
    .catch(err => console.error('Error loading calendar:', err));
}

function renderCalendar(calendarData) {
    console.log("Calendar data received:", calendarData);
    const grid = document.getElementById('calendar-grid');
    grid.innerHTML = '';
    const weekdays = ['Sun','Mon','Tue','Wed','Thu','Fri','Sat'];
    weekdays.forEach(day => {
        const header = document.createElement('div');
        header.className = 'weekday-header';
        header.textContent = day;
        grid.appendChild(header);
    });
    const firstDay = new Date(currentMonth.getFullYear(), currentMonth.getMonth(), 1);
    for (let i=0;i<firstDay.getDay();i++){
        const empty = document.createElement('div');
        empty.className='calendar-day empty';
        grid.appendChild(empty);
    }
    Object.values(calendarData).forEach(dayData => {
        const dayEl = document.createElement('div');
        dayEl.className = `calendar-day ${dayData.available ? 'available' : 'unavailable'}`;
        let content = `<div class="calendar-day-number">${dayData.day}</div>`;
        if(dayData.available){
            content += `<div class="calendar-day-status">${dayData.availableCount}/${dayData.totalSlots} slots</div>`;
        } else if(dayData.reason){
            content += `<div class="day-reason">${dayData.reason}</div>`;
        }
        dayEl.innerHTML = content;
        if(dayData.available){
            dayEl.onclick = () => selectDate(dayData.date, dayData.slots);
            // automatically select if this matches current appointment date
            if (dayData.date === selectedDate) {
                selectDate(dayData.date, dayData.slots);
            }
        }
        grid.appendChild(dayEl);
    });
}

function selectDate(dateStr, slots) {
    selectedDate = dateStr;
    document.getElementById('date_input').value = dateStr;

    // Remove 'selected' class from any previously selected day
    document.querySelectorAll('.calendar-day.selected').forEach(el => el.classList.remove('selected'));

    // Add 'selected' class to the clicked date
    const dayEl = document.querySelector(`.calendar-day-number`).closest('.calendar-day');
    document.querySelectorAll('.calendar-day').forEach(day => {
        if(day.querySelector('.calendar-day-number') && day.querySelector('.calendar-day-number').textContent == new Date(dateStr).getDate()){
            day.classList.add('selected');
        }
    });

    // Show available time slots
    displaySlots(slots);
}

function displaySlots(slots) {
    const display = document.getElementById('slots-display');
    if(slots.length===0){
        display.innerHTML = '<div class="no-slots-message">No slots available for selected date</div>';
        return;
    }
    let html = '<div class="slots-container">';
    html += `<div class="slots-header">Available Times for ${selectedDate}</div>`;
    html += '<div class="time-slots">';
    slots.forEach(slot => {
        const isBooked = slot.isBooked;
        html += `<div class="time-slot ${isBooked ? 'booked' : 'available'} ${slot.time === selectedTime ? 'selected' : ''}" 
    ${!isBooked ? `onclick="selectTime('${slot.time}')"` : ''} 
    title="${slot.time}">${slot.time}</div>`;
    });
    html += '</div></div>';
    display.innerHTML = html;
}

function selectTime(time){
    selectedTime = time;
    document.getElementById('time_input').value = time;
    // re-render slots to update selected state
    const params2 = getApiParams();
    let url2 = `calendar_api.php?action=get_day_slots&service=${encodeURIComponent(params2.apiService)}&date=${selectedDate}`;
    if (params2.baptismType) url2 += `&baptism_type=${encodeURIComponent(params2.baptismType)}`;
    fetch(url2)
        .then(r=>r.json()).then(data=>displaySlots(data.slots));
}

document.getElementById('prev-month').onclick = () => { currentMonth.setMonth(currentMonth.getMonth()-1); updateCalendar(); };
document.getElementById('next-month').onclick = () => { currentMonth.setMonth(currentMonth.getMonth()+1); updateCalendar(); };

// update calendar when user changes service type
document.getElementById('type').addEventListener('change', () => {
    // reset selected date/time
    currentMonth = new Date();
    selectedDate = null;
    selectedTime = null;
    document.getElementById('date_input').value = '';
    document.getElementById('time_input').value = '';
    updateCalendar();
});

// initialise calendar and preselect existing appointment
updateCalendar();
// when month data loaded later we will highlight selected date/time only if matching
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
</script>

</body>
</html>
