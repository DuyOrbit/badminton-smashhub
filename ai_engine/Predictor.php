<?php
/**
 * SmashHub AI Engine - Real-Time Inference & Conversational Dialog Predictor
 * Language: Pure PHP 7.4+
 */

require_once __DIR__ . '/Tokenizer.php';
require_once __DIR__ . '/TfIdfVectorizer.php';
require_once __DIR__ . '/NaiveBayesClassifier.php';
require_once __DIR__ . '/GenerativeEngine.php';
require_once __DIR__ . '/Recommender.php';

class Predictor {
    private $classifier;
    private $modelLoaded = false;
    private $db;
    private $recommender;

    public function __construct($db = null) {
        $this->db = $db;
        $this->loadModel();
        if ($this->db) {
            $this->recommender = new Recommender($this->db);
        }
    }

    private function loadModel() {
        $weightsPath = __DIR__ . '/model_weights.json';
        if (!file_exists($weightsPath)) {
            // Neu chua train, chay train ngay
            require_once __DIR__ . '/train.php';
        }

        if (file_exists($weightsPath)) {
            $raw = file_get_contents($weightsPath);
            $data = json_decode($raw, true);
            if (is_array($data)) {
                $this->classifier = new NaiveBayesClassifier($data['metrics']['alpha'] ?? 0.1);
                $this->classifier->loadModel($data);
                $this->modelLoaded = true;
            }
        }
    }

