<?php
declare(strict_types=1);

namespace Nutronyx\Services;

use Nutronyx\Context;

/**
 * EmailNotificationService
 * 
 * Centralized notification service that dispatches real-time, beautifully branded
 * HTML and plaintext email alerts to support@nutronyx.in whenever customers interact
 * with the Nutronyx storefront (orders, payments, reviews, inquiries, partner proposals, leads).
 */
class EmailNotificationService
{
    /**
     * Primary operational inbox for all Nutronyx alerts
     */
    public const NOTIFICATION_EMAIL = 'support@nutronyx.in';

    /**
     * System sender email address
     */
    public const FROM_EMAIL = 'support@nutronyx.in';

    /**
     * Dispatch an RFC-compliant multipart/alternative email
     */
    public static function sendEmail(
        string $subject,
        string $htmlBody,
        string $plainTextBody,
        ?string $replyTo = null
    ): bool {
        $to = self::NOTIFICATION_EMAIL;
        $boundary = '==Nutronyx_Part_' . md5((string)time()) . '_' . bin2hex(random_bytes(4));

        $fromName = 'Nutronyx Concierge';
        $fromEmail = self::FROM_EMAIL;
        $replyTo = !empty($replyTo) ? trim($replyTo) : self::FROM_EMAIL;

        $headers = [
            "From: {$fromName} <{$fromEmail}>",
            "Reply-To: {$replyTo}",
            "MIME-Version: 1.0",
            "Content-Type: multipart/alternative; boundary=\"{$boundary}\"",
            "X-Mailer: Nutronyx Engine/2.0",
            "X-Nutronyx-Alert: Storefront Customer Activity"
        ];

        $body = "--{$boundary}\r\n";
        $body .= "Content-Type: text/plain; charset=UTF-8\r\n";
        $body .= "Content-Transfer-Encoding: 8bit\r\n\r\n";
        $body .= $plainTextBody . "\r\n\r\n";

        $body .= "--{$boundary}\r\n";
        $body .= "Content-Type: text/html; charset=UTF-8\r\n";
        $body .= "Content-Transfer-Encoding: 8bit\r\n\r\n";
        $body .= $htmlBody . "\r\n\r\n";

        $body .= "--{$boundary}--";

        // Dispatch via PHP mail()
        $sent = @mail($to, $subject, $body, implode("\r\n", $headers));
        return (bool)$sent;
    }

