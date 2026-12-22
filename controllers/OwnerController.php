<?php
class OwnerController {
        public function exportBookings() {
        if (!isset($_SESSION["user_id"])) exit;
        
        $database = new Database();
        $db = $database->getConnection();
        
        $query = "SELECT b.id, u.name as user_name, p.name as pitch_name, b.booking_date, b.start_time, b.end_time, b.total_price, b.status 
                  FROM bookings b 
                  LEFT JOIN users u ON b.user_id = u.id 
                  LEFT JOIN pitches p ON b.pitch_id = p.id 
                  WHERE p.owner_id = ? 
                  ORDER BY b.created_at DESC";
        $stmt = $db->prepare($query);
        $stmt->execute([$_SESSION["user_id"]]);
        
        header("Content-Type: text/csv; charset=utf-8");
        header("Content-Disposition: attachment; filename=owner_bookings_export.csv");
        $output = fopen("php://output", "w");
        // Windows excel uses UTF-8 BOM
        fputs($output, "﻿");
        fputcsv($output, ["ID", "Khach Hang", "San", "Ngay", "Gio Bat Dau", "Gio Ket Thuc", "Tong Tien", "Trang Thai"]);
        
        while($row = $stmt->fetch(PDO::FETCH_ASSOC)) {
            fputcsv($output, $row);
        }
        fclose($output);
        exit;
    }
    public function dashboard() {
        $database = new Database();
        $db = $database->getConnection();
        
        $owner_id = $_SESSION['user_id'];

        $pitch = new Pitch($db);
        $stmt_pitches = $pitch->readByOwner($owner_id);
        $total_pitches = $stmt_pitches->rowCount();

        $booking = new Booking($db);
        $stmt_bookings = $booking->readByOwner($owner_id);
        $bookings = $stmt_bookings->fetchAll(PDO::FETCH_ASSOC);
        $total_bookings = count($bookings);
        
        $total_revenue = 0;
        foreach($bookings as $b) {
            if($b['status'] == 'confirmed' || $b['status'] == 'pending') {
                $total_revenue += $b['total_price'];
            }
        }

        // --- MATCHMAKING LOGIC ---
        $matchModel = new Matchmaking($db);
        $matches = $matchModel->getMatchesForOwner($_SESSION['user_id'])->fetchAll(PDO::FETCH_ASSOC);

        // Lọc Booking thông thường khỏi bảng (giấu các booking sinh ra từ Cáp Kèo)
        $match_booking_ids = [];
        foreach($matches as $m) {
            if (!empty($m['booking_id'])) {
                $match_booking_ids[$m['booking_id']] = true;
            }
        }
        $regular_bookings = [];
        foreach($bookings as $b) {
            $is_match = false;
            if (isset($match_booking_ids[$b['id']])) {
                $is_match = true;
            } else {
                foreach($matches as $m) {
                    if ($b['pitch_id'] == $m['pitch_id'] && $b['booking_date'] == $m['play_date'] && $b['start_time'] == $m['start_time'] && ($b['user_id'] == $m['user_id'] || $b['user_id'] == $m['opponent_id'])) {
                        $is_match = true;
                        break;
                    }
                }
            }
            if (!$is_match) {
                $regular_bookings[] = $b;
            }
        }
        $bookings = $regular_bookings;
        
        // Cần Ranking model cho Dashboard
        require_once 'models/Ranking.php';
        $ranking = new Ranking($db);

        // Thống kê Doanh thu 7 ngày và Phân bổ khung giờ cho Chart.js
        $revenue_stats = $booking->getWeeklyRevenueStats($owner_id);
        $occupancy_stats = $booking->getHourlyOccupancyStats($owner_id);

        $page_title = "Dashboard Chủ Sân";
        $content = 'owner/dashboard.php';
        require_once 'views/layout.php';
    }

    public function approveMatchBooking() {
        $match_id = $_POST['match_id'] ?? $_GET['match_id'] ?? null;
        if($match_id) {
            $database = new Database();
            $db = $database->getConnection();
            $query = "SELECT m.*, p.owner_id FROM matchmaking m INNER JOIN pitches p ON m.pitch_id = p.id WHERE m.id = ?";
            $s = $db->prepare($query);
            $s->execute([$match_id]);
            if($m = $s->fetch(PDO::FETCH_ASSOC)) {
                // Kiểm tra phân quyền chủ sân
                if ($m['owner_id'] != $_SESSION['user_id'] && ($_SESSION['user_role'] ?? '') !== 'admin') {
                    header("Location: index.php?action=owner_dashboard&error=unauthorized");
                    exit;
                }
                $upd = "UPDATE bookings SET status = 'confirmed' WHERE pitch_id = ? AND booking_date = ? AND start_time = ?";
                $u = $db->prepare($upd);
                $u->execute([$m['pitch_id'], $m['play_date'], $m['start_time']]);
                header("Location: index.php?action=owner_dashboard&msg=booking_confirmed");
                exit;
            }
        }
        header("Location: index.php?action=owner_dashboard");
        exit;
    }

    public function reportResult() {
        if ($_SERVER['REQUEST_METHOD'] == 'POST' && isset($_POST['match_id'])) {
            $database = new Database();
            $db = $database->getConnection();
            $matchModel = new Matchmaking($db);
            
            $matchId = (int)$_POST['match_id'];
            $matchResult = $_POST['match_result'] ?? '';
            $redirectTo = !empty($_POST['redirect_to']) ? $_POST['redirect_to'] : 'owner_matches';
            $isAjax = !empty($_SERVER['HTTP_X_REQUESTED_WITH']) || isset($_REQUEST['is_ajax']);

            $res = $matchModel->reportResult($matchId, $matchResult, $_SESSION['user_id']);
            if ($res && !empty($res['success'])) {
                $hPoints = (int)($res['host_points'] ?? 0);
                $gPoints = (int)($res['guest_points'] ?? 0);
                $hSign = ($hPoints >= 0 ? '+' : '') . $hPoints;
                $gSign = ($gPoints >= 0 ? '+' : '') . $gPoints;

                if ($isAjax) {
                    header('Content-Type: application/json; charset=UTF-8');
                    echo json_encode([
                        'success' => true,
                        'message' => "Cập nhật kết quả thành công! Chủ nhà: {$hSign} Elo | Đội khách: {$gSign} Elo.",
                        'host_points' => $hPoints,
                        'guest_points' => $gPoints,
                        'result' => $res['result']
                    ], JSON_UNESCAPED_UNICODE);
                    exit;
                }
                header("Location: index.php?action={$redirectTo}&msg=reported&h_elo={$hPoints}&g_elo={$gPoints}&res={$res['result']}");
            } else {
                if ($isAjax) {
                    header('Content-Type: application/json; charset=UTF-8');
                    echo json_encode([
                        'success' => false,
                        'message' => "Không thể cập nhật kết quả (kết quả đã được chốt trước đó hoặc không hợp lệ)."
                    ], JSON_UNESCAPED_UNICODE);
                    exit;
                }
                header("Location: index.php?action={$redirectTo}&error=failed");
            }
            exit;
        }
    }