    /**
     * Xu ly tin nhan cua nguoi dung, tra ve phan hoi hoi thoai kem du lieu san truc tiep
     */
    public function processMessage($message, $userLat = null, $userLng = null, $userId = null) {
        $msg = trim((string)$message);
        if ($msg === '') {
            return [
                'reply'        => 'Bạn cần tôi hỗ trợ tìm sân, tìm đối thủ ghép kèo hay tư vấn vợt cầu lông?',
                'intent'       => 'greeting',
                'confidence'   => 1.0,
                'pitches'      => [],
                'opponents'    => [],
                'quick_ticket' => null,
                'suggestions'  => GenerativeEngine::getDynamicSuggestions('greeting')
            ];
        }

        // 1. Du doan y dinh (Intent Classification qua mo hinh Machine Learning da train)
        $classification = $this->classifier ? $this->classifier->predict($msg) : ['intent' => 'find_pitch', 'confidence' => 0.7];
        $intent = $classification['intent'];
        $confidence = $classification['confidence'];

        // 2. Trich xuat thuc the (Entity Extraction)
        $entities = $this->extractEntities($msg);

        // Khoi tao Recommender va ho so nguoi dung neu co
        if (!$this->db) {
            require_once __DIR__ . '/../config/database.php';
            $dbObj = new Database();
            $this->db = $dbObj->getConnection();
        }
        if (!$this->recommender && $this->db) {
            $this->recommender = new Recommender($this->db);
        }
        $userProfile = $this->recommender ? $this->recommender->getUserProfile($userId) : null;
        $targetDate = $entities['date'] ?? null;
        $recs = $this->recommender ? $this->recommender->getRecommendations($userId, $userLat, $userLng, $targetDate) : ['pitches' => [], 'opponents' => []];

        // 3. Kiem tra nguong do tin cay & Lop bao ve linh vuc the thao (Domain Guard)
        // Sinh cau tra loi tu nhien, thong minh, dong vien va huong dan theo ho so nguoi dung
        $lowerMsg = mb_strtolower($msg, 'UTF-8');
        $isExplicitOutOfScope = (bool)preg_match('/(giá vàng|chứng khoán|cổ phiếu|bitcoin|crypto|tiền ảo|tỷ giá|ngoại tệ|xổ số|vietlott|chính trị|nấu ăn|công thức nấu|bất động sản|giải toán|lập trình|\bram\b|\bcpu\b|\bgpu\b|\bvga\b|\bssd\b|\bhdd\b|card màn hình|mainboard|máy tính|\bpc\b|laptop|điện thoại|iphone|samsung|macbook|ipad|xe máy|ô tô|giá xăng|giá dầu|thịt heo|trà sữa|ăn gì|uống gì|valorant|liên minh|yugioh|xem phim)/u', $lowerMsg);
        $hasSportDomainKeyword = (bool)preg_match('/(sân|cầu lông|vợt|cước|cầu|lưới|thảm|bwf|đan|căng|kg|lbs|thân|đũa|smash|đập|phát|giao cầu|luật|chạm|đánh đơn|đánh đôi|kèo|đối thủ|tìm đối|ghép|cáp kèo|bùng|uy tín|fair-?play|elo|radar|rank|hạng|trận|tập|thể thao|thời tiết|nhiệt độ|nắng|mưa|thứ mấy|mấy giờ|ngày mấy|lịch|đặt|thuê|trống|slot|cọc|vietqr|sepay|chuyển khoản|chia đôi|50\/50|check-?in|soát vé|mã vé|quận|bình thạnh|gò vấp|tân bình|phú nhuận|thủ đức|tân phú|clb|câu lạc bộ|vãng lai|dịch vụ|nước uống|ống cầu|khung giờ|calor|mỡ)/u', $lowerMsg);
        $isFalselyClassifiedTechnical = in_array($intent, ['find_pitch', 'find_opponent', 'pricing', 'racket_consult', 'rule_inquiry', 'split_bill_info']) && !$hasSportDomainKeyword;

        // Multi-Turn Context Tracking: Tiep noi intent tim san neu nguoi dung hoi gio/ngay lien tiep
        if (!$isExplicitOutOfScope && session_status() === PHP_SESSION_ACTIVE && !empty($_SESSION['ai_dialog_state']['last_intent'])) {
            $lastIntent = $_SESSION['ai_dialog_state']['last_intent'];
            if ($lastIntent === 'find_pitch' && ($intent === 'out_of_scope' || $intent === 'calendar_schedule')) {
                if (preg_match('/(thế|còn|khung giờ|\bgiờ\b|sân|trống|tối mai|sáng mai|chiều mai|\d{1,2}h)/u', $lowerMsg)) {
                    $intent = 'find_pitch';
                    $confidence = 0.85;
                }
            }
        }

        if ($isExplicitOutOfScope || $intent === 'out_of_scope' || $confidence < 0.50 || $isFalselyClassifiedTechnical) {
            $reply = GenerativeEngine::generateIntelligentConversation($msg, $userProfile, $recs, $confidence);
            $suggestions = GenerativeEngine::getDynamicSuggestions('out_of_scope', $entities, $recs);

            return [
                'reply'        => $reply,
                'intent'       => 'out_of_scope',
                'confidence'   => $confidence,
                'entities'     => $entities,
                'pitches'      => [],
                'opponents'    => [],
                'quick_ticket' => null,
                'suggestions'  => $suggestions
            ];
        }

        // 4. Xu ly logic nghiep vu & Sinh cau tra loi tu nhien
        $pitches = [];
        $opponents = [];
        $quickTicket = null;
        $reply = '';

        $isLookingForOpponent = (bool)preg_match('/(tìm đối|tìm bạn|tìm kèo|ghép kèo|ghép trận|cáp kèo|bắt cặp|người đánh cùng|người chơi cùng|kèo giao lưu|tìm đối thủ|kèo đơn|kèo đôi|tìm người|cần người|có ai đánh)/ui', $msg);
        $isExplanation = (bool)preg_match('/(hoạt động thế nào|giải thích|như thế nào|quy định|là gì|cách thức hoạt động|thuật toán)/ui', $msg);
        $isPenaltyOrSplit = (bool)preg_match('/(bùng kèo|hủy kèo|uy tín|chia đôi|50\/50|bị trừ|phạt|tiền cọc)/ui', $msg);

        if (!$isPenaltyOrSplit && ($intent === 'radar_matchmaking' || ($isLookingForOpponent && !$isExplanation))) {
            if ($isExplanation) {
                $reply = $this->handleRadarMatchmakingInfo($msg);
            } else {
                $matchResult = $this->handleMatchmakingSearch($msg, $entities, $userLat, $userLng, $userId, $userProfile);
                $reply = $matchResult['reply'];
                $opponents = $matchResult['opponents'];
                $quickTicket = $matchResult['quick_ticket'];
                $intent = 'radar_matchmaking';
            }
        } else {
            switch ($intent) {
                case 'calendar_schedule':
                    $reply = GenerativeEngine::generateCalendarScheduleResponse($msg);
                    break;

                case 'weather_mood':
                    $reply = GenerativeEngine::generateWeatherAndMoodResponse($msg, $userLat, $userLng);
                    break;

                case 'health_fitness':
                    $reply = GenerativeEngine::generateHealthAndMotivationResponse($msg);
                    break;

                case 'greeting':
                    $reply = GenerativeEngine::generateLivelyGreeting($userProfile['name'] ?? null);
                    break;

                case 'find_pitch':
                case 'ask_price':
                    $pitchResult = $this->handlePitchSearch($entities, $userLat, $userLng, $userProfile);
                    $reply = $pitchResult['reply'];
                    $pitches = $pitchResult['pitches'];
                    break;

                case 'racket_consult':
                    $reply = $this->handleRacketConsultation($msg, $entities);
                    break;

                case 'technique_footwork':
                    $reply = GenerativeEngine::generateTechniqueAdvice($msg);
                    break;

                case 'injury_warmup':
                    $reply = GenerativeEngine::generateInjuryWarmupAdvice($msg);
                    break;

                case 'split_bill_info':
                    $reply = $this->handleSplitBillInfo($msg);
                    break;

                case 'rule_inquiry':
                    $reply = $this->handleRuleInquiry($msg);
                    break;

                default:
                    $reply = GenerativeEngine::generateLivelyGreeting();
                    break;
            }
        }

        if (session_status() === PHP_SESSION_ACTIVE) {
            $_SESSION['ai_dialog_state']['last_intent'] = $intent;
        }

        $suggestions = GenerativeEngine::getDynamicSuggestions($intent, $entities, $recs);

        return [
            'reply'        => $reply,
            'intent'       => $intent,
            'confidence'   => $confidence,
            'entities'     => $entities,
            'pitches'      => $pitches,
            'opponents'    => $opponents,
            'quick_ticket' => $quickTicket,
            'suggestions'  => $suggestions
        ];
    }

