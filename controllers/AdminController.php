<?php
class AdminController {
    public function pitches() {
        $database = new Database();
        $db = $database->getConnection();
        
        $pitch = new Pitch($db);
        $stmt = $pitch->readAll();
        $pitches = $stmt->fetchAll(PDO::FETCH_ASSOC);

        $page_title = "Quản Lý Cụm Sân";
        $content = "admin/pitches.php";
        require_once "views/layout.php";
    }

    public function togglePitchStatus() {
        if(isset($_GET["id"]) && isset($_GET["status"])) {
            if (!isset($_GET['csrf_token']) || !hash_equals($_SESSION['csrf_token'] ?? '', $_GET['csrf_token'])) {
                header("Location: index.php?action=admin_pitches&error=csrf_invalid");
                exit;
            }
            $database = new Database();
            $db = $database->getConnection();
            $status = $_GET["status"] == "locked" ? "locked" : "active";
            $stmt = $db->prepare("UPDATE pitches SET status = ? WHERE id = ?");
            $stmt->execute([$status, $_GET["id"]]);
            header("Location: index.php?action=admin_pitches&msg=updated");
            exit;
        }
    }

    public function exportBookings() {
        if (!isset($_SESSION["user_id"])) exit;
        
        $database = new Database();
        $db = $database->getConnection();
        
        $query = "SELECT b.id, u.name as user_name, p.name as pitch_name, b.booking_date, b.start_time, b.end_time, b.total_price, b.status 
                  FROM bookings b 
                  LEFT JOIN users u ON b.user_id = u.id 
                  LEFT JOIN pitches p ON b.pitch_id = p.id 
                  ORDER BY b.created_at DESC";
        $stmt = $db->prepare($query);
        $stmt->execute();
        
        header("Content-Type: text/csv; charset=utf-8");
        header("Content-Disposition: attachment; filename=admin_bookings_export.csv");
        $output = fopen("php://output", "w");
        fputs($output, "\xEF\xBB\xBF");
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

        // Get stats
        $stmt_users = $db->query("SELECT COUNT(*) FROM users");
        $total_users = $stmt_users->fetchColumn();

        $stmt_pitches = $db->query("SELECT COUNT(*) FROM pitches");
        $total_pitches = $stmt_pitches->fetchColumn();

        $stmt_bookings = $db->query("SELECT COUNT(*) FROM bookings");
        $total_bookings = $stmt_bookings->fetchColumn();

        // Get latest bookings
        $booking = new Booking($db);
        $stmt_latest = $booking->readAll();
        $bookings = $stmt_latest->fetchAll(PDO::FETCH_ASSOC);

        $page_title = "Quản Trị Hệ Thống";
        $content = 'admin/dashboard.php';
        require_once 'views/layout.php';
    }

    public function users() {
        $database = new Database();
        $db = $database->getConnection();
        
        $userModel = new User($db);
        $stmt = $userModel->readAll();
        $users = $stmt->fetchAll(PDO::FETCH_ASSOC);

        // Danh sách Chủ sân (owner) để phân công nhân viên
        $stmt_owners = $db->query("SELECT id, name, username FROM users WHERE role = 'owner' ORDER BY name ASC");
        $owners = $stmt_owners->fetchAll(PDO::FETCH_ASSOC);

        // Danh sách Cụm sân (pitches) kèm tên chủ sân
        $stmt_pitches = $db->query("SELECT p.id, p.name, p.owner_id, u.name as owner_name FROM pitches p LEFT JOIN users u ON p.owner_id = u.id ORDER BY p.name ASC");
        $pitches = $stmt_pitches->fetchAll(PDO::FETCH_ASSOC);

        $page_title = "Quản Lý Người Dùng & Phân Quyền";
        $content = 'admin/users.php';
        require_once 'views/layout.php';
    }

