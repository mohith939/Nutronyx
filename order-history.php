<?php
declare(strict_types=1);

require_once __DIR__ . '/src/bootstrap.php';

use Nutronyx\Context;
use Nutronyx\Database;
use Nutronyx\Services\CartService;
use Nutronyx\Services\EmailNotificationService;

if (session_status() === PHP_SESSION_NONE && !headers_sent()) {
    session_start();
}

$currentPage = 'order-history';
$notice = '';
$error = '';

if (isset($_GET['logout'])) {
    unset($_SESSION['nutronyx_customer_verified_email'], $_SESSION['nutronyx_customer_otp']);
    header('Location: order-history');
    exit;
}

$verifiedEmail = trim((string)($_SESSION['nutronyx_customer_verified_email'] ?? ''));
$pendingOtpSession = $_SESSION['nutronyx_customer_otp'] ?? null;

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $action = trim((string)($_POST['action'] ?? ''));

    if ($action === 'request_otp') {
        $email = strtolower(trim((string)($_POST['email'] ?? '')));
        if ($email === '' || !filter_var($email, FILTER_VALIDATE_EMAIL)) {
            $error = 'Please enter a valid email address.';
        } else {
            $lastSent = (int)($pendingOtpSession['sent_at'] ?? 0);
            if ($pendingOtpSession && ($pendingOtpSession['email'] ?? '') === $email && (time() - $lastSent) < 25) {
                $wait = 25 - (time() - $lastSent);
                $error = "Please wait {$wait} seconds before requesting another OTP.";
            } else {
                $otp = (string)random_int(100000, 999999);
                $_SESSION['nutronyx_customer_otp'] = [
                    'email' => $email,
                    'hash' => password_hash($otp, PASSWORD_DEFAULT),
                    'expires_at' => time() + 600,
                    'sent_at' => time(),
                    'attempts' => 0,
                ];
                $pendingOtpSession = $_SESSION['nutronyx_customer_otp'];

                $safeEmail = htmlspecialchars($email, ENT_QUOTES, 'UTF-8');
                $subject = "Your Nutronyx Verification Code: {$otp}";
                $htmlBody = <<<HTML
<!DOCTYPE html>
<html lang="en">
<body style="margin:0;padding:24px 12px;background:#F6F4EE;font-family:-apple-system,BlinkMacSystemFont,'Segoe UI',Roboto,Arial,sans-serif;color:#1F2937;">
<table width="100%" cellpadding="0" cellspacing="0" border="0" style="max-width:520px;margin:0 auto;background:#FFFFFF;border-radius:16px;border:1px solid #E6E1D6;overflow:hidden;">
    <tr>
        <td style="background:#143D24;padding:24px 28px;border-top:4px solid #C5A059;text-align:center;">
            <div style="font-size:11px;font-weight:700;letter-spacing:0.18em;color:#C5A059;text-transform:uppercase;">NUTRONYX ACCOUNT ACCESS</div>
            <div style="font-family:Georgia,serif;font-size:24px;font-weight:700;color:#FFFFFF;margin-top:4px;">Verification Code</div>
        </td>
    </tr>
    <tr>
        <td style="padding:28px;text-align:center;">
            <p style="margin:0 0 16px;font-size:14px;color:#4B5563;line-height:1.6;">
                Use the one-time verification code below to view your Nutronyx order history for <strong>{$safeEmail}</strong>.
            </p>
            <div style="display:inline-block;padding:14px 32px;background:#F0FDF4;border:1.5px solid #BBF7D0;border-radius:12px;font-family:monospace;font-size:30px;font-weight:800;letter-spacing:0.25em;color:#143D24;margin:8px 0 16px;">
                {$otp}
            </div>
            <p style="margin:0;font-size:12.5px;color:#6B7280;">
                This code expires in 10 minutes. If you didn't request this, you can safely ignore this email.
            </p>
        </td>
    </tr>
</table>
</body>
</html>
HTML;
                $plainBody = "Your Nutronyx verification code is: {$otp}\n\nThis code expires in 10 minutes.";

                $sent = EmailNotificationService::sendEmail($subject, $htmlBody, $plainBody, EmailNotificationService::FROM_EMAIL, $email);
                if ($sent) {
                    $notice = "We sent a 6-digit verification code to {$email}. Please check your inbox (and spam folder).";
                } else {
                    $error = 'Unable to send verification code right now. Please try again shortly.';
                }
            }
        }
    } elseif ($action === 'verify_otp') {
        $enteredOtp = preg_replace('/\D/', '', (string)($_POST['otp'] ?? ''));
        if (!$pendingOtpSession || empty($pendingOtpSession['email'])) {
            $error = 'Your OTP session has expired. Please enter your email again.';
        } elseif (time() > (int)$pendingOtpSession['expires_at']) {
            unset($_SESSION['nutronyx_customer_otp']);
            $pendingOtpSession = null;
            $error = 'Your verification code has expired. Please request a new one.';
        } elseif ((int)($pendingOtpSession['attempts'] ?? 0) >= 5) {
            unset($_SESSION['nutronyx_customer_otp']);
            $pendingOtpSession = null;
            $error = 'Too many incorrect attempts. Please request a new verification code.';
        } elseif (strlen($enteredOtp) !== 6 || !password_verify($enteredOtp, (string)$pendingOtpSession['hash'])) {
            $_SESSION['nutronyx_customer_otp']['attempts'] = (int)($pendingOtpSession['attempts'] ?? 0) + 1;
            $pendingOtpSession = $_SESSION['nutronyx_customer_otp'];
            $error = 'Invalid verification code. Please check the 6-digit OTP sent to your email.';
        } else {
            $verifiedEmail = (string)$pendingOtpSession['email'];
            $_SESSION['nutronyx_customer_verified_email'] = $verifiedEmail;
            unset($_SESSION['nutronyx_customer_otp']);
            $pendingOtpSession = null;
            header('Location: order-history');
            exit;
        }
    } elseif ($action === 'change_email') {
        unset($_SESSION['nutronyx_customer_otp']);
        $pendingOtpSession = null;
    } elseif ($action === 'reorder' && $verifiedEmail !== '') {
        $orderId = trim((string)($_POST['order_id'] ?? ''));
        if ($orderId !== '') {
            $db = Database::getConnection();
            $wid = Context::getWebsiteId();
            $ordStmt = $db->prepare("
                SELECT o.id FROM orders o
                LEFT JOIN customers c ON o.customer_id = c.id
                WHERE o.id = :oid AND o.website_id = :wid
                  AND LOWER(COALESCE(NULLIF(o.customer_email, ''), c.email, '')) = LOWER(:email)
                LIMIT 1
            ");
            $ordStmt->execute([':oid' => $orderId, ':wid' => $wid, ':email' => $verifiedEmail]);
            if ($ordStmt->fetchColumn()) {
                $itemStmt = $db->prepare("SELECT variant_id, quantity FROM order_items WHERE order_id = :oid");
                $itemStmt->execute([':oid' => $orderId]);
                $added = 0;
                foreach ($itemStmt->fetchAll(PDO::FETCH_ASSOC) as $it) {
                    if (!empty($it['variant_id'])) {
                        try {
                            CartService::addItem((string)$it['variant_id'], max(1, (int)$it['quantity']));
                            $added++;
                        } catch (\Throwable $e) {}
                    }
                }
                if ($added > 0) {
                    header('Location: cart');
                    exit;
                }
                $error = 'These product variants are currently unavailable to reorder.';
            }
        }
    }
}