    public function matches() {
        if (!isset($_SESSION['user_id'])) {
            header("Location: index.php?action=login");
            exit;
        }
        $database = new Database();
        $db = $database->getConnection();
        require_once 'models/Matchmaking.php';
        $matchModel = new Matchmaking($db);
        $matches = $matchModel->getMatchesForOwner($_SESSION['user_id'])->fetchAll(PDO::FETCH_ASSOC);

        $page_title = "Quản Lý Kèo Thi Đấu";
        $content = 'owner/matches.php';
        require_once 'views/layout.php';
    }

    public function approveHostPayment() {
        $id = $_POST['id'] ?? $_GET['id'] ?? null;
        if ($id) {
            $database = new Database();
            $db = $database->getConnection();

            // Kiểm tra phân quyền chủ sân
            $mStmt = $db->prepare("SELECT m.*, p.owner_id FROM matchmaking m INNER JOIN pitches p ON m.pitch_id = p.id WHERE m.id = ?");
            $mStmt->execute([$id]);
            $m = $mStmt->fetch(PDO::FETCH_ASSOC);

            if (!$m || ($m['owner_id'] != $_SESSION['user_id'] && ($_SESSION['user_role'] ?? '') !== 'admin')) {
                if (!empty($_SERVER['HTTP_X_REQUESTED_WITH']) || isset($_GET['is_ajax']) || isset($_POST['is_ajax'])) {
                    header('Content-Type: application/json; charset=UTF-8');
                    echo json_encode(['success' => false, 'message' => 'Lỗi phân quyền: Trận đấu không thuộc cụm sân bạn quản lý.'], JSON_UNESCAPED_UNICODE);
                    exit;
                }
                header("Location: index.php?action=owner_dashboard&error=unauthorized");
                exit;
            }

            $query = "UPDATE matchmaking SET host_paid = 1, host_checkin = 1, host_checkin_time = NOW() WHERE id = ?";
            $stmt = $db->prepare($query);
            $stmt->execute([$id]);

            // Đồng bộ trạng thái vé match_tickets
            $db->prepare("UPDATE match_tickets SET is_checked_in = 1, checked_in_at = NOW(), payment_status = 'paid' WHERE user_id = ? AND play_date = ? AND start_time = ?")
               ->execute([$m['user_id'], $m['play_date'], $m['start_time']]);

            $isAjax = !empty($_SERVER['HTTP_X_REQUESTED_WITH']) || isset($_GET['is_ajax']) || isset($_POST['is_ajax']) || (isset($_SERVER['HTTP_ACCEPT']) && strpos($_SERVER['HTTP_ACCEPT'], 'application/json') !== false);
            if ($isAjax) {
                header('Content-Type: application/json; charset=UTF-8');
                echo json_encode(['success' => true, 'message' => 'Xác nhận thu 50% tiền sân Chủ Nhà thành công!', 'party' => 'host'], JSON_UNESCAPED_UNICODE);
                exit;
            }

            $redirect = (isset($_SERVER['HTTP_REFERER']) && strpos($_SERVER['HTTP_REFERER'], 'owner_matches') !== false) 
                ? "index.php?action=owner_matches&msg=payment_approved" 
                : "index.php?action=owner_dashboard&msg=payment_approved";
            header("Location: " . $redirect);
            exit;
        }
    }

    public function approveGuestPayment() {
        $id = $_POST['id'] ?? $_GET['id'] ?? null;
        if ($id) {
            $database = new Database();
            $db = $database->getConnection();

            // Kiểm tra phân quyền chủ sân
            $mStmt = $db->prepare("SELECT m.*, p.owner_id FROM matchmaking m INNER JOIN pitches p ON m.pitch_id = p.id WHERE m.id = ?");
            $mStmt->execute([$id]);
            $m = $mStmt->fetch(PDO::FETCH_ASSOC);

            if (!$m || ($m['owner_id'] != $_SESSION['user_id'] && ($_SESSION['user_role'] ?? '') !== 'admin')) {
                if (!empty($_SERVER['HTTP_X_REQUESTED_WITH']) || isset($_GET['is_ajax']) || isset($_POST['is_ajax'])) {
                    header('Content-Type: application/json; charset=UTF-8');
                    echo json_encode(['success' => false, 'message' => 'Lỗi phân quyền: Trận đấu không thuộc cụm sân bạn quản lý.'], JSON_UNESCAPED_UNICODE);
                    exit;
                }
                header("Location: index.php?action=owner_dashboard&error=unauthorized");
                exit;
            }

            $query = "UPDATE matchmaking SET guest_paid = 1, guest_checkin = 1, guest_checkin_time = NOW() WHERE id = ?";
            $stmt = $db->prepare($query);
            $stmt->execute([$id]);

            // Đồng bộ trạng thái vé match_tickets
            $db->prepare("UPDATE match_tickets SET is_checked_in = 1, checked_in_at = NOW(), payment_status = 'paid' WHERE user_id = ? AND play_date = ? AND start_time = ?")
               ->execute([$m['opponent_id'], $m['play_date'], $m['start_time']]);

            $isAjax = !empty($_SERVER['HTTP_X_REQUESTED_WITH']) || isset($_GET['is_ajax']) || isset($_POST['is_ajax']) || (isset($_SERVER['HTTP_ACCEPT']) && strpos($_SERVER['HTTP_ACCEPT'], 'application/json') !== false);
            if ($isAjax) {
                header('Content-Type: application/json; charset=UTF-8');
                echo json_encode(['success' => true, 'message' => 'Xác nhận thu 50% tiền sân Đội Khách thành công!', 'party' => 'guest'], JSON_UNESCAPED_UNICODE);
                exit;
            }

            $redirect = (isset($_SERVER['HTTP_REFERER']) && strpos($_SERVER['HTTP_REFERER'], 'owner_matches') !== false) 
                ? "index.php?action=owner_matches&msg=payment_approved" 
                : "index.php?action=owner_dashboard&msg=payment_approved";
            header("Location: " . $redirect);
            exit;
        }
    }

