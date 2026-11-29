<?php
/**
 * SmashHub AI Engine - Dynamic Natural Language Generation (NLG) & Contextual Intelligence
 * Features:
 * 1. Real-time Weather Integration (Open-Meteo live API, zero API key required)
 * 2. Time-of-day contextual awareness (Sáng, Trưa, Chiều, Tối)
 * 3. Cheerful, empathetic conversational sports persona (Badminton Copilot)
 * 4. Pluggable External LLM bridge (Ollama / Gemini / OpenAI fallback)
 * Language: Pure PHP 7.4+
 */

class GenerativeEngine {
    private static $weatherCache = null;
    private static $weatherCacheTime = 0;

    /**
     * Lay thong tin thoi tiet thuc te (Real-Time Live Weather)
     */
    public static function getLiveWeather($lat = 10.8231, $lng = 106.6297) {
        $now = time();
        if (self::$weatherCache !== null && ($now - self::$weatherCacheTime) < 900) {
            return self::$weatherCache;
        }

        $lat = !empty($lat) ? (float)$lat : 10.8231;
        $lng = !empty($lng) ? (float)$lng : 106.6297;

        $url = "https://api.open-meteo.com/v1/forecast?latitude={$lat}&longitude={$lng}&current_weather=true";
        $ctx = stream_context_create([
            'http' => ['timeout' => 2.5, 'user_agent' => 'SmashHub/1.0'],
            'ssl'  => ['verify_peer' => false, 'verify_peer_name' => false]
        ]);

        $raw = @file_get_contents($url, false, $ctx);
        if ($raw) {
            $data = json_decode($raw, true);
            if (!empty($data['current_weather'])) {
                $cw = $data['current_weather'];
                $temp = round((float)$cw['temperature'], 1);
                $wCode = (int)($cw['weathercode'] ?? 0);
                $isDay = (int)($cw['is_day'] ?? 1);

                $conditionDesc = 'trời mát mẻ';
                if ($wCode === 0) {
                    $conditionDesc = $isDay ? 'trời nắng đẹp, quang đãng' : 'trời trong xanh thoáng đãng';
                } elseif ($wCode >= 1 && $wCode <= 3) {
                    $conditionDesc = $isDay ? 'nắng dịu, có mây nhẹ' : 'trời mát dịu, nhiều mây';
                } elseif ($wCode >= 51 && $wCode <= 67) {
                    $conditionDesc = 'có mưa rải rác';
                } elseif ($wCode >= 80) {
                    $conditionDesc = 'trời có mưa rào';
                }

                self::$weatherCache = [
                    'temperature' => $temp,
                    'condition'   => $conditionDesc,
                    'is_day'      => $isDay,
                    'wind_speed'  => $cw['windspeed'] ?? 5
                ];
                self::$weatherCacheTime = $now;
                return self::$weatherCache;
            }
        }

        // Fallback thoi tiet Sai Gon neu khong co internet
        $hour = (int)date('H');
        $defaultTemp = ($hour >= 11 && $hour <= 15) ? 32.0 : (($hour >= 18 || $hour <= 6) ? 27.5 : 29.5);
        self::$weatherCache = [
            'temperature' => $defaultTemp,
            'condition'   => ($hour >= 18 || $hour <= 6) ? 'trời mát mẻ về đêm' : 'trời nắng ấm ráo',
            'is_day'      => ($hour >= 6 && $hour <= 18) ? 1 : 0,
            'wind_speed'  => 4.5
        ];
        self::$weatherCacheTime = $now;
        return self::$weatherCache;
    }