    public function createUser() {
        $database = new Database();
        $db = $database->getConnection();

        // Danh sách Chủ sân (owner)
        $stmt_owners = $db->query("SELECT id, name, username FROM users WHERE role = 'owner' ORDER BY name ASC");
        $owners = $stmt_owners->fetchAll(PDO::FETCH_ASSOC);

        // Danh sách Cụm sân (pitches) kèm thông tin chủ
        $stmt_pitches = $db->query("SELECT p.id, p.name, p.owner_id, u.name as owner_name FROM pitches p LEFT JOIN users u ON p.owner_id = u.id ORDER BY p.name ASC");
        $pitches = $stmt_pitches->fetchAll(PDO::FETCH_ASSOC);

        $page_title = "Tạo Tài Khoản Mới";
        $content = 'admin/create_user.php';
        require_once 'views/layout.php';
    }

    public function storeUser() {
        if ($_SERVER['REQUEST_METHOD'] == 'POST') {
            $database = new Database();
            $db = $database->getConnection();
            $user = new User($db);

            $user->username = trim($_POST['username'] ?? '');
            $user->password = $_POST['password'] ?? '123456';
            $user->name = trim($_POST['name'] ?? '');
            $user->phone = trim($_POST['phone'] ?? '');
            $user->role = $_POST['role'] ?? 'user';

            // Xử lý phân công cho Nhân Viên Thu Ngân
            if ($user->role === 'staff') {
                $user->owner_id = !empty($_POST['owner_id']) ? (int)$_POST['owner_id'] : null;
                $user->assigned_pitch_id = !empty($_POST['assigned_pitch_id']) ? (int)$_POST['assigned_pitch_id'] : null;

                // Tự động tìm chủ sân nếu Admin chỉ chọn Cụm sân
                if (!empty($user->assigned_pitch_id) && empty($user->owner_id)) {
                    $stmt_p = $db->prepare("SELECT owner_id FROM pitches WHERE id = ?");
                    $stmt_p->execute([$user->assigned_pitch_id]);
                    $p_row = $stmt_p->fetch(PDO::FETCH_ASSOC);
                    if ($p_row && !empty($p_row['owner_id'])) {
                        $user->owner_id = (int)$p_row['owner_id'];
                    }
                }
            } else {
                $user->owner_id = null;
                $user->assigned_pitch_id = null;
            }

            if ($user->usernameExists()) {
                header("Location: index.php?action=admin_create_user&error=exists");
                exit;
            }

            if ($user->create()) {
                header("Location: index.php?action=admin_users&msg=created");
            } else {
                header("Location: index.php?action=admin_create_user&error=failed");
            }
            exit;
        }
    }

    public function assignStaff() {
        if ($_SERVER['REQUEST_METHOD'] == 'POST' && isset($_POST['user_id'])) {
            $database = new Database();
            $db = $database->getConnection();

            $user_id = (int)$_POST['user_id'];
            $owner_id = !empty($_POST['owner_id']) ? (int)$_POST['owner_id'] : null;
            $pitch_id = !empty($_POST['assigned_pitch_id']) ? (int)$_POST['assigned_pitch_id'] : null;

            // Tự động suy luận chủ sân nếu chọn cụm sân
            if (!empty($pitch_id) && empty($owner_id)) {
                $stmt_p = $db->prepare("SELECT owner_id FROM pitches WHERE id = ?");
                $stmt_p->execute([$pitch_id]);
                $p_row = $stmt_p->fetch(PDO::FETCH_ASSOC);
                if ($p_row && !empty($p_row['owner_id'])) {
                    $owner_id = (int)$p_row['owner_id'];
                }
            }

            $userModel = new User($db);
            if ($userModel->assignStaffToPitch($user_id, $owner_id, $pitch_id)) {
                header("Location: index.php?action=admin_users&msg=assigned");
            } else {
                header("Location: index.php?action=admin_users&error=assign_failed");
            }
            exit;
        }
        header("Location: index.php?action=admin_users");
        exit;
    }

