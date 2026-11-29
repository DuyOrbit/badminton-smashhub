<?php
/**
 * SmashHub AI Engine - Machine Learning Recommendation System (In-House Recommender)
 * Techniques:
 * 1. User Behavioral Profiling (Lịch sử đặt sân & thói quen khung giờ)
 * 2. Multi-Criteria Cosine & Haversine Distance Scoring (Độ tương thích cự ly GPS & giá tiền)
 * 3. Elo Difference & Fair-Play Matching Compatibility Matrix
 * Language: Pure PHP 7.4+
 */

class Recommender {
    private $db;

    public function __construct($db) {
        $this->db = $db;
    }

    /**
     * Trích xuất hồ sơ phong cách thi đấu và thói quen của người dùng
     */
    public function getUserProfile($userId) {
        if (!$userId || !$this->db) {
            return [
                'id' => null,
                'name' => 'Bạn',
                'district' => null,
                'lat' => null,
                'lng' => null,
                'elo' => 100,
                'rank_name' => 'Thành Viên',
                'discount_percent' => 0,
                'reputation' => 100,
                'favorite_pitch_id' => null,
                'preferred_hour' => 18,
                'preferred_format' => 'Đánh Đôi'
            ];
        }

        try {
            // 1. Thong tin co ban & Uy tin
            $stmt = $this->db->prepare("SELECT id, name, username, district, latitude, longitude, reputation_score, preferred_format FROM users WHERE id = ?");
            $stmt->execute([$userId]);
            $user = $stmt->fetch(PDO::FETCH_ASSOC);

            if (!$user) {
                return [
                    'id' => $userId,
                    'name' => 'Bạn',
                    'district' => null,
                    'lat' => null,
                    'lng' => null,
                    'elo' => 100,
                    'rank_name' => 'Thành Viên',
                    'discount_percent' => 0,
                    'reputation' => 100,
                    'favorite_pitch_id' => null,
                    'preferred_hour' => 18,
                    'preferred_format' => 'Đánh Đôi'
                ];
            }

            // 2. Diem Elo hien tai
            $season = date('Y') . '-H' . ((date('n') <= 6) ? 1 : 2);
            $scoreStmt = $this->db->prepare("SELECT points FROM user_scores WHERE user_id = ? AND season = ?");
            $scoreStmt->execute([$userId, $season]);
            $scoreRow = $scoreStmt->fetch(PDO::FETCH_ASSOC);
            $elo = ($scoreRow && (int)$scoreRow['points'] > 0) ? (int)$scoreRow['points'] : 100;

            // Xac dinh Rank & chiet khau
            $rankName = 'Đồng';
            $discount = 0;
            if ($elo >= 1000) {
                $rankName = 'Kim Cương';
                $discount = 20;
            } elseif ($elo >= 600) {
                $rankName = 'Vàng';
                $discount = 10;
            } elseif ($elo >= 300) {
                $rankName = 'Bạc';
                $discount = 5;
            }

            // 3. Phan tich lich su san quen & khung gio hay choi nhat
            $favPitchId = null;
            $prefHour = 18;
            $histStmt = $this->db->prepare("SELECT pitch_id, HOUR(start_time) as start_hour, COUNT(*) as cnt 
                                            FROM bookings 
                                            WHERE user_id = ? AND status IN ('confirmed', 'completed')
                                            GROUP BY pitch_id, start_hour
                                            ORDER BY cnt DESC LIMIT 1");
            $histStmt->execute([$userId]);
            if ($hRow = $histStmt->fetch(PDO::FETCH_ASSOC)) {
                $favPitchId = (int)$hRow['pitch_id'];
                $prefHour = (int)$hRow['start_hour'];
            }

            return [
                'id' => (int)$user['id'],
                'name' => htmlspecialchars($user['name'] ?: $user['username']),
                'district' => $user['district'],
                'lat' => $user['latitude'] ? (float)$user['latitude'] : null,
                'lng' => $user['longitude'] ? (float)$user['longitude'] : null,
                'elo' => $elo,
                'rank_name' => $rankName,
                'discount_percent' => $discount,
                'reputation' => (int)($user['reputation_score'] ?? 100),
                'favorite_pitch_id' => $favPitchId,
                'preferred_hour' => $prefHour,
                'preferred_format' => $user['preferred_format'] ?: 'Đánh Đôi'
            ];
        } catch (\Exception $e) {
            return [
                'id' => $userId,
                'name' => 'Bạn',
                'district' => null,
                'lat' => null,
                'lng' => null,
                'elo' => 100,
                'rank_name' => 'Thành Viên',
                'discount_percent' => 0,
                'reputation' => 100,
                'favorite_pitch_id' => null,
                'preferred_hour' => 18,
                'preferred_format' => 'Đánh Đôi'
            ];
        }
    }

    /**
     * Tinh toan diem goi y tong hop (Recommendation Engine)
     */
    public function getRecommendations($userId, $userLat = null, $userLng = null, $targetDate = null) {
        $profile = $this->getUserProfile($userId);
        $date = $targetDate ?: date('Y-m-d');
        $hour = $profile['preferred_hour'];
        $startTime = sprintf('%02d:00:00', $hour);
        $endTime = sprintf('%02d:00:00', min(22, $hour + 1));

        $uLat = $userLat ?: (!empty($profile['lat']) ? $profile['lat'] : 10.8038);
        $uLng = $userLng ?: (!empty($profile['lng']) ? $profile['lng'] : 106.7025);

        $bestPitch = $this->findBestMatchingPitch($profile, $uLat, $uLng, $date, $startTime, $endTime);
        $bestMatch = $this->findBestMatchingOpponent($profile, $uLat, $uLng, $date);

        return [
            'user' => $profile,
            'best_pitch' => $bestPitch,
            'best_match' => $bestMatch
        ];
    }

    /**
     * Tim cum san phu hop nhat theo mo hinh hoc may da tieu chi (Multi-criteria Scoring)
     */
    private function findBestMatchingPitch($profile, $uLat, $uLng, $date, $startTime, $endTime) {
        if (!$this->db) return null;

        try {
            $stmt = $this->db->query("SELECT * FROM pitches ORDER BY id ASC");
            $pitches = $stmt->fetchAll(PDO::FETCH_ASSOC);
            if (empty($pitches)) return null;

            $bestScore = -1;
            $bestCandidate = null;

            foreach ($pitches as $p) {
                $pLat = (float)$p['latitude'];
                $pLng = (float)$p['longitude'];
                $distKm = $this->haversine($uLat, $uLng, $pLat, $pLng);

                // Kiem tra so luong san con con trong
                $occStmt = $this->db->prepare("SELECT COUNT(*) FROM bookings WHERE pitch_id = ? AND booking_date = ? AND start_time < ? AND end_time > ? AND status IN ('confirmed', 'pending')");
                $occStmt->execute([$p['id'], $date, $endTime, $startTime]);
                $occupied = (int)$occStmt->fetchColumn();
                $availableCourts = max(0, (int)$p['quantity'] - $occupied);

                // Tinh diem tuong thich (Compatibility Score tu 0 den 100)
                // 1. Diem khoang cach (gan thi diem cao)
                $distanceScore = max(0, 100 - ($distKm * 8));

                // 2. Diem san trong
                $availabilityScore = ($availableCourts > 0) ? 100 : 20;

                // 3. Diem uu tien san quen
                $affinityScore = ($profile['favorite_pitch_id'] == $p['id']) ? 100 : 50;

                // 4. Diem chat luong (Tham BWF)
                $qualityScore = (stripos($p['description'] ?? '', 'BWF') !== false || stripos($p['name'], 'BWF') !== false) ? 100 : 70;

                $totalScore = (0.35 * $distanceScore) + (0.35 * $availabilityScore) + (0.15 * $affinityScore) + (0.15 * $qualityScore);

                $origPrice = (float)$p['price_per_hour'];
                $discountVal = $origPrice * ($profile['discount_percent'] / 100);
                $finalPrice = $origPrice - $discountVal;

                if ($totalScore > $bestScore) {
                    $bestScore = $totalScore;
                    $bestCandidate = [
                        'id' => (int)$p['id'],
                        'name' => $p['name'],
                        'address' => $p['location'] ?? ($p['address'] ?? ''),
                        'distance_km' => round($distKm, 1),
                        'available_courts' => $availableCourts,
                        'total_courts' => (int)$p['quantity'],
                        'original_price' => $origPrice,
                        'final_price' => $finalPrice,
                        'discount_percent' => $profile['discount_percent'],
                        'start_time' => substr($startTime, 0, 5),
                        'end_time' => substr($endTime, 0, 5),
                        'date' => $date,
                        'match_score' => round($totalScore)
                    ];
                }
            }

            return $bestCandidate;
        } catch (\Exception $e) {
            return null;
        }
    }

    /**
     * Tim doi thu phu hop nhat theo do lech Elo & Diem Uy Tin Fair-Play
     */
    private function findBestMatchingOpponent($profile, $uLat, $uLng, $date) {
        if (!$this->db) return null;

        try {
            $userElo = $profile['elo'];
            $userId = $profile['id'];

            // Tim cac ticket dang tim doi trong ngay
            $query = "SELECT t.*, u.name as user_name, u.reputation_score, p.name as pitch_name, p.price_per_hour, p.latitude, p.longitude
                      FROM match_tickets t
                      INNER JOIN users u ON t.user_id = u.id
                      LEFT JOIN pitches p ON t.pitch_id = p.id
                      WHERE t.status = 'waiting' AND t.play_date >= ? " . ($userId ? "AND t.user_id != {$userId}" : "") . "
                      ORDER BY t.id DESC LIMIT 10";
            $stmt = $this->db->prepare($query);
            $stmt->execute([$date]);
            $tickets = $stmt->fetchAll(PDO::FETCH_ASSOC);

            if (empty($tickets)) return null;

            $season = date('Y') . '-H' . ((date('n') <= 6) ? 1 : 2);
            $bestCandidate = null;
            $bestScore = -1;

            foreach ($tickets as $t) {
                // Lay elo cua doi thu
                $oppScoreStmt = $this->db->prepare("SELECT points FROM user_scores WHERE user_id = ? AND season = ?");
                $oppScoreStmt->execute([$t['user_id'], $season]);
                $oppRow = $oppScoreStmt->fetch(PDO::FETCH_ASSOC);
                $oppElo = ($oppRow && (int)$oppRow['points'] > 0) ? (int)$oppRow['points'] : 100;

                $deltaElo = abs($userElo - $oppElo);
                $eloScore = max(0, 100 - ($deltaElo * 0.5));

                $fairPlayScore = min(100, max(0, (int)($t['reputation_score'] ?? 100)));

                $distKm = 2.5;
                if (!empty($t['latitude']) && !empty($t['longitude'])) {
                    $distKm = $this->haversine($uLat, $uLng, (float)$t['latitude'], (float)$t['longitude']);
                }
                $distScore = max(0, 100 - ($distKm * 6));

                $totalMatchScore = (0.50 * $eloScore) + (0.30 * $distScore) + (0.20 * $fairPlayScore);

                $halfPrice = !empty($t['price_per_hour']) ? round((float)$t['price_per_hour'] / 2) : 45000;

                if ($totalMatchScore > $bestScore) {
                    $bestScore = $totalMatchScore;
                    $bestCandidate = [
                        'ticket_id' => (int)$t['id'],
                        'opponent_id' => (int)$t['user_id'],
                        'opponent_name' => htmlspecialchars($t['user_name']),
                        'opponent_elo' => $oppElo,
                        'delta_elo' => $deltaElo,
                        'fair_play' => (int)($t['reputation_score'] ?? 100),
                        'pitch_name' => $t['pitch_name'] ?: 'Chưa định sân (Sẽ cùng chọn)',
                        'play_date' => date('d/m', strtotime($t['play_date'])),
                        'start_time' => substr($t['start_time'], 0, 5),
                        'format' => $t['format'] ?: 'Đánh Đơn',
                        'split_price' => $halfPrice,
                        'distance_km' => round($distKm, 1),
                        'match_score' => round($totalMatchScore)
                    ];
                }
            }

            return $bestCandidate;
        } catch (\Exception $e) {
            return null;
        }
    }

    private function haversine($lat1, $lon1, $lat2, $lon2) {
        $earthRadius = 6371;
        $dLat = deg2rad($lat2 - $lat1);
        $dLon = deg2rad($lon2 - $lon1);
        $a = sin($dLat / 2) * sin($dLat / 2) +
             cos(deg2rad($lat1)) * cos(deg2rad($lat2)) *
             sin($dLon / 2) * sin($dLon / 2);
        $c = 2 * atan2(sqrt($a), sqrt(1 - $a));
        return $earthRadius * $c;
    }
}
