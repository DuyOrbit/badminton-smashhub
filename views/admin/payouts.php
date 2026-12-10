<?php
/**
 * View: Quản Lý Đối Soát & Chi Trả Doanh Thu Cho Chủ Sân (Admin Payouts Management)
 * Tích hợp tính năng Quét VietQR Ngược để Admin 1-click giải ngân từ app ngân hàng.
 */
?>
<div class="max-w-7xl mx-auto space-y-8">
    <!-- Header -->
    <div class="flex flex-col md:flex-row md:items-center justify-between gap-4">
        <div>
            <div class="flex items-center gap-2">
                <span class="px-2.5 py-0.5 rounded-full text-[11px] font-black uppercase bg-purple-500/20 text-purple-300 border border-purple-500/30">Hệ Thống Đối Soát Sàn</span>
                <span class="text-xs text-white/50">Mô hình Platform Escrow & Settlement</span>
            </div>
            <h1 class="text-3xl font-extrabold text-white mt-1">Duyệt Chi Trả Doanh Thu Chủ Sân</h1>
            <p class="text-white/60 text-sm mt-1">Quản lý và giải ngân doanh thu cho các chủ cụm sân cầu lông đối tác.</p>
        </div>
        <div class="flex items-center gap-3">
            <a href="index.php?action=admin_dashboard" class="px-4 py-2.5 rounded-xl text-sm font-bold bg-[#121b21] border border-white/10 text-white/80 hover:text-white hover:bg-white/5 transition">
                ← Dashboard Admin
            </a>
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

    <!-- Overview Stats -->
    <div class="grid grid-cols-1 sm:grid-cols-3 gap-5">
        <!-- Chờ giải ngân -->
        <div class="bg-gradient-to-br from-[#121b21] to-[#261f10] border-2 border-amber-500/40 rounded-2xl p-5 shadow-lg">
            <div class="flex items-center justify-between">
                <span class="text-xs font-bold text-amber-400 uppercase tracking-wider">Cần Chi Trả (Chờ Duyệt)</span>
                <span class="px-2 py-0.5 rounded-full text-[11px] font-black bg-amber-500/20 text-amber-300">
                    <?php echo $pendingCount; ?> yêu cầu
                </span>
            </div>
            <div class="mt-3 flex items-baseline gap-2">
                <span class="text-3xl font-black text-white"><?php echo number_format($totalPending, 0, ',', '.'); ?></span>
                <span class="text-lg font-bold text-amber-400">đ</span>
            </div>
            <p class="text-[11px] text-white/50 mt-2">Cần quét VietQR hoặc chuyển khoản cho chủ sân.</p>
        </div>

        <!-- Đã giải ngân -->
        <div class="bg-[#121b21] border border-white/10 rounded-2xl p-5">
            <div class="flex items-center justify-between">
                <span class="text-xs font-bold text-emerald-400 uppercase tracking-wider">Đã Giải Ngân Thành Công</span>
                <span class="text-lg">✅</span>
            </div>
            <div class="mt-3 flex items-baseline gap-2">
                <span class="text-3xl font-black text-white"><?php echo number_format($totalPaid, 0, ',', '.'); ?></span>
                <span class="text-lg font-bold text-emerald-400">đ</span>
            </div>
            <p class="text-[11px] text-white/50 mt-2">Tổng số tiền nền tảng đã chi trả cho đối tác.</p>
        </div>

        <!-- Tổng yêu cầu -->
        <div class="bg-[#121b21] border border-white/10 rounded-2xl p-5">
            <div class="flex items-center justify-between">
                <span class="text-xs font-bold text-purple-400 uppercase tracking-wider">Tổng Lệnh Yêu Cầu</span>
                <span class="text-lg">📊</span>
            </div>
            <div class="mt-3 flex items-baseline gap-2">
                <span class="text-3xl font-black text-white"><?php echo count($requests); ?></span>
                <span class="text-sm font-bold text-white/60">lệnh</span>
            </div>
            <p class="text-[11px] text-white/50 mt-2">Bao gồm các lệnh thành công và từ chối.</p>
        </div>
    </div>

    <!-- Requests Table -->
    <div class="bg-[#121b21] border border-white/10 rounded-2xl overflow-hidden shadow-xl">
        <div class="p-5 border-b border-white/10 flex flex-col sm:flex-row sm:items-center justify-between gap-3">
            <div>
                <h2 class="text-lg font-black text-white flex items-center gap-2">
                    <span>📋 Danh Sách Yêu Cầu Rút Tiền Từ Chủ Sân</span>
                    <span class="text-xs bg-white/10 px-2.5 py-0.5 rounded-full text-white/70"><?php echo count($requests); ?> lệnh</span>
                </h2>
                <p class="text-xs text-white/50 mt-1">Admin có thể mở QR để quét chuyển khoản 24/7 trực tiếp từ app ngân hàng.</p>
            </div>
        </div>

        <div class="overflow-x-auto">
            <table class="w-full text-left text-sm text-white/80">
                <thead class="bg-[#0b1116] text-[11px] font-black uppercase tracking-wider text-white/50 border-b border-white/10">
                    <tr>
                        <th class="py-3.5 px-4">Mã Lệnh</th>
                        <th class="py-3.5 px-4">Chủ Sân Đối Tác</th>
                        <th class="py-3.5 px-4">Số Tiền Rút</th>
                        <th class="py-3.5 px-4">Thông Tin Nhận Tiền</th>
                        <th class="py-3.5 px-4">Ngày Yêu Cầu</th>
                        <th class="py-3.5 px-4 text-center">Trạng Thái</th>
                        <th class="py-3.5 px-4 text-center">Hành Động</th>
                    </tr>
                </thead>
                <tbody class="divide-y divide-white/5" id="admin-payout-tbody">
                    <?php if(empty($requests)): ?>
                        <tr>
                            <td colspan="7" class="text-center py-12 text-white/40 text-sm">
                                Hiện tại không có yêu cầu rút tiền nào từ các chủ sân.
                            </td>
                        </tr>
                    <?php else: ?>
                        <?php foreach($requests as $r): 
                            $isPending = ($r['status'] === 'pending');
                            // Chuan hoa ten ngan hang thanh ma vietqr co the hieu hoac truyen raw
                            $bankCode = urlencode(trim($r['bank_name']));
                            $accNo = urlencode(trim($r['bank_account']));
                            $holder = urlencode(trim($r['account_holder']));
                            $amt = (int)$r['amount'];
                            $memo = urlencode("SMASHPAY " . $r['id']);
                            $qrUrl = "https://img.vietqr.io/image/{$bankCode}-{$accNo}-compact2.png?amount={$amt}&addInfo={$memo}&accountName={$holder}";
                        ?>
                            <tr class="hover:bg-white/[0.02] transition" id="row-payout-<?php echo $r['id']; ?>">
                                <td class="py-3.5 px-4 font-mono font-bold text-white">#PAY-<?php echo $r['id']; ?></td>
                                <td class="py-3.5 px-4">
                                    <div class="font-bold text-white"><?php echo htmlspecialchars($r['owner_name']); ?></div>
                                    <div class="text-xs text-white/50">SĐT: <?php echo htmlspecialchars($r['owner_phone'] ?: 'N/A'); ?> (<?php echo $r['pitch_count']; ?> sân)</div>
                                </td>
                                <td class="py-3.5 px-4 font-black text-lg text-[#d8ff3e]">
                                    <?php echo number_format($r['amount'], 0, ',', '.'); ?>đ
                                </td>
                                <td class="py-3.5 px-4 text-xs">
                                    <div class="font-bold text-white"><?php echo htmlspecialchars($r['bank_name']); ?></div>
                                    <div class="font-mono text-cyan-300 font-bold"><?php echo htmlspecialchars($r['bank_account']); ?></div>
                                    <div class="text-white/70 uppercase"><?php echo htmlspecialchars($r['account_holder']); ?></div>
                                </td>
                                <td class="py-3.5 px-4 text-xs text-white/70">
                                    <?php echo date('d/m/Y H:i', strtotime($r['created_at'])); ?>
                                </td>
                                <td class="py-3.5 px-4 text-center" id="status-cell-<?php echo $r['id']; ?>">
                                    <?php if($isPending): ?>
                                        <span class="inline-flex items-center gap-1.5 px-2.5 py-1 rounded-full text-[11px] font-bold bg-amber-500/20 text-amber-300 border border-amber-500/30">
                                            <span class="w-1.5 h-1.5 rounded-full bg-amber-400 animate-ping"></span>
                                            Chờ Duyệt
                                        </span>
                                    <?php elseif($r['status'] === 'completed'): ?>
                                        <span class="inline-flex items-center gap-1 px-2.5 py-1 rounded-full text-[11px] font-bold bg-emerald-500/20 text-emerald-300 border border-emerald-500/30">
                                            ✓ Đã Giải Ngân
                                        </span>
                                    <?php else: ?>
                                        <span class="inline-flex items-center gap-1 px-2.5 py-1 rounded-full text-[11px] font-bold bg-rose-500/20 text-rose-300 border border-rose-500/30">
                                            ✕ Đã Từ Chối
                                        </span>
                                    <?php endif; ?>
                                </td>
                                <td class="py-3.5 px-4 text-center" id="action-cell-<?php echo $r['id']; ?>">
                                    <?php if($isPending): ?>
                                        <div class="flex items-center justify-center gap-1.5">
                                            <!-- Button Mo QR Ngan Hang -->
                                            <button type="button" 
                                                    onclick="showPayoutQr(<?php echo htmlspecialchars(json_encode([
                                                        'id' => $r['id'],
                                                        'owner' => $r['owner_name'],
                                                        'amount' => $r['amount'],
                                                        'amount_formatted' => number_format($r['amount'], 0, ',', '.') . 'đ',
                                                        'bank' => $r['bank_name'],
                                                        'account' => $r['bank_account'],
                                                        'holder' => $r['account_holder'],
                                                        'memo' => "SMASHPAY " . $r['id'],
                                                        'qr' => $qrUrl
                                                    ]), ENT_QUOTES, 'UTF-8'); ?>)"
                                                    class="px-2.5 py-1.5 rounded-lg text-xs font-bold bg-cyan-500/20 text-cyan-300 hover:bg-cyan-500/30 border border-cyan-500/30 transition flex items-center gap-1">
                                                <span>📱 Quét QR</span>
                                            </button>
                                            
                                            <!-- Button Duyet 1-click -->
                                            <button type="button" onclick="quickApprove(<?php echo $r['id']; ?>)" 
                                                    class="px-2.5 py-1.5 rounded-lg text-xs font-bold bg-emerald-500/20 text-emerald-300 hover:bg-emerald-500/30 border border-emerald-500/30 transition">
                                                ✓ Duyệt
                                            </button>

                                            <!-- Button Tu Choi -->
                                            <button type="button" onclick="promptReject(<?php echo $r['id']; ?>)" 
                                                    class="px-2 py-1.5 rounded-lg text-xs font-bold bg-rose-500/10 text-rose-400 hover:bg-rose-500/20 transition">
                                                ✕
                                            </button>
                                        </div>
                                    <?php else: ?>
                                        <span class="text-xs text-white/40 italic">
                                            <?php echo htmlspecialchars($r['admin_note'] ?: 'Đã xử lý'); ?>
                                        </span>
                                    <?php endif; ?>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                    <?php endif; ?>
                </tbody>
            </table>
        </div>
    </div>

    <!-- Customer Refunds Table (Hoàn tiền cho khách khi hủy đơn VietQR / Bùng kèo) -->
    <?php
        $refundRequests = $refundRequests ?? [];
        $refundPendingCount = $refundPendingCount ?? 0;
        $refundTotalPending = $refundTotalPending ?? 0;
        $refundTotalPaid = $refundTotalPaid ?? 0;
    ?>
    <div class="bg-[#121b21] border border-cyan-500/20 rounded-2xl overflow-hidden shadow-xl">
        <div class="p-5 border-b border-white/10 flex flex-col sm:flex-row sm:items-center justify-between gap-3">
            <div>
                <h2 class="text-lg font-black text-white flex items-center gap-2">
                    <span>💸 Danh Sách Tiền Phải Hoàn Cho Khách Hàng</span>
                    <span class="text-xs bg-cyan-500/20 text-cyan-300 border border-cyan-500/30 px-2.5 py-0.5 rounded-full">
                        <?php echo $refundPendingCount; ?> chờ hoàn (<?php echo number_format($refundTotalPending, 0, ',', '.'); ?>đ)
                    </span>
                </h2>
                <p class="text-xs text-white/50 mt-1">Tự động sinh phiếu khi Chủ sân hủy đơn VietQR đã thanh toán hoặc xác nhận đối thủ bùng kèo (No-Show). Đã hoàn: <strong class="text-emerald-400"><?php echo number_format($refundTotalPaid, 0, ',', '.'); ?>đ</strong>.</p>
            </div>
        </div>

        <div class="overflow-x-auto">
            <table class="w-full text-left text-sm text-white/80">
                <thead class="bg-[#0b1116] text-[11px] font-black uppercase tracking-wider text-white/50 border-b border-white/10">
                    <tr>
                        <th class="py-3.5 px-4">Mã Hoàn</th>
                        <th class="py-3.5 px-4">Khách Hàng</th>
                        <th class="py-3.5 px-4">Số Tiền Hoàn</th>
                        <th class="py-3.5 px-4">Tài Khoản Nhận / Liên Hệ</th>
                        <th class="py-3.5 px-4">Lý Do & Ngày Tạo</th>
                        <th class="py-3.5 px-4 text-center">Trạng Thái</th>
                        <th class="py-3.5 px-4 text-center">Hành Động</th>
                    </tr>
                </thead>
                <tbody class="divide-y divide-white/5" id="admin-refund-tbody">
                    <?php if(empty($refundRequests)): ?>
                        <tr>
                            <td colspan="7" class="text-center py-10 text-white/40 text-sm">
                                Hiện tại không có phiếu hoàn tiền nào cho khách hàng.
                            </td>
                        </tr>
                    <?php else: ?>
                        <?php foreach($refundRequests as $rr):
                            $isRefPending = ($rr['status'] === 'pending');
                            $refBank = trim($rr['resolved_bank_name'] ?? '');
                            $refAcc = trim($rr['resolved_bank_account'] ?? '');
                            $refHolder = trim($rr['resolved_account_holder'] ?? '');
                            $hasBankInfo = ($refBank !== '' && $refAcc !== '');
                            $refAmountInt = (int)$rr['amount'];
                            $refMemo = "HOAN TIEN SMASHHUB REF" . $rr['id'];
                            $refQrUrl = $hasBankInfo
                                ? "https://img.vietqr.io/image/" . urlencode($refBank) . "-" . urlencode($refAcc) . "-compact2.png?amount={$refAmountInt}&addInfo=" . urlencode($refMemo) . "&accountName=" . urlencode($refHolder ?: $rr['customer_name'])
                                : '';
                        ?>
                        <tr class="hover:bg-white/[0.02] transition" id="refund-row-<?php echo $rr['id']; ?>">
                            <td class="py-4 px-4 font-mono font-bold text-cyan-300">#REF-<?php echo $rr['id']; ?></td>
                            <td class="py-4 px-4">
                                <div class="font-bold text-white"><?php echo htmlspecialchars($rr['customer_name']); ?></div>
                                <div class="text-xs text-white/50">SĐT: <?php echo htmlspecialchars($rr['customer_phone'] ?: 'Chưa có'); ?></div>
                            </td>
                            <td class="py-4 px-4">
                                <span class="font-black text-base text-[#d8ff3e]"><?php echo number_format($rr['amount'], 0, ',', '.'); ?>đ</span>
                            </td>
                            <td class="py-4 px-4">
                                <?php if($hasBankInfo): ?>
                                    <div class="font-bold text-white text-xs"><?php echo htmlspecialchars($refBank); ?></div>
                                    <div class="font-mono text-cyan-300 font-bold text-xs"><?php echo htmlspecialchars($refAcc); ?></div>
                                    <div class="text-[11px] text-white/60 uppercase"><?php echo htmlspecialchars($refHolder ?: $rr['customer_name']); ?></div>
                                <?php else: ?>
                                    <span class="inline-block px-2 py-0.5 rounded bg-amber-500/15 text-amber-300 text-[11px] font-bold">Chưa lưu STK</span>
                                    <div class="text-[11px] text-white/50 mt-0.5">Liên hệ SĐT <?php echo htmlspecialchars($rr['customer_phone'] ?: 'khách'); ?> để lấy STK</div>
                                <?php endif; ?>
                            </td>
                            <td class="py-4 px-4 max-w-xs">
                                <div class="text-xs text-white/80"><?php echo htmlspecialchars($rr['reason'] ?? ''); ?></div>
                                <div class="text-[11px] text-white/40 mt-0.5"><?php echo date('H:i d/m/Y', strtotime($rr['created_at'])); ?></div>
                            </td>
                            <td class="py-4 px-4 text-center" id="refund-status-cell-<?php echo $rr['id']; ?>">
                                <?php if($isRefPending): ?>
                                    <span class="inline-flex items-center gap-1 px-2.5 py-1 rounded-full text-[11px] font-bold bg-amber-500/20 text-amber-300 border border-amber-500/30">⏳ Chờ Hoàn Tiền</span>
                                <?php elseif($rr['status'] === 'completed'): ?>
                                    <span class="inline-flex items-center gap-1 px-2.5 py-1 rounded-full text-[11px] font-bold bg-emerald-500/20 text-emerald-300 border border-emerald-500/30">✓ Đã Hoàn Tiền</span>
                                <?php else: ?>
                                    <span class="inline-flex items-center gap-1 px-2.5 py-1 rounded-full text-[11px] font-bold bg-rose-500/20 text-rose-300 border border-rose-500/30">✕ Từ Chối</span>
                                <?php endif; ?>
                            </td>
                            <td class="py-4 px-4 text-center" id="refund-action-cell-<?php echo $rr['id']; ?>">
                                <?php if($isRefPending): ?>
                                    <div class="flex flex-wrap items-center justify-center gap-1.5">
                                        <?php if($hasBankInfo): ?>
                                            <button type="button" onclick='showPayoutQr(<?php echo json_encode([
                                                "mode" => "refund",
                                                "id" => (int)$rr["id"],
                                                "owner" => $rr["customer_name"],
                                                "amount_formatted" => number_format($rr["amount"], 0, ",", ".") . "đ",
                                                "bank" => $refBank,
                                                "account" => $refAcc,
                                                "holder" => $refHolder ?: $rr["customer_name"],
                                                "memo" => $refMemo,
                                                "qr" => $refQrUrl
                                            ], JSON_UNESCAPED_UNICODE); ?>)' class="px-2.5 py-1.5 rounded-lg text-[11px] font-black bg-cyan-500/20 text-cyan-300 border border-cyan-500/30 hover:bg-cyan-500/30 transition">
                                                📱 QR Hoàn Tiền
                                            </button>
                                        <?php endif; ?>
                                        <button type="button" onclick="quickApproveRefund(<?php echo (int)$rr['id']; ?>)" class="px-2.5 py-1.5 rounded-lg text-[11px] font-black bg-emerald-500 text-black hover:bg-emerald-400 transition">
                                            ✓ Đã Hoàn
                                        </button>
                                        <button type="button" onclick="promptRejectRefund(<?php echo (int)$rr['id']; ?>)" class="px-2.5 py-1.5 rounded-lg text-[11px] font-bold bg-rose-500/20 text-rose-300 border border-rose-500/30 hover:bg-rose-500/30 transition">
                                            ✕ Từ Chối
                                        </button>
                                    </div>
                                <?php else: ?>
                                    <span class="text-xs text-white/40 italic"><?php echo htmlspecialchars($rr['admin_note'] ?: 'Đã xử lý'); ?></span>
                                <?php endif; ?>
                            </td>
                        </tr>
                        <?php endforeach; ?>
                    <?php endif; ?>
                </tbody>
            </table>
        </div>
    </div>