    /**
     * Trich xuat cac thuc the tu van ban: quan, gio, ngay, gia, tien ich
     */
    private function extractEntities($text) {
        $lower = mb_strtolower($text, 'UTF-8');

        // Quan / Dia diem
        $district = null;
        $districtMap = [
            'bình thạnh' => 'Bình Thạnh',
            'binh thanh' => 'Bình Thạnh',
            'gò vấp'     => 'Gò Vấp',
            'go vap'     => 'Gò Vấp',
            'quận 10'    => 'Quận 10',
            'quan 10'    => 'Quận 10',
            'tân bình'   => 'Tân Bình',
            'tan binh'   => 'Tân Bình',
            'quận 1'     => 'Quận 1',
            'quận 3'     => 'Quận 3',
            'quận 7'     => 'Quận 7',
            'thủ đức'    => 'Thủ Đức',
            'phú nhuận'  => 'Phú Nhuận'
        ];
        $districtCoords = [
            'Bình Thạnh' => ['lat' => 10.8038, 'lng' => 106.7025],
            'Gò Vấp'     => ['lat' => 10.8388, 'lng' => 106.6653],
            'Quận 10'    => ['lat' => 10.7745, 'lng' => 106.6677],
            'Tân Bình'   => ['lat' => 10.8015, 'lng' => 106.6547],
            'Quận 1'     => ['lat' => 10.7756, 'lng' => 106.7004],
            'Quận 3'     => ['lat' => 10.7844, 'lng' => 106.6844],
            'Quận 7'     => ['lat' => 10.7340, 'lng' => 106.7218],
            'Thủ Đức'    => ['lat' => 10.8494, 'lng' => 106.7537],
            'Phú Nhuận'  => ['lat' => 10.7992, 'lng' => 106.6803]
        ];

        foreach ($districtMap as $kw => $name) {
            if (mb_strpos($lower, $kw, 0, 'UTF-8') !== false) {
                $district = $name;
                break;
            }
        }

        // Multi-Turn Context Tracking: Kế thừa quận nếu là câu hỏi tiếp diễn
        if (!$district && session_status() === PHP_SESSION_ACTIVE && !empty($_SESSION['ai_dialog_state']['district'])) {
            $isFollowUp = (bool)preg_match('/(thế|còn|ngày mai|mai|mốt|khung giờ|giờ|giá|sân|trống|tối|sáng|chiều|kèo|đối|rẻ|đắt|thuê|đặt)/u', $lower);
            if ($isFollowUp) {
                $district = $_SESSION['ai_dialog_state']['district'];
            }
        }
        if ($district && session_status() === PHP_SESSION_ACTIVE) {
            $_SESSION['ai_dialog_state']['district'] = $district;
        }

        // Ngay
        $date = date('Y-m-d');
        $dateLabel = 'hôm nay';
        if (mb_strpos($lower, 'ngày mai', 0, 'UTF-8') !== false || mb_strpos($lower, 'sáng mai', 0, 'UTF-8') !== false || mb_strpos($lower, 'tối mai', 0, 'UTF-8') !== false || preg_match('/\bmai\b/u', $lower)) {
            $date = date('Y-m-d', strtotime('+1 day'));
            $dateLabel = 'ngày mai (' . date('d/m', strtotime('+1 day')) . ')';
        } elseif (mb_strpos($lower, 'ngày mốt', 0, 'UTF-8') !== false) {
            $date = date('Y-m-d', strtotime('+2 days'));
            $dateLabel = 'ngày mốt (' . date('d/m', strtotime('+2 days')) . ')';
        } elseif (mb_strpos($lower, 'cuối tuần', 0, 'UTF-8') !== false) {
            $daysToSat = (6 - (int)date('w') + 7) % 7;
            if ($daysToSat === 0) $daysToSat = 7;
            $date = date('Y-m-d', strtotime("+{$daysToSat} days"));
            $dateLabel = 'cuối tuần Thứ 7 (' . date('d/m', strtotime("+{$daysToSat} days")) . ')';
        }

        // Gio
        $startHour = null;
        if (preg_match('/(\d{1,2})\s*(?:h|giờ)/u', $lower, $mH)) {
            $startHour = (int)$mH[1];
            if (mb_strpos($lower, 'tối', 0, 'UTF-8') !== false && $startHour >= 1 && $startHour <= 11) {
                $startHour += 12;
            } elseif (mb_strpos($lower, 'chiều', 0, 'UTF-8') !== false && $startHour >= 1 && $startHour <= 5) {
                $startHour += 12;
            }
        } elseif (mb_strpos($lower, 'chiều', 0, 'UTF-8') !== false) {
            $startHour = 17;
        } elseif (mb_strpos($lower, 'tối', 0, 'UTF-8') !== false) {
            $startHour = 19;
        } elseif (mb_strpos($lower, 'sáng', 0, 'UTF-8') !== false) {
            $startHour = 8;
        }

        if ($startHour === null) {
            $currentH = (int)date('H');
            $startHour = ($currentH < 20) ? $currentH + 1 : 18;
        }
        $startHour = max(6, min(21, $startHour));
        $endHour = min(22, $startHour + 1);

        // Gia toi da
        $maxPrice = null;
        if (preg_match('/(?:dưới|tầm|khoảng|<)\s*(\d+)\s*(?:k|ngàn|nghìn|đ)/u', $lower, $mP)) {
            $val = (int)$mP[1];
            $maxPrice = ($val < 1000) ? $val * 1000 : $val;
        }

        // Tien ich
        $amenities = [];
        if (mb_strpos($lower, 'bwf', 0, 'UTF-8') !== false || mb_strpos($lower, 'thảm xịn', 0, 'UTF-8') !== false) {
            $amenities[] = 'bwf';
        }
        if (mb_strpos($lower, 'ô tô', 0, 'UTF-8') !== false || mb_strpos($lower, 'bãi xe', 0, 'UTF-8') !== false) {
            $amenities[] = 'parking';
        }

        // The thuc thi dau (Don / Doi)
        $format = 'Đánh Đôi';
        if (mb_strpos($lower, 'đánh đơn', 0, 'UTF-8') !== false || mb_strpos($lower, 'kèo đơn', 0, 'UTF-8') !== false || mb_strpos($lower, 'đơn', 0, 'UTF-8') !== false || mb_strpos($lower, '1v1', 0, 'UTF-8') !== false || mb_strpos($lower, 'solo', 0, 'UTF-8') !== false) {
            $format = 'Đánh Đơn';
        } elseif (mb_strpos($lower, 'đánh đôi', 0, 'UTF-8') !== false || mb_strpos($lower, 'kèo đôi', 0, 'UTF-8') !== false || mb_strpos($lower, 'đôi', 0, 'UTF-8') !== false || mb_strpos($lower, '2v2', 0, 'UTF-8') !== false) {
            $format = 'Đánh Đôi';
        }

        $inferredLat = ($district && isset($districtCoords[$district])) ? $districtCoords[$district]['lat'] : null;
        $inferredLng = ($district && isset($districtCoords[$district])) ? $districtCoords[$district]['lng'] : null;

        return [
            'district'     => $district,
            'inferred_lat' => $inferredLat,
            'inferred_lng' => $inferredLng,
            'date'         => $date,
            'date_label'   => $dateLabel,
            'start_time'   => sprintf('%02d:00:00', $startHour),
            'end_time'     => sprintf('%02d:00:00', $endHour),
            'start_str'    => sprintf('%02d:00', $startHour),
            'end_str'      => sprintf('%02d:00', $endHour),
            'start_hour_display' => sprintf('%02d:00', $startHour),
            'end_hour_display'   => sprintf('%02d:00', $endHour),
            'max_price'    => $maxPrice,
            'amenities'    => $amenities,
            'format'       => $format
        ];
    }