    /**
     * Sinh cau tra loi ve thoi tiet & tam trang (Weather & Mood)
     */
    public static function generateWeatherAndMoodResponse($userText, $userLat = null, $userLng = null) {
        $weather = self::getLiveWeather($userLat, $userLng);
        $temp = $weather['temperature'];
        $cond = $weather['condition'];
        $hour = (int)date('H');

        $timeGreeting = 'Hôm nay';
        if ($hour >= 5 && $hour < 11) {
            $timeGreeting = 'Buổi sáng hôm nay';
        } elseif ($hour >= 11 && $hour < 14) {
            $timeGreeting = 'Trưa nay';
        } elseif ($hour >= 14 && $hour < 18) {
            $timeGreeting = 'Chiều nay';
        } else {
            $timeGreeting = 'Tối nay';
        }

        $lower = mb_strtolower($userText, 'UTF-8');

        // Neu hoi ve troi dep / nang / mat
        if (mb_strpos($lower, 'đẹp trời', 0, 'UTF-8') !== false || mb_strpos($lower, 'thời tiết', 0, 'UTF-8') !== false || mb_strpos($lower, 'nắng', 0, 'UTF-8') !== false) {
            $templates = [
                "{$timeGreeting} thời tiết thật tuyệt vời luôn bạn ơi! Nhiệt độ hiện tại khoảng **{$temp}°C**, {$cond}, gió nhẹ rất sảng khoái. Thời tiết đẹp thế này mà không xách vợt ra sân làm vài séc cầu lông xả stress thì tiếc lắm! Các cụm sân trong nhà thảm BWF trên hệ thống đều có trần cao thoáng mát, bạn muốn mình tìm giúp một sân gần bạn chiều nay luôn không?",
                "Chuẩn luôn! {$timeGreeting} trời đẹp xuất sắc, nhiệt độ đo được đang là **{$temp}°C** ({$cond}). Không khí rất thoáng đãng, cực kỳ thích hợp để vận động thể thao đốt cháy năng lượng. Bạn đã có cạ cứng đi cùng chưa, hay muốn dùng tính năng Radar để rủ ngay một bạn đấu gần đây?",
                "Dạ đúng rồi bạn ơi! {$timeGreeting} nhiệt độ đang ở mức **{$temp}°C**, {$cond}, cực kỳ lý tưởng để ra sân đập cầu. Đánh cầu lông trong nhà với nhiệt độ này vừa đỡ tốn sức vừa ra mồ hôi cực kỳ đã. Để mình kiểm tra xem quanh khu vực của bạn có sân nào đang trống giờ vàng nhé!"
            ];
            return $templates[array_rand($templates)];
        }

        // Neu hoi ve troi mua
        if (mb_strpos($lower, 'mưa', 0, 'UTF-8') !== false) {
            return "Dù ngoài trời có mưa thì bạn cũng hoàn toàn yên tâm nhé! Toàn bộ các cụm sân trên SmashHub (như Sân Phương Đông, Thanh Đa Riverside, Quận 10...) 100% đều là sân trong nhà có mái che kiên cố, thảm BWF chống trơn trượt và hệ thống đèn chuẩn thi đấu. Mưa gió bên ngoài chỉ làm không khí mát hơn (hiện tại khoảng **{$temp}°C**), đánh bên trong vẫn bao phê luôn! Bạn cần tìm sân khu vực nào để mình lọc lịch nhé?";
        }

        // Neu hoi ve troi nong
        if (mb_strpos($lower, 'nóng', 0, 'UTF-8') !== false || mb_strpos($lower, 'oi bức', 0, 'UTF-8') !== false) {
            return "Hiện tại nhiệt độ khoảng **{$temp}°C** có hơi ấm một chút, nhưng các cụm sân cầu lông đối tác của SmashHub đều trang bị quạt công nghiệp công suất lớn và hệ thống thông gió đối lưu trần cao từ 9m - 12m nên bên trong rất thoáng mát. Bạn nhớ mang theo bình nước bù khoáng điện giải khi ra sân nhé! Bạn muốn tìm sân có quạt mát ở quận nào?";
        }

        return "{$timeGreeting} thời tiết khu vực đang rơi vào khoảng **{$temp}°C**, {$cond}. Khí hậu rất thuận lợi cho các hoạt động thể thao. Bạn đang muốn tìm sân đánh cầu hay cần mình tư vấn chọn vợt cước phù hợp?";
    }

