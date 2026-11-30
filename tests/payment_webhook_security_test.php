<?php
/**
 * SmashHub - Automated Test Suite: Payment Webhook Security & Idempotency
 *
 * Cac kich ban kiem thu:
 * 1. Webhook thieu hoac sai API Key bi chan 401 Unauthorized.
 * 2. Webhook chuyen thieu tien: don khong duoc set paid, transaction luu pending kem ghi chu doi soat.
 * 3. Chong xu ly trung (Idempotency): gui 2 lan cung transaction_code chi xu ly 1 lan, lan 2 tra thanh cong da xu ly.
 * 4. Don cancelled khong bi hoi sinh khi co tien ve: giu nguyen cancelled, transaction luu pending de hoan tien.
 * 5. simulatePayment bi chan 403 khi PAYMENT_SANDBOX=false hoac user khong phai admin.
 */

// Che do con (Subprocess mode)
if (isset($argv[1]) && strpos($argv[1], '--case=') === 0) {
    $case = substr($argv[1], 7);
    $payload = isset($argv[2]) ? json_decode(base64_decode($argv[2]), true) : [];
    $customHeaders = isset($argv[3]) ? json_decode(base64_decode($argv[3]), true) : [];
    $customSession = isset($argv[4]) ? json_decode(base64_decode($argv[4]), true) : [];
    $customEnv = isset($argv[5]) ? json_decode(base64_decode($argv[5]), true) : [];

    // Thiet lap bien moi truong cho process con
    putenv('SEPAY_WEBHOOK_API_KEY=smashhub_test_webhook_key_2026');
    putenv('SMASHHUB_BANK_ACCOUNT=0368653018');
    putenv('SMASHHUB_BANK_HOLDER=NGUYEN DUY');
    $_ENV['SEPAY_WEBHOOK_API_KEY'] = 'smashhub_test_webhook_key_2026';
    $_ENV['SMASHHUB_BANK_ACCOUNT'] = '0368653018';
    $_ENV['SMASHHUB_BANK_HOLDER'] = 'NGUYEN DUY';

    if (!empty($customEnv)) {
        foreach ($customEnv as $ek => $ev) {
            putenv("$ek=$ev");
            $_ENV[$ek] = $ev;
        }
    }

    // Thiet lap thu muc goc
    chdir(dirname(__DIR__));

    // Thiet lap session neu co
    if (!empty($customSession)) {
        if (session_status() === PHP_SESSION_NONE) {
            session_start();
        }
        foreach ($customSession as $k => $v) {
            $_SESSION[$k] = $v;
        }
    }

    // Thiet lap headers
    if (!empty($customHeaders)) {
        foreach ($customHeaders as $hk => $hv) {
            $_SERVER[$hk] = $hv;
        }
    }

    // Autoload controllers va models
    spl_autoload_register(function ($class_name) {
        if (file_exists('controllers/' . $class_name . '.php')) {
            require_once 'controllers/' . $class_name . '.php';
        } else if (file_exists('models/' . $class_name . '.php')) {
            require_once 'models/' . $class_name . '.php';
        }
    });

    require_once 'config/database.php';
    require_once 'config/payment.php';

    // Bat buffer va dang ky shutdown de bat response code
    ob_start();
    register_shutdown_function(function() {
        $body = ob_get_contents();
        $code = http_response_code() ?: 200;
        // In delimiter de process cha doc
        echo "\n__RESPONSE_META__:" . json_encode(['code' => $code]) . "\n";
    });

    $controller = new BookingController();

    if ($case === 'webhook') {
        $_POST = $payload;
        $controller->apiPaymentWebhook();
    } elseif ($case === 'simulate') {
        $_POST = $payload;
        $controller->simulatePayment();
    }
    exit(0);
}

// Che do chay Test Runner chinh
echo "====================================================================\n";
echo "SMASHHUB - BO TEST BAO MAT VA TOAN VEN DU LIEU THANH TOAN VIETQR\n";
echo "====================================================================\n\n";