    private function handlePitchSearch($entities, $userLat = null, $userLng = null, $userProfile = null) {
        if (!$this->db) {
            return [
                'reply'   => 'Đã ghi nhận yêu cầu tìm sân của bạn.',
                'pitches' => []
            ];
        }

        require_once __DIR__ . '/../models/AiSmartBooking.php';
        $aiEngine = new AiSmartBooking($this->db);
        $ranked = $aiEngine->searchAndRankPitches($entities, $userLat, $userLng, 3);

        $timeStr = "{$entities['start_str']} - {$entities['end_str']}";
        $dateStr = $entities['date_label'];
        $distStr = $entities['district'] ? "tại khu vực {$entities['district']}" : "quanh vị trí của bạn";
        $priceStr = $entities['max_price'] ? "với mức giá dưới " . number_format($entities['max_price'], 0, ',', '.') . "đ" : "";

        if (empty($ranked)) {
            $reply = "AI đã quét dữ liệu lúc **{$timeStr} {$dateStr}** {$distStr} nhưng hiện tại chưa tìm thấy cụm sân phù hợp. Bạn thử mở rộng khoảng cách hoặc chuyển sang khung giờ lân cận nhé!";
        } else {
            $availableCount = 0;
            foreach ($ranked as $p) {
                if (!empty($p['has_available_slot'])) {
                    $availableCount++;
                }
            }
            $reply = "Mô hình AI đã phân tích dữ liệu thực tế lúc **{$timeStr} {$dateStr}** {$distStr} {$priceStr}.\n\n";
            if ($availableCount > 0) {
                $reply .= "Tìm thấy **{$availableCount} cụm sân tối ưu còn sân con trống** (đã xếp hạng theo khoảng cách GPS và mức giá). Bạn có thể bấm nút **Đặt Ngay** bên dưới:";
            } else {
                $reply .= "Các sân trong khung giờ này đang kín lịch, tuy nhiên hệ thống gợi ý các cụm sân chất lượng tốt nhất gần bạn để bạn tham khảo hoặc đổi khung giờ:";
            }

            if (!empty($userProfile['discount_percent']) && $userProfile['discount_percent'] > 0) {
                $reply .= "\n\n✨ *Đặc quyền hạng {$userProfile['rank_name']}: Bạn được chiết khấu {$userProfile['discount_percent']}% khi thanh toán sân tại SmashHub!*";
            }
        }

        return [
            'reply'   => $reply,
            'pitches' => $ranked
        ];
    }