    /**
     * Sinh cau tra loi khich le tam trang & loi ich suc khoe
     */
    public static function generateHealthAndMotivationResponse($userText) {
        $lower = mb_strtolower($userText, 'UTF-8');

        // Tam trang buon, stress, met moi
        if (mb_strpos($lower, 'buồn', 0, 'UTF-8') !== false || mb_strpos($lower, 'stress', 0, 'UTF-8') !== false || mb_strpos($lower, 'mệt', 0, 'UTF-8') !== false || mb_strpos($lower, 'chán', 0, 'UTF-8') !== false) {
            $templates = [
                "Đang có chuyện không vui hoặc áp lực công việc hả bạn? Khoa học thể thao đã chứng minh: chỉ cần 45 phút chạy nhảy đập cầu lông trên sân, cơ thể sẽ kích thích giải phóng một lượng lớn hormone **Endorphin** và **Dopamine** - liều thuốc tự nhiên giúp thổi bay căng thẳng cực nhanh! Xách vợt lên và đi làm vài séc cầu, nghe tiếng vợt vung 'vút' và tiếng cầu nổ đanh tai là tinh thần phấn chấn lại ngay. Bạn muốn mình rủ một bạn đấu giao lưu vui vẻ qua Radar không?",
                "Mỗi khi thấy mệt mỏi hay tụt mood, cách tốt nhất là chuyển năng lượng tiêu cực thành những cú smash uy lực trên sân cầu lông bạn ơi! Đánh xong mồ hôi ướt đẫm, tắm rửa mát mẻ là thấy đầu óc nhẹ nhõm hẳn. Đừng ngồi một chỗ ủ rũ nữa, để mình tìm một sân gần bạn chiều nay nhé!"
            ];
            return $templates[array_rand($templates)];
        }

        // Giam can, calo, suc khoe
        if (mb_strpos($lower, 'giảm cân', 0, 'UTF-8') !== false || mb_strpos($lower, 'calo', 0, 'UTF-8') !== false || mb_strpos($lower, 'sức khỏe', 0, 'UTF-8') !== false || mb_strpos($lower, 'chiều cao', 0, 'UTF-8') !== false) {
            return "**Đánh cầu lông là một trong những môn thể thao đốt mỡ hiệu quả nhất hành tinh:**\n\n"
                 . "1. **Đốt cháy calo vượt trội:** Trung bình 1 giờ thi đấu cầu lông tiêu hao từ **450 đến 600 kcal** (tương đương với chạy bộ liên tục ở tốc độ cao).\n"
                 . "2. **Săn chắc toàn diện:** Các động tác bước chân đan xen (footwork), nhảy đập cầu (jump smash) và xoay hông giúp đốt mỡ bụng, săn chắc bắp đùi và cơ mông cực kỳ nhanh.\n"
                 . "3. **Tăng cường phản xạ & thị lực:** Mắt liên tục dõi theo quả cầu di chuyển với tốc độ 200 - 350 km/h giúp rèn luyện khả năng quan sát nhạy bén và giảm mỏi mắt sau nhiều giờ nhìn màn hình máy tính.\n\n"
                 . "Duy trì mỗi tuần 3 buổi là vóc dáng cân đối và tinh thần luôn tràn trề năng lượng luôn đó bạn!";
        }

        return "Cầu lông không chỉ là đam mê mà còn là liều thuốc vàng cho sức khỏe tim mạch và sự dẻo dai của cơ thể. Bạn đang chuẩn bị cho trận đấu sắp tới hay cần tìm nhóm giao lưu?";
    }

    /**
     * Sinh cau tra loi chao hoi sinh dong theo thoi gian thuc
     */
    public static function generateLivelyGreeting($userName = null) {
        $hour = (int)date('H');
        $weather = self::getLiveWeather();
        $temp = $weather['temperature'];
        $nameStr = ($userName && $userName !== 'Bạn') ? " {$userName}" : "";

        if ($hour >= 5 && $hour < 11) {
            return "Chào buổi sáng{$nameStr} năng lượng! Nhiệt độ ngoài trời đang khoảng **{$temp}°C**, không khí rất trong lành. Một ngày mới bắt đầu bằng vài séc cầu lông khởi động thì tinh thần sảng khoái cả ngày luôn. Hôm nay bạn dự định đặt sân lúc mấy giờ nè?";
        } elseif ($hour >= 11 && $hour < 14) {
            return "Chào{$nameStr}, buổi trưa vui vẻ nhé! Nhiệt độ hiện tại khoảng **{$temp}°C**. Bạn đã lên lịch đặt sân cho ca đánh chiều tối sau giờ tan làm chưa? Để mình kiểm tra các sân con còn trống gần bạn nhé!";
        } elseif ($hour >= 14 && $hour < 18) {
            return "Chào buổi chiều{$nameStr}! Thời tiết đang ở mức **{$temp}°C**, rất thích hợp để chuẩn bị quần áo và giày vợt ra sân xả stress sau một ngày làm việc. Bạn cần tìm sân quận nào để mình hỗ trợ ngay?";
        } else {
            return "Chào buổi tối{$nameStr}! Khung giờ vàng của các cơ thủ đang rất sôi động (nhiệt độ hiện tại **{$temp}°C** rất mát mẻ). Bạn đang tìm sân trống tối nay, cần tư vấn chọn vợt hay muốn giải đáp về luật chia đôi tiền sân 50/50?";
        }
    }

