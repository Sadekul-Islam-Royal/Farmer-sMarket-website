<?php
/**
 * Repository: farmers-market-portal
 * File: viewProfile.php
 * Module: Unified Role-Based Profile Viewer (Admin, Mill Owner, Farmer)
 * Description: Displays public/role-appropriate profile details for admins,
 *              mill owners (including suspension status & recent posts), and
 *              farmers, with bilingual (bn/en) support and direct message links.
 */
session_start();
require_once 'lang.php';

if (!isset($_SESSION['user_id']) || !isset($_SESSION['role'])) {
    header("Location: homePage.php?login=true");
    exit();
}

function formatProfileLocation(array $row): string
{
    $parts = array_filter([
        trim($row['village'] ?? ''),
        trim($row['upazila'] ?? ''),
        trim($row['district'] ?? ''),
    ], static function ($v) {
        return $v !== '';
    });

    return implode(', ', $parts);
}

function getBackDashboardUrl(string $sessionRole): string
{
    switch ($sessionRole) {
        case 'admin':
        case 'super_admin':
            return 'adminPage.php';
        case 'mill_owner':
            return 'millProfile.php';
        case 'farmer':
            return 'farmerProfile.php';
        default:
            return 'homePage.php';
    }
}

$servername = "sql209.infinityfree.com";
$username   = "if0_43517157";
$password   = "Sadekul3055";
$dbname     = "if0_43517157_farmers_market";

$conn = new mysqli($servername, $username, $password, $dbname);
if ($conn->connect_error) {
    die("Connection failed: " . $conn->connect_error);
}

$is_bn            = ($current_lang === 'bn');
$viewer_id        = intval($_SESSION['user_id']);
$viewer_role      = strtolower(trim($_SESSION['role'] ?? ''));
$back_dashboard   = getBackDashboardUrl($viewer_role);

$profile_type     = strtolower(trim($_GET['type'] ?? ''));
$profile_id       = intval($_GET['id'] ?? 0);

$allowed_types    = ['admin', 'mill_owner', 'farmer'];
$profile_data     = null;
$mill_posts_res   = null;
$error_message    = '';

