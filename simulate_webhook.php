<?php
/**
 * SmashHub - CLI Webhook Trigger Tool
 * Dành cho kiểm thử offline nhanh từ dòng lệnh Terminal / PowerShell.
 * 
 * Cách dùng:
 *   php test_webhook.php <booking_id> [amount]
 *   Ví dụ: php test_webhook.php 12 190000
 */
require_once __DIR__ . '/config/database.php';
require_once __DIR__ . '/config/payment.php';

$bookingId = isset($argv[1]) ? (int)$argv[1] : 0;
$amount = isset($argv[2]) ? (float)$argv[2] : 0;

if (!$bookingId) {
    echo "========================================================\n";
    echo "🏸 SMASHHUB OFFLINE WEBHOOK SIMULATOR (CLI)\n";
    echo "========================================================\n";
    echo "Cú pháp: php test_webhook.php <booking_id> [amount]\n";
    echo "Ví dụ : php test_webhook.php 12 190000\n\n";

    // Tìm và gợi ý các đơn chưa thanh toán gần nhất
    $database = new Database();
    $db = $database->getConnection();
    $stmt = $db->query("SELECT id, customer_name, total_price, payment_status, status FROM bookings WHERE payment_status != 'paid' ORDER BY id DESC LIMIT 5");
    $unpaid = $stmt->fetchAll(PDO::FETCH_ASSOC);

    if (!empty($unpaid)) {
        echo "Các đơn chưa thanh toán gần nhất trong CSDL:\n";
        foreach ($unpaid as $u) {
            echo " - Đơn #{$u['id']} | Khách: {$u['customer_name']} | Giá: " . number_format($u['total_price'], 0, ',', '.') . "đ\n";
        }
        echo "\nBạn có thể thử: php test_webhook.php {$unpaid[0]['id']}\n";
    }
    exit(0);
}

$database = new Database();
$db = $database->getConnection();

// Lấy thông tin đơn nếu không truyền số tiền
if ($amount <= 0) {
    $stmt = $db->prepare("SELECT total_price FROM bookings WHERE id = ? LIMIT 1");
    $stmt->execute([$bookingId]);
    $price = $stmt->fetchColumn();
    $amount = $price ? (float)$price : 100000;
}

$payload = [
    'gateway' => 'MBBank',
    'transactionDate' => date('Y-m-d H:i:s'),
    'accountNumber' => SMASHHUB_BANK_ACCOUNT,
    'transferType' => 'in',
    'transferAmount' => $amount,
    'accumulated' => 10000000,
    'code' => null,
    'content' => "SMASH {$bookingId} chuyen tien san SmashHub",
    'referenceCode' => 'MB_' . time() . '_OFFLINE'
];

echo "Dang ban Webhook offline cho Booking #{$bookingId} (Số tiền: " . number_format($amount, 0, ',', '.') . "đ)...\n";

$ch = curl_init('http://localhost/badminton/index.php?action=api_payment_webhook');
curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
curl_setopt($ch, CURLOPT_POST, true);
curl_setopt($ch, CURLOPT_HTTPHEADER, ['Content-Type: application/json']);
curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($payload));
curl_setopt($ch, CURLOPT_TIMEOUT, 5);

$response = curl_exec($ch);
$httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
curl_close($ch);

echo "HTTP Code: $httpCode\n";
echo "Phan hoi tu Webhook:\n";
echo $response . "\n";