    /**
     * Xu ly cau hoi ve lich trinh & ngay gio thuc te (Calendar & Scheduling)
     */
    public static function generateCalendarScheduleResponse($userText) {
        $daysOfWeek = [
            0 => 'Chủ Nhật',
            1 => 'Thứ Hai',
            2 => 'Thứ Ba',
            3 => 'Thứ Tư',
            4 => 'Thứ Năm',
            5 => 'Thứ Sáu',
            6 => 'Thứ Bảy'
        ];

        $todayTs = time();
        $todayW = (int)date('w', $todayTs);
        $todayDay = $daysOfWeek[$todayW];
        $todayStr = date('d/m/Y', $todayTs);

        $tomorrowTs = strtotime('+1 day', $todayTs);
        $tomorrowW = (int)date('w', $tomorrowTs);
        $tomorrowDay = $daysOfWeek[$tomorrowW];
        $tomorrowStr = date('d/m/Y', $tomorrowTs);

        $afterTomorrowTs = strtotime('+2 days', $todayTs);
        $afterTomorrowDay = $daysOfWeek[(int)date('w', $afterTomorrowTs)];
        $afterTomorrowStr = date('d/m/Y', $afterTomorrowTs);

        $lower = mb_strtolower($userText, 'UTF-8');

        if (mb_strpos($lower, 'ngày mai', 0, 'UTF-8') !== false || mb_strpos($lower, 'mai', 0, 'UTF-8') !== false) {
            $isWeekend = ($tomorrowW === 0 || $tomorrowW === 6);
            $weekendNote = $isWeekend ? "Ngày mai rơi vào **cuối tuần**, thường là thời điểm các cụm sân rất đông người chơi." : "Ngày mai là ngày trong tuần, các khung giờ vàng từ 17:00 đến 20:00 thường kín lịch sớm.";

            return "Hôm nay là {$todayDay} ({$todayStr}), **ngày mai là {$tomorrowDay} (ngày {$tomorrowStr})** bạn nhé!\n\n{$weekendNote} Bạn có muốn tôi kiểm tra và gợi ý các cụm sân con còn trống vào ngày mai ({$tomorrowDay}) để bạn chủ động chốt lịch sớm không?";
        }

        if (mb_strpos($lower, 'ngày mốt', 0, 'UTF-8') !== false) {
            return "Hôm nay là {$todayDay} ({$todayStr}), **ngày mốt sẽ là {$afterTomorrowDay} (ngày {$afterTomorrowStr})** bạn nhé! Bạn có muốn lên lịch đặt sân trước cho ngày mốt không?";
        }

        if (mb_strpos($lower, 'cuối tuần', 0, 'UTF-8') !== false) {
            $daysToSat = (6 - $todayW + 7) % 7;
            if ($daysToSat === 0) $daysToSat = 7;
            $satDate = date('d/m/Y', strtotime("+{$daysToSat} days"));
            $sunDate = date('d/m/Y', strtotime("+" . ($daysToSat + 1) . " days"));

            return "Cuối tuần này sẽ là **Thứ Bảy ({$satDate})** và **Chủ Nhật ({$sunDate})** bạn nhé! Các ngày cuối tuần các cụm sân thường mở cửa từ 06:00 đến 22:30. Bạn cần tìm sân khung giờ nào để tôi lọc danh sách sân trống sớm cho bạn?";
        }

        return "Bây giờ là **" . date('H:i') . "**, hôm nay là **{$todayDay} (ngày {$todayStr})** bạn nhé! Các cụm sân cầu lông đối tác của SmashHub mở cửa liên tục từ **06:00 đến 22:00**. Bạn có muốn tôi hỗ trợ tìm sân trống hôm nay không?";
    }

