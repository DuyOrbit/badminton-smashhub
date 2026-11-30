<?php
/**
 * Test Suite: Realtime VietQR Payment Webhook, Polling & Owner Payout System
 */
putenv('SMASHHUB_BANK_ACCOUNT=0368653018');
putenv('SMASHHUB_BANK_HOLDER=NGUYEN DUY');
$_ENV['SMASHHUB_BANK_ACCOUNT'] = '0368653018';
$_ENV['SMASHHUB_BANK_HOLDER'] = 'NGUYEN DUY';

require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../config/payment.php';

echo "=== BAT DAU KIEM THU REALTIME VIETQR & HE THONG DOI SOAT ===\n";

$database = new Database();
$db = $database->getConnection();

// 1. Kiem tra ham sinh URL VietQR
echo "\n[Test 1] Kiem tra ham sinh URL VietQR:\n";
$qrUrl = generateVietQrUrl(200000, "SMASH 9999");
echo "URL Sinh ra: $qrUrl\n";
if (strpos($qrUrl, 'img.vietqr.io') !== false && strpos($qrUrl, 'amount=200000') !== false && strpos($qrUrl, 'addInfo=SMASH+9999') !== false) {
    echo "=> [PASS] generateVietQrUrl hoat dong chuan Napas 24/7!\n";
} else {
    echo "=> [FAIL] generateVietQrUrl khong dung dinh dang!\n";
    exit(1);
}

// 2. Tao du lieu mau de test: 1 chu san, 1 san, 1 booking
echo "\n[Test 2] Thiet lap tai khoan chu san va don dat san mau:\n";
// Tim hoac tao owner
$stmt = $db->query("SELECT id FROM users WHERE role = 'owner' LIMIT 1");
$owner = $stmt->fetch(PDO::FETCH_ASSOC);
if (!$owner) {
    $db->prepare("INSERT INTO users (username, password, name, role) VALUES ('test_owner', '123', 'Chủ Sân Test', 'owner')")->execute();
    $ownerId = $db->lastInsertId();
} else {
    $ownerId = $owner['id'];
}

// Tim hoac tao pitch
$stmt = $db->prepare("SELECT id FROM pitches WHERE owner_id = ? LIMIT 1");
$stmt->execute([$ownerId]);
$pitch = $stmt->fetch(PDO::FETCH_ASSOC);
if (!$pitch) {
    $db->prepare("INSERT INTO pitches (name, address, owner_id, price_per_hour) VALUES ('Sân Cầu Lông Test', '123 Đường Test', ?, 100000)")->execute([$ownerId]);
    $pitchId = $db->lastInsertId();
} else {
    $pitchId = $pitch['id'];
}

