<?php
/**
 * View: Ví Doanh Thu & Đối Soát Chi Trả Dành Cho Chủ Sân (Owner Revenue & Payout)
 * Mô hình: Sàn Thu Hộ (Platform Escrow) - Phí sàn 5%
 */
?>
<div class="max-w-7xl mx-auto space-y-8">
    <!-- Header -->
    <div class="flex flex-col md:flex-row md:items-center justify-between gap-4">
        <div>
            <div class="flex items-center gap-2 flex-wrap">
                <span class="px-2.5 py-0.5 rounded-full text-[11px] font-black uppercase bg-[#d8ff3e]/20 text-[#d8ff3e] border border-[#d8ff3e]/30">Sàn Thu Hộ & Đối Soát</span>
                <span class="px-2.5 py-0.5 rounded-full text-[11px] font-bold bg-cyan-500/15 text-cyan-300 border border-cyan-500/30">Chu kỳ rút tiền: 1 lần / tháng (<?php echo htmlspecialchars($currentCycleLabel ?? ('Tháng ' . date('m/Y'))); ?>)</span>
                <span class="text-xs text-white/50">Phí sàn: <strong>5%</strong></span>
            </div>
            <h1 class="text-3xl font-extrabold text-white mt-1">Ví Doanh Thu & Đối Soát</h1>
            <p class="text-white/60 text-sm mt-1">Theo dõi doanh thu thực tế, phí sàn và gửi yêu cầu rút tiền định kỳ hàng tháng về tài khoản ngân hàng của bạn.</p>
        </div>
        <div class="flex items-center gap-3">
            <a href="index.php?action=owner_dashboard" class="px-4 py-2.5 rounded-xl text-sm font-bold bg-[#121b21] border border-white/10 text-white/80 hover:text-white hover:bg-white/5 transition">
                ← Dashboard
            </a>
            <?php if (!empty($hasMonthlyPayout)): ?>
                <button type="button" disabled title="Kỳ đối soát tiếp theo mở vào <?php echo htmlspecialchars($nextCycleDate ?? ''); ?>" class="px-5 py-2.5 rounded-xl text-sm font-bold bg-white/10 text-white/50 border border-white/10 cursor-not-allowed flex items-center gap-2">
                    🔒 Đã rút kỳ <?php echo htmlspecialchars($currentCycleLabel ?? ''); ?> (Kỳ sau: <?php echo htmlspecialchars($nextCycleDate ?? ''); ?>)
                </button>
            <?php else: ?>
                <button type="button" onclick="openPayoutModal()" class="px-5 py-2.5 rounded-xl text-sm font-black bg-[#d8ff3e] text-[#0b1116] hover:bg-[#bceb2f] shadow-[3px_3px_0_#73940f] transition flex items-center gap-2">
                    <svg class="w-4 h-4" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2.5" d="M12 6v6m0 0v6m0-6h6m-6 0H6"></path></svg>
                    Yêu Cầu Rút Tiền
                </button>
            <?php endif; ?>
        </div>
    </div>

    <!-- Alert Messages -->
    <?php if(!empty($_GET['msg'])): ?>
        <div class="bg-emerald-500/10 border border-emerald-500/30 rounded-2xl p-4 flex items-center gap-3 text-emerald-400">
            <svg class="w-5 h-5 shrink-0" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M5 13l4 4L19 7"></path></svg>
            <span class="font-bold text-sm"><?php echo htmlspecialchars($_GET['msg']); ?></span>
        </div>
    <?php endif; ?>

    <?php if(!empty($_GET['error'])): ?>
        <div class="bg-rose-500/10 border border-rose-500/30 rounded-2xl p-4 flex items-center gap-3 text-rose-400">
            <svg class="w-5 h-5 shrink-0" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 8v4m0 4h.01M21 12a9 9 0 11-18 0 9 9 0 0118 0z"></path></svg>
            <span class="font-bold text-sm"><?php echo htmlspecialchars($_GET['error']); ?></span>
        </div>
    <?php endif; ?>

    <!-- Overview Cards -->
    <div class="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-4 gap-5">
        <!-- Card 1: Số dư khả dụng (Highlight) -->
        <div class="relative bg-gradient-to-br from-[#121b21] to-[#1a2b24] border-2 border-[#d8ff3e]/40 rounded-2xl p-5 shadow-lg overflow-hidden">
            <div class="flex items-center justify-between">
                <span class="text-xs font-bold text-[#d8ff3e] uppercase tracking-wider">Số Dư Khả Dụng Có Thể Rút</span>
                <span class="w-2.5 h-2.5 rounded-full bg-[#d8ff3e] animate-pulse"></span>
            </div>
            <div class="mt-3 flex items-baseline gap-2">
                <span class="text-3xl font-black text-white" id="stat-available"><?php echo number_format($availableBalance, 0, ',', '.'); ?></span>
                <span class="text-lg font-bold text-[#d8ff3e]">đ</span>
            </div>
            <p class="text-[11px] text-white/50 mt-2">Đã trừ 5% phí sàn và các khoản đang chờ rút.</p>
        </div>

        <!-- Card 2: Đang chờ chuyển khoản -->
        <div class="bg-[#121b21] border border-amber-500/20 rounded-2xl p-5">
            <div class="flex items-center justify-between">
                <span class="text-xs font-bold text-amber-400 uppercase tracking-wider">Đang Chờ Admin Chuyển</span>
                <span class="text-lg">⏳</span>
            </div>
            <div class="mt-3 flex items-baseline gap-2">
                <span class="text-2xl font-black text-white"><?php echo number_format($totalPendingPayout, 0, ',', '.'); ?></span>
                <span class="text-sm font-bold text-amber-400">đ</span>
            </div>
            <p class="text-[11px] text-white/50 mt-2">Yêu cầu đã gửi, sàn đang kiểm tra và giải ngân.</p>
        </div>

        <!-- Card 3: Tổng doanh thu (Gross) -->
        <div class="bg-[#121b21] border border-white/10 rounded-2xl p-5">
            <div class="flex items-center justify-between">
                <span class="text-xs font-bold text-white/70 uppercase tracking-wider">Tổng Doanh Thu Sân (Gross)</span>
                <span class="text-lg">🏸</span>
            </div>
            <div class="mt-3 flex items-baseline gap-2">
                <span class="text-2xl font-black text-white"><?php echo number_format($grossRevenue, 0, ',', '.'); ?></span>
                <span class="text-sm font-bold text-white/60">đ</span>
            </div>
            <p class="text-[11px] text-white/50 mt-2">Tổng tiền khách đã thanh toán cho các đơn thành công.</p>
        </div>

        <!-- Card 4: Tổng đã thanh toán thành công -->
        <div class="bg-[#121b21] border border-white/10 rounded-2xl p-5">
            <div class="flex items-center justify-between">
                <span class="text-xs font-bold text-cyan-400 uppercase tracking-wider">Đã Rút Thành Công</span>
                <span class="text-lg">🏦</span>
            </div>
            <div class="mt-3 flex items-baseline gap-2">
                <span class="text-2xl font-black text-white"><?php echo number_format($totalWithdrawn, 0, ',', '.'); ?></span>
                <span class="text-sm font-bold text-cyan-400">đ</span>
            </div>
            <p class="text-[11px] text-white/50 mt-2">Phí sàn đã giữ lại: <strong class="text-white"><?php echo number_format($platformFee, 0, ',', '.'); ?>đ (5%)</strong></p>
        </div>
    </div>

    <!-- Payout Requests History -->
    <div class="bg-[#121b21] border border-white/10 rounded-2xl overflow-hidden">
        <div class="p-5 border-b border-white/10 flex flex-col sm:flex-row sm:items-center justify-between gap-3">
            <div>
                <h2 class="text-lg font-black text-white flex items-center gap-2">
                    <span>📋 Lịch Sử Yêu Cầu Rút Tiền</span>
                    <span class="text-xs bg-white/10 px-2.5 py-0.5 rounded-full text-white/70"><?php echo count($payoutRequests); ?> yêu cầu</span>
                </h2>
                <p class="text-xs text-white/50 mt-1">Các lệnh rút tiền gửi lên Admin sàn và biên lai giải ngân qua VietQR.</p>
            </div>
        </div>

        <div class="overflow-x-auto">
            <table class="w-full text-left text-sm text-white/80">
                <thead class="bg-[#0b1116] text-[11px] font-black uppercase tracking-wider text-white/50 border-b border-white/10">
                    <tr>
                        <th class="py-3.5 px-4">Mã Lệnh</th>
                        <th class="py-3.5 px-4">Ngày Yêu Cầu</th>
                        <th class="py-3.5 px-4">Số Tiền Rút</th>
                        <th class="py-3.5 px-4">Ngân Hàng Thụ Hưởng</th>
                        <th class="py-3.5 px-4">Số Tài Khoản</th>
                        <th class="py-3.5 px-4">Chủ Tài Khoản</th>
                        <th class="py-3.5 px-4 text-center">Trạng Thái</th>
                        <th class="py-3.5 px-4">Ghi Chú / Phản Hồi</th>
                    </tr>
                </thead>
                <tbody class="divide-y divide-white/5" id="payout-table-body">
                    <?php if(empty($payoutRequests)): ?>
                        <tr>
                            <td colspan="8" class="text-center py-10 text-white/40 text-sm">
                                Bạn chưa có yêu cầu rút tiền nào. Khi có số dư khả dụng, hãy bấm "Yêu Cầu Rút Tiền"!
                            </td>
                        </tr>
                    <?php else: ?>
                        <?php foreach($payoutRequests as $pr): ?>
                            <tr class="hover:bg-white/[0.02] transition">
                                <td class="py-3.5 px-4 font-mono font-bold text-white">#PAY-<?php echo $pr['id']; ?></td>
                                <td class="py-3.5 px-4 text-xs text-white/70"><?php echo date('d/m/Y H:i', strtotime($pr['created_at'])); ?></td>
                                <td class="py-3.5 px-4 font-black text-[#d8ff3e]"><?php echo number_format($pr['amount'], 0, ',', '.'); ?>đ</td>
                                <td class="py-3.5 px-4 font-bold text-white"><?php echo htmlspecialchars($pr['bank_name']); ?></td>
                                <td class="py-3.5 px-4 font-mono text-cyan-300"><?php echo htmlspecialchars($pr['bank_account']); ?></td>
                                <td class="py-3.5 px-4 uppercase text-xs font-semibold text-white/90"><?php echo htmlspecialchars($pr['account_holder']); ?></td>
                                <td class="py-3.5 px-4 text-center">
                                    <?php if($pr['status'] === 'pending'): ?>
                                        <span class="inline-flex items-center gap-1.5 px-2.5 py-1 rounded-full text-[11px] font-bold bg-amber-500/20 text-amber-300 border border-amber-500/30">
                                            <span class="w-1.5 h-1.5 rounded-full bg-amber-400 animate-ping"></span>
                                            Chờ Duyệt
                                        </span>
                                    <?php elseif($pr['status'] === 'completed'): ?>
                                        <span class="inline-flex items-center gap-1.5 px-2.5 py-1 rounded-full text-[11px] font-bold bg-emerald-500/20 text-emerald-300 border border-emerald-500/30">
                                            ✓ Đã Giải Ngân
                                        </span>
                                    <?php else: ?>
                                        <span class="inline-flex items-center gap-1.5 px-2.5 py-1 rounded-full text-[11px] font-bold bg-rose-500/20 text-rose-300 border border-rose-500/30">
                                            ✕ Bị Từ Chối
                                        </span>
                                    <?php endif; ?>
                                </td>
                                <td class="py-3.5 px-4 text-xs text-white/60">
                                    <?php echo htmlspecialchars($pr['admin_note'] ?: ($pr['status'] === 'pending' ? 'Sàn đang kiểm tra' : 'Không có')); ?>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                    <?php endif; ?>
                </tbody>
            </table>
        </div>
    </div>

    <!-- Settlement Bookings Table -->
    <div class="bg-[#121b21] border border-white/10 rounded-2xl overflow-hidden">
        <div class="p-5 border-b border-white/10 flex flex-col sm:flex-row sm:items-center justify-between gap-3">
            <div>
                <h2 class="text-lg font-black text-white flex items-center gap-2">
                    <span>🧾 Bảng Đối Soát Doanh Thu Từng Đơn Đặt Sân</span>
                    <span class="text-xs bg-white/10 px-2.5 py-0.5 rounded-full text-white/70"><?php echo count($bookings); ?> đơn thành công</span>
                </h2>
                <p class="text-xs text-white/50 mt-1">Minh bạch chi tiết từng khoản thu và 5% phí duy trì hệ thống SmashHub.</p>
            </div>
        </div>

        <div class="overflow-x-auto">
            <table class="w-full text-left text-sm text-white/80">
                <thead class="bg-[#0b1116] text-[11px] font-black uppercase tracking-wider text-white/50 border-b border-white/10">
                    <tr>
                        <th class="py-3.5 px-4">Mã Đơn</th>
                        <th class="py-3.5 px-4">Sân Thi Đấu</th>
                        <th class="py-3.5 px-4">Khách Hàng</th>
                        <th class="py-3.5 px-4">Ngày Đánh</th>
                        <th class="py-3.5 px-4">Khung Giờ</th>
                        <th class="py-3.5 px-4 text-right">Khách Trả (Gross)</th>
                        <th class="py-3.5 px-4 text-right">Phí Sàn (5%)</th>
                        <th class="py-3.5 px-4 text-right">Thực Nhận (95%)</th>
                        <th class="py-3.5 px-4 text-center">Thanh Toán</th>
                    </tr>
                </thead>
                <tbody class="divide-y divide-white/5">
                    <?php if(empty($bookings)): ?>
                        <tr>
                            <td colspan="9" class="text-center py-10 text-white/40 text-sm">
                                Chưa có đơn đặt sân nào hoàn thành.
                            </td>
                        </tr>
                    <?php else: ?>
                        <?php foreach($bookings as $b): 
                            $bGross = (float)$b['total_price'];
                            $bFee = $bGross * $commissionRate;
                            $bNet = $bGross - $bFee;
                        ?>
                            <tr class="hover:bg-white/[0.02] transition">
                                <td class="py-3.5 px-4 font-mono font-bold text-white">#<?php echo $b['id']; ?></td>
                                <td class="py-3.5 px-4 font-bold text-white"><?php echo htmlspecialchars($b['pitch_name']); ?></td>
                                <td class="py-3.5 px-4 text-white/80"><?php echo htmlspecialchars($b['customer_name'] ?? 'Khách vãng lai'); ?></td>
                                <td class="py-3.5 px-4 text-xs text-white/70"><?php echo date('d/m/Y', strtotime($b['booking_date'])); ?></td>
                                <td class="py-3.5 px-4 font-mono text-xs text-cyan-300"><?php echo substr($b['start_time'], 0, 5) . ' - ' . substr($b['end_time'], 0, 5); ?></td>
                                <td class="py-3.5 px-4 text-right font-bold text-white"><?php echo number_format($bGross, 0, ',', '.'); ?>đ</td>
                                <td class="py-3.5 px-4 text-right text-rose-400 font-semibold">-<?php echo number_format($bFee, 0, ',', '.'); ?>đ</td>
                                <td class="py-3.5 px-4 text-right font-black text-[#d8ff3e]"><?php echo number_format($bNet, 0, ',', '.'); ?>đ</td>
                                <td class="py-3.5 px-4 text-center">
                                    <span class="inline-flex items-center px-2 py-0.5 rounded text-[11px] font-bold bg-emerald-500/20 text-emerald-300">
                                        ✓ <?php echo strtoupper($b['payment_method'] ?? 'VIETQR'); ?>
                                    </span>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                    <?php endif; ?>
                </tbody>
            </table>
        </div>
    </div>