    private function handleRacketConsultation($msg, $entities) {
        $lower = mb_strtolower($msg, 'UTF-8');

        if (mb_strpos($lower, 'cổ tay yếu', 0, 'UTF-8') !== false || mb_strpos($lower, 'nữ', 0, 'UTF-8') !== false || mb_strpos($lower, 'mới chơi', 0, 'UTF-8') !== false) {
            return "**Tư vấn chuyên môn từ AI SmashHub cho người mới chơi / cổ tay yếu:**\n\n"
                 . "1. **Trọng lượng vợt:** Bạn nên chọn thông số **4U (80-84g)** hoặc **5U (75-79g)**. Thân vợt có độ dẻo vừa (Medium Flex) để hỗ trợ trợ lực khi vung tay.\n"
                 . "2. **Điểm cân bằng:** Chọn vợt **Cân bằng (Even Balance: 285-295mm)** hoặc **Nhẹ đầu (Head Light)** để dễ điều cầu và thủ phản tạt, tránh bị mỏi cổ tay.\n"
                 . "3. **Mức căng cước:** Khuyên dùng từ **9.5 kg đến 10.5 kg (21 - 23 lbs)**. Dây cước căng vừa phải sẽ cho độ nảy trợ lực cao và mặt lưới êm ái.\n"
                 . "4. **Gợi ý mẫu vợt quốc dân:** Yonex Astrox 77 Play, Lining Windstorm 72, Lining Axforce 20 hoặc Yonex Nanoflare 001.";
        }

        if (mb_strpos($lower, 'smash', 0, 'UTF-8') !== false || mb_strpos($lower, 'tấn công', 0, 'UTF-8') !== false || mb_strpos($lower, 'đập cầu', 0, 'UTF-8') !== false) {
            return "**Tư vấn chuyên môn cho lối đánh Tấn Công / Smash uy lực:**\n\n"
                 . "1. **Trọng lượng & Điểm cân bằng:** Bạn nên chọn dòng vợt **Nặng đầu (Head Heavy: > 300mm)** trọng lượng **4U hoặc 3U**, thân đũa từ trung bình đến cứng (Stiff) để dồn toàn bộ lực vung vào quả cầu.\n"
                 . "2. **Mức căng dây:** Từ **10.5 kg - 11.5 kg (23 - 25 lbs)** với tay đánh có lực tốt. Cước gợi ý: **Yonex BG66 Ultimax** (nảy cực tốt, tiếng nổ đanh) hoặc **Yonex BG80 Power** (bám cầu, uy lực).\n"
                 . "3. **Gợi ý mẫu vợt:** Yonex Astrox 88D Game/Pro, Yonex Astrox 99 Play, Lining Halbertec 8000 hoặc Victor Thruster K.";
        }

        return "**Tư vấn chuyên môn chọn vợt cầu lông toàn diện:**\n\n"
             . "- **Lối đánh Công Thủ Toàn Diện:** Khuyên dùng vợt điểm cân bằng 290-295mm, trọng lượng 4U, thân dẻo vừa. Dễ xoay chuyển giữa đập cầu và thủ lưới.\n"
             . "- **Chọn dây cước:** Người mới nên căng **Yonex BG65** (bền bỉ, kinh tế) hoặc **BG65 Titanium**. Người có kinh nghiệm thích tiếng nổ và lực nảy nên căng **BG66 Ultimax** ở mức 10.5 kg.\n"
             . "- **Giày cầu lông:** Luôn chọn giày chuyên dụng có đế cao su non (Gum Rubber) và đệm giảm chấn (Power Cushion) để bảo vệ khớp gối và chống lật cổ chân khi bật nhảy.";
    }

