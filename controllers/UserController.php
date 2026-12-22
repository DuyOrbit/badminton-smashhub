<?php
class UserController {
    public function profile() {
        $database = new Database();
        $db = $database->getConnection();

        $user = new User($db);
        $userData = $user->readOne($_SESSION['user_id']);
        if (!$userData) {
            unset($_SESSION['user_id'], $_SESSION['user_role'], $_SESSION['user_name']);
            header("Location: index.php?action=login");
            exit;
        }
        
        $ranking = new Ranking($db);
        $currentSeason = Ranking::getCurrentSeason();
        $currentPoints = $ranking->getSeasonPoints($_SESSION['user_id'], $currentSeason);
        $currentRankName = $ranking->getRankName($currentPoints);
        $activeDiscount = $ranking->getActiveDiscount($_SESSION['user_id']);

        // Lich su hoan tien & lich su thanh toan dat san cua khach hang
        $refundHistory = [];
        try {
            $rStmt = $db->prepare("SELECT * FROM refund_requests WHERE user_id = ? ORDER BY id DESC LIMIT 20");
            $rStmt->execute([$_SESSION['user_id']]);
            $refundHistory = $rStmt->fetchAll(PDO::FETCH_ASSOC);
        } catch (\Exception $e) {}

        $paymentHistory = [];
        try {
            $bStmt = $db->prepare("SELECT b.id, b.booking_date, b.start_time, b.end_time, b.total_price, b.payment_method, b.payment_status, b.status, b.created_at, p.name AS pitch_name
                                   FROM bookings b
                                   LEFT JOIN pitches p ON b.pitch_id = p.id
                                   WHERE b.user_id = ?
                                   ORDER BY b.id DESC LIMIT 15");
            $bStmt->execute([$_SESSION['user_id']]);
            $paymentHistory = $bStmt->fetchAll(PDO::FETCH_ASSOC);
        } catch (\Exception $e) {}

        $page_title = "Hồ Sơ Cá Nhân";
        $content = 'user/profile.php';
        require_once 'views/layout.php';
    }

    public function updateProfile() {
        if ($_SERVER['REQUEST_METHOD'] == 'POST') {
            $database = new Database();
            $db = $database->getConnection();

            $user = new User($db);
            $id = $_SESSION['user_id'];
            
            $data = [
                'name' => $_POST['name'] ?? '',
                'phone' => $_POST['phone'] ?? '',
                'skill_level' => isset($_POST['skill_level']) ? (int)$_POST['skill_level'] : 3,
                'preferred_format' => $_POST['preferred_format'] ?? 'Đánh Đôi',
                'district' => $_POST['district'] ?? 'Bình Thạnh',
                'bank_name' => $_POST['bank_name'] ?? '',
                'bank_account' => $_POST['bank_account'] ?? '',
                'bank_account_holder' => $_POST['bank_account_holder'] ?? ''
            ];

            if (!empty($_POST['new_password'])) {
                $data['password'] = password_hash($_POST['new_password'], PASSWORD_BCRYPT);
            }

            // Handle avatar upload safely
            if (isset($_FILES['avatar_file']) && $_FILES['avatar_file']['error'] == 0) {
                $max_size = 5 * 1024 * 1024; // 5MB limit
                $allowed_extensions = ['jpg', 'jpeg', 'png', 'webp', 'gif'];
                $allowed_mimes = ['image/jpeg', 'image/png', 'image/webp', 'image/gif'];

                $file_size = $_FILES['avatar_file']['size'];
                $ext = strtolower(pathinfo($_FILES['avatar_file']['name'], PATHINFO_EXTENSION));

                $finfo = finfo_open(FILEINFO_MIME_TYPE);
                $mime = finfo_file($finfo, $_FILES['avatar_file']['tmp_name']);
                finfo_close($finfo);

                if ($file_size <= $max_size && in_array($ext, $allowed_extensions) && in_array($mime, $allowed_mimes)) {
                    $upload_dir = 'assets/uploads/avatars/';
                    if (!file_exists($upload_dir)) {
                        mkdir($upload_dir, 0755, true);
                    }
                    
                    $file_name = bin2hex(random_bytes(16)) . '.' . $ext;
                    $target_file = $upload_dir . $file_name;
                    
                    if (move_uploaded_file($_FILES['avatar_file']['tmp_name'], $target_file)) {
                        $data['avatar_url'] = $target_file;
                        $_SESSION['user_avatar'] = $target_file;
                    }
                }
            }

            if ($user->updateProfile($id, $data)) {
                // Update session name if changed
                $_SESSION['user_name'] = $data['name'];
                header("Location: index.php?action=user_profile&msg=updated");
            } else {
                header("Location: index.php?action=user_profile&error=failed");
            }
            exit;
        }
    }
}
?>