</div>

<!-- Modal Yêu Cầu Rút Tiền -->
<div id="payoutModal" class="fixed inset-0 z-50 flex items-center justify-center p-4 bg-black/80 backdrop-blur-sm hidden">
    <div class="bg-[#121b21] border border-white/10 rounded-2xl max-w-md w-full p-6 shadow-2xl relative">
        <button type="button" onclick="closePayoutModal()" class="absolute top-4 right-4 text-white/50 hover:text-white text-xl">✕</button>
        
        <div class="flex items-center gap-3 mb-5">
            <div class="w-10 h-10 rounded-xl bg-[#d8ff3e]/20 border border-[#d8ff3e]/30 flex items-center justify-center text-[#d8ff3e] text-lg font-bold">
                💰
            </div>
            <div>
                <h3 class="text-lg font-extrabold text-white">Yêu Cầu Rút Doanh Thu</h3>
                <p class="text-xs text-white/50">Giải ngân về tài khoản ngân hàng chính chủ của bạn</p>
            </div>
        </div>

        <form id="payoutForm" onsubmit="submitPayout(event)" class="space-y-4">
            <input type="hidden" name="is_ajax" value="1">

            <!-- Số dư khả dụng hiện tại -->
            <div class="p-3 rounded-xl bg-[#0b1116] border border-white/5 flex items-center justify-between text-xs">
                <span class="text-white/60">Số dư khả dụng hiện tại:</span>
                <span class="font-black text-[#d8ff3e] text-sm"><?php echo number_format($availableBalance, 0, ',', '.'); ?>đ</span>
            </div>

            <!-- Số tiền cần rút -->
            <div>
                <label class="block text-xs font-bold uppercase text-white/70 mb-1.5">Số Tiền Muốn Rút (VNĐ)</label>
                <div class="relative">
                    <input type="number" name="amount" id="payout_amount" min="10000" max="<?php echo (int)$availableBalance; ?>" step="1000"
                           value="<?php echo (int)$availableBalance; ?>" required
                           class="w-full bg-[#0b1116] border border-white/10 rounded-xl px-4 py-2.5 text-white font-mono font-bold text-lg focus:outline-none focus:border-[#d8ff3e]">
                    <button type="button" onclick="document.getElementById('payout_amount').value = '<?php echo (int)$availableBalance; ?>'" 
                            class="absolute right-2.5 top-1/2 -translate-y-1/2 px-2.5 py-1 rounded-lg text-[10px] font-black uppercase bg-[#d8ff3e]/20 text-[#d8ff3e] hover:bg-[#d8ff3e] hover:text-black transition">
                        Tất Cả
                    </button>
                </div>
            </div>

            <!-- Ngân hàng thụ hưởng -->
            <div>
                <label class="block text-xs font-bold uppercase text-white/70 mb-1.5">Ngân Hàng Thụ Hưởng</label>
                <input type="text" name="bank_name" id="payout_bank_name" placeholder="VD: MB Bank, Vietcombank, Techcombank..."
                       value="<?php echo htmlspecialchars($ownerUser['bank_name'] ?? ''); ?>" required
                       class="w-full bg-[#0b1116] border border-white/10 rounded-xl px-4 py-2.5 text-white text-sm focus:outline-none focus:border-[#d8ff3e]">
            </div>

            <!-- Số tài khoản -->
            <div>
                <label class="block text-xs font-bold uppercase text-white/70 mb-1.5">Số Tài Khoản Ngân Hàng</label>
                <input type="text" name="bank_account" id="payout_bank_account" placeholder="VD: 0384729182"
                       value="<?php echo htmlspecialchars($ownerUser['bank_account'] ?? ''); ?>" required
                       class="w-full bg-[#0b1116] border border-white/10 rounded-xl px-4 py-2.5 text-white font-mono text-sm focus:outline-none focus:border-[#d8ff3e]">
            </div>

            <!-- Tên chủ tài khoản -->
            <div>
                <label class="block text-xs font-bold uppercase text-white/70 mb-1.5">Tên Chủ Tài Khoản (In Hoa Không Dấu)</label>
                <input type="text" name="account_holder" id="payout_account_holder" placeholder="VD: NGUYEN VAN A"
                       value="<?php echo htmlspecialchars($ownerUser['bank_account_holder'] ?? ''); ?>" required
                       class="w-full bg-[#0b1116] border border-white/10 rounded-xl px-4 py-2.5 text-white uppercase text-sm focus:outline-none focus:border-[#d8ff3e]">
            </div>

            <div class="p-3 bg-amber-500/10 border border-amber-500/20 rounded-xl text-[11px] text-amber-300">
                ⚡ Sàn SmashHub sẽ chuyển khoản trực tiếp qua hệ thống Napas 24/7 trong vòng 24h sau khi kiểm tra biên lai đối soát.
            </div>

            <div class="flex items-center gap-3 pt-2">
                <button type="button" onclick="closePayoutModal()" class="flex-1 px-4 py-2.5 rounded-xl text-sm font-bold bg-[#0b1116] border border-white/10 text-white/70 hover:text-white transition">
                    Hủy Bỏ
                </button>
                <button type="submit" id="btnSubmitPayout" class="flex-1 px-4 py-2.5 rounded-xl text-sm font-black bg-[#d8ff3e] text-[#0b1116] hover:bg-[#bceb2f] shadow-[2px_2px_0_#73940f] transition">
                    Gửi Yêu Cầu
                </button>
            </div>
        </form>
    </div>