</div>

<!-- Modal Quét QR Chi Trả Ngược (Reverse VietQR) -->
<div id="qrModal" class="fixed inset-0 z-50 flex items-center justify-center p-4 bg-black/85 backdrop-blur-md hidden">
    <div class="bg-[#121b21] border border-white/10 rounded-2xl max-w-md w-full p-6 shadow-2xl relative">
        <button type="button" onclick="closeQrModal()" class="absolute top-4 right-4 text-white/50 hover:text-white text-xl">✕</button>
        
        <div class="text-center mb-4">
            <span class="px-2.5 py-0.5 rounded-full text-[10px] font-black uppercase bg-[#d8ff3e]/20 text-[#d8ff3e] border border-[#d8ff3e]/30">
                Chuyển Khoản Cho Chủ Sân
            </span>
            <h3 class="text-xl font-black text-white mt-1" id="m-owner-name">Chủ Sân</h3>
            <p class="text-xs text-white/50">Mở app ngân hàng bất kỳ để quét mã VietQR tự động điền STK & Nội Dung</p>
        </div>

        <!-- Khung ảnh QR VietQR -->
        <div class="bg-white p-4 rounded-2xl flex flex-col items-center justify-center shadow-inner mx-auto max-w-[280px]">
            <img id="m-qr-img" src="" alt="VietQR Chi Trả" class="w-full h-auto object-contain rounded-lg">
            <span class="text-[10px] font-bold text-gray-500 mt-2 uppercase tracking-wider">Napas 24/7 Chuẩn Quốc Gia</span>
        </div>

        <!-- Thông tin chi tiết -->
        <div class="mt-4 p-3 rounded-xl bg-[#0b1116] border border-white/5 space-y-2 text-xs">
            <div class="flex justify-between items-center">
                <span class="text-white/50">Số tiền:</span>
                <span class="font-black text-[#d8ff3e] text-base" id="m-amount">0đ</span>
            </div>
            <div class="flex justify-between items-center">
                <span class="text-white/50">Ngân hàng:</span>
                <span class="font-bold text-white" id="m-bank"></span>
            </div>
            <div class="flex justify-between items-center">
                <span class="text-white/50">Số tài khoản:</span>
                <span class="font-mono font-bold text-cyan-300" id="m-account"></span>
            </div>
            <div class="flex justify-between items-center">
                <span class="text-white/50">Chủ tài khoản:</span>
                <span class="font-bold text-white uppercase" id="m-holder"></span>
            </div>
            <div class="flex justify-between items-center">
                <span class="text-white/50">Nội dung CK:</span>
                <span class="font-mono font-bold text-amber-400" id="m-memo"></span>
            </div>
        </div>

        <!-- Nút hành động xác nhận duyệt -->
        <div class="mt-5 flex items-center gap-3">
            <button type="button" onclick="closeQrModal()" class="flex-1 px-4 py-2.5 rounded-xl text-xs font-bold bg-[#0b1116] border border-white/10 text-white/70 hover:text-white transition">
                Đóng
            </button>
            <button type="button" id="m-btn-approve" onclick="approveFromModal()" class="flex-1 px-4 py-2.5 rounded-xl text-xs font-black bg-emerald-500 text-black hover:bg-emerald-400 shadow-[2px_2px_0_#065f46] transition">
                ✓ Đã Chuyển & Duyệt
            </button>
        </div>
    </div>
