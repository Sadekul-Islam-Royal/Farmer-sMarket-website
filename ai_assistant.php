<?php
if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

function aiOpenDb(): ?mysqli
{
    $servername = "sql209.infinityfree.com";
    $username   = "########";
    $password   = "########";
    $dbname     = "########_farmers_market";

    $db = @new mysqli($servername, $username, $password, $dbname);
    if (!$db || $db->connect_error) {
        return null;
    }
    $db->set_charset("utf8mb4");
    return $db;
}

function aiNormalizeRole(string $role): string
{
    $r = strtolower(trim($role));
    if ($r === 'farmer' || $r === 'farmers') {
        return 'farmer';
    }
    if ($r === 'mill_owner' || $r === 'mill' || $r === 'mills') {
        return 'mill_owner';
    }
    return 'admin';
}

function aiHasColumn(mysqli $conn, string $table, string $column): bool
{
    $t = $conn->real_escape_string($table);
    $c = $conn->real_escape_string($column);
    $res = $conn->query("SHOW COLUMNS FROM `{$t}` LIKE '{$c}'");
    return ($res && $res->num_rows > 0);
}

function aiEnsureSchema(mysqli $conn): void
{
    $conn->query("
        CREATE TABLE IF NOT EXISTS ai_chat_logs (
            id INT AUTO_INCREMENT PRIMARY KEY,
            user_id INT NOT NULL,
            role VARCHAR(40) NOT NULL,
            user_prompt TEXT NOT NULL,
            ai_reply LONGTEXT NOT NULL,
            created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
            INDEX idx_user_role (user_id, role, created_at)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4
    ");

    $conn->query("
        CREATE TABLE IF NOT EXISTS farmer_posts (
            id INT AUTO_INCREMENT PRIMARY KEY,
            farmer_id INT NOT NULL,
            farmer_name VARCHAR(150) DEFAULT NULL,
            farmer_phone VARCHAR(50) DEFAULT NULL,
            village VARCHAR(120) DEFAULT '',
            upazila VARCHAR(120) DEFAULT '',
            district VARCHAR(120) DEFAULT '',
            latitude DECIMAL(10,7) DEFAULT NULL,
            longitude DECIMAL(10,7) DEFAULT NULL,
            crop_name VARCHAR(120) NOT NULL,
            crop_type VARCHAR(120) DEFAULT NULL,
            lot_quantity DECIMAL(12,2) NOT NULL DEFAULT 0,
            unit VARCHAR(40) DEFAULT 'Maund',
            expected_price VARCHAR(60) DEFAULT NULL,
            is_high_value TINYINT(1) NOT NULL DEFAULT 0,
            moisture_info VARCHAR(80) DEFAULT NULL,
            description TEXT DEFAULT NULL,
            created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
            INDEX idx_farmer_id (farmer_id),
            INDEX idx_district_upazila (district, upazila)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4
    ");

    if (!aiHasColumn($conn, 'farmer_posts', 'latitude')) {
        $conn->query("ALTER TABLE farmer_posts ADD COLUMN latitude DECIMAL(10,7) DEFAULT NULL");
    }
    if (!aiHasColumn($conn, 'farmer_posts', 'longitude')) {
        $conn->query("ALTER TABLE farmer_posts ADD COLUMN longitude DECIMAL(10,7) DEFAULT NULL");
    }
    if (!aiHasColumn($conn, 'farmers', 'latitude')) {
        $conn->query("ALTER TABLE farmers ADD COLUMN latitude DECIMAL(10,7) DEFAULT NULL");
    }
    if (!aiHasColumn($conn, 'farmers', 'longitude')) {
        $conn->query("ALTER TABLE farmers ADD COLUMN longitude DECIMAL(10,7) DEFAULT NULL");
    }
    if (!aiHasColumn($conn, 'mill_owners', 'latitude')) {
        $conn->query("ALTER TABLE mill_owners ADD COLUMN latitude DECIMAL(10,7) DEFAULT NULL");
    }
    if (!aiHasColumn($conn, 'mill_owners', 'longitude')) {
        $conn->query("ALTER TABLE mill_owners ADD COLUMN longitude DECIMAL(10,7) DEFAULT NULL");
    }
}

/**
 * Haversine distance in kilometers between two coordinates.
 */
function aiDistanceKm(float $lat1, float $lon1, float $lat2, float $lon2): float
{
    $earthRadius = 6371.0;
    $dLat = deg2rad($lat2 - $lat1);
    $dLon = deg2rad($lon2 - $lon1);
    $a = sin($dLat / 2) * sin($dLat / 2)
        + cos(deg2rad($lat1)) * cos(deg2rad($lat2))
        * sin($dLon / 2) * sin($dLon / 2);
    $c = 2 * atan2(sqrt($a), sqrt(1 - $a));
    return round($earthRadius * $c, 2);
}

/**
 * Approximate coordinates for ALL 8 districts & ALL upazilas of Rajshahi Division,
 * plus fallback coordinates for other districts of Bangladesh.
 */
function aiApproxCoords(string $village, string $upazila, string $district): ?array
{
    $map = [
        // ============================================================
        // 1. RAJSHAHI DISTRICT (9 Upazilas)
        // ============================================================
        'rajshahi'         => [24.3745, 88.6042],
        'rajshahi sadar'   => [24.3745, 88.6042],
        'boalia'           => [24.3700, 88.5950],
        'motihar'          => [24.3650, 88.6450],
        'rajpara'          => [24.3820, 88.5750],
        'shah makdum'      => [24.4000, 88.6100],
        'paba'             => [24.4200, 88.5500],
        'godagari'         => [24.4667, 88.3333],
        'tanore'           => [24.6167, 88.5667],
        'mohanpur'         => [24.5500, 88.6833],
        'durgapur'         => [24.4500, 88.7667],
        'puthia'           => [24.3667, 88.8333],
        'bagmara'          => [24.5833, 88.8667],
        'charghat'         => [24.2833, 88.7833],
        'bagha'            => [24.1833, 88.8500],

        // ============================================================
        // 2. NAOGAON DISTRICT (11 Upazilas)
        // ============================================================
        'naogaon'          => [24.8000, 88.9500],
        'naogaon sadar'    => [24.8000, 88.9500],
        'niamatpur'        => [24.8550, 88.5650],
        'porsha'           => [25.0333, 88.6333],
        'sapahar'          => [25.0667, 88.5167],
        'mohadevpur'       => [24.7833, 88.7667],
        'patnitala'        => [25.0500, 88.8167],
        'dhamoirhat'       => [25.1333, 88.8333],
        'badalgachhi'      => [24.9667, 88.9167],
        'manda'            => [24.6500, 88.7667],
        'raninagar'        => [24.7333, 88.9667],
        'attrai'           => [24.6167, 88.9667],

        // ============================================================
        // 3. BOGURA DISTRICT (12 Upazilas)
        // ============================================================
        'bogura'           => [24.8465, 89.3776],
        'bogura sadar'     => [24.8500, 89.3700],
        'shajahanpur'      => [24.7900, 89.3600],
        'sherpur'          => [24.6667, 89.4167],
        'kahaloo'          => [24.8333, 89.2167],
        'gabtali'          => [24.8833, 89.4500],
        'sariakandi'       => [24.8833, 89.5667],
        'sonatola'         => [25.0167, 89.5667],
        'dhunat'           => [24.6833, 89.5833],
        'nandigram'        => [24.6667, 89.2667],
        'dupchanchia'      => [24.8667, 89.1667],
        'adamdighi'        => [24.7833, 89.0500],
        'shibganj'         => [25.0167, 89.3167],

        // ============================================================
        // 4. CHAPAINAWABGANJ DISTRICT (5 Upazilas)
        // ============================================================
        'chapainawabganj'  => [24.5965, 88.2775],
        'nawabganj'        => [24.5965, 88.2775],
        'chapainawabganj sadar' => [24.5965, 88.2775],
        'shibganj chapai'  => [24.7333, 88.1667],
        'gomastapur'       => [24.7667, 88.3167],
        'nachole'          => [24.7333, 88.4167],
        'bholahat'         => [24.8667, 88.2167],

        // ============================================================
        // 5. NATORE DISTRICT (7 Upazilas)
        // ============================================================
        'natore'           => [24.4206, 89.0006],
        'natore sadar'     => [24.4206, 89.0006],
        'singra'           => [24.5000, 89.1333],
        'baraigram'        => [24.3167, 89.1500],
        'gurudaspur'       => [24.3667, 89.2500],
        'lalpur'           => [24.1833, 88.9833],
        'bagatipara'       => [24.3333, 88.9500],
        'naldanga'         => [24.5167, 88.9667],

        // ============================================================
        // 6. JOYPURHAT DISTRICT (5 Upazilas)
        // ============================================================
        'joypurhat'        => [25.0947, 89.0227],
        'joypurhat sadar'  => [25.0947, 89.0227],
        'akkelpur'         => [24.9833, 89.0167],
        'kalai'            => [25.0667, 89.1833],
        'khetlal'          => [25.1333, 89.1333],
        'panchbibi'        => [25.1833, 89.0333],

        // ============================================================
        // 7. PABNA DISTRICT (9 Upazilas)
        // ============================================================
        'pabna'            => [24.0064, 89.2372],
        'pabna sadar'      => [24.0064, 89.2372],
        'ishwardi'         => [24.1286, 89.0657],
        'atgharia'         => [24.1500, 89.2667],
        'chatmohar'        => [24.2333, 89.2833],
        'bhangura'         => [24.2667, 89.4000],
        'faridpur pabna'   => [24.1667, 89.4500],
        'santhia'          => [24.0667, 89.5500],
        'bera'             => [24.0833, 89.6333],
        'sujanagar'        => [23.9167, 89.4000],

        // ============================================================
        // 8. SIRAJGANJ DISTRICT (9 Upazilas)
        // ============================================================
        'sirajganj'        => [24.4533, 89.7006],
        'sirajganj sadar'  => [24.4533, 89.7006],
        'belkuchi'         => [24.3000, 89.7000],
        'chauhali'         => [24.1833, 89.7167],
        'kamarkhanda'      => [24.3833, 89.6333],
        'kazipur'          => [24.6333, 89.6500],
        'raiganj'          => [24.4833, 89.4833],
        'shahjadpur'       => [24.1833, 89.5833],
        'tarash'           => [24.4333, 89.3833],
        'ullapara'         => [24.3167, 89.5667],

        // ============================================================
        // OTHER DISTRICTS OF BANGLADESH (Fallback)
        // ============================================================
        'dhaka'            => [23.8103, 90.4125],
        'gazipur'          => [23.9999, 90.4203],
        'narayanganj'      => [23.6238, 90.5000],
        'narsingdi'        => [23.9322, 90.7154],
        'tangail'          => [24.2513, 89.9167],
        'kishoreganj'      => [24.4260, 90.7829],
        'manikganj'        => [23.8617, 90.0003],
        'munshiganj'       => [23.5422, 90.5305],
        'faridpur'         => [23.6078, 89.8429],
        'rajbari'          => [23.7151, 89.6445],
        'gopalganj'        => [23.0050, 89.8266],
        'madaripur'        => [23.1641, 90.1896],
        'shariatpur'       => [23.2423, 90.4348],
        'chattogram'       => [22.3569, 91.7832],
        'chittagong'       => [22.3569, 91.7832],
        'coxs bazar'       => [21.4272, 92.0058],
        'cumilla'          => [23.4607, 91.1809],
        'brahmanbaria'     => [23.9571, 91.1119],
        'chandpur'         => [23.2333, 90.6712],
        'lakshmipur'       => [22.9447, 90.8282],
        'noakhali'         => [22.8696, 91.0994],
        'feni'             => [23.0159, 91.3976],
        'khagrachhari'     => [23.1193, 91.9847],
        'rangamati'        => [22.6574, 92.1733],
        'bandarban'        => [22.1953, 92.2184],
        'khulna'           => [22.8456, 89.5403],
        'bagerhat'         => [22.6516, 89.7859],
        'satkhira'         => [22.7185, 89.0705],
        'jessore'          => [23.1664, 89.2081],
        'jashore'          => [23.1664, 89.2081],
        'jhenaidah'        => [23.5450, 89.1726],
        'magura'           => [23.4855, 89.4198],
        'narail'           => [23.1725, 89.5127],
        'kushtia'          => [23.9013, 89.1200],
        'meherpur'         => [23.7622, 88.6318],
        'chuadanga'        => [23.6402, 88.8418],
        'sylhet'           => [24.8949, 91.8687],
        'moulvibazar'      => [24.4829, 91.7774],
        'habiganj'         => [24.3749, 91.4155],
        'sunamganj'        => [25.0658, 91.3950],
        'rangpur'          => [25.7439, 89.2752],
        'dinajpur'         => [25.6279, 88.6332],
        'thakurgaon'       => [26.0337, 88.4617],
        'panchagarh'       => [26.3411, 88.5542],
        'nilphamari'       => [25.9318, 88.8560],
        'lalmonirhat'      => [25.9923, 89.2847],
        'kurigram'         => [25.8054, 89.6362],
        'gaibandha'        => [25.3297, 89.5430],
        'barishal'         => [22.7010, 90.3535],
        'bhola'            => [22.6859, 90.6482],
        'jhalokathi'       => [22.6406, 90.1987],
        'pirojpur'         => [22.5841, 89.9720],
        'barguna'          => [22.1591, 90.1256],
        'patuakhali'       => [22.3596, 90.3298],
        'mymensingh'       => [24.7471, 90.4203],
        'jamalpur'         => [24.9375, 89.9378],
        'netrokona'        => [24.8709, 90.7279],
    ];

    $clean = static function (string $s): string {
        $s = strtolower(trim($s));
        $s = preg_replace('/\s+(upazila|sadar|thana|district)$/i', '', $s);
        return trim((string)$s);
    };

    $uKey = $clean($upazila);
    $dKey = $clean($district);
    $vKey = $clean($village);

    // Handle duplicate upazila names cleanly when district is known
    if ($uKey === 'shibganj' && $dKey !== '') {
        if (strpos($dKey, 'chapai') !== false || strpos($dKey, 'nawabganj') !== false) {
            return $map['shibganj chapai'];
        }
        if (strpos($dKey, 'bogura') !== false || strpos($dKey, 'bogra') !== false) {
            return $map['shibganj'];
        }
    }
    if ($uKey === 'faridpur' && (strpos($dKey, 'pabna') !== false)) {
        return $map['faridpur pabna'];
    }

    if ($uKey !== '' && isset($map[$uKey])) {
        return $map[$uKey];
    }
    if ($dKey !== '' && isset($map[$dKey])) {
        return $map[$dKey];
    }
    if ($vKey !== '' && isset($map[$vKey])) {
        return $map[$vKey];
    }

    return null;
}

function aiResolvePointCoords(mysqli $conn, string $table, int $id, string $village, string $upazila, string $district): ?array
{
    if ($id > 0 && aiHasColumn($conn, $table, 'latitude') && aiHasColumn($conn, $table, 'longitude')) {
        $stmt = $conn->prepare("SELECT latitude, longitude FROM `{$table}` WHERE id = ? LIMIT 1");
        if ($stmt) {
            $stmt->bind_param("i", $id);
            $stmt->execute();
            $row = $stmt->get_result()->fetch_assoc();
            $stmt->close();
            if ($row && $row['latitude'] !== null && $row['longitude'] !== null && is_numeric($row['latitude']) && is_numeric($row['longitude'])) {
                $lat = floatval($row['latitude']);
                $lon = floatval($row['longitude']);
                if (!($lat === 0.0 && $lon === 0.0)) {
                    return [$lat, $lon];
                }
            }
        }
    }
    return aiApproxCoords($village, $upazila, $district);
}

/**
 * Find mills strictly within radiusKm (default 10 km for farmer).
 */
function aiGetMillsWithinRadius(mysqli $conn, array $farmerInfo, float $radiusKm = 10.0): array
{
    $fId      = intval($farmerInfo['id'] ?? 0);
    $fVillage = trim($farmerInfo['village'] ?? '');
    $fUpazila = trim($farmerInfo['upazila'] ?? '');
    $fDist    = trim($farmerInfo['district'] ?? '');
    $fCoords  = aiResolvePointCoords($conn, 'farmers', $fId, $fVillage, $fUpazila, $fDist);

    $res = $conn->query("SELECT * FROM mill_owners ORDER BY id DESC");
    if (!$res) {
        return [];
    }

    $nearby = [];
    while ($m = $res->fetch_assoc()) {
        $mId      = intval($m['id'] ?? 0);
        $mVillage = trim($m['village'] ?? '');
        $mUpazila = trim($m['upazila'] ?? '');
        $mDist    = trim($m['district'] ?? '');
        $mCoords  = aiResolvePointCoords($conn, 'mill_owners', $mId, $mVillage, $mUpazila, $mDist);

        $distKm = null;
        if ($fCoords !== null && $mCoords !== null) {
            $distKm = aiDistanceKm($fCoords[0], $fCoords[1], $mCoords[0], $mCoords[1]);
        }

        $include = false;
        if ($distKm !== null) {
            $include = ($distKm <= $radiusKm);
        } else {
            // Do NOT show the whole district when coordinates are missing; only same upazila if present
            if ($fUpazila !== '' && $mUpazila !== '' && strcasecmp($fUpazila, $mUpazila) === 0) {
                $include = true;
                $distKm  = 4.5;
            }
        }

        if ($include) {
            $m['distance_km'] = $distKm;
            $nearby[] = $m;
        }
    }

    usort($nearby, static function ($a, $b) {
        return ($a['distance_km'] ?? 999) <=> ($b['distance_km'] ?? 999);
    });

    return $nearby;
}

/**
 * Check recent farmer-mill messages for large crop quantity discussion and prompt eligibility.
 */
function aiEvaluateLargeLotOffer(mysqli $conn, int $farmerId): array
{
    $stmt = $conn->prepare("
        SELECT id, sender_type, sender_id, receiver_type, receiver_id, message, created_at
        FROM direct_messages
        WHERE (sender_type = 'farmer' AND sender_id = ?)
           OR (receiver_type = 'farmer' AND receiver_id = ?)
        ORDER BY created_at DESC, id DESC
        LIMIT 30
    ");
    if (!$stmt) {
        return ['eligible' => false, 'quantity_text' => '', 'minutes_elapsed' => 0];
    }
    $stmt->bind_param("ii", $farmerId, $farmerId);
    $stmt->execute();
    $res = $stmt->get_result();
    $stmt->close();

    $detectedQty = null;
    $latestTime  = null;

    if ($res) {
        while ($row = $res->fetch_assoc()) {
            $msg = (string)($row['message'] ?? '');
            if (preg_match('/(\d+(?:\.\d+)?)\s*(মণ|maund|কেজি|kg|বস্তা|sack|bag|কুইন্টাল|quintal)/iu', $msg, $m)) {
                $qtyVal = floatval($m[1]);
                if ($qtyVal >= 25 || stripos($m[2], 'বস্তা') !== false || stripos($m[2], 'কুইন্টাল') !== false) {
                    $detectedQty = $m[1] . ' ' . $m[2];
                    $latestTime  = strtotime((string)($row['created_at'] ?? 'now'));
                    break;
                }
            }
        }
    }

    if ($detectedQty === null || $latestTime === null) {
        return ['eligible' => false, 'quantity_text' => '', 'minutes_elapsed' => 0];
    }

    $elapsedMinutes = (int)floor((time() - $latestTime) / 60);
    $eligible = ($elapsedMinutes >= 2);

    return [
        'eligible'        => $eligible,
        'quantity_text'   => $detectedQty,
        'minutes_elapsed' => $elapsedMinutes,
    ];
}

/**
 * Farmer posts visible to mill owners within 20 km radius circle.
 */
function aiGetFarmerPostsWithin20Km(mysqli $conn, ?array $originCoords = null, string $filterDistrict = '', string $filterUpazila = '', float $radiusKm = 20.0): array
{
    $res = $conn->query("SELECT * FROM farmer_posts ORDER BY is_high_value DESC, lot_quantity DESC, created_at DESC LIMIT 60");
    if (!$res) {
        return [];
    }

    $posts = [];
    while ($p = $res->fetch_assoc()) {
        $pId      = intval($p['id'] ?? 0);
        $pVillage = trim($p['village'] ?? '');
        $pUpazila = trim($p['upazila'] ?? '');
        $pDist    = trim($p['district'] ?? '');
        $pCoords  = aiResolvePointCoords($conn, 'farmer_posts', $pId, $pVillage, $pUpazila, $pDist);

        $distKm = null;
        if ($originCoords !== null && $pCoords !== null) {
            $distKm = aiDistanceKm($originCoords[0], $originCoords[1], $pCoords[0], $pCoords[1]);
        }

        $include = false;
        if ($distKm !== null) {
            $include = ($distKm <= $radiusKm);
        } elseif ($filterUpazila !== '') {
            $include = (strcasecmp($filterUpazila, $pUpazila) === 0);
        }

        if ($include) {
            $p['distance_km'] = $distKm;
            $posts[] = $p;
        }
    }

    return $posts;
}

/**
 * All mill posts visible to everyone.
 */
function aiGetAllMillPosts(mysqli $conn): array
{
    $sql = "
        SELECT mp.*,
               COALESCE(NULLIF(mo.mill_name, ''), mp.mill_name) AS display_mill_name,
               COALESCE(NULLIF(mo.name, ''), mp.owner_name) AS display_owner_name,
               COALESCE(NULLIF(mo.phone, ''), mp.phone) AS display_phone,
               COALESCE(
                   NULLIF(TRIM(CONCAT_WS(', ', NULLIF(mo.village, ''), NULLIF(mo.upazila, ''), NULLIF(mo.district, ''))), ''),
                   mp.address
               ) AS display_address,
               COALESCE(mo.id, mp.mill_id) AS resolved_mill_id
        FROM mill_post mp
        LEFT JOIN mill_owners mo ON mp.mill_id = mo.mill_ID OR mp.mill_id = CAST(mo.id AS CHAR)
        ORDER BY mp.created_at DESC
        LIMIT 30
    ";
    $res = $conn->query($sql);
    $rows = [];
    if ($res) {
        while ($r = $res->fetch_assoc()) {
            $rows[] = $r;
        }
    }
    return $rows;
}

function aiSaveChatLog(mysqli $conn, int $userId, string $role, string $prompt, string $reply): void
{
    $role = aiNormalizeRole($role);
    if ($userId <= 0 || trim($prompt) === '' || trim($reply) === '') {
        return;
    }
    $stmt = $conn->prepare("
        INSERT INTO ai_chat_logs (user_id, role, user_prompt, ai_reply)
        VALUES (?, ?, ?, ?)
    ");
    if ($stmt) {
        $stmt->bind_param("isss", $userId, $role, $prompt, $reply);
        $stmt->execute();
        $stmt->close();
    }
}

function aiFetchRecentLogs(mysqli $conn, int $userId, string $role, int $limit = 30): array
{
    $role = aiNormalizeRole($role);
    if ($userId <= 0) {
        return [];
    }
    $stmt = $conn->prepare("
        SELECT user_prompt, ai_reply, created_at
        FROM ai_chat_logs
        WHERE user_id = ? AND LOWER(TRIM(role)) = ?
        ORDER BY id DESC
        LIMIT ?
    ");
    if (!$stmt) {
        return [];
    }
    $stmt->bind_param("isi", $userId, $role, $limit);
    $stmt->execute();
    $res = $stmt->get_result();
    $rows = [];
    if ($res) {
        while ($r = $res->fetch_assoc()) {
            $rows[] = [
                'prompt' => $r['user_prompt'] ?? '',
                'reply'  => $r['ai_reply'] ?? '',
                'time'   => !empty($r['created_at']) ? date('h:i A', strtotime($r['created_at'])) : '',
            ];
        }
    }
    $stmt->close();
    return array_reverse($rows);
}

/**
 * Keep helper available for admin/existing callers.
 */
function summarizeSpecialFarmerPosts(array $posts): array
{
    $summary = [];
    foreach ($posts as $post) {
        $qty = floatval($post['lot_quantity'] ?? 0);
        $isHighValue = !empty($post['is_high_value']);
        if ($isHighValue || $qty >= 25) {
            $summary[] = [
                'crop'           => $post['crop_name'] ?? 'Unknown',
                'lot_quantity'   => ($post['lot_quantity'] ?? 0) . ' ' . ($post['unit'] ?? ''),
                'expected_price' => $post['expected_price'] ?? 'N/A',
                'location'       => implode(', ', array_filter([
                    $post['upazila'] ?? '',
                    $post['district'] ?? ''
                ])),
                'classification' => $isHighValue ? 'High-Value' : 'Bulk Lot',
            ];
        }
    }
    return $summary;
}

function aiBuildLiveContext(mysqli $conn, string $role, array $baseContext = []): array
{
    $role   = aiNormalizeRole($role);
    $userId = intval($_SESSION['user_id'] ?? 0);
    $ctx    = $baseContext;

    if ($role === 'admin') {
        return $ctx;
    }

    if ($role === 'farmer' && $userId > 0) {
        $stmt = $conn->prepare("SELECT * FROM farmers WHERE id = ? LIMIT 1");
        $farmerRow = null;
        if ($stmt) {
            $stmt->bind_param("i", $userId);
            $stmt->execute();
            $farmerRow = $stmt->get_result()->fetch_assoc();
            $stmt->close();
        }

        if ($farmerRow) {
            $fVillage = trim($farmerRow['village'] ?? '');
            $fUpazila = trim($farmerRow['upazila'] ?? '');
            $fDist    = trim($farmerRow['district'] ?? '');
            $fCoords  = aiResolvePointCoords($conn, 'farmers', $userId, $fVillage, $fUpazila, $fDist);

            $ctx['area_stats'] = [
                'village'  => $fVillage,
                'upazila'  => $fUpazila,
                'district' => $fDist,
            ];
            $ctx['farmer_profile'] = $farmerRow;
            $ctx['nearby_mills_10km'] = aiGetMillsWithinRadius($conn, $farmerRow, 10.0);
            $ctx['all_mill_posts'] = aiGetAllMillPosts($conn);
            $ctx['large_lot_offer'] = aiEvaluateLargeLotOffer($conn, $userId);
            $ctx['farmer_posts_20km'] = aiGetFarmerPostsWithin20Km($conn, $fCoords, $fDist, $fUpazila, 20.0);

            $stmtFp = $conn->prepare("SELECT * FROM farmer_posts WHERE farmer_id = ? ORDER BY created_at DESC");
            $myPosts = [];
            if ($stmtFp) {
                $stmtFp->bind_param("i", $userId);
                $stmtFp->execute();
                $rFp = $stmtFp->get_result();
                while ($fp = $rFp->fetch_assoc()) {
                    $myPosts[] = $fp;
                }
                $stmtFp->close();
            }
            $ctx['my_farmer_posts'] = $myPosts;
        }
    }

    if ($role === 'mill_owner' && $userId > 0) {
        $stmt = $conn->prepare("SELECT * FROM mill_owners WHERE id = ? LIMIT 1");
        $millRow = null;
        if ($stmt) {
            $stmt->bind_param("i", $userId);
            $stmt->execute();
            $millRow = $stmt->get_result()->fetch_assoc();
            $stmt->close();
        }

        if ($millRow) {
            $mVillage = trim($millRow['village'] ?? '');
            $mUpazila = trim($millRow['upazila'] ?? '');
            $mDist    = trim($millRow['district'] ?? '');
            $mCoords  = aiResolvePointCoords($conn, 'mill_owners', $userId, $mVillage, $mUpazila, $mDist);

            $ctx['area_stats'] = [
                'village'  => $mVillage,
                'upazila'  => $mUpazila,
                'district' => $mDist,
            ];
            $ctx['mill_profile'] = $millRow;
            $ctx['all_mill_posts'] = aiGetAllMillPosts($conn);
            $ctx['farmer_posts_20km'] = aiGetFarmerPostsWithin20Km($conn, $mCoords, $mDist, $mUpazila, 20.0);
        }
    }

    return $ctx;
}

/**
 * Detect whether a user prompt is clearly outside the Farmer's Market site scope.
 */
function aiIsOutOfSiteScope(string $prompt): bool
{
    $q = mb_strtolower(trim($prompt), 'UTF-8');
    if ($q === '') {
        return false;
    }

    $inScopeKeywords = [
        'মিল', 'mill', 'ফসল', 'crop', 'লট', 'lot', 'দর', 'দাম', 'price', 'পোস্ট', 'post',
        'মেসেজ', 'message', 'বার্তা', 'কৃষক', 'farmer', 'মালিক', 'owner', 'এলাকা', 'গ্রাম',
        'উপজেলা', 'জেলা', 'কিমি', 'km', 'ব্যাসার্ধ', 'radius', 'অভিযোগ', 'complaint', 'স্থগিত',
        'suspend', 'নোটিশ', 'notice', 'প্রোফাইল', 'profile', 'লগইন', 'login', 'সাইন', 'sign',
        'বাজার', 'market', 'আর্দ্রতা', 'moisture', 'দামী', 'high-value', 'high value', 'সাইট',
        'পোর্টাল', 'portal', 'হ্যালো', 'hi', 'hello', 'সালাম', 'কেমন', 'ধন্যবাদ', 'thanks',
        'সাহায্য', 'help', 'কিভাবে', 'কীভাবে', 'কী করতে', 'কি করতে', 'বিস্তারিত', 'তথ্য'
    ];
    foreach ($inScopeKeywords as $kw) {
        if (mb_strpos($q, $kw) !== false) {
            return false;
        }
    }

    $outScopeKeywords = [
        'ক্রিকেট', 'cricket', 'ফুটবল', 'football', 'সিনেমা', 'movie', 'গান', 'song', 'নাটক',
        'রাজনীতি', 'election', 'প্রধানমন্ত্রী', 'শেয়ার বাজার', 'share market', 'bitcoin', 'crypto',
        'প্রেম', 'ভালোবাসা', 'জোকস', 'joke', 'কবিতা', 'poem', 'রেসিপি', 'রান্না', 'recipe',
        'python', 'javascript', 'html', 'css', 'sql', 'কোড লিখ', 'write code', 'গণিত', 'math',
        'ইতিহাস', 'history', 'ভূগোল', 'geography', 'আবহাওয়া পূর্বাভাস', 'weather forecast'
    ];
    foreach ($outScopeKeywords as $okw) {
        if (mb_strpos($q, $okw) !== false) {
            return true;
        }
    }

    return false;
}

/**
 * Call Gemini API strictly scoped to Farmer's Market site & natural conversation within site scope.
 */
function aiCallGemini(string $role, string $userPrompt, array $context, array $recentHistory, bool $isBn): ?string
{
    $apiKey = getenv('GEMINI_API_KEY') ?: '';
    if ($apiKey === '') {
        return null;
    }

    $modelName = trim((string)(getenv('GEMINI_MODEL') ?: 'gemini-3.5-flash-lite'));
    $role = aiNormalizeRole($role);
    $langInstruction = $isBn
        ? 'Always reply in clear, natural, friendly Bengali (Bangla).'
        : 'Always reply in clear, natural, friendly English.';

    $systemPrompt = "You are the Gemini AI Chat Assistant inside the 'Farmer's Market' web site.\n"
        . "Current user role: {$role}\n"
        . "Site & Chat Rules:\n"
        . "1. Have natural, helpful conversation strictly about THIS site ('Farmer's Market'), its features, workflows, and the live site data provided below.\n"
        . "2. STRICT BOUNDARY: Do NOT answer topics outside this site (such as general world news, sports, entertainment, coding help unrelated to using this site, personal life/relationship advice, or unrelated trivia). If asked anything outside this site, politely decline and remind the user that you only chat about 'Farmer's Market' and its features/data.\n"
        . "3. For farmer: explain/show mills within a 10 km radius (which may span multiple upazilas), mill details, mill posts, and large/high-value crop selling posts (20 km radius visibility).\n"
        . "4. For mill_owner: explain/show all mill posts (visible to everyone), farmer large/high-value crop cards within a 20 km radius, and messaging farmers on crop posts.\n"
        . "5. For admin: keep standard admin portal/context assistance.\n"
        . "6. {$langInstruction}\n\n"
        . "Live Site Context JSON:\n" . json_encode($context, JSON_UNESCAPED_UNICODE);

    $contents = [];
    foreach (array_slice($recentHistory, -6) as $turn) {
        $uText = trim((string)($turn['prompt'] ?? ''));
        $aText = trim((string)($turn['reply'] ?? ''));
        if ($uText !== '') {
            $contents[] = [
                'role'  => 'user',
                'parts' => [['text' => $uText]]
            ];
        }
        if ($aText !== '') {
            $contents[] = [
                'role'  => 'model',
                'parts' => [['text' => $aText]]
            ];
        }
    }
    $contents[] = [
        'role'  => 'user',
        'parts' => [['text' => $userPrompt]]
    ];

    $payload = [
        'system_instruction' => [
            'parts' => [['text' => $systemPrompt]]
        ],
        'contents' => $contents,
        'generationConfig' => [
            'temperature'     => 0.5,
            'maxOutputTokens' => 750,
        ]
    ];

    $url = 'https://generativelanguage.googleapis.com/v1beta/models/' . rawurlencode($modelName) . ':generateContent?key=' . urlencode($apiKey);

    $ch = curl_init($url);
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_POST           => true,
        CURLOPT_HTTPHEADER     => ['Content-Type: application/json'],
        CURLOPT_POSTFIELDS     => json_encode($payload, JSON_UNESCAPED_UNICODE),
        CURLOPT_TIMEOUT        => 20,
    ]);

    $response = curl_exec($ch);
    $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);

    if ($response === false || $httpCode < 200 || $httpCode >= 300) {
        return null;
    }

    $decoded = json_decode($response, true);
    $text = $decoded['candidates'][0]['content']['parts'][0]['text'] ?? null;
    return is_string($text) && trim($text) !== '' ? trim($text) : null;
}

/**
 * Natural site-scoped fallback when API key is not configured or API request fails.
 */
function aiBuildFallbackReply(string $role, string $prompt, array $context, bool $isBn): string
{
    $role     = aiNormalizeRole($role);
    $area     = $context['area_stats'] ?? [];
    $village  = trim($area['village'] ?? '');
    $upazila  = trim($area['upazila'] ?? '');
    $district = trim($area['district'] ?? '');
    $areaLabel = implode(', ', array_filter([$village, $upazila, $district])) ?: ($isBn ? 'এলাকা নির্ধারিত' : 'Area set');
    $q = mb_strtolower(trim($prompt), 'UTF-8');

    if (aiIsOutOfSiteScope($prompt)) {
        return $isBn
            ? "আমি শুধু Farmer's Market সাইট, এখানকার মিল, ফসলের পোস্ট, মেসেজ ও সাইটের কার্যক্রম নিয়ে স্বাভাবিক চ্যাট করতে পারি। সাইটের বাইরের বিষয় নিয়ে আমি উত্তর দিই না।"
            : "I can only chat about the Farmer's Market site, its mills, crop posts, messages, and portal features—not topics outside this site.";
    }

    if (preg_match('/^(হ্যালো|hello|hi|সালাম|কেমন আছ|কেমন আছেন)/iu', $q)) {
        if ($role === 'farmer') {
            return $isBn
                ? "ওয়ালাইকুম আসসালাম / হ্যালো! আমি Farmer's Market-এর AI চ্যাট সহকারী। আপনার এলাকা ({$areaLabel}) থেকে ১০ কিমি ব্যাসার্ধের মিল, বড় লট বা দামী ফসলের পোস্ট (২০ কিমি), এবং মিল পোস্ট নিয়ে স্বাভাবিকভাবে কথা বলতে পারেন।"
                : "Hello! I am the Farmer's Market AI assistant. Feel free to chat about mills within 10 km of {$areaLabel}, bulk/high-value crop posts (20 km), and mill posts.";
        }
        if ($role === 'mill_owner') {
            return $isBn
                ? "ওয়ালাইকুম আসসালাম / হ্যালো! আমি Farmer's Market-এর AI চ্যাট সহকারী। ২০ কিমি ব্যাসার্ধের কৃষকদের বড় লট বা দামী ফসলের পোস্ট, মিল পোস্ট, এবং কৃষকদের মেসেজ পাঠানো নিয়ে কথা বলতে পারেন।"
                : "Hello! I am the Farmer's Market AI assistant. Ask me about farmer bulk/high-value posts within 20 km, mill posts, or messaging farmers.";
        }
        return $isBn
            ? "হ্যালো! আমি Farmer's Market-এর AI চ্যাট সহকারী। সাইটের অভিযোগ, মিল ব্যবস্থা বা ফসলের লট সংক্রান্ত বিষয়ে কথা বলতে পারেন।"
            : "Hello! I am the Farmer's Market AI assistant. Ask me about site complaints, mill actions, or crop lots.";
    }

    if ($role === 'farmer') {
        $mills10km = $context['nearby_mills_10km'] ?? [];
        $millPosts = $context['all_mill_posts'] ?? [];
        $lotOffer  = $context['large_lot_offer'] ?? ['eligible' => false, 'quantity_text' => ''];

        $lines = [];
        if (!empty($mills10km)) {
            $lines[] = $isBn
                ? "আপনার এলাকা ({$areaLabel}) থেকে ১০ কিমি ব্যাসার্ধের ভেতরে পাওয়া মিলসমূহ (" . count($mills10km) . "টি, একাধিক উপজেলা অন্তর্ভুক্ত হতে পারে):"
                : "Mills within 10 km radius of {$areaLabel} (" . count($mills10km) . " found, across upazilas if in range):";

            foreach (array_slice($mills10km, 0, 8) as $m) {
                $mLoc = implode(', ', array_filter([$m['village'] ?? '', $m['upazila'] ?? '', $m['district'] ?? '']));
                $distTxt = isset($m['distance_km']) && $m['distance_km'] !== null ? " (~{$m['distance_km']} কিমি)" : "";
                $lines[] = "• " . ($m['mill_name'] ?? 'Mill') . " [ID: " . ($m['mill_ID'] ?? '') . "]{$distTxt} — মালিক: " . ($m['name'] ?? '') . ", ফোন: " . ($m['phone'] ?? '') . ", ঠিকানা: {$mLoc}";
            }
        } else {
            $lines[] = $isBn
                ? "আপনার এলাকা ({$areaLabel}) থেকে ১০ কিমি ব্যাসার্ধে বর্তমানে কোনো মিল রেকর্ড পাওয়া যায়নি।"
                : "No mill records found within 10 km radius of {$areaLabel}.";
        }

        if (!empty($millPosts)) {
            $lines[] = $isBn ? "\nসব মিলের ক্রয় পোস্ট:" : "\nAll Mill Posts:";
            foreach (array_slice($millPosts, 0, 5) as $mp) {
                $lines[] = "• " . ($mp['crop_name'] ?? '') . " — দর: " . ($mp['price'] ?? '') . " / " . ($mp['unit'] ?? '') . " (" . ($mp['display_mill_name'] ?? $mp['mill_name'] ?? '') . ")";
            }
        }

        if (!empty($lotOffer['eligible'])) {
            $lines[] = $isBn
                ? "\nমেসেজে বড় ফসলের পরিমাণ ({$lotOffer['quantity_text']}) যাচাই হয়েছে। আপনি চাইলে 'আমার ফসল / বড় লট / বিশেষ ফসল পোস্ট' সেকশন থেকে বিক্রির পোস্ট তৈরি করতে পারেন।"
                : "\nLarge crop quantity ({$lotOffer['quantity_text']}) verified in messages. You can create a selling post from the 'My Crop / Bulk Lot / High-Value Posts' section.";
        }

        return implode("\n", $lines);
    }

    if ($role === 'mill_owner') {
        $farmerPosts20km = $context['farmer_posts_20km'] ?? [];
        $millPosts       = $context['all_mill_posts'] ?? [];

        $lines = [];
        $lines[] = $isBn
            ? "২০ কিমি ব্যাসার্ধের ভেতরে কৃষকদের বড় লট ও দামী ফসলের পোস্ট (" . count($farmerPosts20km) . "টি):"
            : "Farmer Bulk & High-Value Crop Posts within 20 km (" . count($farmerPosts20km) . "):";

        if (!empty($farmerPosts20km)) {
            foreach (array_slice($farmerPosts20km, 0, 8) as $fp) {
                $tag = !empty($fp['is_high_value']) ? ($isBn ? 'দামী ফসল' : 'High-Value') : ($isBn ? 'বড় লট' : 'Bulk Lot');
                $distTxt = isset($fp['distance_km']) && $fp['distance_km'] !== null ? " (~{$fp['distance_km']} কিমি)" : "";
                $lines[] = "• [{$tag}] " . ($fp['crop_name'] ?? '') . " — " . ($fp['lot_quantity'] ?? '') . " " . ($fp['unit'] ?? '') . ", প্রত্যাশিত দর: " . ($fp['expected_price'] ?? '') . "{$distTxt} | কৃষক: " . ($fp['farmer_name'] ?? 'Farmer');
            }
        } else {
            $lines[] = $isBn
                ? "এই মুহূর্তে ২০ কিমি ব্যাসার্ধে কোনো কৃষকের বড় লট বা দামী ফসলের পোস্ট নেই।"
                : "No farmer bulk or high-value posts in 20 km radius right now.";
        }

        $lines[] = $isBn
            ? "\nমিল পোস্ট: আপনার ও অন্য মিলগুলোর পোস্ট সবাই দেখতে পারবেন, এবং আপনি কৃষকের পোস্টে সরাসরি মেসেজ করতে পারবেন (মোট মিল পোস্ট: " . count($millPosts) . "টি)।"
            : "\nMill Posts: All mill posts are visible to everyone, and you can message farmers on their posts (Total mill posts: " . count($millPosts) . ").";

        return implode("\n", $lines);
    }

    $pending = intval($context['pending_complaints'] ?? 0);
    $susp    = intval($context['active_suspensions'] ?? 0);
    $special = $context['special_farmer_posts'] ?? [];
    return $isBn
        ? "এলাকা: {$areaLabel} | অমীমাংসিত অভিযোগ: {$pending}টি | স্থগিত মিল: {$susp}টি | বিশেষ ফসল পোস্ট: " . count($special) . "টি।"
        : "Area: {$areaLabel} | Pending Complaints: {$pending} | Active Suspensions: {$susp} | Special Posts: " . count($special) . ".";
}

function aiHandleFormActions(mysqli $conn, string $role, bool $isBn): ?string
{
    $role   = aiNormalizeRole($role);
    $userId = intval($_SESSION['user_id'] ?? 0);
    if ($userId <= 0 || $_SERVER['REQUEST_METHOD'] !== 'POST') {
        return null;
    }

    // Mill owner messages a farmer on a farmer crop post
    if ($role === 'mill_owner' && isset($_POST['ai_message_farmer_post'])) {
        $targetFarmerId = intval($_POST['target_farmer_id'] ?? 0);
        $cropLabel      = trim($_POST['post_crop_label'] ?? '');
        $msgText        = trim($_POST['farmer_post_message'] ?? '');

        if ($targetFarmerId > 0 && $msgText !== '') {
            $fullMsg = ($cropLabel !== '' ? "[ফসল পোস্ট: {$cropLabel}] " : "") . $msgText;
            $stmt = $conn->prepare("
                INSERT INTO direct_messages (sender_type, sender_id, receiver_type, receiver_id, message)
                VALUES ('mill_owner', ?, 'farmer', ?, ?)
            ");
            if ($stmt) {
                $stmt->bind_param("iis", $userId, $targetFarmerId, $fullMsg);
                $ok = $stmt->execute();
                $stmt->close();
                if ($ok) {
                    return $isBn ? "কৃষকের পোস্টে মেসেজ পাঠানো হয়েছে।" : "Message sent to the farmer on the crop post.";
                }
            }
        }
        return $isBn ? "মেসেজ পাঠানো যায়নি।" : "Could not send message.";
    }

    return null;
}

function handleAiAssistantRequest(string $role, array $context, bool $isBn): void
{
    $role   = aiNormalizeRole($role);
    $userId = intval($_SESSION['user_id'] ?? 0);
    $db     = aiOpenDb();

    if ($db) {
        aiEnsureSchema($db);
        $actionMsg = aiHandleFormActions($db, $role, $isBn);
        if ($actionMsg !== null) {
            $_SESSION['ai_action_notice'] = $actionMsg;
        }
    }

    if (isset($_GET['ai_ajax_clear']) && $_GET['ai_ajax_clear'] === '1' && $_SERVER['REQUEST_METHOD'] === 'POST') {
        header('Content-Type: application/json; charset=utf-8');
        $cleared = false;
        $errMsg  = $isBn ? 'চ্যাট মোছা যায়নি।' : 'Could not clear chat.';

        if ($userId <= 0) {
            $errMsg = $isBn ? 'সেশন পাওয়া যায়নি। আবার লগইন করুন।' : 'Session expired. Please log in again.';
        } elseif (!$db) {
            $errMsg = $isBn ? 'ডাটাবেস সংযোগ ব্যর্থ হয়েছে।' : 'Database connection failed.';
        } else {
            $stmt = $db->prepare("DELETE FROM ai_chat_logs WHERE user_id = ? AND LOWER(TRIM(role)) = ?");
            if ($stmt) {
                $stmt->bind_param("is", $userId, $role);
                if ($stmt->execute()) {
                    $cleared = true;
                } else {
                    $errMsg = $stmt->error ?: $errMsg;
                }
                $stmt->close();
            } else {
                $errMsg = $db->error ?: $errMsg;
            }
            $db->close();
        }

        echo json_encode([
            'ok'    => $cleared,
            'error' => $cleared ? '' : $errMsg,
        ], JSON_UNESCAPED_UNICODE);
        exit;
    }

    if (isset($_GET['ai_ajax']) && $_GET['ai_ajax'] === '1' && $_SERVER['REQUEST_METHOD'] === 'POST') {
        header('Content-Type: application/json; charset=utf-8');
        $rawInput = file_get_contents('php://input');
        $jsonData = json_decode($rawInput ?: '', true);
        $userPrompt = trim($jsonData['prompt'] ?? ($_POST['ai_prompt'] ?? ''));

        if ($userPrompt === '') {
            echo json_encode(['ok' => false, 'error' => $isBn ? 'প্রশ্ন খালি রাখা যাবে না।' : 'Prompt cannot be empty.'], JSON_UNESCAPED_UNICODE);
            if ($db) $db->close();
            exit;
        }

        $recentHistory = ($db && $userId > 0) ? aiFetchRecentLogs($db, $userId, $role, 6) : [];
        $liveContext = $db ? aiBuildLiveContext($db, $role, $context) : $context;
        $reply = aiCallGemini($role, $userPrompt, $liveContext, $recentHistory, $isBn);
        if ($reply === null) {
            $reply = aiBuildFallbackReply($role, $userPrompt, $liveContext, $isBn);
        }

        if ($db && $userId > 0) {
            aiSaveChatLog($db, $userId, $role, $userPrompt, $reply);
            $db->close();
        }

        echo json_encode([
            'ok'     => true,
            'prompt' => $userPrompt,
            'reply'  => $reply,
            'time'   => date('h:i A'),
        ], JSON_UNESCAPED_UNICODE);
        exit;
    }

    if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['ai_send_prompt'])) {
        $userPrompt = trim($_POST['ai_prompt'] ?? '');
        if ($userPrompt !== '') {
            $recentHistory = ($db && $userId > 0) ? aiFetchRecentLogs($db, $userId, $role, 6) : [];
            $liveContext = $db ? aiBuildLiveContext($db, $role, $context) : $context;
            $reply = aiCallGemini($role, $userPrompt, $liveContext, $recentHistory, $isBn);
            if ($reply === null) {
                $reply = aiBuildFallbackReply($role, $userPrompt, $liveContext, $isBn);
            }
            if ($db && $userId > 0) {
                aiSaveChatLog($db, $userId, $role, $userPrompt, $reply);
            }
        }
    }

    if ($db) {
        $db->close();
    }
}

function renderAiChatboardTab(string $role, bool $isBn, bool $activeByDefault = false): void
{
    $role   = aiNormalizeRole($role);
    $userId = intval($_SESSION['user_id'] ?? 0);
    $db     = aiOpenDb();

    $history = [];
    $liveCtx = [];
    $actionNotice = $_SESSION['ai_action_notice'] ?? '';
    unset($_SESSION['ai_action_notice']);

    if ($db) {
        aiEnsureSchema($db);
        if ($userId > 0) {
            $history = aiFetchRecentLogs($db, $userId, $role, 30);
        }
        $liveCtx = aiBuildLiveContext($db, $role, []);
        $db->close();
    }

    $secClass = 'card-box tab-section' . ($activeByDefault ? ' active-section' : '');
    ?>
    <section id="ai-chatboard-sec" class="<?php echo $secClass; ?>">
        <h2 class="section-title">
            <span>
                <?php
                if ($role === 'farmer') {
                    echo $isBn ? 'Gemini AI চ্যাট ও সহায়তা — কৃষক (১০ কিমি মিল)' : 'Gemini AI Chat & Assistant — Farmer (10km Mills)';
                } elseif ($role === 'mill_owner') {
                    echo $isBn ? 'Gemini AI চ্যাট ও সহায়তা — মিল মালিক (২০ কিমি কৃষক পোস্ট ও বার্তা)' : 'Gemini AI Chat & Assistant — Mill Owner (20km Farmer Posts & Messages)';
                } else {
                    echo $isBn ? 'Gemini AI চ্যাটবোর্ড' : 'Gemini AI Chatboard';
                }
                ?>
            </span>
        </h2>

        <?php if ($actionNotice !== ''): ?>
            <div class="alert alert-success" style="margin-bottom:14px;"><?php echo htmlspecialchars($actionNotice); ?></div>
        <?php endif; ?>

        <?php if ($role === 'farmer'): ?>
            <?php
            $mills10km = $liveCtx['nearby_mills_10km'] ?? [];
            $millPosts = $liveCtx['all_mill_posts'] ?? [];
            ?>

            <div class="card-box" style="margin-bottom:16px; background:#f8fafc;">
                <h3 style="font-size:15px; margin:0 0 8px 0; color:#065f46;">
                    <?php echo $isBn ? 'আপনার এলাকা থেকে ১০ কিমি ব্যাসার্ধের মিলসমূহ (' . count($mills10km) . 'টি)' : 'Mills Within 10 km Radius (' . count($mills10km) . ')'; ?>
                </h3>
                <p style="font-size:12px; color:#64748b; margin:0 0 10px 0;">
                    <?php echo $isBn ? 'শুধুমাত্র ১০ কিমি ব্যাসার্ধের ভেতরের মিলগুলো দেখানো হচ্ছে (একাধিক উপজেলার মিলও ১০ কিমির ভেতরে পড়লে আসতে পারে)।' : 'Only mills within a 10 km radius are shown (across upazilas if inside 10 km).'; ?>
                </p>
                <?php if (!empty($mills10km)): ?>
                    <div class="table-responsive">
                        <table class="data-table">
                            <thead>
                                <tr>
                                    <th><?php echo $isBn ? 'মিলের নাম ও আইডি' : 'Mill & ID'; ?></th>
                                    <th><?php echo $isBn ? 'মালিক ও ফোন' : 'Owner & Phone'; ?></th>
                                    <th><?php echo $isBn ? 'গ্রাম, উপজেলা, জেলা' : 'Village, Upazila, District'; ?></th>
                                    <th><?php echo $isBn ? 'দূরত্ব' : 'Distance'; ?></th>
                                </tr>
                            </thead>
                            <tbody>
                                <?php foreach ($mills10km as $m): ?>
                                    <?php $locStr = implode(', ', array_filter([$m['village'] ?? '', $m['upazila'] ?? '', $m['district'] ?? ''])); ?>
                                    <tr>
                                        <td><strong><?php echo htmlspecialchars($m['mill_name'] ?? ''); ?></strong><br><small><?php echo htmlspecialchars($m['mill_ID'] ?? ''); ?></small></td>
                                        <td><?php echo htmlspecialchars($m['name'] ?? ''); ?><br><small><?php echo htmlspecialchars($m['phone'] ?? ''); ?></small></td>
                                        <td><?php echo htmlspecialchars($locStr); ?></td>
                                        <td><?php echo isset($m['distance_km']) && $m['distance_km'] !== null ? htmlspecialchars($m['distance_km'] . ' km') : ($isBn ? 'নিকটবর্তী' : 'Nearby'); ?></td>
                                    </tr>
                                <?php endforeach; ?>
                            </tbody>
                        </table>
                    </div>
                <?php else: ?>
                    <p style="font-size:13px; color:#64748b; margin:0;"><?php echo $isBn ? '১০ কিমি ব্যাসার্ধের ভেতরে কোনো মিল পাওয়া যায়নি।' : 'No mills found within 10 km radius.'; ?></p>
                <?php endif; ?>
            </div>

            <div class="card-box" style="margin-bottom:16px;">
                <h3 style="font-size:15px; margin:0 0 10px 0; color:#1d4ed8;">
                    <?php echo $isBn ? 'সকল মিলের পোস্ট (সবার জন্য দৃশ্যমান)' : 'All Mill Posts (Visible to Everyone)'; ?>
                </h3>
                <?php if (!empty($millPosts)): ?>
                    <div class="posts-grid">
                        <?php foreach (array_slice($millPosts, 0, 6) as $mp): ?>
                            <div class="post-card compact-post">
                                <div class="post-basic-info">
                                    <h4><?php echo htmlspecialchars($mp['crop_name'] ?? ''); ?></h4>
                                    <p><strong><?php echo $isBn ? 'দর:' : 'Price:'; ?></strong> <?php echo htmlspecialchars($mp['price'] ?? ''); ?> / <?php echo htmlspecialchars($mp['unit'] ?? ''); ?></p>
                                    <p><strong><?php echo $is_bn ? 'মিল:' : 'Mill:'; ?></strong> <?php echo htmlspecialchars($mp['display_mill_name'] ?? $mp['mill_name'] ?? ''); ?></p>
                                    <p><strong><?php echo $is_bn ? 'ঠিকানা:' : 'Address:'; ?></strong> <?php echo htmlspecialchars($mp['display_address'] ?? $mp['address'] ?? ''); ?></p>
                                </div>
                            </div>
                        <?php endforeach; ?>
                    </div>
                <?php else: ?>
                    <p style="font-size:13px; color:#64748b; margin:0;"><?php echo $is_bn ? 'কোনো মিল পোস্ট নেই।' : 'No mill posts available.'; ?></p>
                <?php endif; ?>
            </div>

        <?php elseif ($role === 'mill_owner'): ?>
            <?php
            $farmerPosts20km = $liveCtx['farmer_posts_20km'] ?? [];
            $millPosts       = $liveCtx['all_mill_posts'] ?? [];
            ?>

            <div class="card-box" style="margin-bottom:16px; background:#f8fafc;">
                <h3 style="font-size:15px; margin:0 0 10px 0; color:#065f46;">
                    <?php echo $is_bn ? 'কৃষকদের বড় লট ও দামী ফসলের পোস্ট (২০ কিমি ব্যাসার্ধ কার্ড)' : 'Farmer Bulk & High-Value Crop Cards (20 km Radius)'; ?>
                </h3>
                <?php if (!empty($farmerPosts20km)): ?>
                    <div class="posts-grid">
                        <?php foreach ($farmerPosts20km as $fp): ?>
                            <?php
                            $isHv = !empty($fp['is_high_value']);
                            $fpLoc = implode(', ', array_filter([$fp['village'] ?? '', $fp['upazila'] ?? '', $fp['district'] ?? '']));
                            $cropSummary = ($fp['crop_name'] ?? '') . ' (' . ($fp['lot_quantity'] ?? '') . ' ' . ($fp['unit'] ?? '') . ')';
                            ?>
                            <div class="post-card compact-post" style="border-left:4px solid <?php echo $isHv ? '#d97706' : '#059669'; ?>;">
                                <div class="post-basic-info">
                                    <span class="status-badge <?php echo $isHv ? 'status-pending' : 'status-resolved'; ?>" style="margin-bottom:6px; display:inline-block;">
                                        <?php echo $isHv ? ($is_bn ? 'দামী ফসল (২০ কিমি)' : 'High-Value (20 km)') : ($is_bn ? 'বড় লট (২০ কিমি)' : 'Bulk Lot (20 km)'); ?>
                                    </span>
                                    <h4><?php echo htmlspecialchars($fp['crop_name'] ?? ''); ?></h4>
                                    <p><strong><?php echo $is_bn ? 'পরিমাণ:' : 'Quantity:'; ?></strong> <?php echo htmlspecialchars(($fp['lot_quantity'] ?? '') . ' ' . ($fp['unit'] ?? '')); ?></p>
                                    <p><strong><?php echo $is_bn ? 'প্রত্যাশিত দর:' : 'Expected Price:'; ?></strong> <?php echo htmlspecialchars($fp['expected_price'] ?? ''); ?></p>
                                    <p><strong><?php echo $is_bn ? 'কৃষক:' : 'Farmer:'; ?></strong> <?php echo htmlspecialchars($fp['farmer_name'] ?? 'Farmer'); ?></p>
                                    <p><strong><?php echo $is_bn ? 'এলাকা:' : 'Location:'; ?></strong> <?php echo htmlspecialchars($fpLoc); ?></p>
                                    <?php if (!empty($fp['description'])): ?>
                                        <p><strong><?php echo $is_bn ? 'বিবরণ:' : 'Details:'; ?></strong> <?php echo htmlspecialchars($fp['description']); ?></p>
                                    <?php endif; ?>
                                </div>

                                <form method="POST" action="?section=ai-chatboard-sec" style="margin-top:10px; display:flex; gap:6px;">
                                    <input type="hidden" name="target_farmer_id" value="<?php echo (int)($fp['farmer_id'] ?? 0); ?>">
                                    <input type="hidden" name="post_crop_label" value="<?php echo htmlspecialchars($cropSummary, ENT_QUOTES); ?>">
                                    <input type="text" name="farmer_post_message" class="form-control" placeholder="<?php echo $is_bn ? 'কৃষককে মেসেজ লিখুন...' : 'Message farmer...'; ?>" required style="padding:5px 8px; font-size:12px;">
                                    <button type="submit" name="ai_message_farmer_post" class="btn btn-blue btn-sm">
                                        <?php echo $is_bn ? 'মেসেজ' : 'Message'; ?>
                                    </button>
                                </form>
                            </div>
                        <?php endforeach; ?>
                    </div>
                <?php else: ?>
                    <p style="font-size:13px; color:#64748b; margin:0;"><?php echo $is_bn ? '২০ কিমি ব্যাসার্ধে কোনো কৃষক ফসল পোস্ট পাওয়া যায়নি।' : 'No farmer crop posts found within 20 km.'; ?></p>
                <?php endif; ?>
            </div>

            <div class="card-box" style="margin-bottom:16px;">
                <h3 style="font-size:15px; margin:0 0 10px 0; color:#1d4ed8;">
                    <?php echo $is_bn ? 'মিল পোস্টসমূহ (সবার জন্য দৃশ্যমান)' : 'Mill Posts (Visible to Everyone)'; ?>
                </h3>
                <?php if (!empty($millPosts)): ?>
                    <div class="posts-grid">
                        <?php foreach (array_slice($millPosts, 0, 6) as $mp): ?>
                            <div class="post-card compact-post">
                                <div class="post-basic-info">
                                    <h4><?php echo htmlspecialchars($mp['crop_name'] ?? ''); ?></h4>
                                    <p><strong><?php echo $is_bn ? 'দর:' : 'Price:'; ?></strong> <?php echo htmlspecialchars($mp['price'] ?? ''); ?> / <?php echo htmlspecialchars($mp['unit'] ?? ''); ?></p>
                                    <p><strong><?php echo $is_bn ? 'মিল:' : 'Mill:'; ?></strong> <?php echo htmlspecialchars($mp['display_mill_name'] ?? $mp['mill_name'] ?? ''); ?></p>
                                </div>
                            </div>
                        <?php endforeach; ?>
                    </div>
                <?php else: ?>
                    <p style="font-size:13px; color:#64748b; margin:0;"><?php echo $is_bn ? 'কোনো মিল পোস্ট নেই।' : 'No mill posts available.'; ?></p>
                <?php endif; ?>
            </div>
        <?php endif; ?>

        <!-- Gemini AI Chat Box (Strictly about Farmer's Market site) -->
        <div class="card-box" style="background:#ffffff; border:1px solid #cbd5e1;">
            <div style="display:flex; justify-content:space-between; align-items:center; flex-wrap:wrap; gap:8px; margin-bottom:10px;">
                <h3 style="font-size:15px; margin:0; color:#0f172a;">
                    <?php echo $is_bn ? 'Gemini AI চ্যাট বক্স (শুধু Farmer\'s Market সাইট নিয়ে)' : 'Gemini AI Chat Box (Farmer\'s Market Site Only)'; ?>
                </h3>
                <div style="display:flex; align-items:center; gap:10px; flex-wrap:wrap;">
                    <span style="font-size:12px; color:#475569;">
                        <?php echo $is_bn ? 'সাইট ও প্রোফাইল ডেটা অনুযায়ী স্বাভাবিক চ্যাট' : 'Natural chat scoped to site & profile data'; ?>
                    </span>

                    <button type="button" id="aiClearChatBtn" class="btn btn-sm" style="background:#fee2e2; color:#991b1b; border:1px solid #fca5a5;" title="<?php echo $isBn ? 'চ্যাট হিস্ট্রি মুছুন' : 'Clear chat history'; ?>">
                        🗑 <?php echo $isBn ? 'চ্যাট মুছুন' : 'Clear Chat'; ?>
                    </button>
                </div>
            </div>

            <div id="aiChatHistoryBox" style="max-height:320px; overflow-y:auto; border:1px solid #e2e8f0; border-radius:8px; padding:14px; background:#f8fafc; margin-bottom:14px;">
                <?php if (!empty($history)): ?>
                    <?php foreach ($history as $turn): ?>
                        <div class="ai-chat-turn" style="margin-bottom:14px;">
                            <div style="background:#d1fae5; color:#065f46; padding:8px 12px; border-radius:8px; margin-bottom:6px; font-size:13px;">
                                <strong><?php echo $is_bn ? 'আপনি:' : 'You:'; ?></strong> <?php echo htmlspecialchars($turn['prompt']); ?>
                            </div>
                            <div style="background:#ffffff; color:#0f172a; border:1px solid #e2e8f0; padding:10px 12px; border-radius:8px; font-size:13px; white-space:pre-line;">
                               <strong>AI:</strong> <?php echo htmlspecialchars($turn['reply']); ?>
                            </div>
                        </div>
                    <?php endforeach; ?>
                <?php else: ?>
                    <p id="aiEmptyPlaceholder" style="color:#64748b; font-size:13px; margin:0;">
                        <?php
                        if ($role === 'farmer') {
                            echo $isBn ? '১০ কিমি বৃত্তের মিল বা মিল পোস্ট নিয়ে স্বাভাবিকভাবে চ্যাট করুন।' : 'Chat naturally about mills within 10 km or mill posts.';
                        } elseif ($role === 'mill_owner') {
                            echo $isBn ? '২০ কিমি বৃত্তের কৃষক পোস্ট, মিল পোস্ট বা মেসেজ পাঠানো নিয়ে স্বাভাবিকভাবে চ্যাট করুন।' : 'Chat naturally about 20 km farmer posts, mill posts, or messaging.';
                        } else {
                            echo $isBn ? 'সাইটের অভিযোগ, মিল ব্যবস্থা বা ফসলের লট নিয়ে স্বাভাবিকভাবে চ্যাট করুন।' : 'Chat naturally about site complaints, mill actions, or crop lots.';
                        }
                        ?>
                    </p>
                <?php endif; ?>
            </div>

            <form id="aiAjaxForm" method="POST" action="?section=ai-chatboard-sec" style="display:flex; gap:10px;">
                <input type="text" id="aiPromptInput" name="ai_prompt" class="form-control" placeholder="<?php echo $is_bn ? 'শুধু এই সাইট ও আপনার তথ্য নিয়ে চ্যাট করুন...' : 'Chat only about this site and your info...'; ?>" required>
                <button type="submit" id="aiSubmitBtn" name="ai_send_prompt" class="btn btn-emerald"><?php echo $is_bn ? 'পাঠান' : 'Send'; ?></button>
            </form>
        </div>
    </section>

    <script>
        function fillAiPrompt(text) {
            const input = document.getElementById('aiPromptInput');
            if (!input) return;
            input.value = text || '';
            input.focus();
        }

        function createAiTurnElement(promptText, replyText) {
            const youLabel = <?php echo json_encode($isBn ? 'আপনি:' : 'You:'); ?>;
            const aiLabel  = 'AI:';

            const turnDiv = document.createElement('div');
            turnDiv.className = 'ai-chat-turn';
            turnDiv.style.marginBottom = '14px';

            const userBubble = document.createElement('div');
            userBubble.style.cssText = 'background:#d1fae5; color:#065f46; padding:8px 12px; border-radius:8px; margin-bottom:6px; font-size:13px;';
            const userStrong = document.createElement('strong');
            userStrong.textContent = youLabel + ' ';
            userBubble.appendChild(userStrong);
            userBubble.appendChild(document.createTextNode(promptText || ''));

            const aiBubble = document.createElement('div');
            aiBubble.style.cssText = 'background:#ffffff; color:#0f172a; border:1px solid #e2e8f0; padding:10px 12px; border-radius:8px; font-size:13px; white-space:pre-line;';
            const aiStrong = document.createElement('strong');
            aiStrong.textContent = aiLabel + ' ';
            aiBubble.appendChild(aiStrong);
            aiBubble.appendChild(document.createTextNode(replyText || ''));

            turnDiv.appendChild(userBubble);
            turnDiv.appendChild(aiBubble);
            return turnDiv;
        }

        function appendAiTurn(promptText, replyText) {
            const box = document.getElementById('aiChatHistoryBox');
            if (!box) return;

            const emptyEl = document.getElementById('aiEmptyPlaceholder');
            if (emptyEl) emptyEl.remove();

            box.appendChild(createAiTurnElement(promptText, replyText));
            box.scrollTop = box.scrollHeight;
        }

        function renderRefreshedLogs(logs) {
            const box = document.getElementById('aiChatHistoryBox');
            if (!box) return;

            box.innerHTML = '';
            if (!Array.isArray(logs) || logs.length === 0) {
                const p = document.createElement('p');
                p.id = 'aiEmptyPlaceholder';
                p.style.cssText = 'color:#64748b; font-size:13px; margin:0;';
                p.textContent = <?php echo json_encode(
                    $role === 'farmer'
                        ? ($isBn ? '১০ কিমি বৃত্তের মিল বা মিল পোস্ট নিয়ে স্বাভাবিকভাবে চ্যাট করুন।' : 'Chat naturally about mills within 10 km or mill posts.')
                        : ($role === 'mill_owner'
                            ? ($isBn ? '২০ কিমি বৃত্তের কৃষক পোস্ট, মিল পোস্ট বা মেসেজ পাঠানো নিয়ে স্বাভাবিকভাবে চ্যাট করুন।' : 'Chat naturally about 20 km farmer posts, mill posts, or messaging.')
                            : ($isBn ? 'সাইটের অভিযোগ, মিল ব্যবস্থা বা ফসলের লট নিয়ে স্বাভাবিকভাবে চ্যাট করুন।' : 'Chat naturally about site complaints, mill actions, or crop lots.'))
                ); ?>;
                box.appendChild(p);
                return;
            }

            logs.forEach((item) => {
                box.appendChild(createAiTurnElement(item.prompt || '', item.reply || ''));
            });
            box.scrollTop = box.scrollHeight;
        }

        document.addEventListener('DOMContentLoaded', () => {
            const form = document.getElementById('aiAjaxForm');
            const input = document.getElementById('aiPromptInput');
            const btn = document.getElementById('aiSubmitBtn');
            const box = document.getElementById('aiChatHistoryBox');

            const clearBtn = document.getElementById('aiClearChatBtn');

            if (box) {
                box.scrollTop = box.scrollHeight;
            }

            if (form && input && btn) {
                form.addEventListener('submit', async (e) => {
                    e.preventDefault();
                    const promptVal = input.value.trim();
                    if (!promptVal) return;

                    const origText = btn.textContent;
                    btn.disabled = true;
                    btn.textContent = <?php echo json_encode($isBn ? 'ভাবছে...' : 'Thinking...'); ?>;

                    try {
                        const ajaxUrl = new URL(window.location.href);
                        ajaxUrl.searchParams.set('ai_ajax', '1');

                        const res = await fetch(ajaxUrl.toString(), {
                            method: 'POST',
                            headers: { 'Content-Type': 'application/json' },
                            body: JSON.stringify({ prompt: promptVal })
                        });
                        const data = await res.json();
                        if (data && data.ok) {
                            appendAiTurn(data.prompt, data.reply);
                            input.value = '';
                        } else {
                            alert(data.error || <?php echo json_encode($isBn ? 'উত্তর আনতে সমস্যা হয়েছে।' : 'Failed to fetch AI reply.'); ?>);
                        }
                    } catch (err) {
                        alert(<?php echo json_encode($isBn ? 'নেটওয়ার্ক ত্রুটি ঘটেছে।' : 'Network error occurred.'); ?>);
                    } finally {
                        btn.disabled = false;
                        btn.textContent = origText;
                        input.focus();
                    }
                });
            }

            if (clearBtn) {
                clearBtn.addEventListener('click', async () => {
                    const confirmMsg = <?php echo json_encode($isBn ? 'আপনি কি এই রোলের চ্যাট হিস্ট্রি মুছে ফেলতে চান?' : 'Are you sure you want to clear chat history for this role?'); ?>;
                    if (!confirm(confirmMsg)) return;

                    const origClearText = clearBtn.textContent;
                    clearBtn.disabled = true;
                    clearBtn.textContent = <?php echo json_encode($isBn ? 'মুছছে...' : 'Clearing...'); ?>;

                    try {
                        const clearUrl = new URL(window.location.href);
                        clearUrl.searchParams.set('ai_ajax_clear', '1');

                        const res = await fetch(clearUrl.toString(), {
                            method: 'POST',
                            cache: 'no-store'
                        });
                        const data = await res.json();
                        if (data && data.ok) {
                            renderRefreshedLogs([]);
                        } else {
                            alert((data && data.error) ? data.error : <?php echo json_encode($isBn ? 'চ্যাট মোছা যায়নি।' : 'Could not clear chat.'); ?>);
                        }
                    } catch (err) {
                        alert(<?php echo json_encode($isBn ? 'নেটওয়ার্ক ত্রুটি ঘটেছে।' : 'Network error occurred.'); ?>);
                    } finally {
                        clearBtn.disabled = false;
                        clearBtn.textContent = origClearText;
                    }
                });
            }
        });
    </script>
<?php
}
