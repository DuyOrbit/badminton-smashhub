<?php
class BookingController {
    public function book() {
        $database = new Database();
        $db = $database->getConnection();

        $pitch_id = isset($_GET['id']) ? (int)$_GET['id'] : 0;
        if (!$pitch_id) {
            header("Location: index.php?action=home&error=pitch_missing");
            exit;
        }
        
        $pitch = new Pitch($db);
        $pitchData = $pitch->readOne($pitch_id);

        if(!$pitchData) {
            header("Location: index.php?action=home&error=pitch_not_found");
            exit;
        }

        $currentUser = null;
        $discount = 0;
        if (isset($_SESSION['user_id'])) {
            $userModel = new User($db);
            $currentUser = $userModel->readOne($_SESSION['user_id']);
            
            $ranking = new Ranking($db);
            $discount = $ranking->getActiveDiscount($_SESSION['user_id']);
        }

        $reviewModel = new Review($db);
        $reviewsStmt = $reviewModel->readByPitch($pitch_id);
        $pitchReviews = $reviewsStmt->fetchAll(PDO::FETCH_ASSOC);

        // Badminton Services (Vợt, nước uống, cầu, căng cước)
        $serviceModel = new Service($db);
        $availableServices = $serviceModel->readByPitch($pitch_id);

        $page_title = "Đặt Sân - " . $pitchData['name'];
        $content = 'book.php';
        require_once 'views/layout.php';
    }

