<?php
// Set system timezone to Vietnam (GMT+7)
if (!date_default_timezone_get() || date_default_timezone_get() === 'UTC') {
    date_default_timezone_set('Asia/Ho_Chi_Minh');
}

// Database Configuration
$getEnvVal = function($names, $default = '') {
    if (!is_array($names)) $names = [$names];
    foreach ($names as $key) {
        if (!empty($_ENV[$key])) return trim($_ENV[$key]);
        if (!empty($_SERVER[$key])) return trim($_SERVER[$key]);
        $val = getenv($key);
        if ($val !== false && $val !== '') return trim($val);
    }
    return $default;
};

$dbUrl = $getEnvVal(['DATABASE_URL', 'MYSQL_URL']);
$parsedUrl = $dbUrl ? parse_url($dbUrl) : [];

$defaultHost = $parsedUrl['host'] ?? $getEnvVal(['DB_HOST', 'MYSQL_HOST'], '127.0.0.1');
$defaultPort = $parsedUrl['port'] ?? $getEnvVal(['DB_PORT', 'MYSQL_PORT'], '3306');
$defaultUser = $parsedUrl['user'] ?? $getEnvVal(['DB_USER', 'DB_USERNAME', 'MYSQL_USER'], 'root');
$defaultPass = isset($parsedUrl['pass']) ? $parsedUrl['pass'] : $getEnvVal(['DB_PASS', 'DB_PASSWORD', 'MYSQL_PASSWORD', 'MYSQL_PWD'], '');
$defaultName = !empty($parsedUrl['path']) ? ltrim($parsedUrl['path'], '/') : $getEnvVal(['DB_NAME', 'DB_DATABASE', 'MYSQL_DATABASE'], 'badminton_booking');

define('DB_HOST', $defaultHost);
define('DB_PORT', $defaultPort);
define('DB_USER', $defaultUser);
define('DB_PASS', $defaultPass);
define('DB_NAME', $defaultName);

if (!defined('PAYMENT_SANDBOX')) {
    define('PAYMENT_SANDBOX', true);
}

require_once __DIR__ . '/payment.php';

class Database {
    private static $sharedConn = null;
    private static $sharedKey = null;
    private static $schemaMemCache = [];

    private $host = DB_HOST;
    private $port = DB_PORT;
    private $user = DB_USER;
    private $pass = DB_PASS;
    private $dbname = DB_NAME;
    private $dbh;
    private $error;

    /**
     * Kiem tra schema da duoc xac minh trong request hien tai (hoac container voi DB cloud)
     */
    public static function hasVerifiedSchema($tag) {
        if (isset(self::$schemaMemCache[$tag])) {
            return true;
        }
        $host = defined('DB_HOST') ? DB_HOST : '127.0.0.1';
        if ($host !== '127.0.0.1' && $host !== 'localhost') {
            $flagFile = sys_get_temp_dir() . '/smashhub_schema_' . md5($host . '|' . (defined('DB_NAME') ? DB_NAME : '') . '|' . $tag) . '.ok';
            if (file_exists($flagFile)) {
                self::$schemaMemCache[$tag] = true;
                return true;
            }
        }
        return false;
    }

    /**
     * Danh dau schema da ton tai de tranh lap lai SHOW COLUMNS / CREATE TABLE moi request
     */
    public static function markVerifiedSchema($tag) {
        self::$schemaMemCache[$tag] = true;
        $host = defined('DB_HOST') ? DB_HOST : '127.0.0.1';
        if ($host !== '127.0.0.1' && $host !== 'localhost') {
            $flagFile = sys_get_temp_dir() . '/smashhub_schema_' . md5($host . '|' . (defined('DB_NAME') ? DB_NAME : '') . '|' . $tag) . '.ok';
            @file_put_contents($flagFile, '1');
        }
    }