</div>

<script>
var currentQrData = null;

function showPayoutQr(data) {
    currentQrData = data;
    document.getElementById('m-owner-name').innerText = data.owner;
    document.getElementById('m-amount').innerText = data.amount_formatted;
    document.getElementById('m-bank').innerText = data.bank;
    document.getElementById('m-account').innerText = data.account;
    document.getElementById('m-holder').innerText = data.holder;
    document.getElementById('m-memo').innerText = data.memo;
    document.getElementById('m-qr-img').src = data.qr;
    document.getElementById('qrModal').classList.remove('hidden');
}

function closeQrModal() {
    document.getElementById('qrModal').classList.add('hidden');
    currentQrData = null;
}

function approveFromModal() {
    if (!currentQrData) return;
    if (currentQrData.mode === 'refund') {
        processRefundAjax(currentQrData.id, 'completed', 'Admin đã quét VietQR hoàn tiền thành công cho khách hàng.');
    } else {
        processPayoutAjax(currentQrData.id, 'completed', 'Admin đã quét VietQR chuyển khoản thành công.');
    }
    closeQrModal();
}

function quickApproveRefund(id) {
    if (confirm('Xác nhận bạn đã chuyển khoản hoàn tiền cho khách và đóng phiếu #REF-' + id + '?')) {
        processRefundAjax(id, 'completed', 'Admin đã chuyển khoản hoàn tiền thành công qua ngân hàng.');
    }
}

