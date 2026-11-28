<?php
// ============================================================
// File: index.php — V4 (Full Consolidated Update)
// ============================================================
session_start();
require_once 'config/database.php';
require_once 'includes/functions.php';
require_once 'includes/csrf.php';
require_once 'includes/mailer.php'; 

if (isset($_SESSION['user_role']) && $_SESSION['user_role'] === 'admin' && !isset($_GET['logout'])) {
    header('Location: admin.php');
    exit;
}

if (empty($_SESSION['device_csrf'])) $_SESSION['device_csrf'] = bin2hex(random_bytes(32));
if (empty($_SESSION['pair_csrf']))   $_SESSION['pair_csrf']   = bin2hex(random_bytes(32));

$isLoggedIn = isset($_SESSION['user_id']);

if (isset($_GET['logout'])) {
    session_destroy();
    header('Location: index.php');
    exit;
}

// ---------- AJAX login/register/verify/reset ----------
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $action = $_POST['action'] ?? '';

    if ($action === 'login') {
        try {
            $isMaintenance = db_setting($pdo, 'maintenance_mode', '0') === '1';
        } catch (Throwable $e) { $isMaintenance = false; }

        if ($isMaintenance) {
            $testUser = loginUser(trim($_POST['email'] ?? ''), $_POST['password'] ?? '');
            if (!$testUser || (is_array($testUser) && isset($testUser['error'])) || ($testUser['role'] ?? 'user') !== 'admin') {
                echo json_encode(['success' => false, 'message' => 'System is under maintenance.']);
                exit;
            }
            $user = $testUser;
        } else {
            $user = loginUser(trim($_POST['email'] ?? ''), $_POST['password'] ?? '');
        }

        if (is_array($user) && isset($user['error']) && $user['error'] === 'unverified') {
            $email = trim($_POST['email'] ?? '');
            $otp = str_pad(random_int(0, 999999), 6, '0', STR_PAD_LEFT);
            $expires = date('Y-m-d H:i:s', strtotime('+15 minutes'));
            
            $pdo->prepare("UPDATE users SET otp_code = ?, otp_expires_at = ? WHERE email = ? AND is_verified = 0")
                ->execute([$otp, $expires, $email]);

            sendOTPEmail($email, 'User', $otp);

            echo json_encode(['success' => false, 'unverified' => true, 'email' => $email, 'message' => 'Please verify your email. We sent a new code.']);
            exit;
        }

        if ($user) {
            $_SESSION['user_id']    = $user['id'];
            $_SESSION['user_name']  = $user['name'];
            $_SESSION['user_email'] = $user['email'];
            $_SESSION['user_role']  = $user['role'] ?? 'user';
            echo json_encode([
                'success'  => true,
                'user'     => $user,
                'is_admin' => ($user['role'] ?? 'user') === 'admin',
            ]);
        } else {
            echo json_encode(['success' => false, 'message' => 'Invalid email or password.']);
        }
        exit;
    }

    if ($action === 'register') {
        $password = $_POST['password'] ?? '';
        $confirm  = $_POST['confirm_password'] ?? '';
        
        if ($password !== $confirm) {
            echo json_encode(['success' => false, 'message' => 'Passwords do not match.']);
            exit;
        }

        $result = registerUser(
            trim($_POST['name'] ?? ''),
            trim($_POST['email'] ?? ''),
            $password
        );
        if ($result['success']) {
            echo json_encode(['success' => true, 'require_otp' => true, 'email' => $result['user']['email']]);
        } else {
            echo json_encode(['success' => false, 'message' => $result['message']]);
        }
        exit;
    }

    if ($action === 'verify_otp') {
        $email = trim($_POST['email'] ?? '');
        $otp = trim($_POST['otp'] ?? '');
        
        $stmt = $pdo->prepare("SELECT id, name, email, role, otp_code, otp_expires_at FROM users WHERE email = ? AND is_verified = 0 LIMIT 1");
        $stmt->execute([$email]);
        $user = $stmt->fetch();
        
        if (!$user) { echo json_encode(['success' => false, 'message' => 'Account not found or already verified.']); exit; }
        if ($user['otp_code'] !== $otp) { echo json_encode(['success' => false, 'message' => 'Invalid verification code.']); exit; }
        if (strtotime($user['otp_expires_at']) < time()) { echo json_encode(['success' => false, 'message' => 'Code expired. Please register again.']); exit; }
        
        $pdo->prepare("UPDATE users SET is_verified = 1, otp_code = NULL, otp_expires_at = NULL WHERE id = ?")->execute([$user['id']]);
        
        $_SESSION['user_id']    = $user['id'];
        $_SESSION['user_name']  = $user['name'];
        $_SESSION['user_email'] = $user['email'];
        $_SESSION['user_role']  = $user['role'] ?? 'user';
        
        echo json_encode(['success' => true]);
        exit;
    }

    if ($action === 'resend_otp') {
        $email = trim($_POST['email'] ?? '');
        
        $stmt = $pdo->prepare("SELECT id, name FROM users WHERE email = ? AND is_verified = 0 LIMIT 1");
        $stmt->execute([$email]);
        $user = $stmt->fetch();
        
        if (!$user) { echo json_encode(['success' => false, 'message' => 'Account not found or already verified.']); exit; }

        $otp = str_pad(random_int(0, 999999), 6, '0', STR_PAD_LEFT);
        $expires = date('Y-m-d H:i:s', strtotime('+15 minutes'));
        
        $pdo->prepare("UPDATE users SET otp_code = ?, otp_expires_at = ? WHERE id = ?")
            ->execute([$otp, $expires, $user['id']]);

        sendOTPEmail($email, $user['name'], $otp);

        echo json_encode(['success' => true, 'message' => 'A new code has been sent.']);
        exit;
    }

    if ($action === 'forgot_password') {
        $email = trim($_POST['email'] ?? '');
        $stmt = $pdo->prepare("SELECT id, name FROM users WHERE email = ? LIMIT 1");
        $stmt->execute([$email]);
        $user = $stmt->fetch();

        if ($user) {
            $token = bin2hex(random_bytes(32));
            $expires = date('Y-m-d H:i:s', strtotime('+1 hour'));
            
            $pdo->prepare("UPDATE users SET reset_token = ?, reset_expires_at = ? WHERE id = ?")
                ->execute([$token, $expires, $user['id']]);

            $protocol = isset($_SERVER['HTTPS']) && $_SERVER['HTTPS'] === 'on' ? 'https' : 'http';
            $link = $protocol . '://' . $_SERVER['HTTP_HOST'] . dirname($_SERVER['PHP_SELF']) . '/index.php?reset_token=' . $token;
            
            sendResetEmail($email, $user['name'], $link);
        }
        echo json_encode(['success' => true, 'message' => 'If that email exists, a reset link has been sent.']);
        exit;
    }

    if ($action === 'reset_password') {
        $token = trim($_POST['token'] ?? '');
        $password = $_POST['password'] ?? '';
        $confirm = $_POST['confirm_password'] ?? '';

        if ($password !== $confirm) {
            echo json_encode(['success' => false, 'message' => 'Passwords do not match.']);
            exit;
        }
        if (strlen($password) < 6) {
            echo json_encode(['success' => false, 'message' => 'Password must be at least 6 characters.']);
            exit;
        }

        $stmt = $pdo->prepare("SELECT id FROM users WHERE reset_token = ? AND reset_expires_at > NOW() LIMIT 1");
        $stmt->execute([$token]);
        $user = $stmt->fetch();

        if (!$user) {
            echo json_encode(['success' => false, 'message' => 'Invalid or expired reset link.']);
            exit;
        }

        $hashed = password_hash($password, PASSWORD_DEFAULT);
        $pdo->prepare("UPDATE users SET password = ?, reset_token = NULL, reset_expires_at = NULL WHERE id = ?")
            ->execute([$hashed, $user['id']]);

        echo json_encode(['success' => true, 'message' => 'Password updated successfully!']);
        exit;
    }
}

