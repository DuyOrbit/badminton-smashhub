<?php
/**
 * SmashHub - CLI Webhook Trigger Tool
 * Danh cho kiem thu offline tu dong lenh Terminal / PowerShell.
 * Chi cho phep chay tren CLI.
 */

if (php_sapi_name() !== 'cli') {
    http_response_code(403);
    die('403 Forbidden: Cong cu nay chi duoc phep chay tren CLI.');
}

require_once __DIR__ . '/config/database.php';
require_once __DIR__ . '/config/payment.php';

$bookingId = isset($argv[1]) ? (int)$argv[1] : 0;
$amount = isset($argv[2]) ? (float)$argv[2] : 0;

if (!$bookingId) {
    echo "========================================================\n";
    echo "SMASHHUB OFFLINE WEBHOOK SIMULATOR (CLI)\n";
    echo "========================================================\n";
    echo "Cu phap: php simulate_webhook.php <booking_id> [amount]\n";
    echo "Vi du  : php simulate_webhook.php 12 190000\n\n";

    // Tim va goi y cac don chua thanh toan gan nhat
    $database = new Database();
    $db = $database->getConnection();
    $stmt = $db->query("SELECT id, customer_name, total_price, payment_status, status FROM bookings WHERE payment_status != 'paid' ORDER BY id DESC LIMIT 5");
    $unpaid = $stmt->fetchAll(PDO::FETCH_ASSOC);

    if (!empty($unpaid)) {
        echo "Cac don chua thanh toan gan nhat trong CSDL:\n";
        foreach ($unpaid as $u) {
            echo " - Don #{$u['id']} | Khach: {$u['customer_name']} | Gia: " . number_format($u['total_price'], 0, ',', '.') . "d\n";
        }
        echo "\nBan co the thu: php simulate_webhook.php {$unpaid[0]['id']}\n";
    }
    exit(0);
}

$database = new Database();
$db = $database->getConnection();

// Lay thong tin don neu khong truyen so tien
if ($amount <= 0) {
    $stmt = $db->prepare("SELECT total_price FROM bookings WHERE id = ? LIMIT 1");
    $stmt->execute([$bookingId]);
    $price = $stmt->fetchColumn();
    $amount = $price ? (float)$price : 100000;
}

$bankAcc = defined('SMASHHUB_BANK_ACCOUNT') && SMASHHUB_BANK_ACCOUNT ? SMASHHUB_BANK_ACCOUNT : '0368653018';

$payload = [
    'gateway' => 'MBBank',
    'transactionDate' => date('Y-m-d H:i:s'),
    'accountNumber' => $bankAcc,
    'transferType' => 'in',
    'transferAmount' => $amount,
    'accumulated' => 10000000,
    'code' => null,
    'content' => "SMASH {$bookingId} chuyen tien san SmashHub",
    'referenceCode' => 'MB_' . time() . '_OFFLINE'
];

echo "Dang ban Webhook offline cho Booking #{$bookingId} (So tien: " . number_format($amount, 0, ',', '.') . "d)...\n";

$headers = [
    'Content-Type: application/json',
    'Authorization: Apikey ' . (defined('SEPAY_WEBHOOK_API_KEY') ? SEPAY_WEBHOOK_API_KEY : '')
];

$ch = curl_init('http://localhost/badminton/index.php?action=api_payment_webhook');
curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
curl_setopt($ch, CURLOPT_POST, true);
curl_setopt($ch, CURLOPT_HTTPHEADER, $headers);
curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($payload));
curl_setopt($ch, CURLOPT_TIMEOUT, 5);

$response = curl_exec($ch);
$httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
curl_close($ch);

echo "HTTP Code: $httpCode\n";
echo "Phan hoi tu Webhook:\n";
echo $response . "\n";