    public function confirmNoShow() {
        $matchId = isset($_POST['match_id']) ? (int)$_POST['match_id'] : (isset($_GET['match_id']) ? (int)$_GET['match_id'] : null);
        $decision = $_POST['decision'] ?? $_GET['decision'] ?? 'confirm';

        if (!isset($_SESSION['user_id']) || !$matchId) {
            header("Location: index.php?action=owner_dashboard");
            exit;
        }

        $database = new Database();
        $db = $database->getConnection();

        require_once 'models/MatchTicket.php';
        $ticketModel = new MatchTicket($db);
        $res = $ticketModel->ownerHandleNoShow($matchId, $_SESSION['user_id'], $decision);

        $redirect = (isset($_SERVER['HTTP_REFERER']) && strpos($_SERVER['HTTP_REFERER'], 'owner_matches') !== false) 
            ? "index.php?action=owner_matches" 
            : "index.php?action=owner_dashboard";

        if ($res['success']) {
            header("Location: " . $redirect . "&msg=" . urlencode($res['message_code']));
        } else {
            header("Location: " . $redirect . "&error=" . urlencode($res['message'] ?? 'failed'));
        }
        exit;
    }

    public function cancelMatch() {
        $id = $_POST['id'] ?? $_GET['id'] ?? null;
        if ($id) {
            $database = new Database();
            $db = $database->getConnection();
            $match = new Matchmaking($db);
            if($match->cancelMatchByOwner($id, $_SESSION['user_id'])) {
                header("Location: index.php?action=owner_dashboard&msg=cancelled");
            } else {
                header("Location: index.php?action=owner_dashboard&error=cancel_failed");
            }
            exit;
        }
    }

    public function schedule() {
        $database = new Database();
        $db = $database->getConnection();
        
        $owner_id = $_SESSION['user_id'];
        $date = $_GET['date'] ?? date('Y-m-d');

        $pitch = new Pitch($db);
        $stmt_pitches = $pitch->readByOwner($owner_id);
        $pitches = $stmt_pitches->fetchAll(PDO::FETCH_ASSOC);

        $booking = new Booking($db);
        $bookings = $booking->readScheduleByOwner($owner_id, $date);

        // Map bookings to pitches
        $pitch_schedules = [];
        foreach($pitches as $p) {
            $pitch_schedules[$p['id']] = [
                'pitch' => $p,
                'bookings' => []
            ];
        }

        foreach($bookings as $b) {
            if(isset($pitch_schedules[$b['pitch_id']])) {
                $pitch_schedules[$b['pitch_id']]['bookings'][] = $b;
            }
        }

        $page_title = "Lịch Đặt Sân";
        $content = 'owner/schedule.php';
        require_once 'views/layout.php';
    }

    public function pitches() {
        $database = new Database();
        $db = $database->getConnection();
        
        $owner_id = $_SESSION['user_id'];

        $pitch = new Pitch($db);
        $stmt = $pitch->readByOwner($owner_id);
        $pitches = $stmt->fetchAll(PDO::FETCH_ASSOC);

        $page_title = "Quản Lý Sân";
        $content = 'owner/pitches.php';
        require_once 'views/layout.php';
    }

    public function addPitch() {
        $page_title = "Thêm Sân Bóng Mới";
        $content = 'owner/add_pitch.php';
        require_once 'views/layout.php';
    }

    public function storePitch() {
        if ($_SERVER['REQUEST_METHOD'] == 'POST') {
            $database = new Database();
            $db = $database->getConnection();
            
            $pitch = new Pitch($db);
            
            $data = [
                'owner_id' => $_SESSION['user_id'],
                'name' => $_POST['name'] ?? '',
                'location' => $_POST['location'] ?? '',
                'district' => $_POST['district'] ?? '',
                'city' => $_POST['city'] ?? 'TP.HCM',
                'type' => $_POST['type'] ?? '',
                'quantity' => $_POST['quantity'] ?? 1,
                'price_per_hour' => $_POST['price_per_hour'] ?? 0,
                'description' => $_POST['description'] ?? '',
                'image_url' => $_POST['image_url'] ?? '',
                'latitude' => $_POST['latitude'] ?? null,
                'longitude' => $_POST['longitude'] ?? null
            ];

            // Handle file upload if provided safely
            if (isset($_FILES['image_file']) && $_FILES['image_file']['error'] == 0) {
                $max_size = 5 * 1024 * 1024; // 5MB limit
                $allowed_extensions = ['jpg', 'jpeg', 'png', 'webp', 'gif'];
                $allowed_mimes = ['image/jpeg', 'image/png', 'image/webp', 'image/gif'];

                $file_size = $_FILES['image_file']['size'];
                $ext = strtolower(pathinfo($_FILES['image_file']['name'], PATHINFO_EXTENSION));

                $finfo = finfo_open(FILEINFO_MIME_TYPE);
                $mime = finfo_file($finfo, $_FILES['image_file']['tmp_name']);
                finfo_close($finfo);
                
                if ($file_size <= $max_size && in_array($ext, $allowed_extensions) && in_array($mime, $allowed_mimes)) {
                    $upload_dir = 'assets/uploads/pitches/';
                    if (!file_exists($upload_dir)) {
                        mkdir($upload_dir, 0755, true);
                    }
                    
                    $file_name = bin2hex(random_bytes(16)) . '.' . $ext;
                    $target_file = $upload_dir . $file_name;
                    
                    if (move_uploaded_file($_FILES['image_file']['tmp_name'], $target_file)) {
                        $data['image_url'] = $target_file;
                    }
                }
            }
            
            if ($pitch->create($data)) {
                header("Location: index.php?action=owner_pitches&msg=added");
            } else {
                header("Location: index.php?action=owner_add_pitch&error=1");
            }
            exit;
        }
    }

    public function editPitch() {
        if (!isset($_GET['id'])) {
            header("Location: index.php?action=owner_pitches");
            exit;
        }

        $database = new Database();
        $db = $database->getConnection();
        
        $pitch = new Pitch($db);
        $pitch_data = $pitch->readOne($_GET['id']);

        if (!$pitch_data || $pitch_data['owner_id'] != $_SESSION['user_id']) {
            header("Location: index.php?action=owner_pitches");
            exit;
        }

        $page_title = "Sửa Sân Bóng";
        $content = 'owner/edit_pitch.php';
        require_once 'views/layout.php';
    }

