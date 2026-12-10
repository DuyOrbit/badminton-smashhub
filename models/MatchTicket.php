<?php
class MatchTicket {
    public const MAX_ELO_DIFF = 200;
    public const MAX_MATCH_DISTANCE_KM = 10;
    public const MATCH_MAX_ELO_DIFF = self::MAX_ELO_DIFF;
    public const MATCH_DEFAULT_RADIUS_KM = self::MAX_MATCH_DISTANCE_KM;

    private $conn;
    private $table_name = "match_tickets";

    public function __construct($db) {
        $this->conn = $db;
        $this->ensureColumnsExist();
    }

    private function ensureColumnsExist() {
        if (!$this->conn) return;
        if (class_exists('Database') && Database::hasVerifiedSchema('match_ticket_v1')) return;
        try {
            $check = $this->conn->query("SHOW COLUMNS FROM " . $this->table_name . " LIKE 'has_pitch'");
            if ($check && $check->rowCount() == 0) {
                $this->conn->exec("ALTER TABLE " . $this->table_name . " ADD COLUMN `has_pitch` TINYINT(1) DEFAULT 0 AFTER `district`, ADD COLUMN `specified_pitch_id` INT(11) DEFAULT NULL AFTER `has_pitch` ");
            }
            $checkGps = $this->conn->query("SHOW COLUMNS FROM " . $this->table_name . " LIKE 'user_lat'");
            if ($checkGps && $checkGps->rowCount() == 0) {
                $this->conn->exec("ALTER TABLE " . $this->table_name . " 
                    ADD COLUMN `user_lat` DECIMAL(10,8) DEFAULT NULL AFTER `district`,
                    ADD COLUMN `user_lng` DECIMAL(11,8) DEFAULT NULL AFTER `user_lat`,
                    ADD COLUMN `radius_km` DECIMAL(5,2) DEFAULT '10.00' AFTER `user_lng`,
                    ADD COLUMN `location_name` VARCHAR(255) DEFAULT '' AFTER `radius_km`
                ");
            }
            $checkUserGps = $this->conn->query("SHOW COLUMNS FROM users LIKE 'latitude'");
            if ($checkUserGps && $checkUserGps->rowCount() == 0) {
                $this->conn->exec("ALTER TABLE users 
                    ADD COLUMN `latitude` DECIMAL(10,8) DEFAULT NULL AFTER `district`,
                    ADD COLUMN `longitude` DECIMAL(11,8) DEFAULT NULL AFTER `latitude`,
                    ADD COLUMN `location_address` VARCHAR(255) DEFAULT '' AFTER `longitude`
                ");
            }
            $this->conn->exec("CREATE TABLE IF NOT EXISTS radar_invites (
                id INT AUTO_INCREMENT PRIMARY KEY,
                sender_user_id INT NOT NULL,
                sender_ticket_id INT NULL,
                target_user_id INT NOT NULL,
                target_ticket_id INT NOT NULL,
                status ENUM('pending', 'accepted', 'rejected', 'expired') DEFAULT 'pending',
                created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
                updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
                KEY idx_target_status (target_user_id, status),
                KEY idx_sender_target (sender_ticket_id, target_ticket_id)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
            if (class_exists('Database')) {
                Database::markVerifiedSchema('match_ticket_v1');
            }
        } catch (Exception $e) {
            // Ignore if columns exist
        }
    }

    public static function calculateHaversineDistance($lat1, $lon1, $lat2, $lon2) {
        if ($lat1 === null || $lon1 === null || $lat2 === null || $lon2 === null) {
            return 999.0;
        }
        $earthRadius = 6371; // km
        $dLat = deg2rad((float)$lat2 - (float)$lat1);
        $dLon = deg2rad((float)$lon2 - (float)$lon1);
        $a = sin($dLat / 2) * sin($dLat / 2) +
             cos(deg2rad((float)$lat1)) * cos(deg2rad((float)$lat2)) *
             sin($dLon / 2) * sin($dLon / 2);
        $c = 2 * atan2(sqrt($a), sqrt(1 - $a));
        return $earthRadius * $c;
    }

    public function createTicket($data, $skipAutoMatch = false) {
        $user_id = (int)$data['user_id'];
        $play_date = $data['play_date'];
        $start_time = $data['start_time'];
        $end_time = $data['end_time'];
        $format = $data['format'] ?? 'Đánh Đôi';
        $district = $data['district'] ?? 'Bình Thạnh';
        $user_lat = !empty($data['user_lat']) ? floatval($data['user_lat']) : null;
        $user_lng = !empty($data['user_lng']) ? floatval($data['user_lng']) : null;
        $radius_km = !empty($data['radius_km']) ? floatval($data['radius_km']) : 10.00;
        $location_name = !empty($data['location_name']) ? htmlspecialchars(strip_tags($data['location_name'])) : '';
        $has_pitch = !empty($data['has_pitch']) ? 1 : 0;
        $specified_pitch_id = !empty($data['specified_pitch_id']) ? (int)$data['specified_pitch_id'] : null;
        $note = $data['note'] ?? '';

        // 1. Kiểm tra Điểm Uy Tín (Fair-Play Check)
        require_once __DIR__ . '/Reputation.php';
        $repModel = new Reputation($this->conn);
        $rep = $repModel->getUserReputation($user_id);
        if (!$rep['can_matchmake']) {
            return [
                'success' => false,
                'message' => $rep['lock_reason']
            ];
        }

        // 2. Tự động lấy điểm Elo & Bậc Rank của User từ hệ thống Ranking
        require_once __DIR__ . '/Ranking.php';
        $ranking = new Ranking($this->conn);
        $season = Ranking::getCurrentSeason();
        $elo = $ranking->getSeasonPoints($user_id, $season);
        if ($elo <= 0) {
            $elo = Ranking::DEFAULT_ELO;
        }
        $rankName = $ranking->getRankName($elo);

        $query = "INSERT INTO " . $this->table_name . " 
                  (user_id, play_date, start_time, end_time, format, district, user_lat, user_lng, radius_km, location_name, has_pitch, specified_pitch_id, elo_points, rank_name, note, status)
                  VALUES (:user_id, :play_date, :start_time, :end_time, :format, :district, :user_lat, :user_lng, :radius_km, :location_name, :has_pitch, :specified_pitch_id, :elo_points, :rank_name, :note, 'waiting')";
        
        $stmt = $this->conn->prepare($query);
        $stmt->bindParam(':user_id', $user_id);
        $stmt->bindParam(':play_date', $play_date);
        $stmt->bindParam(':start_time', $start_time);
        $stmt->bindParam(':end_time', $end_time);
        $stmt->bindParam(':format', $format);
        $stmt->bindParam(':district', $district);
        $stmt->bindParam(':user_lat', $user_lat);
        $stmt->bindParam(':user_lng', $user_lng);
        $stmt->bindParam(':radius_km', $radius_km);
        $stmt->bindParam(':location_name', $location_name);
        $stmt->bindParam(':has_pitch', $has_pitch);
        $stmt->bindParam(':specified_pitch_id', $specified_pitch_id);
        $stmt->bindParam(':elo_points', $elo);
        $stmt->bindParam(':rank_name', $rankName);
        $stmt->bindParam(':note', $note);

        if ($stmt->execute()) {
            $ticketId = $this->conn->lastInsertId();
            $matched = false;
            if (!$skipAutoMatch) {
                // Kích hoạt ngay thuật toán quét tìm đối thủ trong hàng đợi
                $matched = $this->autoMatch($ticketId);
            }
            return [
                'success' => true,
                'ticket_id' => $ticketId,
                'matched' => $matched
            ];
        }
        return ['success' => false];
    }

    public function cleanupExpiredMatchedTickets() {
        try {
            // Quét các vé ghép ở trạng thái 'matched' nhưng đã quá thời hạn 15 phút mà chưa xác nhận đủ 2 bên
            $q = "SELECT id, matched_ticket_id, user_id FROM " . $this->table_name . " 
                  WHERE status = 'matched' AND expires_at IS NOT NULL AND expires_at < NOW() AND (user_confirmed = 0 OR matched_user_confirmed = 0)";
            $stmt = $this->conn->query($q);
            $expiredTickets = $stmt ? $stmt->fetchAll(PDO::FETCH_ASSOC) : [];

            foreach ($expiredTickets as $t) {
                // Đưa vé về lại trạng thái 'waiting' để tiếp tục tìm đối khác
                $this->conn->prepare("UPDATE " . $this->table_name . " 
                    SET status = 'waiting', matched_ticket_id = NULL, matched_pitch_id = NULL, 
                        user_confirmed = 0, matched_user_confirmed = 0, expires_at = NULL 
                    WHERE id = ? AND status = 'matched'")->execute([$t['id']]);
            }
        } catch (\Exception $e) {
            // Không ngắt tiến trình
        }
    }

    public function autoMatch($ticketId) {
        // Tự động giải phóng các phòng ghép đã hết hạn 15 phút (Hold Expired Cleanup)
        $this->cleanupExpiredMatchedTickets();

        $ticket = $this->getTicketById($ticketId);
        if (!$ticket || $ticket['status'] != 'waiting') {
            return false;
        }

        if (!empty($ticket['expires_at']) && strtotime($ticket['expires_at']) < time()) {
            return false;
        }

        // 1. Quét tìm các Ticket khác đang ở trạng thái 'waiting'
        // Tiêu chí bắt buộc: Khác user_id, cùng play_date, có giao thoa khung giờ
        $query = "SELECT t.*, u.name as user_name, u.avatar_url
                  FROM " . $this->table_name . " t
                  INNER JOIN users u ON t.user_id = u.id
                  WHERE t.status = 'waiting' 
                    AND (t.expires_at IS NULL OR t.expires_at >= NOW())
                    AND t.user_id != :user_id
                    AND t.play_date = :play_date
                    AND (t.start_time < :end_time AND t.end_time > :start_time)";

        $stmt = $this->conn->prepare($query);
        $stmt->bindParam(':user_id', $ticket['user_id']);
        $stmt->bindParam(':play_date', $ticket['play_date']);
        $stmt->bindParam(':start_time', $ticket['start_time']);
        $stmt->bindParam(':end_time', $ticket['end_time']);
        $stmt->execute();
        $candidates = $stmt->fetchAll(PDO::FETCH_ASSOC);

        if (empty($candidates)) {
            return false;
        }

        // 2. Chấm điểm tương đồng (Scoring) cho từng ứng viên theo 3 yếu tố:
        // - Chênh lệch Elo (|ΔElo| càng nhỏ điểm càng cao)
        // - Vị trí địa lý (Cùng quận > quận lân cận)
        // - Thể thức thi đấu (Trùng thể thức)
        $bestCandidate = null;
        $bestScore = -1;

        $neighborDistricts = ['bình thạnh', 'gò vấp', 'tân bình', 'phú nhuận'];

        foreach ($candidates as $cand) {
            // 2.1. Lọc cứng Elo: chỉ ghép khi |ΔElo| <= MAX_ELO_DIFF (200)
            $diffElo = abs($ticket['elo_points'] - $cand['elo_points']);
            if ($diffElo > self::MAX_ELO_DIFF) {
                continue;
            }
            // Độ lệch Elo tối đa cho phép <= 200 (MAX_ELO_DIFF)
            $eloScore = max(0, 100 - ($diffElo * 0.2)); // diff 0 => 100, diff 100 => 80, diff 200 => 60

            // 2.2. Lọc cứng & chấm điểm khu vực / Bán kính GPS
            $districtScore = 50;
            if (!empty($ticket['user_lat']) && !empty($ticket['user_lng']) && !empty($cand['user_lat']) && !empty($cand['user_lng'])) {
                $distKm = self::calculateHaversineDistance($ticket['user_lat'], $ticket['user_lng'], $cand['user_lat'], $cand['user_lng']);
                if ($distKm > self::MAX_MATCH_DISTANCE_KM) {
                    continue;
                }
                $ticketRadius = (!empty($ticket['radius_km']) && (float)$ticket['radius_km'] > 0) ? (float)$ticket['radius_km'] : self::MAX_MATCH_DISTANCE_KM;
                $candRadius = (!empty($cand['radius_km']) && (float)$cand['radius_km'] > 0) ? (float)$cand['radius_km'] : self::MAX_MATCH_DISTANCE_KM;
                $allowedRadius = min($ticketRadius, $candRadius);
                if ($distKm > $allowedRadius) {
                    continue;
                }
                $districtScore = max(60, (int)round(100 - ($distKm * 2)));
            } elseif (empty($ticket['district']) || $ticket['district'] === 'Tất cả' || empty($cand['district']) || $cand['district'] === 'Tất cả') {
                $districtScore = 100;
            } elseif (strcasecmp(trim($ticket['district']), trim($cand['district'])) === 0) {
                $districtScore = 100;
            } else {
                $ticketDistrict = mb_strtolower(trim($ticket['district']), 'UTF-8');
                $candDistrict = mb_strtolower(trim($cand['district']), 'UTF-8');
                if (in_array($ticketDistrict, $neighborDistricts, true) && in_array($candDistrict, $neighborDistricts, true)) {
                    $districtScore = 80;
                } else {
                    continue;
                }
            }

            // Điểm thể thức
            $formatScore = (strcasecmp($ticket['format'], $cand['format']) === 0) ? 100 : 70;

            // Tổng điểm đa mục tiêu
            $totalScore = (0.5 * $eloScore) + (0.3 * $districtScore) + (0.2 * $formatScore);

            if ($totalScore > $bestScore) {
                $bestScore = $totalScore;
                $bestCandidate = $cand;
            }
        }

        if (!$bestCandidate) {
            return false;
        }

        // 3. Tính khung giờ thi đấu chung
        $matchStart = max($ticket['start_time'], $bestCandidate['start_time']);
        $matchEnd = min($ticket['end_time'], $bestCandidate['end_time']);
        
        $durationHours = (strtotime($matchEnd) - strtotime($matchStart)) / 3600;
        if ($durationHours < 1) {
            // Nếu giao thoa dưới 1 giờ thì lấy khung giờ của người đăng trước (Candidate)
            $matchStart = $bestCandidate['start_time'];
            $matchEnd = $bestCandidate['end_time'];
        }

        // 4. Tìm sân cầu lông thích hợp ở khu vực của 2 bên còn trống
        require_once __DIR__ . '/Booking.php';
        $bookingModel = new Booking($this->conn);

        $selectedPitch = null;

        // Ưu tiên 1: Kiểm tra xem người đặt hoặc đối thủ có chỉ định trước sân không
        $specifiedPitchId = !empty($ticket['specified_pitch_id']) ? $ticket['specified_pitch_id'] : (!empty($bestCandidate['specified_pitch_id']) ? $bestCandidate['specified_pitch_id'] : null);

        if ($specifiedPitchId) {
            $pStmt = $this->conn->prepare("SELECT * FROM pitches WHERE id = ? AND status = 'active' LIMIT 1");
            $pStmt->execute([$specifiedPitchId]);
            $sp = $pStmt->fetch(PDO::FETCH_ASSOC);
            if ($sp) {
                $overlapping = $bookingModel->getConfirmedOverlappingCount($sp['id'], $ticket['play_date'], $matchStart, $matchEnd);
                if ($overlapping < $sp['quantity']) {
                    $selectedPitch = $sp;
                }
            }
        }

        // Ưu tiên 2: Nếu chưa chỉ định sân hoặc sân chỉ định hết chỗ, tự chọn sân trống theo GPS / khu vực
        if (!$selectedPitch) {
            $pitchQuery = "SELECT * FROM pitches WHERE status = 'active'";
            $pStmt = $this->conn->prepare($pitchQuery);
            $pStmt->execute();
            $pitches = $pStmt->fetchAll(PDO::FETCH_ASSOC);

            $hasTicketGps = (!empty($ticket['user_lat']) && !empty($ticket['user_lng']));
            $hasCandGps = (!empty($bestCandidate['user_lat']) && !empty($bestCandidate['user_lng']));

            usort($pitches, function($p1, $p2) use ($ticket, $bestCandidate, $hasTicketGps, $hasCandGps) {
                if ($hasTicketGps || $hasCandGps) {
                    $d1_t = $hasTicketGps ? self::calculateHaversineDistance($ticket['user_lat'], $ticket['user_lng'], $p1['latitude'], $p1['longitude']) : 0;
                    $d1_c = $hasCandGps ? self::calculateHaversineDistance($bestCandidate['user_lat'], $bestCandidate['user_lng'], $p1['latitude'], $p1['longitude']) : 0;
                    $sum1 = $d1_t + $d1_c;

                    $d2_t = $hasTicketGps ? self::calculateHaversineDistance($ticket['user_lat'], $ticket['user_lng'], $p2['latitude'], $p2['longitude']) : 0;
                    $d2_c = $hasCandGps ? self::calculateHaversineDistance($bestCandidate['user_lat'], $bestCandidate['user_lng'], $p2['latitude'], $p2['longitude']) : 0;
                    $sum2 = $d2_t + $d2_c;

                    return $sum1 <=> $sum2;
                } else {
                    $match1 = (($p1['district'] == $ticket['district']) ? 2 : 0) + (($p1['district'] == $bestCandidate['district']) ? 1 : 0);
                    $match2 = (($p2['district'] == $ticket['district']) ? 2 : 0) + (($p2['district'] == $bestCandidate['district']) ? 1 : 0);
                    return $match2 <=> $match1;
                }
            });

            foreach ($pitches as $p) {
                $overlapping = $bookingModel->getConfirmedOverlappingCount($p['id'], $ticket['play_date'], $matchStart, $matchEnd);
                if ($overlapping < $p['quantity']) {
                    $selectedPitch = $p;
                    break;
                }
            }
        }

        if (!$selectedPitch) {
            // Không còn sân nào trống trong khung giờ này
            return false;
        }

        // 5. Khớp lệnh thành công: Cập nhật cả 2 ticket sang trạng thái 'matched'
        // Quy tắc phòng ghép: Thời hạn xác nhận và thanh toán 50/50 là 15 phút (giữ chỗ tạm thời)
        $expiresAt = date('Y-m-d H:i:s', strtotime('+15 minutes'));

        // Cập nhật ticket hiện tại
        $up1 = "UPDATE " . $this->table_name . " 
                SET status = 'matched', matched_ticket_id = :m_id, matched_pitch_id = :p_id, 
                    start_time = :s_time, end_time = :e_time, expires_at = :exp,
                    user_confirmed = 0, matched_user_confirmed = 0
                WHERE id = :id";
        $s1 = $this->conn->prepare($up1);
        $s1->execute([
            ':m_id' => $bestCandidate['id'],
            ':p_id' => $selectedPitch['id'],
            ':s_time' => $matchStart,
            ':e_time' => $matchEnd,
            ':exp' => $expiresAt,
            ':id' => $ticket['id']
        ]);

        // Cập nhật ticket của đối thủ
        $up2 = "UPDATE " . $this->table_name . " 
                SET status = 'matched', matched_ticket_id = :m_id, matched_pitch_id = :p_id, 
                    start_time = :s_time, end_time = :e_time, expires_at = :exp,
                    user_confirmed = 0, matched_user_confirmed = 0
                WHERE id = :id";
        $s2 = $this->conn->prepare($up2);
        $s2->execute([
            ':m_id' => $ticket['id'],
            ':p_id' => $selectedPitch['id'],
            ':s_time' => $matchStart,
            ':e_time' => $matchEnd,
            ':exp' => $expiresAt,
            ':id' => $bestCandidate['id']
        ]);

        // 6. Gửi tin nhắn thông báo nội bộ cho cả 2 người
        $msgContent = "🏸 [THÔNG BÁO TÌM TRẬN THÀNH CÔNG] Hệ thống đã tìm thấy đối thủ tương đồng Elo cho bạn vào ngày " . date('d/m', strtotime($ticket['play_date'])) . " lúc " . substr($matchStart, 0, 5) . " tại " . $selectedPitch['name'] . ". Vui lòng vào trang 'Ghép Trận Thông Minh' để XÁC NHẬN KÈO!";
        
        $msgSql = "INSERT INTO messages (sender_id, receiver_id, content) VALUES (:sender, :receiver, :content)";
        $mStmt = $this->conn->prepare($msgSql);
        
        // Gửi cho ticket user
        $mStmt->execute([':sender' => $bestCandidate['user_id'], ':receiver' => $ticket['user_id'], ':content' => $msgContent]);
        // Gửi cho candidate user
        $mStmt->execute([':sender' => $ticket['user_id'], ':receiver' => $bestCandidate['user_id'], ':content' => $msgContent]);

        return true;
    }

    public function getTicketById($id) {
        $query = "SELECT t.*, u.name as user_name, u.avatar_url, u.phone as user_phone,
                         p.name as pitch_name, p.location as pitch_location, p.price_per_hour, p.image_url as pitch_image, p.owner_id as pitch_owner_id,
                         cand.id as opp_ticket_id, cand.user_id as opp_user_id, cand.elo_points as opp_elo, cand.rank_name as opp_rank,
                         cand.user_confirmed as opp_confirmed, cand.user_lat as opp_lat, cand.user_lng as opp_lng,
                         cand.payment_method as opp_payment_method, cand.payment_status as opp_payment_status, cand.split_price as opp_split_price,
                         cand.checkin_code as opp_checkin_code, cand.is_checked_in as opp_is_checked_in, cand.checked_in_at as opp_checked_in_at, cand.noshow_status as opp_noshow_status,
                         opp_u.name as opp_name, opp_u.avatar_url as opp_avatar, opp_u.phone as opp_phone,
                         prop_p.name as proposed_pitch_name, prop_p.location as proposed_pitch_location, prop_p.price_per_hour as proposed_pitch_price,
                         prop_u.name as proposed_by_user_name
                  FROM " . $this->table_name . " t
                  INNER JOIN users u ON t.user_id = u.id
                  LEFT JOIN pitches p ON t.matched_pitch_id = p.id
                  LEFT JOIN " . $this->table_name . " cand ON t.matched_ticket_id = cand.id
                  LEFT JOIN users opp_u ON cand.user_id = opp_u.id
                  LEFT JOIN pitches prop_p ON t.proposed_pitch_id = prop_p.id
                  LEFT JOIN users prop_u ON t.proposed_by_user_id = prop_u.id
                  WHERE t.id = ? LIMIT 1";
        
        $stmt = $this->conn->prepare($query);
        $stmt->execute([(int)$id]);
        return $stmt->fetch(PDO::FETCH_ASSOC);
    }

    public function getUserTickets($userId) {
        $query = "SELECT t.*, 
                         p.name as pitch_name, p.location as pitch_location, p.price_per_hour, p.image_url as pitch_image, p.owner_id as pitch_owner_id,
                         cand.id as opp_ticket_id, cand.user_id as opp_user_id, cand.elo_points as opp_elo, cand.rank_name as opp_rank,
                         cand.user_confirmed as opp_confirmed, cand.user_lat as opp_lat, cand.user_lng as opp_lng,
                         cand.payment_method as opp_payment_method, cand.payment_status as opp_payment_status, cand.split_price as opp_split_price,
                         cand.checkin_code as opp_checkin_code, cand.is_checked_in as opp_is_checked_in, cand.checked_in_at as opp_checked_in_at, cand.noshow_status as opp_noshow_status,
                         opp_u.name as opp_name, opp_u.avatar_url as opp_avatar, opp_u.phone as opp_phone,
                         prop_p.name as proposed_pitch_name, prop_p.location as proposed_pitch_location, prop_p.price_per_hour as proposed_pitch_price,
                         prop_u.name as proposed_by_user_name
                  FROM " . $this->table_name . " t
                  LEFT JOIN pitches p ON t.matched_pitch_id = p.id
                  LEFT JOIN " . $this->table_name . " cand ON t.matched_ticket_id = cand.id
                  LEFT JOIN users opp_u ON cand.user_id = opp_u.id
                  LEFT JOIN pitches prop_p ON t.proposed_pitch_id = prop_p.id
                  LEFT JOIN users prop_u ON t.proposed_by_user_id = prop_u.id
                  WHERE t.user_id = ?
                  ORDER BY t.created_at DESC";
        
        $stmt = $this->conn->prepare($query);
        $stmt->execute([(int)$userId]);
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    public function confirmMatch($ticketId, $userId, $paymentMethod = 'cash', $paymentStatus = 'unpaid') {
        $this->conn->beginTransaction();
        try {
            // Khóa hàng ticket hiện tại và ticket đối phương bằng FOR UPDATE
            $stmt = $this->conn->prepare("SELECT * FROM " . $this->table_name . " WHERE id = ? FOR UPDATE");
            $stmt->execute([(int)$ticketId]);
            $ticket = $stmt->fetch(PDO::FETCH_ASSOC);

            if (!$ticket || $ticket['user_id'] != $userId || $ticket['status'] != 'matched') {
                if ($this->conn->inTransaction()) {
                    $this->conn->rollBack();
                }
                return ['success' => false, 'message' => 'Lệnh tìm trận không hợp lệ hoặc đã thay đổi trạng thái.'];
            }

            if (!empty($ticket['expires_at']) && strtotime($ticket['expires_at']) < time()) {
                if ($this->conn->inTransaction()) {
                    $this->conn->rollBack();
                }
                return ['success' => false, 'message' => 'Lệnh tìm trận đã hết thời hạn xác nhận.'];
            }

            $oppTicketId = (int)$ticket['matched_ticket_id'];
            $stmtOpp = $this->conn->prepare("SELECT * FROM " . $this->table_name . " WHERE id = ? FOR UPDATE");
            $stmtOpp->execute([$oppTicketId]);
            $oppTicket = $stmtOpp->fetch(PDO::FETCH_ASSOC);

            if (!$oppTicket) {
                if ($this->conn->inTransaction()) {
                    $this->conn->rollBack();
                }
                return ['success' => false, 'message' => 'Không tìm thấy thông tin đối thủ.'];
            }

            if (!empty($oppTicket['expires_at']) && strtotime($oppTicket['expires_at']) < time()) {
                if ($this->conn->inTransaction()) {
                    $this->conn->rollBack();
                }
                return ['success' => false, 'message' => 'Lệnh tìm trận của đối thủ đã hết thời hạn xác nhận.'];
            }

            // Kiem tra cau hinh Sandbox cho thanh toan truc tuyen
            $isSandbox = defined('PAYMENT_SANDBOX') ? (bool)PAYMENT_SANDBOX : true;
            if ($paymentMethod === 'vietqr') {
                $paymentStatus = $isSandbox ? 'paid' : 'unpaid';
            } else {
                $paymentStatus = 'unpaid';
            }

            $oppUserId = (int)$oppTicket['user_id'];
            $uStmt = $this->conn->prepare("SELECT id, name, phone FROM users WHERE id IN (?, ?)");
            $uStmt->execute([$userId, $oppUserId]);
            $usersMap = [];
            while ($uRow = $uStmt->fetch(PDO::FETCH_ASSOC)) {
                $usersMap[(int)$uRow['id']] = $uRow;
            }
            $userName = $usersMap[$userId]['name'] ?? 'Người chơi 1';
            $userPhone = $usersMap[$userId]['phone'] ?? '0900000000';
            $oppName = $usersMap[$oppUserId]['name'] ?? 'Người chơi 2';

            // Khoa san de kiem tra gia va suc chua
            $pitchStmt = $this->conn->prepare("SELECT id, name, quantity, status, location, price_per_hour FROM pitches WHERE id = ? FOR UPDATE");
            $pitchStmt->execute([(int)$ticket['matched_pitch_id']]);
            $pitch = $pitchStmt->fetch(PDO::FETCH_ASSOC);

            if (!$pitch || ($pitch['status'] ?? '') === 'locked') {
                if ($this->conn->inTransaction()) {
                    $this->conn->rollBack();
                }
                return ['success' => false, 'message' => 'Sân thi đấu hiện đang bảo trì hoặc tạm khóa. Vui lòng chọn sân khác.'];
            }

            // Tính toán chi phí 50% của người này (áp dụng giảm giá theo Rank cá nhân)
            $start = strtotime($ticket['start_time']);
            $end = strtotime($ticket['end_time']);
            $hours = max(1, ($end - $start) / 3600);
            $pricePerHour = !empty($pitch['price_per_hour']) ? (float)$pitch['price_per_hour'] : 100000;
            $totalBase = $hours * $pricePerHour;
            $halfBase = $totalBase / 2;

            require_once __DIR__ . '/Ranking.php';
            $ranking = new Ranking($this->conn);
            $userDiscount = $ranking->getActiveDiscount($userId);
            $userPay = $halfBase * ((100 - $userDiscount) / 100);

            // Đánh dấu user này đã xác nhận kèm phương thức và trạng thái thanh toán 50%
            $up = "UPDATE " . $this->table_name . " 
                   SET user_confirmed = 1, payment_method = :pm, payment_status = :ps, split_price = :sp 
                   WHERE id = :id";
            $stmtUp = $this->conn->prepare($up);
            $stmtUp->execute([
                ':pm' => $paymentMethod,
                ':ps' => $paymentStatus,
                ':sp' => $userPay,
                ':id' => $ticketId
            ]);

            // Đồng thời cập nhật trên ticket của đối phương: matched_user_confirmed = 1
            $upOpp = "UPDATE " . $this->table_name . " SET matched_user_confirmed = 1 WHERE id = ?";
            $this->conn->prepare($upOpp)->execute([$oppTicketId]);

            // Kiểm tra đối phương đã xác nhận trước đó chưa (đã được khóa bởi FOR UPDATE)
            if ($oppTicket['user_confirmed'] == 1) {
                // --- CẢ 2 BÊN ĐÃ XÁC NHẬN & THANH TOÁN 50% -> TIẾN HÀNH KHÓA SÂN VÀ TẠO HÓA ĐƠN CHIA ĐÔI ---
                // Kiểm tra sức chứa sân con thực tế (tránh race condition vượt số sân con)
                require_once __DIR__ . '/Booking.php';
                $bookingModel = new Booking($this->conn);
                $overlappingCount = $bookingModel->getConfirmedOverlappingCount(
                    $ticket['matched_pitch_id'],
                    $ticket['play_date'],
                    $ticket['start_time'],
                    $ticket['end_time']
                );

                $courtQuantity = !empty($pitch['quantity']) ? (int)$pitch['quantity'] : 1;
                if ($overlappingCount >= $courtQuantity) {
                    if ($this->conn->inTransaction()) {
                        $this->conn->rollBack();
                    }
                    return ['success' => false, 'message' => 'Rất tiếc! Cụm sân đã hết sân con trống trong khung giờ này. Vui lòng thỏa thuận đổi sân khác.'];
                }

                // Tìm số sân con trống
                $assignedCourt = 1;
                $occupiedCourts = $bookingModel->getOccupiedCourtNumbers(
                    $ticket['matched_pitch_id'],
                    $ticket['play_date'],
                    $ticket['start_time'],
                    $ticket['end_time']
                );
                for ($c = 1; $c <= $courtQuantity; $c++) {
                    if (!in_array($c, $occupiedCourts)) {
                        $assignedCourt = $c;
                        break;
                    }
                }

                $oppDiscount = $ranking->getActiveDiscount($oppUserId);
                $oppPay = $halfBase * ((100 - $oppDiscount) / 100);
                $finalTotalPrice = $userPay + $oppPay;

                // Đánh giá trạng thái thanh toán tổng thể đơn đặt
                $bothPaid = ($paymentStatus === 'paid' && ($oppTicket['payment_status'] ?? '') === 'paid');
                $anyPaid = ($paymentStatus === 'paid' || ($oppTicket['payment_status'] ?? '') === 'paid');
                $overallPaymentStatus = $bothPaid ? 'paid' : ($anyPaid ? 'deposited' : 'unpaid');
                
                $bookingPaymentMethod = ($paymentMethod === ($oppTicket['payment_method'] ?? 'cash')) ? $paymentMethod : 'split_mixed';

                // 1. Tạo 2 mã Check-in riêng biệt cho từng cơ thủ
                $userCheckinCode = 'CKIN-T' . $ticketId . '-' . strtoupper(substr(md5(uniqid(mt_rand(), true)), 0, 4));
                $oppCheckinCode = 'CKIN-T' . $oppTicketId . '-' . strtoupper(substr(md5(uniqid(mt_rand(), true)), 0, 4));
                $bookingCheckin = 'CKIN' . strtoupper(substr(md5(uniqid(mt_rand(), true)), 0, 5));

                // Lưu mã Check-in cá nhân vào từng Ticket
                $this->conn->prepare("UPDATE " . $this->table_name . " SET checkin_code = ? WHERE id = ?")->execute([$userCheckinCode, $ticketId]);
                $this->conn->prepare("UPDATE " . $this->table_name . " SET checkin_code = ? WHERE id = ?")->execute([$oppCheckinCode, $oppTicketId]);

                // 2. Tạo Booking chính thức (neu sandbox tat thi de pending cho chu san duyet)
                $bookingInitialStatus = $isSandbox ? 'confirmed' : 'pending';
                $bookSql = "INSERT INTO bookings 
                            (pitch_id, court_number, user_id, customer_name, customer_phone, booking_date, start_time, end_time, total_price, payment_method, payment_status, services_note, checkin_code, status)
                            VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)";
                
                $bStmt = $this->conn->prepare($bookSql);
                $userPayDesc = ($paymentMethod === 'vietqr') ? 'VietQR Đã Trả' : 'Tiền mặt';
                $oppPayDesc = (($oppTicket['payment_status'] ?? 'cash') === 'vietqr') ? 'VietQR Đã Trả' : 'Tiền mặt';
                $servicesNote = "Kèo Ghép Thông Minh Elo (Sân {$assignedCourt}): {$userName} [Mã: {$userCheckinCode}] ({$userPayDesc} 50%: " . number_format($userPay,0,',','.') . "đ) vs {$oppName} [Mã: {$oppCheckinCode}] ({$oppPayDesc} 50%: " . number_format($oppPay,0,',','.') . "đ)";

                $bStmt->execute([
                    $ticket['matched_pitch_id'],
                    $assignedCourt,
                    $userId,
                    $userName . ' vs ' . $oppName . ' (Ghép Kèo AI)',
                    $userPhone,
                    $ticket['play_date'],
                    $ticket['start_time'],
                    $ticket['end_time'],
                    $finalTotalPrice,
                    $bookingPaymentMethod,
                    $overallPaymentStatus,
                    $servicesNote,
                    $bookingCheckin,
                    $bookingInitialStatus
                ]);
                $newBookingId = $this->conn->lastInsertId();

                // 3. Tạo bản ghi trong bảng matchmaking liên kết booking_id
                $hostPaid = ($paymentStatus === 'paid') ? 1 : 0;
                $guestPaid = (($oppTicket['payment_status'] ?? 'unpaid') === 'paid') ? 1 : 0;

                $matchSql = "INSERT INTO matchmaking 
                             (booking_id, user_id, pitch_id, play_date, start_time, end_time, format, skill_level, district, message, status, opponent_id, match_result, host_paid, guest_paid, host_checkin, guest_checkin, noshow_status)
                             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, 'closed', ?, 'pending', ?, ?, 0, 0, 'none')";
                $mStmt = $this->conn->prepare($matchSql);
                $mStmt->execute([
                    $newBookingId,
                    $userId,
                    $ticket['matched_pitch_id'],
                    $ticket['play_date'],
                    $ticket['start_time'],
                    $ticket['end_time'],
                    $ticket['format'],
                    3, // level trung bình
                    $ticket['district'],
                    "Ghép trận thông minh tự động (Split 50/50): {$userName} vs {$oppName}",
                    $oppUserId,
                    $hostPaid,
                    $guestPaid
                ]);

                // 4. Hoàn tất cả 2 Ticket: chuyển status sang 'confirmed'
                $upFinish = "UPDATE " . $this->table_name . " SET status = 'confirmed', booking_id = ? WHERE id IN (?, ?)";
                $fStmt = $this->conn->prepare($upFinish);
                $fStmt->execute([$newBookingId, $ticketId, $oppTicketId]);

                // 5. Gửi tin nhắn chúc mừng và mã checkin riêng biệt cho từng người
                $congrats1 = "🎉 [KÈO ĐÃ ĐƯỢC CHỐT THÀNH CÔNG] Cả hai bên đã hoàn tất xác nhận & thanh toán chia đôi (50/50)! Sân {$pitch['name']} (Sân con #{$assignedCourt}) đã được đặt vào lúc " . substr($ticket['start_time'], 0, 5) . " - " . substr($ticket['end_time'], 0, 5) . " ngày " . date('d/m/Y', strtotime($ticket['play_date'])) . ". Mã Check-in riêng của bạn tại quầy: [{$userCheckinCode}]. Chúc bạn có trận đấu rực lửa!";
                $congrats2 = "🎉 [KÈO ĐÃ ĐƯỢC CHỐT THÀNH CÔNG] Cả hai bên đã hoàn tất xác nhận & thanh toán chia đôi (50/50)! Sân {$pitch['name']} (Sân con #{$assignedCourt}) đã được đặt vào lúc " . substr($ticket['start_time'], 0, 5) . " - " . substr($ticket['end_time'], 0, 5) . " ngày " . date('d/m/Y', strtotime($ticket['play_date'])) . ". Mã Check-in riêng của bạn tại quầy: [{$oppCheckinCode}]. Chúc bạn có trận đấu rực lửa!";
                $msgSql = "INSERT INTO messages (sender_id, receiver_id, content) VALUES (?, ?, ?)";
                $this->conn->prepare($msgSql)->execute([$oppUserId, $userId, $congrats1]);
                $this->conn->prepare($msgSql)->execute([$userId, $oppUserId, $congrats2]);

                $this->conn->commit();

                return [
                    'success' => true,
                    'status' => 'fully_confirmed',
                    'booking_id' => $newBookingId,
                    'court_number' => $assignedCourt,
                    'checkin_code' => $userCheckinCode,
                    'opp_checkin_code' => $oppCheckinCode,
                    'opp_name' => $oppName,
                    'user_pay' => $userPay,
                    'payment_method' => $paymentMethod,
                    'payment_status' => $paymentStatus
                ];
            }

            // Nếu đối thủ chưa xác nhận
            $notifMsg = "[THONG BAO GHEP TRAN] Doi thu {$userName} da xac nhan va chon thanh toan 50% tien san! Hay vao muc 'Ghep Tran Thong Minh' de hoan tat phan thanh toan cua ban va chot san thi dau.";
            $msgSql = "INSERT INTO messages (sender_id, receiver_id, content) VALUES (?, ?, ?)";
            $this->conn->prepare($msgSql)->execute([$userId, $oppUserId, $notifMsg]);

            $this->conn->commit();

            return [
                'success' => true,
                'status' => 'waiting_opponent',
                'message' => 'Bạn đã hoàn tất thanh toán 50% tiền sân! Đang chờ đối thủ hoàn tất để chốt sân...',
                'payment_method' => $paymentMethod,
                'payment_status' => $paymentStatus,
                'user_pay' => $userPay
            ];
        } catch (Throwable $e) {
            if ($this->conn->inTransaction()) {
                $this->conn->rollBack();
            }
            return ['success' => false, 'message' => 'Lỗi xử lý xác nhận kèo: ' . $e->getMessage()];
        }
    }

    public function reportAbsent($ticketId, $userId, $reason = '') {
        $ticket = $this->getTicketById($ticketId);
        if (!$ticket || $ticket['user_id'] != $userId) {
            return ['success' => false, 'message' => 'Lệnh tìm trận không hợp lệ.'];
        }

        if ($ticket['status'] !== 'confirmed') {
            return ['success' => false, 'message' => 'Chỉ có thể báo vắng đối thủ sau khi kèo đấu đã được chốt thành công.'];
        }

        $reason = trim($reason);
        if (empty($reason)) {
            $reason = 'Đối thủ không đến sân theo lịch hẹn đã thỏa thuận.';
        }

        // Cập nhật trạng thái chờ chủ sân duyệt trên vé
        $up = "UPDATE " . $this->table_name . " SET noshow_status = 'pending', noshow_reason = ? WHERE id IN (?, ?)";
        $this->conn->prepare($up)->execute([$reason, $ticketId, $ticket['matched_ticket_id']]);

        // Cập nhật trong bảng matchmaking
        $upMatch = "UPDATE matchmaking 
                    SET noshow_reported_by = ?, noshow_target_user_id = ?, noshow_status = 'pending', noshow_reason = ? 
                    WHERE (user_id = ? AND opponent_id = ?) OR (user_id = ? AND opponent_id = ?)";
        $this->conn->prepare($upMatch)->execute([
            $userId,
            $ticket['opp_user_id'],
            $reason,
            $userId,
            $ticket['opp_user_id'],
            $ticket['opp_user_id'],
            $userId
        ]);

        // Bắn thông báo khẩn tới Chủ Sân
        if (!empty($ticket['pitch_owner_id'])) {
            require_once __DIR__ . '/Notification.php';
            $notif = new Notification($this->conn);
            $notif->create(
                $ticket['pitch_owner_id'],
                "⚠️ [YÊU CẦU XÁC NHẬN BÙNG KÈO] Cơ thủ báo đối thủ vắng mặt",
                "Cơ thủ {$ticket['user_name']} báo đối thủ {$ticket['opp_name']} vắng mặt tại sân {$ticket['pitch_name']}. Lý do: {$reason}. Vui lòng kiểm tra thực tế và xác nhận bùng kèo.",
                "index.php?action=owner_dashboard"
            );
        }

        return ['success' => true, 'message' => 'Đã gửi báo cáo vắng mặt tới Chủ Sân! Chủ sân sẽ kiểm tra thực tế tại sân và xác nhận bùng kèo.'];
    }

    public function ownerHandleNoShow($matchId, $ownerId, $decision = 'confirm') {
        $q = "SELECT m.*, p.name as pitch_name, p.owner_id 
              FROM matchmaking m 
              INNER JOIN pitches p ON m.pitch_id = p.id 
              WHERE m.id = ? AND (p.owner_id = ? OR ? = 1)";
        $s = $this->conn->prepare($q);
        $s->execute([$matchId, $ownerId, ($_SESSION['user_role'] ?? '') === 'admin' ? 1 : 0]);
        $m = $s->fetch(PDO::FETCH_ASSOC);

        if (!$m) {
            return ['success' => false, 'message' => 'Không tìm thấy trận đấu hoặc bạn không có quyền xử lý.'];
        }

        // Kiểm tra trận đấu có đang chờ xử lý No-Show không (tránh phạt lặp lại khi refresh)
        if (($m['noshow_status'] ?? '') !== 'pending') {
            return ['success' => false, 'message' => 'Trận đấu này không có khiếu nại vắng mặt đang chờ xử lý hoặc đã được giải quyết trước đó.'];
        }

        if ($decision === 'confirm') {
            $violatorId = $m['noshow_target_user_id'] ? $m['noshow_target_user_id'] : $m['opponent_id'];
            $victimId = ($violatorId == $m['user_id']) ? $m['opponent_id'] : $m['user_id'];

            // 1. Phạt người vi phạm (-30 điểm uy tín, changeScore bên trong đã tự động -50 Elo và khóa tài khoản khi vi phạm nặng)
            require_once __DIR__ . '/Reputation.php';
            $repModel = new Reputation($this->conn);
            $reason = "Chủ sân {$m['pitch_name']} xác nhận bùng kèo (No-Show) không đến sân tại trận #" . $matchId;
            $repModel->changeScore($violatorId, -30, $reason);

            // 2. Cập nhật bảng matchmaking
            $upM = "UPDATE matchmaking SET noshow_status = 'confirmed_noshow', status = 'cancelled' WHERE id = ?";
            $this->conn->prepare($upM)->execute([$matchId]);

            // 3. Cập nhật vé match_tickets
            $upT = "UPDATE " . $this->table_name . " SET noshow_status = 'confirmed_noshow', status = 'cancelled' 
                    WHERE (user_id = ? OR user_id = ?) AND play_date = ? AND start_time = ?";
            $this->conn->prepare($upT)->execute([$violatorId, $victimId, $m['play_date'], $m['start_time']]);

            // 4. Hủy booking tương ứng để giải phóng sân (dùng booking_id chính xác nếu có, tránh hủy nhầm sân người khác)
            $refundAmount = 0.0;
            $refundCreated = false;
            $bookingRow = null;
            if (!empty($m['booking_id'])) {
                $bStmt = $this->conn->prepare("SELECT id, total_price, payment_method, payment_status FROM bookings WHERE id = ? LIMIT 1");
                $bStmt->execute([(int)$m['booking_id']]);
                $bookingRow = $bStmt->fetch(PDO::FETCH_ASSOC);
                $this->conn->prepare("UPDATE bookings SET status = 'cancelled' WHERE id = ?")
                           ->execute([(int)$m['booking_id']]);
            } else {
                $bStmt = $this->conn->prepare("SELECT id, total_price, payment_method, payment_status FROM bookings WHERE pitch_id = ? AND booking_date = ? AND start_time = ? LIMIT 1");
                $bStmt->execute([$m['pitch_id'], $m['play_date'], $m['start_time']]);
                $bookingRow = $bStmt->fetch(PDO::FETCH_ASSOC);
                $this->conn->prepare("UPDATE bookings SET status = 'cancelled' WHERE pitch_id = ? AND booking_date = ? AND start_time = ?")
                           ->execute([$m['pitch_id'], $m['play_date'], $m['start_time']]);
            }

            // 4.5. Tự động tạo phiếu hoàn tiền cho nạn nhân nếu nạn nhân đã thanh toán 50% qua VietQR
            try {
                $vtStmt = $this->conn->prepare("SELECT payment_method, payment_status FROM " . $this->table_name . " WHERE user_id = ? AND play_date = ? AND start_time = ? ORDER BY id DESC LIMIT 1");
                $vtStmt->execute([$victimId, $m['play_date'], $m['start_time']]);
                $victimTicket = $vtStmt->fetch(PDO::FETCH_ASSOC);
                $victimPaidQr = ($victimTicket && ($victimTicket['payment_method'] ?? '') === 'vietqr' && ($victimTicket['payment_status'] ?? '') === 'paid');
                if ($victimPaidQr && $bookingRow && (float)$bookingRow['total_price'] > 0) {
                    $refundAmount = round((float)$bookingRow['total_price'] / 2, 0);
                    $this->conn->exec("CREATE TABLE IF NOT EXISTS refund_requests (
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

                    $chkRef = $this->conn->prepare("SELECT id FROM refund_requests WHERE user_id = ? AND match_id = ? LIMIT 1");
                    $chkRef->execute([$victimId, $matchId]);
                    if (!$chkRef->fetchColumn()) {
                        $vuStmt = $this->conn->prepare("SELECT bank_name, bank_account, bank_account_holder FROM users WHERE id = ? LIMIT 1");
                        $vuStmt->execute([$victimId]);
                        $vu = $vuStmt->fetch(PDO::FETCH_ASSOC) ?: [];
                        $refReason = "Hoàn 50% tiền VietQR do đối thủ bùng kèo (Trận #{$matchId} - {$m['pitch_name']})";
                        $this->conn->prepare("INSERT INTO refund_requests (user_id, booking_id, match_id, amount, reason, bank_name, bank_account, account_holder, status) VALUES (?, ?, ?, ?, ?, ?, ?, ?, 'pending')")
                                   ->execute([
                                       $victimId,
                                       $bookingRow['id'],
                                       $matchId,
                                       $refundAmount,
                                       $refReason,
                                       $vu['bank_name'] ?? '',
                                       $vu['bank_account'] ?? '',
                                       $vu['bank_account_holder'] ?? ''
                                   ]);
                        $refundCreated = true;
                    }
                }
            } catch (\Exception $e) {}

            // 5. Gửi thông báo tới người vi phạm và nạn nhân
            require_once __DIR__ . '/Notification.php';
            $notif = new Notification($this->conn);
            $notif->create(
                $violatorId,
                "🚫 [XÁC NHẬN BÙNG KÈO TỪ CHỦ SÂN] Bạn bị xử phạt No-Show",
                "Chủ sân {$m['pitch_name']} đã xác nhận bạn vắng mặt không đến sân. Hệ thống đã phạt trừ 30 điểm uy tín, trừ 50 Elo và tạm khóa tìm trận.",
                "index.php?action=smart_match"
            );
            $victimMsg = "Chủ sân {$m['pitch_name']} đã xác nhận đối thủ bùng kèo và xử phạt đối thủ. Bạn không bị ảnh hưởng điểm uy tín/Elo.";
            if ($refundCreated && $refundAmount > 0) {
                $victimMsg .= " Hệ thống đã tự động tạo phiếu hoàn tiền " . number_format($refundAmount, 0, ',', '.') . "đ gửi Admin xử lý hoàn trả cho bạn.";
            }
            $notif->create(
                $victimId,
                "🛡️ [CHỦ SÂN ĐÃ XÁC NHẬN BÙNG KÈO] Quyền lợi của bạn đã được bảo vệ",
                $victimMsg,
                "index.php?action=smart_match"
            );

            return ['success' => true, 'message_code' => 'noshow_confirmed'];
        } else {
            // Bác bỏ báo cáo
            $upM = "UPDATE matchmaking SET noshow_status = 'rejected' WHERE id = ?";
            $this->conn->prepare($upM)->execute([$matchId]);

            $upT = "UPDATE " . $this->table_name . " SET noshow_status = 'rejected' 
                    WHERE play_date = ? AND start_time = ? AND matched_pitch_id = ?";
            $this->conn->prepare($upT)->execute([$m['play_date'], $m['start_time'], $m['pitch_id']]);

            return ['success' => true, 'message_code' => 'noshow_rejected'];
        }
    }

    public function checkinPlayer($ticketId, $staffOrOwnerId = null) {
        $ticket = $this->getTicketById($ticketId);
        if (!$ticket) {
            return ['success' => false, 'message' => 'Không tìm thấy vé thi đấu.'];
        }

        // Cập nhật vé này đã check-in
        $this->conn->prepare("UPDATE " . $this->table_name . " SET is_checked_in = 1, checked_in_at = NOW(), payment_status = 'paid' WHERE id = ?")
                   ->execute([$ticketId]);

        // Cập nhật tương ứng trong bảng matchmaking
        $mStmt = $this->conn->prepare("SELECT * FROM matchmaking WHERE (user_id = ? AND opponent_id = ?) OR (user_id = ? AND opponent_id = ?) ORDER BY id DESC LIMIT 1");
        $mStmt->execute([$ticket['user_id'], $ticket['opp_user_id'], $ticket['opp_user_id'], $ticket['user_id']]);
        if ($m = $mStmt->fetch(PDO::FETCH_ASSOC)) {
            if ($ticket['user_id'] == $m['user_id']) {
                $this->conn->prepare("UPDATE matchmaking SET host_checkin = 1, host_checkin_time = NOW(), host_paid = 1 WHERE id = ?")->execute([$m['id']]);
            } else {
                $this->conn->prepare("UPDATE matchmaking SET guest_checkin = 1, guest_checkin_time = NOW(), guest_paid = 1 WHERE id = ?")->execute([$m['id']]);
            }
        }

        return ['success' => true, 'message' => 'Check-in thành công cho cơ thủ ' . $ticket['user_name']];
    }

    public function cancelTicket($ticketId, $userId) {
        $ticket = $this->getTicketById($ticketId);
        if (!$ticket || $ticket['user_id'] != $userId) {
            return false;
        }

        if ($ticket['status'] == 'waiting') {
            $query = "UPDATE " . $this->table_name . " SET status = 'cancelled' WHERE id = ?";
            return $this->conn->prepare($query)->execute([$ticketId]);
        }

        if ($ticket['status'] == 'matched') {
            // Trừ điểm uy tín khi hủy kèo đã khớp theo các mốc thời gian quy chuẩn Fair-Play
            require_once __DIR__ . '/Reputation.php';
            $repModel = new Reputation($this->conn);

            $matchTimestamp = strtotime($ticket['play_date'] . ' ' . $ticket['start_time']);
            $diffHours = ($matchTimestamp - time()) / 3600;

            if ($diffHours <= 1 && $diffHours >= 0) {
                // Hủy sát giờ (< 1 tiếng): phạt nặng -25 điểm uy tín
                $repModel->changeScore($userId, -25, "Hủy kèo sát giờ thi đấu (< 1 tiếng)", null, $ticketId);
            } elseif ($diffHours <= 2 && $diffHours > 1) {
                // Hủy cận giờ (1 - 2 tiếng): phạt -15 điểm uy tín
                $repModel->changeScore($userId, -15, "Hủy kèo cận giờ thi đấu (1 - 2 tiếng)", null, $ticketId);
            } else {
                // Hủy sớm (> 2 tiếng): phạt nhẹ -5 điểm uy tín
                $repModel->changeScore($userId, -5, "Hủy kèo sau khi đã khớp đối thủ (> 2 tiếng)", null, $ticketId);
            }

            // Người này hủy
            $query = "UPDATE " . $this->table_name . " SET status = 'cancelled' WHERE id = ?";
            $this->conn->prepare($query)->execute([$ticketId]);

            // Đối phương được đưa trở lại hàng chờ 'waiting' để tiếp tục tìm người khác
            if ($ticket['matched_ticket_id']) {
                $upOpp = "UPDATE " . $this->table_name . " 
                          SET status = 'waiting', matched_ticket_id = NULL, matched_pitch_id = NULL, 
                              user_confirmed = 0, matched_user_confirmed = 0, expires_at = NULL 
                          WHERE id = ?";
                $this->conn->prepare($upOpp)->execute([$ticket['matched_ticket_id']]);

                // Báo tin cho đối phương
                $msg = "⚠️ [THÔNG BÁO] Đối thủ vừa từ chối kèo đấu ngày " . date('d/m', strtotime($ticket['play_date'])) . ". Hệ thống đã tự động đưa bạn trở lại hàng chờ để tìm đối thủ mới!";
                $msgSql = "INSERT INTO messages (sender_id, receiver_id, content) VALUES (?, ?, ?)";
                $this->conn->prepare($msgSql)->execute([$userId, $ticket['opp_user_id'], $msg]);
            }
            return true;
        }

        return false;
    }

    public function getAvailablePitchesForMatch($ticketId) {
        $ticket = $this->getTicketById($ticketId);
        if (!$ticket) return [];

        require_once __DIR__ . '/Booking.php';
        $bookingModel = new Booking($this->conn);

        $query = "SELECT * FROM pitches WHERE status = 'active'";
        $stmt = $this->conn->prepare($query);
        $stmt->execute();
        $pitches = $stmt->fetchAll(PDO::FETCH_ASSOC);

        $hasUserGps = (!empty($ticket['user_lat']) && !empty($ticket['user_lng']));
        $hasOppGps = (!empty($ticket['opp_lat']) && !empty($ticket['opp_lng']));

        $available = [];
        foreach ($pitches as $p) {
            $overlapping = $bookingModel->getConfirmedOverlappingCount($p['id'], $ticket['play_date'], $ticket['start_time'], $ticket['end_time']);
            if ($overlapping < $p['quantity']) {
                $p['is_current'] = ($p['id'] == $ticket['matched_pitch_id']);
                
                $dUser = ($hasUserGps && !empty($p['latitude'])) ? self::calculateHaversineDistance($ticket['user_lat'], $ticket['user_lng'], $p['latitude'], $p['longitude']) : null;
                $dOpp = ($hasOppGps && !empty($p['latitude'])) ? self::calculateHaversineDistance($ticket['opp_lat'], $ticket['opp_lng'], $p['latitude'], $p['longitude']) : null;
                
                $p['dist_user'] = ($dUser !== null && $dUser < 900) ? round($dUser, 1) : null;
                $p['dist_opp'] = ($dOpp !== null && $dOpp < 900) ? round($dOpp, 1) : null;
                $p['dist_total'] = (($dUser !== null && $dUser < 900) ? $dUser : 10) + (($dOpp !== null && $dOpp < 900) ? $dOpp : 10);
                
                $available[] = $p;
            }
        }

        // Sắp xếp các sân theo tổng khoảng cách từ 2 người gần nhất lên trước
        usort($available, function($a, $b) {
            if ($a['is_current']) return -1;
            if ($b['is_current']) return 1;
            return ($a['dist_total'] <=> $b['dist_total']);
        });

        return $available;
    }

    public function proposeSwitchPitch($ticketId, $newPitchId, $userId) {
        $ticket = $this->getTicketById($ticketId);
        if (!$ticket || ($ticket['user_id'] != $userId && $ticket['opp_user_id'] != $userId)) {
            return ['success' => false, 'message' => 'Lệnh tìm trận không hợp lệ hoặc bạn không có quyền đổi sân.'];
        }

        if ($ticket['status'] != 'matched') {
            return ['success' => false, 'message' => 'Chỉ có thể đề xuất đổi sân khi trận đấu đang ở trạng thái chờ xác nhận.'];
        }

        if ($newPitchId == $ticket['matched_pitch_id']) {
            return ['success' => false, 'message' => 'Bạn đang chọn đúng sân hiện tại của trận đấu.'];
        }

        // Kiểm tra sân mới còn trống slot không
        require_once __DIR__ . '/Booking.php';
        $bookingModel = new Booking($this->conn);
        
        $pStmt = $this->conn->prepare("SELECT * FROM pitches WHERE id = ? AND status = 'active' LIMIT 1");
        $pStmt->execute([(int)$newPitchId]);
        $pitch = $pStmt->fetch(PDO::FETCH_ASSOC);

        if (!$pitch) {
            return ['success' => false, 'message' => 'Sân được chọn không tồn tại hoặc ngưng hoạt động.'];
        }

        $overlapping = $bookingModel->getConfirmedOverlappingCount($pitch['id'], $ticket['play_date'], $ticket['start_time'], $ticket['end_time']);
        if ($overlapping >= $pitch['quantity']) {
            return ['success' => false, 'message' => 'Sân này đã hết chỗ trong khung giờ được chọn! Vui lòng chọn sân khác.'];
        }

        // Cập nhật proposed_pitch_id và proposed_by_user_id cho cả 2 ticket
        $up = "UPDATE " . $this->table_name . " 
                SET proposed_pitch_id = ?, proposed_by_user_id = ? 
                WHERE id IN (?, ?)";
        $stmt = $this->conn->prepare($up);
        $stmt->execute([(int)$newPitchId, (int)$userId, $ticket['id'], $ticket['matched_ticket_id']]);

        // Gửi thông báo cho đối phương kèm đề xuất
        $otherUserId = ($ticket['user_id'] == $userId) ? $ticket['opp_user_id'] : $ticket['user_id'];
        $msg = "📌 [ĐỀ XUẤT ĐỔI SÂN] Đối thủ {$ticket['user_name']} vừa đề xuất đổi sân thi đấu sang '{$pitch['name']}' ({$pitch['location']} - " . number_format($pitch['price_per_hour'], 0, ',', '.') . "đ/h). Hãy vào trang Ghép Trận Thông Minh để duyệt đề xuất!";
        $msgSql = "INSERT INTO messages (sender_id, receiver_id, content) VALUES (?, ?, ?)";
        $this->conn->prepare($msgSql)->execute([$userId, $otherUserId, $msg]);

        return [
            'success' => true,
            'message' => 'Đã gửi đề xuất đổi sân sang: ' . $pitch['name'] . '. Đang chờ đối thủ đồng ý.',
            'pitch_name' => $pitch['name']
        ];
    }

    public function acceptSwitchPitch($ticketId, $userId) {
        $ticket = $this->getTicketById($ticketId);
        if (!$ticket || ($ticket['user_id'] != $userId && $ticket['opp_user_id'] != $userId)) {
            return ['success' => false, 'message' => 'Lệnh tìm trận không hợp lệ.'];
        }

        if (empty($ticket['proposed_pitch_id'])) {
            return ['success' => false, 'message' => 'Hiện không có đề xuất đổi sân nào cần duyệt.'];
        }

        if ($ticket['proposed_by_user_id'] == $userId) {
            return ['success' => false, 'message' => 'Bạn không thể tự duyệt đề xuất do chính mình tạo ra.'];
        }

        $newPitchId = (int)$ticket['proposed_pitch_id'];
        $pStmt = $this->conn->prepare("SELECT * FROM pitches WHERE id = ? LIMIT 1");
        $pStmt->execute([$newPitchId]);
        $pitch = $pStmt->fetch(PDO::FETCH_ASSOC);

        if (!$pitch) {
            return ['success' => false, 'message' => 'Sân đề xuất không tồn tại.'];
        }

        if (($pitch['status'] ?? '') === 'locked') {
            return ['success' => false, 'message' => 'Sân đề xuất hiện đang bảo trì hoặc tạm khóa.'];
        }

        // Kiểm tra sức chứa của sân mới trong khung giờ thi đấu
        require_once __DIR__ . '/Booking.php';
        $bookingModel = new Booking($this->conn);
        $overlappingCount = $bookingModel->getConfirmedOverlappingCount(
            $newPitchId,
            $ticket['play_date'],
            $ticket['start_time'],
            $ticket['end_time']
        );
        $courtQuantity = !empty($pitch['quantity']) ? (int)$pitch['quantity'] : 1;
        if ($overlappingCount >= $courtQuantity) {
            return ['success' => false, 'message' => 'Rất tiếc! Cụm sân đề xuất hiện đã kín lịch trong khung giờ này. Vui lòng chọn sân khác.'];
        }

        // Chính thức đổi sang sân mới cho cả 2 ticket, reset đề xuất và reset xác nhận 50%
        $up = "UPDATE " . $this->table_name . " 
                SET matched_pitch_id = ?, proposed_pitch_id = NULL, proposed_by_user_id = NULL,
                    user_confirmed = 0, matched_user_confirmed = 0 
                WHERE id IN (?, ?)";
        $stmt = $this->conn->prepare($up);
        $stmt->execute([$newPitchId, $ticket['id'], $ticket['matched_ticket_id']]);

        // Gửi thông báo đồng thuận cho cả hai bên
        $otherUserId = ($ticket['user_id'] == $userId) ? $ticket['opp_user_id'] : $ticket['user_id'];
        $msg = "🎉 [ĐỒNG THUẬN ĐỔI SÂN THÀNH CÔNG] Hai bên đã cùng đồng ý chuyển địa điểm thi đấu sang '{$pitch['name']}' ({$pitch['location']}). Vui lòng kiểm tra lại tiền sân chia đôi (50/50) và bấm Xác nhận!";
        $msgSql = "INSERT INTO messages (sender_id, receiver_id, content) VALUES (?, ?, ?)";
        $this->conn->prepare($msgSql)->execute([$userId, $otherUserId, $msg]);
        $this->conn->prepare($msgSql)->execute([$otherUserId, $userId, $msg]);

        return [
            'success' => true,
            'message' => 'Đã đồng ý chuyển sang sân: ' . $pitch['name'],
            'pitch_name' => $pitch['name']
        ];
    }

    public function rejectSwitchPitch($ticketId, $userId) {
        $ticket = $this->getTicketById($ticketId);
        if (!$ticket || ($ticket['user_id'] != $userId && $ticket['opp_user_id'] != $userId)) {
            return ['success' => false, 'message' => 'Lệnh tìm trận không hợp lệ.'];
        }

        $proposerId = $ticket['proposed_by_user_id'] ?: (($ticket['user_id'] == $userId) ? $ticket['opp_user_id'] : $ticket['user_id']);

        $up = "UPDATE " . $this->table_name . " 
                SET proposed_pitch_id = NULL, proposed_by_user_id = NULL 
                WHERE id IN (?, ?)";
        $stmt = $this->conn->prepare($up);
        $stmt->execute([$ticket['id'], $ticket['matched_ticket_id']]);

        // Gửi thông báo từ chối cho người đề xuất
        $msg = "ℹ️ [TỪ CHỐI ĐỔI SÂN] Đối thủ của bạn muốn giữ nguyên sân thi đấu ban đầu ({$ticket['pitch_name']}). Hai bên tiếp tục chuẩn bị cho trận đấu tại đây.";
        $msgSql = "INSERT INTO messages (sender_id, receiver_id, content) VALUES (?, ?, ?)";
        $this->conn->prepare($msgSql)->execute([$userId, $proposerId, $msg]);

        return [
            'success' => true,
            'message' => 'Đã từ chối đề xuất đổi sân. Trận đấu tiếp tục giữ sân ban đầu.'
        ];
    }

    public function switchMatchPitch($ticketId, $newPitchId, $userId) {
        return $this->proposeSwitchPitch($ticketId, $newPitchId, $userId);
    }

    public function getNearbyWaitingTickets($currentUserId, $userLat = null, $userLng = null, $radiusKm = 10, $limit = 3) {
        $currentUserId = (int)$currentUserId;
        if ($currentUserId <= 0) {
            return [];
        }

        if ($userLat === null || $userLng === null) {
            $uStmt = $this->conn->prepare("SELECT latitude, longitude, district FROM users WHERE id = ?");
            $uStmt->execute([$currentUserId]);
            $uData = $uStmt->fetch(PDO::FETCH_ASSOC);
            if ($uData) {
                $userLat = !empty($uData['latitude']) ? (float)$uData['latitude'] : 10.7769;
                $userLng = !empty($uData['longitude']) ? (float)$uData['longitude'] : 106.7009;
                $userDistrict = $uData['district'] ?? 'Bình Thạnh';
            } else {
                $userLat = 10.7769;
                $userLng = 106.7009;
                $userDistrict = 'Bình Thạnh';
            }
        }

        $nowDate = date('Y-m-d');
        $nowTime = date('H:i:s');
        $sql = "SELECT t.*, u.name as user_name, u.avatar_url, u.latitude as user_profile_lat, u.longitude as user_profile_lng,
                       p.name as pitch_name, p.location as pitch_location
                FROM " . $this->table_name . " t
                INNER JOIN users u ON t.user_id = u.id
                LEFT JOIN pitches p ON t.specified_pitch_id = p.id
                WHERE t.status = 'waiting'
                  AND t.user_id != :uid
                  AND (t.play_date > :now_date OR (t.play_date = :now_date2 AND t.end_time > :now_time))
                  AND (t.expires_at IS NULL OR t.expires_at >= NOW())
                ORDER BY t.play_date ASC, t.start_time ASC";

        $stmt = $this->conn->prepare($sql);
        $stmt->execute([
            ':uid' => $currentUserId,
            ':now_date' => $nowDate,
            ':now_date2' => $nowDate,
            ':now_time' => $nowTime
        ]);
        $tickets = $stmt->fetchAll(PDO::FETCH_ASSOC);

        $inviteStmt = $this->conn->prepare("SELECT target_ticket_id FROM radar_invites WHERE sender_user_id = ? AND status IN ('pending', 'rejected') AND created_at >= DATE_SUB(NOW(), INTERVAL 2 HOUR)");
        $inviteStmt->execute([$currentUserId]);
        $sentInviteTicketIds = $inviteStmt->fetchAll(PDO::FETCH_COLUMN);
        $sentMap = array_flip($sentInviteTicketIds ?: []);

        require_once __DIR__ . '/Ranking.php';
        $ranking = new Ranking($this->conn);
        $currentUserElo = $ranking->getSeasonPoints($currentUserId, Ranking::getCurrentSeason());
        if ($currentUserElo <= 0) {
            $currentUserElo = Ranking::DEFAULT_ELO;
        }

        $candidates = [];
        foreach ($tickets as $t) {
            $tId = (int)$t['id'];
            if (isset($sentMap[$tId])) {
                continue;
            }

            if (abs($currentUserElo - (int)$t['elo_points']) > self::MAX_ELO_DIFF) {
                continue;
            }

            $targetLat = !empty($t['user_lat']) ? (float)$t['user_lat'] : (!empty($t['user_profile_lat']) ? (float)$t['user_profile_lat'] : null);
            $targetLng = !empty($t['user_lng']) ? (float)$t['user_lng'] : (!empty($t['user_profile_lng']) ? (float)$t['user_profile_lng'] : null);

            if ($targetLat !== null && $targetLng !== null && $userLat !== null && $userLng !== null) {
                $dist = self::calculateHaversineDistance($userLat, $userLng, $targetLat, $targetLng);
                if ($dist > self::MAX_MATCH_DISTANCE_KM) {
                    continue;
                }
            } else {
                $dist = ($t['district'] === ($userDistrict ?? '')) ? 2.5 : 6.0;
            }

            if ($dist > (float)$radiusKm) {
                continue;
            }

            $formattedDate = ($t['play_date'] === $nowDate) ? 'Hôm nay (' . date('d/m', strtotime($t['play_date'])) . ')' : date('d/m/Y', strtotime($t['play_date']));
            $formattedTime = substr($t['start_time'], 0, 5) . ' - ' . substr($t['end_time'], 0, 5);

            $candidates[] = [
                'ticket_id' => $tId,
                'user_id' => (int)$t['user_id'],
                'user_name' => $t['user_name'],
                'avatar_url' => !empty($t['avatar_url']) ? $t['avatar_url'] : 'https://ui-avatars.com/api/?name=' . urlencode($t['user_name']) . '&background=1e293b&color=d8ff3e',
                'elo_points' => (int)$t['elo_points'],
                'rank_name' => $t['rank_name'] ?: 'Đồng I',
                'district' => $t['district'],
                'distance_km' => round($dist, 1),
                'play_date' => $t['play_date'],
                'formatted_date' => $formattedDate,
                'formatted_time' => $formattedTime,
                'format' => $t['format'],
                'pitch_name' => $t['pitch_name'] ?: ($t['has_pitch'] ? 'Sân đã chọn sẵn' : 'Nhờ hệ thống tìm sân hộ'),
                'note' => $t['note']
            ];
        }

        usort($candidates, function($a, $b) {
            return $a['distance_km'] <=> $b['distance_km'];
        });

        return array_slice($candidates, 0, (int)$limit);
    }

    public function getPendingIncomingInvite($currentUserId) {
        $currentUserId = (int)$currentUserId;
        if ($currentUserId <= 0) {
            return null;
        }

        $sql = "SELECT ri.id as invite_id, ri.sender_user_id, ri.sender_ticket_id, ri.target_ticket_id, ri.created_at,
                       mt.play_date, mt.start_time, mt.end_time, mt.format, mt.district,
                       u.name as sender_name, u.avatar_url as sender_avatar, u.latitude as sender_lat, u.longitude as sender_lng,
                       me.latitude as my_lat, me.longitude as my_lng
                FROM radar_invites ri
                JOIN match_tickets mt ON ri.target_ticket_id = mt.id
                JOIN users u ON ri.sender_user_id = u.id
                JOIN users me ON me.id = :my_id
                WHERE ri.target_user_id = :my_id2
                  AND ri.status = 'pending'
                  AND mt.status = 'waiting'
                  AND ri.created_at >= DATE_SUB(NOW(), INTERVAL 30 MINUTE)
                ORDER BY ri.id DESC LIMIT 1";

        $stmt = $this->conn->prepare($sql);
        $stmt->execute([':my_id' => $currentUserId, ':my_id2' => $currentUserId]);
        $inv = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$inv) {
            return null;
        }

        $dist = 2.0;
        if (!empty($inv['sender_lat']) && !empty($inv['sender_lng']) && !empty($inv['my_lat']) && !empty($inv['my_lng'])) {
            $dist = round(self::calculateHaversineDistance($inv['my_lat'], $inv['my_lng'], $inv['sender_lat'], $inv['sender_lng']), 1);
        }

        require_once __DIR__ . '/Ranking.php';
        $ranking = new Ranking($this->conn);
        $senderElo = $ranking->getSeasonPoints($inv['sender_user_id'], Ranking::getCurrentSeason());
        if ($senderElo <= 0) $senderElo = Ranking::DEFAULT_ELO;
        $senderRank = $ranking->getRankName($senderElo);

        $nowDate = date('Y-m-d');
        $formattedDate = ($inv['play_date'] === $nowDate) ? 'Hôm nay (' . date('d/m', strtotime($inv['play_date'])) . ')' : date('d/m/Y', strtotime($inv['play_date']));
        $formattedTime = substr($inv['start_time'], 0, 5) . ' - ' . substr($inv['end_time'], 0, 5);

        return [
            'invite_id' => (int)$inv['invite_id'],
            'sender_user_id' => (int)$inv['sender_user_id'],
            'sender_name' => $inv['sender_name'],
            'sender_avatar' => !empty($inv['sender_avatar']) ? $inv['sender_avatar'] : 'https://ui-avatars.com/api/?name=' . urlencode($inv['sender_name']) . '&background=1e293b&color=d8ff3e',
            'sender_elo' => $senderElo,
            'sender_rank' => $senderRank,
            'distance_km' => $dist,
            'play_date' => $inv['play_date'],
            'formatted_date' => $formattedDate,
            'formatted_time' => $formattedTime,
            'format' => $inv['format'],
            'target_ticket_id' => (int)$inv['target_ticket_id'],
            'sender_ticket_id' => (int)$inv['sender_ticket_id']
        ];
    }

    public function sendDirectNearbyInvite($senderUserId, $targetTicketId) {
        $senderUserId = (int)$senderUserId;
        $targetTicketId = (int)$targetTicketId;

        if ($senderUserId <= 0 || $targetTicketId <= 0) {
            return ['success' => false, 'message' => 'Thông tin yêu cầu không hợp lệ.'];
        }

        $targetTicket = $this->getTicketById($targetTicketId);
        if (!$targetTicket || $targetTicket['status'] !== 'waiting') {
            return ['success' => false, 'message' => 'Lệnh tìm trận này đã được ghép hoặc không còn khả dụng.'];
        }

        if ((int)$targetTicket['user_id'] === $senderUserId) {
            return ['success' => false, 'message' => 'Bạn không thể tự rủ chính mình.'];
        }

        $targetUserId = (int)$targetTicket['user_id'];

        require_once __DIR__ . '/Reputation.php';
        $repModel = new Reputation($this->conn);
        $rep = $repModel->getUserReputation($senderUserId);
        if (!$rep['can_matchmake']) {
            return ['success' => false, 'message' => $rep['lock_reason']];
        }

        $uStmt = $this->conn->prepare("SELECT id, name, latitude, longitude, district FROM users WHERE id = ?");
        $uStmt->execute([$senderUserId]);
        $senderUser = $uStmt->fetch(PDO::FETCH_ASSOC);
        if (!$senderUser) {
            return ['success' => false, 'message' => 'Người dùng không tồn tại.'];
        }

        // Kiểm tra 2 ràng buộc cứng: chênh lệch Elo <= 200 và khoảng cách GPS <= 10 km (nếu cả hai có GPS)
        require_once __DIR__ . '/Ranking.php';
        $ranking = new Ranking($this->conn);
        $senderElo = $ranking->getSeasonPoints($senderUserId, Ranking::getCurrentSeason());
        if ($senderElo <= 0) {
            $senderElo = Ranking::DEFAULT_ELO;
        }
        if (abs($senderElo - (int)$targetTicket['elo_points']) > self::MAX_ELO_DIFF) {
            return ['success' => false, 'message' => 'Không thể gửi lời mời: chênh lệch Elo vượt quá ' . self::MAX_ELO_DIFF . ' điểm.'];
        }
        if (!empty($senderUser['latitude']) && !empty($senderUser['longitude']) && !empty($targetTicket['user_lat']) && !empty($targetTicket['user_lng'])) {
            $hardDist = self::calculateHaversineDistance($senderUser['latitude'], $senderUser['longitude'], $targetTicket['user_lat'], $targetTicket['user_lng']);
            if ($hardDist > self::MAX_MATCH_DISTANCE_KM) {
                return ['success' => false, 'message' => 'Không thể gửi lời mời: khoảng cách giữa hai người vượt quá ' . self::MAX_MATCH_DISTANCE_KM . ' km.'];
            }
        }

        $tCheck = $this->conn->prepare("SELECT id FROM " . $this->table_name . " 
                                        WHERE user_id = ? AND status = 'waiting' AND play_date = ? LIMIT 1");
        $tCheck->execute([$senderUserId, $targetTicket['play_date']]);
        $existingTicket = $tCheck->fetch(PDO::FETCH_ASSOC);

        $senderTicketId = null;
        if ($existingTicket) {
            $senderTicketId = (int)$existingTicket['id'];
        } else {
            $newTicketRes = $this->createTicket([
                'user_id' => $senderUserId,
                'play_date' => $targetTicket['play_date'],
                'start_time' => $targetTicket['start_time'],
                'end_time' => $targetTicket['end_time'],
                'format' => $targetTicket['format'],
                'district' => !empty($senderUser['district']) ? $senderUser['district'] : $targetTicket['district'],
                'user_lat' => !empty($senderUser['latitude']) ? $senderUser['latitude'] : null,
                'user_lng' => !empty($senderUser['longitude']) ? $senderUser['longitude'] : null,
                'radius_km' => 10.00,
                'has_pitch' => 0,
                'specified_pitch_id' => null,
                'note' => 'Ghép kèo qua Radar Lân Cận'
            ], true);
            if (!empty($newTicketRes['success']) && !empty($newTicketRes['ticket_id'])) {
                $senderTicketId = (int)$newTicketRes['ticket_id'];
            }
        }

        $chkInv = $this->conn->prepare("SELECT id FROM radar_invites WHERE sender_user_id = ? AND target_ticket_id = ? AND status = 'pending' LIMIT 1");
        $chkInv->execute([$senderUserId, $targetTicketId]);
        if ($chkInv->fetch()) {
            return ['success' => true, 'message' => 'Bạn đã gửi lời mời đến người chơi này rồi. Đang chờ phản hồi!'];
        }

        $ins = $this->conn->prepare("INSERT INTO radar_invites (sender_user_id, sender_ticket_id, target_user_id, target_ticket_id, status)
                                     VALUES (?, ?, ?, ?, 'pending')");
        $ins->execute([$senderUserId, $senderTicketId, $targetUserId, $targetTicketId]);
        $inviteId = $this->conn->lastInsertId();

        $dist = 2.0;
        if (!empty($senderUser['latitude']) && !empty($senderUser['longitude']) && !empty($targetTicket['user_lat']) && !empty($targetTicket['user_lng'])) {
            $dist = round(self::calculateHaversineDistance($senderUser['latitude'], $senderUser['longitude'], $targetTicket['user_lat'], $targetTicket['user_lng']), 1);
        }

        require_once __DIR__ . '/Ranking.php';
        $ranking = new Ranking($this->conn);
        $senderElo = $ranking->getSeasonPoints($senderUserId, Ranking::getCurrentSeason());
        if ($senderElo <= 0) $senderElo = Ranking::DEFAULT_ELO;
        $senderRank = $ranking->getRankName($senderElo);

        $dateStr = date('d/m', strtotime($targetTicket['play_date']));
        $timeStr = substr($targetTicket['start_time'], 0, 5) . ' - ' . substr($targetTicket['end_time'], 0, 5);

        require_once __DIR__ . '/Notification.php';
        $notifModel = new Notification($this->conn);
        $notifTitle = "RADAR BẮT CẶP: Có người muốn ghép kèo cùng bạn!";
        $notifContent = "{$senderUser['name']} (cách bạn ~{$dist} km, Rank {$senderRank}) vừa gửi lời mời rủ bạn bắt cặp đấu lúc {$timeStr} ngày {$dateStr}.";
        $notifLink = "index.php?action=smart_match";
        $notifModel->create($targetUserId, $notifTitle, $notifContent, $notifLink);

        $chatContent = "[LỜI MỜI BẮT CẶP TỪ RADAR] Xin chào! Tôi ở cách bạn khoảng {$dist} km muốn rủ bạn bắt cặp đấu trận cầu lông vào lúc {$timeStr} ngày {$dateStr}. Hãy bấm Đồng Ý trên Radar hoặc trang Ghép Kèo nhé!";
        $msgSql = "INSERT INTO messages (sender_id, receiver_id, content) VALUES (?, ?, ?)";
        $this->conn->prepare($msgSql)->execute([$senderUserId, $targetUserId, $chatContent]);

        return [
            'success' => true,
            'message' => 'Đã gửi lời mời bắt cặp tới ' . $targetTicket['user_name'] . ' thành công!',
            'invite_id' => $inviteId
        ];
    }

    public function respondNearbyInvite($inviteId, $userId, $action) {
        $inviteId = (int)$inviteId;
        $userId = (int)$userId;

        $stmt = $this->conn->prepare("SELECT * FROM radar_invites WHERE id = ? AND target_user_id = ? AND status = 'pending' LIMIT 1");
        $stmt->execute([$inviteId, $userId]);
        $inv = $stmt->fetch(PDO::FETCH_ASSOC);

        if (!$inv) {
            return ['success' => false, 'message' => 'Lời mời không tồn tại hoặc đã được xử lý.'];
        }

        if ($action === 'reject') {
            $up = $this->conn->prepare("UPDATE radar_invites SET status = 'rejected' WHERE id = ?");
            $up->execute([$inviteId]);
            return ['success' => true, 'message' => 'Đã từ chối lời mời bắt cặp.'];
        }

        if ($action === 'accept') {
            $targetTicketId = (int)$inv['target_ticket_id'];
            $senderTicketId = (int)$inv['sender_ticket_id'];

            if (!$senderTicketId) {
                $tCheck = $this->conn->prepare("SELECT id FROM " . $this->table_name . " WHERE user_id = ? AND status = 'waiting' ORDER BY id DESC LIMIT 1");
                $tCheck->execute([$inv['sender_user_id']]);
                $sRow = $tCheck->fetch(PDO::FETCH_ASSOC);
                if ($sRow) {
                    $senderTicketId = (int)$sRow['id'];
                }
            }

            if (!$senderTicketId) {
                return ['success' => false, 'message' => 'Lệnh tìm trận của đối thủ không còn khả dụng.'];
            }

            $res = $this->pairTwoTickets($targetTicketId, $senderTicketId);
            if ($res['success']) {
                $up = $this->conn->prepare("UPDATE radar_invites SET status = 'accepted' WHERE id = ?");
                $up->execute([$inviteId]);
                return [
                    'success' => true,
                    'message' => 'Bắt cặp thành công! Đang chuyển vào phòng xác nhận kèo 50/50...',
                    'ticket_id' => $targetTicketId
                ];
            } else {
                return $res;
            }
        }

        return ['success' => false, 'message' => 'Hành động không hợp lệ.'];
    }

    public function pairTwoTickets($ticketId1, $ticketId2) {
        $t1 = $this->getTicketById($ticketId1);
        $t2 = $this->getTicketById($ticketId2);

        if (!$t1 || !$t2) {
            return ['success' => false, 'message' => 'Không tìm thấy thông tin lệnh tìm trận.'];
        }

        if ($t1['status'] !== 'waiting' || $t2['status'] !== 'waiting') {
            return ['success' => false, 'message' => 'Một trong hai lệnh tìm trận đã được ghép hoặc đã hủy.'];
        }

        // Kiểm tra 2 ràng buộc cứng: chênh lệch Elo <= 200 và khoảng cách GPS <= 10 km (nếu cả hai có GPS)
        if (abs((int)$t1['elo_points'] - (int)$t2['elo_points']) > self::MAX_ELO_DIFF) {
            return ['success' => false, 'message' => 'Không thể ghép trận: chênh lệch Elo vượt quá ' . self::MAX_ELO_DIFF . ' điểm.'];
        }
        if (!empty($t1['user_lat']) && !empty($t1['user_lng']) && !empty($t2['user_lat']) && !empty($t2['user_lng'])) {
            $pairDist = self::calculateHaversineDistance($t1['user_lat'], $t1['user_lng'], $t2['user_lat'], $t2['user_lng']);
            if ($pairDist > self::MAX_MATCH_DISTANCE_KM) {
                return ['success' => false, 'message' => 'Không thể ghép trận: khoảng cách giữa hai người vượt quá ' . self::MAX_MATCH_DISTANCE_KM . ' km.'];
            }
        }

        $matchStart = max($t1['start_time'], $t2['start_time']);
        $matchEnd = min($t1['end_time'], $t2['end_time']);
        $duration = (strtotime($matchEnd) - strtotime($matchStart)) / 3600;
        if ($duration < 1) {
            $matchStart = $t1['start_time'];
            $matchEnd = $t1['end_time'];
        }

        require_once __DIR__ . '/Booking.php';
        $bookingModel = new Booking($this->conn);
        $selectedPitch = null;

        $specifiedPitchId = !empty($t1['specified_pitch_id']) ? $t1['specified_pitch_id'] : (!empty($t2['specified_pitch_id']) ? $t2['specified_pitch_id'] : null);
        if ($specifiedPitchId) {
            $pStmt = $this->conn->prepare("SELECT * FROM pitches WHERE id = ? AND status = 'active' LIMIT 1");
            $pStmt->execute([$specifiedPitchId]);
            $sp = $pStmt->fetch(PDO::FETCH_ASSOC);
            if ($sp) {
                $overlapping = $bookingModel->getConfirmedOverlappingCount($sp['id'], $t1['play_date'], $matchStart, $matchEnd);
                if ($overlapping < $sp['quantity']) {
                    $selectedPitch = $sp;
                }
            }
        }

        if (!$selectedPitch) {
            $pStmt = $this->conn->prepare("SELECT * FROM pitches WHERE status = 'active'");
            $pStmt->execute();
            $pitches = $pStmt->fetchAll(PDO::FETCH_ASSOC);

            $hasGps1 = (!empty($t1['user_lat']) && !empty($t1['user_lng']));
            $hasGps2 = (!empty($t2['user_lat']) && !empty($t2['user_lng']));

            usort($pitches, function($p1, $p2) use ($t1, $t2, $hasGps1, $hasGps2) {
                if ($hasGps1 || $hasGps2) {
                    $d1_1 = $hasGps1 ? self::calculateHaversineDistance($t1['user_lat'], $t1['user_lng'], $p1['latitude'], $p1['longitude']) : 0;
                    $d1_2 = $hasGps2 ? self::calculateHaversineDistance($t2['user_lat'], $t2['user_lng'], $p1['latitude'], $p1['longitude']) : 0;
                    $d2_1 = $hasGps1 ? self::calculateHaversineDistance($t1['user_lat'], $t1['user_lng'], $p2['latitude'], $p2['longitude']) : 0;
                    $d2_2 = $hasGps2 ? self::calculateHaversineDistance($t2['user_lat'], $t2['user_lng'], $p2['latitude'], $p2['longitude']) : 0;
                    return ($d1_1 + $d1_2) <=> ($d2_1 + $d2_2);
                }
                return 0;
            });

            foreach ($pitches as $p) {
                $overlapping = $bookingModel->getConfirmedOverlappingCount($p['id'], $t1['play_date'], $matchStart, $matchEnd);
                if ($overlapping < $p['quantity']) {
                    $selectedPitch = $p;
                    break;
                }
            }
        }

        if (!$selectedPitch) {
            return ['success' => false, 'message' => 'Không còn cụm sân nào trống trong khung giờ này.'];
        }

        $expiresAt = date('Y-m-d H:i:s', strtotime('+15 minutes'));

        $up1 = "UPDATE " . $this->table_name . " 
                SET status = 'matched', matched_ticket_id = ?, matched_pitch_id = ?, 
                    start_time = ?, end_time = ?, expires_at = ?,
                    user_confirmed = 0, matched_user_confirmed = 0
                WHERE id = ?";
        $this->conn->prepare($up1)->execute([$t2['id'], $selectedPitch['id'], $matchStart, $matchEnd, $expiresAt, $t1['id']]);

        $up2 = "UPDATE " . $this->table_name . " 
                SET status = 'matched', matched_ticket_id = ?, matched_pitch_id = ?, 
                    start_time = ?, end_time = ?, expires_at = ?,
                    user_confirmed = 0, matched_user_confirmed = 0
                WHERE id = ?";
        $this->conn->prepare($up2)->execute([$t1['id'], $selectedPitch['id'], $matchStart, $matchEnd, $expiresAt, $t2['id']]);

        $msgContent = "[THÔNG BÁO GHÉP TRẬN THÀNH CÔNG] Hai bạn đã được ghép kèo thi đấu vào ngày " . date('d/m', strtotime($t1['play_date'])) . " lúc " . substr($matchStart, 0, 5) . " tại " . $selectedPitch['name'] . ". Vui lòng vào trang Ghép Trận Thông Minh để xác nhận kèo chia đôi (50/50)!";
        $msgSql = "INSERT INTO messages (sender_id, receiver_id, content) VALUES (?, ?, ?)";
        $this->conn->prepare($msgSql)->execute([$t1['user_id'], $t2['user_id'], $msgContent]);
        $this->conn->prepare($msgSql)->execute([$t2['user_id'], $t1['user_id'], $msgContent]);

        require_once __DIR__ . '/Notification.php';
        $notifModel = new Notification($this->conn);
        $notifTitle = "BẮT CẶP THÀNH CÔNG: Phòng ghép kèo đã sẵn sàng!";
        $notifLink = "index.php?action=smart_match";
        $notifModel->create($t1['user_id'], $notifTitle, $msgContent, $notifLink);
        $notifModel->create($t2['user_id'], $notifTitle, $msgContent, $notifLink);

        return [
            'success' => true,
            'message' => 'Ghép kèo thành công!',
            'pitch_name' => $selectedPitch['name'],
            'pitch_id' => $selectedPitch['id']
        ];
    }
}
?>