    public function store() {
        if($_POST) {
            $database = new Database();
            $db = $database->getConnection();

            $booking = new Booking($db);

            $pitch_id = (int)($_POST['pitch_id'] ?? 0);
            $booking_date = trim($_POST['booking_date'] ?? '');
            $start_time = trim($_POST['start_time'] ?? '');
            $end_time = trim($_POST['end_time'] ?? '');

            $pitch = new Pitch($db);
            $pitchData = $pitch->readOne($pitch_id);
            if (!$pitchData || ($pitchData['status'] ?? 'active') === 'locked') {
                header("Location: index.php?action=home&error=pitch_unavailable");
                exit;
            }

            $booking->pitch_id = $pitch_id;
            $booking->customer_name = htmlspecialchars(strip_tags($_POST['customer_name'] ?? ''));
            $booking->customer_phone = htmlspecialchars(strip_tags($_POST['customer_phone'] ?? ''));
            $booking->booking_date = $booking_date;
            $booking->start_time = $start_time;
            $booking->end_time = $end_time;
            $booking->user_id = $_SESSION['user_id'] ?? null;
            
            // 1. Kiểm tra thời gian bắt đầu và kết thúc
            $start = strtotime($start_time);
            $end = strtotime($end_time);
            $hours = ($end - $start) / 3600;
            if($hours <= 0) {
                 header("Location: index.php?action=book&id={$pitch_id}&error=invalid_time");
                 exit;
            }

            // 2. Chặn đặt ngày hoặc giờ trong quá khứ và bắt buộc đặt trước tối thiểu 60 phút
            $today = date('Y-m-d');
            $nowTime = date('H:i:s');
            $nowTimestamp = time();
            $bookingStartTimestamp = strtotime($booking_date . ' ' . $start_time);

            if ($booking_date < $today || ($bookingStartTimestamp < $nowTimestamp)) {
                header("Location: index.php?action=book&id={$pitch_id}&error=past_time");
                exit;
            }

            // Quy tắc hệ thống: Đặt trước tối thiểu 60 phút để sân chuẩn bị
            if (($bookingStartTimestamp - $nowTimestamp) < 3600) {
                header("Location: index.php?action=book&id={$pitch_id}&error=advance_booking_60min");
                exit;
            }

            // 3. Quy chuẩn khung giờ hoạt động chính xác (06:00 - 22:00)
            $start_hour = (int)date('H', $start);
            $end_hour = (int)date('H', $end);
            $end_min = (int)date('i', $end);
            if ($start_hour < 6 || $end_hour > 22 || ($end_hour == 22 && $end_min > 0)) {
                header("Location: index.php?action=book&id={$pitch_id}&error=outside_operating_hours");
                exit;
            }

            $base_price = $hours * $pitchData['price_per_hour'];
            
            $discount = 0;
            $ranking = new Ranking($db);
            if (isset($_SESSION['user_id'])) {
                $discount = $ranking->getActiveDiscount($_SESSION['user_id']);
            }

            // Dịch vụ đi kèm
            $services_selected = $_POST['services'] ?? [];
            $service_total = 0;
            $service_notes = [];
            
            if (!empty($services_selected) && is_array($services_selected)) {
                $serviceModel = new Service($db);
                foreach ($services_selected as $s_id => $qty) {
                    $qty = (int)$qty;
                    if ($qty > 0) {
                        $sItem = $serviceModel->readOne((int)$s_id);
                        if ($sItem) {
                            $cost = $qty * $sItem['price'];
                            $service_total += $cost;
                            $service_notes[] = "{$sItem['name']} x{$qty}";
                        }
                    }
                }
            }

            // Whitelist hình thức thanh toán
            $allowed_pm = ['cash', 'vietqr'];
            $payment_method = in_array($_POST['payment_method'] ?? '', $allowed_pm) ? $_POST['payment_method'] : 'cash';

            $booking->services_note = implode(', ', $service_notes);
            $booking->payment_method = $payment_method;
            $booking->payment_status = 'unpaid';
            $booking->checkin_code = 'CKIN' . strtoupper(substr(md5(uniqid(mt_rand(), true)), 0, 5));
            $booking->total_price = ($base_price * ((100 - $discount) / 100)) + $service_total;

            // XỬ LÝ ĐỒNG THỜI AN TOÀN (CONCURRENCY-SAFE / ROW-LEVEL LOCKING TRONG TRANSACTION)
            $db->beginTransaction();
            try {
                // Khóa độc quyền (Exclusive Lock) dòng dữ liệu của Cụm sân trong InnoDB
                // Mọi request đặt sân đồng thời trên cụm sân này đều phải xếp hàng (serialize) lần lượt
                $lockStmt = $db->prepare("SELECT id, quantity, status FROM pitches WHERE id = ? FOR UPDATE");
                $lockStmt->execute([$pitch_id]);
                $lockedPitch = $lockStmt->fetch(PDO::FETCH_ASSOC);

                if (!$lockedPitch || ($lockedPitch['status'] ?? 'active') === 'locked') {
                    $db->rollBack();
                    header("Location: index.php?action=book&id={$pitch_id}&error=pitch_unavailable");
                    exit;
                }

                $pitchCapacity = (int)$lockedPitch['quantity'];

                // Kiểm tra số lượng sân con đang được sử dụng trong khung giờ này
                $overlapping = $booking->getConfirmedOverlappingCount($pitch_id, $booking_date, $start_time, $end_time);
                if ($overlapping >= $pitchCapacity) {
                    $db->rollBack();
                    header("Location: index.php?action=book&id={$pitch_id}&error=fully_booked");
                    exit;
                }

                // Tìm và chọn sân con còn trống an toàn tuyệt đối
                $occupiedCourts = $booking->getOccupiedCourts($pitch_id, $booking_date, $start_time, $end_time, $pitchCapacity);
                $requestedCourt = isset($_POST['court_number']) ? (int)$_POST['court_number'] : 1;
                $chosenCourt = null;

                if ($requestedCourt >= 1 && $requestedCourt <= $pitchCapacity && !in_array($requestedCourt, $occupiedCourts)) {
                    $chosenCourt = $requestedCourt;
                } else {
                    for ($c = 1; $c <= $pitchCapacity; $c++) {
                        if (!in_array($c, $occupiedCourts)) {
                            $chosenCourt = $c;
                            break;
                        }
                    }
                }

                // Nếu không còn bất kỳ sân con nào trống, hủy giao dịch và báo hết sân
                if ($chosenCourt === null) {
                    $db->rollBack();
                    header("Location: index.php?action=book&id={$pitch_id}&error=fully_booked");
                    exit;
                }
                $booking->court_number = $chosenCourt;

                $newBookingId = $booking->create();
                if($newBookingId) {
                    $db->commit();
                    // Store in session for success display
                    $_SESSION['last_booking'] = [
                        'booking_id' => $newBookingId,
                        'name' => $booking->customer_name,
                        'pitch_name' => $pitchData['name'],
                        'court_number' => $booking->court_number,
                        'date' => $booking->booking_date,
                        'time' => $booking->start_time . ' - ' . $booking->end_time,
                        'total_price' => $booking->total_price,
                        'payment_method' => $payment_method,
                        'payment_status' => 'unpaid',
                        'services_note' => $booking->services_note,
                        'checkin_code' => $booking->checkin_code
                    ];
                    header("Location: index.php?action=success&id={$newBookingId}");
                    exit;
                } else {
                    $db->rollBack();
                    header("Location: index.php?action=book&id={$pitch_id}&error=save_failed");
                    exit;
                }
            } catch (Exception $e) {
                if ($db->inTransaction()) {
                    $db->rollBack();
                }
                error_log("Lỗi giao dịch đặt sân BookingController: " . $e->getMessage());
                header("Location: index.php?action=book&id={$pitch_id}&error=transaction_error");
                exit;
            }
        }
    }