</div>

<script>
function openPayoutModal() {
    var available = <?php echo (float)$availableBalance; ?>;
    if (available <= 0) {
        if (typeof window.showToast === 'function') {
            window.showToast('Số dư khả dụng hiện tại là 0đ. Bạn chưa thể tạo yêu cầu rút tiền!', 'error');
        } else {
            alert('Số dư khả dụng hiện tại là 0đ. Bạn chưa thể tạo yêu cầu rút tiền!');
        }
        return;
    }
    document.getElementById('payoutModal').classList.remove('hidden');
}

function closePayoutModal() {
    document.getElementById('payoutModal').classList.add('hidden');
}

function submitPayout(e) {
    e.preventDefault();
    var form = document.getElementById('payoutForm');
    var btn = document.getElementById('btnSubmitPayout');
    var originalText = btn.innerText;
    
    btn.disabled = true;
    btn.innerText = 'Đang gửi...';

    var formData = new FormData(form);
    if (!formData.has('csrf_token')) {
        formData.append('csrf_token', window.csrfToken || '');
    }

    fetch('index.php?action=owner_request_payout', {
        method: 'POST',
        headers: {
            'X-Requested-With': 'XMLHttpRequest',
            'X-CSRF-Token': window.csrfToken || ''
        },
        body: formData
    })
    .then(function(res) { return res.json(); })
    .then(function(data) {
        btn.disabled = false;
        btn.innerText = originalText;
        if (data.success) {
            closePayoutModal();
            if (typeof window.showToast === 'function') {
                window.showToast(data.message, 'success');
            } else {
                alert(data.message);
            }
            // Tải lại sau 1.2s để cập nhật số dư và bảng
            setTimeout(function() {
                window.location.reload();
            }, 1200);
        } else {
            if (typeof window.showToast === 'function') {
                window.showToast(data.message, 'error');
            } else {
                alert(data.message);
            }
        }
    })
    .catch(function(err) {
        btn.disabled = false;
        btn.innerText = originalText;
        if (typeof window.showToast === 'function') {
            window.showToast('Có lỗi kết nối máy chủ. Vui lòng thử lại!', 'error');
        } else {
            alert('Có lỗi kết nối máy chủ.');
        }
    });
}
</script>