    public function updateRole() {
        if ($_SERVER['REQUEST_METHOD'] == 'POST' && isset($_POST['user_id'], $_POST['role'])) {
            $database = new Database();
            $db = $database->getConnection();
            $userModel = new User($db);

            $targetId = (int)$_POST['user_id'];
            $newRole = $_POST['role'];

            // Do not allow the current admin to demote their own account
            if ($targetId == $_SESSION['user_id'] && $newRole != 'admin') {
                header("Location: index.php?action=admin_users&error=cannot_demote_self");
                exit;
            }

            if ($userModel->updateRole($targetId, $newRole)) {
                header("Location: index.php?action=admin_users&msg=role_updated");
            } else {
                header("Location: index.php?action=admin_users&error=failed");
            }
            exit;
        }
        header("Location: index.php?action=admin_users");
        exit;
    }

    public function deleteUser() {
        if (isset($_GET['id'])) {
            $targetId = (int)$_GET['id'];

            // Do not allow admin to delete their own account
            if ($targetId == $_SESSION['user_id']) {
                header("Location: index.php?action=admin_users&error=cannot_delete_self");
                exit;
            }

            if (!isset($_GET['csrf_token']) || !hash_equals($_SESSION['csrf_token'] ?? '', $_GET['csrf_token'])) {
                header("Location: index.php?action=admin_users&error=csrf_invalid");
                exit;
            }

            $database = new Database();
            $db = $database->getConnection();
            $userModel = new User($db);

            if ($userModel->delete($targetId)) {
                header("Location: index.php?action=admin_users&msg=deleted");
            } else {
                header("Location: index.php?action=admin_users&error=failed");
            }
            exit;
        }
        header("Location: index.php?action=admin_users");
        exit;
    }

    /**
     * Quan Ly Yeu Cau Chi Tra Doanh Thu Cho Chu San (Platform Payouts Management)
     */
    public function payouts() {
        $database = new Database();
        $db = $database->getConnection();

        $query = "SELECT pr.*, u.name as owner_name, u.phone as owner_phone, u.username as owner_username,
                         (SELECT COUNT(*) FROM pitches WHERE owner_id = pr.owner_id) as pitch_count
                  FROM payout_requests pr
                  JOIN users u ON pr.owner_id = u.id
                  ORDER BY CASE WHEN pr.status = 'pending' THEN 0 ELSE 1 END, pr.created_at DESC";
        $stmt = $db->query($query);
        $requests = $stmt->fetchAll(PDO::FETCH_ASSOC);

        // Tong tien da chi tra va dang cho duyet
        $statQuery = "SELECT 
                        SUM(CASE WHEN status = 'completed' THEN amount ELSE 0 END) as total_paid,
                        SUM(CASE WHEN status = 'pending' THEN amount ELSE 0 END) as total_pending,
                        COUNT(CASE WHEN status = 'pending' THEN 1 END) as pending_count
                      FROM payout_requests";
        $statRow = $db->query($statQuery)->fetch(PDO::FETCH_ASSOC);

        $totalPaid = (float)($statRow['total_paid'] ?? 0);
        $totalPending = (float)($statRow['total_pending'] ?? 0);
        $pendingCount = (int)($statRow['pending_count'] ?? 0);

        // Danh sach hoan tien cho khach hang (Refund Requests tu huy don VietQR / bung keo)
        $refundRequests = [];
        $refundTotalPending = 0.0;
        $refundTotalPaid = 0.0;
        $refundPendingCount = 0;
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

            $refQuery = "SELECT rr.*, u.name as customer_name, u.phone as customer_phone, u.username as customer_username,
                                COALESCE(NULLIF(rr.bank_name, ''), u.bank_name, '') as resolved_bank_name,
                                COALESCE(NULLIF(rr.bank_account, ''), u.bank_account, '') as resolved_bank_account,
                                COALESCE(NULLIF(rr.account_holder, ''), u.bank_account_holder, '') as resolved_account_holder
                         FROM refund_requests rr
                         JOIN users u ON rr.user_id = u.id
                         ORDER BY CASE WHEN rr.status = 'pending' THEN 0 ELSE 1 END, rr.created_at DESC";
            $refundRequests = $db->query($refQuery)->fetchAll(PDO::FETCH_ASSOC);

            foreach ($refundRequests as $rr) {
                if ($rr['status'] === 'pending') {
                    $refundPendingCount++;
                    $refundTotalPending += (float)$rr['amount'];
                } elseif ($rr['status'] === 'completed') {
                    $refundTotalPaid += (float)$rr['amount'];
                }
            }
        } catch (\Exception $e) {}