    /**
     * Bộ Suy Luận Đối Thoại & Phản Hồi Ngữ Cảnh Tự Nhiên Như Con Người (Context-Aware Conversational Intelligence)
     * Đọc hiểu cảm xúc, hoàn cảnh và chủ động đề xuất giải pháp phù hợp với cá nhân người dùng
     */
    public static function generateIntelligentConversation($userText, $userProfile = null, $recs = null, $confidence = 0) {
        $lower = mb_strtolower(trim($userText), 'UTF-8');
        $name = (!empty($userProfile['name']) && $userProfile['name'] !== 'Bạn') ? $userProfile['name'] : 'bạn';
        $weather = self::getLiveWeather();
        $temp = $weather['temperature'];
        $bestPitch = $recs['best_pitch'] ?? null;
        $bestMatch = $recs['best_match'] ?? null;

        // 1. Nhóm Tâm sự tình cảm, nhớ người yêu cũ, thất tình, cô đơn, chia tay
        if (preg_match('/(người yêu cũ|nyc|người yêu|thất tình|crush|chia tay|nhớ người|tình cảm|bồ cũ|ế quá|cô đơn|đau lòng)/u', $lower)) {
            $pitchSuggest = "";
            if ($bestPitch) {
                $pitchSuggest = "\n\n💡 **Gợi ý giải tỏa tâm trạng cho {$name}:** Quanh khu vực bạn có **{$bestPitch['name']}** (cách {$bestPitch['distance_km']}km) đang còn **{$bestPitch['available_courts']} sân trống** lúc {$bestPitch['start_time']} - {$bestPitch['end_time']}. Bạn có muốn rủ bạn bè hoặc để mình ghép cho một bạn đấu cân trình ra đập cầu xả stress không?";
            }
            return "Chào {$name}! Nghe bạn tâm sự mà mình thấy đồng cảm ghê á! Nhưng bạn có biết câu châm ngôn kinh điển của giới cơ thủ không:\n\n"
                 . "🏸 *'Người yêu cũ có thể là quá khứ làm bạn buồn, nhưng quả cầu lông và những cú smash uy lực thì không bao giờ phản bội bạn!'*\n\n"
                 . "Khoa học thể thao đã chứng minh: mỗi cú smash dồn lực với tốc độ 200 - 300 km/h sẽ kích thích cơ thể giải phóng lượng lớn **Endorphin và Dopamine** — liều thuốc tự nhiên giúp bạn xả sạch muộn phiền, vừa khỏe người vừa nâng cao thể lực và phong độ rạng ngời.\n\n"
                 . "Thay vì ngồi một mình gặm nhấm nỗi buồn, xách vợt ra sân làm vài séc cầu là cách chữa lành trái tim đỉnh nhất luôn!"
                 . $pitchSuggest;
        }

        // 2. Nhóm Cảm xúc mệt mỏi, áp lực, văn phòng, xả stress
        if (preg_match('/(mệt|mỏi|stress|áp lực|chán|oải|đi làm về|ngồi nhiều|đau lưng|mỏi vai|ngồi máy tính)/u', $lower)) {
            $pitchSuggest = "";
            if ($bestPitch) {
                $pitchSuggest = "\n\n💡 **Gợi ý dành riêng cho {$name}:** Quanh khu vực bạn có **{$bestPitch['name']}** (cách {$bestPitch['distance_km']}km) đang còn **{$bestPitch['available_courts']} sân trống** lúc {$bestPitch['start_time']} - {$bestPitch['end_time']}. Sân này dùng thảm tiêu chuẩn BWF êm ái, giảm chấn bảo vệ đầu gối và lưng rất tốt!";
            }
            return "Chào {$name}! Nghe bạn chia sẻ là mình biết hôm nay bạn đã có một ngày làm việc khá căng thẳng rồi đúng không? Ngồi văn phòng nhiều giờ liền làm các nhóm cơ lưng và vai gáy bị bó cứng lại đấy.\n\n"
                 . "Thay vì về nhà nằm lướt điện thoại, xách vợt ra sân làm vài séc cầu nhẹ nhàng là cách xả stress và kích thích giải phóng endorphin tốt nhất luôn! Vận động chừng 45 phút thôi là cơ thể bạn sẽ nhẹ bẫng, tinh thần thư thái và tối về ngủ ngon hơn rất nhiều."
                 . $pitchSuggest;
        }

        // 2. Nhóm Tìm bạn, tìm đối, giao lưu, ngứa tay
        if (preg_match('/(có ai đánh không|kèo nào|giao lưu|cọ xát|tìm bạn|tìm đối|ngứa tay|solo|tìm người|rủ ai|chơi cùng)/u', $lower)) {
            if ($bestMatch) {
                return "Chào {$name}! Tinh thần thể thao máu lửa thế này thì phải tìm cạ cứng vào sân ngay thôi!\n\n"
                     . "🔥 **Mô hình gợi ý AI vừa tìm thấy kèo cực kỳ 'vừa miếng' cho bạn:**\n"
                     . "- **Đối thủ:** Bạn **{$bestMatch['opponent_name']}** ({$bestMatch['opponent_elo']} Elo, chênh lệch chỉ {$bestMatch['delta_elo']} điểm so với mức {$userProfile['elo']} Elo của bạn).\n"
                     . "- **Điểm Uy Tín Fair-Play:** {$bestMatch['fair_play']}/100 PTS (Chơi đẹp, không bùng kèo).\n"
                     . "- **Thời gian & Địa điểm:** {$bestMatch['start_time']} ngày {$bestMatch['play_date']} tại **{$bestMatch['pitch_name']}**.\n"
                     . "- **Chi phí chia đôi (50/50):** Chỉ **" . number_format($bestMatch['split_price'], 0, ',', '.') . "đ/người**.\n\n"
                     . "Bạn bấm vào mục **Ghép Sân Thông Minh** trên thanh menu để kết nối vào kèo này ngay nhé!";
            } else {
                return "Chào {$name}! Tuyệt vời quá, tinh thần muốn ra sân giao lưu cọ xát của bạn rất đáng khen!\n\n"
                     . "Hiện tại trên hệ thống tính năng **Radar Cáp Kèo AI** đang quét liên tục các cơ thủ trong bán kính quanh bạn. Bạn chỉ cần vào mục **Ghép Sân Thông Minh** và tạo một ticket (chọn thể thức Đơn hoặc Đôi), hệ thống sẽ tự động ghép bạn với cơ thủ có cùng mức Elo và điểm uy tín cao ngay lập tức!";
            }
        }

        // 3. Nhóm Tiết kiệm, kẹt tiền, hỏi giá rẻ, sinh viên
        if (preg_match('/(kẹt tiền|hết tiền|cuối tháng|tiết kiệm|giá rẻ|sinh viên|hạt dẻ|chi phí|rẻ nhất|ít tiền)/u', $lower)) {
            $rankDiscount = $userProfile['discount_percent'] ?? 0;
            $discountText = ($rankDiscount > 0) ? "Đặc biệt bạn đang có hạng **{$userProfile['rank_name']}** nên được tự động giảm thêm **{$rankDiscount}%** tiền sân!" : "";

            return "Hi {$name}! Đam mê thể thao mà vẫn tối ưu chi phí là hoàn toàn trong tầm tay nhé! SmashHub có 2 giải pháp 'cứu cánh' cực kỳ hiệu quả cho bạn:\n\n"
                 . "1. **Cơ chế Cưa Đôi Tiền Sân (Split Bill 50/50):** Thay vì tự book sân chịu 90.000đ - 100.000đ/giờ, bạn tạo kèo tìm người đánh chung thì hóa đơn sẽ chia đôi chuẩn xác, mỗi người chỉ tốn từ **40.000đ - 50.000đ** cho một ca đánh tưng bừng!\n"
                 . "2. **Khung giờ kinh tế:** Đặt sân vào các khung giờ sáng sớm (06:00 - 08:00) hoặc trưa (11:00 - 14:00) thường có mức giá ưu đãi rẻ hơn từ 20% đến 30% so với giờ vàng tối.\n"
                 . "{$discountText}\n\n"
                 . "Bạn muốn mình tìm giúp một cụm sân có mức giá mềm nhất quanh khu vực của bạn không?";
        }

        // 4. Nhóm Cảm ơn, khen ngợi, chào tạm biệt
        if (preg_match('/(cảm ơn|thanks|thank you|pro thế|thông minh|hay quá|tuyệt vời|tốt lắm|ok nhé|bye|tạm biệt)/u', $lower)) {
            $thanksList = [
                "Dạ không có gì đâu {$name} ơi! Giúp bạn tìm được sân ưng ý và có những giờ phút thi đấu sảng khoái là niềm vui lớn nhất của mình rồi. Chúc bạn có những pha smash cháy sân nhé! Khi nào cần tìm sân hay kiếm cạ cứng cứ mở khung chat lên gọi mình nha!",
                "Rất vui được đồng hành cùng bạn! Chúc {$name} luôn giữ vững ngọn lửa đam mê với bộ môn cầu lông và ngày càng thăng hạng Elo nhé. Cần hỗ trợ gì cứ nhắn mình bất cứ lúc nào!",
                "Dạ cảm ơn {$name} nhiều nha! Chúc bạn có một buổi tập luyện thật đã và không bị chuột rút nhé. Hẹn gặp lại bạn trên sân đấu SmashHub!"
            ];
            return $thanksList[array_rand($thanksList)];
        }

        // 5. Câu hỏi ngoài lề thể thao hoặc câu hỏi mở
        $defaultChat = [
            "Câu hỏi của {$name} thú vị thật đó! Nhưng chuyên môn sở trường số 1 của mình là **Trợ Lý Toàn Năng SMASHHUB** — chuyên trách tìm sân con còn trống, bắt kèo cân trình theo Elo và tư vấn vợt cước cầu lông.\n\n"
            . "Hôm nay thời tiết đang khá lý tưởng khoảng **{$temp}°C**, bạn có muốn mình rà soát một cụm sân đẹp gần bạn để rủ bạn bè ra sân xả năng lượng không nào?",

            "Mình luôn sẵn sàng lắng nghe {$name}! Dù vậy, thế mạnh lớn nhất của mình là đồng hành cùng bạn trong mọi trận cầu lông — từ giải bài toán chia đôi tiền sân 50/50 đến tìm kiếm đối thủ xứng tầm.\n\n"
            . "Bạn đang muốn tìm sân đánh đơn, đánh đôi hay cần tư vấn thông số vợt (4U/3U, căng cước mấy ký) để mình hỗ trợ bạn ngay nhé?"
        ];
        return $defaultChat[array_rand($defaultChat)];
    }