chdir(dirname(__DIR__));
putenv('SEPAY_WEBHOOK_API_KEY=smashhub_test_webhook_key_2026');
putenv('SMASHHUB_BANK_ACCOUNT=0368653018');
putenv('SMASHHUB_BANK_HOLDER=NGUYEN DUY');
$_ENV['SEPAY_WEBHOOK_API_KEY'] = 'smashhub_test_webhook_key_2026';
$_ENV['SMASHHUB_BANK_ACCOUNT'] = '0368653018';
$_ENV['SMASHHUB_BANK_HOLDER'] = 'NGUYEN DUY';

require_once 'config/database.php';
require_once 'config/payment.php';

$database = new Database();
$db = $database->getConnection();

// Ham goi Subprocess de kiem thu logic co goi exit() va http_response_code()
function callTestSubprocess($case, $payload = [], $headers = [], $session = [], $env = []) {
    $phpBin = PHP_BINARY;
    $script = __FILE__;
    $pB64 = base64_encode(json_encode($payload));
    $hB64 = base64_encode(json_encode($headers));
    $sB64 = base64_encode(json_encode($session));
    $eB64 = base64_encode(json_encode($env));

    $cmd = "\"$phpBin\" \"$script\" --case=$case $pB64 $hB64 $sB64 $eB64";
    $output = shell_exec($cmd);

    $code = 200;
    $body = $output;

    if (preg_match('/__RESPONSE_META__:(.+)$/m', $output, $matches)) {
        $meta = json_decode(trim($matches[1]), true);
        if (isset($meta['code'])) {
            $code = (int)$meta['code'];
        }
        $body = trim(substr($output, 0, strpos($output, '__RESPONSE_META__:')));
    }

    $json = json_decode($body, true);
    return ['code' => $code, 'raw' => $body, 'json' => $json];
}

// Chuan bi du lieu mau cho test
echo "[Chuan bi] Khoi tao du lieu mau trong Database...\n";
$db->exec("DELETE FROM payment_transactions WHERE transaction_code LIKE 'TEST_SECU_%'");

// Tim hoac tao User va Pitch hop le
$uStmt = $db->query("SELECT id FROM users LIMIT 1");
$testUser = $uStmt->fetch(PDO::FETCH_ASSOC);
$userId = $testUser ? (int)$testUser['id'] : 1;

$pStmt = $db->query("SELECT id FROM pitches LIMIT 1");
$testPitch = $pStmt->fetch(PDO::FETCH_ASSOC);
$pitchId = $testPitch ? (int)$testPitch['id'] : 1;

