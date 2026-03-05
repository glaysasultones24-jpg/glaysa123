<?php
session_start();
include "db.php";

if (!isset($_SESSION['user'])) {
    header('Location: login.php');
    exit;
}
// Dashboard URL
$dashboard_url = 'staff_dashboard.php';
if (isset($_SESSION['role']) && $_SESSION['role'] === 'admin') {
    $dashboard_url = 'admin_dashboard.php';
}

// Appointment ID from GET or session
$appointment_id = intval($_GET['appointment_id'] ?? 0);
if ($appointment_id <= 0 && isset($_SESSION['last_appointment_id'])) {
    $appointment_id = intval($_SESSION['last_appointment_id']);
}

if ($appointment_id <= 0) {
    echo "<h2>Receipt: appointment id missing</h2><p>No appointment id provided. Please contact support.</p>";
    exit;
}

// Fetch appointment
$stmt = $conn->prepare("
    SELECT a.*, u.name AS owner_name, u.email AS owner_email,
           COALESCE(a.created_at, a.appointment_date) AS booked_time
    FROM appointments a
    LEFT JOIN users u ON a.user_id = u.id
    WHERE a.id = ? AND a.is_deleted = 0
    LIMIT 1
");

if (!$stmt) {
    echo "Database error preparing statement: " . htmlspecialchars($conn->error);
    exit;
}
$stmt->bind_param("i", $appointment_id);
$stmt->execute();
$res = $stmt->get_result();
$appt = $res->fetch_assoc();
$stmt->close();

if (!$appt) {
    echo "<h2>Appointment not found</h2><p>No appointment found with id: <strong>" . htmlspecialchars($appointment_id) . "</strong>.</p>";
    exit;
}

// Check ownership
$currentUserId = intval($_SESSION['user']['id']);
if ($appt['user_id'] != $currentUserId) {
    echo "<h2>Permission denied</h2><p>You do not have permission to view this receipt.</p>";
    exit;
}

// Prices & payment
$price = floatval($appt['price']);
$downpayment = round($price / 2, 2);
$formattedTotal = number_format($price, 2);
$formattedDown = number_format($downpayment, 2);
$apptDate = $appt['appointment_date'] ?: 'TBA';
$bookedTime = isset($appt['booked_time']) && $appt['booked_time'] ? date('M d, Y \a\t g:i A', strtotime($appt['booked_time'])) : 'Unknown';
$service = htmlspecialchars($appt['type']);
$apptNumber = intval($appt['id']);
$ownerName = htmlspecialchars($appt['owner_name'] ?? ($_SESSION['user']['name'] ?? 'User'));
$ownerEmail = htmlspecialchars($appt['owner_email'] ?? ($_SESSION['user']['email'] ?? ''));
$feedbackAlreadySubmitted = intval($appt['survey_submitted'] ?? 0);

// Online payment & transaction info
$onlinePaymentEnabled = intval(getSetting($conn, 'online_payment_enabled', '0'));
$paidSoFar = getTransactionSum($conn, $apptNumber); 
$isFullyPaid = ($paidSoFar >= ($price - 0.001));

$downpaymentTarget = round($price / 2, 2); 
$remaining = max(0, round($downpaymentTarget - $paidSoFar, 2));

// Payment status
$stmtCnt = $conn->prepare("SELECT COUNT(*) FROM transactions WHERE appointment_id = ? AND status = 'pending'");
if ($stmtCnt) {
    $stmtCnt->bind_param("i", $apptNumber);
    $stmtCnt->execute();
    $stmtCnt->bind_result($pendingCount);
    $stmtCnt->fetch();
    $stmtCnt->close();
} else $pendingCount = 0;

if ($isFullyPaid) $paymentStatus = 'Paid';
elseif ($pendingCount > 0) $paymentStatus = 'Pending Verification';
elseif ($paidSoFar >= ($price/2)) $paymentStatus = 'Half Paid';
else $paymentStatus = 'Not Paid';

// Last completed transaction
$lastCompletedTx = null;
$stmtC = $conn->prepare("SELECT id, appointment_id, user_id, amount, method, status, reference, created_at FROM transactions WHERE appointment_id = ? AND status = 'completed' ORDER BY created_at DESC LIMIT 1");
if ($stmtC) {
    $stmtC->bind_param("i", $apptNumber);
    $stmtC->execute();
    $resC = $stmtC->get_result();
    $lastCompletedTx = $resC->fetch_assoc();
    $stmtC->close();
}

// OR Number
$orNumber = '';
if ($lastCompletedTx) {
    $dt = date('Ymd', strtotime($lastCompletedTx['created_at']));
    $orNumber = sprintf('OR-%s-%04d', $dt, intval($lastCompletedTx['id']));
}

// Feedback redirect counter
if (!isset($_SESSION['feedback_redirect_count'])) $_SESSION['feedback_redirect_count'] = 0;
$redirectCount = $_SESSION['feedback_redirect_count'];
if (isset($_GET['from_feedback']) && $_GET['from_feedback'] == '1') {
    $_SESSION['feedback_redirect_count']++;
    $redirectCount = $_SESSION['feedback_redirect_count'];
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<title><?php if ($isFullyPaid) echo 'Official Receipt'; else echo 'Payment Reminder'; ?> — Appointment #<?= $apptNumber ?></title>
<link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/css/bootstrap.min.css" rel="stylesheet">
<style>
body {
    font-family: 'Segoe UI', Tahoma, Geneva, Verdana, sans-serif;
    background: url("../image/st therese.jpg") no-repeat center center fixed;
    background-size: cover;
    color: #fff;
    margin: 0; padding: 20px;
}
body::before {
    content: "";
    position: fixed; top: 0; left: 0;
    width: 100%; height: 100%;
    background: url("../image/st therese.jpg") no-repeat center center fixed;
    background-size: cover;
    filter: blur(8px); z-index: -1;
    pointer-events: none; opacity: 0.9;
}
.container {
    max-width: 850px; margin: 40px auto;
    background: rgba(34,40,49,0.95); border-radius: 12px; padding: 35px;
    box-shadow: 0 16px 50px rgba(0,0,0,0.3); border-top: 8px solid #000;
    backdrop-filter: blur(10px); position: relative; z-index: 1;
}
.section {
    margin: 22px 0; padding: 20px 25px;
    background: rgba(45,52,61,0.8); border-radius: 10px;
    border-left: 6px solid #000; box-shadow: 0 4px 12px rgba(0,0,0,0.3);
}
.total { font-size: 19px; font-weight: 700; color: #fff; margin-top:8px; }
.note { color: #d0e6ff; font-size: 14px; line-height: 1.7; }
.paybox { display: flex; gap: 15px; margin-top: 25px; flex-wrap: wrap; justify-content: center; }
.btn { padding: 12px 22px; border-radius: 6px; border: none; cursor: pointer; font-weight: 600; transition: 0.2s; }
.btn-muted { background: #FFB800; color: #000; font-weight: 600; }
.btn-muted:hover { background: #e6a200; }
.modal-backdrop { z-index: 1040 !important; }
.modal { z-index: 1050 !important; pointer-events:auto; }
.modal-dialog { pointer-events:auto; }
</style>
</head>
<body>
<div class="container">
    <div class="header d-flex justify-content-between align-items-center mb-3">
        <div>
            <div class="title fs-4 fw-bold"><?php if ($isFullyPaid) echo 'Official Receipt'; else echo 'Payment Reminder'; ?></div>
            <div class="church fw-semibold" style="color:#dfd0b8;">St. Therese Church</div>
        </div>
        <div class="text-end">
            <div class="small">Issued to</div>
            <div><?= $ownerName ?></div>
            <div class="small"><?= $ownerEmail ?></div>
        </div>
    </div>

    <div style="display:flex;justify-content:flex-end; margin-bottom:12px;">
        <?php
        $statusColors = ['Paid'=>'#2ecc71','Half Paid'=>'#ffd37a','Pending Verification'=>'#f6c26b','Not Paid'=>'#888'];
        $textColors = ['Paid'=>'#012a13','Half Paid'=>'#3a2b00','Pending Verification'=>'#3a2b00','Not Paid'=>'#fff'];
        ?>
        <div style="background:<?= $statusColors[$paymentStatus] ?>;color:<?= $textColors[$paymentStatus] ?>;padding:8px 12px;border-radius:8px;font-weight:700;">
            Status: <?= $paymentStatus ?><?php if($paymentStatus=='Pending Verification') echo " ($pendingCount)"; ?>
        </div>
    </div>

    <div class="section" style="border-left:6px solid #000;">
        <div class="fw-bold text-warning mb-2">Appointment #<?= $apptNumber ?></div>
        <div><strong>Booked:</strong> <?= htmlspecialchars($bookedTime) ?></div>
        <div><strong>Scheduled:</strong> <?= htmlspecialchars($apptDate) ?></div>
        <div class="mt-2 pt-2 border-top border-secondary">
            <div><strong>Service:</strong> <?= $service ?></div>
            <div><strong>Details:</strong> <?= nl2br(htmlspecialchars($appt['reason'] ?? 'N/A')) ?></div>
        </div>
    </div>

    <div class="section">
        <div class="total">Total Fee: ₱<?= $formattedTotal ?></div>
        <div class="total">Downpayment (50%): ₱<?= $formattedDown ?></div>
        <div class="mt-2 pt-2 border-top border-dashed">
            <div><strong>Amount Paid:</strong> ₱<?= number_format($paidSoFar,2) ?></div>
            <div><strong>Remaining Balance:</strong> ₱<?= number_format($remaining,2) ?></div>
            <?php if ($lastCompletedTx): ?>
            <div><strong>Last Payment:</strong> ₱<?= number_format($lastCompletedTx['amount'],2) ?> — <?= htmlspecialchars($lastCompletedTx['method']) ?> — Ref: <?= htmlspecialchars($lastCompletedTx['reference']) ?></div>
            <?php endif; ?>
            <?php if ($orNumber): ?>
            <div class="text-success"><strong>Official Receipt No:</strong> <?= htmlspecialchars($orNumber) ?></div>
            <?php endif; ?>
        </div>
    </div>

    <div class="paybox">
        <button type="button" class="btn btn-muted" onclick="handleDashboardRedirect()">Back to Dashboard</button>
        <?php if ($remaining>0 && !$isFullyPaid && $pendingCount==0): ?>
            <button type="button" class="btn btn-warning" data-bs-toggle="modal" data-bs-target="#paymentOverlay" style="background:#FFB800;color:#000;">PAY ONLINE / CONFIRM</button>
        <?php elseif($pendingCount>0): ?>
            <div class="text-warning fw-bold p-2 border border-warning rounded">Verification Pending</div>
        <?php endif; ?>
        <a href="add_appointment.php?success=1&appointment_id=<?= $apptNumber ?>" class="btn btn-muted">Give Feedback</a>
    </div>
</div>

<!-- Payment Overlay Modal -->
<div class="modal fade" id="paymentOverlay" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog modal-lg modal-dialog-centered">
        <div class="modal-content text-white" style="background:#1a1a1a; border:2px solid #FFB800; border-radius:15px;">
            <div class="modal-header border-0 pb-0">
                <h5 class="modal-title text-warning">Secure Payment Portal</h5>
                <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal" aria-label="Close"></button>
            </div>
            <div class="modal-body">
                <div class="row g-4 align-items-start">
                    <div class="col-md-4 text-center">
                        <?php
                        $qrData = (isset($_SERVER['HTTPS']) ? 'https://' : 'http://') . $_SERVER['HTTP_HOST'] . rtrim(dirname($_SERVER['REQUEST_URI']), '/\\') . '/pay.php?appointment_id=' . $apptNumber . '&amount=' . $remaining;
                        ?>
                        <div class="p-3 bg-white rounded" style="display:inline-block;">
                            <img src="<?= $qrData ? 'https://api.qrserver.com/v1/create-qr-code/?size=250x250&data=' . urlencode($qrData) : '' ?>" style="width:200px;height:200px;">
                            <p class="mt-2 mb-0 fw-bold text-dark" style="font-size:13px;">SCAN TO PAY</p>
                        </div>
                    </div>
                    <div class="col-md-8">
                        <form method="post" action="pay.php">
                            <input type="hidden" name="appointment_id" value="<?= $apptNumber ?>">
                            <div class="mb-3">
                                <label class="small text-warning" for="paymentMethod">Payment Method</label>
                                <select name="method" id="paymentMethod" required class="form-select bg-dark text-white border-secondary">
                                    <option value="">Select Payment Method</option>
                                    <optgroup label="E-Wallet">
                                        <option value="E-Wallet - GCash">GCash</option>
                                        <option value="E-Wallet - Maya">Maya</option>
                                    </optgroup>
                                    <optgroup label="Bank Transfer">
                                        <option value="Bank - BDO">BDO</option>
                                        <option value="Bank - BPI">BPI</option>
                                        <option value="Bank - Metrobank">Metrobank</option>
                                        <option value="Bank - Landbank">Landbank</option>
                                    </optgroup>
                                    <optgroup label="Over the Counter">
                                        <option value="Over the Counter">Walk-in / Parish Office</option>
                                    </optgroup>
                                </select>
                            </div>
                            <div class="mb-3">
                                <label class="small text-warning" for="amountField">Amount Paid (₱)</label>
                                <input type="number" id="amountField" name="amount" step="0.01" class="form-control bg-dark text-white border-secondary" value="<?= $remaining ?>" required>
                            </div>
                            <div class="mb-3">
                                <label class="small text-warning" for="referenceField">Reference Number</label>
                                <input type="text" id="referenceField" name="reference" class="form-control bg-dark text-white border-secondary" placeholder="Enter reference number (GCash / Bank). Leave blank for walk-in">
                            </div>
                            <button type="submit" class="btn btn-success w-100 fw-bold">SUBMIT PAYMENT</button>
                        </form>
                    </div>
                </div>
            </div>
        </div>
    </div>
</div>

<script>
document.addEventListener('DOMContentLoaded', function() {
    const apptId = "<?= $apptNumber ?>";

    // Show feedback only once, after 2 minutes (120000 ms)
    if (!localStorage.getItem('feedback_seen_' + apptId)) {
        setTimeout(() => {
            const feedbackModalElem = document.getElementById('feedbackModal');
            if (feedbackModalElem) {
                const feedbackModal = new bootstrap.Modal(feedbackModalElem);
                feedbackModal.show();
            } else {
                // fallback: redirect to feedback page if modal not used
                window.location.href = 'add_appointment.php?success=1&appointment_id=<?= $apptNumber ?>&from_feedback=1';
            }
            // Mark as seen
            localStorage.setItem('feedback_seen_' + apptId, 'true');
        }, 120000); // 2 minutes in milliseconds
    }
});
</script>
<script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/js/bootstrap.bundle.min.js"></script>
</body>
</html>