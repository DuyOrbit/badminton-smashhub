<?php 
// 1. Lấy thông tin đơn đặt sân từ Database (theo ID trên URL hoặc session)
$bId = (int)($_GET['id'] ?? ($_SESSION['last_booking']['booking_id'] ?? ($_SESSION['last_booking']['id'] ?? 0)));
$bookingData = null;

if ($bId > 0) {
    $database = new Database();
    $db = $database->getConnection();
    $booking = new Booking($db);
    $bookingData = $booking->readOneWithPitchInfo($bId);
}

// Fallback session nếu database không tìm thấy
if (!$bookingData && isset($_SESSION['last_booking'])) {
    $bookingData = $_SESSION['last_booking'];
    $bId = (int)($bookingData['booking_id'] ?? $bookingData['id'] ?? 0);
}

if (!$bookingData) {
    header("Location: index.php?action=my_bookings");
    exit;
}

$paymentMethod = $bookingData['payment_method'] ?? 'cash';
// Kiểm tra CHÍNH XÁC payment_status từ Database
$isPaid = (($bookingData['payment_status'] ?? '') === 'paid');
$isVietQr = ($paymentMethod === 'vietqr');
$bPrice = (float)($bookingData['total_price'] ?? 0);
$checkinCode = $bookingData['checkin_code'] ?? 'CKIN-XXXX';

// Tra cứu giao dịch thực tế nếu đã thanh toán
$realTrans = null;
if ($isPaid && $bId > 0) {
    try {
        if (!isset($db)) {
            $database = new Database();
            $db = $database->getConnection();
        }
        $tStmt = $db->prepare("SELECT * FROM payment_transactions WHERE booking_id = ? ORDER BY id DESC LIMIT 1");
        $tStmt->execute([$bId]);
        $realTrans = $tStmt->fetch(PDO::FETCH_ASSOC);
    } catch (\Exception $e) {}
}
$displayTransCode = $realTrans['transaction_code'] ?? ('MB_' . $bId . '_OK');
$displayPaidAt = $realTrans ? date('H:i:s d/m/Y', strtotime($realTrans['created_at'])) : date('H:i:s d/m/Y');