    private function handleSplitBillInfo($msg) {
        return "**Cơ chế Chia Đôi Tiền Sân (Split Bill 50/50) & Chống Bùng Kèo:**\n\n"
             . "1. **Thanh toán chia đôi:** Khi được ghép trận thành công, hệ thống tự động chia hóa đơn làm 2 nửa bằng nhau (mỗi bên thanh toán 50% qua mã VietQR Sandbox hoặc tiền mặt tại quầy).\n"
             . "2. **Điểm Uy Tín Fair-Play:** Mỗi người chơi khởi đầu với **100 Điểm Uy Tín**. Đánh xong trận bình thường được **+2 điểm**.\n"
             . "3. **Chế tài chống bùng kèo (No-Show):**\n"
             . "   - Hủy trước 2 tiếng: trừ 5 điểm uy tín.\n"
             . "   - Hủy sát giờ (dưới 2 tiếng): trừ 15 điểm uy tín.\n"
             . "   - Bùng kèo không đến: bị Chủ sân bấm xác nhận trừ **-30 Điểm Uy Tín, -50 Điểm Elo** và **Khóa tính năng tìm trận 3 ngày**.\n"
             . "   - Nếu điểm uy tín dưới **50 điểm**, tài khoản sẽ bị hệ thống tự động khóa tính năng ghép kèo.";
    }

    private function handleRuleInquiry($msg) {
        $lower = mb_strtolower($msg, 'UTF-8');

        if (mb_strpos($lower, 'phát cầu', 0, 'UTF-8') !== false || mb_strpos($lower, '1m15', 0, 'UTF-8') !== false || mb_strpos($lower, 'giao cầu', 0, 'UTF-8') !== false) {
            return "**Quy định Luật Phát Cầu Lông mới nhất của BWF:**\n\n"
                 . "1. **Độ cao phát cầu cố định:** Toàn bộ quả cầu phải nằm ở độ cao **dưới 1.15 mét** tính từ mặt sân tại thời điểm vợt chạm vào cầu (thay thế cho luật cũ quy định dưới thắt lưng).\n"
                 . "2. **Vị trí chân:** Khi phát cầu, cả hai chân của người phát cầu và người nhận cầu phải đứng cố định trong ô chéo sân tương ứng, không được chạm vạch biên.\n"
                 . "3. **Cầu chạm lưới:** Khi giao cầu, nếu quả cầu chạm mép trên của lưới nhưng vẫn rơi vào đúng ô nhận cầu của đối phương thì pha giao cầu vẫn hợp lệ và trận đấu tiếp tục (không phải giao lại).";
        }

        if (mb_strpos($lower, 'chạm lưới', 0, 'UTF-8') !== false) {
            return "**Luật Chạm Lưới trong Cầu Lông:**\n\n"
                 . "- Trong khi quả cầu còn đang trong cuộc, nếu người chơi để vợt, thân thể hoặc trang phục **chạm vào lưới hoặc cột lưới** thì bị tính là phạm quy (Lỗi - Fault) và đối phương được cộng 1 điểm.\n"
                 . "- Chỉ khi quả cầu đã chạm đất (ngoài cuộc) thì việc vô tình chạm lưới mới không bị xử phạt.";
        }

        return "**Luật Thi Đấu Cầu Lông Cơ Bản BWF (Hệ thống tính điểm 21):**\n\n"
             . "1. **Thể thức trận đấu:** Thi đấu theo thể thức 3 ván thắng 2 (Best of 3). Mỗi ván đánh đến **21 điểm**, bên nào ghi điểm sẽ được quyền giao cầu ở lượt tiếp theo.\n"
             . "2. **Tình huống hòa 20 - 20 (Deuce):** Bên nào dẫn trước cách biệt 2 điểm trước sẽ thắng ván đó (ví dụ 22-20, 24-22). Điểm số tối đa của ván là **30 điểm** (nếu hòa 29-29 thì bên nào chạm 30 trước sẽ thắng).\n"
             . "3. **Đổi sân:** Hai bên đổi sân sau hiệp 1, hiệp 2 (nếu có hiệp 3) và đổi sân khi chạm mốc **11 điểm** ở hiệp thi đấu quyết định thứ 3.";
    }

