<?php
/**
 * SmashHub - Ban Dieu Khien Webhook Thanh Toan Offline (Webhook Simulator GUI)
 * Dung de mo phong SePay / Casso ban Webhook trong moi truong Sandbox danh cho Admin
 */
if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

require_once __DIR__ . '/config/database.php';
require_once __DIR__ . '/config/payment.php';

// Chan truy cap neu khong bat PAYMENT_SANDBOX hoac khong phai admin
if (!defined('PAYMENT_SANDBOX') || !PAYMENT_SANDBOX || ($_SESSION['user_role'] ?? '') !== 'admin') {
    http_response_code(403);
    die('403 Forbidden: Chuc nang mo phong webhook chi kha dung khi PAYMENT_SANDBOX=true va dang nhap voi vai tro Admin.');
}

$database = new Database();
$db = $database->getConnection();

// Lấy danh sách 10 đơn đặt sân gần nhất chưa thanh toán để tiện test 1-click
$pendingBookings = [];
try {
    $stmt = $db->query("SELECT b.id, b.customer_name, b.customer_phone, b.total_price, b.booking_date, b.start_time, b.end_time, b.payment_status, b.status, p.name as pitch_name 
                        FROM bookings b 
                        JOIN pitches p ON b.pitch_id = p.id 
                        ORDER BY b.id DESC LIMIT 10");
    $pendingBookings = $stmt->fetchAll(PDO::FETCH_ASSOC);
} catch (\Exception $e) {}

// Lấy danh sách 5 vé cáp kèo gần nhất
$pendingTickets = [];
try {
    $stmt = $db->query("SELECT mt.id, mt.split_price, mt.payment_status, mt.status, u.name as user_name 
                        FROM match_tickets mt 
                        JOIN users u ON mt.user_id = u.id 
                        ORDER BY mt.id DESC LIMIT 5");
    $pendingTickets = $stmt->fetchAll(PDO::FETCH_ASSOC);
} catch (\Exception $e) {}
?>
<!DOCTYPE html>
<html lang="vi">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>SmashHub - Giả Lập Webhook Ngân Hàng Offline</title>
    <script src="https://cdn.tailwindcss.com"></script>
    <style>
        body { background-color: #0b1116; color: #fff; font-family: system-ui, sans-serif; }
    </style>
</head>
<body class="p-6 md:p-10 max-w-5xl mx-auto">
    <div class="mb-8 flex items-center justify-between border-b border-white/10 pb-6">
        <div>
            <div class="flex items-center gap-2">
                <span class="px-2.5 py-0.5 rounded-full text-[11px] font-black uppercase bg-[#d8ff3e]/20 text-[#d8ff3e] border border-[#d8ff3e]/30">Offline Developer Tool</span>
                <span class="text-xs text-white/50">Localhost Sandbox</span>
            </div>
            <h1 class="text-2xl md:text-3xl font-extrabold text-white mt-1">⚡ Bàn Giả Lập Webhook Ngân Hàng</h1>
            <p class="text-white/60 text-sm mt-1">Mô phỏng SePay / Casso gửi biến động số dư về hệ thống để test tự động duyệt đơn mà không cần nạp tiền thật.</p>
        </div>
        <a href="index.php" class="px-4 py-2 rounded-xl text-sm font-bold bg-[#121b21] border border-white/10 hover:text-[#d8ff3e] transition">← Về Trang Chủ</a>
    </div>

    <!-- Kết quả phản hồi từ Webhook -->
    <div id="responseBox" class="hidden mb-8 p-5 rounded-2xl border transition-all">
        <div class="flex items-center justify-between mb-2">
            <span id="responseStatus" class="font-black text-sm uppercase"></span>
            <span class="text-xs text-white/50">Phản hồi từ endpoint: api_payment_webhook</span>
        </div>
        <pre id="responseJson" class="bg-black/50 p-4 rounded-xl text-xs font-mono overflow-x-auto text-emerald-400"></pre>
    </div>

    <div class="grid grid-cols-1 lg:grid-cols-2 gap-8">
        <!-- FORM BẮN WEBHOOK TÙY CHỌN -->
        <div class="bg-[#121b21] p-6 rounded-2xl border border-white/10">
            <h2 class="text-lg font-black text-white mb-4 flex items-center gap-2">
                <span>📝 Tùy Chỉnh Payload Webhook</span>
            </h2>
            <form id="webhookForm" onsubmit="sendCustomWebhook(event)" class="space-y-4 text-xs">
                <div>
                    <label class="block font-bold uppercase text-white/70 mb-1">Cổng Ngân Hàng / Gateway</label>
                    <select id="f_gateway" class="w-full bg-[#0b1116] border border-white/10 rounded-xl px-4 py-2.5 text-white">
                        <option value="MBBank">MB Bank (Tài khoản sàn)</option>
                        <option value="Vietcombank">Vietcombank</option>
                        <option value="Techcombank">Techcombank</option>
                        <option value="SePay">SePay Gateway</option>
                    </select>
                </div>

                <div>
                    <label class="block font-bold uppercase text-white/70 mb-1">Số Tiền Chuyển Vào (VNĐ)</label>
                    <input type="number" id="f_amount" value="100000" step="1000" required class="w-full bg-[#0b1116] border border-white/10 rounded-xl px-4 py-2.5 text-white font-mono font-bold text-sm">
                </div>

                <div>
                    <label class="block font-bold uppercase text-white/70 mb-1">Nội Dung Chuyển Khoản (Memo)</label>
                    <input type="text" id="f_content" value="SMASH 1" required class="w-full bg-[#0b1116] border border-white/10 rounded-xl px-4 py-2.5 text-white font-mono text-sm focus:border-[#d8ff3e] outline-none">
                    <p class="text-[11px] text-white/40 mt-1">Cú pháp hợp lệ: <code>SMASH &lt;booking_id&gt;</code> hoặc <code>TICKET &lt;id&gt;</code> hoặc <code>CKIN&lt;code&gt;</code></p>
                </div>

                <div>
                    <label class="block font-bold uppercase text-white/70 mb-1">Số Tài Khoản Nhận (STK Sàn)</label>
                    <input type="text" id="f_acc" value="<?php echo SMASHHUB_BANK_ACCOUNT; ?>" class="w-full bg-[#0b1116] border border-white/10 rounded-xl px-4 py-2.5 text-white font-mono">
                </div>

                <button type="submit" id="btnSubmit" class="w-full py-3 rounded-xl font-black text-sm bg-[#d8ff3e] text-[#0b1116] hover:bg-[#bceb2f] transition shadow-[3px_3px_0_#73940f]">
                    🚀 Bắn Webhook Giả Lập Ngay
                </button>
            </form>
        </div>

        <!-- DANH SÁCH ĐƠN ĐẶT SÂN GẦN NHẤT ĐỂ 1-CLICK TEST -->
        <div class="space-y-6">
            <div class="bg-[#121b21] p-6 rounded-2xl border border-white/10">
                <h2 class="text-lg font-black text-white mb-3 flex items-center justify-between">
                    <span>⚡ Bắn Nhanh 1-Click Theo Đơn</span>
                    <span class="text-xs text-[#d8ff3e]"><?php echo count($pendingBookings); ?> đơn gần nhất</span>
                </h2>
                
                <div class="space-y-2.5 max-h-[380px] overflow-y-auto pr-1">
                    <?php if(empty($pendingBookings)): ?>
                        <p class="text-xs text-white/40 py-4 text-center">Chưa có đơn đặt sân nào trong CSDL.</p>
                    <?php else: ?>
                        <?php foreach($pendingBookings as $b): 
                            $isPaid = ($b['payment_status'] === 'paid');
                        ?>
                            <div class="p-3 rounded-xl bg-[#0b1116] border border-white/5 flex items-center justify-between text-xs gap-3">
                                <div class="min-w-0">
                                    <div class="flex items-center gap-2">
                                        <span class="font-mono font-bold text-white">#<?php echo $b['id']; ?></span>
                                        <span class="font-bold text-white truncate"><?php echo htmlspecialchars($b['customer_name'] ?: 'Khách'); ?></span>
                                        <span class="text-[10px] px-2 py-0.5 rounded-full font-bold <?php echo $isPaid ? 'bg-emerald-500/20 text-emerald-300' : 'bg-amber-500/20 text-amber-300'; ?>">
                                            <?php echo strtoupper($b['payment_status']); ?>
                                        </span>
                                    </div>
                                    <div class="text-[11px] text-white/50 mt-0.5">
                                        <?php echo number_format($b['total_price'], 0, ',', '.'); ?>đ | <?php echo htmlspecialchars($b['pitch_name']); ?>
                                    </div>
                                </div>
                                <button type="button" onclick="quickFireWebhook(<?php echo $b['id']; ?>, <?php echo (int)$b['total_price']; ?>, 'SMASH <?php echo $b['id']; ?>')"
                                        class="shrink-0 px-3 py-1.5 rounded-lg text-[11px] font-black bg-[#d8ff3e]/20 text-[#d8ff3e] hover:bg-[#d8ff3e] hover:text-black border border-[#d8ff3e]/40 transition">
                                    Bắn Webhook
                                </button>
                            </div>
                        <?php endforeach; ?>
                    <?php endif; ?>
                </div>
            </div>

            <!-- CURL Command Generator -->
            <div class="bg-[#121b21] p-5 rounded-2xl border border-white/10 text-xs">
                <h3 class="font-bold text-white uppercase text-[11px] mb-2 text-cyan-400">💡 Mẫu lệnh CURL cho PowerShell / Terminal:</h3>
                <pre class="bg-black/60 p-3 rounded-xl font-mono text-[11px] text-white/80 overflow-x-auto select-all">curl -X POST "http://localhost/badminton/index.php?action=api_payment_webhook" -H "Content-Type: application/json" -H "Authorization: Apikey <?php echo defined('SEPAY_WEBHOOK_API_KEY') ? SEPAY_WEBHOOK_API_KEY : ''; ?>" -d '{"gateway":"MBBank","transferAmount":100000,"content":"SMASH 1","accountNumber":"<?php echo defined('SMASHHUB_BANK_ACCOUNT') ? SMASHHUB_BANK_ACCOUNT : '0368653018'; ?>"}'</pre>
            </div>
        </div>
    </div>

    <script>
    function quickFireWebhook(bookingId, amount, content) {
        document.getElementById('f_amount').value = amount;
        document.getElementById('f_content').value = content;
        sendCustomWebhook(null);
    }

    function sendCustomWebhook(e) {
        if (e) e.preventDefault();

        var gateway = document.getElementById('f_gateway').value;
        var amount = parseFloat(document.getElementById('f_amount').value);
        var content = document.getElementById('f_content').value;
        var accountNo = document.getElementById('f_acc').value;

        var payload = {
            gateway: gateway,
            transactionDate: new Date().toISOString(),
            accountNumber: accountNo,
            transferType: 'in',
            transferAmount: amount,
            accumulated: 10000000,
            code: null,
            content: content,
            referenceCode: 'OFFLINE_' + Date.now()
        };

        var btn = document.getElementById('btnSubmit');
        var oldText = btn.innerText;
        btn.disabled = true;
        btn.innerText = 'Đang bắn Webhook...';

        fetch('index.php?action=api_payment_webhook', {
            method: 'POST',
            headers: {
                'Content-Type': 'application/json',
                'Authorization': 'Apikey <?php echo defined("SEPAY_WEBHOOK_API_KEY") ? SEPAY_WEBHOOK_API_KEY : ""; ?>'
            },
            body: JSON.stringify(payload)
        })
        .then(function(res) { return res.json(); })
        .then(function(data) {
            btn.disabled = false;
            btn.innerText = oldText;

            var box = document.getElementById('responseBox');
            var statusEl = document.getElementById('responseStatus');
            var jsonEl = document.getElementById('responseJson');

            box.classList.remove('hidden');
            if (data.success) {
                box.className = 'mb-8 p-5 rounded-2xl border border-emerald-500/40 bg-emerald-950/40';
                statusEl.className = 'font-black text-sm uppercase text-emerald-400';
                statusEl.innerText = '✅ Webhook Khớp Thành Công: ' + data.message;
            } else {
                box.className = 'mb-8 p-5 rounded-2xl border border-rose-500/40 bg-rose-950/40';
                statusEl.className = 'font-black text-sm uppercase text-rose-400';
                statusEl.innerText = '⚠️ Webhook Không Khớp: ' + data.message;
            }
            jsonEl.innerText = JSON.stringify(data, null, 2);
        })
        .catch(function(err) {
            btn.disabled = false;
            btn.innerText = oldText;
            alert('Lỗi kết nối tới endpoint api_payment_webhook.');
        });
    }
    </script>
</body>
</html>
