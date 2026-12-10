<?php
// Timezone configuration (Vietnam Standard Time GMT+7)
date_default_timezone_set('Asia/Ho_Chi_Minh');

// Simple MVC Router for Demo
session_start();
if (!headers_sent()) {
    header('Content-Type: text/html; charset=UTF-8');
}
require_once 'config/database.php';

// Autoload controllers and models
spl_autoload_register(function ($class_name) {
    if (file_exists('controllers/' . $class_name . '.php')) {
        require_once 'controllers/' . $class_name . '.php';
    } else if (file_exists('models/' . $class_name . '.php')) {
        require_once 'models/' . $class_name . '.php';
    }
});

// Sinh mã CSRF Token chống giả mạo
if (empty($_SESSION['csrf_token'])) {
    $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
}

// Hàm kiểm tra CSRF Token cho các thao tác quan trọng
function verifyCsrfToken() {
    $isAjax = !empty($_SERVER['HTTP_X_REQUESTED_WITH']) 
           || isset($_REQUEST['is_ajax']) 
           || (isset($_SERVER['HTTP_ACCEPT']) && strpos($_SERVER['HTTP_ACCEPT'], 'application/json') !== false);

    if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
        http_response_code(405);
        if ($isAjax) {
            header('Content-Type: application/json; charset=UTF-8');
            echo json_encode(['success' => false, 'message' => 'Lỗi: Phương thức yêu cầu phải là POST.'], JSON_UNESCAPED_UNICODE);
            exit;
        }
        die('Lỗi Bảo Mật: Phương thức yêu cầu phải là POST.');
    }

    $token = $_POST['csrf_token'] ?? $_SERVER['HTTP_X_CSRF_TOKEN'] ?? '';
    if (empty($token) || empty($_SESSION['csrf_token']) || !hash_equals($_SESSION['csrf_token'], $token)) {
        http_response_code(403);
        if ($isAjax) {
            header('Content-Type: application/json; charset=UTF-8');
            echo json_encode(['success' => false, 'message' => 'Lỗi Bảo Mật: CSRF Token không hợp lệ. Hành động bị từ chối.'], JSON_UNESCAPED_UNICODE);
            exit;
        }
        die('Lỗi Bảo Mật: CSRF Token không hợp lệ. Hành động bị từ chối.');
    }
}

// Validate session user integrity
if (isset($_SESSION['user_id'])) {
    try {
        $database_init = new Database();
        $db_init = $database_init->getConnection();
        if ($db_init) {
            $stmt_chk = $db_init->prepare("SELECT id, username, role, name, owner_id, assigned_pitch_id FROM users WHERE id = ? LIMIT 1");
            $stmt_chk->execute([(int)$_SESSION['user_id']]);
            $u_info = $stmt_chk->fetch(PDO::FETCH_ASSOC);
            if (!$u_info) {
                // Stale or deleted session ID -> cleanly purge
                unset($_SESSION['user_id'], $_SESSION['user_role'], $_SESSION['user_name'], $_SESSION['owner_id'], $_SESSION['assigned_pitch_id']);
            } else {
                $_SESSION['user_name'] = $u_info['name'];
                $_SESSION['user_role'] = $u_info['role'];
                $_SESSION['owner_id'] = $u_info['owner_id'] ?? null;
                $_SESSION['assigned_pitch_id'] = $u_info['assigned_pitch_id'] ?? null;
            }
        }
    } catch (Exception $e) {}
}

// Simple Authorization Middleware
function requireRole($roles) {
    if (!isset($_SESSION['user_id'])) {
        header("Location: index.php?action=login");
        exit;
    }
    if (!is_array($roles)) {
        $roles = [$roles];
    }
    if (!in_array($_SESSION['user_role'] ?? '', $roles)) {
        header("Location: index.php?action=home&error=no_permission");
        exit;
    }
}

function requireAuth() {
    if (!isset($_SESSION['user_id'])) {
        $_SESSION['redirect_after_login'] = $_SERVER['REQUEST_URI'];
        header("Location: index.php?action=login");
        exit;
    }
}

$action = isset($_GET['action']) ? $_GET['action'] : 'home';

