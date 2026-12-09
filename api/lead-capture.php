<?php
/**
 * NUTRONYX — Welcome Popup Lead Capture Handler
 * Captures mobile numbers for welcome offer & discounts
 */

declare(strict_types=1);

require_once __DIR__ . '/../src/bootstrap.php';

if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

header('Content-Type: application/json; charset=UTF-8');
header('X-Content-Type-Options: nosniff');

function sendJson(bool $success, string $message, array $data = [], int $status = 200): void {
    http_response_code($status);
    echo json_encode([
        'success'   => $success,
        'message'   => $message,
        'data'      => $data,
        'timestamp' => time()
    ], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    exit;
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    sendJson(false, 'Method Not Allowed', [], 405);
}

// Parse input
$raw = file_get_contents('php://input');
$input = [];
if (!empty($raw)) {
    $decoded = json_decode($raw, true);
    if (json_last_error() === JSON_ERROR_NONE && is_array($decoded)) {
        $input = $decoded;
    }
}
if (empty($input) && !empty($_POST)) {
    $input = $_POST;
}

$mobile = trim((string)($input['mobile'] ?? $input['phone'] ?? ''));
$mobile = preg_replace('/\D/', '', $mobile);

// Extract last 10 digits if country code was entered
if (strlen($mobile) > 10) {
    $mobile = substr($mobile, -10);
}

if (strlen($mobile) !== 10 || !preg_match('/^[6-9]\d{9}$/', $mobile)) {
    sendJson(false, 'Please enter a valid 10-digit mobile number.', ['mobile' => 'Invalid mobile number'], 422);
}

// Persist into SQLite using shared Database connection
$websiteId = \Nutronyx\Context::getWebsiteId() ?: 'web_nutronyx_d2c';
try {
    \Nutronyx\Services\InquiryService::ensureTables();
    $pdo = \Nutronyx\Database::getConnection();

    // 1. Ensure NUTRONYX10 coupon exists and is active in promotions table (Coupons page)
    try {
        \Nutronyx\Services\PromotionService::ensureTables();
        $chkPromo = $pdo->prepare("SELECT id FROM promotions WHERE website_id = :wid AND UPPER(code) = 'NUTRONYX10' LIMIT 1");
        $chkPromo->execute([':wid' => $websiteId]);
        $existingPromoId = $chkPromo->fetchColumn();
        if (!$existingPromoId) {
            $promoId = 'promo_nutronyx10_' . bin2hex(random_bytes(4));
            $insPromo = $pdo->prepare("
                INSERT INTO promotions (
                    id, website_id, code, discount_type, discount_value, minimum_order_amount,
                    usage_limit, usage_count, per_customer_limit, is_active, show_in_cart,
                    name, campaign_name, description, status, created_at
                ) VALUES (
                    :id, :wid, 'NUTRONYX10', 'PERCENTAGE', 10, 0,
                    10000, 0, 1, 1, 1,
                    'Welcome First Order 10% Off', 'Welcome Offers', '10% off your first order', 'ACTIVE', CURRENT_TIMESTAMP
                )
            ");
            $insPromo->execute([':id' => $promoId, ':wid' => $websiteId]);
        } else {
            $updPromo = $pdo->prepare("UPDATE promotions SET is_active = 1, status = 'ACTIVE' WHERE id = :id");
            $updPromo->execute([':id' => $existingPromoId]);
        }
    } catch (Throwable $pe) {
        error_log('Promo check error: ' . $pe->getMessage());
    }

    // 2. Persist into customer_inquiries table
    $stmt = $pdo->prepare("
        INSERT INTO customer_inquiries (
            id, website_id, type, name, email, phone, category, message, status, ip_address, created_at, updated_at
        ) VALUES (
            :id, :website_id, :type, :name, :email, :phone, :category, :message, :status, :ip, CURRENT_TIMESTAMP, CURRENT_TIMESTAMP
        )
    ");

    $stmt->execute([
        ':id'         => 'inq_' . bin2hex(random_bytes(8)),
        ':website_id' => $websiteId,
        ':type'       => 'WELCOME_OFFER',
        ':name'       => 'Welcome Lead (+91 ' . $mobile . ')',
        ':email'      => 'lead_' . $mobile . '@nutronyx.in',
        ':phone'      => '+91 ' . $mobile,
        ':category'   => 'Welcome Offer (NUTRONYX10)',
        ':message'    => 'Subscriber claimed 10% welcome discount coupon NUTRONYX10 on storefront popup. Mobile: +91 ' . $mobile,
        ':status'     => 'NEW',
        ':ip'         => $_SERVER['REMOTE_ADDR'] ?? '127.0.0.1'
    ]);
} catch (Throwable $e) {
    error_log('Lead capture DB error: ' . $e->getMessage());
}

// 3. Always dispatch real-time lead alert to support@nutronyx.in
try {
    \Nutronyx\Services\EmailNotificationService::notifyLeadCapture(
        $mobile,
        'Welcome Offer (NUTRONYX10)',
        $_SERVER['REMOTE_ADDR'] ?? null
    );
} catch (Throwable $emErr) {
    error_log('Lead capture email notification error: ' . $emErr->getMessage());
}

sendJson(true, '10% discount unlocked successfully!', [
    'coupon'        => 'NUTRONYX10',
    'discount'      => '10%',
    'display_phone' => '+91 ' . $mobile
]);