    public function simulatePayment() {
        header('Content-Type: application/json; charset=UTF-8');

        // Chan truy cap neu khong bat PAYMENT_SANDBOX
        if (!defined('PAYMENT_SANDBOX') || !PAYMENT_SANDBOX) {
            http_response_code(403);
            echo json_encode(['success' => false, 'message' => 'Chuc nang mo phong thanh toan (Sandbox) bi vo hieu hoa tren he thong.'], JSON_UNESCAPED_UNICODE);
            exit;
        }

        // Tren production chi cho phep admin su dung, khong ap dung cho session thuong
        $currentUserRole = $_SESSION['user_role'] ?? '';
        if ($currentUserRole !== 'admin') {
            http_response_code(403);
            echo json_encode(['success' => false, 'message' => 'Chi quan tri vien (Admin) moi co quyen su dung chuc nang mo phong thanh toan.'], JSON_UNESCAPED_UNICODE);
            exit;
        }

        $booking_id = $_POST['booking_id'] ?? $_GET['booking_id'] ?? null;
        if (!$booking_id) {
            echo json_encode(['success' => false, 'message' => 'Vui long cung cap ma don dat san (booking_id).'], JSON_UNESCAPED_UNICODE);
            exit;
        }

        $database = new Database();
        $db = $database->getConnection();
        $booking = new Booking($db);
        $bData = $booking->readOneWithPitchInfo($booking_id);

        if (!$bData) {
            http_response_code(404);
            echo json_encode(['success' => false, 'message' => 'Khong tim thay don dat san tren he thong.'], JSON_UNESCAPED_UNICODE);
            exit;
        }

        if (($bData['status'] ?? '') === 'cancelled') {
            http_response_code(400);
            echo json_encode(['success' => false, 'message' => 'Don dat san da bi huy, khong the thuc hien thanh toan.'], JSON_UNESCAPED_UNICODE);
            exit;
        }

        $db->beginTransaction();
        try {
            $updated = $booking->updatePaymentStatus($booking_id, 'paid', 'confirmed');
            if ($updated) {
                if (isset($_SESSION['last_booking']) && $_SESSION['last_booking']['booking_id'] == $booking_id) {
                    $_SESSION['last_booking']['payment_status'] = 'paid';
                }

                $transCode = 'SANDBOX_' . uniqid();
                $tStmt = $db->prepare("INSERT INTO payment_transactions (booking_id, gateway, transaction_code, transfer_amount, content, status, admin_note) VALUES (?, 'VietQR_Sandbox', ?, ?, ?, 'success', 'Mo phong Sandbox boi Admin')");
                $tStmt->execute([$booking_id, $transCode, (float)($bData['total_price'] ?? 0), 'SMASH ' . $booking_id]);

                $db->commit();

                echo json_encode([
                    'success' => true,
                    'message' => 'Mo phong thanh toan VietQR thanh cong! Don dat san da duoc xac nhan thanh toan.',
                    'payment_status' => 'paid',
                    'booking_id' => $booking_id,
                    'paid_at' => date('H:i:s d/m/Y')
                ], JSON_UNESCAPED_UNICODE);
            } else {
                $db->rollBack();
                echo json_encode(['success' => false, 'message' => 'Loi khi cap nhat trang thai don dat.'], JSON_UNESCAPED_UNICODE);
            }
        } catch (\Exception $e) {
            if ($db->inTransaction()) {
                $db->rollBack();
            }
            error_log("Loi simulatePayment: " . $e->getMessage());
            http_response_code(500);
            echo json_encode(['success' => false, 'message' => 'Loi he thong trong qua trinh mo phong thanh toan.'], JSON_UNESCAPED_UNICODE);
        }
        exit;
    }

    /**
     * API Kiem Tra Trang Thai Thanh Toan Don Dat San (Polling 1.5s thoi gian thuc)
     */
    public function apiCheckBookingPaymentStatus() {
        header('Content-Type: application/json; charset=UTF-8');
        $booking_id = $_GET['id'] ?? $_POST['booking_id'] ?? $_GET['booking_id'] ?? null;
        $ticket_id = $_GET['ticket_id'] ?? $_POST['ticket_id'] ?? null;

        $database = new Database();
        $db = $database->getConnection();

        // 1. Kiem tra theo Ticket Cap Keo (Split Bill 50/50)
        if ($ticket_id) {
            $tStmt = $db->prepare("SELECT mt.*, u.name as user_name FROM match_tickets mt JOIN users u ON mt.user_id = u.id WHERE mt.id = ? LIMIT 1");
            $tStmt->execute([$ticket_id]);
            $tData = $tStmt->fetch(PDO::FETCH_ASSOC);

            if (!$tData) {
                echo json_encode(['success' => false, 'message' => 'Khong tim thay ve tim doi'], JSON_UNESCAPED_UNICODE);
                exit;
            }

            $isPaid = ($tData['payment_status'] === 'paid');
            echo json_encode([
                'success' => true,
                'ticket_id' => (int)$ticket_id,
                'is_paid' => $isPaid,
                'payment_status' => $tData['payment_status'],
                'payment_method' => $tData['payment_method']
            ], JSON_UNESCAPED_UNICODE);
            exit;
        }

        // 2. Kiem tra theo Booking Dat San Don
        if (!$booking_id) {
            echo json_encode(['success' => false, 'message' => 'Thieu ID don dat'], JSON_UNESCAPED_UNICODE);
            exit;
        }

        $booking = new Booking($db);
        $bData = $booking->readOneWithPitchInfo($booking_id);

        if (!$bData) {
            echo json_encode(['success' => false, 'message' => 'Khong tim thay don'], JSON_UNESCAPED_UNICODE);
            exit;
        }

        $isPaid = ($bData['payment_status'] === 'paid');

        // Check xem co giao dich thuc te trong payment_transactions khong
        $transStmt = $db->prepare("SELECT * FROM payment_transactions WHERE booking_id = ? ORDER BY id DESC LIMIT 1");
        $transStmt->execute([$booking_id]);
        $trans = $transStmt->fetch(PDO::FETCH_ASSOC);

        echo json_encode([
            'success' => true,
            'is_paid' => $isPaid,
            'payment_status' => $bData['payment_status'],
            'status' => $bData['status'],
            'booking_id' => (int)$booking_id,
            'total_price' => (float)$bData['total_price'],
            'checkin_code' => $bData['checkin_code'],
            'transaction_code' => $trans['transaction_code'] ?? null,
            'gateway' => $trans['gateway'] ?? 'VietQR',
            'paid_at' => $trans ? date('H:i:s d/m/Y', strtotime($trans['created_at'])) : ($isPaid ? date('H:i:s d/m/Y') : null)
        ], JSON_UNESCAPED_UNICODE);
        exit;
    }

