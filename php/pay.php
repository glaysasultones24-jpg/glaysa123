<?php
session_start();
include "db.php";

if (!isset($_SESSION['user'])) {
    header('Location: ../php/index.php');
    exit;
}

$userId = intval($_SESSION['user']['id']);
$appointment_id = intval($_REQUEST['appointment_id'] ?? 0);
$amount = floatval($_REQUEST['amount'] ?? 0);

if ($appointment_id <= 0 || $amount <= 0) {
    echo "Invalid payment request.";
    exit;
}

// fetch appointment
$stmt = $conn->prepare("SELECT id, user_id, price FROM appointments WHERE id = ? AND is_deleted = 0 LIMIT 1");
$stmt->bind_param("i", $appointment_id);
$stmt->execute();
$res = $stmt->get_result();
$appt = $res->fetch_assoc();
$stmt->close();

if (!$appt) {
    echo "Appointment not found.";
    exit;
}

// enforce ownership
if (intval($appt['user_id']) !== $userId) {
    echo "Unauthorized.";
    exit;
}

// If POST: record manual confirmation as pending
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $method = trim($_POST['method'] ?? 'manual');
    $reference = trim($_POST['reference'] ?? '');
    if ($reference === '') {
        echo "Please provide a payment reference.";
        exit;
    }

    // get or create canonical appointment reference (OR number)
    $expectedRef = getAppointmentReference($conn, $appointment_id);
    $autoValidated = false;

    if ($expectedRef && strcasecmp(trim($expectedRef), trim($reference)) === 0) {
        // reference matches expected OR -> auto-validate
        $status = 'completed';
        $autoValidated = true;
    } else {
        // record as pending for staff verification
        $status = 'pending';
    }

    if (!recordTransaction($conn, $appointment_id, $userId, $amount, $method, $status, $reference)) {
        echo "Failed to record transaction.";
        exit;
    }

    if ($autoValidated) {
        // recompute totals and set appointment.payment_status
        $paid = getTransactionSum($conn, $appointment_id);
        $price = floatval($appt['price']);
        $newStatus = 'Not Paid';
        if ($paid >= $price) $newStatus = 'Full Paid';
        elseif ($paid >= ($price/2)) $newStatus = 'Half Paid';

        $stmt = $conn->prepare("UPDATE appointments SET payment_status = ? WHERE id = ?");
        if ($stmt) {
            $stmt->bind_param("si", $newStatus, $appointment_id);
            $stmt->execute();
            $stmt->close();
        }

        // redirect back to receipt showing paid state and auto flag
        header('Location: receipt.php?appointment_id=' . $appointment_id . '&paid=1&auto=1');
        exit;
    }

    // not auto-validated -> pending
    header('Location: receipt.php?appointment_id=' . $appointment_id . '&pending=1');
    exit;
}

// For GET: show a formal payment instructions page (banks + e-wallets)

$base = (isset($_SERVER['HTTPS']) && $_SERVER['HTTPS'] === 'on' ? 'https://' : 'http://') . $_SERVER['HTTP_HOST'] . rtrim(dirname($_SERVER['REQUEST_URI']), '/\\') . '/';
$selfUrl = $base . 'pay.php?appointment_id=' . urlencode($appointment_id) . '&amount=' . urlencode($amount);
$qrSrc = 'https://api.qrserver.com/v1/create-qr-code/?size=300x300&data=' . urlencode($selfUrl);