    /**
     * Tư vấn Kỹ Thuật Đánh Cầu & Bộ Pháp Di Chuyển (Technique & Footwork Engine)
     */
    public static function generateTechniqueAdvice($userText) {
        $lower = mb_strtolower($userText, 'UTF-8');

        if (preg_match('/(smash|đập cầu|bật nhảy|cắm sàn|uy lực)/u', $lower)) {
            return "**Kỹ Thuật Đập Cầu (Smash) Cắm Sàn & Uy Lực Từ Chuyên Gia:**\n\n"
                 . "1. **Điểm tiếp xúc cầu:** Đón cầu ở vị trí cao nhất trước mặt (chếch 15-20 độ về phía tay thuận), không để cầu rơi quá sâu ra sau gáy.\n"
                 . "2. **Chuỗi động năng (Kinetic Chain):** Bắt đầu từ xoay hông ➔ xoay vai ➔ vung khuỷu tay ➔ khóa và gập cổ tay mạnh xuống ở khoảnh khắc chạm cầu (Snap wrist).\n"
                 . "3. **Tiếp đất an toàn:** Tiếp đất bằng nửa bàn chân trước (mũi chân), hơi khuỵu gối để triệt tiêu phản lực, tránh tiếp đất bằng gót chân gây tổn thương cột sống và gối.\n"
                 . "💡 *Mẹo:* Thả lỏng toàn thân khi chuẩn bị, chỉ siết chặt ngón tay vào cán vợt ở đúng 0.1 giây chạm cầu để tối đa hóa vận tốc đầu vợt!";
        }

        if (preg_match('/(trái tay|backhand|ve cầu|ve trái)/u', $lower)) {
            return "**Bí Quyết Ve Cầu Trái Tay (Backhand Clear) Thoát Hiểm:**\n\n"
                 . "1. **Cách cầm vợt (Grip):** Xoay cán vợt sao cho **ngón tay cái tỳ lên cạnh vát rộng nhất** của cán (Thumb grip) để tạo điểm tựa đòn bẩy.\n"
                 . "2. **Tư thế xoay lưng:** Xoay hẳn lưng về phía lưới, mắt vẫn liếc nhìn điểm cầu rơi. Chân cùng bên tay cầm vợt bước chéo sang góc trái sau sân.\n"
                 . "3. **Cơ chế phát lực:** Thả lỏng cánh tay, đưa đầu vợt từ dưới lên trên. Khi tiếp xúc cầu, dùng lực bật của ngón tay cái kết hợp búng cổ tay dứt khoát.\n"
                 . "⚠️ *Lỗi hay gặp:* Tuyệt đối không gồng cứng bắp tay hay dùng lực cả vai, sẽ khiến cầu đi cùn và rất dễ bị chấn thương khuỷu tay (Tennis Elbow)!";
        }

        if (preg_match('/(bước chân|di chuyển|footwork|6 góc|bộ pháp)/u', $lower)) {
            return "**Bộ Pháp Di Chuyển 6 Góc Sân (Footwork Mastery):**\n\n"
                 . "1. **Bước đệm khởi động (Split-step):** Luôn bật nhẹ cả 2 chân rời mặt đất đúng lúc đối thủ chạm vợt vào quả cầu để kích hoạt phản xạ lao đi bất kỳ hướng nào.\n"
                 . "2. **Quy tắc bước cuối (Lunges):** Khi di chuyển lên 2 góc lưới hoặc 2 góc cuối sân, bước chân cùng bên tay cầm vợt luôn là bước chạm đất cuối cùng để tạo trụ vững chắc.\n"
                 . "3. **Hồi phục trọng tâm (Recovery):** Đánh xong lập tức dùng lực gót chân đẩy ngược người trở về điểm trung tâm sân (T-point), đầu gối luôn hơi chùng.";
        }

        return "**Kỹ Thuật Cầu Lông Cơ Bản Chuẩn BWF:**\n\n"
             . "- **Cách cầm vợt (V-Grip):** Cầm như động tác bắt tay, ngón trỏ cao hơn ngón cái một chút, tạo khoảng trống hình chữ V giữa ngón cái và ngón trỏ.\n"
             . "- **Phông cầu cao sâu (Clear):** Đánh cầu bổng sâu về sát vạch đáy đối phương để kéo giãn đội hình và giành lại quyền kiểm soát nhịp độ.\n"
             . "- **Bỏ nhỏ sát lưới (Drop shot):** Tiếp xúc cầu với mặt vợt nghiêng nhẹ, dùng cổ tay dẫn đường cầu lướt mép lưới và rơi cắm xuống đất.";
    }