    /**
     * API Webhook Nhan Thong Bao Bien Dong So Du Ngan Hang (SePay / Casso / Realtime Gateway)
     * Xu ly cap nhat tu dong voi day du kiem tra xac thuc, so tien, idempotency va transaction
     */
    public function apiPaymentWebhook() {
        header('Content-Type: application/json; charset=UTF-8');

        // 1. Trich xuat header xac thuc (Authorization / Secure-Token)
        $authHeader = $_SERVER['HTTP_AUTHORIZATION'] ?? $_SERVER['REDIRECT_HTTP_AUTHORIZATION'] ?? '';
        $secureTokenHeader = $_SERVER['HTTP_SECURE_TOKEN'] ?? '';
        if (function_exists('getallheaders')) {
            $allHeaders = getallheaders();
            foreach ($allHeaders as $hKey => $hVal) {
                $lowKey = strtolower($hKey);
                if ($lowKey === 'authorization' && empty($authHeader)) {
                    $authHeader = $hVal;
                } elseif ($lowKey === 'secure-token' && empty($secureTokenHeader)) {
                    $secureTokenHeader = $hVal;
                }
            }
        }

        $inputRaw = file_get_contents('php://input');
        $data = json_decode($inputRaw, true);
        if (!is_array($data)) {
            $data = $_POST;
        }

        // 2. Kiem tra xac thuc Webhook theo cong SePay hoac Casso
        $isCasso = (!empty($secureTokenHeader) || (isset($data['data']) && is_array($data['data'])));
        $authenticated = false;

        if ($isCasso) {
            $expectedToken = defined('CASSO_WEBHOOK_TOKEN') ? (string)CASSO_WEBHOOK_TOKEN : '';
            if (!empty($expectedToken) && !empty($secureTokenHeader) && hash_equals($expectedToken, trim($secureTokenHeader))) {
                $authenticated = true;
            }
        } else {
            $expectedKey = defined('SEPAY_WEBHOOK_API_KEY') ? (string)SEPAY_WEBHOOK_API_KEY : '';
            $providedKey = '';
            if (!empty($authHeader)) {
                if (preg_match('/^(?:Apikey|Bearer)\s+(.+)$/i', trim($authHeader), $mAuth)) {
                    $providedKey = trim($mAuth[1]);
                } else {
                    $providedKey = trim($authHeader);
                }
            }
            if (!empty($expectedKey) && !empty($providedKey) && hash_equals($expectedKey, $providedKey)) {
                $authenticated = true;
            }
        }

        if (!$authenticated) {
            http_response_code(401);
            echo json_encode([
                'success' => false,
                'message' => 'Loi xac thuc Webhook: API key khong hop le hoac chua duoc cau hinh.'
            ], JSON_UNESCAPED_UNICODE);
            exit;
        }

        // 3. Parse du lieu giao dich
        $content = '';
        $amount = 0.0;
        $transCode = '';
        $accountNo = '';
        $gateway = 'VietQR';

        if (isset($data['content']) || isset($data['transferAmount'])) {
            // SePay format
            $content = (string)($data['content'] ?? '');
            $amount = (float)($data['transferAmount'] ?? 0);
            $transCode = (string)($data['referenceCode'] ?? $data['id'] ?? '');
            $accountNo = (string)($data['accountNumber'] ?? '');
            $gateway = (string)($data['gateway'] ?? 'SePay');
        } elseif (isset($data['data']) && is_array($data['data']) && !empty($data['data'][0])) {
            // Casso format
            $item = $data['data'][0];
            $content = (string)($item['description'] ?? '');
            $amount = (float)($item['amount'] ?? 0);
            $transCode = (string)($item['tid'] ?? $item['id'] ?? '');
            $accountNo = (string)($item['corresponsiveAccount'] ?? '');
            $gateway = 'Casso';
        } else {
            // Generic format
            $content = (string)($data['content'] ?? $data['description'] ?? $data['memo'] ?? '');
            $amount = (float)($data['amount'] ?? $data['transfer_amount'] ?? 0);
            $transCode = (string)($data['transaction_code'] ?? $data['code'] ?? '');
            $accountNo = (string)($data['account_number'] ?? '');
        }

        if (empty($transCode)) {
            $transCode = 'TXN_' . substr(md5($content . '_' . $amount . '_' . microtime(true)), 0, 16);
        }

        if (empty($content) || $amount <= 0) {
            http_response_code(400);
            echo json_encode(['success' => false, 'message' => 'Noi dung hoac so tien giao dich khong hop le.'], JSON_UNESCAPED_UNICODE);
            exit;
        }

        $database = new Database();
        $db = $database->getConnection();

        // 4. Regex chat che khop ma don dat san hoac ve cap keo (dung word boundary \b)
        $bookingId = null;
        if (preg_match('/\bSMASH[\s_]*(\d+)\b/i', $content, $mSmash)) {
            $bookingId = (int)$mSmash[1];
        } elseif (preg_match('/\bCKIN[\s_]*([A-Z0-9]+)\b/i', $content, $mCkin)) {
            $cCode = 'CKIN' . strtoupper($mCkin[1]);
            $cStmt = $db->prepare("SELECT id FROM bookings WHERE checkin_code = ? LIMIT 1");
            $cStmt->execute([$cCode]);
            $bookingId = (int)$cStmt->fetchColumn();
        }

        $ticketId = null;
        if (preg_match('/\b(?:TICKET|SMART_TICK|SMARTTICK)[\s_]*(\d+)\b/i', $content, $mTick)) {
            $ticketId = (int)$mTick[1];
        }

        // 5. Bat dau Transaction va ghi log payment_transactions truoc (Idempotency)
        $db->beginTransaction();
        try {
            $transLogId = 0;
            try {
                $insTx = $db->prepare("INSERT INTO payment_transactions (booking_id, ticket_id, gateway, transaction_code, account_number, transfer_amount, content, status, admin_note) VALUES (?, ?, ?, ?, ?, ?, ?, 'pending', 'Dang xu ly')");
                $insTx->execute([$bookingId, $ticketId, $gateway, $transCode, $accountNo, $amount, $content]);
                $transLogId = (int)$db->lastInsertId();
            } catch (\PDOException $pEx) {
                // Kiem tra loi trung Unique Key (gateway, transaction_code)
                if ($pEx->getCode() == 23000 || strpos($pEx->getMessage(), 'Duplicate entry') !== false) {
                    if ($db->inTransaction()) {
                        $db->rollBack();
                    }
                    echo json_encode([
                        'success' => true,
                        'message' => 'Giao dich da duoc xu ly truoc do (Idempotent).',
                        'transaction_code' => $transCode
                    ], JSON_UNESCAPED_UNICODE);
                    exit;
                }
                throw $pEx;
            }

            // 6. Doi chieu tai khoan ngan hang nhan tien
            if (defined('SMASHHUB_BANK_ACCOUNT') && SMASHHUB_BANK_ACCOUNT !== '' && !empty($accountNo)) {
                $cleanConfigAcc = preg_replace('/[^0-9]/', '', SMASHHUB_BANK_ACCOUNT);
                $cleanReceivedAcc = preg_replace('/[^0-9]/', '', $accountNo);
                if ($cleanConfigAcc !== '' && $cleanReceivedAcc !== '' && $cleanConfigAcc !== $cleanReceivedAcc) {
                    $note = "Sai tai khoan nhan: Thuc nhan tai {$accountNo}, cau hinh la " . SMASHHUB_BANK_ACCOUNT;
                    $db->prepare("UPDATE payment_transactions SET status = 'pending', admin_note = ? WHERE id = ?")->execute([$note, $transLogId]);
                    $db->commit();
                    echo json_encode(['success' => false, 'message' => $note, 'transaction_code' => $transCode], JSON_UNESCAPED_UNICODE);
                    exit;
                }
            }

            // 7. Xu ly don dat san (Booking)
            if ($bookingId) {
                $bStmt = $db->prepare("SELECT * FROM bookings WHERE id = ? FOR UPDATE");
                $bStmt->execute([$bookingId]);
                $bRow = $bStmt->fetch(PDO::FETCH_ASSOC);

                if (!$bRow) {
                    $db->prepare("UPDATE payment_transactions SET status = 'pending', admin_note = 'Khong tim thay don dat san #{$bookingId}' WHERE id = ?")->execute([$transLogId]);
                    $db->commit();
                    echo json_encode(['success' => false, 'message' => 'Khong tim thay don dat san.'], JSON_UNESCAPED_UNICODE);
                    exit;
                }

                // Don da bi huy: khong hoi sinh, luu pending de hoan tien
                if ($bRow['status'] === 'cancelled') {
                    $note = 'Don dat san da bi huy truoc do. Can hoan tien thu cong cho khach.';
                    $db->prepare("UPDATE payment_transactions SET status = 'pending', admin_note = ? WHERE id = ?")->execute([$note, $transLogId]);
                    $db->commit();
                    echo json_encode(['success' => true, 'message' => $note], JSON_UNESCAPED_UNICODE);
                    exit;
                }

                // Don da thanh toan truoc do
                if ($bRow['payment_status'] === 'paid') {
                    $note = 'Don dat san da duoc thanh toan truoc do.';
                    $db->prepare("UPDATE payment_transactions SET status = 'pending', admin_note = ? WHERE id = ?")->execute([$note, $transLogId]);
                    $db->commit();
                    echo json_encode(['success' => true, 'message' => $note], JSON_UNESCAPED_UNICODE);
                    exit;
                }

                // Kiem tra so tien
                $expected = (float)$bRow['total_price'];
                if ($amount < $expected) {
                    $note = "Thieu tien: Thuc nhan " . number_format($amount, 0, ',', '.') . "d, can thanh toan " . number_format($expected, 0, ',', '.') . "d";
                    $db->prepare("UPDATE payment_transactions SET status = 'pending', admin_note = ? WHERE id = ?")->execute([$note, $transLogId]);
                    $db->commit();
                    echo json_encode(['success' => false, 'message' => $note], JSON_UNESCAPED_UNICODE);
                    exit;
                } elseif ($amount > $expected) {
                    $note = "Thua tien: Thuc nhan " . number_format($amount, 0, ',', '.') . "d, can thanh toan " . number_format($expected, 0, ',', '.') . "d. Can doi soat hoan tien thua.";
                    $db->prepare("UPDATE payment_transactions SET status = 'pending', admin_note = ? WHERE id = ?")->execute([$note, $transLogId]);
                    $db->commit();
                    echo json_encode(['success' => false, 'message' => $note], JSON_UNESCAPED_UNICODE);
                    exit;
                }

                // So tien hop le: cap nhat paid va confirmed
                $db->prepare("UPDATE bookings SET payment_status = 'paid', status = 'confirmed' WHERE id = ?")->execute([$bookingId]);
                $db->prepare("UPDATE payment_transactions SET status = 'success', admin_note = 'Thanh toan hop le' WHERE id = ?")->execute([$transLogId]);
                $db->commit();

                echo json_encode([
                    'success' => true,
                    'message' => 'Ghi nhan thanh toan don dat san thanh cong.',
                    'booking_id' => $bookingId,
                    'amount' => $amount
                ], JSON_UNESCAPED_UNICODE);
                exit;
            }

            // 8. Xu ly ve cap keo (Match Ticket Split Bill 50/50)
            if ($ticketId) {
                $tStmt = $db->prepare("SELECT * FROM match_tickets WHERE id = ? FOR UPDATE");
                $tStmt->execute([$ticketId]);
                $tRow = $tStmt->fetch(PDO::FETCH_ASSOC);

                if (!$tRow) {
                    $db->prepare("UPDATE payment_transactions SET status = 'pending', admin_note = 'Khong tim thay ve tim doi #{$ticketId}' WHERE id = ?")->execute([$transLogId]);
                    $db->commit();
                    echo json_encode(['success' => false, 'message' => 'Khong tim thay ve tim doi.'], JSON_UNESCAPED_UNICODE);
                    exit;
                }

                if ($tRow['status'] === 'cancelled') {
                    $note = 'Ve tim doi da bi huy truoc do. Can hoan tien thu cong cho khach.';
                    $db->prepare("UPDATE payment_transactions SET status = 'pending', admin_note = ? WHERE id = ?")->execute([$note, $transLogId]);
                    $db->commit();
                    echo json_encode(['success' => true, 'message' => $note], JSON_UNESCAPED_UNICODE);
                    exit;
                }

                if ($tRow['payment_status'] === 'paid') {
                    $note = 'Ve tim doi da duoc thanh toan truoc do.';
                    $db->prepare("UPDATE payment_transactions SET status = 'pending', admin_note = ? WHERE id = ?")->execute([$note, $transLogId]);
                    $db->commit();
                    echo json_encode(['success' => true, 'message' => $note], JSON_UNESCAPED_UNICODE);
                    exit;
                }

                $expected = (float)($tRow['split_price'] ?: 0);
                if ($expected > 0) {
                    if ($amount < $expected) {
                        $note = "Thieu tien ve cap keo: Thuc nhan " . number_format($amount, 0, ',', '.') . "d, can thanh toan " . number_format($expected, 0, ',', '.') . "d";
                        $db->prepare("UPDATE payment_transactions SET status = 'pending', admin_note = ? WHERE id = ?")->execute([$note, $transLogId]);
                        $db->commit();
                        echo json_encode(['success' => false, 'message' => $note], JSON_UNESCAPED_UNICODE);
                        exit;
                    } elseif ($amount > $expected) {
                        $note = "Thua tien ve cap keo: Thuc nhan " . number_format($amount, 0, ',', '.') . "d, can thanh toan " . number_format($expected, 0, ',', '.') . "d. Can doi soat hoan tien thua.";
                        $db->prepare("UPDATE payment_transactions SET status = 'pending', admin_note = ? WHERE id = ?")->execute([$note, $transLogId]);
                        $db->commit();
                        echo json_encode(['success' => false, 'message' => $note], JSON_UNESCAPED_UNICODE);
                        exit;
                    }
                }

                // Cap nhat ve thanh toan va phong matchmaking
                $db->prepare("UPDATE match_tickets SET payment_status = 'paid', payment_method = 'vietqr' WHERE id = ?")->execute([$ticketId]);

                $mStmt = $db->prepare("SELECT * FROM matchmaking WHERE (user_id = ? OR opponent_id = ?) AND status = 'open' ORDER BY id DESC LIMIT 1 FOR UPDATE");
                $mStmt->execute([$tRow['user_id'], $tRow['user_id']]);
                if ($mRow = $mStmt->fetch(PDO::FETCH_ASSOC)) {
                    if ((int)$mRow['user_id'] === (int)$tRow['user_id']) {
                        $db->prepare("UPDATE matchmaking SET host_paid = 1 WHERE id = ?")->execute([$mRow['id']]);
                    } elseif ((int)$mRow['opponent_id'] === (int)$tRow['user_id']) {
                        $db->prepare("UPDATE matchmaking SET guest_paid = 1 WHERE id = ?")->execute([$mRow['id']]);
                    }
                }

                $db->prepare("UPDATE payment_transactions SET status = 'success', admin_note = 'Thanh toan ve cap keo hop le' WHERE id = ?")->execute([$transLogId]);
                $db->commit();

                echo json_encode([
                    'success' => true,
                    'message' => 'Ghi nhan thanh toan ve tim doi thanh cong.',
                    'ticket_id' => $ticketId,
                    'amount' => $amount
                ], JSON_UNESCAPED_UNICODE);
                exit;
            }

            // Truong hop khong tim thay ma don nao khop trong noi dung
            $db->prepare("UPDATE payment_transactions SET status = 'pending', admin_note = 'Chua khop ma don dat san nao trong noi dung' WHERE id = ?")->execute([$transLogId]);
            $db->commit();

            echo json_encode([
                'success' => true,
                'message' => 'Da ghi nhan giao dich, chua khop ma don de kich hoat tu dong.'
            ], JSON_UNESCAPED_UNICODE);
            exit;

        } catch (\Exception $e) {
            if ($db->inTransaction()) {
                $db->rollBack();
            }
            error_log("Loi xu ly payment webhook: " . $e->getMessage());
            http_response_code(500);
            echo json_encode(['success' => false, 'message' => 'Loi noi bo may chu trong qua trinh xu ly giao dich.'], JSON_UNESCAPED_UNICODE);
            exit;
        }
    }