// ---------- Load paired device ----------
$device = null;
if ($isLoggedIn) {
    try {
        $stmt = $pdo->prepare("
            SELECT id, device_id, status, registered_at,
                   COALESCE(alert_threshold_pct, 25.00) AS alert_threshold_pct
            FROM devices
            WHERE owner_id = :uid AND status = 'registered'
            LIMIT 1
        ");
        $stmt->execute([':uid' => $_SESSION['user_id']]);
        $device = $stmt->fetch(PDO::FETCH_ASSOC) ?: null;
    } catch (PDOException $e) { $device = null; }
}

// ---------- Load user's motorcycle ----------
$motorcycle = null;
if ($isLoggedIn) {
    try {
        $motoStmt = $pdo->prepare("SELECT * FROM motorcycles WHERE userID = ? LIMIT 1");
        $motoStmt->execute([$_SESSION['user_id']]);
        $motorcycle = $motoStmt->fetch(PDO::FETCH_ASSOC) ?: null;
    } catch (PDOException $e) { $motorcycle = null; }
}

$activeTankLiters = $motorcycle ? (float)$motorcycle['tankCapacity'] : (float) db_setting($pdo, 'default_tank_liters', 4.2);

// ---------- Consumption history ----------
$consumptionHistory = [];
if ($isLoggedIn && $device) {
    try {
        $devicePk = (int)$device['id'];
        $rawStmt = $pdo->prepare("
            SELECT id, created_at, fuel_percentage, distance_km, consumption_pct_per_km
            FROM trip_segments
            WHERE device_id = ? AND distance_km >= 0.010
            ORDER BY created_at ASC
        ");
        $rawStmt->execute([$devicePk]);
        $rawRows = $rawStmt->fetchAll(PDO::FETCH_ASSOC);

        $TRIP_GAP_MIN = 30;
        $trips = []; $current = null; $lastTs = null;

        foreach ($rawRows as $r) {
            $ts = strtotime($r['created_at']);
            $gapMin = ($lastTs !== null) ? ($ts - $lastTs) / 60 : null;

            if ($current === null || ($gapMin !== null && $gapMin > $TRIP_GAP_MIN)) {
                if ($current !== null) $trips[] = $current;
                $current = [
                    'trip_start' => $r['created_at'], 'trip_end' => $r['created_at'],
                    'segments' => 0, 'total_km' => 0.0,
                    'fuel_min' => (float)$r['fuel_percentage'], 'fuel_max' => (float)$r['fuel_percentage'],
                    'rate_sum' => 0.0, 'rate_n' => 0,
                ];
            }
            $current['trip_end'] = $r['created_at'];
            $current['segments'] += 1;
            $current['total_km'] += (float)$r['distance_km'];
            $current['fuel_min'] = min($current['fuel_min'], (float)$r['fuel_percentage']);
            $current['fuel_max'] = max($current['fuel_max'], (float)$r['fuel_percentage']);
            if ($r['consumption_pct_per_km'] !== null) {
                $current['rate_sum'] += (float)$r['consumption_pct_per_km'];
                $current['rate_n'] += 1;
            }
            $lastTs = $ts;
        }
        if ($current !== null) $trips[] = $current;

        $trips = array_slice(array_reverse($trips), 0, 14);
        foreach ($trips as &$t) {
            $t['avg_pct_per_km'] = $t['rate_n'] > 0 ? ($t['rate_sum'] / $t['rate_n']) : 0.0;
            $t['duration_min'] = (strtotime($t['trip_end']) - strtotime($t['trip_start'])) / 60;
        }
        unset($t);
        $consumptionHistory = $trips;
    } catch (PDOException $e) { $consumptionHistory = []; }
}

// ---------- ML history ----------
$mlHistory = [];
if ($isLoggedIn && $device) {
    try {
        $mlStmt = $pdo->prepare("
            SELECT predicted_consumption_rate, current_fuel_liters,
                   estimated_range_km, data_source, created_at
            FROM ml_predictions
            WHERE user_id = ? AND device_id = ?
            ORDER BY id DESC LIMIT 10
        ");
        $mlStmt->execute([(int)$_SESSION['user_id'], (int)$device['id']]);
        $mlHistory = $mlStmt->fetchAll(PDO::FETCH_ASSOC);
    } catch (PDOException $e) { $mlHistory = []; }
}

$_SESSION['pair_csrf'] = bin2hex(random_bytes(32));
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0, maximum-scale=1.0, user-scalable=no">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <meta name="apple-mobile-web-app-capable" content="yes">
    <title>iFuelMo</title>
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.4.0/css/all.min.css">
    <link rel="stylesheet" href="https://unpkg.com/leaflet@1.9.4/dist/leaflet.css" />
    <link rel="stylesheet" href="assets/css/style.css">
    <script src="https://cdn.jsdelivr.net/npm/chart.js@4.4.1/dist/chart.umd.min.js"></script>
    <style>
        .hidden, .modal-overlay.hidden, #userNotifPanel.hidden, #anomalyModal.hidden,
        #deleteHistoryModal.hidden, #offlineModal.hidden, #onlineModal.hidden, #otpModal.hidden,
        #forgotPasswordModal.hidden, #resetPasswordModal.hidden, #pairPromptModal.hidden,
        #emailOtpModal.hidden { display: none !important; }
    </style>
</head>
<body class="<?= $isLoggedIn ? 'logged-in' : 'logged-out' ?>" data-csrf="<?= htmlspecialchars($_SESSION['device_csrf'] ?? '') ?>">

<!-- GLOBAL CUSTOM TOAST -->
<div id="customToast" style="display:none; position:fixed; bottom:20px; left:50%; transform:translateX(-50%); background:#222738; color:#fff; padding:12px 24px; border-radius:8px; border:1px solid #22c55e; z-index:999999; box-shadow:0 4px 12px rgba(0,0,0,0.5); font-weight:600; text-align:center; min-width:250px;"></div>

<!-- LOGIN -->
<div id="loginPage" class="auth-page <?= $isLoggedIn ? '' : 'active' ?>">
    <div class="auth-card login-card">
        <div class="login-logo-container">
            <img src="assets/imgs/iFuelMo_logo.png" alt="Logo" class="login-logo-img" onerror="this.src='https://via.placeholder.com/48x48/22c55e/000000?text=iF'">
            <div class="login-brand-text"><h2>IFUEL-MO</h2><span>SMART REFUELING COMPANION</span></div>
        </div>
        <form id="loginForm">
            <label>Email</label>
            <div class="input-group"><input type="email" id="loginEmail" placeholder="aeiou@example.com" required></div>
            <label>Password</label>
            <div class="input-group password-group">
                <input type="password" id="loginPassword" placeholder="••••••••••••••••" required>
                <button type="button" class="toggle-password" onclick="togglePasswordVisibility('loginPassword','loginEyeIcon')"><i class="fa-regular fa-eye" id="loginEyeIcon"></i></button>
            </div>
            <div id="loginError" class="error-msg"></div>
            <button type="submit" class="btn-cyan">LOG IN</button>
            
            <div style="text-align:center; margin-top:15px;">
                <span id="gotoForgotPassword" style="color:var(--text-muted); font-size:12px; cursor:pointer; text-decoration:underline;">Forgot Password?</span>
            </div>
        </form>
        <div class="auth-switch">Don't have an account? <span id="gotoRegister">Register</span></div>
    </div>
</div>

<!-- REGISTER -->
<div id="registerPage" class="auth-page">
    <div class="auth-card login-card">
        <div class="login-logo-container">
            <img src="assets/imgs/iFuelMo_logo.png" alt="Logo" class="login-logo-img" onerror="this.src='https://via.placeholder.com/48x48/22c55e/000000?text=iF'">
            <div class="login-brand-text"><h2>CREATE ACCOUNT</h2><span>JOIN IFUEL-MO TODAY</span></div>
        </div>
        <form id="registerForm">
            <label>Full Name</label>
            <div class="input-group"><input type="text" id="regName" placeholder="Juan Dela Cruz" required></div>
            <label>Email</label>
            <div class="input-group"><input type="email" id="regEmail" placeholder="aeiou@example.com" required></div>
            <label>Password</label>
            <div class="input-group password-group">
                <input type="password" id="regPassword" placeholder="••••••••••••••••" required minlength="6">
                <button type="button" class="toggle-password" onclick="togglePasswordVisibility('regPassword','regEyeIcon')"><i class="fa-regular fa-eye" id="regEyeIcon"></i></button>
            </div>
            <label>Confirm Password</label>
            <div class="input-group password-group">
                <input type="password" id="regConfirmPassword" placeholder="••••••••••••••••" required minlength="6">
                <button type="button" class="toggle-password" onclick="togglePasswordVisibility('regConfirmPassword','regConfirmEyeIcon')"><i class="fa-regular fa-eye" id="regConfirmEyeIcon"></i></button>
            </div>
            <div id="registerError" class="error-msg"></div>
            <button type="submit" class="btn-cyan">REGISTER</button>
        </form>
        <div class="auth-switch">Already have an account? <span id="gotoLogin">Login</span></div>
    </div>
</div>

<!-- MAIN APP -->
<div id="mainApp" class="app-container <?= $isLoggedIn ? 'active' : '' ?>">

    <div id="sideMenu" class="side-menu">
        <div class="menu-header">
            <div class="brand-logo">
                <img src="assets/imgs/iFuelMo_logo.png" alt="Logo" onerror="this.style.display='none'">
                <div class="brand-text"><h2>IFUEL-MO</h2><span>SMART REFUELING COMPANION</span></div>
            </div>
        </div>
        <nav class="menu-links">
            <button class="menu-item active" data-target="dashboardPage"><i class="fa-solid fa-border-all"></i> Dashboard</button>
            <button class="menu-item" data-target="consumptionPage"><i class="fa-solid fa-chart-line"></i> Fuel Consumption</button>
            <button class="menu-item" data-target="mapPage"><i class="fa-solid fa-location-dot"></i> Gas Station Finder</button>
            <button class="menu-item" data-target="priceTrendsPage"><i class="fa-solid fa-chart-bar"></i> Price Trends</button>
            <button class="menu-item" data-target="myRequestsPage"><i class="fa-solid fa-tags"></i> My Price Requests</button>
            <button class="menu-item" data-target="profilePage"><i class="fa-solid fa-user"></i> My Profile</button>
            <button class="menu-item" data-target="settingsPage"><i class="fa-solid fa-gear"></i> Settings</button>
        </nav>
    </div>
    <div id="menuOverlay" class="menu-overlay"></div>

    <header class="top-header">
        <button id="menuToggle" class="icon-btn"><i class="fa-solid fa-bars"></i></button>
        <button class="icon-btn notif-btn" id="userNotifBtn" title="Notifications">
            <i class="fa-regular fa-bell"></i>
            <span class="notif-dot" id="userNotifDot" style="display:none;"></span>
        </button>
    </header>

    <!-- DASHBOARD -->
    <div id="dashboardPage" class="page active">
        <div class="page-content">
            <h1 class="greeting">Hello, <span id="dashUserName"><?= htmlspecialchars($_SESSION['user_name'] ?? 'User') ?></span>!</h1>
            <p class="subtext">Here's an Overview of your motorcycle fuel status</p>

            <div id="lowFuelBanner" class="hidden" style="background:#7f1d1d; color:#fecaca; border:1px solid #ef4444; padding:12px 16px; border-radius:8px; margin:10px 0; font-weight:600; text-align:center;">
                <i class="fas fa-exclamation-triangle"></i> Low fuel — below your alert threshold!
            </div>

            <div class="main-card fuel-status-card">
                <div class="card-header">
                    <div>
                        <h3 class="card-title">Current Fuel Status</h3>
                        <span class="vehicle-model" id="dashVehicleModel">
                            <?= $motorcycle ? htmlspecialchars($motorcycle['brand'] . ' ' . $motorcycle['model']) : 'No Motorcycle Registered' ?>
                        </span>
                    </div>
                    <div id="dashLiveBadge" class="live-badge offline"><span class="dot"></span> <span id="dashLiveText">Offline</span></div>
                </div>
                <div class="gauge-container">
                    <svg viewBox="0 0 100 50" class="arc-gauge">
                        <path d="M 10 50 A 40 40 0 0 1 90 50" fill="none" stroke="#2d3348" stroke-width="10" stroke-linecap="round"/>
                        <path id="gaugeFill" d="M 10 50 A 40 40 0 0 1 90 50" fill="none" stroke="#ef4444" stroke-width="10" stroke-linecap="round" stroke-dasharray="125" stroke-dashoffset="125"/>
                    </svg>
                    <div class="gauge-text"><h2 id="fuelPercentBig">0<span>%</span></h2><span>FUEL LEVEL</span></div>
                </div>
                <div class="stats-box">
                    <div class="stat-item"><strong id="fuelLitersBig">0.0</strong> L<span>FUEL REMAINING</span></div>
                    <div class="stat-divider"></div>
                    <div class="stat-item"><strong><p id="dashRange">0</p></strong> km<span>ESTIMATED RANGE</span></div>
                </div>
                <div class="card-footer">
                    <span>Tank Capacity: <span id="dashTankCapacity"><?= number_format($activeTankLiters, 1) ?></span> L</span>
                    <span><i class="fa-solid fa-rotate-right"></i> <span id="dashLastSync">Just now</span></span>
                </div>
            </div>

            <button type="button" onclick="window.recommendRefuelStop()"
                    style="display:flex; align-items:center; justify-content:center; gap:10px; width:calc(100% - 30px); margin:16px 15px; padding:18px 24px; border-radius:14px; border:0; background:linear-gradient(135deg, #0088ff, #22c55e); color:#fff; font-size:16px; font-weight:700; cursor:pointer; box-shadow:0 6px 20px rgba(0,136,255,0.35);">
                <img src="assets/imgs/iFuelMo_logo.png" alt="IFUEL-MO" style="height:26px; filter:brightness(0) invert(1);" onerror="this.style.display='none'">
                <span>Recommend a refuel stop</span>
            </button>

            <button type="button" onclick="document.getElementById('planTripModal').classList.remove('hidden')"
                    style="display:flex; align-items:center; justify-content:center; gap:10px; width:calc(100% - 30px); margin:0 15px 16px; padding:18px 24px; border-radius:14px; border:1px solid #3b82f6; background:transparent; color:#3b82f6; font-size:16px; font-weight:700; cursor:pointer;">
                <i class="fa-solid fa-route"></i>
                <span>Plan a Trip</span>
            </button>
        </div>
    </div>

    <!-- FUEL CONSUMPTION -->
    <div id="consumptionPage" class="page">
        <div class="page-content">
            <h1 class="greeting">Fuel Consumption</h1>
            <p class="subtext">View your riding efficiency, usage and expenses</p>

            <div class="main-card history-card">
                <div class="card-header" style="display:flex; justify-content:space-between; align-items:flex-start; gap:12px;">
                    <div>
                        <h3 class="card-title">Consumption History</h3>
                        <p class="subtext-sm">Your trip records from the GPS tracker</p>
                    </div>
                    <?php if (!empty($consumptionHistory)): ?>
                    <button type="button" id="openDeleteHistoryBtn" style="background:transparent; border:1px solid #ef4444; color:#ef4444; padding:6px 12px; border-radius:6px; font-size:13px; cursor:pointer; white-space:nowrap;">
                        <i class="fas fa-trash-alt"></i> Delete
                    </button>
                    <?php endif; ?>
                </div>

                <?php if (empty($consumptionHistory)): ?>
                    <p style="padding:20px;color:#8b92a5;text-align:center;">No trip history yet. Open the Gas Station Finder and ride to start recording.</p>
                <?php else: ?>
                    <table class="history-table">
                        <thead><tr><th>TRIP</th><th>DISTANCE</th><th>FUEL USED</th><th>AVG KM/L</th></tr></thead>
                        <tbody>
                            <?php foreach ($consumptionHistory as $row):
                                $startLabel = date('M j, H:i', strtotime($row['trip_start']));
                                $endLabel   = date('H:i', strtotime($row['trip_end']));
                                $km         = (float)$row['total_km'];
                                $pctUsed    = max(0, (float)$row['fuel_max'] - (float)$row['fuel_min']);
                                $litersUsed = $pctUsed / 100 * $activeTankLiters;
                                $kmPerL     = ($litersUsed > 0) ? ($km / $litersUsed) : null;
                                $durMin     = isset($row['duration_min']) ? (int)$row['duration_min'] : null;
                            ?>
                            <tr>
                                <td><?= htmlspecialchars($startLabel) ?> – <?= htmlspecialchars($endLabel) ?>
                                    <?php if ($durMin !== null && $durMin > 0): ?>
                                        <br><small style="color:#8b92a5;"><?= $durMin ?> min · <?= (int)$row['segments'] ?> segments</small>
                                    <?php endif; ?></td>
                                <td><?= number_format($km, 2) ?> km</td>
                                <td><?= $litersUsed > 0 ? number_format($litersUsed, 2) . ' L' : '—' ?></td>
                                <td><?php if ($kmPerL !== null && $kmPerL > 0 && $kmPerL < 500): ?><?= number_format($kmPerL, 1) ?> km/L<?php else: ?>—<?php endif; ?></td>
                            </tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                <?php endif; ?>
            </div>

            <div class="main-card history-card" style="margin-top:16px;">
                <div class="card-header">
                    <h3 class="card-title">ML Prediction History</h3>
                    <p class="subtext-sm">Random Forest output over time</p>
                </div>
                <?php if (empty($mlHistory)): ?>
                    <p style="padding:20px;color:#8b92a5;text-align:center;">No ML predictions yet. Upload one via ml_import_prediction.php.</p>
                <?php else: ?>
                    <table class="history-table">
                        <thead><tr><th>DATE</th><th>PREDICTED RATE</th><th>RANGE</th><th>SOURCE</th></tr></thead>
                        <tbody>
                            <?php foreach ($mlHistory as $row): ?>
                            <tr>
                                <td><?= htmlspecialchars(date('M j, H:i', strtotime($row['created_at']))) ?></td>
                                <td><?= number_format((float)$row['predicted_consumption_rate'], 5) ?> L/km</td>
                                <td><?= number_format((float)$row['estimated_range_km'], 2) ?> km</td>
                                <td><?= htmlspecialchars($row['data_source']) ?></td>
                            </tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                <?php endif; ?>
            </div>
        </div>
    </div>

<!-- PRICE TRENDS PAGE - FORECAST ONLY -->
<div id="priceTrendsPage" class="page">
    <div class="page-content">

        <div class="forecast-header">
            <h1 class="greeting">Fuel Price Forecast</h1>
            <p class="subtext">See the expected changes in fuel prices.</p>
        </div>

        <div class="forecast-outlook">
            <div class="forecast-outlook-icon">
                <i class="fa-solid fa-arrow-trend-down"></i>
            </div>

            <div class="forecast-outlook-content">
                <span class="forecast-eyebrow">WEEKLY OUTLOOK</span>
                <h2 id="forecastHeadline">Analyzing Fuel Prices...</h2>
                <p id="forecastSummary">Loading the latest fuel forecasts.</p>
            </div>
        </div>

        <div class="forecast-meta">
            <span id="forecastUpdated">
                <i class="fa-regular fa-clock"></i> Updating...
            </span>

<span class="forecast-model-label" id="forecastEffective">
    Effective date not set
</span>
        </div>

        <div id="fuelForecastList" class="fuel-forecast-list">

            <div class="forecast-loading">
                <i class="fa-solid fa-spinner fa-spin"></i>
                <span>Loading fuel forecasts...</span>
            </div>

        </div>

        <div class="forecast-disclaimer">
            <i class="fa-solid fa-circle-info"></i>
            <p>
                Forecasts are indicative and may differ by station
                and location. Actual fuel prices may change.
            </p>
        </div>

    </div>
</div>

    <!-- MAP -->
    <div id="mapPage" class="page map-page">
        <div class="map-header-fixed">
            <h1 class="greeting">Gas Station Finder</h1>
            <p class="subtext">Scan for nearby stations with the best fuel prices</p>
            <div style="display:flex; gap:10px; margin-bottom:12px; align-items:stretch;">
                <select id="userBrandFilter" class="filter-select" style="flex:1; margin-bottom:0;">
                    <option value="all">All Brands</option>
                </select>
                <select id="userScanRadius" class="filter-select" style="flex:0 0 120px; margin-bottom:0;">
                    <option value="3" selected>3 km</option><option value="5">5 km</option><option value="10">10 km</option><option value="50">50 km</option><option value="100">100 km</option><option value="all">Show All</option>
                </select>
            </div>
            <button id="scanNearestBtn" class="btn-primary-green" style="width:100%; margin-bottom:16px;">
                <i class="fa-solid fa-satellite-dish"></i> Scan Nearest
            </button>
            <div class="filter-row">
                <input type="text" id="stationSearch" class="filter-select" placeholder="Search station name..." style="flex: 1 1 100%;">
            </div>
            <div class="map-wrapper">
                <div id="map"></div>
                <button class="map-control-btn expand-btn" id="fullscreenBtn" onclick="toggleFullScreen()"><i class="fa-solid fa-expand"></i></button>
                <div id="mapLoadingOverlay" class="map-loading-overlay hidden"><div class="spinner"></div><span>Scanning Nearby Gas Stations...</span></div>
            </div>
            <div class="station-list-header" style="margin-top:10px;">
                <span><span id="stationCount">0</span> Stations Found</span>
                <select id="userSortOrder" class="filter-select" style="flex:0 0 140px; padding:6px 10px; font-size:12px; height:auto;">
                    <option value="nearest">Nearest Station</option><option value="price">Best Price</option>
                </select>
            </div>
        </div>
        <div id="stationCardList" class="station-scroll-list"></div>
    </div>

    <!-- MY REQUESTS -->
    <div id="myRequestsPage" class="page">
        <div class="page-content">
            <h1 class="greeting">My Price Requests</h1>
            <p class="subtext">Track your submitted fuel price suggestions</p>
            <div class="main-card"><div id="myRequestsList" class="requests-list"><p class="empty-state">Loading…</p></div></div>
        </div>
    </div>

    <!-- PROFILE -->
    <div id="profilePage" class="page">
        <div class="page-content">
            <h1 class="greeting">My Profile</h1>
            <p class="subtext">Manage your account information</p>
            <div class="main-card">
                <h3 class="card-title">Account Info</h3>
                <form id="profileInfoForm" class="form-grid" style="margin-top:14px;">
                    <div><label>Full Name</label><input type="text" id="profileName" name="name" maxlength="100" required></div>
                    <div><label>Email</label><input type="email" id="profileEmail" name="email" required></div>
                    
                    <div id="emailAuthDiv" class="hidden" style="margin-top:10px; background:rgba(239,68,68,0.1); padding:10px; border-radius:8px; border:1px solid #ef4444;">
                        <label style="color:#ef4444; font-size:12px;">Confirm Password to change email</label>
                        <input type="password" id="profilePasswordAuth" name="password" placeholder="Enter current password">
                    </div>

                    <div class="form-actions"><button type="submit" class="btn-primary-green">Save Changes</button></div>
                </form>
            </div>
            <div class="main-card">
                <h3 class="card-title">Change Password</h3>
                <form id="profilePasswordForm" class="form-grid" style="margin-top:14px;">
                    <div><label>Current Password</label><input type="password" id="currentPassword" name="current_password" required></div>
                    <div><label>New Password</label><input type="password" id="newPassword" name="new_password" required minlength="6"></div>
                    <div><label>Confirm New Password</label><input type="password" id="confirmNewPassword" name="confirm_password" required minlength="6"></div>
                    <div class="form-actions"><button type="submit" class="btn-primary-green">Update Password</button></div>
                </form>
            </div>
        </div>
    </div>

    <!-- SETTINGS -->
    <div id="settingsPage" class="page">
        <div class="page-content">
            <h1 class="greeting">Settings</h1>

            <!-- MOTORCYCLE REGISTRATION -->
            <div class="main-card settings-card" style="margin-bottom:16px;">
                <div class="settings-item">
                    <div>
                        <h4>My Motorcycle</h4>
                        <p style="color:var(--text-muted); font-size:13px;">
                            <?= $motorcycle ? 'Registered: ' . htmlspecialchars($motorcycle['brand'] . ' ' . $motorcycle['model']) : 'Register your motorcycle to calibrate fuel readings.' ?>
                        </p>
                    </div>
                </div>
                
                <?php if (!$motorcycle): ?>
                <form id="registerMotorcycleForm" style="margin-top:16px; display:flex; flex-direction:column; gap:10px;">
                    <div style="display:flex; gap:10px;">
                        <div style="flex:1;">
                            <label style="font-size:12px; color:var(--text-secondary);">Brand</label>
                            <input type="text" id="motoBrand" placeholder="e.g. Honda" required style="width:100%; padding:12px; border-radius:8px; border:1px solid var(--border-light); background:var(--bg-input); color:#fff;">
                        </div>
                        <div style="flex:1;">
                            <label style="font-size:12px; color:var(--text-secondary);">Model</label>
                            <input type="text" id="motoModel" placeholder="e.g. Click 125i" required style="width:100%; padding:12px; border-radius:8px; border:1px solid var(--border-light); background:var(--bg-input); color:#fff;">
                        </div>
                    </div>
                    <div style="display:flex; gap:10px;">
                        <div style="flex:1;">
                            <label style="font-size:12px; color:var(--text-secondary);">Year</label>
                            <input type="number" id="motoYear" placeholder="2023" min="1900" max="2099" required style="width:100%; padding:12px; border-radius:8px; border:1px solid var(--border-light); background:var(--bg-input); color:#fff;">
                        </div>
                        <div style="flex:1;">
                            <label style="font-size:12px; color:var(--text-secondary);">Tank Capacity (L)</label>
                            <input type="number" id="motoTank" step="0.1" placeholder="4.2" required style="width:100%; padding:12px; border-radius:8px; border:1px solid var(--border-light); background:var(--bg-input); color:#fff;">
                        </div>
                    </div>
                    <div style="display:flex; gap:10px;">
                        <div style="flex:1;">
                            <label style="font-size:12px; color:var(--text-secondary);">Plate Number</label>
                            <input type="text" id="motoPlate" placeholder="ABC-1234" required style="width:100%; padding:12px; border-radius:8px; border:1px solid var(--border-light); background:var(--bg-input); color:#fff; text-transform:uppercase;">
                        </div>
                        <div style="flex:1;">
                            <label style="font-size:12px; color:var(--text-secondary);">Fuel Type</label>
                            <select id="motoFuel" required style="width:100%; padding:12px; border-radius:8px; border:1px solid var(--border-light); background:var(--bg-input); color:#fff;">
                                <option value="Regular">Regular</option>
                                <option value="Premium">Premium</option>
                            </select>
                        </div>
                    </div>
                    <button type="submit" class="btn-primary-green" style="margin-top:8px;">Save Motorcycle</button>
                    <div id="motoMsg" style="font-size:13px; text-align:center;"></div>
                </form>
                <?php else: ?>
                <div style="margin-top:16px; display:grid; grid-template-columns:1fr 1fr; gap:10px; font-size:13px; color:var(--text-secondary);">
                    <div><strong>Plate No:</strong> <?= htmlspecialchars($motorcycle['plateNumber']) ?></div>
                    <div><strong>Year:</strong> <?= htmlspecialchars($motorcycle['yearModel']) ?></div>
                    <div><strong>Fuel:</strong> <?= htmlspecialchars($motorcycle['fuelType']) ?></div>
                    <div><strong>Tank:</strong> <?= number_format($motorcycle['tankCapacity'], 1) ?> L</div>
                </div>
                <?php endif; ?>
            </div>

            <div class="main-card settings-card" style="margin-bottom:16px;">
                <div class="settings-item"><div><h4>Alert Threshold</h4><p style="color:var(--text-muted); font-size:13px;">Show a low-fuel warning below this fuel level</p></div></div>
                <form id="thresholdForm" style="margin-top:16px; display:flex; flex-direction:column; gap:12px;">
                    <div style="display:flex; align-items:center; gap:14px;">
                        <div style="flex:1; min-width:0;">
                            <input type="range" id="thresholdSlider" min="0" max="100" step="1"
                                   value="<?= $device ? (int)$device['alert_threshold_pct'] : 25 ?>"
                                   style="width:100%; height:6px; background:#2d3348; border-radius:3px; outline:none; cursor:pointer; -webkit-appearance:none; appearance:none;">
                            <div style="display:flex; justify-content:space-between; font-size:11px; color:#8b92a5; margin-top:6px;">
                                <span>0%</span><span>50%</span><span>100%</span>
                            </div>
                        </div>
                        <div style="display:flex; align-items:center; gap:6px;">
                            <input type="number" id="thresholdInput" min="0" max="100" step="1"
                                   value="<?= $device ? (int)$device['alert_threshold_pct'] : 25 ?>"
                                   style="width:78px; padding:10px 12px; border:1.5px solid var(--border-light); border-radius:8px; background:var(--bg-input); color:var(--text-main); text-align:center; font-size:15px; font-weight:600;">
                            <span style="color:#8b92a5; font-size:14px;">%</span>
                        </div>
                    </div>
                    <button type="submit" class="btn-primary-green">Save Threshold</button>
                    <div id="thresholdMsg" style="font-size:13px; text-align:center;"></div>
                </form>
            </div>

            <div class="main-card settings-card">
                <div class="settings-item"><div><h4>Device Registration</h4><p>Status: <strong class="status-text <?= $device ? 'paired' : '' ?>"><?= $device ? 'Paired' : 'Not paired' ?></strong></p></div></div>
                <?php if (!$device): ?>
                <form id="pairDeviceForm" class="pair-form" style="margin-top:16px; display:flex; flex-direction:column; gap:10px;">
                    <p style="font-size:12px; color:var(--text-muted); margin-bottom:4px;">Enter your Device ID and the Pairing Code shown on your ESP32.</p>
                    <input type="text" name="device_id" id="deviceIdInput" placeholder="Device ID (e.g. IFUELMO-ESP32-001)" required>
                    <input type="text" name="pairing_code" id="pairingCodeInput" placeholder="Pairing Code" required>
                    <button type="submit" class="btn-primary-green">Connect Device</button>
                    <div id="pairMsg" style="font-size:12px; margin-top:8px; text-align:center;"></div>
                </form>
                <?php else: ?>
                <div style="margin-top:16px; display:flex; flex-direction:column; gap:10px;">
                    
                    <!-- UNPAIR FORM -->
                    <form id="unpairForm" method="POST" action="unpair_device.php">
                        <input type="hidden" name="device_id" value="<?= $device['id'] ?>">
                        <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($_SESSION['device_csrf']) ?>">
                        <button type="submit" class="btn-danger" onclick="return confirm('Are you sure you want to unpair this device?');">Unpair Device</button>
                    </form>

                    <!-- DISCONNECT WIFI FORM -->
                    <form id="disconnectWifiForm" method="POST" action="reset_device_wifi.php">
                        <input type="hidden" name="device_id" value="<?= $device['id'] ?>">
                        <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($_SESSION['device_csrf']) ?>">
                        <button type="button" id="disconnectWifiBtn" class="btn-ghost" style="border-color:#eab308; color:#eab308; width:100%; padding:12px; border-radius:var(--radius-btn); font-weight:600; cursor:pointer; background:transparent;">
                            <i class="fas fa-wifi"></i> Disconnect ESP32 Wi-Fi
                        </button>
                    </form>

                </div>
                <?php endif; ?>
            </div>

            <a href="?logout=1" class="btn-danger-outline" style="margin-top:20px; text-align:center; display:block; text-decoration:none;">Logout</a>
        </div>
    </div>

</div>

<!-- FORGOT PASSWORD MODAL -->
<div id="forgotPasswordModal" class="modal-overlay hidden">
    <div class="modal-card" style="max-width: 400px;">
        <div class="modal-header">
            <h3>Reset Password</h3>
            <button class="modal-close" onclick="closeForgotPasswordModal()">&times;</button>
        </div>
        <p style="font-size:13px; color:var(--text-muted); margin-bottom:15px; text-align:center;">
            Enter your email address and we'll send you a link to reset your password.
        </p>
        <form id="forgotPasswordForm" class="form-grid">
            <input type="email" id="forgotEmail" placeholder="aeiou@example.com" required style="text-align:center;">
            <div id="forgotMsg" style="color:#ef4444; font-size:12px; text-align:center; display:none;"></div>
            <button type="submit" class="btn-primary-green" id="forgotSubmitBtn" style="margin-top:10px;">Send Reset Link</button>
        </form>
    </div>
</div>

<!-- RESET PASSWORD MODAL -->
<div id="resetPasswordModal" class="modal-overlay hidden">
    <div class="modal-card" style="max-width: 400px;">
        <div class="modal-header">
            <h3>Create New Password</h3>
        </div>
        <form id="resetPasswordForm" class="form-grid">
            <input type="hidden" id="resetToken" value="">
            <label>New Password</label>
            <input type="password" id="newResetPassword" placeholder="••••••••••••••••" required minlength="6">
            <label>Confirm New Password</label>
            <input type="password" id="confirmResetPassword" placeholder="••••••••••••••••" required minlength="6">
            <div id="resetMsg" style="color:#ef4444; font-size:12px; text-align:center; display:none;"></div>
            <button type="submit" class="btn-primary-green" id="resetSubmitBtn" style="margin-top:10px;">Update Password</button>
        </form>
    </div>
</div>

<!-- OTP MODAL -->
<div id="otpModal" class="modal-overlay hidden">
    <div class="modal-card" style="max-width: 400px;">
        <div class="modal-header">
            <h3>Verify Your Email</h3>
        </div>
        <p style="font-size:13px; color:var(--text-muted); margin-bottom:15px; text-align:center;">
            We sent a 6-digit code to <strong id="otpEmailDisplay"></strong>. Please enter it below.
        </p>
        <form id="otpForm" class="form-grid">
            <input type="text" id="otpCodeInput" placeholder="123456" maxlength="6" style="text-align:center; font-size:24px; letter-spacing:5px; font-weight:bold;" required>
            <div id="otpError" style="color:#ef4444; font-size:12px; text-align:center; display:none;"></div>
            <button type="submit" class="btn-primary-green" id="verifyBtn" style="margin-top:10px;">Verify Account</button>
            
            <div style="text-align:center; margin-top:15px;">
                <span style="font-size:12px; color:var(--text-muted);">Didn't receive the code? </span>
                <button type="button" id="resendOtpBtn" style="background:none; border:none; color:#22c55e; font-size:12px; font-weight:600; cursor:pointer; padding:0;">Resend (30s)</button>
            </div>
        </form>
    </div>
</div>

<!-- PAIR DEVICE PROMPT MODAL -->
<div id="pairPromptModal" class="modal-overlay hidden">
    <div class="modal-card">
        <div class="modal-icon warning" style="background:rgba(234,179,8,0.15); color:#eab308; border:2px solid rgba(234,179,8,0.3);"><i class="fas fa-microchip"></i></div>
        <h3>Welcome to iFuelMo!</h3>
        <p>You don't have an ESP32 device paired yet. Would you like to pair it now to get live fuel readings?</p>
        <div style="display:flex; gap:10px; margin-top:16px;">
            <button type="button" onclick="document.getElementById('pairPromptModal').classList.add('hidden')" style="flex:1; padding:12px; border:0; border-radius:8px; font-weight:600; cursor:pointer; background:#2d3348; color:#fff;">Later</button>
            <button type="button" onclick="document.getElementById('pairPromptModal').classList.add('hidden'); document.querySelector('.menu-item[data-target=\'settingsPage\']').click(); setTimeout(()=>document.getElementById('deviceIdInput').focus(), 500);" style="flex:1; padding:12px; border:0; border-radius:8px; font-weight:600; cursor:pointer; background:#22c55e; color:#000;">Pair Now</button>
        </div>
    </div>
</div>
    
<!-- EMAIL CHANGE OTP MODAL -->
<div id="emailOtpModal" class="modal-overlay hidden">
    <div class="modal-card" style="max-width: 400px;">
        <div class="modal-header">
            <h3>Verify New Email</h3>
        </div>
        <p style="font-size:13px; color:var(--text-muted); margin-bottom:15px; text-align:center;">
            We sent a 6-digit code to <strong id="newEmailDisplay"></strong>. Please enter it below to confirm the change.
        </p>
        <form id="emailOtpForm" class="form-grid">
            <input type="text" id="emailOtpInput" placeholder="123456" maxlength="6" style="text-align:center; font-size:24px; letter-spacing:5px; font-weight:bold;" required>
            <div id="emailOtpError" style="color:#ef4444; font-size:12px; text-align:center; display:none;"></div>
            <button type="submit" class="btn-primary-green" id="verifyEmailBtn" style="margin-top:10px;">Confirm Email</button>
        </form>
    </div>
</div>

<!-- SUGGEST PRICE MODAL -->
<div id="suggestModal" class="modal-overlay hidden">
    <div class="modal-card" style="max-width:480px;">
        <div class="modal-header">
            <h3>Suggest Price Updates</h3>
            <button class="modal-close" onclick="document.getElementById('suggestModal').classList.add('hidden')">&times;</button>
        </div>
        <form id="suggestForm" class="form-grid" enctype="multipart/form-data">
            <input type="hidden" id="suggestStation" required>
            <div class="suggest-station-preview">
                <div style="font-size:11px; color:var(--text-muted); margin-bottom:4px; text-transform:uppercase; letter-spacing:0.5px;">Reporting for:</div>
                <strong id="suggestStationName" style="font-size:15px; display:block; color:var(--accent-green);">—</strong>
            </div>
            <div style="font-size:12px; color:var(--text-muted); margin-bottom:-4px;">Fill in the new price for any fuel type you want to update. Leave the others blank.</div>
            <div id="fuelInputsContainer" style="display:flex; flex-direction:column; gap:10px; margin-bottom:8px;"></div>
            <div>
                <label>Photo Evidence (Optional)</label>
                <input type="file" id="suggestPhoto" accept="image/jpeg,image/png,image/webp" style="padding:8px; font-size:11px;">
                <div style="font-size:10px; color:var(--text-muted); margin-top:4px;">Max 5MB. JPG, PNG, or WebP only.</div>
            </div>
            <div>
                <label>Notes / Comments (Optional)</label>
                <textarea id="suggestComment" rows="2" maxlength="1000" placeholder="e.g. Saw a sign at 5pm today."></textarea>
            </div>
            <div id="suggestMsg" style="font-size:12px; font-weight:600; margin-top:4px;"></div>
            <div class="form-actions">
                <button type="button" class="btn-ghost" onclick="document.getElementById('suggestModal').classList.add('hidden')">Cancel</button>
                <button type="submit" class="btn-primary-green">Submit Updates</button>
            </div>
        </form>
    </div>
</div>

<!-- DELETE HISTORY MODAL -->
<div id="deleteHistoryModal" class="modal-overlay hidden">
    <div class="modal-card">
        <div class="modal-icon error"><i class="fas fa-trash-alt"></i></div>
        <h3>Delete trip history?</h3>
        <p>This permanently deletes all recorded GPS trip segments for your device. Your ML predictions and simulated training data are not affected. This cannot be undone.</p>
        <div style="display:flex; gap:10px; margin-top:16px;">
            <button type="button" id="cancelDeleteHistoryBtn" style="flex:1; padding:12px 16px; border:0; border-radius:8px; font-size:15px; font-weight:600; cursor:pointer; background:#2d3348; color:#fff;">Cancel</button>
            <button type="button" id="confirmDeleteHistoryBtn" style="flex:1; padding:12px 16px; border:0; border-radius:8px; font-size:15px; font-weight:600; cursor:pointer; background:#ef4444; color:#fff;">Delete</button>
        </div>
        <div id="deleteHistoryStatus" style="margin-top:12px; font-size:13px; text-align:center;"></div>
    </div>
</div>

<!-- PLAN A TRIP MODAL -->
<div id="planTripModal" class="modal-overlay hidden">
    <div class="modal-card" style="max-width: 540px;">
        <div class="modal-header">
            <h3>Plan a Trip</h3>
            <button class="modal-close" onclick="document.getElementById('planTripModal').classList.add('hidden')">&times;</button>
        </div>
        
        <!-- Search Bars -->
        <div style="position: relative; margin-bottom: 12px; z-index: 2000;">
            <div style="display:flex; gap:8px; margin-bottom: 8px;">
                <div style="width: 32px; display:flex; align-items:center; justify-content:center; color:#22c55e;"><i class="fa-solid fa-circle-dot" style="font-size:12px;"></i></div>
                <input type="text" id="tripStartInput" placeholder="Search Starting Point..." autocomplete="off" style="flex:1; padding:12px; border-radius:8px; border:1px solid var(--border-light); background:var(--bg-input); color:#fff; font-size:13px;">
                <button type="button" id="tripStartBtn" class="btn-primary-green" style="width:48px; padding:0; border-radius:8px;"><i class="fa-solid fa-search"></i></button>
            </div>
            <div style="display:flex; gap:8px;">
                <div style="width: 32px; display:flex; align-items:center; justify-content:center; color:#ef4444;"><i class="fa-solid fa-location-dot" style="font-size:14px;"></i></div>
                <input type="text" id="tripEndInput" placeholder="Search Destination..." autocomplete="off" style="flex:1; padding:12px; border-radius:8px; border:1px solid var(--border-light); background:var(--bg-input); color:#fff; font-size:13px;">
                <button type="button" id="tripEndBtn" class="btn-primary-green" style="width:48px; padding:0; border-radius:8px;"><i class="fa-solid fa-search"></i></button>
            </div>
            <div id="tripSearchSuggestions" class="hidden" style="position:absolute; top:100%; left:40px; right:56px; background:var(--bg-card); border:1px solid var(--border-light); border-radius:8px; margin-top:4px; max-height:200px; overflow-y:auto; z-index:2500; box-shadow:0 8px 24px rgba(0,0,0,0.5);"></div>
        </div>

        <div id="tripInstruction" style="background:rgba(59,130,246,0.15); color:#3b82f6; padding:10px; border-radius:8px; font-size:13px; font-weight:600; text-align:center; margin-bottom:12px;">
            <i class="fa-solid fa-location-dot"></i> Tap on the map to set your <b>Starting Point</b>
        </div>

        <div style="height: 300px; flex-shrink: 0; border-radius: 12px; overflow: hidden; border: 1px solid var(--border-light); position: relative; z-index: 1;">
            <div id="tripMap" style="width: 100%; height: 100%;"></div>
            <button type="button" id="locateMeBtn" title="Find My Location" style="position:absolute; top:10px; right:10px; z-index:1000; background:rgba(35, 40, 59, 0.9); border:1px solid var(--border-light); color:#fff; width:36px; height:36px; border-radius:8px; display:flex; align-items:center; justify-content:center; cursor:pointer; box-shadow:0 2px 6px rgba(0,0,0,0.4);"><i class="fa-solid fa-location-crosshairs" style="font-size:16px;"></i></button>
        </div>

        <div style="display:flex; gap:10px; margin-top:16px;">
            <button type="button" id="resetTripBtn" class="btn-ghost" style="flex:1; padding:12px;">Reset Pins</button>
            <button type="button" id="findStopsBtn" class="btn-primary-green" style="flex:2; padding:12px; opacity:0.5; pointer-events:none;">Find Best Fuel Stops</button>
        </div>

        <div id="planTripResults" class="hidden" style="margin-top:16px; border-top:1px solid var(--border-light); padding-top:16px;"></div>
    </div>
</div>

<!-- ESP32 OFFLINE -->
<div id="offlineModal" class="modal-overlay hidden">
    <div class="modal-card">
        <div class="modal-icon error"><i class="fas fa-exclamation-triangle"></i></div>
        <h3>ESP32 Disconnected</h3>
        <p>Oops! The ESP32 is off. Please turn it back on to continue receiving live updates.</p>
        <button id="closeModalBtn" class="btn-primary-green" style="margin-top:15px;">Continue Offline</button>
    </div>
</div>
    
<!-- LOW FUEL ALERT MODAL -->
<div id="lowFuelModal" class="modal-overlay hidden">
    <div class="modal-card" style="max-width: 400px;">
        <div class="modal-icon error" style="background:rgba(234,179,8,0.15); color:#eab308; border:2px solid rgba(234,179,8,0.3);">
            <i class="fas fa-gas-pump"></i>
        </div>
        <h3>Low Fuel Warning</h3>
        <p>Your fuel has dropped below your alert threshold (<strong id="alertThresholdText">30</strong>%). Current fuel is <strong id="currentFuelText">0</strong>%.</p>
        
        <div style="display:flex; flex-direction:column; gap:10px; margin-top:16px;">
            <button type="button" class="btn-primary-green" onclick="window.findNearestStation()" style="display:flex; align-items:center; justify-content:center; gap:8px;">
                <i class="fa-solid fa-location-crosshairs"></i> Find Nearest Station
            </button>
            <button type="button" class="btn-primary-green" onclick="window.findCheapestStation()" style="display:flex; align-items:center; justify-content:center; gap:8px; background:#3b82f6; color:#fff;">
                <i class="fa-solid fa-tags"></i> Find Cheapest Station
            </button>
            
            <!-- NEW SNOOZE BUTTON -->
            <button type="button" class="btn-ghost" onclick="window.snoozeLowFuel()" style="border:1px solid #eab308; color:#eab308;">
                <i class="fa-solid fa-clock"></i> Snooze (5 mins)
            </button>
            
            <button type="button" class="btn-ghost" onclick="document.getElementById('lowFuelModal').classList.add('hidden')" style="border:1px solid #ef4444; color:#ef4444;">
                Dismiss
            </button>
        </div>
    </div>
</div>

<!-- ESP32 ONLINE -->
<div id="onlineModal" class="modal-overlay hidden">
    <div class="modal-card">
        <div class="modal-icon success"><i class="fas fa-check-circle"></i></div>
        <h3>We're Back Online!</h3>
        <p>Connection restored. The ESP32 is now sending live data to your dashboard.</p>
        <button id="closeOnlineModalBtn" class="btn-primary-green" style="margin-top:15px;">Awesome!</button>
    </div>
</div>

<script src="https://unpkg.com/leaflet@1.9.4/dist/leaflet.js"></script>
<script>
    window.CSRF_USER = <?= json_encode(csrf_token('user')) ?>;
    window.IFUELMO_TANK_LITERS = <?= json_encode($activeTankLiters) ?>;
</script>
<script src="assets/js/app.js"></script>
<script src="assets/js/dashboard.js"></script>
<script src="assets/js/map.js"></script>
<script src="assets/js/notifications.js"></script>
<!-- REMOVED profile.js to prevent conflicting submit events -->
<script src="assets/js/my_requests.js"></script>
<script src="assets/js/tracking.js"></script>
<script src="assets/js/suggest.js"></script>
<script src="assets/js/recommend.js"></script>
<script src="assets/js/arrival.js"></script>

<script>
// GLOBAL UI POPUP FUNCTIONS
window.showCustomToast = function(msg, type = 'success') {
    const t = document.getElementById('customToast');
    t.textContent = msg;
    t.style.borderColor = type === 'success' ? '#22c55e' : '#ef4444';
    t.style.color = type === 'success' ? '#fff' : '#fecaca';
    t.style.display = 'block';
    clearTimeout(t._timeout);
    t._timeout = setTimeout(() => { t.style.display = 'none'; }, 3000);
};

// Main App Scripts
(function() {
    // --- 1. PROMPT PAIRING IF NO DEVICE ---
    const hasDevice = <?= $device ? 'true' : 'false' ?>;
    if (hasDevice === false && <?= $isLoggedIn ? 'true' : 'false' ?>) {
        setTimeout(() => {
            document.getElementById('pairPromptModal').classList.remove('hidden');
        }, 1500);
    }

    // --- 2. PROFILE UPDATE LOGIC ---
    const profileForm = document.getElementById('profileInfoForm');
    const emailInput = document.getElementById('profileEmail');
    const emailAuthDiv = document.getElementById('emailAuthDiv');
    const profileAuthPass = document.getElementById('profilePasswordAuth');
    const emailOtpModal = document.getElementById('emailOtpModal');
    let originalEmail = '';

    // Fetch current profile on load
    async function loadProfileData() {
        if (!emailInput) return;
        try {
            const res = await fetch('api/profile.php');
            const data = await res.json();
            if (data.success && data.user) {
                document.getElementById('profileName').value = data.user.name;
                emailInput.value = data.user.email;
                originalEmail = data.user.email; // Set the original tracker
            }
        } catch (e) {}
    }

    document.querySelectorAll('.menu-item[data-target="profilePage"]').forEach(btn => {
        btn.addEventListener('click', loadProfileData);
    });

    if (emailInput) {
        emailInput.addEventListener('input', () => {
            if (emailInput.value.trim().toLowerCase() !== originalEmail.toLowerCase()) {
                emailAuthDiv.classList.remove('hidden');
                profileAuthPass.required = true;
            } else {
                emailAuthDiv.classList.add('hidden');
                profileAuthPass.required = false;
                profileAuthPass.value = ''; 
            }
        });
    }

    if (profileForm) {
        profileForm.addEventListener('submit', async (e) => {
            e.preventDefault();
            const btn = profileForm.querySelector('button');
            btn.disabled = true; btn.textContent = 'Saving...';

            const fd = new FormData();
            fd.append('action', 'update_info');
            fd.append('name', document.getElementById('profileName').value.trim());
            fd.append('email', emailInput.value.trim());
            fd.append('password', profileAuthPass.value);
            fd.append('csrf_token', window.CSRF_USER);

            try {
                const res = await fetch('api/profile.php', {
                    method: 'POST',
                    headers: { 'X-CSRF-Token': window.CSRF_USER },
                    body: fd
                });
                const data = await res.json();
                
                if (data.success) {
                    if (data.requires_email_otp) {
                        // Show OTP Modal
                        document.getElementById('newEmailDisplay').textContent = emailInput.value.trim();
                        emailOtpModal.classList.remove('hidden');
                        showCustomToast('Verification code sent to new email.', 'success');
                    } else {
                        showCustomToast('Profile updated successfully!');
                        profileAuthPass.value = '';
                        emailAuthDiv.classList.add('hidden');
                        setTimeout(() => location.reload(), 1000);
                    }
                } else {
                    showCustomToast(data.message, 'error');
                }
            } catch { showCustomToast('Network error', 'error'); }
            finally { btn.disabled = false; btn.textContent = 'Save Changes'; }
        });
    }

    // Handle Email OTP Submit
    document.getElementById('emailOtpForm')?.addEventListener('submit', async (e) => {
        e.preventDefault();
        const btn = document.getElementById('verifyEmailBtn'); 
        const err = document.getElementById('emailOtpError'); 
        const otp = document.getElementById('emailOtpInput').value.trim();
        
        btn.disabled = true; btn.textContent = 'Verifying...'; err.style.display = 'none';
        
        const fd = new FormData(); 
        fd.append('action', 'verify_email_change'); 
        fd.append('otp', otp);
        fd.append('csrf_token', window.CSRF_USER);

        try {
            const res = await fetch('api/profile.php', {
                method: 'POST',
                headers: { 'X-CSRF-Token': window.CSRF_USER },
                body: fd
            });
            const data = await res.json();
            
            if (data.success) {
                showCustomToast('Email changed successfully!');
                setTimeout(() => location.reload(), 1000);
            } else {
                err.textContent = data.message; 
                err.style.display = 'block'; 
                btn.disabled = false; 
                btn.textContent = 'Confirm Email';
            }
        } catch { 
            err.textContent = 'Connection error.'; 
            err.style.display = 'block'; 
            btn.disabled = false; 
            btn.textContent = 'Confirm Email'; 
        }
    });

    // --- 3. CHANGE PASSWORD LOGIC ---
    const passForm = document.getElementById('profilePasswordForm');
    if (passForm) {
        passForm.addEventListener('submit', async (e) => {
            e.preventDefault();
            const newPass = document.getElementById('newPassword').value;
            const confirmPass = document.getElementById('confirmNewPassword').value;

            if (newPass !== confirmPass) {
                showCustomToast('New passwords do not match', 'error');
                return;
            }

            const btn = passForm.querySelector('button');
            btn.disabled = true; btn.textContent = 'Updating...';

            const fd = new FormData();
            fd.append('action', 'change_password');
            fd.append('current_password', document.getElementById('currentPassword').value);
            fd.append('new_password', newPass);
            fd.append('confirm_password', confirmPass);
            fd.append('csrf_token', window.CSRF_USER);

            try {
                const res = await fetch('api/profile.php', {
                    method: 'POST',
                    headers: { 'X-CSRF-Token': window.CSRF_USER },
                    body: fd
                });
                const data = await res.json();
                
                if (data.success) {
                    showCustomToast('Password updated successfully!');
                    passForm.reset();
                } else {
                    showCustomToast(data.message, 'error');
                }
            } catch { showCustomToast('Network error', 'error'); }
            finally { btn.disabled = false; btn.textContent = 'Update Password'; }
        });
    }

    // --- 4. DELETE HISTORY LOGIC (Using Custom UI) ---
    const delHistoryBtn = document.getElementById('confirmDeleteHistoryBtn');
    if (delHistoryBtn) {
        const newBtn = delHistoryBtn.cloneNode(true);
        delHistoryBtn.parentNode.replaceChild(newBtn, delHistoryBtn);
        
        newBtn.addEventListener('click', async function () {
            newBtn.disabled = true; newBtn.textContent = 'Deleting…';
            try {
                const csrf = document.body.dataset.csrf || '';
                const body = new URLSearchParams(); body.append('csrf_token', csrf);
                const res  = await fetch('delete_history.php', { method: 'POST', headers: { 'Content-Type': 'application/x-www-form-urlencoded' }, body: body.toString() });
                const data = await res.json();
                if (data.success) {
                    showCustomToast(data.message || 'Deleted.');
                    setTimeout(() => window.location.reload(), 900);
                } else {
                    showCustomToast(data.message || 'Delete failed.', 'error');
                    newBtn.disabled = false; newBtn.textContent = 'Delete';
                }
            } catch (e) {
                showCustomToast('Network error.', 'error');
                newBtn.disabled = false; newBtn.textContent = 'Delete';
            }
        });
    }

    // --- 5. THRESHOLD SLIDER ---
    const slider = document.getElementById('thresholdSlider');
    const input  = document.getElementById('thresholdInput');
    const form   = document.getElementById('thresholdForm');
    
    if (slider && input && form) {
        slider.addEventListener('input', () => { input.value = slider.value; });
        input.addEventListener('input',  () => { let v = parseInt(input.value, 10) || 0; if (v < 0) v = 0; if (v > 100) v = 100; slider.value = v; });
        form.addEventListener('submit', async (e) => {
            e.preventDefault();
            try {
                const csrf = document.body.dataset.csrf || '';
                const body = new URLSearchParams(); body.append('csrf_token', csrf); body.append('alert_threshold_pct', input.value);
                const res  = await fetch('save_threshold.php', { method: 'POST', headers: { 'Content-Type': 'application/x-www-form-urlencoded' }, body: body.toString() });
                const data = await res.json();
                showCustomToast(data.message || (data.success ? 'Saved.' : 'Save failed.'), data.success ? 'success' : 'error');
            } catch { showCustomToast('Network error', 'error'); }
        });
    }

    // --- 6. MOTORCYCLE REGISTRATION ---
    const motoForm = document.getElementById('registerMotorcycleForm');
    if (motoForm) {
        motoForm.addEventListener('submit', async (e) => {
            e.preventDefault();
            const btn = motoForm.querySelector('button'); btn.disabled = true; btn.textContent = 'Saving...';
            const payload = {
                brand: document.getElementById('motoBrand').value.trim(), model: document.getElementById('motoModel').value.trim(),
                yearModel: document.getElementById('motoYear').value, tankCapacity: document.getElementById('motoTank').value,
                plateNumber: document.getElementById('motoPlate').value.trim().toUpperCase(), fuelType: document.getElementById('motoFuel').value
            };
            try {
                const res = await fetch('api/register_motorcycle.php', { method: 'POST', headers: { 'Content-Type': 'application/json', 'X-CSRF-Token': window.CSRF_USER }, body: JSON.stringify(payload) });
                const data = await res.json();
                if (data.success) { showCustomToast('Motorcycle registered! Reloading...'); setTimeout(() => window.location.reload(), 1000); }
                else { showCustomToast(data.message || 'Failed to save.', 'error'); btn.disabled = false; btn.textContent = 'Save Motorcycle'; }
            } catch { showCustomToast('Network error', 'error'); btn.disabled = false; btn.textContent = 'Save Motorcycle'; }
        });
    }

    // --- 7. DISCONNECT WIFI ---
    const disconnectBtn = document.getElementById('disconnectWifiBtn');
    if (disconnectBtn) {
        disconnectBtn.addEventListener('click', async function() {
            if (!confirm('This will send a command to your ESP32 to disconnect from Wi-Fi. Proceed?')) return;
            const originalText = disconnectBtn.innerHTML;
            disconnectBtn.innerHTML = '<i class="fas fa-spinner fa-spin"></i> Sending...';
            disconnectBtn.disabled = true;
            try {
                const formData = new FormData(document.getElementById('disconnectWifiForm'));
                const res = await fetch('reset_device_wifi.php', { method: 'POST', body: formData });
                const data = await res.json();
                if (data.success) {
                    showCustomToast('WiFi Disconnect successfully!');
                    document.getElementById('dashLiveBadge').className = 'live-badge offline';
                    document.getElementById('dashLiveText').textContent = 'Offline';
                    document.getElementById('dashLastSync').textContent = 'WiFi Disconnected';
                    document.getElementById('offlineModal').classList.remove('hidden');
                } else { showCustomToast(data.message || 'Failed to disconnect', 'error'); }
            } catch { showCustomToast('Network error', 'error'); }
            finally { disconnectBtn.innerHTML = originalText; disconnectBtn.disabled = false; }
        });
    }
})();

// Auth, OTP, & Forgot Password Logic
(function() {
    const loginPage = document.getElementById('loginPage');
    const registerPage = document.getElementById('registerPage');
    const mainApp = document.getElementById('mainApp');
    const loginForm = document.getElementById('loginForm');
    const registerForm = document.getElementById('registerForm');
    const loginError = document.getElementById('loginError');
    const registerError = document.getElementById('registerError');
    const otpModal = document.getElementById('otpModal');
    let pendingEmail = '';

    // Navigation
    document.getElementById('gotoRegister')?.addEventListener('click', () => { loginPage.classList.remove('active'); registerPage.classList.add('active'); });
    document.getElementById('gotoLogin')?.addEventListener('click', () => { registerPage.classList.remove('active'); loginPage.classList.add('active'); });

    // Login
    if (loginForm) {
        loginForm.addEventListener('submit', async (e) => {
            e.preventDefault(); loginError.style.display = 'none';
            const fd = new FormData(); fd.append('action', 'login'); fd.append('email', document.getElementById('loginEmail').value.trim()); fd.append('password', document.getElementById('loginPassword').value.trim());
            try {
                const res = await fetch('index.php', { method: 'POST', body: fd }); const data = await res.json();
                if (data.success) {
                    if (data.is_admin) window.location.href = 'admin.php';
                    else { loginPage.classList.remove('active'); mainApp.classList.add('active'); setTimeout(() => location.reload(), 300); }
                } else if (data.unverified) {
                    pendingEmail = data.email;
                    document.getElementById('otpEmailDisplay').textContent = pendingEmail;
                    loginPage.classList.remove('active');
                    otpModal.classList.remove('hidden');
                } else { 
                    loginError.textContent = data.message || 'Login failed'; 
                    loginError.style.display = 'block'; 
                }
            } catch { loginError.textContent = 'Connection error'; loginError.style.display = 'block'; }
        });
    }

    // Register
    if (registerForm) {
        registerForm.addEventListener('submit', async (e) => {
            e.preventDefault(); registerError.style.display = 'none';
            const pwd = document.getElementById('regPassword').value;
            const confirmPwd = document.getElementById('regConfirmPassword').value;
            
            if (pwd !== confirmPwd) {
                registerError.textContent = 'Passwords do not match.';
                registerError.style.display = 'block';
                return;
            }

            const fd = new FormData(); 
            fd.append('action', 'register'); 
            fd.append('name', document.getElementById('regName').value.trim()); 
            fd.append('email', document.getElementById('regEmail').value.trim()); 
            fd.append('password', pwd);
            fd.append('confirm_password', confirmPwd);
            
            try {
                const res = await fetch('index.php', { method: 'POST', body: fd }); const data = await res.json();
                if (data.success && data.require_otp) {
                    pendingEmail = data.email; 
                    document.getElementById('otpEmailDisplay').textContent = pendingEmail; 
                    registerPage.classList.remove('active'); 
                    otpModal.classList.remove('hidden');
                } else { 
                    registerError.textContent = data.message || 'Registration failed'; 
                    registerError.style.display = 'block'; 
                }
            } catch { registerError.textContent = 'Connection error'; registerError.style.display = 'block'; }
        });
    }

    // OTP Verification
    document.getElementById('otpForm')?.addEventListener('submit', async (e) => {
        e.preventDefault();
        const btn = document.getElementById('verifyBtn'); const err = document.getElementById('otpError'); const otp = document.getElementById('otpCodeInput').value.trim();
        btn.disabled = true; btn.textContent = 'Verifying...'; err.style.display = 'none';
        const fd = new FormData(); fd.append('action', 'verify_otp'); fd.append('email', pendingEmail); fd.append('otp', otp);
        try {
            const res = await fetch('index.php', { method: 'POST', body: fd }); const data = await res.json();
            if (data.success) { btn.textContent = 'Success!'; setTimeout(() => location.reload(), 500); }
            else { err.textContent = data.message; err.style.display = 'block'; btn.disabled = false; btn.textContent = 'Verify Account'; }
        } catch { err.textContent = 'Connection error.'; err.style.display = 'block'; btn.disabled = false; btn.textContent = 'Verify Account'; }
    });

    // Resend OTP Logic (30s cooldown)
    const resendBtn = document.getElementById('resendOtpBtn');
    if (resendBtn) {
        let cooldown = false;
        resendBtn.addEventListener('click', async function() {
            if (cooldown) return;
            
            resendBtn.textContent = 'Sending...';
            resendBtn.disabled = true;
            
            const fd = new FormData(); fd.append('action', 'resend_otp'); fd.append('email', pendingEmail);
            try {
                const res = await fetch('index.php', { method: 'POST', body: fd }); const data = await res.json();
                if (data.success) {
                    document.getElementById('otpError').style.display = 'none';
                    
                    cooldown = true;
                    let timeLeft = 30;
                    resendBtn.textContent = `Resend (${timeLeft}s)`;
                    
                    const timer = setInterval(() => {
                        timeLeft--;
                        resendBtn.textContent = `Resend (${timeLeft}s)`;
                        if (timeLeft <= 0) {
                            clearInterval(timer);
                            cooldown = false;
                            resendBtn.textContent = 'Resend Code';
                            resendBtn.disabled = false;
                        }
                    }, 1000);
                } else {
                    showCustomToast(data.message, 'error');
                    resendBtn.textContent = 'Resend Code';
                    resendBtn.disabled = false;
                }
            } catch {
                showCustomToast('Connection error.', 'error');
                resendBtn.textContent = 'Resend Code';
                resendBtn.disabled = false;
            }
        });
    }

    // Forgot Password Logic
    const forgotModal = document.getElementById('forgotPasswordModal');
    const resetModal = document.getElementById('resetPasswordModal');
    
    document.getElementById('gotoForgotPassword')?.addEventListener('click', () => {
        document.getElementById('loginPage').classList.remove('active');
        forgotModal.classList.remove('hidden');
    });
    
        // Function to properly close the Forgot Modal and bring back login
    window.closeForgotPasswordModal = function() {
        forgotModal.classList.add('hidden');
        document.getElementById('loginPage').classList.add('active');
    };

    document.getElementById('forgotPasswordForm')?.addEventListener('submit', async (e) => {
        e.preventDefault();
        const btn = document.getElementById('forgotSubmitBtn');
        const msg = document.getElementById('forgotMsg');
        
        btn.disabled = true; btn.textContent = 'Sending...'; msg.style.display = 'none';
        
        const fd = new FormData(); 
        fd.append('action', 'forgot_password'); 
        fd.append('email', document.getElementById('forgotEmail').value.trim());
        
        try {
            const res = await fetch('index.php', { method: 'POST', body: fd }); 
            const data = await res.json();
            
            if (data.success) {
                msg.style.display = 'block';
                msg.style.color = '#22c55e';
                msg.textContent = data.message;
                btn.textContent = 'Email Sent!';
                setTimeout(() => {
                    forgotModal.classList.add('hidden');
                    document.getElementById('loginPage').classList.add('active');
                    btn.disabled = false; btn.textContent = 'Send Reset Link';
                    msg.style.display = 'none';
                }, 3000);
            }
        } catch {
            msg.style.display = 'block'; msg.style.color = '#ef4444'; msg.textContent = 'Connection error.';
            btn.disabled = false; btn.textContent = 'Send Reset Link';
        }
    });

    // Check for Reset Token in URL
    const urlParams = new URLSearchParams(window.location.search);
    const token = urlParams.get('reset_token');
    if (token) {
        document.getElementById('resetToken').value = token;
        document.getElementById('loginPage').classList.remove('active');
        resetModal.classList.remove('hidden');
    }

    // Handle Reset Password Submit
    document.getElementById('resetPasswordForm')?.addEventListener('submit', async (e) => {
        e.preventDefault();
        const btn = document.getElementById('resetSubmitBtn');
        const msg = document.getElementById('resetMsg');
        
        const pwd = document.getElementById('newResetPassword').value;
        const confirm = document.getElementById('confirmResetPassword').value;
        
        if (pwd !== confirm) {
            msg.style.display = 'block'; msg.style.color = '#ef4444'; msg.textContent = 'Passwords do not match.';
            return;
        }

        btn.disabled = true; btn.textContent = 'Updating...'; msg.style.display = 'none';
        
        const fd = new FormData(); 
        fd.append('action', 'reset_password');
        fd.append('token', document.getElementById('resetToken').value);
        fd.append('password', pwd);
        fd.append('confirm_password', confirm);
        
        try {
            const res = await fetch('index.php', { method: 'POST', body: fd }); 
            const data = await res.json();
            
            if (data.success) {
                msg.style.display = 'block'; msg.style.color = '#22c55e'; msg.textContent = data.message;
                btn.textContent = 'Success!';
                setTimeout(() => {
                    resetModal.classList.add('hidden');
                    document.getElementById('loginPage').classList.add('active');
                    window.history.replaceState({}, document.title, window.location.pathname);
                    btn.disabled = false; btn.textContent = 'Update Password';
                    msg.style.display = 'none';
                }, 2000);
            } else {
                msg.style.display = 'block'; msg.style.color = '#ef4444'; msg.textContent = data.message;
                btn.disabled = false; btn.textContent = 'Update Password';
            }
        } catch {
            msg.style.display = 'block'; msg.style.color = '#ef4444'; msg.textContent = 'Connection error.';
            btn.disabled = false; btn.textContent = 'Update Password';
        }
    });
})();

// Plan a Trip Logic (Final with Dual Search Bars)
(function() {
    const resetBtn = document.getElementById('resetTripBtn');
    const findBtn = document.getElementById('findStopsBtn');
    const locateBtn = document.getElementById('locateMeBtn');
    
    const startInput = document.getElementById('tripStartInput');
    const startBtn = document.getElementById('tripStartBtn');
    const endInput = document.getElementById('tripEndInput');
    const endBtn = document.getElementById('tripEndBtn');
    
    const instruction = document.getElementById('tripInstruction');
    const resultsDiv = document.getElementById('planTripResults');
    const searchSuggestions = document.getElementById('tripSearchSuggestions');
    
    let tripMap = null;
    let stationsLayer = null;
    let startMarker = null;
    let endMarker = null;
    let routePolyline = null;
    let userLocationMarker = null;
    
    let startLatLng = null;
    let endLatLng = null;
    let searchTimeout = null;

    const modal = document.getElementById('planTripModal');
    const observer = new MutationObserver((mutations) => {
        mutations.forEach((mutation) => {
            if (mutation.attributeName === "class" && !modal.classList.contains('hidden')) initTripMap();
        });
    });
    observer.observe(modal, { attributes: true });

    function initTripMap() {
        if (tripMap) { setTimeout(() => tripMap.invalidateSize(), 200); return; }

        tripMap = L.map('tripMap', { zoomControl: false, dragging: !L.Browser.mobile }).setView([10.3157, 123.8854], 12);
        L.tileLayer('https://tile.openstreetmap.org/{z}/{x}/{y}.png', { maxZoom: 19 }).addTo(tripMap);
        stationsLayer = L.layerGroup().addTo(tripMap);

        tripMap.on('click', function(e) {
            if (!startLatLng) setStartPoint(e.latlng); else if (!endLatLng) setEndPoint(e.latlng);
            searchSuggestions.classList.add('hidden');
        });

        locateBtn.addEventListener('click', function() {
            if (!navigator.geolocation) return alert('Geolocation not supported');
            const originalIcon = locateBtn.innerHTML; locateBtn.innerHTML = '<i class="fas fa-spinner fa-spin" style="font-size:16px;"></i>';
            navigator.geolocation.getCurrentPosition(
                (pos) => {
                    const latlng = L.latLng(pos.coords.latitude, pos.coords.longitude); tripMap.setView(latlng, 15);
                    if (userLocationMarker) tripMap.removeLayer(userLocationMarker);
                    userLocationMarker = L.marker(latlng, { icon: L.divIcon({ html: `<div style="background:#3b82f6; width:20px; height:20px; border-radius:50%; border:3px solid #fff; box-shadow:0 0 10px rgba(59,130,246,0.8);"></div>`, iconSize: [20, 20], iconAnchor: [10, 10] }) }).addTo(tripMap).bindPopup("You are here").openPopup();
                    if (startMarker) tripMap.removeLayer(startMarker); startLatLng = null; setStartPoint(latlng);
                    locateBtn.innerHTML = originalIcon; searchSuggestions.classList.add('hidden');
                },
                (err) => { alert('Location denied.'); locateBtn.innerHTML = originalIcon; },
                { enableHighAccuracy: true, timeout: 10000 }
            );
        });

        function handleInput(inputElement, isStart) {
            clearTimeout(searchTimeout);
            const query = inputElement.value.trim();
            if (query.length < 3) { searchSuggestions.classList.add('hidden'); return; }
            searchTimeout = setTimeout(async () => {
                try {
                    const res = await fetch(`https://nominatim.openstreetmap.org/search?format=jsonv2&q=${encodeURIComponent(query)}&countrycodes=ph&limit=5`);
                    const data = await res.json();
                    if (data.length > 0) {
                        searchSuggestions.innerHTML = data.map(place => `
                            <div class="search-suggestion-item" data-lat="${place.lat}" data-lon="${place.lon}" style="padding:10px 12px; border-bottom:1px solid var(--border-light); cursor:pointer; font-size:12px; color:var(--text-main);">
                                <i class="fa-solid fa-location-dot" style="color:var(--text-muted); margin-right:6px;"></i> ${place.display_name}
                            </div>
                        `).join('');
                        searchSuggestions.classList.remove('hidden');
                        document.querySelectorAll('.search-suggestion-item').forEach(item => {
                            item.addEventListener('click', function() {
                                const latlng = L.latLng(parseFloat(this.dataset.lat), parseFloat(this.dataset.lon));
                                inputElement.value = this.innerText.trim(); searchSuggestions.classList.add('hidden'); tripMap.setView(latlng, 15);
                                if (isStart) { if (startMarker) tripMap.removeLayer(startMarker); startLatLng = null; setStartPoint(latlng); }
                                else { if (endMarker) tripMap.removeLayer(endMarker); endLatLng = null; setEndPoint(latlng); }
                            });
                        });
                    } else searchSuggestions.classList.add('hidden');
                } catch (e) { console.error(e); }
            }, 500); 
        }

        startInput.addEventListener('input', () => handleInput(startInput, true));
        endInput.addEventListener('input', () => handleInput(endInput, false));
    }

    function setStartPoint(latlng) {
        startLatLng = latlng;
        startMarker = L.marker(startLatLng, { icon: L.divIcon({ html: `<div style="background:#22c55e; width:16px; height:16px; border-radius:50%; border:3px solid #fff;"></div>`, iconSize: [16, 16], iconAnchor: [8, 8] }) }).addTo(tripMap);
        if (startInput.value === '') startInput.value = "Custom Map Location";
        instruction.innerHTML = `<i class="fa-solid fa-flag-checkered" style="color:#ef4444;"></i> Now set your <b>Destination</b>`;
        checkReady();
    }

    function setEndPoint(latlng) {
        endLatLng = latlng;
        endMarker = L.marker(endLatLng, { icon: L.divIcon({ html: `<div style="background:#ef4444; width:16px; height:16px; border-radius:50%; border:3px solid #fff;"></div>`, iconSize: [16, 16], iconAnchor: [8, 8] }) }).addTo(tripMap);
        if (endInput.value === '') endInput.value = "Custom Map Location";
        instruction.innerHTML = `<i class="fa-solid fa-check" style="color:#22c55e;"></i> Ready! Calculating route...`;
        tripMap.fitBounds(L.latLngBounds([startLatLng, endLatLng]), { padding: [30, 30] });
        checkReady();
    }

    function checkReady() { if (startLatLng && endLatLng) drawRouteAndFetch(); }

    async function drawRouteAndFetch() {
        findBtn.textContent = 'Calculating...'; findBtn.disabled = true; resultsDiv.classList.add('hidden'); stationsLayer.clearLayers();
        if (routePolyline) tripMap.removeLayer(routePolyline);
        try {
            const osrmUrl = `https://router.project-osrm.org/route/v1/driving/${startLatLng.lng},${startLatLng.lat};${endLatLng.lng},${endLatLng.lat}?overview=full&geometries=geojson`;
            const osrmData = await (await fetch(osrmUrl)).json();
            if (!osrmData.routes || osrmData.routes.length === 0) throw new Error('No route.');
            const routeCoords = osrmData.routes[0].geometry.coordinates.map(c => [c[1], c[0]]);
            const totalDistance = (osrmData.routes[0].distance / 1000).toFixed(1);
            routePolyline = L.polyline(routeCoords, { color: '#3b82f6', weight: 6, opacity: 0.8 }).addTo(tripMap);
            findBtn.textContent = 'Analyzing Fuel...';
            const apiRes = await fetch('api/plan_trip.php', { method: 'POST', headers: { 'Content-Type': 'application/json' }, body: JSON.stringify({ route: routeCoords }) });
            const apiData = await apiRes.json();
            if (!apiData.success) throw new Error('API error');
            
            const sd = apiData.smart_data;
            resultsDiv.innerHTML = `
                <div style="background:rgba(59,130,246,0.1); border:1px solid #3b82f6; padding:10px; border-radius:8px; margin-bottom:12px; font-size:12px; color:#fff; display:flex; justify-content:space-between;">
                    <div><i class="fa-solid fa-gas-pump" style="color:#3b82f6;"></i> <b>Fuel:</b> ${sd.current_fuel_pct}%</div>
                    <div><i class="fa-solid fa-road" style="color:#3b82f6;"></i> <b>Max Range:</b> ${sd.max_safe_range_km} km</div>
                </div>
            `;

            if (apiData.nearest) {
                const n = apiData.nearest;
                L.marker([n.lat, n.lng], { icon: L.divIcon({ html: `<div style="background:#3b82f6; width:26px; height:26px; border-radius:50%; border:2px solid #fff; display:flex; align-items:center; justify-content:center;"><i class="fas fa-star" style="font-size:12px; color:#fff;"></i></div>`, iconSize: [26, 26], iconAnchor: [13, 13] }), zIndexOffset: 1000 }).addTo(stationsLayer).bindPopup(`<b>⭐ NEAREST: ${n.name}</b><br>₱${parseFloat(n.cheapest_price).toFixed(2)}`);
                resultsDiv.innerHTML += `
                    <div id="nearestRecommendation" style="background:rgba(59,130,246,0.1); border:1px solid #3b82f6; border-radius:8px; padding:12px; margin-bottom:12px;">
                        <div style="font-size:11px; font-weight:700; color:#3b82f6; text-transform:uppercase; margin-bottom:4px;"><i class="fa-solid fa-star"></i> Nearest Station</div>
                        <div style="display:flex; justify-content:space-between; align-items:center; cursor:pointer;" onclick="window.tripMapInstance.flyTo([${n.lat}, ${n.lng}], 16)">
                            <div><strong style="font-size:14px; color:#fff;">${n.name}</strong><div style="font-size:11px; color:var(--text-muted);">${n.distance_from_start} km away</div></div>
                            <div style="text-align:right;"><strong style="color:#3b82f6; font-size:16px;">₱${parseFloat(n.cheapest_price).toFixed(2)}</strong></div>
                        </div>
                    </div>
                `;
            }

            if (apiData.best_value && (!apiData.nearest || apiData.best_value.id !== apiData.nearest.id)) {
                const bv = apiData.best_value;
                L.marker([bv.lat, bv.lng], { icon: L.divIcon({ html: `<div style="background:#eab308; width:26px; height:26px; border-radius:50%; border:2px solid #fff; display:flex; align-items:center; justify-content:center;"><i class="fas fa-crown" style="font-size:12px; color:#fff;"></i></div>`, iconSize: [26, 26], iconAnchor: [13, 13] }), zIndexOffset: 999 }).addTo(stationsLayer).bindPopup(`<b>👑 BEST VALUE: ${bv.name}</b><br>₱${parseFloat(bv.cheapest_price).toFixed(2)}`);
                resultsDiv.innerHTML += `
                    <div id="bestValueRecommendation" style="background:rgba(234,179,8,0.1); border:1px solid #eab308; border-radius:8px; padding:12px; margin-bottom:12px;">
                        <div style="font-size:11px; font-weight:700; color:#eab308; text-transform:uppercase; margin-bottom:4px;"><i class="fa-solid fa-crown"></i> Best Value Station</div>
                        <div style="display:flex; justify-content:space-between; align-items:center; cursor:pointer;" onclick="window.tripMapInstance.flyTo([${bv.lat}, ${bv.lng}], 16)">
                            <div><strong style="font-size:14px; color:#fff;">${bv.name}</strong><div style="font-size:11px; color:var(--text-muted);">${bv.distance_from_start} km away · ${bv.fuel_name}</div></div>
                            <div style="text-align:right;"><strong style="color:#eab308; font-size:16px;">₱${parseFloat(bv.cheapest_price).toFixed(2)}</strong></div>
                        </div>
                    </div>
                `;
            }

            resultsDiv.innerHTML += `<h4 style="font-size:14px; margin-bottom:12px; color:var(--text-muted);">Other Cheap Stations</h4><div id="planTripList" style="display:flex; flex-direction:column; gap:10px; max-height:200px; overflow-y:auto;"></div>`;
            
            const listDiv = document.getElementById('planTripList');
            if (apiData.stations.length === 0) {
                listDiv.innerHTML = `<p style="font-size:13px; color:var(--text-muted); text-align:center;">No other stations found on this route.</p>`;
            } else {
                apiData.stations.forEach(s => {
                    const isNearest = apiData.nearest && s.id === apiData.nearest.id;
                    const isBest = apiData.best_value && s.id === apiData.best_value.id;
                    if (!isNearest && !isBest) {
                        L.marker([s.lat, s.lng], { icon: L.divIcon({ html: `<div style="background:#22c55e; width:22px; height:22px; border-radius:50%; border:2px solid #fff; display:flex; align-items:center; justify-content:center;"><i class="fas fa-gas-pump" style="font-size:10px; color:#fff;"></i></div>`, iconSize: [22, 22], iconAnchor: [11, 11] }) }).addTo(stationsLayer).bindPopup(`<b>${s.name}</b><br>₱${parseFloat(s.cheapest_price).toFixed(2)}`);
                    }
                });
                listDiv.innerHTML = apiData.stations.map(s => `
                    <div style="background:var(--bg-input); border:1px solid var(--border-light); border-radius:8px; padding:12px; cursor:pointer;" onclick="window.tripMapInstance.flyTo([${s.lat}, ${s.lng}], 16)">
                        <div style="display:flex; justify-content:space-between; align-items:flex-start;">
                            <div><strong style="font-size:14px; color:#fff;">${s.name}</strong><div style="font-size:11px; color:var(--text-muted);">${s.distance_from_start} km away</div></div>
                            <div style="text-align:right;"><strong style="color:#22c55e; font-size:16px;">₱${parseFloat(s.cheapest_price).toFixed(2)}</strong><div style="font-size:10px; color:var(--text-muted);">${s.fuel_name}</div></div>
                        </div>
                    </div>
                `).join('');
            }
            instruction.innerHTML = `<i class="fa-solid fa-route"></i> Route Found (${totalDistance} km)`;
            resultsDiv.classList.remove('hidden'); findBtn.textContent = 'Route Found'; window.tripMapInstance = tripMap;
        } catch (err) {
            console.error(err); instruction.innerHTML = `<i class="fa-solid fa-triangle-exclamation" style="color:#ef4444;"></i> Failed to calculate.`; findBtn.textContent = 'Retry Route'; findBtn.disabled = false;
        }
    }

    resetBtn.addEventListener('click', function() {
        if (startMarker) tripMap.removeLayer(startMarker); if (endMarker) tripMap.removeLayer(endMarker);
        if (routePolyline) tripMap.removeLayer(routePolyline); if (userLocationMarker) tripMap.removeLayer(userLocationMarker);
        stationsLayer.clearLayers();
        startLatLng = null; endLatLng = null; startMarker = null; endMarker = null; routePolyline = null; userLocationMarker = null;
        startInput.value = ''; endInput.value = '';
        instruction.innerHTML = `<i class="fa-solid fa-location-dot"></i> Tap on the map to set your <b>Starting Point</b>`;
        resultsDiv.classList.add('hidden'); resultsDiv.innerHTML = '';
        findBtn.textContent = 'Find Best Fuel Stops'; findBtn.disabled = false;
        tripMap.setView([10.3157, 123.8854], 12);
    });
})();


// ============================================================
// iFuel-Mo V4
// USER PRICE TREND - MANUAL FORECAST
// ============================================================

(function () {

    'use strict';

    const forecastList = document.getElementById('fuelForecastList');

    const forecastHeadline =
        document.getElementById('forecastHeadline');

    const forecastSummary =
        document.getElementById('forecastSummary');

    const forecastUpdated =
        document.getElementById('forecastUpdated');

    if (!forecastList) return;

    let forecastLoaded = false;
    let forecastLoading = false;

    const fuelOrder = [
        'gasoline',
        'diesel',
        'kerosene'
    ];

    function formatDate(dateString) {

        if (!dateString) return 'Not set';

        const date = new Date(dateString + (
            /^\d{4}-\d{2}-\d{2}$/.test(dateString)
                ? 'T00:00:00'
                : ''
        ));

        if (isNaN(date.getTime())) return 'Not set';

        return date.toLocaleDateString('en-US', {
            month: 'short',
            day: 'numeric',
            year: 'numeric'
        });
    }

    function createForecastCard(fuel) {

        const card = document.createElement('div');

        card.className = 'fuel-forecast-card';

        const icon = document.createElement('div');

        icon.className = 'forecast-fuel-icon';

        icon.innerHTML =
            '<i class="fa-solid fa-gas-pump"></i>';

        const details = document.createElement('div');

        details.className = 'forecast-fuel-details';

        const name = document.createElement('h3');

        name.textContent = fuel.fuel_name;

        const description = document.createElement('p');

        const price = document.createElement('div');

        price.className = 'forecast-price';

        const amount = document.createElement('strong');

        const unit = document.createElement('span');

        const arrow = document.createElement('div');

        arrow.className = 'forecast-down-icon';

        const active = Number(fuel.is_active) === 1;

        const trend = fuel.trend;

        const value = Number(fuel.amount);

        if (!active) {

            description.textContent = 'Forecast unavailable';

            amount.textContent = '—';

            unit.textContent = 'per liter';

            arrow.innerHTML =
                '<i class="fa-solid fa-minus"></i>';

            arrow.classList.add('forecast-neutral');

        } else if (trend === 'DECREASE') {

            description.textContent = 'Expected rollback';

            amount.textContent =
                '₱' + value.toFixed(2);

            unit.textContent = 'per liter';

            arrow.innerHTML =
                '<i class="fa-solid fa-arrow-down"></i>';

        } else if (trend === 'INCREASE') {

            description.textContent = 'Expected increase';

            amount.textContent =
                '₱' + value.toFixed(2);

            unit.textContent = 'per liter';

            arrow.innerHTML =
                '<i class="fa-solid fa-arrow-up"></i>';

            arrow.classList.add('forecast-up');

        } else {

            description.textContent = 'Prices expected to remain stable';

            amount.textContent = '₱0.00';

            unit.textContent = 'no expected change';

            arrow.innerHTML =
                '<i class="fa-solid fa-minus"></i>';

            arrow.classList.add('forecast-neutral');
        }

        details.appendChild(name);
        details.appendChild(description);

        price.appendChild(amount);
        price.appendChild(unit);

        card.appendChild(icon);
        card.appendChild(details);
        card.appendChild(price);
        card.appendChild(arrow);

        return card;
    }

    function updateOutlook(fuels) {

        const active = fuels.filter(
            fuel => Number(fuel.is_active) === 1
        );

        const decreases = active.filter(
            fuel => fuel.trend === 'DECREASE'
        );

        const increases = active.filter(
            fuel => fuel.trend === 'INCREASE'
        );

        if (active.length === 0) {

            forecastHeadline.textContent =
                'Forecast Unavailable';

            forecastSummary.textContent =
                'No active fuel forecasts are currently available.';

        } else if (decreases.length && increases.length) {

            forecastHeadline.textContent =
                'Mixed Price Outlook';

            forecastSummary.textContent =
                decreases.length + ' fuel type(s) expected to decrease and ' +
                increases.length + ' expected to increase.';

        } else if (decreases.length) {

            forecastHeadline.textContent =
                'Prices Trending Down';

            forecastSummary.textContent =
                decreases.length + ' fuel type(s) expected to roll back.';

        } else if (increases.length) {

            forecastHeadline.textContent =
                'Prices Trending Up';

            forecastSummary.textContent =
                increases.length + ' fuel type(s) expected to increase.';

        } else {

            forecastHeadline.textContent =
                'Prices Looking Stable';

            forecastSummary.textContent =
                'No fuel price changes are currently expected.';
        }
    }

    async function loadForecast(forceRefresh = false) {

        if (forecastLoading) return;

        if (forecastLoaded && !forceRefresh) return;

        forecastLoading = true;

        forecastList.innerHTML = `
            <div class="forecast-loading">
                <i class="fa-solid fa-spinner fa-spin"></i>
                <span>Loading fuel forecasts...</span>
            </div>
        `;

        try {

            const response = await fetch(
                'api/user_price_forecast.php',
                {
                    method: 'GET',
                    credentials: 'same-origin',
                    cache: 'no-store',
                    headers: {
                        'Accept': 'application/json'
                    }
                }
            );

            const data = await response.json();

            if (!response.ok || !data.success) {
                throw new Error(
                    data.message || 'Unable to load forecasts.'
                );
            }

            const fuels = Array.isArray(data.forecasts)
                ? data.forecasts
                : [];

            const ordered = fuelOrder.map(key =>
                fuels.find(fuel => fuel.fuel_group === key)
            );

            const validFuels = ordered.filter(Boolean);

            updateOutlook(validFuels);

            forecastList.innerHTML = '';

            validFuels.forEach(function (fuel) {

                forecastList.appendChild(
                    createForecastCard(fuel)
                );

            });

            const latestUpdate = validFuels
                .map(f => f.updated_at)
                .filter(Boolean)
                .sort()
                .pop();

            forecastUpdated.innerHTML =
                '<i class="fa-regular fa-clock"></i> Updated ' +
                formatDate(latestUpdate);

            const effectiveDates = validFuels
                .filter(f => Number(f.is_active) === 1)
                .map(f => f.effective_date)
                .filter(Boolean);

            const effectiveElement =
                document.getElementById('forecastEffective');

            if (effectiveElement) {

                if (effectiveDates.length) {

                    const uniqueDates = [...new Set(effectiveDates)];

                    effectiveElement.textContent =
                        'Effective ' +
                        uniqueDates.map(formatDate).join(' / ');

                } else {

                    effectiveElement.textContent =
                        'Effective date not set';
                }
            }

            forecastLoaded = true;

        } catch (error) {

            console.error('Price Forecast:', error);

            forecastHeadline.textContent =
                'Forecast Unavailable';

            forecastSummary.textContent =
                'Unable to retrieve fuel forecast information.';

            forecastList.innerHTML = `
                <div class="forecast-empty">
                    <i class="fa-solid fa-triangle-exclamation"></i>
                    <p>Unable to load fuel forecasts.</p>
                    <button type="button" id="retryForecastBtn">
                        Try Again
                    </button>
                </div>
            `;

            document.getElementById('retryForecastBtn')
                ?.addEventListener('click', function () {
                    loadForecast(true);
                });

        } finally {

            forecastLoading = false;
        }
    }

    document.querySelectorAll(
        '.menu-item[data-target="priceTrendsPage"]'
    ).forEach(function (button) {

        button.addEventListener('click', function () {
            loadForecast();
        });

    });

    if (
        document.getElementById('priceTrendsPage')
            ?.classList.contains('active')
    ) {
        loadForecast();
    }

    // Allow refresh after returning to the page.
    window.refreshUserPriceForecast = function () {
        return loadForecast(true);
    };

})();

</script>
</body>
</html>