// Basic routing
switch ($action) {
    case 'home':
        $controller = new HomeController();
        $controller->index();
        break;

    // Radius Map Search Routes
    case 'map_search':
        $controller = new HomeController();
        $controller->mapSearch();
        break;
    case 'api_pitches_map':
        $controller = new HomeController();
        $controller->apiPitchesMap();
        break;

    // Community Clubs Routes
    case 'clubs':
        $controller = new ClubController();
        $controller->index();
        break;
    case 'club_create':
        requireAuth();
        $controller = new ClubController();
        $controller->create();
        break;
    case 'club_store':
        requireAuth();
        $controller = new ClubController();
        $controller->store();
        break;
    case 'club_detail':
        $controller = new ClubController();
        $controller->detail();
        break;
    case 'club_join':
        requireAuth();
        verifyCsrfToken();
        $controller = new ClubController();
        $controller->join();
        break;
    case 'club_leave':
        requireAuth();
        verifyCsrfToken();
        $controller = new ClubController();
        $controller->leave();
        break;
    case 'club_post':
        requireAuth();
        $controller = new ClubController();
        $controller->storePost();
        break;
    case 'club_toggle_recruitment':
        requireAuth();
        $controller = new ClubController();
        $controller->toggleRecruitment();
        break;
        
    // User Profile Routes
    case 'user_profile':
        requireAuth();
        $controller = new UserController();
        $controller->profile();
        break;
    case 'update_profile':
        requireAuth();
        $controller = new UserController();
        $controller->updateProfile();
        break;

    // Matchmaking Routes
    case 'matchmaking':
        $controller = new MatchmakingController();
        $controller->index();
        break;
    case 'my_matches':
        requireAuth();
        $controller = new MatchmakingController();
        $controller->myMatches();
        break;
    case 'create_match':
        requireAuth();
        $controller = new MatchmakingController();
        $controller->store();
        break;
    case 'close_match':
        requireAuth();
        verifyCsrfToken();
        $controller = new MatchmakingController();
        $controller->closeMatch();
        break;
    case 'accept_match':
        requireAuth();
        verifyCsrfToken();
        $controller = new MatchmakingController();
        $controller->acceptMatch();
        break;
    case 'cancel_match':
        requireAuth();
        verifyCsrfToken();
        $controller = new MatchmakingController();
        $controller->cancelMatch();
        break;

    // Smart Matchmaking Queue Routes (Lập Lệnh Tìm Trận)
    case 'smart_match':
        requireAuth();
        $controller = new MatchmakingController();
        $controller->smartMatch();
        break;
    case 'store_ticket':
        requireAuth();
        $controller = new MatchmakingController();
        $controller->storeTicket();
        break;
    case 'confirm_ticket':
        requireAuth();
        $controller = new MatchmakingController();
        $controller->confirmTicket();
        break;
    case 'confirm_split_payment':
    case 'api_confirm_split_payment':
        requireAuth();
        $controller = new MatchmakingController();
        $controller->confirmSplitPayment();
        break;
    case 'cancel_ticket':
        requireAuth();
        verifyCsrfToken();
        $controller = new MatchmakingController();
        $controller->cancelTicket();
        break;
    case 'api_check_ticket':
        requireAuth();
        $controller = new MatchmakingController();
        $controller->apiCheckTicket();
        break;
    case 'api_nearby_radar':
        requireAuth();
        $controller = new MatchmakingController();
        $controller->apiCheckNearbyRadar();
        break;
    case 'api_send_nearby_invite':
        requireAuth();
        verifyCsrfToken();
        $controller = new MatchmakingController();
        $controller->apiSendNearbyInvite();
        break;
    case 'api_respond_nearby_invite':
        requireAuth();
        verifyCsrfToken();
        $controller = new MatchmakingController();
        $controller->apiRespondNearbyInvite();
        break;
    case 'report_noshow':
        requireAuth();
        $controller = new MatchmakingController();
        $controller->reportNoShow();
        break;
    case 'report_absent':
        requireAuth();
        $controller = new MatchmakingController();
        $controller->reportAbsent();
        break;
    case 'switch_pitch':
        requireAuth();
        $controller = new MatchmakingController();
        $controller->switchPitch();
        break;
    case 'accept_switch_pitch':
        requireAuth();
        $controller = new MatchmakingController();
        $controller->acceptSwitchPitch();
        break;
    case 'reject_switch_pitch':
        requireAuth();
        $controller = new MatchmakingController();
        $controller->rejectSwitchPitch();
        break;

    // Chat Routes
    case 'chat':
        $controller = new MessageController();
        $controller->index();
        break;
    case 'api_send_message':
        $controller = new MessageController();
        $controller->apiSend();
        break;
    case 'api_get_notifications':
        require_once 'controllers/NotificationController.php';
        $controller = new NotificationController();
        $controller->apiGet();
        break;
    case 'api_read_notification':
        require_once 'controllers/NotificationController.php';
        $controller = new NotificationController();
        $controller->apiRead();
        break;
        case 'api_get_unread_chat_count':
        require_once 'controllers/MessageController.php';
        $controller = new MessageController();
        $controller->apiGetUnreadCount();
        break;
    case 'api_get_messages':
        $controller = new MessageController();
        $controller->apiGet();
        break;
    
    // Auth Routes
    case 'forgot_password':
        $controller = new AuthController();
        $controller->forgotPassword();
        break;
    case 'reset_password':
        $controller = new AuthController();
        $controller->resetPassword();
        break;
    case 'login':
        $controller = new AuthController();
        $controller->login();
        break;
    case 'register':
        $controller = new AuthController();
        $controller->register();
        break;
    case 'logout':
        $controller = new AuthController();
        $controller->logout();
        break;

    // Booking Routes
    case 'api_ai_chat':
        $controller = new BookingController();
        $controller->apiAiChat();
        break;
    case 'api_ai_smart_search':
        $controller = new BookingController();
        $controller->apiAiSmartSearch();
        break;
    case 'api_check_availability':
        $controller = new BookingController();
        $controller->apiCheckAvailability();
        break;
    case 'api_simulate_payment':
        $controller = new BookingController();
        $controller->simulatePayment();
        break;
    case 'api_check_booking_status':
        $controller = new BookingController();
        $controller->apiCheckBookingPaymentStatus();
        break;
    case 'api_payment_webhook':
        $controller = new BookingController();
        $controller->apiPaymentWebhook();
        break;
    case 'book':
        requireAuth();
        $controller = new BookingController();
        $controller->book();
        break;
    case 'store_booking':
        requireAuth();
        $controller = new BookingController();
        $controller->store();
        break;
    case 'my_bookings':
        requireAuth();
        $controller = new BookingController();
        $controller->myBookings();
        break;
    case 'store_review':
        requireAuth();
        $controller = new BookingController();
        $controller->storeReview();
        break;
    case 'update_review':
        requireAuth();
        $controller = new BookingController();
        $controller->updateReview();
        break;
    case 'delete_review':
        requireAuth();
        $controller = new BookingController();
        $controller->deleteReview();
        break;
    
    // Admin Routes
    case 'admin_pitches':
        requireRole(['admin']);
        $controller = new AdminController();
        $controller->pitches();
        break;
    case 'admin_toggle_pitch':
    case 'admin_toggle_pitch_status':
        requireRole(['admin']);
        $controller = new AdminController();
        $controller->togglePitchStatus();
        break;
    case 'admin_export_bookings':
        requireRole(['admin']);
        $controller = new AdminController();
        $controller->exportBookings();
        break;
    case 'admin_dashboard':
        requireRole('admin');
        $controller = new AdminController();
        $controller->dashboard();
        break;
    case 'admin_users':
        requireRole('admin');
        $controller = new AdminController();
        $controller->users();
        break;
    case 'admin_create_user':
        requireRole('admin');
        $controller = new AdminController();
        $controller->createUser();
        break;
    case 'admin_store_user':
        requireRole('admin');
        verifyCsrfToken();
        $controller = new AdminController();
        $controller->storeUser();
        break;
    case 'admin_update_role':
        requireRole('admin');
        verifyCsrfToken();
        $controller = new AdminController();
        $controller->updateRole();
        break;
    case 'admin_assign_staff':
        requireRole('admin');
        verifyCsrfToken();
        $controller = new AdminController();
        $controller->assignStaff();
        break;
    case 'admin_delete_user':
        requireRole('admin');
        $controller = new AdminController();
        $controller->deleteUser();
        break;
    case 'admin_payouts':
        requireRole('admin');
        $controller = new AdminController();
        $controller->payouts();
        break;
    case 'admin_process_payout':
        requireRole('admin');
        verifyCsrfToken();
        $controller = new AdminController();
        $controller->processPayout();
        break;
    case 'admin_process_refund':
        requireRole('admin');
        verifyCsrfToken();
        $controller = new AdminController();
        $controller->processRefund();
        break;

    // Owner Routes
    case 'owner_export_bookings':
        requireRole(['owner']);
        $controller = new OwnerController();
        $controller->exportBookings();
        break;
    case 'owner_dashboard':
        requireRole('owner');
        $controller = new OwnerController();
        $controller->dashboard();
        break;
    case 'owner_revenue':
        requireRole('owner');
        $controller = new OwnerController();
        $controller->revenue();
        break;
    case 'owner_request_payout':
        requireRole('owner');
        verifyCsrfToken();
        $controller = new OwnerController();
        $controller->requestPayout();
        break;
    case 'owner_schedule':
        requireRole('owner');
        $controller = new OwnerController();
        $controller->schedule();
        break;
    case 'owner_staff':
        requireRole('owner');
        $controller = new OwnerController();
        $controller->staff();
        break;
    case 'owner_create_staff':
        requireRole('owner');
        $controller = new OwnerController();
        $controller->createStaff();
        break;
    case 'owner_assign_staff':
        requireRole('owner');
        $controller = new OwnerController();
        $controller->assignStaff();
        break;
    case 'owner_remove_staff':
        requireRole('owner');
        $controller = new OwnerController();
        $controller->removeStaff();
        break;
    case 'create_walkin_booking':
        requireRole(['owner', 'staff']);
        $controller = new OwnerController();
        $controller->createWalkinBooking();
        break;
    case 'owner_pitches':
        requireRole('owner');
        $controller = new OwnerController();
        $controller->pitches();
        break;
    case 'owner_add_pitch':
        requireRole('owner');
        $controller = new OwnerController();
        $controller->addPitch();
        break;
    case 'owner_store_pitch':
        requireRole('owner');
        $controller = new OwnerController();
        $controller->storePitch();
        break;
    case 'owner_edit_pitch':
        requireRole('owner');
        $controller = new OwnerController();
        $controller->editPitch();
        break;
    case 'owner_update_pitch':
        requireRole('owner');
        $controller = new OwnerController();
        $controller->updatePitch();
        break;
    case 'owner_delete_pitch':
        requireRole('owner');
        $controller = new OwnerController();
        $controller->deletePitch();
        break;
    case 'owner_update_booking':
        requireRole('owner');
        verifyCsrfToken();
        $controller = new OwnerController();
        $controller->updateBookingStatus();
        break;
    case 'owner_reviews':
        requireRole('owner');
        $controller = new OwnerController();
        $controller->reviews();
        break;
    case 'approve_match_booking':
    case 'owner_approve_match_booking':
        requireRole('owner');
        verifyCsrfToken();
        $controller = new OwnerController();
        $controller->approveMatchBooking();
        break;
    case 'owner_report_result':
        requireRole('owner');
        $controller = new OwnerController();
        $controller->reportResult();
        break;
    case 'owner_approve_host_payment':
        requireRole('owner');
        verifyCsrfToken();
        $controller = new OwnerController();
        $controller->approveHostPayment();
        break;
    case 'owner_approve_guest_payment':
        requireRole('owner');
        verifyCsrfToken();
        $controller = new OwnerController();
        $controller->approveGuestPayment();
        break;
    case 'owner_cancel_match':
        requireRole('owner');
        verifyCsrfToken();
        $controller = new OwnerController();
        $controller->cancelMatch();
        break;
    case 'owner_matches':
        requireRole('owner');
        $controller = new OwnerController();
        $controller->matches();
        break;
    case 'owner_confirm_noshow':
        requireRole(['owner', 'staff', 'admin']);
        verifyCsrfToken();
        $controller = new OwnerController();
        $controller->confirmNoShow();
        break;

    // Staff Routes
    case 'staff_dashboard':
        requireRole(['staff', 'owner', 'admin']);
        $controller = new StaffController();
        $controller->dashboard();
        break;
    case 'staff_checkin':
        requireRole(['staff', 'owner', 'admin']);
        $controller = new StaffController();
        $controller->checkin();
        break;

    // Owner Services Management
    case 'owner_services':
        requireRole(['owner', 'admin']);
        $controller = new OwnerController();
        $controller->services();
        break;
    case 'owner_store_service':
        requireRole(['owner', 'admin']);
        $controller = new OwnerController();
        $controller->storeService();
        break;
    case 'owner_delete_service':
        requireRole(['owner', 'admin']);
        $controller = new OwnerController();
        $controller->deleteService();
        break;

    case 'success':
        require 'views/success.php';
        break;
    default:
        http_response_code(404);
        echo "404 Not Found";
        break;
}
?>