$customerOrders = [];
$totalSpentPaise = 0;
$activeOrderCount = 0;

if ($verifiedEmail !== '') {
    $db = Database::getConnection();
    $wid = Context::getWebsiteId();
    $stmt = $db->prepare("
        SELECT o.*,
               COALESCE(NULLIF(o.customer_email, ''), c.email) AS resolved_email,
               (SELECT s.tracking_number FROM shipments s WHERE s.order_id = o.id ORDER BY s.shipped_at DESC LIMIT 1) AS tracking_number,
               (SELECT s.carrier FROM shipments s WHERE s.order_id = o.id ORDER BY s.shipped_at DESC LIMIT 1) AS carrier,
               (SELECT s.status FROM shipments s WHERE s.order_id = o.id ORDER BY s.shipped_at DESC LIMIT 1) AS shipment_status
        FROM orders o
        LEFT JOIN customers c ON o.customer_id = c.id
        WHERE o.website_id = :wid
          AND LOWER(COALESCE(NULLIF(o.customer_email, ''), c.email, '')) = LOWER(:email)
        ORDER BY o.created_at DESC
    ");
    $stmt->execute([':wid' => $wid, ':email' => $verifiedEmail]);
    $customerOrders = $stmt->fetchAll(PDO::FETCH_ASSOC);

    $itemStmt = $db->prepare("SELECT * FROM order_items WHERE order_id = :oid");
    foreach ($customerOrders as &$ord) {
        $itemStmt->execute([':oid' => $ord['id']]);
        $ord['items'] = $itemStmt->fetchAll(PDO::FETCH_ASSOC);

        $stUpper = strtoupper((string)($ord['order_status'] ?? ''));
        if ($stUpper !== 'CANCELLED') {
            $totalSpentPaise += (int)($ord['grand_total_amount'] ?? 0);
        }
        if (!in_array($stUpper, ['DELIVERED', 'CANCELLED', 'RETURNED'], true)) {
            $activeOrderCount++;
        }
    }
    unset($ord);
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Order History &mdash; NUTRONYX</title>
    <meta name="description" content="View your NUTRONYX order history, track deliveries, and reorder your daily wellness essentials.">

    <link rel="icon" type="image/x-icon" href="/favicon.ico">
    <link rel="icon" type="image/png" sizes="32x32" href="/favicon-32x32.png">
    <link rel="apple-touch-icon" sizes="180x180" href="/apple-touch-icon.png">
    <meta name="theme-color" content="#174529">

    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <link href="https://fonts.googleapis.com/css2?family=Playfair+Display:ital,wght@0,500;0,600;0,700;1,500&family=Plus+Jakarta+Sans:wght@400;500;600;700;800&display=swap" rel="stylesheet">
    <link rel="stylesheet" href="assets/css/style.css?v=<?= filemtime(__DIR__ . '/assets/css/style.css') ?>">

    <style>
        .oh-main {
            min-height: calc(100vh - 200px);
            background: #FAF8F4;
            padding: 120px 20px 72px;
        }
        .oh-container {
            max-width: 920px;
            margin: 0 auto;
        }
        .oh-auth-card {
            max-width: 460px;
            margin: 24px auto 0;
            background: #FFFFFF;
            border: 1px solid #E6E1D6;
            border-radius: 20px;
            padding: 36px 32px;
            box-shadow: 0 14px 36px rgba(20, 61, 36, 0.07);
            text-align: center;
        }
        .oh-icon-circle {
            width: 56px;
            height: 56px;
            border-radius: 50%;
            background: #EAF4EE;
            color: #143D24;
            display: inline-flex;
            align-items: center;
            justify-content: center;
            margin-bottom: 16px;
        }
        .oh-title {
            font-family: 'Playfair Display', Georgia, serif;
            font-size: clamp(26px, 3vw, 34px);
            font-weight: 700;
            color: #14221A;
            margin: 0 0 8px;
        }
        .oh-sub {
            font-size: 14px;
            color: #6B7280;
            line-height: 1.55;
            margin: 0 0 24px;
        }
        .oh-input {
            width: 100%;
            padding: 13px 16px;
            border: 1.5px solid #D5DDD8;
            border-radius: 10px;
            font-size: 15px;
            font-family: inherit;
            color: #111827;
            box-sizing: border-box;
            outline: none;
            transition: border-color 0.2s ease, box-shadow 0.2s ease;
        }
        .oh-input:focus {
            border-color: #143D24;
            box-shadow: 0 0 0 3px rgba(20, 61, 36, 0.1);
        }
        .oh-otp-input {
            text-align: center;
            font-size: 24px;
            font-weight: 700;
            letter-spacing: 0.35em;
            font-family: monospace;
        }
        .oh-btn-primary {
            width: 100%;
            margin-top: 14px;
            padding: 13px 22px;
            background: #143D24;
            color: #FFFFFF;
            border: none;
            border-radius: 9999px;
            font-size: 14px;
            font-weight: 700;
            cursor: pointer;
            transition: background 0.2s ease, transform 0.15s ease;
        }
        .oh-btn-primary:hover { background: #0E2C1A; transform: translateY(-1px); }
        .oh-btn-secondary {
            display: inline-flex;
            align-items: center;
            gap: 6px;
            padding: 9px 16px;
            background: #FFFFFF;
            color: #143D24;
            border: 1px solid #D1D5DB;
            border-radius: 9999px;
            font-size: 13px;
            font-weight: 600;
            text-decoration: none;
            cursor: pointer;
        }
        .oh-btn-secondary:hover { background: #F3F4F6; }
        .oh-alert {
            padding: 12px 16px;
            border-radius: 10px;
            font-size: 13.5px;
            font-weight: 600;
            margin-bottom: 18px;
            text-align: left;
        }
        .oh-alert-error { background: #FEF2F2; border: 1px solid #FECACA; color: #991B1B; }
        .oh-alert-notice { background: #F0FDF4; border: 1px solid #BBF7D0; color: #166534; }

        .oh-header-bar {
            display: flex;
            align-items: center;
            justify-content: space-between;
            flex-wrap: wrap;
            gap: 16px;
            margin-bottom: 24px;
        }
        .oh-stats-grid {
            display: grid;
            grid-template-columns: repeat(auto-fit, minmax(190px, 1fr));
            gap: 14px;
            margin-bottom: 24px;
        }
        .oh-stat-card {
            background: #FFFFFF;
            border: 1px solid #E6E1D6;
            border-radius: 14px;
            padding: 18px 20px;
        }
        .oh-stat-label {
            font-size: 11px;
            font-weight: 700;
            text-transform: uppercase;
            letter-spacing: 0.06em;
            color: #6B7280;
        }
        .oh-stat-val {
            font-size: 24px;
            font-weight: 800;
            color: #14221A;
            margin-top: 4px;
        }
        .oh-order-card {
            background: #FFFFFF;
            border: 1px solid #E6E1D6;
            border-radius: 16px;
            margin-bottom: 18px;
            overflow: hidden;
            box-shadow: 0 2px 10px rgba(0, 0, 0, 0.03);
        }
        .oh-order-head {
            background: #FAF9F6;
            border-bottom: 1px solid #EDE8DF;
            padding: 16px 22px;
            display: flex;
            align-items: center;
            justify-content: space-between;
            flex-wrap: wrap;
            gap: 12px;
        }
        .oh-order-body {
            padding: 18px 22px;
        }
        .oh-status-pill {
            display: inline-flex;
            align-items: center;
            gap: 6px;
            padding: 4px 12px;
            border-radius: 9999px;
            font-size: 12px;
            font-weight: 700;
        }
        .oh-order-foot {
            border-top: 1px solid #F3F4F6;
            padding: 14px 22px;
            display: flex;
            align-items: center;
            justify-content: space-between;
            flex-wrap: wrap;
            gap: 12px;
            background: #FFFFFF;
        }
    </style>
</head>
<body class="nutronyx-body">
    <?php include __DIR__ . '/includes/header.php'; ?>

    <main class="oh-main">
        <div class="oh-container">
            <?php if ($verifiedEmail === ''): ?>
                <div class="oh-auth-card">
                    <div class="oh-icon-circle" aria-hidden="true">
                        <svg width="26" height="26" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                            <path d="M20 21v-2a4 4 0 0 0-4-4H8a4 4 0 0 0-4 4v2"></path>
                            <circle cx="12" cy="7" r="4"></circle>
                        </svg>
                    </div>
                    <h1 class="oh-title" style="font-size: 28px;">My Order History</h1>

                    <?php if ($error !== ''): ?>
                        <div class="oh-alert oh-alert-error"><?= htmlspecialchars($error) ?></div>
                    <?php endif; ?>
                    <?php if ($notice !== ''): ?>
                        <div class="oh-alert oh-alert-notice"><?= htmlspecialchars($notice) ?></div>
                    <?php endif; ?>

                    <?php if (!$pendingOtpSession || empty($pendingOtpSession['email'])): ?>
                        <p class="oh-sub">Enter the email address used during checkout to receive a one-time verification code (OTP).</p>
                        <form method="POST" action="order-history">
                            <input type="hidden" name="action" value="request_otp">
                            <input type="email" name="email" class="oh-input" required placeholder="Enter your email address" autocomplete="email" autofocus>
                            <button type="submit" class="oh-btn-primary">Send Verification OTP &rarr;</button>
                        </form>
                    <?php else: ?>
                        <p class="oh-sub">
                            Enter the 6-digit code sent to <strong><?= htmlspecialchars((string)$pendingOtpSession['email']) ?></strong>.
                        </p>
                        <form method="POST" action="order-history">
                            <input type="hidden" name="action" value="verify_otp">
                            <input type="text" name="otp" class="oh-input oh-otp-input" maxlength="6" inputmode="numeric" pattern="[0-9]{6}" required placeholder="000000" autofocus>
                            <button type="submit" class="oh-btn-primary">Verify &amp; View Orders &rarr;</button>
                        </form>

                        <div style="display: flex; align-items: center; justify-content: center; gap: 10px; margin-top: 16px; flex-wrap: wrap;">
                            <form method="POST" action="order-history" style="margin: 0;">
                                <input type="hidden" name="action" value="request_otp">
                                <input type="hidden" name="email" value="<?= htmlspecialchars((string)$pendingOtpSession['email']) ?>">
                                <button type="submit" class="oh-btn-secondary">Resend OTP</button>
                            </form>
                            <form method="POST" action="order-history" style="margin: 0;">
                                <input type="hidden" name="action" value="change_email">
                                <button type="submit" class="oh-btn-secondary">Use Another Email</button>
                            </form>
                        </div>
                    <?php endif; ?>
                </div>
            <?php else: ?>
                <div class="oh-header-bar">
                    <div>
                        <h1 class="oh-title">Your Order History</h1>
                        <p class="oh-sub" style="margin: 0;">
                            Signed in as <strong><?= htmlspecialchars($verifiedEmail) ?></strong>
                        </p>
                    </div>
                    <div style="display: flex; align-items: center; gap: 10px; flex-wrap: wrap;">
                        <a href="shop" class="oh-btn-secondary">Shop Products</a>
                        <a href="order-history?logout=1" class="oh-btn-secondary" style="color: #DC2626; border-color: #FECACA;">Sign Out</a>
                    </div>
                </div>

                <?php if ($error !== ''): ?>
                    <div class="oh-alert oh-alert-error"><?= htmlspecialchars($error) ?></div>
                <?php endif; ?>

                <div class="oh-stats-grid">
                    <div class="oh-stat-card">
                        <div class="oh-stat-label">Total Orders</div>
                        <div class="oh-stat-val"><?= number_format(count($customerOrders)) ?></div>
                    </div>
                    <div class="oh-stat-card">
                        <div class="oh-stat-label">Total Spent</div>
                        <div class="oh-stat-val">₹<?= number_format($totalSpentPaise / 100, 0) ?></div>
                    </div>
                    <div class="oh-stat-card">
                        <div class="oh-stat-label">Active Orders</div>
                        <div class="oh-stat-val"><?= number_format($activeOrderCount) ?></div>
                    </div>
                </div>

                <?php if (empty($customerOrders)): ?>
                    <div style="background: #FFFFFF; border: 1px solid #E6E1D6; border-radius: 16px; padding: 48px 24px; text-align: center;">
                        <h3 style="margin: 0 0 8px; color: #14221A;">No orders found yet</h3>
                        <p style="margin: 0 0 20px; font-size: 14px; color: #6B7280;">
                            We couldn't find any orders placed with <strong><?= htmlspecialchars($verifiedEmail) ?></strong>.
                        </p>
                        <a href="shop" class="oh-btn-primary" style="display: inline-block; width: auto; padding: 12px 28px; text-decoration: none;">Explore Our Products &rarr;</a>
                    </div>
                <?php else: ?>
                    <?php foreach ($customerOrders as $ord):
                        $st = strtoupper((string)($ord['order_status'] ?? 'PENDING'));
                        $paySt = strtoupper((string)($ord['payment_status'] ?? 'PENDING'));
                        $payMethod = strtoupper((string)($ord['payment_method'] ?? 'ONLINE'));
                        $stStyle = 'background: #FEF3C7; color: #92400E;';
                        if ($st === 'DELIVERED') $stStyle = 'background: #DCFCE7; color: #166534;';
                        elseif ($st === 'SHIPPED') $stStyle = 'background: #DBEAFE; color: #1D4ED8;';
                        elseif ($st === 'PROCESSING') $stStyle = 'background: #E0F2FE; color: #0369A1;';
                        elseif ($st === 'CANCELLED') $stStyle = 'background: #FEE2E2; color: #991B1B;';

                        try {
                            $dtIst = (new DateTimeImmutable((string)$ord['created_at'], new DateTimeZone('UTC')))->setTimezone(new DateTimeZone('Asia/Kolkata'));
                            $dateLabel = $dtIst->format('d M Y, h:i A') . ' IST';
                        } catch (\Throwable $e) {
                            $dateLabel = (string)$ord['created_at'];
                        }
                        $trackUrl = 'track-order?order_number=' . urlencode((string)$ord['order_number']) . '&mobile=' . urlencode((string)($ord['shipping_phone'] ?? ''));
                    ?>
                        <div class="oh-order-card">
                            <div class="oh-order-head">
                                <div>
                                    <div style="font-size: 16px; font-weight: 800; color: #14221A;">Order #<?= htmlspecialchars((string)$ord['order_number']) ?></div>
                                    <div style="font-size: 12.5px; color: #6B7280; margin-top: 2px;"><?= htmlspecialchars($dateLabel) ?></div>
                                </div>
                                <div style="display: flex; align-items: center; gap: 10px; flex-wrap: wrap;">
                                    <span class="oh-status-pill" style="<?= $stStyle ?>"><?= htmlspecialchars(ucfirst(strtolower($st))) ?></span>
                                    <span style="font-size: 17px; font-weight: 800; color: #143D24;">₹<?= number_format(((int)($ord['grand_total_amount'] ?? 0)) / 100, 2) ?></span>
                                </div>
                            </div>

                            <div class="oh-order-body">
                                <div style="display: flex; flex-direction: column; gap: 8px; margin-bottom: 14px;">
                                    <?php foreach (($ord['items'] ?? []) as $it): ?>
                                        <div style="display: flex; justify-content: space-between; align-items: center; font-size: 14px; color: #1F2937; padding: 8px 12px; background: #FAF9F6; border-radius: 8px;">
                                            <span><strong><?= htmlspecialchars((string)$it['title']) ?></strong> &times; <?= (int)$it['quantity'] ?></span>
                                            <span style="font-weight: 700;">₹<?= number_format(((int)($it['unit_price_amount'] ?? 0) * (int)$it['quantity']) / 100, 2) ?></span>
                                        </div>
                                    <?php endforeach; ?>
                                </div>

                                <div style="display: grid; grid-template-columns: repeat(auto-fit, minmax(220px, 1fr)); gap: 12px; font-size: 13px; color: #4B5563;">
                                    <div>
                                        <strong style="color: #111827;">Payment:</strong>
                                        <?= htmlspecialchars($payMethod === 'CASHFREE' ? 'Online Payment' : $payMethod) ?>
                                        (<?= htmlspecialchars($paySt) ?>)
                                    </div>
                                    <div>
                                        <strong style="color: #111827;">Delivery To:</strong>
                                        <?= htmlspecialchars(trim((string)($ord['shipping_city'] ?? '') . ', ' . (string)($ord['shipping_state'] ?? '') . ' - ' . (string)($ord['shipping_postal_code'] ?? ''), ' ,-')) ?>
                                    </div>
                                    <?php if (!empty($ord['tracking_number'])): ?>
                                        <div>
                                            <strong style="color: #111827;">Tracking:</strong>
                                            <code><?= htmlspecialchars((string)$ord['tracking_number']) ?></code>
                                        </div>
                                    <?php endif; ?>
                                </div>
                            </div>

                            <div class="oh-order-foot">
                                <a href="<?= htmlspecialchars($trackUrl) ?>" class="oh-btn-secondary">Track Order &rarr;</a>
                                <?php if (!empty($ord['items'])): ?>
                                    <form method="POST" action="order-history" style="margin: 0;">
                                        <input type="hidden" name="action" value="reorder">
                                        <input type="hidden" name="order_id" value="<?= htmlspecialchars((string)$ord['id']) ?>">
                                        <button type="submit" class="oh-btn-primary" style="margin-top: 0; width: auto; padding: 9px 20px; font-size: 13px;">Order Again &rarr;</button>
                                    </form>
                                <?php endif; ?>
                            </div>
                        </div>
                    <?php endforeach; ?>
                <?php endif; ?>
            <?php endif; ?>
        </div>
    </main>

    <?php include __DIR__ . '/includes/footer.php'; ?>
</body>
</html>