    public function updatePitch() {
        if ($_SERVER['REQUEST_METHOD'] == 'POST' && isset($_POST['id'])) {
            $database = new Database();
            $db = $database->getConnection();
            
            $pitch = new Pitch($db);
            $id = $_POST['id'];
            
            // Verify ownership first
            $pitch_data = $pitch->readOne($id);
            if (!$pitch_data || $pitch_data['owner_id'] != $_SESSION['user_id']) {
                header("Location: index.php?action=owner_pitches");
                exit;
            }
            
            $data = [
                'owner_id' => $_SESSION['user_id'],
                'name' => $_POST['name'] ?? '',
                'location' => $_POST['location'] ?? '',
                'district' => $_POST['district'] ?? '',
                'city' => $_POST['city'] ?? 'TP.HCM',
                'type' => $_POST['type'] ?? '',
                'quantity' => $_POST['quantity'] ?? 1,
                'price_per_hour' => $_POST['price_per_hour'] ?? 0,
                'description' => $_POST['description'] ?? '',
                'image_url' => $_POST['image_url'] ?? '',
                'latitude' => $_POST['latitude'] ?? null,
                'longitude' => $_POST['longitude'] ?? null
            ];

            // Handle file upload if provided safely
            if (isset($_FILES['image_file']) && $_FILES['image_file']['error'] == 0) {
                $max_size = 5 * 1024 * 1024; // 5MB limit
                $allowed_extensions = ['jpg', 'jpeg', 'png', 'webp', 'gif'];
                $allowed_mimes = ['image/jpeg', 'image/png', 'image/webp', 'image/gif'];

                $file_size = $_FILES['image_file']['size'];
                $ext = strtolower(pathinfo($_FILES['image_file']['name'], PATHINFO_EXTENSION));

                $finfo = finfo_open(FILEINFO_MIME_TYPE);
                $mime = finfo_file($finfo, $_FILES['image_file']['tmp_name']);
                finfo_close($finfo);
                
                if ($file_size <= $max_size && in_array($ext, $allowed_extensions) && in_array($mime, $allowed_mimes)) {
                    $upload_dir = 'assets/uploads/pitches/';
                    if (!file_exists($upload_dir)) {
                        mkdir($upload_dir, 0755, true);
                    }
                    
                    $file_name = bin2hex(random_bytes(16)) . '.' . $ext;
                    $target_file = $upload_dir . $file_name;
                    
                    if (move_uploaded_file($_FILES['image_file']['tmp_name'], $target_file)) {
                        $data['image_url'] = $target_file;
                    }
                }
            }
            
            if ($pitch->update($data, $id)) {
                header("Location: index.php?action=owner_pitches&msg=updated");
            } else {
                header("Location: index.php?action=owner_edit_pitch&id=$id&error=1");
            }
            exit;
        }
    }

    public function deletePitch() {
        if (isset($_GET['id'])) {
            if (!isset($_GET['csrf_token']) || !hash_equals($_SESSION['csrf_token'] ?? '', $_GET['csrf_token'])) {
                header("Location: index.php?action=owner_pitches&error=csrf_invalid");
                exit;
            }
            $database = new Database();
            $db = $database->getConnection();
            $pitch = new Pitch($db);
            $pitchId = (int)$_GET['id'];
            $ownerId = (int)$_SESSION['user_id'];

            if ($pitch->delete($pitchId, $ownerId)) {
                header("Location: index.php?action=owner_pitches&msg=deleted");
            } else {
                header("Location: index.php?action=owner_pitches&error=delete_failed");
            }
            exit;
        }
        header("Location: index.php?action=owner_pitches");
        exit;
    }