    public function myBookings() {
        $database = new Database();
        $db = $database->getConnection();

        $booking = new Booking($db);
        $stmt = $booking->readByUser($_SESSION['user_id']);
        $bookings = $stmt->fetchAll(PDO::FETCH_ASSOC);

        $userReviews = [];
        $query = "SELECT * FROM reviews WHERE user_id = ?";
        $stmt_r = $db->prepare($query);
        $stmt_r->execute([$_SESSION['user_id']]);
        while($r = $stmt_r->fetch(PDO::FETCH_ASSOC)) {
            $userReviews[$r['booking_id']] = $r;
        }

        $page_title = "Lịch Sử Đặt Sân";
        $content = 'user/bookings.php';
        require_once 'views/layout.php';
    }

    public function storeReview() {
        if ($_SERVER['REQUEST_METHOD'] == 'POST' && isset($_POST['booking_id'])) {
            $database = new Database();
            $db = $database->getConnection();
            
            // Verify booking belongs to user
            $booking = new Booking($db);
            $bStmt = $booking->readByUser($_SESSION['user_id']);
            $bData = null;
            while($b = $bStmt->fetch(PDO::FETCH_ASSOC)) {
                if ($b['id'] == $_POST['booking_id']) {
                    $bData = $b;
                    break;
                }
            }

            if (!$bData) {
                header("Location: index.php?action=my_bookings&error=unauthorized_review");
                exit;
            }

            if ($bData['status'] !== 'completed') {
                header("Location: index.php?action=my_bookings&error=must_complete_to_review");
                exit;
            }

            $review = new Review($db);
            $review->booking_id = $bData['id'];
            $review->user_id = $_SESSION['user_id'];
            $review->pitch_id = $bData['pitch_id'];
            $review->rating = (int)$_POST['rating'];
            $review->comment = $_POST['comment'] ?? '';

            if ($review->create()) {
                header("Location: index.php?action=my_bookings&msg=review_added");
            } else {
                header("Location: index.php?action=my_bookings&error=review_failed");
            }
            exit;
        }
    }

