<?php 
// Check if user has completed a booking
$bookingData = isset($_SESSION['last_booking']) ? $_SESSION['last_booking'] : null;

// Allow direct access if booking ID is passed via GET and valid
if (!$bookingData && isset($_GET['id'])) {
    $database = new Database();
    $db = $database->getConnection();
    $booking = new Booking($db);
    $bookingData = $booking->readOneWithPitchInfo((int)$_GET['id']);
}
?>
<!DOCTYPE html>
<html lang="vi">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Đặt Sân Thành Công - SmashHub</title>
    <script src="https://cdn.tailwindcss.com"></script>
    <style>
        body { font-family: system-ui, -apple-system, sans-serif; }
    </style>
</head>
<body class="bg-[#0b1116]/5 flex flex-col min-h-screen">

    <div class="flex-grow flex items-center justify-center p-4">
        <div class="bg-[#0b1116] rounded-3xl shadow-none max-w-lg w-full p-8 md:p-10 text-center relative overflow-hidden">
            <!-- Top Decoration -->
            <div class="absolute top-0 left-0 w-full h-3 bg-gradient-to-r from-green-400 to-green-600"></div>
            
            <div class="mx-auto flex items-center justify-center h-24 w-24 rounded-full bg-green-500/10 mb-6">
                <svg class="h-12 w-12 text-green-500" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                    <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M5 13l4 4L19 7"></path>
                </svg>
            </div>
            
            <h2 class="text-3xl font-black text-white mb-2">Đặt Sân Thành Công!</h2>
            <p class="text-white/60 mb-6 font-medium">Yêu cầu của bạn đã được hệ thống SmashHub ghi nhận.</p>

            <?php if($bookingData): 
                $isAlreadyPaid = (($bookingData['payment_status'] ?? '') === 'paid');
            ?>
            <!-- Check-in Code Card -->
            <div class="bg-gradient-to-r from-green-600 to-emerald-600 text-white p-4 rounded-2xl mb-6 shadow-lg text-center">
                <span class="text-xs uppercase tracking-widest font-bold text-green-100">Mã Check-in Nhận Sân</span>
                <div class="text-3xl font-black tracking-widest my-1 font-mono text-white"><?php echo htmlspecialchars($bookingData['checkin_code'] ?? 'CKIN-XXXX'); ?></div>
                <p class="text-[11px] text-green-100">Đưa mã này cho nhân viên bàn trực để vào sân nhanh chóng</p>
            </div>

            <div class="bg-[#0b1116]/5 rounded-2xl p-6 text-left mb-6 border border-white/5 shadow-inner">
                <h3 class="text-xs font-bold text-white/40 uppercase tracking-wider mb-4 border-b border-white/10 pb-2">Hóa Đơn Chi Tiết</h3>
                <ul class="space-y-3">
                    <li class="flex justify-between items-center"><span class="text-white/60 text-sm">Họ và tên</span> <span class="font-bold text-white"><?php echo htmlspecialchars($bookingData['name']); ?></span></li>
                    <li class="flex justify-between items-center"><span class="text-white/60 text-sm">Tên sân</span> <span class="font-bold text-white"><?php echo htmlspecialchars($bookingData['pitch_name']); ?></span></li>
                    <li class="flex justify-between items-center"><span class="text-white/60 text-sm">Vị trí sân con</span> <span class="font-black text-[#d8ff3e] bg-[#d8ff3e]/10 border border-[#d8ff3e]/30 px-2.5 py-0.5 rounded-lg text-xs">🏸 Sân số <?php echo str_pad((int)($bookingData['court_number'] ?? 1), 2, '0', STR_PAD_LEFT); ?></span></li>
                    <li class="flex justify-between items-center"><span class="text-white/60 text-sm">Ngày chơi cầu</span> <span class="font-bold text-white"><?php echo date('d/m/Y', strtotime($bookingData['date'])); ?></span></li>
                    <li class="flex justify-between items-center"><span class="text-white/60 text-sm">Khung giờ</span> <span class="font-bold text-white bg-[#0b1116]/10 px-2 py-1 rounded text-xs"><?php echo htmlspecialchars($bookingData['time']); ?></span></li>
                    
                    <?php if(!empty($bookingData['services_note'])): ?>
                    <li class="flex justify-between items-start pt-1">
                        <span class="text-white/60 text-sm">Dịch vụ thêm</span>
                        <span class="font-bold text-white text-right text-xs max-w-[200px]"><?php echo htmlspecialchars($bookingData['services_note']); ?></span>
                    </li>
                    <?php endif; ?>

                    <li class="flex justify-between items-center pt-1">
                        <span class="text-white/60 text-sm">Hình thức thanh toán</span>
                        <span class="font-bold text-xs px-2 py-1 rounded <?php echo ($bookingData['payment_method'] ?? '') == 'vietqr' ? 'bg-blue-100 text-blue-800' : 'bg-green-100 text-green-800'; ?>">
                            <?php echo ($bookingData['payment_method'] ?? '') == 'vietqr' ? '📱 VietQR / Chuyển khoản' : '💵 Tiền mặt tại sân'; ?>
                        </span>
                    </li>
                    
                    <li class="flex justify-between items-center pt-4 mt-2 border-t border-white/10 border-dashed">
                        <span class="font-bold text-white">Tổng Thanh Toán</span> 
                        <span class="font-black text-green-400 text-2xl"><?php echo number_format($bookingData['total_price'], 0, ',', '.'); ?>đ</span>
                    </li>
                </ul>
            </div>
            
            <!-- Payment QR Section -->
            <?php 
            if(($bookingData['payment_method'] ?? '') == 'vietqr'): 
                require_once __DIR__ . '/../config/payment.php';
                $bId = (int)($bookingData['booking_id'] ?? $bookingData['id'] ?? 0);
                $bPrice = (float)($bookingData['total_price'] ?? 0);
                $bMemo = 'SMASH ' . $bId;
                $realVietQrUrl = generateVietQrUrl($bPrice, $bMemo);
            ?>
            <div id="vietqr-container" class="mb-6 p-5 border-2 <?php echo $isAlreadyPaid ? 'border-emerald-500/60 bg-emerald-950/30 shadow-[0_0_30px_rgba(16,185,129,0.25)]' : 'border-dashed border-cyan-500/40 bg-cyan-950/20'; ?> rounded-2xl text-center relative overflow-hidden transition-all duration-300">
                
                <?php if($isAlreadyPaid): ?>
                    <!-- KHI ĐÃ THANH TOÁN THÀNH CÔNG -->
                    <div class="py-2">
                        <div class="w-14 h-14 rounded-full bg-emerald-500/20 border border-emerald-500/40 flex items-center justify-center text-emerald-400 text-3xl mx-auto mb-3">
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
                        </div>
                        <p class="text-[11px] text-white/50 mt-3">Lịch sân của bạn đã được chốt giữ chỗ. Vui lòng xuất trình mã check-in khi đến sân.</p>
                    </div>

                <?php else: ?>
                    <!-- KHI CHỜ QUÉT MÃ QR -->
                    <div id="unpaid-qr-block">
                        <div class="flex items-center justify-between mb-3">
                            <span class="text-xs font-black tracking-wider text-cyan-400 uppercase">Thanh Toán Trực Tuyến VietQR</span>
                            <span id="payment-status-badge" class="text-[11px] font-bold px-2.5 py-0.5 rounded-full bg-amber-500/20 text-amber-300 border border-amber-500/30 flex items-center gap-1.5">
                                <span class="w-1.5 h-1.5 rounded-full bg-amber-400 animate-ping"></span>
                                Chờ Chuyển Khoản
                            </span>
                        </div>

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
                                <span class="font-mono font-black text-white"><?php echo SMASHHUB_BANK_ACCOUNT; ?></span>
                            </div>
                            <div class="flex justify-between items-center pb-1 border-b border-white/10">
                                <span class="text-white/60">Chủ tài khoản:</span>
                                <span class="font-bold text-white"><?php echo SMASHHUB_BANK_HOLDER; ?></span>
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
                            ⚡ <em>Mở App Ngân Hàng bất kỳ quét mã QR trên. Hệ thống sẽ <strong>tự động kích hoạt đơn trong 1–3 giây</strong> ngay khi nhận được tiền!</em>
                        </div>
                    </div>
                <?php endif; ?>
            </div>
            <?php else: ?>
            <div class="mb-6 p-4 border border-green-500/30 rounded-2xl bg-green-500/10 text-center">
                 <p class="text-xs text-green-400 font-bold">💵 Bạn đã chọn thanh toán tiền mặt tại quầy trực tiếp.</p>
                 <p class="text-[11px] text-white/60 mt-1">Vui lòng thanh toán cho nhân viên khi check-in vào sân.</p>
            </div>
            <?php endif; ?>

            <?php 
                // Clear session after displaying
                unset($_SESSION['last_booking']);
            endif; 
            ?>

            <div class="flex gap-3">
                <a href="index.php?action=my_bookings" class="w-1/2 inline-flex items-center justify-center bg-[#0b1116]/10 hover:bg-[#0b1116]/20 border border-white/10 text-white font-bold py-3.5 px-4 rounded-xl text-sm transition-colors">
                    Xem Lịch Sử
                </a>
                <a href="index.php" class="w-1/2 inline-flex items-center justify-center bg-[#d8ff3e] hover:bg-[#c2ea2d] text-slate-950 font-black py-3.5 px-4 rounded-xl text-sm transition-colors shadow-lg">
                    Về Trang Chủ
                </a>
            </div>
        </div>
    </div>

    <script>
    let pollInterval = null;

    function applyPaymentSuccessUI(paidAt, transCode) {
        const container = document.getElementById('vietqr-container');
        if (container) {
            container.className = 'mb-6 p-5 border-2 border-emerald-500/60 rounded-2xl bg-emerald-950/30 text-center relative overflow-hidden transition-all duration-300 shadow-[0_0_30px_rgba(16,185,129,0.25)]';
            container.innerHTML = `
                <div class="py-2">
                    <div class="w-14 h-14 rounded-full bg-emerald-500/20 border border-emerald-500/40 flex items-center justify-center text-emerald-400 text-3xl mx-auto mb-3 animate-bounce">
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
                            <span class="text-white/50">Mã giao dịch:</span>
                            <span class="font-mono font-bold text-cyan-300">\${transCode || 'MB_NAPAS_247'}</span>
                        </div>
                        <div class="flex justify-between items-center">
                            <span class="text-white/50">Thời gian nhận:</span>
                            <span class="text-white/90">\${paidAt || 'Vừa xong'}</span>
                        </div>
                    </div>
                    <p class="text-[11px] text-white/50 mt-3">Lịch sân và vị trí sân con của bạn đã được chốt giữ chỗ thành công!</p>
                </div>
            `;
        }

        if (typeof window.showToast === 'function') {
            window.showToast('🎉 Đã nhận chuyển khoản VietQR thành công! Đơn đặt sân đã được kích hoạt.', 'success');
        }
    }

    // Tự động Polling kiểm tra biến động số dư mỗi 1.5 giây
    function startRealtimePaymentPolling(bookingId) {
        if (!bookingId) return;

        pollInterval = setInterval(() => {
            fetch('index.php?action=api_check_booking_status&id=' + encodeURIComponent(bookingId))
                .then(res => res.json())
                .then(data => {
                    if (data.success && data.is_paid) {
                        clearInterval(pollInterval);
                        applyPaymentSuccessUI(data.paid_at, data.transaction_code);
                    }
                })
                .catch(err => console.error('Polling error:', err));
        }, 1500);
    }

    <?php if(isset($bId) && !$isAlreadyPaid): ?>
        // Khởi chạy polling lắng nghe Webhook ngân hàng
        startRealtimePaymentPolling(<?php echo $bId; ?>);
    <?php endif; ?>
    </script>
</body>
</html>