    public function __construct() {
        $connKey = $this->host . '|' . $this->port . '|' . $this->dbname . '|' . $this->user;
        if (self::$sharedConn !== null && self::$sharedKey === $connKey) {
            $this->dbh = self::$sharedConn;
            return;
        }

        // Set DSN with port & charset
        $dsn = 'mysql:host=' . $this->host . ';port=' . $this->port . ';dbname=' . $this->dbname . ';charset=utf8mb4';
        $options = array(
            PDO::ATTR_PERSISTENT => false,
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            PDO::MYSQL_ATTR_INIT_COMMAND => "SET NAMES utf8mb4 COLLATE utf8mb4_unicode_ci"
        );

        // If connecting to remote cloud host (not localhost), configure SSL/TLS encryption
        // (Mandatory for TiDB Cloud Serverless, AWS RDS, Aiven, etc.)
        if ($this->host !== '127.0.0.1' && $this->host !== 'localhost') {
            $caPaths = [
                getenv('MYSQL_ATTR_SSL_CA'),
                __DIR__ . '/isrgrootx1.pem',          // Bundled Let's Encrypt ISRG Root X1 (TiDB Cloud)
                '/etc/ssl/certs/ca-certificates.crt', // Standard Debian / Ubuntu / Render
                '/etc/pki/tls/certs/ca-bundle.crt',   // RedHat / CentOS
                '/etc/ssl/ca-bundle.pem',
                '/etc/ssl/cert.pem'
            ];
            $sslConfigured = false;
            foreach ($caPaths as $path) {
                if (!empty($path) && file_exists($path)) {
                    $options[PDO::MYSQL_ATTR_SSL_CA] = $path;
                    $sslConfigured = true;
                    break;
                }
            }
            if (!$sslConfigured && defined('PDO::MYSQL_ATTR_SSL_CA')) {
                $options[PDO::MYSQL_ATTR_SSL_CA] = true;
            }
            if (defined('PDO::MYSQL_ATTR_SSL_VERIFY_SERVER_CERT')) {
                $options[PDO::MYSQL_ATTR_SSL_VERIFY_SERVER_CERT] = true;
            }
        }

        // Create PDO instance
        try {
            $this->dbh = new PDO($dsn, $this->user, $this->pass, $options);
            try {
                $this->dbh->exec("SET time_zone = '+07:00'");
            } catch (\Exception $tzEx) {}
            // Auto initialize database schema & tables if they do not exist yet
            $this->autoInitializeIfMissing();
            self::$sharedConn = $this->dbh;
            self::$sharedKey = $connKey;
        } catch (PDOException $e) {
            // Smart fallback for WAMP/XAMPP localhost (tries port 3307 if 3306 fails, or 3306 if 3307 fails)
            if (($this->host === '127.0.0.1' || $this->host === 'localhost') && ($this->port == '3306' || $this->port == '3307')) {
                $altPort = ($this->port == '3306') ? '3307' : '3306';
                $altDsn = 'mysql:host=' . $this->host . ';port=' . $altPort . ';dbname=' . $this->dbname . ';charset=utf8mb4';
                try {
                    $this->dbh = new PDO($altDsn, $this->user, $this->pass, $options);
                    $this->port = $altPort;
                    try {
                        $this->dbh->exec("SET time_zone = '+07:00'");
                    } catch (\Exception $tzEx) {}
                    $this->autoInitializeIfMissing();
                    self::$sharedConn = $this->dbh;
                    self::$sharedKey = $connKey;
                    return;
                } catch (PDOException $altEx) {
                    // Fallback failed, continue to standard error handling
                }
            }

            $this->error = $e->getMessage();
            error_log("Database Connection Error: " . $this->error);
            http_response_code(500);
            die("He thong tam thoi khong the ket noi CSDL. Vui long kiem tra nhat ky he thong hoac thu lai sau.");
            
            // Helpful Diagnostic UI for Cloud Deployments (e.g. Render, Railway, VPS)
            $isRender = !empty(getenv('RENDER')) || !empty(getenv('RENDER_SERVICE_ID'));
            $isLocalhost = ($this->host === '127.0.0.1' || $this->host === 'localhost');
            
            if (strpos($this->error, 'Unknown database') !== false) {
                die("
                <div style='max-width:650px; margin:50px auto; padding:30px; font-family:system-ui, sans-serif; background:#0b1116; color:#fff; border-radius:16px; border:1px solid #334155; line-height:1.6;'>
                    <h2 style='color:#f43f5e; margin-top:0;'>⚠️ Chưa tìm thấy Database '{$this->dbname}'</h2>
                    <p>Hệ thống đã kết nối được tới máy chủ MySQL <code>{$this->host}</code>, nhưng cơ sở dữ liệu <code>{$this->dbname}</code> chưa được tạo hoặc chưa import dữ liệu.</p>
                    <p><strong>Cách khắc phục:</strong> Vui lòng tạo database <code>{$this->dbname}</code> và import file <code>badminton_booking.sql</code> vào máy chủ.</p>
                </div>");
            } elseif (strpos($this->error, '2002') !== false || strpos($this->error, 'Connection refused') !== false) {
                die("
                <div style='max-width:700px; margin:40px auto; padding:30px; font-family:system-ui, -apple-system, sans-serif; background:#0b1116; color:#e2e8f0; border-radius:20px; border:1px solid #334155; line-height:1.7; box-shadow:0 20px 40px rgba(0,0,0,0.5);'>
                    <div style='display:flex; align-items:center; gap:12px; margin-bottom:16px;'>
                        <span style='font-size:28px;'>🏸</span>
                        <h2 style='color:#f43f5e; margin:0; font-size:22px;'>Lỗi Kết Nối CSDL (Connection Refused - Code 2002)</h2>
                    </div>
                    <p style='color:#cbd5e1; font-size:14px;'>Hệ thống không thể kết nối tới máy chủ MySQL tại <code>{$this->host}:{$this->port}</code>.</p>
                    <div style='background:#1e293b; padding:18px; border-radius:12px; border-left:4px solid #38bdf8; margin:20px 0; font-size:13px;'>
                        <strong style='color:#38bdf8; display:block; margin-bottom:8px;'>💡 Nguyên nhân khi chạy trên Render:</strong>
                        Render Web Service là một container chạy độc lập chỉ có mã nguồn PHP, <strong>không có sẵn dịch vụ MySQL chạy ngầm ở 127.0.0.1 (localhost)</strong>.
                    </div>
                    <div style='background:#0f172a; padding:18px; border-radius:12px; border:1px solid #1e293b; margin:20px 0; font-size:13px;'>
                        <strong style='color:#a3e635; display:block; margin-bottom:8px;'>🚀 Cách giải quyết:</strong>
                        <ol style='margin:0; padding-left:20px;'>
                            <li>Tạo 1 cơ sở dữ liệu MySQL trên Cloud miễn phí (Khuyên dùng <strong><a href='https://tidbcloud.com' target='_blank' style='color:#38bdf8;'>TiDB Cloud</a></strong> hoặc <strong><a href='https://aiven.io' target='_blank' style='color:#38bdf8;'>Aiven</a></strong>).</li>
                            <li>Import file <code>badminton_booking.sql</code> vào database cloud đó.</li>
                            <li>Vào <strong>Render Dashboard &rarr; Web Service của bạn &rarr; tab Environment</strong> và thêm các biến môi trường:
                                <ul style='margin-top:6px; font-family:monospace; color:#cbd5e1;'>
                                    <li><strong>DB_HOST</strong>: &lt;host của cloud mysql&gt;</li>
                                    <li><strong>DB_PORT</strong>: &lt;cổng port&gt; (ví dụ 4000 hoặc 3306)</li>
                                    <li><strong>DB_USER</strong>: &lt;username&gt;</li>
                                    <li><strong>DB_PASS</strong>: &lt;password&gt;</li>
                                    <li><strong>DB_NAME</strong>: &lt;tên database&gt;</li>
                                </ul>
                                <em>Hoặc thêm 1 biến duy nhất: <strong>DATABASE_URL</strong></em>
                            </li>
                        </ol>
                    </div>
                    <p style='font-size:12px; color:#64748b; margin-top:20px;'>Chi tiết lỗi kỹ thuật: <code>" . htmlspecialchars($this->error) . "</code></p>
                </div>");
            } elseif (strpos($this->error, '1045') !== false || strpos($this->error, 'Access denied') !== false) {
                $noPass = (strpos($this->error, 'using password: NO') !== false);
                $passHelp = $noPass 
                    ? "Biến <code>DB_PASS</code> (hoặc <code>DB_PASSWORD</code>) trên Render đang <strong>để trống hoặc chưa được lưu</strong>."
                    : "Mật khẩu cho tài khoản <code>{$this->user}</code> không chính xác. Hãy kiểm tra lại mật khẩu trên TiDB Cloud.";
                die("
                <div style='max-width:650px; margin:50px auto; padding:30px; font-family:system-ui, sans-serif; background:#0b1116; color:#fff; border-radius:16px; border:1px solid #334155; line-height:1.6;'>
                    <h2 style='color:#f43f5e; margin-top:0;'>🔑 Chưa có Mật khẩu CSDL (Code 1045)</h2>
                    <p style='color:#cbd5e1;'>{$passHelp}</p>
                    <div style='background:#1e293b; padding:18px; border-radius:12px; margin:18px 0; font-size:14px;'>
                        <strong style='color:#38bdf8;'>🛠️ Cách khắc phục:</strong>
                        <ol style='margin:8px 0 0 20px; line-height:1.7;'>
                            <li>Vào <strong>Render &rarr; tab Environment</strong>.</li>
                            <li>Kiểm tra xem đã có biến <strong>DB_PASS</strong> (hoặc <strong>DB_PASSWORD</strong>) chưa.</li>
                            <li>Nhập mật khẩu TiDB Cloud vào ô <strong>Value</strong>.</li>
                            <li>Bấm <strong>Save Changes</strong>.</li>
                        </ol>
                    </div>
                </div>");
            } else {
                die("
                <div style='max-width:650px; margin:50px auto; padding:30px; font-family:system-ui, sans-serif; background:#0b1116; color:#fff; border-radius:16px; border:1px solid #334155;'>
                    <h3 style='color:#f43f5e;'>Lỗi Kết Nối Cơ Sở Dữ Liệu</h3>
                    <p>Chi tiết: <code>" . htmlspecialchars($this->error) . "</code></p>
                </div>");
            }
        }
    }

    /**
     * Automatically populate database tables and initial data if they do not exist
     */
    private function autoInitializeIfMissing() {
        if (!$this->dbh) return;
        if (self::hasVerifiedSchema('db_auto_init')) {
            return;
        }
        try {
            // Optimization: Fast return if database schema is already initialized and migrated
            $stmtCheck = $this->dbh->query("SHOW TABLES LIKE 'payment_transactions'");
            if ($stmtCheck && $stmtCheck->rowCount() > 0) {
                try {
                    $idxCheck = $this->dbh->query("SHOW INDEX FROM payment_transactions WHERE Key_name = 'uniq_gateway_code'");
                    if ($idxCheck && $idxCheck->rowCount() === 0) {
                        $this->dbh->exec("ALTER TABLE payment_transactions ADD UNIQUE KEY uniq_gateway_code (gateway, transaction_code)");
                    }
                } catch (\Exception $e) {
                    error_log("Warning: Cannot add uniq_gateway_code on payment_transactions: " . $e->getMessage());
                }
                try {
                    $this->dbh->exec("CREATE TABLE IF NOT EXISTS refund_requests (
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
                } catch (\Exception $e) {}
                self::markVerifiedSchema('db_auto_init');
                return; // All tables & schema migrations are already completed!
            }

            $stmt = $this->dbh->query("SHOW TABLES LIKE 'pitches'");
            if ($stmt && $stmt->rowCount() === 0) {
                $sqlFiles = [
                    __DIR__ . '/../badminton_booking.sql',
                    __DIR__ . '/../tidb_import.sql'
                ];
                $sqlContent = null;
                $chosenFile = '';
                foreach ($sqlFiles as $file) {
                    if (file_exists($file)) {
                        $sqlContent = file_get_contents($file);
                        $chosenFile = $file;
                        break;
                    }
                }
                if ($sqlContent) {
                    if (!mb_check_encoding($sqlContent, 'UTF-8')) {
                        error_log("Loi: Tep SQL [{$chosenFile}] khong phai dinh dang UTF-8 hop le.");
                        die("Loi: Tep CSDL khong phai dinh dang UTF-8 hop le. Vui long kiem tra bang ma truoc khi khoi tao.");
                    }

                    $this->dbh->exec("SET NAMES utf8mb4 COLLATE utf8mb4_unicode_ci;");
                    $this->dbh->exec("SET FOREIGN_KEY_CHECKS = 0;");

                    $cleaned = preg_replace('/^--.*$/m', '', $sqlContent);
                    $cleaned = preg_replace('/^\/\*.*?\*\//ms', '', $cleaned);
                    $statements = preg_split('/;\s*[\r\n]+/m', $cleaned);

                    foreach ($statements as $s) {
                        $s = trim($s);
                        if (!empty($s)) {
                            try {
                                $this->dbh->exec($s);
                            } catch (\PDOException $ex) {
                                // continue executing other statements
                            }
                        }
                    }
                    $this->dbh->exec("SET FOREIGN_KEY_CHECKS = 1;");
                }
            }
            // Auto-migrate split payment columns in match_tickets if missing
            try {
                $this->dbh->exec("ALTER TABLE match_tickets ADD COLUMN payment_method VARCHAR(50) DEFAULT 'cash'");
            } catch (\Exception $e) {}
            try {
                $this->dbh->exec("ALTER TABLE match_tickets ADD COLUMN payment_status ENUM('unpaid','paid') DEFAULT 'unpaid'");
            } catch (\Exception $e) {}
            try {
                $this->dbh->exec("ALTER TABLE match_tickets ADD COLUMN split_price DECIMAL(10,2) DEFAULT 0.00");
            } catch (\Exception $e) {}
            try {
                $this->dbh->exec("ALTER TABLE match_tickets MODIFY COLUMN district VARCHAR(100) CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci DEFAULT 'Tất cả'");
            } catch (\Exception $e) {}
            try {
                $this->dbh->exec("ALTER TABLE match_tickets ADD COLUMN checkin_code VARCHAR(30) DEFAULT NULL");
            } catch (\Exception $e) {}
            try {
                $this->dbh->exec("ALTER TABLE match_tickets ADD COLUMN is_checked_in TINYINT(1) DEFAULT 0");
            } catch (\Exception $e) {}
            try {
                $this->dbh->exec("ALTER TABLE match_tickets ADD COLUMN checked_in_at DATETIME DEFAULT NULL");
            } catch (\Exception $e) {}
            try {
                $this->dbh->exec("ALTER TABLE match_tickets ADD COLUMN noshow_status ENUM('none','pending','confirmed_noshow','rejected') DEFAULT 'none'");
            } catch (\Exception $e) {}
            try {
                $this->dbh->exec("ALTER TABLE match_tickets ADD COLUMN noshow_reason VARCHAR(255) DEFAULT NULL");
            } catch (\Exception $e) {}
            try {
                $this->dbh->exec("ALTER TABLE match_tickets ADD COLUMN proposed_pitch_id INT DEFAULT NULL");
            } catch (\Exception $e) {}
            try {
                $this->dbh->exec("ALTER TABLE match_tickets ADD COLUMN proposed_by_user_id INT DEFAULT NULL");
            } catch (\Exception $e) {}

            try {
                $this->dbh->exec("ALTER TABLE matchmaking ADD COLUMN host_checkin TINYINT(1) DEFAULT 0");
            } catch (\Exception $e) {}
            try {
                $this->dbh->exec("ALTER TABLE matchmaking ADD COLUMN guest_checkin TINYINT(1) DEFAULT 0");
            } catch (\Exception $e) {}
            try {
                $this->dbh->exec("ALTER TABLE matchmaking ADD COLUMN host_checkin_time DATETIME DEFAULT NULL");
            } catch (\Exception $e) {}
            try {
                $this->dbh->exec("ALTER TABLE matchmaking ADD COLUMN guest_checkin_time DATETIME DEFAULT NULL");
            } catch (\Exception $e) {}
            try {
                $this->dbh->exec("ALTER TABLE matchmaking ADD COLUMN noshow_reported_by INT DEFAULT NULL");
            } catch (\Exception $e) {}
            try {
                $this->dbh->exec("ALTER TABLE matchmaking ADD COLUMN noshow_target_user_id INT DEFAULT NULL");
            } catch (\Exception $e) {}
            try {
                $this->dbh->exec("ALTER TABLE matchmaking ADD COLUMN noshow_status ENUM('none','pending','confirmed_noshow','rejected') DEFAULT 'none'");
            } catch (\Exception $e) {}
            try {
                $this->dbh->exec("ALTER TABLE matchmaking ADD COLUMN noshow_reason VARCHAR(255) DEFAULT NULL");
            } catch (\Exception $e) {}
            try {
                $this->dbh->exec("ALTER TABLE matchmaking ADD COLUMN booking_id INT DEFAULT NULL");
            } catch (\Exception $e) {}
            try {
                $this->dbh->exec("ALTER TABLE matchmaking ADD COLUMN host_elo_change INT DEFAULT NULL");
            } catch (\Exception $e) {}
            try {
                $this->dbh->exec("ALTER TABLE matchmaking ADD COLUMN guest_elo_change INT DEFAULT NULL");
            } catch (\Exception $e) {}

            // Auto-migrate amenities in pitches table
            try {
                $this->dbh->exec("ALTER TABLE pitches ADD COLUMN amenities VARCHAR(255) DEFAULT 'parking,lighting,cooling,shower'");
            } catch (\Exception $e) {}
            try {
                $this->dbh->exec("UPDATE pitches SET amenities = 'parking,lighting,cooling,shower' WHERE id = 1 AND (amenities IS NULL OR amenities = '')");
                $this->dbh->exec("UPDATE pitches SET amenities = 'parking,cooling,beverage,stringing' WHERE id = 2 AND (amenities IS NULL OR amenities = '')");
                $this->dbh->exec("UPDATE pitches SET amenities = 'parking,cooling,beverage' WHERE id = 3 AND (amenities IS NULL OR amenities = '')");
                $this->dbh->exec("UPDATE pitches SET amenities = 'parking,lighting,cooling,shower,stringing,beverage' WHERE id = 4 AND (amenities IS NULL OR amenities = '')");
                $this->dbh->exec("UPDATE pitches SET amenities = 'parking,lighting,cooling,beverage' WHERE id = 5 AND (amenities IS NULL OR amenities = '')");
                $this->dbh->exec("UPDATE pitches SET amenities = 'parking,cooling,stringing' WHERE id = 6 AND (amenities IS NULL OR amenities = '')");
                $this->dbh->exec("UPDATE pitches SET amenities = 'parking,lighting,cooling,shower,stringing' WHERE id = 7 AND (amenities IS NULL OR amenities = '')");
            } catch (\Exception $e) {}

            // Auto-repair Elo baseline scores (fix historical test rows with points < 50)
            try {
                $this->dbh->exec("UPDATE user_scores SET points = 116, highest_points = 116 WHERE user_id = 13 AND points = 30");
                $this->dbh->exec("UPDATE user_scores SET points = 84, highest_points = 100 WHERE user_id = 14 AND points = 0");
                $this->dbh->exec("UPDATE user_scores SET points = 100, highest_points = GREATEST(highest_points, 100) WHERE points < 50");
            } catch (\Exception $e) {}

            // Auto-migrate Bank Account columns in users table (cho Chủ Sân nhận tiền đối soát)
            try {
                $this->dbh->exec("ALTER TABLE users ADD COLUMN bank_name VARCHAR(100) DEFAULT NULL");
            } catch (\Exception $e) {}
            try {
                $this->dbh->exec("ALTER TABLE users ADD COLUMN bank_account VARCHAR(50) DEFAULT NULL");
            } catch (\Exception $e) {}
            try {
                $this->dbh->exec("ALTER TABLE users ADD COLUMN bank_account_holder VARCHAR(100) DEFAULT NULL");
            } catch (\Exception $e) {}

            // Auto-migrate table payout_requests (Yêu cầu rút tiền & Đối soát của Chủ Sân)
            try {
                $this->dbh->exec("CREATE TABLE IF NOT EXISTS payout_requests (
                    id INT AUTO_INCREMENT PRIMARY KEY,
                    owner_id INT NOT NULL,
                    amount DECIMAL(12,2) NOT NULL,
                    fee DECIMAL(10,2) DEFAULT 0.00,
                    net_amount DECIMAL(12,2) NOT NULL,
                    bank_name VARCHAR(100) NOT NULL,
                    bank_account VARCHAR(50) NOT NULL,
                    account_holder VARCHAR(100) NOT NULL,
                    status ENUM('pending', 'completed', 'rejected') DEFAULT 'pending',
                    admin_note TEXT NULL,
                    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
                    processed_at DATETIME NULL,
                    INDEX idx_payout_owner (owner_id),
                    INDEX idx_payout_status (status)
                ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
            } catch (\Exception $e) {}

            // Auto-migrate table payment_transactions (Lịch sử giao dịch ngân hàng thời gian thực)
            try {
                $this->dbh->exec("CREATE TABLE IF NOT EXISTS payment_transactions (
                    id INT AUTO_INCREMENT PRIMARY KEY,
                    booking_id INT DEFAULT NULL,
                    matchmaking_id INT DEFAULT NULL,
                    ticket_id INT DEFAULT NULL,
                    user_id INT DEFAULT NULL,
                    gateway VARCHAR(50) DEFAULT 'VietQR',
                    transaction_code VARCHAR(100) DEFAULT NULL,
                    account_number VARCHAR(50) DEFAULT NULL,
                    transfer_amount DECIMAL(12,2) NOT NULL,
                    content TEXT DEFAULT NULL,
                    status ENUM('success', 'failed', 'pending') DEFAULT 'success',
                    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
                    INDEX idx_trans_booking (booking_id),
                    INDEX idx_trans_code (transaction_code),
                    UNIQUE KEY uniq_gateway_code (gateway, transaction_code)
                ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
                $this->dbh->exec("CREATE TABLE IF NOT EXISTS refund_requests (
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
                self::markVerifiedSchema('db_auto_init');
            } catch (\Exception $e) {}
        } catch (\Exception $e) {
            // Silently continue
        }
    }

    public function getConnection() {
        return $this->dbh;
    }
}
?>