?>
<!doctype html>
<html>
<head>
    <meta charset="utf-8">
    <title>Payment Instructions — Appointment #<?= htmlspecialchars($appointment_id) ?></title>
    <style>
        body { font-family: Arial, Helvetica, sans-serif; background:#f4f6f8; color:#222; }
        .wrap { max-width:800px;margin:28px auto;background:#fff;padding:22px;border-radius:8px;box-shadow:0 6px 18px rgba(0,0,0,0.08);} 
        h1 { margin:0 0 8px 0; font-size:20px; }
        .muted { color:#666; font-size:14px; }
        .grid { display:flex; gap:18px; align-items:flex-start; }
        .left { flex:1 }
        .right { width:320px; text-align:center }
        .account { background:#f8f9fb;padding:12px;border-radius:6px;margin-bottom:10px;border:1px solid #eee }
        .btn { display:inline-block;padding:10px 14px;background:#2d74d9;color:#fff;border-radius:6px;text-decoration:none;font-weight:700 }
        .confirm { background:#27ae60 }
        label { display:block;font-size:13px;margin-bottom:6px }
        input, select { width:100%;padding:8px;border:1px solid #ddd;border-radius:6px }
    </style>
</head>
<body>
<div class="wrap">
    <h1>Payment Instructions</h1>
    <div class="muted">Appointment #: <strong><?= htmlspecialchars($appointment_id) ?></strong> — Amount: <strong>₱<?= number_format($amount,2) ?></strong></div>
    <p style="margin-top:12px;">Please choose one of the following payment channels. After you complete the transfer, use the "I Already Paid" form to submit your transaction reference so staff can verify and issue an official receipt.</p>

    <div class="grid">
        <div class="left">
            <div class="account">
                <strong>Bank Transfer — BDO</strong>
                <div>Account Name: St. Therese Parish</div>
                <div>Account Number: 1234-5678-01</div>
                <div class="muted" style="margin-top:6px">Swift/BIC: BNDOPHMM</div>
            </div>

            <div class="account">
                <strong>Bank Transfer — BPI</strong>
                <div>Account Name: St. Therese Parish</div>
                <div>Account Number: 9876-5432-01</div>
                <div class="muted" style="margin-top:6px">Branch: Makati</div>
            </div>

            <div class="account">
                <strong>GCash</strong>
                <div>Account Name: St. Therese Parish</div>
                <div>Mobile Number: 0917-000-0000</div>
            </div>

            <div class="account">
                <strong>PayMaya</strong>
                <div>Account Name: St. Therese Parish</div>
                <div>Mobile Number: 0918-000-0000</div>
            </div>

            <div style="margin-top:8px;">
                <form method="post" action="pay.php">
                    <input type="hidden" name="appointment_id" value="<?= htmlspecialchars($appointment_id) ?>">
                    <input type="hidden" name="amount" value="<?= htmlspecialchars($amount) ?>">
                    <label for="method">Payment Channel</label>
                    <select name="method" id="method" required onchange="updateQRCode()">
                        <option value="Bank - BDO">Bank - BDO</option>
                        <option value="Bank - BPI">Bank - BPI</option>
                        <option value="E-Wallet - GCash">E-Wallet - GCash</option>
                        <option value="E-Wallet - PayMaya">E-Wallet - PayMaya</option>
                        <option value="Other">Other</option>
                    </select>
                    <label for="reference">Transaction / Reference Number</label>
                    <input id="reference" name="reference" placeholder="Enter bank txn id or e-wallet ref" required>
                    <div style="margin-top:10px;display:flex;gap:8px;">
                        <button type="submit" class="btn confirm">I Already Paid — Submit</button>
                        <a href="receipt.php?appointment_id=<?= urlencode($appointment_id) ?>" class="btn" style="background:#666">Back to Receipt</a>
                    </div>
                </form>
            </div>
        </div>

        <div class="right">
            <div style="margin-bottom:12px;font-weight:700;color:#222">Scan to open this page</div>
            <img id="qrImage" src="<?= $qrSrc ?>" alt="QR" style="width:260px;height:260px;border:8px solid #fff;border-radius:12px;box-shadow:0 8px 20px rgba(0,0,0,0.08)">
            <div style="margin-top:12px;color:#666;font-size:13px">Or open <a href="<?= htmlspecialchars($selfUrl) ?>">this payment link</a> in your browser.</div>
        </div>
    </div>
</div>

<script>
// Different QR code data based on payment method
const paymentMethods = {
    'Bank - BDO': 'Bank Transfer - BDO\nAccount: St. Therese Parish\nA/C: 1234-5678-01\nAmount: ₱<?= number_format($amount,2) ?>',
    'Bank - BPI': 'Bank Transfer - BPI\nAccount: St. Therese Parish\nA/C: 9876-5432-01\nAmount: ₱<?= number_format($amount,2) ?>',
    'E-Wallet - GCash': 'https://gcash-merchant.gcash.com\nSt. Therese Parish\n0917-000-0000\nAmount: ₱<?= number_format($amount,2) ?>',
    'E-Wallet - PayMaya': 'https://paymaya.com\nSt. Therese Parish\n0918-000-0000\nAmount: ₱<?= number_format($amount,2) ?>',
    'Other': '<?= htmlspecialchars($selfUrl) ?>'
};

function updateQRCode() {
    const methodSelect = document.getElementById('method');
    const selectedMethod = methodSelect.value;
    
    // Get QR data for selected method
    const qrData = paymentMethods[selectedMethod] || '<?= htmlspecialchars($selfUrl) ?>';
    
    // Generate new QR code URL
    const qrUrl = 'https://api.qrserver.com/v1/create-qr-code/?size=260x260&data=' + encodeURIComponent(qrData);
    
    // Update QR image
    const qrImage = document.getElementById('qrImage');
    qrImage.src = qrUrl;
    qrImage.style.animation = 'fadeInOut 0.5s ease-in-out';
}

// Add fade animation
const style = document.createElement('style');
style.textContent = `
    @keyframes fadeInOut {
        0% { opacity: 0.7; }
        50% { opacity: 1; }
        100% { opacity: 1; }
    }
`;
document.head.appendChild(style);
</script>

</body>
</html>
<?php
exit;

// recompute totals and update appointment payment_status
$paid = getTransactionSum($conn, $appointment_id);
$price = floatval($appt['price']);
$newStatus = 'Not Paid';
if ($paid >= $price) $newStatus = 'Full Paid';
elseif ($paid >= ($price/2)) $newStatus = 'Half Paid';

$stmt = $conn->prepare("UPDATE appointments SET payment_status = ? WHERE id = ?");
$stmt->bind_param("si", $newStatus, $appointment_id);
$stmt->execute();
$stmt->close();

// log transaction in action_history if available
if (isset($_SESSION['user']['role']) && $_SESSION['user']['role'] === 'admin') {
    // admins already logged through admin actions; skip
} else {
    // simple notification to admin could be added here
}

// redirect back to receipt with success
header('Location: receipt.php?appointment_id=' . $appointment_id . '&paid=1');
exit;

?>