        $page_title = "Quản Lý Đối Soát, Chi Trả & Hoàn Tiền";
        $content = "admin/payouts.php";
        require_once "views/layout.php";
    }

    /**
     * Admin Duyet Yeu Cau Rut Tien (Hoac Tu Choi)
     */
    public function processPayout() {
        $database = new Database();
        $db = $database->getConnection();

        $requestId = (int)($_POST['id'] ?? $_GET['id'] ?? 0);
        $status = $_POST['status'] ?? $_GET['status'] ?? '';
        $note = trim($_POST['admin_note'] ?? '');

        $isAjax = !empty($_SERVER['HTTP_X_REQUESTED_WITH']) || isset($_POST['is_ajax']);

        if (!$requestId || !in_array($status, ['completed', 'rejected'])) {
            $msg = 'Tham số không hợp lệ.';
            if ($isAjax) {
                header('Content-Type: application/json; charset=UTF-8');
                echo json_encode(['success' => false, 'message' => $msg], JSON_UNESCAPED_UNICODE);
                exit;
            }
            header("Location: index.php?action=admin_payouts&error=" . urlencode($msg));
            exit;
        }

        $pStmt = $db->prepare("SELECT * FROM payout_requests WHERE id = ? LIMIT 1");
        $pStmt->execute([$requestId]);
        $pReq = $pStmt->fetch(PDO::FETCH_ASSOC);

        if (!$pReq) {
            $msg = 'Không tìm thấy yêu cầu chi trả.';
            if ($isAjax) {
                header('Content-Type: application/json; charset=UTF-8');
                echo json_encode(['success' => false, 'message' => $msg], JSON_UNESCAPED_UNICODE);
                exit;
            }
            header("Location: index.php?action=admin_payouts&error=" . urlencode($msg));
            exit;
        }

        $up = $db->prepare("UPDATE payout_requests SET status = ?, admin_note = ?, processed_at = NOW() WHERE id = ?");
        $up->execute([$status, $note ?: ($status === 'completed' ? 'Admin đã chuyển khoản thành công' : 'Yêu cầu bị từ chối'), $requestId]);

        // Gui thong bao cho chu san
        try {
            $notiTitle = ($status === 'completed') ? 'ĐÃ CHI TRẢ DOANH THU THÀNH CÔNG' : 'YÊU CẦU RÚT TIỀN BỊ TỪ CHỐI';
            $notiMsg = ($status === 'completed')
                ? "Sàn SmashHub đã chi trả thành công " . number_format($pReq['amount'], 0, ',', '.') . "đ về tài khoản ngân hàng {$pReq['bank_name']} của bạn."
                : "Yêu cầu rút " . number_format($pReq['amount'], 0, ',', '.') . "đ của bạn bị từ chối. Lý do: " . ($note ?: 'Vui lòng liên hệ Admin.');

            $db->prepare("INSERT INTO notifications (user_id, title, message, type, related_id) VALUES (?, ?, ?, 'payout_result', ?)")
               ->execute([$pReq['owner_id'], $notiTitle, $notiMsg, $requestId]);
        } catch (\Exception $e) {}

        $msg = ($status === 'completed') ? 'Đã duyệt chi trả thành công!' : 'Đã từ chối yêu cầu chi trả.';
        if ($isAjax) {
            header('Content-Type: application/json; charset=UTF-8');
            echo json_encode(['success' => true, 'message' => $msg, 'status' => $status], JSON_UNESCAPED_UNICODE);
            exit;
        }
        header("Location: index.php?action=admin_payouts&msg=" . urlencode($msg));
        exit;
    }

    /**
     * Admin Duyet Hoan Tien Cho Khach Hang (Huy Don VietQR / Bung Keo No-Show)
     */
    public function processRefund() {
        $database = new Database();
        $db = $database->getConnection();

        $refundId = (int)($_POST['id'] ?? $_GET['id'] ?? 0);
        $status = $_POST['status'] ?? $_GET['status'] ?? '';
        $note = trim($_POST['admin_note'] ?? '');

        $isAjax = !empty($_SERVER['HTTP_X_REQUESTED_WITH']) || isset($_POST['is_ajax']);

        if (!$refundId || !in_array($status, ['completed', 'rejected'])) {
            $msg = 'Tham số không hợp lệ.';
            if ($isAjax) {
                header('Content-Type: application/json; charset=UTF-8');
                echo json_encode(['success' => false, 'message' => $msg], JSON_UNESCAPED_UNICODE);
                exit;
            }
            header("Location: index.php?action=admin_payouts&error=" . urlencode($msg));
            exit;
        }

        $rStmt = $db->prepare("SELECT * FROM refund_requests WHERE id = ? LIMIT 1");
        $rStmt->execute([$refundId]);
        $rReq = $rStmt->fetch(PDO::FETCH_ASSOC);

        if (!$rReq) {
            $msg = 'Không tìm thấy phiếu hoàn tiền.';
            if ($isAjax) {
                header('Content-Type: application/json; charset=UTF-8');
                echo json_encode(['success' => false, 'message' => $msg], JSON_UNESCAPED_UNICODE);
                exit;
            }
            header("Location: index.php?action=admin_payouts&error=" . urlencode($msg));
            exit;
        }

        $finalNote = $note ?: ($status === 'completed' ? 'Admin đã chuyển khoản hoàn tiền cho khách hàng' : 'Phiếu hoàn tiền bị từ chối');
        $up = $db->prepare("UPDATE refund_requests SET status = ?, admin_note = ?, processed_at = NOW() WHERE id = ?");
        $up->execute([$status, $finalNote, $refundId]);

        try {
            $notiTitle = ($status === 'completed') ? '💸 ĐÃ HOÀN TIỀN THÀNH CÔNG' : '❌ PHIẾU HOÀN TIỀN BỊ TỪ CHỐI';
            $notiMsg = ($status === 'completed')
                ? "Sàn SmashHub đã hoàn trả " . number_format($rReq['amount'], 0, ',', '.') . "đ cho bạn (" . ($rReq['reason'] ?? 'Đơn đặt sân') . "). Ghi chú: {$finalNote}."
                : "Yêu cầu hoàn " . number_format($rReq['amount'], 0, ',', '.') . "đ bị từ chối. Lý do: {$finalNote}.";

            $db->prepare("INSERT INTO notifications (user_id, title, message, type, related_id) VALUES (?, ?, ?, 'refund_result', ?)")
               ->execute([$rReq['user_id'], $notiTitle, $notiMsg, $refundId]);
        } catch (\Exception $e) {}

        $msg = ($status === 'completed') ? 'Đã xác nhận hoàn tiền thành công cho khách hàng!' : 'Đã từ chối phiếu hoàn tiền.';
        if ($isAjax) {
            header('Content-Type: application/json; charset=UTF-8');
            echo json_encode(['success' => true, 'message' => $msg, 'status' => $status], JSON_UNESCAPED_UNICODE);
            exit;
        }
        header("Location: index.php?action=admin_payouts&msg=" . urlencode($msg));
        exit;
    }
}
?>