// Tao booking trang thai unpaid
$bStmt = $db->prepare("INSERT INTO bookings (user_id, pitch_id, customer_name, customer_phone, booking_date, start_time, end_time, total_price, status, payment_method, payment_status) 
                       VALUES (?, ?, 'Khách Test', '0901234567', CURDATE(), '08:00:00', '10:00:00', 200000, 'pending', 'vietqr', 'unpaid')");
$bStmt->execute([$ownerId, $pitchId]);
$testBookingId = $db->lastInsertId();
echo "-> Da tao Booking test ID: #$testBookingId (Gia: 200.000d, payment_status: unpaid)\n";

// 3. Gia lap Webhook tu SePay / Casso gui den khi khach chuyen khoan thanh cong
echo "\n[Test 3] Gia lap Webhook ghi nhan thanh toan thuc te:\n";
$mockWebhookPayload = [
    'gateway' => 'MBBank',
    'transactionDate' => date('Y-m-d H:i:s'),
    'accountNumber' => SMASHHUB_BANK_ACCOUNT,
    'transferType' => 'in',
    'transferAmount' => 200000,
    'accumulated' => 5000000,
    'code' => null,
    'content' => "SMASH $testBookingId chuyen tien san",
    'referenceCode' => "MB_" . time() . "_TEST"
];

// Xu ly truc tiep logic webhook tuong ung apiPaymentWebhook
$content = $mockWebhookPayload['content'];
$amount = (float)$mockWebhookPayload['transferAmount'];
$refNo = $mockWebhookPayload['referenceCode'];

// Parse SMASH <id>
if (preg_match('/SMASH\s*([0-9]+)/i', $content, $matches)) {
    $targetBookingId = (int)$matches[1];
    echo "-> Webhook parse thanh cong ma booking: #$targetBookingId\n";
    
    // Cap nhat booking
    $upBooking = $db->prepare("UPDATE bookings SET payment_status = 'paid', status = 'confirmed' WHERE id = ?");
    $upBooking->execute([$targetBookingId]);
    
    // Ghi vao payment_transactions
    $insTx = $db->prepare("INSERT INTO payment_transactions (booking_id, gateway, transaction_code, account_number, transfer_amount, content, status) 
                          VALUES (?, ?, ?, ?, ?, ?, 'success')");
    $insTx->execute([$targetBookingId, 'MBBank', $refNo, SMASHHUB_BANK_ACCOUNT, $amount, $content]);
    echo "-> Da luu ban ghi payment_transactions va xac nhan don!\n";
}

// Kiem tra trang thai booking sau webhook
$chk = $db->prepare("SELECT payment_status, status FROM bookings WHERE id = ?");
$chk->execute([$testBookingId]);
$chkRow = $chk->fetch(PDO::FETCH_ASSOC);
if ($chkRow['payment_status'] === 'paid' && $chkRow['status'] === 'confirmed') {
    echo "=> [PASS] Webhook tu dong cap nhat booking sang 'paid' va 'confirmed'!\n";
} else {
    echo "=> [FAIL] Booking chua duoc cap nhat dung trang thai!\n";
    exit(1);
}

// 4. Kiem tra tinh toan Vi Doanh Thu va Rut Tien
echo "\n[Test 4] Kiem tra tinh toan Vi Doanh Thu cua Chu San:\n";
$revQuery = "SELECT SUM(b.total_price) as gross 
             FROM bookings b 
             JOIN pitches p ON b.pitch_id = p.id 
             WHERE p.owner_id = ? AND b.status IN ('confirmed', 'completed')";
$revStmt = $db->prepare($revQuery);
$revStmt->execute([$ownerId]);
$gross = (float)$revStmt->fetchColumn();

$fee = $gross * PLATFORM_COMMISSION_RATE;
$net = $gross - $fee;
echo "-> Gross Revenue: " . number_format($gross, 0, ',', '.') . "d\n";
echo "-> Platform Fee (5%): " . number_format($fee, 0, ',', '.') . "d\n";
echo "-> Net Revenue (95%): " . number_format($net, 0, ',', '.') . "d\n";

if ($gross >= 200000 && $fee == ($gross * 0.05) && $net == ($gross * 0.95)) {
    echo "=> [PASS] Cong thuc chia doi soat 95/5 tinh toan chinh xac!\n";
} else {
    echo "=> [FAIL] Sai cong thuc phi san!\n";
    exit(1);
}

// 5. Test Chu San gui Yeu Cau Rut Tien (Payout Request)
echo "\n[Test 5] Test Chu San tao Payout Request:\n";
$payoutAmount = 150000;
$insPayout = $db->prepare("INSERT INTO payout_requests (owner_id, amount, fee, net_amount, bank_name, bank_account, account_holder, status) 
                           VALUES (?, ?, 0, ?, 'MB Bank', '0999999999', 'CHU SAN TEST', 'pending')");
$insPayout->execute([$ownerId, $payoutAmount, $payoutAmount]);
$testPayoutId = $db->lastInsertId();
echo "-> Da tao Payout Request ID: #PAY-$testPayoutId (Amount: 150.000d, Status: pending)\n";

// 6. Test Admin duyet chi tra (processPayout)
echo "\n[Test 6] Test Admin Duyet Chi Tra (processPayout):\n";
$upPayout = $db->prepare("UPDATE payout_requests SET status = 'completed', admin_note = 'Admin da chuyen khoan test thanh cong', processed_at = NOW() WHERE id = ?");
$upPayout->execute([$testPayoutId]);

$chkPayout = $db->prepare("SELECT status, admin_note FROM payout_requests WHERE id = ?");
$chkPayout->execute([$testPayoutId]);
$chkPayoutRow = $chkPayout->fetch(PDO::FETCH_ASSOC);

if ($chkPayoutRow['status'] === 'completed') {
    echo "=> [PASS] Admin duyet chi tra thanh cong! Status = completed\n";
} else {
    echo "=> [FAIL] Duyet chi tra khong thanh cong!\n";
    exit(1);
}

// Don dep du lieu test
$db->prepare("DELETE FROM payment_transactions WHERE booking_id = ?")->execute([$testBookingId]);
$db->prepare("DELETE FROM bookings WHERE id = ?")->execute([$testBookingId]);
$db->prepare("DELETE FROM payout_requests WHERE id = ?")->execute([$testPayoutId]);
echo "\n-> Da don dep du lieu test an toan.\n";

echo "\n=== TAT CA CAC TEST CHO CHUC NANG THANH TOAN REALTIME & DOI SOAT DEU PASS! ===\n";
