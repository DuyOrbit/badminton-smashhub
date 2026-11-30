<?php
/**
 * SmashHub Payment & VietQR Gateway Configuration
 * Supporting Real Banking VietQR NAPAS 24/7 & Realtime Webhooks (SePay / Casso / Bank Transfer)
 * Model: Platform Escrow & Settlement (Sàn thu hộ và Đối soát cho Chủ Sân)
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

// 1. Cấu hình Tài Khoản Ngân Hàng Nhận Tiền của Sàn SmashHub Pay (Admin)
// Khách quét mã VietQR sẽ chuyển thẳng vào tài khoản ngân hàng này
define('SMASHHUB_BANK_ID', getPaymentEnv(['SMASHHUB_BANK_ID', 'BANK_ID'], 'MB')); // MB, VCB, TCB, ACB, TPB, VPB, ICB...
define('SMASHHUB_BANK_ACCOUNT', getPaymentEnv(['SMASHHUB_BANK_ACCOUNT', 'BANK_ACCOUNT'], '0368653018'));
define('SMASHHUB_BANK_HOLDER', getPaymentEnv(['SMASHHUB_BANK_HOLDER', 'BANK_HOLDER'], 'NGUYEN DUY'));
define('SMASHHUB_VIETQR_TEMPLATE', getPaymentEnv(['SMASHHUB_VIETQR_TEMPLATE', 'VIETQR_TEMPLATE'], 'compact2'));

// 2. Tỷ lệ hoa hồng Sàn giữ lại (Commission: 5%)
define('PLATFORM_COMMISSION_RATE', 0.05);

// 3. API Key xác thực Webhook SePay (nếu có, để chống giả mạo request)
define('SEPAY_WEBHOOK_API_KEY', getPaymentEnv(['SEPAY_WEBHOOK_API_KEY', 'SEPAY_API_KEY'], ''));

/**
 * Sinh đường dẫn ảnh mã VietQR chuẩn quốc tế NAPAS 24/7 (VietQR.io)
 * App ngân hàng quét phát là tự động điền sẵn STK, Tên, Số tiền và Nội dung!
 */
function generateVietQrUrl($amount, $memo, $bankId = null, $accountNo = null, $accountName = null) {
    $bId = $bankId ?: SMASHHUB_BANK_ID;
    $accNo = $accountNo ?: SMASHHUB_BANK_ACCOUNT;
    $accName = $accountName ?: SMASHHUB_BANK_HOLDER;
    $template = SMASHHUB_VIETQR_TEMPLATE;

    if (empty($accNo)) {
        $accNo = '0368653018';
    }
    if (empty($accName)) {
        $accName = 'NGUYEN DUY';
    }
    if (empty($bId)) {
        $bId = 'MB';
    }
    if (empty($template)) {
        $template = 'compact2';
    }

    // Giữ chữ và số, bỏ dấu tiếng Việt để nội dung chuẩn ngân hàng
    $memoClean = preg_replace('/[^A-Za-z0-9\s]/', '', $memo);
    $memoClean = trim(preg_replace('/\s+/', ' ', $memoClean));

    return "https://img.vietqr.io/image/{$bId}-{$accNo}-{$template}.png"
         . "?amount=" . (int)$amount
         . "&addInfo=" . urlencode($memoClean)
         . "&accountName=" . urlencode($accName);
}