    public function updateReview() {
        if ($_SERVER['REQUEST_METHOD'] == 'POST' && isset($_POST['review_id'])) {
            $database = new Database();
            $db = $database->getConnection();
            
            $review = new Review($db);
            $review->id = $_POST['review_id'];
            $review->user_id = $_SESSION['user_id'];
            $review->rating = (int)$_POST['rating'];
            $review->comment = $_POST['comment'] ?? '';

            if ($review->update()) {
                header("Location: index.php?action=my_bookings&msg=review_updated");
            } else {
                header("Location: index.php?action=my_bookings&error=update_failed");
            }
            exit;
        }
    }

    public function deleteReview() {
        if (isset($_GET['id'])) {
            if (!isset($_GET['csrf_token']) || !hash_equals($_SESSION['csrf_token'] ?? '', $_GET['csrf_token'])) {
                header("Location: index.php?action=my_bookings&error=csrf_invalid");
                exit;
            }

            $database = new Database();
            $db = $database->getConnection();
            
            $review = new Review($db);
            $review->id = $_GET['id'];
            $review->user_id = $_SESSION['user_id'];
            
            if ($review->delete()) {
                header("Location: index.php?action=my_bookings&msg=review_deleted");
            }
            exit;
        }
    }

    public function apiCheckAvailability() {
        header('Content-Type: application/json; charset=UTF-8');
        if(!isset($_GET['pitch_id']) || !isset($_GET['date'])) {
            echo json_encode(['error' => 'Missing parameters'], JSON_UNESCAPED_UNICODE);
            exit;
        }

        $database = new Database();
        $db = $database->getConnection();
        
        $pitch = new Pitch($db);
        $pitchData = $pitch->readOne($_GET['pitch_id']);
        if(!$pitchData) {
            echo json_encode(['error' => 'Pitch not found'], JSON_UNESCAPED_UNICODE);
            exit;
        }

        $totalCourts = (int)$pitchData['quantity'];
        $booking = new Booking($db);
        $slots = $booking->getDailyHourlyMatrix($_GET['pitch_id'], $_GET['date'], $totalCourts);

        if (isset($_GET['start']) && isset($_GET['end']) && $_GET['start'] !== '' && $_GET['end'] !== '') {
            $overlapping = $booking->getConfirmedOverlappingCount($_GET['pitch_id'], $_GET['date'], $_GET['start'], $_GET['end']);
            $occupiedCourts = $booking->getOccupiedCourts($_GET['pitch_id'], $_GET['date'], $_GET['start'], $_GET['end'], $totalCourts);
            $available = max(0, $totalCourts - $overlapping);
            echo json_encode([
                'booked' => $overlapping,
                'total' => $totalCourts,
                'available' => $available,
                'occupied_courts' => $occupiedCourts,
                'slots' => $slots
            ], JSON_UNESCAPED_UNICODE);
            exit;
        }

        echo json_encode([
            'total' => $totalCourts,
            'slots' => $slots
        ], JSON_UNESCAPED_UNICODE);
        exit;
    }