function promptRejectRefund(id) {
    var reason = prompt('Nhập lý do từ chối phiếu hoàn tiền #REF-' + id + ':');
    if (reason !== null && reason.trim() !== '') {
        processRefundAjax(id, 'rejected', reason.trim());
    }
}

function processRefundAjax(id, status, note) {
    var formData = new FormData();
    formData.append('id', id);
    formData.append('status', status);
    formData.append('admin_note', note || '');
    formData.append('is_ajax', '1');
    formData.append('csrf_token', window.csrfToken || '');

    fetch('index.php?action=admin_process_refund', {
        method: 'POST',
        headers: {
            'X-Requested-With': 'XMLHttpRequest',
            'X-CSRF-Token': window.csrfToken || ''
        },
        body: formData
    })
    .then(function(res) { return res.json(); })
    .then(function(data) {
        if (data.success) {
            if (typeof window.showToast === 'function') {
                window.showToast(data.message, 'success');
            } else {
                alert(data.message);
            }
            var statusCell = document.getElementById('refund-status-cell-' + id);
            var actionCell = document.getElementById('refund-action-cell-' + id);
            if (statusCell) {
                statusCell.innerHTML = (status === 'completed')
                    ? '<span class="inline-flex items-center gap-1 px-2.5 py-1 rounded-full text-[11px] font-bold bg-emerald-500/20 text-emerald-300 border border-emerald-500/30">✓ Đã Hoàn Tiền</span>'
                    : '<span class="inline-flex items-center gap-1 px-2.5 py-1 rounded-full text-[11px] font-bold bg-rose-500/20 text-rose-300 border border-rose-500/30">✕ Từ Chối</span>';
            }
            if (actionCell) {
                actionCell.innerHTML = '<span class="text-xs text-white/40 italic">' + (note || 'Đã xử lý') + '</span>';
            }
            setTimeout(function() { window.location.reload(); }, 1500);
        } else {
            if (typeof window.showToast === 'function') {
                window.showToast(data.message, 'error');
            } else {
                alert(data.message);
            }
        }
    })
    .catch(function() {
        if (typeof window.showToast === 'function') {
            window.showToast('Lỗi kết nối khi xử lý hoàn tiền.', 'error');
        }
    });
}