if (!in_array($profile_type, $allowed_types, true) || $profile_id <= 0) {
    $error_message = $is_bn
        ? 'অবৈধ প্রোফাইল অনুরোধ। সঠিক প্রোফাইল ধরন ও আইডি প্রয়োজন।'
        : 'Invalid profile request. A valid profile type and ID are required.';
} else {
    if ($profile_type === 'admin') {
        $stmt = $conn->prepare("
            SELECT id, name, employee_id, designation, phone, email, upazila, district, account_status, status_reason, profile_photo
            FROM admins
            WHERE id = ?
            LIMIT 1
        ");
        $stmt->bind_param("i", $profile_id);
        $stmt->execute();
        $profile_data = $stmt->get_result()->fetch_assoc();
        $stmt->close();

        if (!$profile_data) {
            $error_message = $is_bn ? 'অ্যাডমিন প্রোফাইলটি খুঁজে পাওয়া যায়নি।' : 'Admin profile not found.';
        }
    } elseif ($profile_type === 'mill_owner') {
        $stmt = $conn->prepare("
            SELECT *
            FROM mill_owners
            WHERE id = ?
            LIMIT 1
        ");
        $stmt->bind_param("i", $profile_id);
        $stmt->execute();
        $profile_data = $stmt->get_result()->fetch_assoc();
        $stmt->close();

        if (!$profile_data) {
            $error_message = $is_bn ? 'মিল মালিকের প্রোফাইলটি খুঁজে পাওয়া যায়নি।' : 'Mill owner profile not found.';
        } else {
            $m_code = trim($profile_data['mill_id'] ?? $profile_data['mill_ID'] ?? '');
            $m_id_str = (string)$profile_id;

            $stmt_p = $conn->prepare("
                SELECT id, crop_name, crop_type, price, unit, crop_moisture, description, created_at
                FROM mill_post
                WHERE mill_id = ? OR mill_id = ?
                ORDER BY created_at DESC
                LIMIT 10
            ");
            $stmt_p->bind_param("ss", $m_code, $m_id_str);
            $stmt_p->execute();
            $mill_posts_res = $stmt_p->get_result();
            $stmt_p->close();
        }
    } elseif ($profile_type === 'farmer') {
        $stmt = $conn->prepare("
            SELECT id, name, nid, phone, village, upazila, district, profile_photo
            FROM farmers
            WHERE id = ?
            LIMIT 1
        ");
        $stmt->bind_param("i", $profile_id);
        $stmt->execute();
        $profile_data = $stmt->get_result()->fetch_assoc();
        $stmt->close();

        if (!$profile_data) {
            $error_message = $is_bn ? 'কৃষকের প্রোফাইলটি খুঁজে পাওয়া যায়নি।' : 'Farmer profile not found.';
        }
    }
}

$conn->close();

$photo_path = trim($profile_data['profile_photo'] ?? '');
$display_heading = '';
$display_sub     = '';
$avatar_initial  = 'U';

if ($profile_data) {
    if ($profile_type === 'admin') {
        $display_heading = $profile_data['name'] ?? 'Admin';
        $display_sub     = $profile_data['designation'] ?? ($is_bn ? 'সরকারি কর্মকর্তা' : 'Government Officer');
        $avatar_initial  = strtoupper(substr(trim($display_heading), 0, 1)) ?: 'A';
    } elseif ($profile_type === 'mill_owner') {
        $display_heading = $profile_data['mill_name'] ?? ($profile_data['name'] ?? 'Mill');
        $owner_txt       = trim($profile_data['name'] ?? '');
        $display_sub     = $owner_txt !== '' ? (($is_bn ? 'মালিক: ' : 'Owner: ') . $owner_txt) : ($is_bn ? 'মিল মালিক' : 'Mill Owner');
        $avatar_initial  = strtoupper(substr(trim($display_heading), 0, 1)) ?: 'M';
    } elseif ($profile_type === 'farmer') {
        $display_heading = $profile_data['name'] ?? 'Farmer';
        $display_sub     = ($is_bn ? 'নিবন্ধিত কৃষক #' : 'Registered Farmer #') . intval($profile_data['id'] ?? 0);
        $avatar_initial  = strtoupper(substr(trim($display_heading), 0, 1)) ?: 'F';
    }
}

$location_text = $profile_data ? formatProfileLocation($profile_data) : '';
$can_message_target = false;
$message_url = '#';

if ($profile_data && !($viewer_role === ($profile_type === 'admin' && $viewer_role === 'super_admin' ? 'super_admin' : $profile_type) && $viewer_id === $profile_id)) {
    if ($viewer_role === 'admin' && $profile_type === 'mill_owner') {
        $can_message_target = true;
        $message_url = 'adminPage.php?section=chat-section&chat_with=' . (int)$profile_id;
    } elseif ($viewer_role === 'farmer' && $profile_type === 'mill_owner') {
        $can_message_target = true;
        $message_url = 'farmerProfile.php?section=messages-sec&chat_with=' . (int)$profile_id;
    } elseif ($viewer_role === 'mill_owner' && in_array($profile_type, ['farmer', 'admin'], true)) {
        $can_message_target = true;
        $message_url = 'millProfile.php?section=messages-sec&chat_type=' . urlencode($profile_type) . '&chat_with=' . (int)$profile_id;
    }
}
?>
<!DOCTYPE html>
<html lang="<?php echo htmlspecialchars($current_lang); ?>">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>
        <?php
        if ($profile_data) {
            echo htmlspecialchars($display_heading) . ' | ' . ($is_bn ? 'প্রোফাইল | কৃষক বাজার' : "Profile | Farmer's Market");
        } else {
            echo $is_bn ? 'প্রোফাইল | কৃষক বাজার' : "Profile | Farmer's Market";
        }
        ?>
    </title>
    <link rel="stylesheet" href="farmerProfileSytle.css">
    <link rel="stylesheet" href="lang-toggle.css">
    <style>
        .view-profile-wrapper {
            max-width: 920px;
            margin: 28px auto;
            padding: 0 16px;
        }
        .vp-topbar {
            background: #ffffff;
            border: 1px solid #e2e8f0;
            border-radius: 12px;
            padding: 16px 20px;
            margin-bottom: 20px;
            display: flex;
            justify-content: space-between;
            align-items: center;
            gap: 12px;
            flex-wrap: wrap;
        }
        .vp-hero {
            display: flex;
            align-items: center;
            gap: 20px;
            padding-bottom: 18px;
            margin-bottom: 18px;
            border-bottom: 1px solid #e2e8f0;
            flex-wrap: wrap;
        }
        .vp-avatar-img {
            width: 92px;
            height: 92px;
            border-radius: 50%;
            object-fit: cover;
            border: 2px solid #059669;
        }
        .vp-avatar-fallback {
            width: 92px;
            height: 92px;
            border-radius: 50%;
            background: #d1fae5;
            color: #065f46;
            display: flex;
            align-items: center;
            justify-content: center;
            font-size: 32px;
            font-weight: 700;
            border: 2px solid #059669;
            flex-shrink: 0;
        }
        .vp-actions {
            margin-left: auto;
            display: flex;
            gap: 8px;
            flex-wrap: wrap;
        }
    </style>
</head>
<body>

    <div class="view-profile-wrapper">
        <div class="vp-topbar">
            <div>
                <div style="font-size: 18px; font-weight: 700; color: #0f172a;">
                    <?php echo htmlspecialchars(__t('site_name')); ?>
                </div>
                <div style="font-size: 12.5px; color: #64748b;">
                    <?php echo $is_bn ? 'প্রোফাইল বিবরণ পাতা' : 'User &amp; Official Profile View'; ?>
                </div>
            </div>
            <div style="display: flex; align-items: center; gap: 10px; flex-wrap: wrap;">
                <div class="lang-switch-group">
                    <?php render_lang_toggle(); ?>
                </div>
                <a href="<?php echo htmlspecialchars($back_dashboard); ?>" class="btn btn-slate btn-sm" style="background:#475569; color:#fff;">
                    <?php echo $is_bn ? 'ড্যাশবোর্ডে ফিরুন' : 'Back to Dashboard'; ?>
                </a>
            </div>
        </div>

        <?php if ($error_message !== ''): ?>
            <div class="card-box">
                <div class="alert alert-error" style="margin-bottom: 14px;">
                    <?php echo htmlspecialchars($error_message); ?>
                </div>
                <a href="<?php echo htmlspecialchars($back_dashboard); ?>" class="btn btn-emerald btn-sm">
                    <?php echo $is_bn ? 'ফিরে যান' : 'Go Back'; ?>
                </a>
            </div>
        <?php elseif ($profile_data): ?>
            <div class="card-box" style="margin-bottom: 22px;">
                <div class="vp-hero">
                    <?php if ($photo_path !== '' && file_exists($photo_path)): ?>
                        <img src="<?php echo htmlspecialchars($photo_path); ?>" alt="Profile Picture" class="vp-avatar-img">
                    <?php else: ?>
                        <div class="vp-avatar-fallback"><?php echo htmlspecialchars($avatar_initial); ?></div>
                    <?php endif; ?>

                    <div>
                        <h1 style="margin: 0 0 4px 0; font-size: 21px; color: #0f172a;">
                            <?php echo htmlspecialchars($display_heading); ?>
                        </h1>
                        <div style="font-size: 13.5px; font-weight: 600; color: #059669;">
                            <?php echo htmlspecialchars($display_sub); ?>
                        </div>
                        <?php if ($location_text !== ''): ?>
                            <div style="font-size: 12.5px; color: #64748b; margin-top: 3px;">
                                <?php echo htmlspecialchars($location_text); ?>
                            </div>
                        <?php endif; ?>
                    </div>

                    <div class="vp-actions">
                        <?php if ($can_message_target): ?>
                            <a href="<?php echo htmlspecialchars($message_url); ?>" class="btn btn-blue btn-sm">
                                <?php echo $is_bn ? 'বার্তা পাঠান' : 'Send Message'; ?>
                            </a>
                        <?php endif; ?>
                    </div>
                </div>

                <?php if ($profile_type === 'admin'): ?>
                    <?php
                        $adm_status = strtolower(trim($profile_data['account_status'] ?? 'active'));
                        $adm_loc = trim(($profile_data['upazila'] ?? '') . ', ' . ($profile_data['district'] ?? ''), ', ');
                    ?>
                    <div class="profile-row">
                        <span class="profile-label"><?php echo $is_bn ? 'কর্মকর্তার নাম:' : 'Officer Name:'; ?></span>
                        <span><?php echo htmlspecialchars($profile_data['name'] ?? ''); ?></span>
                    </div>
                    <div class="profile-row">
                        <span class="profile-label"><?php echo $is_bn ? 'পদবি:' : 'Designation:'; ?></span>
                        <span><?php echo htmlspecialchars($profile_data['designation'] ?? ''); ?></span>
                    </div>
                    <div class="profile-row">
                        <span class="profile-label"><?php echo $is_bn ? 'কর্মচারী আইডি:' : 'Employee ID:'; ?></span>
                        <span><?php echo htmlspecialchars($profile_data['employee_id'] ?? ''); ?></span>
                    </div>
                    <div class="profile-row">
                        <span class="profile-label"><?php echo $is_bn ? 'কর্মস্থল (উপজেলা ও জেলা):' : 'Posting (Upazila &amp; District):'; ?></span>
                        <span><?php echo htmlspecialchars($adm_loc); ?></span>
                    </div>
                    <div class="profile-row">
                        <span class="profile-label"><?php echo $is_bn ? 'অ্যাকাউন্টের অবস্থা:' : 'Account Status:'; ?></span>
                        <span>
                            <span class="status-badge <?php echo ($adm_status === 'active') ? 'status-resolved' : 'status-suspended'; ?>">
                                <?php echo htmlspecialchars(strtoupper(str_replace('_', ' ', $adm_status))); ?>
                            </span>
                        </span>
                    </div>
                    <?php if (!empty($profile_data['phone'])): ?>
                        <div class="profile-row">
                            <span class="profile-label"><?php echo $is_bn ? 'মোবাইল নম্বর:' : 'Phone Number:'; ?></span>
                            <span><?php echo htmlspecialchars($profile_data['phone']); ?></span>
                        </div>
                    <?php endif; ?>
                    <?php if (!empty($profile_data['email'])): ?>
                        <div class="profile-row">
                            <span class="profile-label"><?php echo $is_bn ? 'ইমেইল ঠিকানা:' : 'Email Address:'; ?></span>
                            <span><?php echo htmlspecialchars($profile_data['email']); ?></span>
                        </div>
                    <?php endif; ?>

                <?php elseif ($profile_type === 'mill_owner'): ?>
                    <?php
                        $m_code_val   = trim($profile_data['mill_id'] ?? $profile_data['mill_ID'] ?? '');
                        $m_acc_status = strtolower(trim($profile_data['account_status'] ?? 'active'));
                        $m_susp_until = trim($profile_data['suspended_until'] ?? '');
                        $today_str    = date('Y-m-d');
                        $m_is_susp    = ($m_acc_status === 'suspended' && ($m_susp_until === '' || $m_susp_until >= $today_str));
                    ?>
                    <div class="profile-row">
                        <span class="profile-label"><?php echo $is_bn ? 'মিলের নাম:' : 'Mill Name:'; ?></span>
                        <span><?php echo htmlspecialchars($profile_data['mill_name'] ?? ''); ?></span>
                    </div>
                    <div class="profile-row">
                        <span class="profile-label"><?php echo $is_bn ? 'মালিকের নাম:' : 'Owner Name:'; ?></span>
                        <span><?php echo htmlspecialchars($profile_data['name'] ?? ''); ?></span>
                    </div>
                    <div class="profile-row">
                        <span class="profile-label"><?php echo $is_bn ? 'মিল আইডি:' : 'Mill ID:'; ?></span>
                        <span><?php echo htmlspecialchars($m_code_val); ?></span>
                    </div>
                    <div class="profile-row">
                        <span class="profile-label"><?php echo $is_bn ? 'অ্যাকাউন্টের অবস্থা:' : 'Account Status:'; ?></span>
                        <span>
                            <?php if ($m_is_susp): ?>
                                <span class="status-badge status-suspended">
                                    <?php echo $is_bn ? 'সাময়িক স্থগিত' : 'Temporarily Suspended'; ?>
                                    <?php if ($m_susp_until !== ''): ?>
                                        (<?php echo htmlspecialchars($m_susp_until); ?>)
                                    <?php endif; ?>
                                </span>
                            <?php else: ?>
                                <span class="status-badge status-resolved">
                                    <?php echo $is_bn ? 'সক্রিয়' : 'Active'; ?>
                                </span>
                            <?php endif; ?>
                        </span>
                    </div>
                    <?php if (!empty($profile_data['crop_types'])): ?>
                        <div class="profile-row">
                            <span class="profile-label"><?php echo $is_bn ? 'ফসলের ধরন:' : 'Crop Types:'; ?></span>
                            <span><?php echo htmlspecialchars($profile_data['crop_types']); ?></span>
                        </div>
                    <?php endif; ?>
                    <?php if (!empty($profile_data['phone'])): ?>
                        <div class="profile-row">
                            <span class="profile-label"><?php echo $is_bn ? 'মোবাইল নম্বর:' : 'Phone Number:'; ?></span>
                            <span><?php echo htmlspecialchars($profile_data['phone']); ?></span>
                        </div>
                    <?php endif; ?>
                    <?php if (!empty($profile_data['email'])): ?>
                        <div class="profile-row">
                            <span class="profile-label"><?php echo $is_bn ? 'ইমেইল ঠিকানা:' : 'Email Address:'; ?></span>
                            <span><?php echo htmlspecialchars($profile_data['email']); ?></span>
                        </div>
                    <?php endif; ?>
                    <div class="profile-row">
                        <span class="profile-label"><?php echo $is_bn ? 'ঠিকানা:' : 'Address:'; ?></span>
                        <span><?php echo htmlspecialchars($location_text); ?></span>
                    </div>

                <?php elseif ($profile_type === 'farmer'): ?>
                    <div class="profile-row">
                        <span class="profile-label"><?php echo $is_bn ? 'কৃষক আইডি:' : 'Farmer ID:'; ?></span>
                        <span>#<?php echo (int)($profile_data['id'] ?? 0); ?></span>
                    </div>
                    <div class="profile-row">
                        <span class="profile-label"><?php echo $is_bn ? 'পূর্ণ নাম:' : 'Full Name:'; ?></span>
                        <span><?php echo htmlspecialchars($profile_data['name'] ?? ''); ?></span>
                    </div>
                    <?php if (!empty($profile_data['phone'])): ?>
                        <div class="profile-row">
                            <span class="profile-label"><?php echo $is_bn ? 'মোবাইল নম্বর:' : 'Phone Number:'; ?></span>
                            <span><?php echo htmlspecialchars($profile_data['phone']); ?></span>
                        </div>
                    <?php endif; ?>
                    <?php if ($viewer_role === 'admin' && !empty($profile_data['nid'])): ?>
                        <div class="profile-row">
                            <span class="profile-label"><?php echo $is_bn ? 'এনআইডি নম্বর:' : 'NID Number:'; ?></span>
                            <span><?php echo htmlspecialchars($profile_data['nid']); ?></span>
                        </div>
                    <?php endif; ?>
                    <div class="profile-row">
                        <span class="profile-label"><?php echo $is_bn ? 'ঠিকানা:' : 'Address:'; ?></span>
                        <span><?php echo htmlspecialchars($location_text); ?></span>
                    </div>
                <?php endif; ?>
            </div>

            <?php if ($profile_type === 'mill_owner'): ?>
                <div class="card-box">
                    <h2 class="section-title">
                        <span><?php echo $is_bn ? 'মিলের সাম্প্রতিক ফসল ক্রয় পোস্টসমূহ' : 'Recent Crop Purchase Posts by This Mill'; ?></span>
                    </h2>
                    <div class="table-responsive">
                        <table class="data-table">
                            <thead>
                                <tr>
                                    <th><?php echo $is_bn ? 'তারিখ' : 'Date'; ?></th>
                                    <th><?php echo $is_bn ? 'ফসল ও ধরন' : 'Crop &amp; Type'; ?></th>
                                    <th><?php echo $is_bn ? 'দর ও একক' : 'Price &amp; Unit'; ?></th>
                                    <th><?php echo $is_bn ? 'আর্দ্রতা' : 'Moisture'; ?></th>
                                    <th><?php echo $is_bn ? 'বিবরণ' : 'Description'; ?></th>
                                </tr>
                            </thead>
                            <tbody>
                                <?php if ($mill_posts_res && $mill_posts_res->num_rows > 0): ?>
                                    <?php while ($mp = $mill_posts_res->fetch_assoc()): ?>
                                        <tr>
                                            <td><?php echo !empty($mp['created_at']) ? date('d M Y', strtotime($mp['created_at'])) : ''; ?></td>
                                            <td>
                                                <strong><?php echo htmlspecialchars($mp['crop_name'] ?? ''); ?></strong><br>
                                                <small><?php echo htmlspecialchars($mp['crop_type'] ?? ''); ?></small>
                                            </td>
                                            <td>
                                                <?php echo htmlspecialchars($mp['price'] ?? ''); ?>
                                                <?php echo $is_bn ? 'টাকা /' : 'Taka /'; ?>
                                                <?php echo htmlspecialchars($mp['unit'] ?? ''); ?>
                                            </td>
                                            <td><?php echo htmlspecialchars($mp['crop_moisture'] ?? ''); ?></td>
                                            <td><?php echo htmlspecialchars($mp['description'] ?? ''); ?></td>
                                        </tr>
                                    <?php endwhile; ?>
                                <?php else: ?>
                                    <tr>
                                        <td colspan="5" style="text-align:center; color:#64748b;">
                                            <?php echo $is_bn ? 'এই মিলের কোনো ফসল ক্রয় পোস্ট নেই।' : 'No crop purchase posts found for this mill.'; ?>
                                        </td>
                                    </tr>
                                <?php endif; ?>
                            </tbody>
                        </table>
                    </div>
                </div>
            <?php endif; ?>
        <?php endif; ?>
    </div>

</body>
</html>