    public function apiAiSmartSearch() {
        header('Content-Type: application/json; charset=UTF-8');

        $inputRaw = file_get_contents('php://input');
        $jsonData = json_decode($inputRaw, true) ?: [];

        $prompt = $_POST['prompt'] ?? $jsonData['prompt'] ?? $_GET['prompt'] ?? '';
        $userLat = $_POST['user_lat'] ?? $jsonData['user_lat'] ?? $_GET['user_lat'] ?? null;
        $userLng = $_POST['user_lng'] ?? $jsonData['user_lng'] ?? $_GET['user_lng'] ?? null;

        if (empty(trim($prompt))) {
            echo json_encode([
                'success' => false,
                'message' => 'Vui lòng nhập yêu cầu tìm sân (Ví dụ: Chiều nay 18h ở Bình Thạnh giá dưới 100k).'
            ], JSON_UNESCAPED_UNICODE);
            exit;
        }

        $database = new Database();
        $db = $database->getConnection();

        require_once 'models/AiSmartBooking.php';
        $aiModel = new AiSmartBooking($db);

        $parsed = $aiModel->parseNaturalLanguage($prompt);
        $rankedPitches = $aiModel->searchAndRankPitches($parsed, $userLat, $userLng, 4);
        $assistantMessage = $aiModel->generateAssistantMessage($parsed, $rankedPitches);

        echo json_encode([
            'success'         => true,
            'parsed'          => $parsed,
            'message'         => $assistantMessage,
            'recommendations' => $rankedPitches,
            'count'           => count($rankedPitches)
        ], JSON_UNESCAPED_UNICODE);
        exit;
    }