require_once __DIR__ . '/../config/payment.php';
$bMemo = 'SMASH ' . $bId;
$realVietQrUrl = generateVietQrUrl($bPrice, $bMemo);
?>
<!DOCTYPE html>
<html lang="vi">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title><?php echo ($isVietQr && !$isPaid) ? 'Chờ Thanh Toán VietQR' : 'Đặt Sân Thành Công'; ?> - SmashHub</title>
    <script src="https://cdn.tailwindcss.com"></script>
    <style>
        body { font-family: system-ui, -apple-system, sans-serif; background-color: #0b1116; color: #fff; }
    </style>
</head>
<body class="bg-[#0b1116] flex flex-col min-h-screen">

    <div class="flex-grow flex items-center justify-center p-4">
        <div class="bg-[#121b21] border border-white/10 rounded-3xl shadow-2xl max-w-lg w-full p-6 md:p-8 text-center relative overflow-hidden">
            <!-- Top Decoration Line -->
            <div id="top-decor" class="absolute top-0 left-0 w-full h-2 <?php echo ($isPaid || !$isVietQr) ? 'bg-gradient-to-r from-emerald-400 to-green-500' : 'bg-gradient-to-r from-amber-400 to-cyan-400 animate-pulse'; ?>"></div>
            
            <!-- Top Icon -->
            <div id="top-icon-box" class="mx-auto flex items-center justify-center h-20 w-20 rounded-full <?php echo ($isPaid || !$isVietQr) ? 'bg-emerald-500/20 text-emerald-400 border border-emerald-500/30' : 'bg-amber-500/20 text-amber-400 border border-amber-500/30'; ?> mb-5">
                <?php if($isPaid || !$isVietQr): ?>
                    <svg class="h-10 w-10" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                        <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2.5" d="M5 13l4 4L19 7"></path>
                    </svg>
                <?php else: ?>
                    <span class="text-3xl animate-bounce">⏳</span>
                <?php endif; ?>
            </div>
            
            <!-- Header Titles -->
            <h2 id="page-title" class="text-2xl md:text-3xl font-black text-white mb-1.5">
                <?php 
                if ($isVietQr) {
                    echo $isPaid ? 'Đặt Sân & Thanh Toán Thành Công!' : 'Đang Chờ Thanh Toán VietQR';
                } else {
                    echo 'Đặt Sân Thành Công!';
                }
                ?>
            </h2>
            <p id="page-subtitle" class="text-white/60 text-xs md:text-sm mb-6">
                <?php 
                if ($isVietQr) {
                    echo $isPaid 
                        ? 'Giao dịch VietQR Napas 24/7 đã được xác nhận. Lịch sân đã được khóa giữ chỗ!' 
                        : 'Vui lòng quét mã QR chuyển khoản đúng số tiền để hoàn tất đặt sân & mở khóa mã check-in.';
                } else {
                    echo 'Yêu cầu của bạn đã được ghi nhận. Vui lòng thanh toán tiền mặt tại quầy lễ tân.';
                }
                ?>
            </p>

            <!-- Check-in Code Card -->
            <div id="checkin-card" class="p-4 rounded-2xl mb-6 shadow-lg text-center transition-all duration-300 <?php echo ($isPaid || !$isVietQr) ? 'bg-gradient-to-r from-green-600 to-emerald-600 text-white' : 'bg-[#0b1116] border border-amber-500/30 text-white'; ?>">
                <span id="checkin-label" class="text-xs uppercase tracking-widest font-black <?php echo ($isPaid || !$isVietQr) ? 'text-green-100' : 'text-amber-400'; ?> flex items-center justify-center gap-1.5">
                    <?php if($isPaid || !$isVietQr): ?>
                        <span>🎟️</span> Mã Check-in Nhận Sân
                    <?php else: ?>
                        <span>🔒</span> Mã Check-in (Đang Khóa Chờ Thanh Toán)
                    <?php endif; ?>
                </span>
                
                <div id="checkin-code-display" class="text-3xl font-black tracking-widest my-1.5 font-mono <?php echo ($isPaid || !$isVietQr) ? 'text-white' : 'text-white/40 tracking-[0.3em]'; ?>">
                    <?php echo ($isPaid || !$isVietQr) ? htmlspecialchars($checkinCode) : '••••••••'; ?>
                </div>

                <p id="checkin-desc" class="text-[11px] <?php echo ($isPaid || !$isVietQr) ? 'text-green-100' : 'text-amber-300'; ?>">
                    <?php echo ($isPaid || !$isVietQr) ? 'Đưa mã này cho nhân viên lễ tân để vào sân nhanh chóng' : '⚡ Mã check-in sẽ tự động mở khóa ngay khi hệ thống nhận được tiền!'; ?>
                </p>
            </div>

            <!-- Booking Invoice Details -->
            <div class="bg-[#0b1116] rounded-2xl p-5 text-left mb-6 border border-white/5 shadow-inner">
                <h3 class="text-xs font-black text-white/50 uppercase tracking-wider mb-3 border-b border-white/10 pb-2">Hóa Đơn Chi Tiết #<?php echo $bId; ?></h3>
                <ul class="space-y-2.5 text-xs">
                    <li class="flex justify-between items-center"><span class="text-white/60">Khách hàng</span> <span class="font-bold text-white"><?php echo htmlspecialchars($bookingData['customer_name'] ?? ($bookingData['name'] ?? 'Khách')); ?></span></li>
                    <li class="flex justify-between items-center"><span class="text-white/60">Sân thi đấu</span> <span class="font-bold text-white"><?php echo htmlspecialchars($bookingData['pitch_name'] ?? ''); ?></span></li>
                    <li class="flex justify-between items-center"><span class="text-white/60">Vị trí sân con</span> <span class="font-black text-[#d8ff3e] bg-[#d8ff3e]/10 border border-[#d8ff3e]/30 px-2 py-0.5 rounded text-[11px]">🏸 Sân số <?php echo str_pad((int)($bookingData['court_number'] ?? 1), 2, '0', STR_PAD_LEFT); ?></span></li>
                    <li class="flex justify-between items-center"><span class="text-white/60">Ngày chơi cầu</span> <span class="font-bold text-white"><?php echo date('d/m/Y', strtotime($bookingData['booking_date'] ?? ($bookingData['date'] ?? 'now'))); ?></span></li>
                    <li class="flex justify-between items-center"><span class="text-white/60">Khung giờ</span> <span class="font-bold text-white font-mono bg-white/5 px-2 py-0.5 rounded"><?php echo htmlspecialchars($bookingData['start_time'] ?? '') . ' - ' . htmlspecialchars($bookingData['end_time'] ?? ($bookingData['time'] ?? '')); ?></span></li>
                    
                    <li class="flex justify-between items-center pt-1">
                        <span class="text-white/60">Hình thức thanh toán</span>
                        <span class="font-bold text-[11px] px-2 py-0.5 rounded <?php echo $isVietQr ? 'bg-cyan-500/20 text-cyan-300 border border-cyan-500/30' : 'bg-emerald-500/20 text-emerald-300 border border-emerald-500/30'; ?>">
                            <?php echo $isVietQr ? '📱 VietQR / Chuyển khoản' : '💵 Tiền mặt tại quầy'; ?>
                        </span>
                    </li>
                    
                    <li class="flex justify-between items-center pt-3 mt-1 border-t border-white/10 border-dashed">
                        <span class="font-bold text-white">Tổng Thanh Toán</span> 
                        <span class="font-black text-[#d8ff3e] text-xl"><?php echo number_format($bPrice, 0, ',', '.'); ?>đ</span>
                    </li>
                </ul>
            </div>
            
            <!-- Payment QR Section -->
            <?php if($isVietQr): ?>
            <div id="vietqr-container" class="mb-6 p-5 border-2 <?php echo $isPaid ? 'border-emerald-500/60 bg-emerald-950/30 shadow-[0_0_30px_rgba(16,185,129,0.25)]' : 'border-dashed border-cyan-500/40 bg-cyan-950/20'; ?> rounded-2xl text-center relative overflow-hidden transition-all duration-300">
                
                <?php if($isPaid): ?>
                    <!-- KHI ĐÃ THANH TOÁN THÀNH CÔNG (KHÔNG HIỆN MÃ QR NỮA) -->
                    <div class="py-2">
                        <div class="w-12 h-12 rounded-full bg-emerald-500/20 border border-emerald-500/40 flex items-center justify-center text-emerald-400 text-2xl mx-auto mb-2">
                            ✓
                        </div>
                        <h4 class="text-base font-black text-white">ĐÃ THANH TOÁN THÀNH CÔNG</h4>
                        <p class="text-xs text-emerald-300 font-bold mt-1">Giao dịch VietQR Napas 24/7 đã được xác nhận</p>
                        
                        <div class="mt-4 p-3 bg-black/40 border border-white/10 rounded-xl text-left text-xs space-y-1.5 text-white/80">
                            <div class="flex justify-between items-center">
                                <span class="text-white/50">Trạng thái:</span>
                                <span class="font-bold text-emerald-400">ĐÃ THANH TOÁN (PAID)</span>
                            </div>
                            <div class="flex justify-between items-center">
                                <span class="text-white/50">Ngân hàng nhận:</span>
                                <span class="font-bold text-white"><?php echo SMASHHUB_BANK_ID; ?> (Napas 24/7)</span>
                            </div>
                            <div class="flex justify-between items-center">
                                <span class="text-white/50">Mã đơn đặt:</span>
                                <span class="font-mono font-bold text-cyan-300">#<?php echo $bId; ?></span>
                            </div>
                            <div class="flex justify-between items-center">
                                <span class="text-white/50">Mã giao dịch:</span>
                                <span class="font-mono font-bold text-[#d8ff3e]"><?php echo htmlspecialchars($displayTransCode); ?></span>
                            </div>
                            <div class="flex justify-between items-center">
                                <span class="text-white/50">Thời gian nhận:</span>
                                <span class="text-white/90"><?php echo htmlspecialchars($displayPaidAt); ?></span>
                            </div>
                        </div>
                    </div>

                <?php else: ?>
                    <!-- KHI CHỜ QUÉT MÃ QR THẬT -->
                    <div id="unpaid-qr-block">
                        <div class="flex items-center justify-between mb-3">
                            <span class="text-xs font-black tracking-wider text-cyan-400 uppercase">Quét Mã VietQR Napas 24/7</span>
                            <span id="payment-status-badge" class="text-[11px] font-bold px-2.5 py-0.5 rounded-full bg-amber-500/20 text-amber-300 border border-amber-500/30 flex items-center gap-1.5">
                                <span class="w-1.5 h-1.5 rounded-full bg-amber-400 animate-ping"></span>
                                Chờ Chuyển Khoản
                            </span>
                        </div>

                        <!-- Khung ảnh QR Napas 24/7 -->
                        <div class="inline-block p-3 bg-white rounded-2xl shadow-xl border border-white/10 my-1">
                            <img id="qr-image" src="<?php echo htmlspecialchars($realVietQrUrl); ?>" alt="VietQR Code" class="h-44 w-44 object-contain mx-auto">
                        </div>

                        <!-- Chi tiết tài khoản chuyển tiền -->
                        <div class="mt-3 p-3 bg-black/40 border border-white/10 rounded-xl text-left text-xs text-white/90 space-y-1.5 font-medium">
                            <div class="flex justify-between items-center pb-1 border-b border-white/10">
                                <span class="text-white/60">Ngân hàng nhận:</span>
                                <strong class="text-[#d8ff3e]"><?php echo SMASHHUB_BANK_ID; ?> (MB Bank)</strong>
                            </div>
                            <div class="flex justify-between items-center pb-1 border-b border-white/10">
                                <span class="text-white/60">Số tài khoản:</span>
                                <span class="font-mono font-black text-white"><?php echo defined('SMASHHUB_BANK_ACCOUNT') && SMASHHUB_BANK_ACCOUNT ? SMASHHUB_BANK_ACCOUNT : '0368653018'; ?></span>
                            </div>
                            <div class="flex justify-between items-center pb-1 border-b border-white/10">
                                <span class="text-white/60">Chủ tài khoản:</span>
                                <span class="font-bold text-white"><?php echo defined('SMASHHUB_BANK_HOLDER') && SMASHHUB_BANK_HOLDER ? SMASHHUB_BANK_HOLDER : 'NGUYEN DUY'; ?></span>
                            </div>
                            <div class="flex justify-between items-center pb-1 border-b border-white/10">
                                <span class="text-white/60">Số tiền:</span>
                                <span class="font-black text-[#d8ff3e] text-sm"><?php echo number_format($bPrice, 0, ',', '.'); ?>đ</span>
                            </div>
                            <div class="flex justify-between items-center">
                                <span class="text-white/60">Nội dung chuyển khoản:</span>
                                <span class="font-mono font-black text-cyan-300 bg-cyan-950/40 px-2 py-0.5 rounded border border-cyan-500/30"><?php echo htmlspecialchars($bMemo); ?></span>
                            </div>
                        </div>

                        <div class="mt-3 p-2.5 rounded-xl bg-cyan-950/30 border border-cyan-500/20 text-[11px] text-cyan-200">
                            ⚡ <em>Mở App Ngân Hàng bất kỳ quét mã QR trên. Hệ thống sẽ <strong>tự động mở khóa mã check-in trong 1–3 giây</strong> ngay khi nhận được tiền!</em>
                        </div>
                    </div>
                <?php endif; ?>
            </div>
            <?php else: ?>
            <div class="mb-6 p-4 border border-green-500/30 rounded-2xl bg-green-500/10 text-center">
                 <p class="text-xs text-green-400 font-bold">💵 Bạn đã chọn thanh toán tiền mặt tại quầy.</p>
                 <p class="text-[11px] text-white/60 mt-1">Vui lòng xuất trình mã check-in và thanh toán cho lễ tân khi đến sân.</p>
            </div>
            <?php endif; ?>

            <div class="flex gap-3">
                <a href="index.php?action=my_bookings" class="w-1/2 inline-flex items-center justify-center bg-[#0b1116] hover:bg-white/5 border border-white/10 text-white font-bold py-3 px-4 rounded-xl text-xs transition">
                    Xem Lịch Sử Đặt
                </a>
                <a href="index.php" class="w-1/2 inline-flex items-center justify-center bg-[#d8ff3e] hover:bg-[#c2ea2d] text-slate-950 font-black py-3 px-4 rounded-xl text-xs transition shadow-lg">
                    Về Trang Chủ
                </a>
            </div>
        </div>
    </div>

    <script>
    let pollInterval = null;
    const bookingId = <?php echo (int)$bId; ?>;
    const isAlreadyPaid = <?php echo $isPaid ? 'true' : 'false'; ?>;

    function applyPaymentSuccessUI(checkinCode, paidAt, transCode) {
        // 1. Chuyển đổi màu vạch trang trí phía trên
        const topDecor = document.getElementById('top-decor');
        if (topDecor) {
            topDecor.className = 'absolute top-0 left-0 w-full h-2 bg-gradient-to-r from-emerald-400 to-green-500';
        }

        // 2. Chuyển đổi Icon tròn trên cùng
        const topIconBox = document.getElementById('top-icon-box');
        if (topIconBox) {
            topIconBox.className = 'mx-auto flex items-center justify-center h-20 w-20 rounded-full bg-emerald-500/20 text-emerald-400 border border-emerald-500/30 mb-5 animate-bounce';
            topIconBox.innerHTML = '<svg class="h-10 w-10" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2.5" d="M5 13l4 4L19 7"></path></svg>';
        }

        // 3. Đổi Tiêu đề
        const pageTitle = document.getElementById('page-title');
        if (pageTitle) {
            pageTitle.className = 'text-2xl md:text-3xl font-black text-white mb-1.5';
            pageTitle.innerText = 'Đặt Sân & Thanh Toán Thành Công!';
        }
        const pageSubtitle = document.getElementById('page-subtitle');
        if (pageSubtitle) {
            pageSubtitle.innerText = 'Giao dịch VietQR Napas 24/7 đã được xác nhận. Lịch sân đã được khóa giữ chỗ!';
        }

        // 4. Mở khóa Mã Check-in Card
        const checkinCard = document.getElementById('checkin-card');
        const checkinLabel = document.getElementById('checkin-label');
        const checkinCodeDisplay = document.getElementById('checkin-code-display');
        const checkinDesc = document.getElementById('checkin-desc');

        if (checkinCard) {
            checkinCard.className = 'bg-gradient-to-r from-green-600 to-emerald-600 text-white p-4 rounded-2xl mb-6 shadow-lg text-center transition-all duration-300';
        }
        if (checkinLabel) {
            checkinLabel.className = 'text-xs uppercase tracking-widest font-black text-green-100 flex items-center justify-center gap-1.5';
            checkinLabel.innerHTML = '<span>🎟️</span> Mã Check-in Nhận Sân';
        }
        if (checkinCodeDisplay) {
            checkinCodeDisplay.className = 'text-3xl font-black tracking-widest my-1.5 font-mono text-white';
            checkinCodeDisplay.innerText = checkinCode || '<?php echo htmlspecialchars($checkinCode); ?>';
        }
        if (checkinDesc) {
            checkinDesc.className = 'text-[11px] text-green-100';
            checkinDesc.innerText = 'Đưa mã này cho nhân viên lễ tân để vào sân nhanh chóng';
        }

        // 5. Thay đổi khung QR thành Biên Lai Thanh Toán (Ẩn hoàn toàn ảnh QR)
        const container = document.getElementById('vietqr-container');
        if (container) {
            const finalTransCode = transCode || ('MB_' + bookingId + '_OK');
            const finalPaidAt = paidAt || new Date().toLocaleTimeString('vi-VN') + ' ' + new Date().toLocaleDateString('vi-VN');

            container.className = 'mb-6 p-5 border-2 border-emerald-500/60 rounded-2xl bg-emerald-950/30 text-center relative overflow-hidden transition-all duration-300 shadow-[0_0_30px_rgba(16,185,129,0.25)]';
            container.innerHTML = `
                <div class="py-2">
                    <div class="w-12 h-12 rounded-full bg-emerald-500/20 border border-emerald-500/40 flex items-center justify-center text-emerald-400 text-2xl mx-auto mb-2">
                        ✓
                    </div>
                    <h4 class="text-base font-black text-white">ĐÃ THANH TOÁN THÀNH CÔNG</h4>
                    <p class="text-xs text-emerald-300 font-bold mt-1">Giao dịch VietQR Napas 24/7 đã được xác nhận</p>
                    
                    <div class="mt-4 p-3 bg-black/40 border border-white/10 rounded-xl text-left text-xs space-y-1.5 text-white/80">
                        <div class="flex justify-between items-center">
                            <span class="text-white/50">Trạng thái:</span>
                            <span class="font-bold text-emerald-400">ĐÃ THANH TOÁN (PAID)</span>
                        </div>
                        <div class="flex justify-between items-center">
                            <span class="text-white/50">Ngân hàng nhận:</span>
                            <span class="font-bold text-white"><?php echo SMASHHUB_BANK_ID; ?> (Napas 24/7)</span>
                        </div>
                        <div class="flex justify-between items-center">
                            <span class="text-white/50">Mã đơn đặt:</span>
                            <span class="font-mono font-bold text-cyan-300">#` + bookingId + `</span>
                        </div>
                        <div class="flex justify-between items-center">
                            <span class="text-white/50">Mã giao dịch:</span>
                            <span class="font-mono font-bold text-[#d8ff3e]">` + finalTransCode + `</span>
                        </div>
                        <div class="flex justify-between items-center">
                            <span class="text-white/50">Thời gian nhận:</span>
                            <span class="text-white/90">` + finalPaidAt + `</span>
                        </div>
                    </div>
                </div>
            `;
        }

        if (typeof window.showToast === 'function') {
            window.showToast('🎉 Đã nhận chuyển khoản VietQR thành công! Đơn đặt sân đã được kích hoạt.', 'success');
        }
    }

    // Tự động Polling kiểm tra biến động số dư mỗi 1.5 giây
    function startRealtimePaymentPolling() {
        if (!bookingId || isAlreadyPaid) return;

        pollInterval = setInterval(() => {
            fetch('index.php?action=api_check_booking_status&id=' + encodeURIComponent(bookingId))
                .then(res => res.json())
                .then(data => {
                    // CHỈ KHI PAYMENT_STATUS THỰC SỰ LÀ 'paid' (is_paid === true)
                    if (data.success && data.is_paid === true && data.payment_status === 'paid') {
                        clearInterval(pollInterval);
                        applyPaymentSuccessUI(data.checkin_code, data.paid_at, data.transaction_code);
                    }
                })
                .catch(err => console.error('Polling error:', err));
        }, 1500);
    }

    <?php if($isVietQr && !$isPaid): ?>
        // Bắt đầu lắng nghe Webhook ngân hàng
        startRealtimePaymentPolling();
    <?php endif; ?>
    </script>
</body>
</html>