    /**
     * Build standard email HTML container with Nutronyx botanical styling
     */
    private static function wrapHtml(string $badgeText, string $badgeType, string $headline, string $contentHtml): string
    {
        $badgeBg = '#E8F5E9';
        $badgeColor = '#166534';
        if ($badgeType === 'gold') {
            $badgeBg = '#FEF3C7';
            $badgeColor = '#92400E';
        } elseif ($badgeType === 'purple') {
            $badgeBg = '#F3E8FF';
            $badgeColor = '#6B21A8';
        } elseif ($badgeType === 'amber') {
            $badgeBg = '#FFFBEB';
            $badgeColor = '#B45309';
        } elseif ($badgeType === 'blue') {
            $badgeBg = '#E0F2FE';
            $badgeColor = '#0369A1';
        }

        $dateFormatted = date('d M Y, h:i A T');

        return <<<HTML
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<style>
body { font-family: -apple-system, BlinkMacSystemFont, 'Segoe UI', Roboto, Helvetica, Arial, sans-serif; background-color: #FAF7F2; margin: 0; padding: 24px; color: #1F2937; }
.card { max-width: 620px; margin: 0 auto; background: #FFFFFF; border-radius: 14px; border: 1px solid #E5DFD5; overflow: hidden; box-shadow: 0 4px 18px rgba(20,61,36,0.06); }
.header { background: #143D24; padding: 28px 32px; color: #FFFFFF; }
.header-badge { display: inline-block; font-size: 11px; font-weight: 700; text-transform: uppercase; letter-spacing: 0.12em; color: #C5A059; margin-bottom: 6px; }
.header h1 { margin: 0; font-size: 22px; font-weight: 700; letter-spacing: 0.02em; color: #FFFFFF; }
.header p { margin: 6px 0 0; font-size: 12.5px; color: #D1E7DD; letter-spacing: 0.04em; }
.content { padding: 30px 32px; }
.event-badge { display: inline-block; padding: 5px 13px; font-size: 11.5px; font-weight: 700; text-transform: uppercase; letter-spacing: 0.07em; border-radius: 20px; background: {$badgeBg}; color: {$badgeColor}; margin-bottom: 18px; }
.content-h2 { margin: 0 0 16px; font-size: 18px; color: #14221A; font-weight: 700; line-height: 1.4; }
.details-table { width: 100%; border-collapse: collapse; margin-bottom: 22px; }
.details-table th, .details-table td { text-align: left; padding: 10px 12px; font-size: 13.5px; border-bottom: 1px solid #F3F4F6; vertical-align: top; }
.details-table th { width: 155px; color: #6B7280; font-weight: 600; text-transform: uppercase; font-size: 11px; letter-spacing: 0.05em; }
.details-table td { color: #111827; font-weight: 500; }
.items-table { width: 100%; border-collapse: collapse; margin: 16px 0 22px; }
.items-table th { background: #F8F6F0; color: #143D24; font-size: 11px; text-transform: uppercase; font-weight: 700; padding: 9px 12px; border-bottom: 2px solid #E5DFD5; }
.items-table td { padding: 10px 12px; font-size: 13.5px; border-bottom: 1px solid #F3F4F6; }
.msg-box { background: #FAF9F6; border-left: 4px solid #143D24; padding: 16px 18px; border-radius: 6px; font-size: 13.5px; line-height: 1.6; color: #1F2937; margin-bottom: 22px; white-space: pre-wrap; word-break: break-word; }
.cta-wrap { text-align: center; margin-top: 24px; padding-top: 18px; border-top: 1px solid #F3F4F6; }
.cta-btn { display: inline-block; background: #143D24; color: #FFFFFF !important; text-decoration: none; padding: 12px 26px; border-radius: 8px; font-weight: 600; font-size: 13px; letter-spacing: 0.03em; }
.footer { background: #F9FAFB; padding: 18px 32px; font-size: 12px; color: #6B7280; text-align: center; border-top: 1px solid #E5DFD5; line-height: 1.5; }
</style>
</head>
<body>
<div class="card">
    <div class="header">
        <span class="header-badge">NUTRONYX STOREFRONT ALERT</span>
        <h1>NUTRONYX</h1>
        <p>{$headline} &bull; {$dateFormatted}</p>
    </div>
    <div class="content">
        <span class="event-badge">{$badgeText}</span>
        {$contentHtml}
    </div>
    <div class="footer">
        Automated alert dispatched to <strong>support@nutronyx.in</strong><br>
        Nutronyx Administrative Core &bull; Bengaluru, India
    </div>
</div>
</body>
</html>
HTML;
    }

    /**
     * 1. Alert: Customer Placed a New Order
     */
    public static function notifyOrderPlaced(array $order, array $items = []): bool
    {
        $orderNumber = htmlspecialchars((string)($order['order_number'] ?? 'N/A'), ENT_QUOTES, 'UTF-8');
        $customerName = htmlspecialchars((string)($order['shipping_name'] ?? $order['customer_name'] ?? 'Customer'), ENT_QUOTES, 'UTF-8');
        $phone = htmlspecialchars((string)($order['shipping_phone'] ?? $order['customer_phone'] ?? 'N/A'), ENT_QUOTES, 'UTF-8');
        $email = htmlspecialchars((string)($order['customer_email'] ?? $order['email'] ?? 'Not provided'), ENT_QUOTES, 'UTF-8');

        $payMethod = htmlspecialchars((string)($order['payment_method'] ?? 'ONLINE'), ENT_QUOTES, 'UTF-8');
        $payStatus = htmlspecialchars((string)($order['payment_status'] ?? 'PENDING'), ENT_QUOTES, 'UTF-8');

        $totalPaise = (int)($order['grand_total_amount'] ?? 0);
        $totalRupees = number_format($totalPaise / 100, 2);

        $addr1 = htmlspecialchars((string)($order['shipping_address_line1'] ?? ''), ENT_QUOTES, 'UTF-8');
        $addr2 = htmlspecialchars((string)($order['shipping_address_line2'] ?? ''), ENT_QUOTES, 'UTF-8');
        $city = htmlspecialchars((string)($order['shipping_city'] ?? ''), ENT_QUOTES, 'UTF-8');
        $state = htmlspecialchars((string)($order['shipping_state'] ?? ''), ENT_QUOTES, 'UTF-8');
        $pincode = htmlspecialchars((string)($order['shipping_postal_code'] ?? ''), ENT_QUOTES, 'UTF-8');
        $fullAddress = trim("{$addr1} " . ($addr2 ? "{$addr2} " : "") . "{$city}, {$state} - {$pincode}");

        $notes = htmlspecialchars((string)($order['customer_notes'] ?? 'None'), ENT_QUOTES, 'UTF-8');
        $coupon = htmlspecialchars((string)($order['coupon_code'] ?? 'None'), ENT_QUOTES, 'UTF-8');

        if (empty($items) && !empty($order['items'])) {
            $items = $order['items'];
        }

        // Build items table
        $itemsHtml = '';
        $itemsPlain = '';
        foreach ($items as $it) {
            $title = htmlspecialchars((string)($it['title'] ?? 'Item'), ENT_QUOTES, 'UTF-8');
            $qty = (int)($it['quantity'] ?? $it['qty'] ?? 1);
            $unitP = isset($it['unit_price_amount']) ? ($it['unit_price_amount'] / 100) : (float)($it['unit_price'] ?? 0);
            $lineTot = isset($it['line_total']) ? ($it['line_total'] / 100) : ($unitP * $qty);

            $itemsHtml .= "<tr>
                <td><strong>{$title}</strong></td>
                <td style='text-align:center;'>{$qty}</td>
                <td style='text-align:right;'>₹" . number_format($unitP, 2) . "</td>
                <td style='text-align:right; font-weight:600;'>₹" . number_format($lineTot, 2) . "</td>
            </tr>";

            $itemsPlain .= "- {$title} x {$qty} @ ₹" . number_format($unitP, 2) . " = ₹" . number_format($lineTot, 2) . "\n";
        }

        $subject = "🛒 [New Order #{$orderNumber}] ₹{$totalRupees} placed by {$customerName}";

        $contentHtml = <<<HTML
        <h2 class="content-h2">Order #{$orderNumber} Placed Successfully</h2>
        <table class="details-table">
            <tr><th>Order Number</th><td><strong style="color:#143D24; font-size:15px;">#{$orderNumber}</strong></td></tr>
            <tr><th>Grand Total</th><td><strong style="font-size:16px; color:#143D24;">₹{$totalRupees}</strong></td></tr>
            <tr><th>Payment Method</th><td><strong>{$payMethod}</strong> ({$payStatus})</td></tr>
            <tr><th>Customer Name</th><td>{$customerName}</td></tr>
            <tr><th>Phone</th><td><a href="tel:{$phone}" style="color:#143D24; font-weight:600;">{$phone}</a></td></tr>
            <tr><th>Email</th><td>{$email}</td></tr>
            <tr><th>Shipping Address</th><td>{$fullAddress}</td></tr>
            <tr><th>Coupon Applied</th><td>{$coupon}</td></tr>
            <tr><th>Customer Notes</th><td>{$notes}</td></tr>
        </table>

        <div style="font-size: 12px; font-weight: 700; color: #143D24; text-transform: uppercase; letter-spacing: 0.05em; margin: 18px 0 6px;">Ordered Items:</div>
        <table class="items-table">
            <thead>
                <tr>
                    <th style="text-align:left;">Product / Variant</th>
                    <th style="text-align:center; width:60px;">Qty</th>
                    <th style="text-align:right; width:90px;">Price</th>
                    <th style="text-align:right; width:100px;">Total</th>
                </tr>
            </thead>
            <tbody>
                {$itemsHtml}
            </tbody>
        </table>

        <div class="cta-wrap">
            <a href="https://nutronyx.in/admin/order-detail.php?id={$orderNumber}" class="cta-btn">View Order in Admin Core &rarr;</a>
        </div>
HTML;

        $plain = <<<TXT
==================================================
NUTRONYX — NEW ORDER PLACED ALERT
==================================================
Order Number:    #{$orderNumber}
Grand Total:     Rs. {$totalRupees}
Payment Method:  {$payMethod} (Status: {$payStatus})

CUSTOMER DETAILS:
Name:            {$customerName}
Phone:           {$phone}
Email:           {$email}
Delivery Address:
{$fullAddress}

Coupon Applied:  {$coupon}
Customer Notes:  {$notes}

ORDERED ITEMS:
{$itemsPlain}
--------------------------------------------------
View order details in Admin:
https://nutronyx.in/admin/order-detail.php?id={$orderNumber}

Dispatched to support@nutronyx.in
TXT;

        $html = self::wrapHtml("NEW ORDER: #{$orderNumber}", 'gold', "Customer Order Placed", $contentHtml);
        $replyTo = (!empty($order['customer_email']) && filter_var($order['customer_email'], FILTER_VALIDATE_EMAIL)) 
            ? (string)$order['customer_email'] 
            : self::FROM_EMAIL;

        return self::sendEmail($subject, $html, $plain, $replyTo);
    }

    /**
     * 2. Alert: Order Payment Paid / Confirmed
     */
    public static function notifyOrderPaid(array $order, string $paymentRef = '', string $gateway = 'Cashfree'): bool
    {
        $orderNumber = htmlspecialchars((string)($order['order_number'] ?? 'N/A'), ENT_QUOTES, 'UTF-8');
        $customerName = htmlspecialchars((string)($order['shipping_name'] ?? $order['customer_name'] ?? 'Customer'), ENT_QUOTES, 'UTF-8');
        $phone = htmlspecialchars((string)($order['shipping_phone'] ?? $order['customer_phone'] ?? 'N/A'), ENT_QUOTES, 'UTF-8');

        $totalPaise = (int)($order['grand_total_amount'] ?? 0);
        $totalRupees = number_format($totalPaise / 100, 2);
        $gatewaySafe = htmlspecialchars($gateway, ENT_QUOTES, 'UTF-8');
        $refSafe = htmlspecialchars($paymentRef ?: 'Verified', ENT_QUOTES, 'UTF-8');

        $subject = "💳 [Payment Received] ₹{$totalRupees} confirmed for Order #{$orderNumber}";

        $contentHtml = <<<HTML
        <h2 class="content-h2">Payment Confirmed for Order #{$orderNumber}</h2>
        <table class="details-table">
            <tr><th>Order Number</th><td><strong style="color:#143D24; font-size:15px;">#{$orderNumber}</strong></td></tr>
            <tr><th>Amount Received</th><td><strong style="font-size:16px; color:#166534;">₹{$totalRupees} (PAID)</strong></td></tr>
            <tr><th>Payment Gateway</th><td>{$gatewaySafe}</td></tr>
            <tr><th>Transaction Ref</th><td><code>{$refSafe}</code></td></tr>
            <tr><th>Customer Name</th><td>{$customerName}</td></tr>
            <tr><th>Customer Phone</th><td><a href="tel:{$phone}" style="color:#143D24; font-weight:600;">{$phone}</a></td></tr>
            <tr><th>Fulfillment Status</th><td>Auto-registered with Ekart Logistics for pickup</td></tr>
        </table>

        <div class="cta-wrap">
            <a href="https://nutronyx.in/admin/order-detail.php?id={$orderNumber}" class="cta-btn">Open Order Details &rarr;</a>
        </div>
HTML;

        $plain = <<<TXT
==================================================
NUTRONYX — PAYMENT RECEIVED ALERT
==================================================
Order Number:    #{$orderNumber}
Amount Paid:     Rs. {$totalRupees}
Status:          PAID (Confirmed)
Gateway:         {$gateway}
Transaction Ref: {$paymentRef}

Customer:        {$customerName} ({$phone})

Order has been scheduled for Ekart Logistics fulfillment.
View order: https://nutronyx.in/admin/order-detail.php?id={$orderNumber}

Dispatched to support@nutronyx.in
TXT;

        $html = self::wrapHtml("PAYMENT CONFIRMED: #{$orderNumber}", 'purple', "Payment Verified & Paid", $contentHtml);
        return self::sendEmail($subject, $html, $plain, self::FROM_EMAIL);
    }

    /**
     * 3. Alert: Customer Product Review Submitted
     */
    public static function notifyCustomerReview(array $reviewData, ?string $productTitle = null): bool
    {
        $customerName = htmlspecialchars(trim((string)($reviewData['customer_name'] ?? 'Customer')), ENT_QUOTES, 'UTF-8');
        $rating = max(1, min(5, (int)($reviewData['rating'] ?? 5)));
        $stars = str_repeat('★', $rating) . str_repeat('☆', 5 - $rating);
        $title = htmlspecialchars(trim((string)($reviewData['title'] ?? 'Customer Review')), ENT_QUOTES, 'UTF-8');
        $comment = nl2br(htmlspecialchars(trim((string)($reviewData['comment'] ?? '')), ENT_QUOTES, 'UTF-8'));
        $rawComment = trim((string)($reviewData['comment'] ?? ''));
        $product = htmlspecialchars($productTitle ?: (string)($reviewData['product_id'] ?? 'ABC+ Botanical Powder'), ENT_QUOTES, 'UTF-8');
        $email = htmlspecialchars(trim((string)($reviewData['customer_email'] ?? 'Not provided')), ENT_QUOTES, 'UTF-8');
        $phone = htmlspecialchars(trim((string)($reviewData['customer_phone'] ?? 'Not provided')), ENT_QUOTES, 'UTF-8');

        $subject = "⭐ [New {$rating}★ Review] {$customerName} reviewed {$product}";

        $contentHtml = <<<HTML
        <h2 class="content-h2">New Product Review Awaiting Moderation</h2>
        <table class="details-table">
            <tr><th>Rating Score</th><td><span style="color:#D97706; font-size:16px; font-weight:700;">{$stars} ({$rating}/5)</span></td></tr>
            <tr><th>Product</th><td><strong>{$product}</strong></td></tr>
            <tr><th>Review Title</th><td>“{$title}”</td></tr>
            <tr><th>Customer Name</th><td>{$customerName}</td></tr>
            <tr><th>Email</th><td>{$email}</td></tr>
            <tr><th>Phone</th><td>{$phone}</td></tr>
            <tr><th>Review Status</th><td><span style="background:#FEF3C7; color:#92400E; padding:3px 9px; border-radius:12px; font-size:11px; font-weight:700;">PENDING APPROVAL</span></td></tr>
        </table>

        <div style="font-size: 12px; font-weight: 700; color: #143D24; text-transform: uppercase; letter-spacing: 0.05em; margin-bottom: 6px;">Customer Feedback:</div>
        <div class="msg-box">{$comment}</div>

        <div class="cta-wrap">
            <a href="https://nutronyx.in/admin/reviews.php" class="cta-btn">Moderate Review in Admin &rarr;</a>
        </div>
HTML;

        $plain = <<<TXT
==================================================
NUTRONYX — NEW CUSTOMER REVIEW ALERT
==================================================
Rating:       {$rating}/5 ({$stars})
Product:      {$product}
Title:        "{$title}"
Customer:     {$customerName}
Email:        {$reviewData['customer_email']}
Phone:        {$reviewData['customer_phone']}

FEEDBACK:
{$rawComment}

Moderate reviews: https://nutronyx.in/admin/reviews.php
Dispatched to support@nutronyx.in
TXT;

        $html = self::wrapHtml("CUSTOMER REVIEW: {$rating} STARS", 'amber', "New Product Review", $contentHtml);
        $replyTo = (!empty($reviewData['customer_email']) && filter_var($reviewData['customer_email'], FILTER_VALIDATE_EMAIL)) 
            ? (string)$reviewData['customer_email'] 
            : self::FROM_EMAIL;

        return self::sendEmail($subject, $html, $plain, $replyTo);
    }

    /**
     * 4. Alert: Contact Form Submission
     */
    public static function notifyContactInquiry(array $inquiry): bool
    {
        $name = htmlspecialchars((string)($inquiry['name'] ?? 'Visitor'), ENT_QUOTES, 'UTF-8');
        $email = htmlspecialchars((string)($inquiry['email'] ?? ''), ENT_QUOTES, 'UTF-8');
        $phone = htmlspecialchars((string)($inquiry['phone'] ?? 'Not provided'), ENT_QUOTES, 'UTF-8');
        $category = htmlspecialchars((string)($inquiry['category'] ?? 'General Inquiry'), ENT_QUOTES, 'UTF-8');
        $messageHtml = nl2br(htmlspecialchars((string)($inquiry['message'] ?? ''), ENT_QUOTES, 'UTF-8'));
        $rawMessage = (string)($inquiry['message'] ?? '');
        $id = htmlspecialchars((string)($inquiry['id'] ?? ''), ENT_QUOTES, 'UTF-8');

        $subject = "🌱 [Contact Enquiry] {$category} from {$name}";

        $contentHtml = <<<HTML
        <h2 class="content-h2">New Contact Message Received</h2>
        <table class="details-table">
            <tr><th>Full Name</th><td>{$name}</td></tr>
            <tr><th>Email</th><td><a href="mailto:{$email}" style="color:#143D24; font-weight:600;">{$email}</a></td></tr>
            <tr><th>Phone</th><td><a href="tel:{$phone}" style="color:#143D24; font-weight:600;">{$phone}</a></td></tr>
            <tr><th>Subject / Topic</th><td><strong>{$category}</strong></td></tr>
            <tr><th>Inquiry ID</th><td><code>{$id}</code></td></tr>
        </table>

        <div style="font-size: 12px; font-weight: 700; color: #143D24; text-transform: uppercase; letter-spacing: 0.05em; margin-bottom: 6px;">Message Content:</div>
        <div class="msg-box">{$messageHtml}</div>

        <div class="cta-wrap">
            <a href="mailto:{$email}?subject=Re:%20Nutronyx%20Enquiry%20- {$category}" class="cta-btn">Reply to {$name} &rarr;</a>
        </div>
HTML;

        $plain = <<<TXT
==================================================
NUTRONYX — CONTACT INQUIRY ALERT
==================================================
From:     {$inquiry['name']}
Email:    {$inquiry['email']}
Phone:    {$inquiry['phone']}
Subject:  {$inquiry['category']}
ID:       {$inquiry['id']}

MESSAGE:
{$rawMessage}

Reply directly to {$inquiry['email']}
Dispatched to support@nutronyx.in
TXT;

        $html = self::wrapHtml("CONTACT ENQUIRY", 'blue', "Customer Contact Message", $contentHtml);
        return self::sendEmail($subject, $html, $plain, $inquiry['email'] ?? self::FROM_EMAIL);
    }

    /**
     * 5. Alert: Partnership Application Submitted
     */
    public static function notifyPartnershipApplication(array $inquiry): bool
    {
        $name = htmlspecialchars((string)($inquiry['name'] ?? 'Partner Applicant'), ENT_QUOTES, 'UTF-8');
        $email = htmlspecialchars((string)($inquiry['email'] ?? ''), ENT_QUOTES, 'UTF-8');
        $phone = htmlspecialchars((string)($inquiry['phone'] ?? 'Not provided'), ENT_QUOTES, 'UTF-8');
        $company = htmlspecialchars((string)($inquiry['company'] ?? 'Individual / Not specified'), ENT_QUOTES, 'UTF-8');
        $category = htmlspecialchars((string)($inquiry['category'] ?? 'Partnership'), ENT_QUOTES, 'UTF-8');
        $messageHtml = nl2br(htmlspecialchars((string)($inquiry['message'] ?? ''), ENT_QUOTES, 'UTF-8'));
        $rawMessage = (string)($inquiry['message'] ?? '');
        $id = htmlspecialchars((string)($inquiry['id'] ?? ''), ENT_QUOTES, 'UTF-8');

        $subject = "🤝 [Partnership Proposal] {$company} ({$name}) - {$category}";

        $contentHtml = <<<HTML
        <h2 class="content-h2">New Partnership & Alliance Application</h2>
        <table class="details-table">
            <tr><th>Applicant Name</th><td>{$name}</td></tr>
            <tr><th>Company / Brand</th><td><strong style="color:#143D24; font-size:15px;">{$company}</strong></td></tr>
            <tr><th>Collaboration Focus</th><td><strong>{$category}</strong></td></tr>
            <tr><th>Email</th><td><a href="mailto:{$email}" style="color:#143D24; font-weight:600;">{$email}</a></td></tr>
            <tr><th>Phone</th><td><a href="tel:{$phone}" style="color:#143D24; font-weight:600;">{$phone}</a></td></tr>
            <tr><th>Application ID</th><td><code>{$id}</code></td></tr>
        </table>

        <div style="font-size: 12px; font-weight: 700; color: #143D24; text-transform: uppercase; letter-spacing: 0.05em; margin-bottom: 6px;">Partnership Proposal:</div>
        <div class="msg-box">{$messageHtml}</div>

        <div class="cta-wrap">
            <a href="mailto:{$email}?subject=Nutronyx%20Partnership%20Discussion%20- {$company}" class="cta-btn">Connect with {$name} &rarr;</a>
        </div>
HTML;

        $plain = <<<TXT
==================================================
NUTRONYX — PARTNERSHIP APPLICATION ALERT
==================================================
Applicant:  {$inquiry['name']}
Company:    {$inquiry['company']}
Category:   {$inquiry['category']}
Email:      {$inquiry['email']}
Phone:      {$inquiry['phone']}
ID:         {$inquiry['id']}

PROPOSAL:
{$rawMessage}

Reply directly to {$inquiry['email']}
Dispatched to support@nutronyx.in
TXT;

        $html = self::wrapHtml("PARTNERSHIP PROPOSAL", 'gold', "Strategic Alliance Application", $contentHtml);
        return self::sendEmail($subject, $html, $plain, $inquiry['email'] ?? self::FROM_EMAIL);
    }

    /**
     * 6. Alert: Welcome Lead / Discount Claimed
     */
    public static function notifyLeadCapture(string $mobile, string $category = 'Welcome Offer (FIRST10)', ?string $ip = null): bool
    {
        $mobileSafe = htmlspecialchars($mobile, ENT_QUOTES, 'UTF-8');
        $catSafe = htmlspecialchars($category, ENT_QUOTES, 'UTF-8');
        $ipSafe = htmlspecialchars($ip ?: ($_SERVER['REMOTE_ADDR'] ?? '127.0.0.1'), ENT_QUOTES, 'UTF-8');

        $subject = "🎁 [New Subscriber Lead] +91 {$mobileSafe} claimed {$catSafe}";

        $contentHtml = <<<HTML
        <h2 class="content-h2">New Lead Subscribed to Welcome Offer</h2>
        <table class="details-table">
            <tr><th>Mobile Number</th><td><a href="tel:+91{$mobileSafe}" style="color:#143D24; font-size:16px; font-weight:700;">+91 {$mobileSafe}</a></td></tr>
            <tr><th>Offer Claimed</th><td><strong style="color:#166534;">10% Off Coupon (FIRST10)</strong></td></tr>
            <tr><th>Source Channel</th><td>Storefront Welcome Popup Modal</td></tr>
            <tr><th>IP Address</th><td><code>{$ipSafe}</code></td></tr>
            <tr><th>Marketing Consent</th><td>Opted In (SMS / WhatsApp Concierge)</td></tr>
        </table>

        <div class="cta-wrap">
            <a href="https://nutronyx.in/admin/customers.php" class="cta-btn">View Customers & Leads &rarr;</a>
        </div>
HTML;

        $plain = <<<TXT
==================================================
NUTRONYX — NEW SUBSCRIBER LEAD ALERT
==================================================
Mobile Number: +91 {$mobile}
Offer Claimed: {$category}
Source:        Storefront Welcome Popup Modal
IP Address:    {$ipSafe}

View leads in Admin: https://nutronyx.in/admin/customers.php
Dispatched to support@nutronyx.in
TXT;

        $html = self::wrapHtml("NEW SUBSCRIBER LEAD", 'blue', "Welcome Discount Claimed", $contentHtml);
        return self::sendEmail($subject, $html, $plain, self::FROM_EMAIL);
    }
}