    private function handleRadarMatchmakingInfo($msg) {
        return "**Tính Năng Radar Quét Bạn Đấu Lân Cận (Nearby Proximity Matchmaking):**\n\n"
             . "1. **Quét theo GPS thực tế:** Radar tự động tính khoảng cách Haversine km giữa bạn và các cơ thủ xung quanh đang mở lệnh tìm trận (`waiting`).\n"
             . "2. **Cân bằng trình độ (Elo Scoring):** Hệ thống lọc những người chơi có mức chênh lệch Elo nhỏ, đảm bảo trận đấu kịch tính và cân trình.\n"
             . "3. **Bắt cặp 1-Click:** Khi thấy bạn đấu phù hợp, bấm **`[Rủ Bắt Cặp Ngay]`**. Đối phương sẽ nhận thông báo trên màn hình để bấm **`[Đồng Ý]`**, hai bên sẽ lập tức được xếp vào phòng chung để chia đôi hóa đơn 50/50!\n\n"
             . "Bạn có thể vào trang **Ghép Trận Thông Minh** ở menu trên để mở phòng ghép ngay nhé!";
    }

    /**
     * Chu dong tim kiem tran va doi thu phu hop tu CSDL match_tickets
     */
    private function handleMatchmakingSearch($msg, $entities, $userLat = null, $userLng = null, $userId = null, $userProfile = null) {
        if (!$this->db) {
            require_once __DIR__ . '/../config/database.php';
            $dbObj = new Database();
            $this->db = $dbObj->getConnection();
        }

        require_once __DIR__ . '/../models/Ranking.php';
        require_once __DIR__ . '/../models/MatchTicket.php';

        $district = $entities['district'] ?? null;
        $date = $entities['date'] ?? date('Y-m-d');
        $startTime = $entities['start_time'] ?? '18:00:00';
        $endTime = $entities['end_time'] ?? '20:00:00';
        $format = $entities['format'] ?? 'Đánh Đôi';
        $startHour = (int)substr($startTime, 0, 2);

        $ranking = new Ranking($this->db);
        $season = Ranking::getCurrentSeason();

        $myElo = Ranking::DEFAULT_ELO;
        if ($userId) {
            $uElo = $ranking->getSeasonPoints($userId, $season);
            if ($uElo > 0) $myElo = $uElo;
        }

        // Toa do tim kiem
        $searchLat = $userLat ?? ($entities['inferred_lat'] ?? null);
        $searchLng = $userLng ?? ($entities['inferred_lng'] ?? null);

        // Truy van cac ticket dang cho (status = 'waiting')
        $sql = "SELECT mt.*, u.name, u.avatar_url as avatar, u.district as user_district, 
                       u.latitude as user_lat, u.longitude as user_lng, p.name as pitch_name, p.district as pitch_district
                FROM match_tickets mt
                JOIN users u ON mt.user_id = u.id
                LEFT JOIN pitches p ON mt.specified_pitch_id = p.id
                WHERE mt.status = 'waiting'
                  AND mt.play_date >= CURDATE()
                  AND (mt.expires_at IS NULL OR mt.expires_at > NOW())";
        $params = [];
        if ($userId) {
            $sql .= " AND mt.user_id != ?";
            $params[] = (int)$userId;
        }
        $sql .= " ORDER BY mt.created_at DESC LIMIT 25";

        $stmt = $this->db->prepare($sql);
        $stmt->execute($params);
        $candidates = $stmt->fetchAll(PDO::FETCH_ASSOC);

        $scored = [];
        foreach ($candidates as $cand) {
            $candElo = $ranking->getSeasonPoints($cand['user_id'], $season);
            if ($candElo <= 0) $candElo = Ranking::DEFAULT_ELO;
            $rankName = $ranking->getRankName($candElo);

            // Khoang cach GPS
            $cLat = !empty($cand['user_lat']) ? (float)$cand['user_lat'] : null;
            $cLng = !empty($cand['user_lng']) ? (float)$cand['user_lng'] : null;
            $distKm = 999.0;
            if ($searchLat && $searchLng && $cLat && $cLng) {
                $distKm = MatchTicket::calculateHaversineDistance($searchLat, $searchLng, $cLat, $cLng);
            } elseif ($district && !empty($cand['district'])) {
                $distKm = (mb_strtolower($district, 'UTF-8') === mb_strtolower($cand['district'], 'UTF-8')) ? 2.5 : 8.0;
            } else {
                $distKm = 5.0;
            }

            // Diem chenh lech Elo (0 lech = 100, 100 lech = 80)
            $eloDiff = abs($myElo - $candElo);
            $eloScore = max(0, 100 - ($eloDiff * 0.2));

            // Diem khoang cach (duoi 5km = 100..75)
            $distScore = max(0, 100 - ($distKm * 5));

            // Diem ngay gio
            $dateScore = ($cand['play_date'] === $date) ? 100 : 70;
            $candStart = (int)date('H', strtotime($cand['start_time']));
            $timeDiff = abs($candStart - $startHour);
            $timeScore = max(0, 100 - ($timeDiff * 15));

            // Diem the thuc
            $formatScore = ($cand['format'] === $format) ? 100 : 80;

            // Tong diem da muc tieu
            $totalScore = ($eloScore * 0.35) + ($distScore * 0.30) + ($timeScore * 0.20) + ($dateScore * 0.10) + ($formatScore * 0.05);

            $scored[] = [
                'ticket'    => $cand,
                'elo'       => $candElo,
                'rank_name' => $rankName,
                'dist_km'   => round($distKm, 1),
                'score'     => $totalScore
            ];
        }

        // Sap xep theo tong diem giam dan
        usort($scored, function($a, $b) {
            return $b['score'] <=> $a['score'];
        });

        $opponents = [];
        $rankColors = [
            'Kim Cương' => '#38bdf8',
            'Vàng'      => '#fbbf24',
            'Bạc'       => '#94a3b8',
            'Đồng'      => '#f97316'
        ];

        foreach (array_slice($scored, 0, 3) as $item) {
            $c = $item['ticket'];
            $opponents[] = [
                'ticket_id'           => (int)$c['id'],
                'user_id'             => (int)$c['user_id'],
                'full_name'           => !empty($c['name']) ? $c['name'] : 'Người chơi',
                'avatar'              => !empty($c['avatar']) ? $c['avatar'] : 'assets/images/default-avatar.png',
                'elo'                 => $item['elo'],
                'rank_name'           => $item['rank_name'],
                'rank_color'          => $rankColors[$item['rank_name']] ?? '#f97316',
                'play_date'           => $c['play_date'],
                'play_date_formatted' => date('d/m', strtotime($c['play_date'])),
                'time_slot'           => date('H:i', strtotime($c['start_time'])) . ' - ' . date('H:i', strtotime($c['end_time'])),
                'district'            => $c['district'],
                'pitch_name'          => !empty($c['pitch_name']) ? $c['pitch_name'] : 'Tự động chọn sân trung tâm',
                'format'              => $c['format'],
                'distance_km'         => $item['dist_km'] < 100 ? $item['dist_km'] : null,
                'distance_display'    => $item['dist_km'] < 100 ? ('~' . $item['dist_km'] . ' km') : 'Cùng khu vực'
            ];
        }

        $quickTicket = [
            'district'            => $district ?? 'Bình Thạnh',
            'play_date'           => $date,
            'play_date_formatted' => date('d/m', strtotime($date)),
            'start_time'          => $startTime,
            'end_time'            => $endTime,
            'time_slot'           => substr($startTime, 0, 5) . ' - ' . substr($endTime, 0, 5),
            'format'              => $format,
            'radius_km'           => 10.0
        ];

        if (!empty($opponents)) {
            $userGreeting = !empty($userProfile['name']) ? " cho **{$userProfile['name']}**" : "";
            $reply = "AI đã quét hệ thống và tìm thấy **" . count($opponents) . " đối thủ đang chờ kèo** phù hợp{$userGreeting} (Elo của bạn: {$myElo} pts):\n\n"
                   . "Hệ thống đã phân tích độ cân bằng Elo và vị trí GPS. Bạn có thể bấm **`[🤝 Rủ Bắt Cặp Ngay]`** để gửi lời mời và kết nối vào phòng xác nhận 50/50!";
        } else {
            $locText = $district ? "khu vực **{$district}**" : "khu vực lân cận của bạn";
            $reply = "AI đã rà soát toàn bộ CSDL nhưng hiện tại chưa có cơ thủ nào đang mở lệnh tìm trận tại {$locText} vào khung giờ **" . substr($startTime, 0, 5) . " - " . substr($endTime, 0, 5) . "** (" . date('d/m', strtotime($date)) . ").\n\n"
                   . "Tôi đã chuẩn bị sẵn thông số lệnh tìm đối cho bạn. Bạn chỉ cần bấm **`[🎯 Mở Vé Tìm Đối 1-Click]`** bên dưới, hệ thống sẽ tự động ghép và gửi thông báo chuông ngay khi có bạn chơi phù hợp!";
        }

        return [
            'reply'        => $reply,
            'opponents'    => $opponents,
            'quick_ticket' => $quickTicket
        ];
    }
}