function quickApprove(id) {
    if (confirm('Xác nhận bạn đã chuyển khoản số tiền này cho chủ sân và muốn DUYỆT yêu cầu #PAY-' + id + '?')) {
        processPayoutAjax(id, 'completed', 'Admin đã chuyển khoản thành công qua ngân hàng.');
    }
}

function promptReject(id) {
    var reason = prompt('Nhập lý do từ chối yêu cầu #PAY-' + id + ' (Ví dụ: Sai số tài khoản, thông tin không khớp):');
    if (reason !== null && reason.trim() !== '') {
        processPayoutAjax(id, 'rejected', reason.trim());
    }
}

function processPayoutAjax(id, status, note) {
    var formData = new FormData();
    formData.append('id', id);
    formData.append('status', status);
    formData.append('admin_note', note || '');
    formData.append('is_ajax', '1');
    formData.append('csrf_token', window.csrfToken || '');

    fetch('index.php?action=admin_process_payout', {
        method: 'POST',
        headers: {
            'X-Requested-With': 'XMLHttpRequest',
            'X-CSRF-Token': window.csrfToken || ''
        },
        body: formData
    })
    .then(function(res) { return res.json(); })
    .then(function(data) {
        if (data.success) {
            if (typeof window.showToast === 'function') {
                window.showToast(data.message, 'success');
            } else {
                alert(data.message);
            }
            // Update row UI immediately without reload
            var statusCell = document.getElementById('status-cell-' + id);
            var actionCell = document.getElementById('action-cell-' + id);
            if (statusCell) {
                if (status === 'completed') {
                    statusCell.innerHTML = '<span class="inline-flex items-center gap-1 px-2.5 py-1 rounded-full text-[11px] font-bold bg-emerald-500/20 text-emerald-300 border border-emerald-500/30">✓ Đã Giải Ngân</span>';
                } else {
                    statusCell.innerHTML = '<span class="inline-flex items-center gap-1 px-2.5 py-1 rounded-full text-[11px] font-bold bg-rose-500/20 text-rose-300 border border-rose-500/30">✕ Đã Từ Chối</span>';
                }
            }
            if (actionCell) {
                actionCell.innerHTML = '<span class="text-xs text-white/40 italic">' + (note || 'Đã xử lý') + '</span>';
            }
            // Reload after 1.5s to refresh totals
            setTimeout(function() {
                window.location.reload();
            }, 1500);
        } else {
            if (typeof window.showToast === 'function') {
                window.showToast(data.message, 'error');
            } else {
                alert(data.message);
            }
        }
    })
    .catch(function(err) {
        if (typeof window.showToast === 'function') {
            window.showToast('Lỗi kết nối khi duyệt chi trả.', 'error');
        } else {
            alert('Lỗi kết nối máy chủ.');
        }
    });
}
</script>