// 1. Tao Booking de test thieu tien
$b1Stmt = $db->prepare("INSERT INTO bookings (pitch_id, user_id, customer_name, customer_phone, booking_date, start_time, end_time, total_price, status, payment_status, payment_method) 
                        VALUES (?, ?, 'Test User Underpaid', '0900000001', CURDATE(), '09:00:00', '10:00:00', 200000, 'pending', 'unpaid', 'vietqr')");
$b1Stmt->execute([$pitchId, $userId]);
$bookingUnderpaidId = (int)$db->lastInsertId();

// 2. Tao Booking de test Idempotency
$b2Stmt = $db->prepare("INSERT INTO bookings (pitch_id, user_id, customer_name, customer_phone, booking_date, start_time, end_time, total_price, status, payment_status, payment_method) 
                        VALUES (?, ?, 'Test User Idemp', '0900000002', CURDATE(), '10:00:00', '11:00:00', 100000, 'pending', 'unpaid', 'vietqr')");
$b2Stmt->execute([$pitchId, $userId]);
$bookingIdempId = (int)$db->lastInsertId();

// 3. Tao Booking da bi huy (cancelled)
$b3Stmt = $db->prepare("INSERT INTO bookings (pitch_id, user_id, customer_name, customer_phone, booking_date, start_time, end_time, total_price, status, payment_status, payment_method) 
                        VALUES (?, ?, 'Test User Cancelled', '0900000003', CURDATE(), '11:00:00', '12:00:00', 150000, 'cancelled', 'unpaid', 'vietqr')");
$b3Stmt->execute([$pitchId, $userId]);
$bookingCancelledId = (int)$db->lastInsertId();

$expectedApiKey = defined('SEPAY_WEBHOOK_API_KEY') ? SEPAY_WEBHOOK_API_KEY : '';
$validBankAcc = defined('SMASHHUB_BANK_ACCOUNT') && SMASHHUB_BANK_ACCOUNT ? SMASHHUB_BANK_ACCOUNT : '0368653018';

$totalTests = 5;
$passedTests = 0;

// ====================================================================
// TEST 1: Webhook thieu key hoac sai key bi chan 401 Unauthorized
// ====================================================================
echo "\n[Test 1/5] Kiem tra Webhook thieu key hoac sai key:\n";
$res1 = callTestSubprocess('webhook', [
    'gateway' => 'MBBank',
    'transferAmount' => 100000,
    'content' => "SMASH $bookingUnderpaidId",
    'accountNumber' => $validBankAcc
], [
    'HTTP_AUTHORIZATION' => 'Apikey WRONG_KEY_99999'
]);

if ($res1['code'] === 401 && !empty($res1['json']) && $res1['json']['success'] === false) {
    echo "  => PASS: Webhook tra ve 401 Unauthorized khi sai API Key dung nhu thiet ke.\n";
    $passedTests++;
} else {
    echo "  => FAIL: Mong doi HTTP 401 nhung nhan duoc: " . $res1['code'] . " - Body: " . $res1['raw'] . "\n";
}

// ====================================================================
// TEST 2: Webhook chuyen thieu tien khong duoc set paid
// ====================================================================
echo "\n[Test 2/5] Kiem tra Webhook chuyen thieu tien (Gia 200.000d, chuyen 120.000d):\n";
$transCodeUnderpaid = 'TEST_SECU_UNDER_' . time();
$res2 = callTestSubprocess('webhook', [
    'gateway' => 'MBBank',
    'transferAmount' => 120000,
    'content' => "SMASH $bookingUnderpaidId thanh toan",
    'referenceCode' => $transCodeUnderpaid,
    'accountNumber' => $validBankAcc
], [
    'HTTP_AUTHORIZATION' => 'Apikey ' . $expectedApiKey
]);

// Kiem tra trang thai don trong CSDL
$chk2 = $db->query("SELECT payment_status, status FROM bookings WHERE id = $bookingUnderpaidId")->fetch(PDO::FETCH_ASSOC);
$tx2 = $db->query("SELECT status, admin_note FROM payment_transactions WHERE transaction_code = '$transCodeUnderpaid'")->fetch(PDO::FETCH_ASSOC);

if ($chk2['payment_status'] === 'unpaid' && isset($tx2['status']) && $tx2['status'] === 'pending' && strpos($tx2['admin_note'], 'Thieu tien') !== false) {
    echo "  => PASS: Don giu nguyen payment_status='unpaid', transaction luu status='pending' va ghi chu ro ly do thieu tien.\n";
    $passedTests++;
} else {
    echo "  => FAIL: Don bi set sai trang thai: payment_status={$chk2['payment_status']}, tx_status={$tx2['status']}\n";
}

// ====================================================================
// TEST 3: Chong xu ly trung (Idempotency)
// ====================================================================
echo "\n[Test 3/5] Kiem tra Idempotency - Ban trung 1 transaction_code 2 lan:\n";
$transCodeIdemp = 'TEST_SECU_IDEMP_' . time();
$payloadIdemp = [
    'gateway' => 'MBBank',
    'transferAmount' => 100000,
    'content' => "SMASH $bookingIdempId tien san",
    'referenceCode' => $transCodeIdemp,
    'accountNumber' => $validBankAcc
];
$headersIdemp = ['HTTP_AUTHORIZATION' => 'Apikey ' . $expectedApiKey];

// Lan 1: Thanh cong
$res3_1 = callTestSubprocess('webhook', $payloadIdemp, $headersIdemp);
$chk3_1 = $db->query("SELECT payment_status, status FROM bookings WHERE id = $bookingIdempId")->fetch(PDO::FETCH_ASSOC);

// Lan 2: Gui lai cung transaction_code
$res3_2 = callTestSubprocess('webhook', $payloadIdemp, $headersIdemp);

$txCount = $db->query("SELECT COUNT(*) FROM payment_transactions WHERE gateway = 'MBBank' AND transaction_code = '$transCodeIdemp'")->fetchColumn();

if ($chk3_1['payment_status'] === 'paid' && 
    (int)$txCount === 1 && 
    !empty($res3_2['json']) && 
    strpos($res3_2['json']['message'] ?? '', 'Idempotent') !== false) {
    echo "  => PASS: Lan 1 xu ly thanh cong (paid). Lan 2 nhan dien trung lap, tra ve Idempotent success va khong tao duplicate row.\n";
    $passedTests++;
} else {
    echo "  => FAIL: Ket qua khong dat yeu cau. Lan 1 status: {$chk3_1['payment_status']}, Count tx: $txCount, Body lan 2: " . $res3_2['raw'] . "\n";
}

// ====================================================================
// TEST 4: Don cancelled khong bi hoi sinh khi co tien ve
// ====================================================================
echo "\n[Test 4/5] Kiem tra don da huy (cancelled) khong bi chuyen thanh confirmed/paid:\n";
$transCodeCancelled = 'TEST_SECU_CANC_' . time();
$res4 = callTestSubprocess('webhook', [
    'gateway' => 'MBBank',
    'transferAmount' => 150000,
    'content' => "SMASH $bookingCancelledId tien san bi huy",
    'referenceCode' => $transCodeCancelled,
    'accountNumber' => $validBankAcc
], [
    'HTTP_AUTHORIZATION' => 'Apikey ' . $expectedApiKey
]);

$chk4 = $db->query("SELECT payment_status, status FROM bookings WHERE id = $bookingCancelledId")->fetch(PDO::FETCH_ASSOC);
$tx4 = $db->query("SELECT status, admin_note FROM payment_transactions WHERE transaction_code = '$transCodeCancelled'")->fetch(PDO::FETCH_ASSOC);

if ($chk4['status'] === 'cancelled' && $chk4['payment_status'] === 'unpaid' && isset($tx4['status']) && $tx4['status'] === 'pending' && strpos($tx4['admin_note'], 'huy truoc do') !== false) {
    echo "  => PASS: Don giu nguyen status='cancelled', khong bi hoi sinh, transaction luu pending can hoan tien thu cong.\n";
    $passedTests++;
} else {
    echo "  => FAIL: Don cancelled bi sua doi: status={$chk4['status']}, payment_status={$chk4['payment_status']}\n";
}

// ====================================================================
// TEST 5: simulatePayment bi chan khi PAYMENT_SANDBOX=false hoac non-admin
// ====================================================================
echo "\n[Test 5/5] Kiem tra simulatePayment bi chan khi khong phai admin hoac Sandbox off:\n";

// 5a. Sandbox on nhung user chi co role 'user' (khong phai admin)
$res5_user = callTestSubprocess('simulate', ['booking_id' => $bookingUnderpaidId], [], ['user_id' => 999, 'user_role' => 'user']);

// 5b. Khong dang nhap
$res5_guest = callTestSubprocess('simulate', ['booking_id' => $bookingUnderpaidId], [], []);

if ($res5_user['code'] === 403 && $res5_guest['code'] === 403) {
    echo "  => PASS: simulatePayment tra ve 403 Forbidden voi user thuong va khach chua dang nhap.\n";
    $passedTests++;
} else {
    echo "  => FAIL: simulatePayment khong chan 403! Code user: {$res5_user['code']}, Code guest: {$res5_guest['code']}\n";
}

// Don dep du lieu test
$db->exec("DELETE FROM bookings WHERE id IN ($bookingUnderpaidId, $bookingIdempId, $bookingCancelledId)");
$db->exec("DELETE FROM payment_transactions WHERE transaction_code LIKE 'TEST_SECU_%'");

echo "\n====================================================================\n";
echo "KET QUA KIEM THU: $passedTests/$totalTests TEST CASES DAT YEU CAU (PASS)\n";
echo "====================================================================\n";

if ($passedTests === $totalTests) {
    exit(0);
} else {
    exit(1);
}
