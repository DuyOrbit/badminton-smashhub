<?php
/**
 * SmashHub Payment & VietQR Gateway Configuration
 * Ho tro VietQR NAPAS 24/7 & Realtime Webhooks (SePay / Casso)
 * Mo hinh: Platform Escrow & Settlement (San thu ho va Doi soat cho Chu San)
 */

if (!function_exists('getPaymentEnv')) {
    function getPaymentEnv($names, $default = '') {
        if (!is_array($names)) $names = [$names];
        foreach ($names as $key) {
            if (!empty($_ENV[$key])) return trim($_ENV[$key]);
            if (!empty($_SERVER[$key])) return trim($_SERVER[$key]);
            $val = getenv($key);
            if ($val !== false && $val !== '') return trim($val);
        }
        return $default;
    }
}

// 1. Che do mo phong thanh toan (Sandbox) - Mac dinh FALSE de bao ve production
if (!defined('PAYMENT_SANDBOX')) {
    $sandboxEnv = getPaymentEnv(['PAYMENT_SANDBOX'], 'false');
    define('PAYMENT_SANDBOX', filter_var($sandboxEnv, FILTER_VALIDATE_BOOLEAN));
}

// 2. Cau hinh Tai Khoan Ngan Hang Nhan Tien cua San (Admin)
// Uu tien doc tu bien moi truong, co fallback an toan den STK thuc te cua chu he thong
define('SMASHHUB_BANK_ID', getPaymentEnv(['SMASHHUB_BANK_ID', 'BANK_ID'], 'MB'));
define('SMASHHUB_BANK_ACCOUNT', getPaymentEnv(['SMASHHUB_BANK_ACCOUNT', 'BANK_ACCOUNT'], '0368653018'));
define('SMASHHUB_BANK_HOLDER', getPaymentEnv(['SMASHHUB_BANK_HOLDER', 'BANK_HOLDER'], 'NGUYEN DUY'));
define('SMASHHUB_VIETQR_TEMPLATE', getPaymentEnv(['SMASHHUB_VIETQR_TEMPLATE', 'VIETQR_TEMPLATE'], 'compact2'));

// 3. Ty le hoa hong San giu lai (Commission: 5%)
define('PLATFORM_COMMISSION_RATE', 0.05);

// 4. Khoa bao mat xac thuc Webhook tu SePay va Casso
define('SEPAY_WEBHOOK_API_KEY', getPaymentEnv(['SEPAY_WEBHOOK_API_KEY', 'SEPAY_API_KEY'], ''));
define('CASSO_WEBHOOK_TOKEN', getPaymentEnv(['CASSO_WEBHOOK_TOKEN', 'CASSO_TOKEN'], ''));

/**
 * Sinh duong dan anh ma VietQR chuan NAPAS 24/7
 * Co co che fallback an toan de khong bao gio bi vo ma anh QR tren giao dien
 */
function generateVietQrUrl($amount, $memo, $bankId = null, $accountNo = null, $accountName = null) {
    $bId = $bankId ?: (defined('SMASHHUB_BANK_ID') && SMASHHUB_BANK_ID ? SMASHHUB_BANK_ID : 'MB');
    $accNo = $accountNo ?: (defined('SMASHHUB_BANK_ACCOUNT') && SMASHHUB_BANK_ACCOUNT ? SMASHHUB_BANK_ACCOUNT : '0368653018');
    $accName = $accountName ?: (defined('SMASHHUB_BANK_HOLDER') && SMASHHUB_BANK_HOLDER ? SMASHHUB_BANK_HOLDER : 'NGUYEN DUY');
    $template = defined('SMASHHUB_VIETQR_TEMPLATE') && SMASHHUB_VIETQR_TEMPLATE ? SMASHHUB_VIETQR_TEMPLATE : 'compact2';

    if (empty($accNo)) {
        $accNo = '0368653018';
    }
    if (empty($accName)) {
        $accName = 'NGUYEN DUY';
    }

    $memoClean = preg_replace('/[^A-Za-z0-9\s]/', '', (string)$memo);
    $memoClean = trim(preg_replace('/\s+/', ' ', $memoClean));

    return "https://img.vietqr.io/image/{$bId}-{$accNo}-{$template}.png"
         . "?amount=" . (int)$amount
         . "&addInfo=" . urlencode($memoClean)
         . "&accountName=" . urlencode($accName);
}