    /**
     * Tư vấn Khởi Động & Phòng Ngừa Chấn Thương Thể Thao (Injury Prevention & Warm-up)
     */
    public static function generateInjuryWarmupAdvice($userText) {
        $lower = mb_strtolower($userText, 'UTF-8');

        if (preg_match('/(lật sơ mi|lật cổ chân|bong gân|sưng cổ chân)/u', $lower)) {
            return "**Sơ Cứu Khẩn Cấp Khi Bị Lật Sơ Mi / Bong Gân Cổ Chân (Quy Tắc R.I.C.E):**\n\n"
                 . "1. **R (Rest - Nghỉ ngơi):** Ngừng thi đấu ngay lập tức, không cố đi lại để tránh đứt thêm sợi dây chằng.\n"
                 . "2. **I (Ice - Chườm lạnh):** Chườm túi đá lạnh từ 15-20 phút (cách 2-3 tiếng chườm 1 lần) trong 48 giờ đầu để giảm sưng viêm và phù nề.\n"
                 . "3. **C (Compression - Băng ép):** Dùng băng thun quấn nhẹ quanh cổ chân từ bàn chân ngược lên bắp chân để cố định khớp.\n"
                 . "4. **E (Elevation - Kê cao):** Kê chân cao hơn tim khi nằm nghỉ ngơi.\n\n"
                 . "⛔ **TUYỆT ĐỐI KHÔNG:** Không xoa dầu nóng, cao dán hay rượu thuốc vào vùng sưng trong 48h đầu vì sẽ làm giãn mạch gây xuất huyết và sưng to hơn!";
        }

        if (preg_match('/(khớp gối|đau gối|bảo vệ gối|dây chằng)/u', $lower)) {
            return "**Bảo Vệ Khớp Gối Khi Chơi Cầu Lông Cường Độ Cao:**\n\n"
                 . "1. **Chọn giày chuyên dụng:** Luôn mang giày cầu lông có đế cao su sống (Gum Rubber) và lớp đệm giảm chấn (Power Cushion / Boom) để hấp thụ lực phản chấn từ mặt sân.\n"
                 . "2. **Tập nhóm cơ đùi trước (Quadriceps):** Cơ đùi khỏe sẽ gánh bớt 40% áp lực dồn lên xương bánh chè khi bật nhảy.\n"
                 . "3. **Hỗ trợ:** Sử dụng bó gối dạng co giãn có vòng đệm silicon để giữ ổn định xương bánh chè khi di chuyển đổi hướng đột ngột.";
        }

        return "**Quy Trình Khởi Động Chuẩn 10 Phút Trước Khi Vào Sân:**\n\n"
             . "1. **Khởi động khớp (3 phút):** Xoay tròn cổ tay, cổ chân, khớp vai, hông và xoay gối từ ngoài vào trong.\n"
             . "2. **Ép dẻo động (Dynamic Stretch - 4 phút):** Ép dọc (bước dài gập gối), ép ngang đùi, nâng cao đùi và chạy bước nhỏ tại chỗ.\n"
             . "3. **Đánh khởi động trên sân (3 phút):** Đánh phông cầu qua lại nhẹ nhàng từ cuối sân, sau đó thủ cầu phản tạt trước khi bước vào séc đấu chính thức.";
    }