    public function updateBookingStatus() {
        $bookingId = $_POST['id'] ?? $_GET['id'] ?? null;
        $newStatus = $_POST['status'] ?? $_GET['status'] ?? null;
        if($bookingId && $newStatus) {
            $database = new Database();
            $db = $database->getConnection();
            
            $booking = new Booking($db);

            if ($newStatus == 'confirmed') {
                // Fetch current booking data to check overlapping
                $query = "SELECT pitch_id, booking_date, start_time, end_time FROM bookings WHERE id = :id";
                $stmt = $db->prepare($query);
                $stmt->bindParam(':id', $bookingId);
                $stmt->execute();
                $bData = $stmt->fetch(PDO::FETCH_ASSOC);

                if ($bData) {
                    $pitch = new Pitch($db);
                    $pitchData = $pitch->readOne($bData['pitch_id']);

                    $overlapping = $booking->getConfirmedOverlappingCount($bData['pitch_id'], $bData['booking_date'], $bData['start_time'], $bData['end_time'], false);
                    
                    if ($overlapping >= $pitchData['quantity']) {
                        if (!empty($_SERVER['HTTP_X_REQUESTED_WITH']) || isset($_GET['is_ajax']) || isset($_POST['is_ajax'])) {
                            header('Content-Type: application/json; charset=UTF-8');
                            echo json_encode(['success' => false, 'message' => "Không thể xác nhận: Sân đã đạt tối đa số lượng (Tối đa: {$pitchData['quantity']}) vào khung giờ này."], JSON_UNESCAPED_UNICODE);
                            exit;
                        }
                        die("<h3 style='color:red;'>Không thể xác nhận: Sân đã đạt tối đa số lượng (Tối đa: {$pitchData['quantity']}) vào khung giờ này.</h3><br><a href='index.php?action=owner_dashboard'>Quay lại</a>");
                    }
                }
            }

            // Kiểm tra phân quyền: Đơn đặt sân phải thuộc cụm sân do Owner này sở hữu (hoặc Admin)
            $checkOwnerQuery = "SELECT b.id, p.owner_id FROM bookings b INNER JOIN pitches p ON b.pitch_id = p.id WHERE b.id = ?";
            $chkStmt = $db->prepare($checkOwnerQuery);
            $chkStmt->execute([$bookingId]);
            $ownerRow = $chkStmt->fetch(PDO::FETCH_ASSOC);
            $isAuthorized = ($ownerRow && ($ownerRow['owner_id'] == $_SESSION['user_id'] || ($_SESSION['user_role'] ?? '') === 'admin'));
            if (!$isAuthorized) {
                if (!empty($_SERVER['HTTP_X_REQUESTED_WITH']) || isset($_GET['is_ajax']) || isset($_POST['is_ajax'])) {
                    header('Content-Type: application/json; charset=UTF-8');
                    echo json_encode(['success' => false, 'message' => 'Lỗi phân quyền: Đơn đặt sân không thuộc cụm sân bạn quản lý.'], JSON_UNESCAPED_UNICODE);
                    exit;
                }
                header("Location: index.php?action=owner_dashboard&error=unauthorized_booking");
                exit;
            }

            $booking->updateStatus($bookingId, $newStatus);

            if ($newStatus == 'cancelled') {
                $q = "SELECT b.user_id, b.booking_date, b.start_time, b.total_price, b.payment_method, b.payment_status, p.name as pitch_name FROM bookings b LEFT JOIN pitches p ON b.pitch_id = p.id WHERE b.id = ? AND b.user_id IS NOT NULL";
                $s = $db->prepare($q);
                $s->execute([$bookingId]);
                if($bData = $s->fetch(PDO::FETCH_ASSOC)) {
                    $owner_id = $_SESSION['user_id'];
                    $refundNote = '';
                    if (($bData['payment_method'] ?? '') === 'vietqr' && ($bData['payment_status'] ?? '') === 'paid' && (float)$bData['total_price'] > 0) {
                        try {
                            $db->exec("CREATE TABLE IF NOT EXISTS refund_requests (
                                id INT AUTO_INCREMENT PRIMARY KEY,
                                user_id INT NOT NULL,
                                booking_id INT DEFAULT NULL,
                                match_id INT DEFAULT NULL,
                                amount DECIMAL(12,2) NOT NULL,
                                reason VARCHAR(255) DEFAULT NULL,
                                bank_name VARCHAR(100) DEFAULT NULL,
                                bank_account VARCHAR(50) DEFAULT NULL,
                                account_holder VARCHAR(150) DEFAULT NULL,
                                status ENUM('pending', 'completed', 'rejected') DEFAULT 'pending',
                                admin_note VARCHAR(255) DEFAULT NULL,
                                created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
                                processed_at TIMESTAMP NULL DEFAULT NULL,
                                INDEX idx_refund_user (user_id),
                                INDEX idx_refund_status (status),
                                INDEX idx_refund_booking (booking_id)
                            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
                            $chkRef = $db->prepare("SELECT id FROM refund_requests WHERE booking_id = ? AND user_id = ? LIMIT 1");
                            $chkRef->execute([$bookingId, $bData['user_id']]);
                            if (!$chkRef->fetchColumn()) {
                                $cuStmt = $db->prepare("SELECT bank_name, bank_account, bank_account_holder FROM users WHERE id = ? LIMIT 1");
                                $cuStmt->execute([$bData['user_id']]);
                                $cu = $cuStmt->fetch(PDO::FETCH_ASSOC) ?: [];
                                $refReason = "Hoàn tiền đơn VietQR #{$bookingId} bị Chủ sân hủy (" . ($bData['pitch_name'] ?? 'Sân cầu lông') . ")";
                                $db->prepare("INSERT INTO refund_requests (user_id, booking_id, amount, reason, bank_name, bank_account, account_holder, status) VALUES (?, ?, ?, ?, ?, ?, ?, 'pending')")
                                   ->execute([
                                       $bData['user_id'],
                                       $bookingId,
                                       (float)$bData['total_price'],
                                       $refReason,
                                       $cu['bank_name'] ?? '',
                                       $cu['bank_account'] ?? '',
                                       $cu['bank_account_holder'] ?? ''
                                   ]);
                            }
                            $refundNote = " Phiếu hoàn tiền " . number_format((float)$bData['total_price'], 0, ',', '.') . "đ đã được chuyển tới Admin để hoàn trả về tài khoản của bạn.";
                        } catch (\Exception $e) {}
                    }
                    $content = "Lịch đặt sân của bạn vào ngày " . date('d/m', strtotime($bData['booking_date'])) . " lúc " . substr($bData['start_time'], 0, 5) . " đã bị Chủ sân HỦY." . ($refundNote ?: " Tiền sân (nếu đã thanh toán) sẽ được đối soát hoàn lại.");
                    $msg_q = "INSERT INTO messages (sender_id, receiver_id, content) VALUES (?, ?, ?)";
                    $msg_s = $db->prepare($msg_q);
                    $msg_s->execute([$owner_id, $bData['user_id'], $content]);
                }
            }

            $isAjax = !empty($_SERVER['HTTP_X_REQUESTED_WITH']) || isset($_GET['is_ajax']) || isset($_POST['is_ajax']) || (isset($_SERVER['HTTP_ACCEPT']) && strpos($_SERVER['HTTP_ACCEPT'], 'application/json') !== false);
            if ($isAjax) {
                header('Content-Type: application/json; charset=UTF-8');
                $msg = ($newStatus === 'confirmed') ? 'Đã duyệt đơn đặt sân thành công!' : 'Đã hủy đơn đặt sân thành công!';
                echo json_encode(['success' => true, 'booking_id' => $bookingId, 'new_status' => $newStatus, 'message' => $msg], JSON_UNESCAPED_UNICODE);
                exit;
            }
        }
        header("Location: index.php?action=owner_dashboard");
        exit;
    }

    public function reviews() {
        $database = new Database();
        $db = $database->getConnection();
        
        $owner_id = $_SESSION['user_id'];

        $review = new Review($db);
        $stmt_reviews = $review->readByOwner($owner_id);
        $reviews = $stmt_reviews->fetchAll(PDO::FETCH_ASSOC);

        $page_title = "Đánh Giá Của Khách";
        $content = 'owner/reviews.php';
        require_once 'views/layout.php';
    }

    public function services() {
        $database = new Database();
        $db = $database->getConnection();

        $owner_id = $_SESSION['user_id'];
        $pitch = new Pitch($db);
        $ownerPitches = $pitch->readByOwner($owner_id)->fetchAll(PDO::FETCH_ASSOC);

        $service = new Service($db);
        if (($_SESSION['user_role'] ?? '') === 'admin') {
            $ownerPitches = $pitch->readAll()->fetchAll(PDO::FETCH_ASSOC);
            $services = $service->readByPitch();
        } else {
            $pitchIds = array_map('intval', array_column($ownerPitches, 'id'));
            if (!empty($pitchIds)) {
                $inClause = implode(',', $pitchIds);
                $stmt = $db->query("SELECT * FROM services WHERE pitch_id IN ($inClause) ORDER BY id ASC");
                $services = $stmt ? $stmt->fetchAll(PDO::FETCH_ASSOC) : [];
            } else {
                $services = [];
            }
        }

        $page_title = "Quản Lý Dịch Vụ Sân Cầu Lông";
        $content = 'owner/services.php';
        require_once 'views/layout.php';
    }

    public function storeService() {
        if ($_SERVER['REQUEST_METHOD'] == 'POST') {
            $database = new Database();
            $db = $database->getConnection();

            $pitch_id = !empty($_POST['pitch_id']) ? (int)$_POST['pitch_id'] : null;
            if (!$pitch_id) {
                header("Location: index.php?action=owner_services&error=missing_pitch");
                exit;
            }

            if (($_SESSION['user_role'] ?? '') !== 'admin') {
                $chk = $db->prepare("SELECT id FROM pitches WHERE id = ? AND owner_id = ?");
                $chk->execute([$pitch_id, $_SESSION['user_id']]);
                if (!$chk->fetch()) {
                    header("Location: index.php?action=owner_services&error=unauthorized_pitch");
                    exit;
                }
            }

            $service = new Service($db);
            $data = [
                'pitch_id' => $pitch_id,
                'name' => $_POST['name'],
                'category' => $_POST['category'] ?? 'beverage',
                'price' => $_POST['price'],
                'unit' => $_POST['unit'] ?? 'Cái',
                'stock' => $_POST['stock'] ?? 100
            ];

            $service->create($data);
            header("Location: index.php?action=owner_services&msg=created");
            exit;
        }
    }

    public function deleteService() {
        if (isset($_GET['id'])) {
            if (!isset($_GET['csrf_token']) || !hash_equals($_SESSION['csrf_token'] ?? '', $_GET['csrf_token'])) {
                header("Location: index.php?action=owner_services&error=csrf_invalid");
                exit;
            }
            $database = new Database();
            $db = $database->getConnection();

            $service_id = (int)$_GET['id'];
            if (($_SESSION['user_role'] ?? '') !== 'admin') {
                $chk = $db->prepare("SELECT s.id FROM services s INNER JOIN pitches p ON s.pitch_id = p.id WHERE s.id = ? AND p.owner_id = ?");
                $chk->execute([$service_id, $_SESSION['user_id']]);
                if (!$chk->fetch()) {
                    header("Location: index.php?action=owner_services&error=unauthorized_service");
                    exit;
                }
            }

            $service = new Service($db);
            $service->delete($service_id);
            header("Location: index.php?action=owner_services&msg=deleted");
            exit;
        }
    }

    public function createWalkinBooking() {
        if ($_SERVER['REQUEST_METHOD'] == 'POST') {
            $database = new Database();
            $db = $database->getConnection();

            $booking = new Booking($db);
            $pitch_id = $_POST['pitch_id'] ?? null;
            $customer_name = $_POST['customer_name'] ?? 'Khách vãng lai';
            $customer_phone = $_POST['customer_phone'] ?? '0900000000';
            $booking_date = $_POST['booking_date'] ?? date('Y-m-d');
            $start_time = $_POST['start_time'] ?? '18:00';
            $end_time = $_POST['end_time'] ?? '19:00';
            $payment_method = $_POST['payment_method'] ?? 'cash';
            $payment_status = $_POST['payment_status'] ?? 'paid';
            $booking_type = $_POST['booking_type'] ?? 'walk_in';
            $services_note = $_POST['services_note'] ?? 'Đơn đặt trực tiếp tại quầy Lễ tân';

            if (strlen($start_time) == 5) $start_time .= ':00';
            if (strlen($end_time) == 5) $end_time .= ':00';

            // Check overlap
            $pitchModel = new Pitch($db);
            $pitchData = $pitchModel->readOne($pitch_id);
            if (!$pitchData) {
                header("Location: index.php?action=owner_schedule&date={$booking_date}&error=invalid_pitch");
                exit;
            }

            $overlapping = $booking->getConfirmedOverlappingCount($pitch_id, $booking_date, $start_time, $end_time, true);
            if ($overlapping >= $pitchData['quantity']) {
                header("Location: index.php?action=owner_schedule&date={$booking_date}&error=overlapped");
                exit;
            }

            // Calculate price based on duration
            $start_dt = new DateTime($booking_date . ' ' . $start_time);
            $end_dt = new DateTime($booking_date . ' ' . $end_time);
            $hours = max(0.5, ($end_dt->getTimestamp() - $start_dt->getTimestamp()) / 3600);
            $calculated_price = $hours * $pitchData['price_per_hour'];
            $total_price = (!empty($_POST['total_price']) && (float)$_POST['total_price'] > 0) ? (float)$_POST['total_price'] : $calculated_price;

            $booking->pitch_id = $pitch_id;
            $booking->user_id = null;
            $booking->customer_name = $customer_name;
            $booking->customer_phone = $customer_phone;
            $booking->booking_date = $booking_date;
            $booking->start_time = $start_time;
            $booking->end_time = $end_time;
            $booking->total_price = $total_price;
            $booking->status = 'confirmed';
            $booking->payment_method = $payment_method;
            $booking->payment_status = $payment_status;
            $booking->services_note = $services_note;
            $booking->booking_type = $booking_type;
            $booking->created_by_user_id = $_SESSION['user_id'] ?? null;

            if ($booking->create()) {
                header("Location: index.php?action=owner_schedule&date={$booking_date}&msg=walkin_created");
            } else {
                header("Location: index.php?action=owner_schedule&date={$booking_date}&error=create_failed");
            }
            exit;
        }
    }

    public function staff() {
        $database = new Database();
        $db = $database->getConnection();
        $owner_id = $_SESSION['user_id'];

        $pitchModel = new Pitch($db);
        $pitches = $pitchModel->readByOwner($owner_id)->fetchAll(PDO::FETCH_ASSOC);

        $userModel = new User($db);
        $staff_list = $userModel->readStaffByOwner($owner_id);

        $page_title = "Quản Lý Nhân Viên Cụm Sân";
        $content = 'owner/staff.php';
        require_once 'views/layout.php';
    }

    public function createStaff() {
        if ($_SERVER['REQUEST_METHOD'] == 'POST') {
            $database = new Database();
            $db = $database->getConnection();

            $user = new User($db);
            $user->username = $_POST['username'] ?? '';
            $user->password = $_POST['password'] ?? '123456';
            $user->name = $_POST['name'] ?? '';
            $user->phone = $_POST['phone'] ?? '';
            $user->role = 'staff';
            $user->owner_id = $_SESSION['user_id'];
            $user->assigned_pitch_id = !empty($_POST['assigned_pitch_id']) ? $_POST['assigned_pitch_id'] : null;

            if ($user->usernameExists()) {
                header("Location: index.php?action=owner_staff&error=username_exists");
                exit;
            }

            if ($user->create()) {
                header("Location: index.php?action=owner_staff&msg=created");
            } else {
                header("Location: index.php?action=owner_staff&error=create_failed");
            }
            exit;
        }
    }

    public function assignStaff() {
        if ($_SERVER['REQUEST_METHOD'] == 'POST' && !empty($_POST['staff_id'])) {
            $database = new Database();
            $db = $database->getConnection();

            $userModel = new User($db);
            $staff_id = (int)$_POST['staff_id'];
            $pitch_id = !empty($_POST['assigned_pitch_id']) ? (int)$_POST['assigned_pitch_id'] : null;
            $owner_id = (int)$_SESSION['user_id'];

            // 1. Kiểm tra pitch_id có thực sự thuộc quyền sở hữu của Owner này không
            if ($pitch_id) {
                $pChk = $db->prepare("SELECT id FROM pitches WHERE id = ? AND owner_id = ?");
                $pChk->execute([$pitch_id, $owner_id]);
                if (!$pChk->fetch()) {
                    header("Location: index.php?action=owner_staff&error=unauthorized_pitch");
                    exit;
                }
            }

            // 2. Chống leo thang đặc quyền: Không cho phép đổi quyền của Admin hoặc Owner khác
            $uChk = $db->prepare("SELECT id, role FROM users WHERE id = ?");
            $uChk->execute([$staff_id]);
            $targetUser = $uChk->fetch(PDO::FETCH_ASSOC);
            if (!$targetUser || in_array($targetUser['role'], ['admin', 'owner'])) {
                header("Location: index.php?action=owner_staff&error=cannot_assign_protected_role");
                exit;
            }

            if ($userModel->assignStaffToPitch($staff_id, $owner_id, $pitch_id)) {
                header("Location: index.php?action=owner_staff&msg=assigned");
            } else {
                header("Location: index.php?action=owner_staff&error=assign_failed");
            }
            exit;
        }
    }

    public function removeStaff() {
        if (isset($_GET['id'])) {
            if (!isset($_GET['csrf_token']) || !hash_equals($_SESSION['csrf_token'] ?? '', $_GET['csrf_token'])) {
                header("Location: index.php?action=owner_staff&error=csrf_invalid");
                exit;
            }
            $database = new Database();
            $db = $database->getConnection();

            $userModel = new User($db);
            $staff_id = (int)$_GET['id'];
            $owner_id = (int)$_SESSION['user_id'];

            // Chống xóa trái quyền: Chỉ gỡ nhân viên thuộc quyền quản lý của Owner này
            if ($userModel->removeStaffAssignment($staff_id, $owner_id)) {
                header("Location: index.php?action=owner_staff&msg=removed");
            } else {
                header("Location: index.php?action=owner_staff&error=remove_failed");
            }
            exit;
        }
    }

    /**
     * Quan Ly Vi Doanh Thu & Doi Soat Chi Tra Cho Chu San (Platform Escrow & Settlement)
     */
    public function revenue() {
        $database = new Database();
        $db = $database->getConnection();
        $owner_id = (int)$_SESSION['user_id'];

        // 1. Thong tin tai khoan ngan hang cua chu san
        $uStmt = $db->prepare("SELECT name, phone, bank_name, bank_account, bank_account_holder FROM users WHERE id = ?");
        $uStmt->execute([$owner_id]);
        $ownerUser = $uStmt->fetch(PDO::FETCH_ASSOC);

        // 2. Tinh toan tong doanh thu tu cac don dat san cua cac san thuoc chu nay
        $revQuery = "SELECT b.id, b.booking_date, b.start_time, b.end_time, b.total_price, b.payment_method, b.payment_status, b.status, b.created_at,
                            p.name as pitch_name, u.name as customer_name
                     FROM bookings b
                     JOIN pitches p ON b.pitch_id = p.id
                     LEFT JOIN users u ON b.user_id = u.id
                     WHERE p.owner_id = ? AND b.status IN ('confirmed', 'completed') AND b.payment_method = 'vietqr' AND b.payment_status = 'paid'
                     ORDER BY b.created_at DESC";
        $revStmt = $db->prepare($revQuery);
        $revStmt->execute([$owner_id]);
        $bookings = $revStmt->fetchAll(PDO::FETCH_ASSOC);

        $grossRevenue = 0.0;
        foreach ($bookings as $b) {
            $grossRevenue += (float)$b['total_price'];
        }

        $commissionRate = defined('PLATFORM_COMMISSION_RATE') ? PLATFORM_COMMISSION_RATE : 0.05; // 5%
        $platformFee = $grossRevenue * $commissionRate;
        $netRevenue = $grossRevenue - $platformFee;

        // 3. Tong tien da rut va dang cho duyet
        $pStmt = $db->prepare("SELECT * FROM payout_requests WHERE owner_id = ? ORDER BY created_at DESC");
        $pStmt->execute([$owner_id]);
        $payoutRequests = $pStmt->fetchAll(PDO::FETCH_ASSOC);

        $totalWithdrawn = 0.0;
        $totalPendingPayout = 0.0;
        foreach ($payoutRequests as $pr) {
            if ($pr['status'] === 'completed') {
                $totalWithdrawn += (float)$pr['amount'];
            } elseif ($pr['status'] === 'pending') {
                $totalPendingPayout += (float)$pr['amount'];
            }
        }

        $availableBalance = max(0, $netRevenue - $totalWithdrawn - $totalPendingPayout);

        // Kiem tra chu ky rut tien hang thang (toi da 1 yeu cau / thang)
        $currentMonthYm = date('Y-m');
        $currentCycleLabel = 'Tháng ' . date('m/Y');
        $nextCycleDate = date('01/m/Y', strtotime('first day of next month'));
        $hasMonthlyPayout = false;
        foreach ($payoutRequests as $pr) {
            if (in_array($pr['status'], ['pending', 'completed'], true) && strpos((string)($pr['created_at'] ?? ''), $currentMonthYm) === 0) {
                $hasMonthlyPayout = true;
                break;
            }
        }

        $page_title = "Ví Doanh Thu & Đối Soát Chi Trả";
        $content = "owner/revenue.php";
        require_once "views/layout.php";
    }

    /**
     * Chu San Gui Yeu Cau Rut Tien Ve Tai Khoan Ngan Hang Ca Nhan
     */
    public function requestPayout() {
        $database = new Database();
        $db = $database->getConnection();
        $owner_id = (int)$_SESSION['user_id'];

        $amount = (float)($_POST['amount'] ?? 0);
        $bank_name = trim($_POST['bank_name'] ?? '');
        $bank_account = trim($_POST['bank_account'] ?? '');
        $account_holder = trim($_POST['account_holder'] ?? '');

        $isAjax = !empty($_SERVER['HTTP_X_REQUESTED_WITH']) || isset($_POST['is_ajax']);

        if ($amount <= 0 || empty($bank_name) || empty($bank_account) || empty($account_holder)) {
            $msg = 'Vui lòng điền đầy đủ số tiền và thông tin tài khoản ngân hàng nhận tiền.';
            if ($isAjax) {
                header('Content-Type: application/json; charset=UTF-8');
                echo json_encode(['success' => false, 'message' => $msg], JSON_UNESCAPED_UNICODE);
                exit;
            }
            header("Location: index.php?action=owner_revenue&error=" . urlencode($msg));
            exit;
        }

        // Kiem tra chu ky rut tien: moi chu ky 1 thang chi duoc gui toi da 1 yeu cau rut tien
        $cycleStmt = $db->prepare("SELECT COUNT(*) FROM payout_requests WHERE owner_id = ? AND status IN ('pending', 'completed') AND DATE_FORMAT(created_at, '%Y-%m') = DATE_FORMAT(NOW(), '%Y-%m')");
        $cycleStmt->execute([$owner_id]);
        if ((int)$cycleStmt->fetchColumn() > 0) {
            $nextCycle = date('01/m/Y', strtotime('first day of next month'));
            $msg = 'Mỗi chu kỳ đối soát (Tháng ' . date('m/Y') . ') chủ sân chỉ được gửi tối đa 1 yêu cầu rút tiền. Chu kỳ tiếp theo mở vào ngày ' . $nextCycle . '.';
            if ($isAjax) {
                header('Content-Type: application/json; charset=UTF-8');
                echo json_encode(['success' => false, 'message' => $msg], JSON_UNESCAPED_UNICODE);
                exit;
            }
            header("Location: index.php?action=owner_revenue&error=" . urlencode($msg));
            exit;
        }

        // Tinh toan so du kha dung hien tai de chong rut qua muc
        $revQuery = "SELECT SUM(b.total_price) as gross 
                     FROM bookings b 
                     JOIN pitches p ON b.pitch_id = p.id 
                     WHERE p.owner_id = ? AND b.status IN ('confirmed', 'completed') AND b.payment_method = 'vietqr' AND b.payment_status = 'paid'";
        $revStmt = $db->prepare($revQuery);
        $revStmt->execute([$owner_id]);
        $gross = (float)($revStmt->fetchColumn() ?: 0);

        $commissionRate = defined('PLATFORM_COMMISSION_RATE') ? PLATFORM_COMMISSION_RATE : 0.05;
        $netRevenue = $gross * (1 - $commissionRate);

        $pQuery = "SELECT SUM(CASE WHEN status = 'completed' THEN amount ELSE 0 END) as withdrawn,
                          SUM(CASE WHEN status = 'pending' THEN amount ELSE 0 END) as pending
                   FROM payout_requests WHERE owner_id = ?";
        $pStmt = $db->prepare($pQuery);
        $pStmt->execute([$owner_id]);
        $pRow = $pStmt->fetch(PDO::FETCH_ASSOC);
        $withdrawn = (float)($pRow['withdrawn'] ?: 0);
        $pending = (float)($pRow['pending'] ?: 0);

        $available = max(0, $netRevenue - $withdrawn - $pending);

        if ($amount > $available) {
            $msg = 'Số tiền yêu cầu (' . number_format($amount, 0, ',', '.') . 'đ) vượt quá số dư khả dụng (' . number_format($available, 0, ',', '.') . 'đ).';
            if ($isAjax) {
                header('Content-Type: application/json; charset=UTF-8');
                echo json_encode(['success' => false, 'message' => $msg], JSON_UNESCAPED_UNICODE);
                exit;
            }
            header("Location: index.php?action=owner_revenue&error=" . urlencode($msg));
            exit;
        }

        // Luu thong tin ngan hang mac dinh cho chu san
        $uUp = $db->prepare("UPDATE users SET bank_name = ?, bank_account = ?, bank_account_holder = ? WHERE id = ?");
        $uUp->execute([$bank_name, $bank_account, $account_holder, $owner_id]);

        // Tao ban ghi yeu cau rut tien
        $ins = $db->prepare("INSERT INTO payout_requests (owner_id, amount, fee, net_amount, bank_name, bank_account, account_holder, status) VALUES (?, ?, 0, ?, ?, ?, ?, 'pending')");
        $ins->execute([$owner_id, $amount, $amount, $bank_name, $bank_account, $account_holder]);
        $requestId = $db->lastInsertId();

        // Gui thong bao chuong cho Admin
        try {
            $noti = $db->prepare("INSERT INTO notifications (user_id, title, message, type, related_id) 
                                  SELECT id, 'YÊU CẦU RÚT TIỀN MỚI', ?, 'payout', ? FROM users WHERE role = 'admin'");
            $notiMsg = "Chủ sân #{$owner_id} vừa gửi yêu cầu rút " . number_format($amount, 0, ',', '.') . "đ về ngân hàng {$bank_name}.";
            $noti->execute([$notiMsg, $requestId]);
        } catch (\Exception $e) {}

        $msg = 'Gửi yêu cầu rút tiền thành công! Sàn SmashHub sẽ kiểm tra và đối soát chuyển khoản cho bạn trong vòng 24h.';
        if ($isAjax) {
            header('Content-Type: application/json; charset=UTF-8');
            echo json_encode(['success' => true, 'message' => $msg, 'request_id' => $requestId], JSON_UNESCAPED_UNICODE);
            exit;
        }
        header("Location: index.php?action=owner_revenue&msg=" . urlencode($msg));
        exit;
    }
}
?>