    public function apiAiChat() {
        header('Content-Type: application/json; charset=UTF-8');

        $inputRaw = file_get_contents('php://input');
        $jsonData = json_decode($inputRaw, true) ?: [];

        $message = $_POST['message'] ?? $jsonData['message'] ?? $_GET['message'] ?? '';
        $userLat = $_POST['user_lat'] ?? $jsonData['user_lat'] ?? $_GET['user_lat'] ?? null;
        $userLng = $_POST['user_lng'] ?? $jsonData['user_lng'] ?? $_GET['user_lng'] ?? null;

        if (empty(trim($message))) {
            echo json_encode([
                'success' => false,
                'message' => 'Vui lòng nhập tin nhắn cho Trợ lý AI.'
            ], JSON_UNESCAPED_UNICODE);
            exit;
        }

        $database = new Database();
        $db = $database->getConnection();

        require_once __DIR__ . '/../ai_engine/Predictor.php';
        $predictor = new Predictor($db);
        $userId = $_SESSION['user_id'] ?? null;
        $result = $predictor->processMessage($message, $userLat, $userLng, $userId);

        echo json_encode([
            'success'      => true,
            'reply'        => $result['reply'],
            'intent'       => $result['intent'],
            'confidence'   => $result['confidence'],
            'entities'     => $result['entities'] ?? [],
            'pitches'      => $result['pitches'] ?? [],
            'opponents'    => $result['opponents'] ?? [],
            'quick_ticket' => $result['quick_ticket'] ?? null,
            'suggestions'  => $result['suggestions'] ?? []
        ], JSON_UNESCAPED_UNICODE);
        exit;
    }
}
?>