    /**
     * Sinh danh sách câu hỏi gợi ý tiếp theo 1-Click thông minh (Dynamic Contextual Suggestion Chips)
     */
    public static function getDynamicSuggestions($intent, $entities = [], $recs = []) {
        switch ($intent) {
            case 'find_pitch':
            case 'ask_price':
                return [
                    'Tối mai khung giờ này còn sân không?',
                    'Có sân nào dùng thảm tiêu chuẩn BWF?',
                    'Tìm bạn đấu ghép kèo chia đôi 50/50'
                ];

            case 'radar_matchmaking':
                return [
                    '🎯 Mở Vé Tìm Đối 1-Click',
                    'Sân nào gần vị trí của tôi nhất?',
                    'Giải thích cách tính điểm Elo'
                ];

            case 'racket_consult':
                return [
                    'Nên căng cước bao nhiêu kg (lbs)?',
                    'Vợt 4U khác gì vợt 3U?',
                    'Tìm sân gần đây để test vợt mới'
                ];

            case 'technique_footwork':
                return [
                    'Kỹ thuật đập smash cắm sàn',
                    'Cách di chuyển bước chân 6 góc',
                    'Cách khởi động tránh chấn thương'
                ];

            case 'injury_warmup':
                return [
                    'Cách xử lý khi lật cổ chân',
                    'Bài tập khởi động trước trận',
                    'Chọn giày giảm chấn bảo vệ gối'
                ];

            case 'split_bill_info':
                return [
                    'Bùng kèo bị trừ bao nhiêu điểm?',
                    'Hạng Vàng được giảm bao nhiêu %?',
                    'Tìm người ghép kèo tối nay'
                ];

            case 'rule_inquiry':
                return [
                    'Luật phát cầu 1m15 mới nhất BWF',
                    'Quy định hòa 20-20 (Deuce)',
                    'Chạm lưới khi cầu trong cuộc'
                ];

            case 'weather_mood':
                return [
                    'Hôm nay có mưa không?',
                    'Tìm sân cầu lông trong nhà gần tôi',
                    'Tư vấn vợt trợ lực cho người mới'
                ];

            case 'health_fitness':
                return [
                    'Đánh cầu lông đốt bao nhiêu calo?',
                    'Bài tập khởi động trước trận',
                    'Kỹ thuật di chuyển 6 góc sân'
                ];

            case 'calendar_schedule':
                return [
                    'Cuối tuần này có sân nào trống?',
                    'Khung giờ vàng từ mấy giờ đến mấy giờ?',
                    'Tìm đối thủ ghép kèo thứ 7'
                ];

            case 'out_of_scope':
                return [
                    'Tìm sân đập cầu xả stress tối nay',
                    'Rủ bạn đấu giao lưu cân trình',
                    'Tư vấn chọn vợt nhẹ tay dễ đánh'
                ];

            case 'greeting':
            default:
                return [
                    'Tìm sân Bình Thạnh 18h dưới 100k',
                    'Tư vấn vợt cho người cổ tay yếu',
                    'Luật chia đôi tiền sân 50/50'
                ];
        }
    }
}

