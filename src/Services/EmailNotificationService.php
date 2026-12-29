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

    public static function getSmtpConfig(): array
    {
        $host = trim((string)($_ENV['SMTP_HOST'] ?? getenv('SMTP_HOST') ?: ''));
        $port = (int)($_ENV['SMTP_PORT'] ?? getenv('SMTP_PORT') ?: 465);
        $user = trim((string)($_ENV['SMTP_USER'] ?? getenv('SMTP_USER') ?: ''));
        $pass = trim((string)($_ENV['SMTP_PASS'] ?? getenv('SMTP_PASS') ?: ''));

        try {
            $db = \Nutronyx\Database::getConnection();
            $db->exec("CREATE TABLE IF NOT EXISTS app_settings (setting_key TEXT PRIMARY KEY, setting_value TEXT)");
            $rows = $db->query("SELECT setting_key, setting_value FROM app_settings WHERE setting_key IN ('smtp_host','smtp_port','smtp_user','smtp_pass')")->fetchAll(\PDO::FETCH_KEY_PAIR);
            if (!empty($rows['smtp_host'])) $host = trim((string)$rows['smtp_host']);
            if (!empty($rows['smtp_port'])) $port = (int)$rows['smtp_port'];
            if (!empty($rows['smtp_user'])) $user = trim((string)$rows['smtp_user']);
            if (!empty($rows['smtp_pass'])) $pass = trim((string)$rows['smtp_pass']);
        } catch (\Throwable $e) {}

        return ['host' => $host, 'port' => $port ?: 465, 'user' => $user, 'pass' => $pass];
    }

    public static function saveSmtpConfig(string $host, int $port, string $user, string $pass): void
    {
        $db = \Nutronyx\Database::getConnection();
        $db->exec("CREATE TABLE IF NOT EXISTS app_settings (setting_key TEXT PRIMARY KEY, setting_value TEXT)");
        $stmt = $db->prepare("INSERT OR REPLACE INTO app_settings (setting_key, setting_value) VALUES (:k, :v)");
        $stmt->execute([':k' => 'smtp_host', ':v' => trim($host)]);
        $stmt->execute([':k' => 'smtp_port', ':v' => (string)($port ?: 465)]);
        $stmt->execute([':k' => 'smtp_user', ':v' => trim($user)]);
        if ($pass !== '') {
            $stmt->execute([':k' => 'smtp_pass', ':v' => trim($pass)]);
        }
    }

    private static function logAttempt(string $to, string $subject, string $method, bool $ok, string $err = ''): void
    {
        try {
            $db = \Nutronyx\Database::getConnection();
            $db->exec("CREATE TABLE IF NOT EXISTS email_logs (id INTEGER PRIMARY KEY AUTOINCREMENT, recipient TEXT, subject TEXT, method TEXT, status TEXT, error_message TEXT, created_at DATETIME DEFAULT CURRENT_TIMESTAMP)");
            $stmt = $db->prepare("INSERT INTO email_logs (recipient, subject, method, status, error_message) VALUES (:r, :s, :m, :st, :err)");
            $stmt->execute([
                ':r' => $to,
                ':s' => substr($subject, 0, 200),
                ':m' => $method,
                ':st' => $ok ? 'SENT' : 'FAILED',
                ':err' => substr($err, 0, 500)
            ]);
        } catch (\Throwable $e) {}
    }

    public static function getRecentLogs(int $limit = 10): array
    {
        try {
            $db = \Nutronyx\Database::getConnection();
            $db->exec("CREATE TABLE IF NOT EXISTS email_logs (id INTEGER PRIMARY KEY AUTOINCREMENT, recipient TEXT, subject TEXT, method TEXT, status TEXT, error_message TEXT, created_at DATETIME DEFAULT CURRENT_TIMESTAMP)");
            $stmt = $db->prepare("SELECT * FROM email_logs ORDER BY id DESC LIMIT :lim");
            $stmt->bindValue(':lim', $limit, \PDO::PARAM_INT);
            $stmt->execute();
            return $stmt->fetchAll(\PDO::FETCH_ASSOC);
        } catch (\Throwable $e) {
            return [];
        }
    }

    /**
     * Dispatch an RFC-compliant multipart/alternative email
     */
    public static function sendEmail(
        string $subject,
        string $htmlBody,
        string $plainTextBody,
        ?string $replyTo = null,
        ?string $recipient = null
    ): bool {
        $to = (!empty($recipient) && filter_var(trim($recipient), FILTER_VALIDATE_EMAIL))
            ? trim($recipient)
            : self::NOTIFICATION_EMAIL;
        $boundary = '==Nutronyx_Part_' . md5((string)time()) . '_' . bin2hex(random_bytes(4));

        $fromName = 'Nutronyx';
        $fromEmail = self::FROM_EMAIL;
        $rawReplyTo = trim(str_replace(["\r", "\n"], '', (string)$replyTo));
        $replyTo = ($rawReplyTo !== '' && filter_var($rawReplyTo, FILTER_VALIDATE_EMAIL)) ? $rawReplyTo : self::FROM_EMAIL;

        // Keep Subject clean single-line (no CRLF folding inside mail() subject param)
        $cleanSubject = trim(str_replace(["\r", "\n"], ' ', html_entity_decode($subject, ENT_QUOTES, 'UTF-8')));
        if (preg_match('/[^\x20-\x7E]/', $cleanSubject)) {
            $encodedSubject = '=?UTF-8?B?' . base64_encode($cleanSubject) . '?=';
        } else {
            $encodedSubject = $cleanSubject;
        }

        $eol = "\r\n";
        $msgId = '<' . bin2hex(random_bytes(8)) . '.' . time() . '@nutronyx.in>';
        $mailHeaders = [
            "From: {$fromName} <{$fromEmail}>",
            "Reply-To: {$replyTo}",
            "MIME-Version: 1.0",
            "Content-Type: multipart/alternative; boundary=\"{$boundary}\"",
            "X-Mailer: Nutronyx Engine/2.0",
            "X-Nutronyx-Alert: Storefront Customer Activity"
        ];
        $smtpHeaders = array_merge([
            "Date: " . date('r'),
            "Message-ID: {$msgId}",
        ], $mailHeaders);

        // Encode parts as base64 (<=76 chars/line ASCII) to satisfy Exim RFC 5322 998-octet limits
        // and preserve UTF-8 symbols cleanly in Stackmail webmail without mojibake.
        $plainNormalized = str_replace("\n", $eol, str_replace("\r\n", "\n", $plainTextBody));
        $htmlNormalized = str_replace("\n", $eol, str_replace("\r\n", "\n", $htmlBody));

        $body = "--{$boundary}{$eol}";
        $body .= "Content-Type: text/plain; charset=UTF-8{$eol}";
        $body .= "Content-Transfer-Encoding: base64{$eol}{$eol}";
        $body .= rtrim(chunk_split(base64_encode($plainNormalized), 76, $eol)) . "{$eol}{$eol}";

        $body .= "--{$boundary}{$eol}";
        $body .= "Content-Type: text/html; charset=UTF-8{$eol}";
        $body .= "Content-Transfer-Encoding: base64{$eol}{$eol}";
        $body .= rtrim(chunk_split(base64_encode($htmlNormalized), 76, $eol)) . "{$eol}{$eol}";

        $body .= "--{$boundary}--";

        // 1. Direct Authenticated SMTP if configured (app_settings or .env)
        $smtp = self::getSmtpConfig();
        $smtpErr = '';
        if ($smtp['host'] !== '' && $smtp['user'] !== '' && $smtp['pass'] !== '') {
            if (self::sendViaSmtp($smtp['host'], (int)$smtp['port'], $smtp['user'], $smtp['pass'], $fromEmail, $to, $encodedSubject, $smtpHeaders, $body, $smtpErr)) {
                self::logAttempt($to, $cleanSubject, 'smtp', true);
                return true;
            }
            self::logAttempt($to, $cleanSubject, 'smtp', false, $smtpErr);
        }

        // 2. Dispatch via PHP mail() matching working Dec 3 configuration (\r\n headers/body, no -f flag first)
        @ini_set('sendmail_from', $fromEmail);
        $headerStr = implode($eol, $mailHeaders);
        $sent = @mail($to, $encodedSubject, $body, $headerStr);
        if (!$sent) {
            $sent = @mail($to, $encodedSubject, $body, $headerStr, '-f' . $fromEmail);
        }
        if (!$sent) {
            $lastErr = error_get_last();
            $errMsg = ($lastErr['message'] ?? 'mail() returned false') . ($smtpErr ? ' | SMTP: ' . $smtpErr : '');
            error_log('[EmailNotificationService] mail() failed for ' . $to . ' (' . $cleanSubject . '): ' . $errMsg);
            self::logAttempt($to, $cleanSubject, 'php_mail', false, $errMsg);
        } else {
            self::logAttempt($to, $cleanSubject, 'php_mail', true);
        }
        return (bool)$sent;
    }

    /**
     * Minimal zero-dependency SMTP client (supports SSL port 465 and STARTTLS port 587).
     */
    private static function sendViaSmtp(
        string $host,
        int $port,
        string $user,
        string $pass,
        string $from,
        string $to,
        string $encodedSubject,
        array $headers,
        string $body,
        string &$errorOut = ''
    ): bool {
        $scheme = ($port === 465) ? 'ssl://' : 'tcp://';
        $ctx = stream_context_create([
            'ssl' => [
                'verify_peer' => false,
                'verify_peer_name' => false,
                'allow_self_signed' => true,
            ]
        ]);
        $fp = @stream_socket_client($scheme . $host . ':' . $port, $errno, $errstr, 12, STREAM_CLIENT_CONNECT, $ctx);
        if (!$fp) {
            $errorOut = "SMTP connect failed ({$host}:{$port}): {$errstr}";
            error_log('[EmailNotificationService] ' . $errorOut);
            return false;
        }
        stream_set_timeout($fp, 12);

        $lastResp = '';
        $read = static function () use ($fp, &$lastResp): string {
            $data = '';
            while ($line = fgets($fp, 515)) {
                $data .= $line;
                if (isset($line[3]) && $line[3] === ' ') break;
            }
            $lastResp = trim($data);
            return $data;
        };
        $cmd = static function (string $c, int $expect) use ($fp, $read): bool {
            fwrite($fp, $c . "\r\n");
            $resp = $read();
            return (int)substr($resp, 0, 3) === $expect;
        };

        $greet = $read();
        if ((int)substr($greet, 0, 3) !== 220) {
            $errorOut = "Bad greeting: {$lastResp}";
            fclose($fp);
            return false;
        }
        $ehloHost = preg_replace('/:\d+$/', '', (string)($_SERVER['HTTP_HOST'] ?? 'nutronyx.in')) ?: 'nutronyx.in';
        if (!$cmd("EHLO {$ehloHost}", 250)) {
            $errorOut = "EHLO failed: {$lastResp}";
            fclose($fp);
            return false;
        }
        if ($port === 587) {
            $cryptoMethod = defined('STREAM_CRYPTO_METHOD_TLSv1_3_CLIENT')
                ? (STREAM_CRYPTO_METHOD_TLSv1_2_CLIENT | STREAM_CRYPTO_METHOD_TLSv1_3_CLIENT)
                : STREAM_CRYPTO_METHOD_TLS_CLIENT;
            if (!$cmd('STARTTLS', 220) || !@stream_socket_enable_crypto($fp, true, $cryptoMethod)) {
                $errorOut = "STARTTLS failed: {$lastResp}";
                fclose($fp);
                return false;
            }
            if (!$cmd("EHLO {$ehloHost}", 250)) {
                $errorOut = "EHLO post-TLS failed: {$lastResp}";
                fclose($fp);
                return false;
            }
        }
        if (!$cmd('AUTH LOGIN', 334) || !$cmd(base64_encode($user), 334) || !$cmd(base64_encode($pass), 235)) {
            $errorOut = "SMTP AUTH failed for {$user}: {$lastResp}";
            error_log('[EmailNotificationService] ' . $errorOut);
            fclose($fp);
            return false;
        }
        if (!$cmd("MAIL FROM:<{$user}>", 250) || !$cmd("RCPT TO:<{$to}>", 250) || !$cmd('DATA', 354)) {
            $errorOut = "SMTP envelope rejected: {$lastResp}";
            fclose($fp);
            return false;
        }

        $msgHeaders = array_merge(["To: <{$to}>", "Subject: {$encodedSubject}"], $headers);
        $normalizedBody = str_replace("\r\n", "\n", $body);
        $normalizedBody = preg_replace('/^\./m', '..', $normalizedBody);
        $rawMsg = implode("\r\n", $msgHeaders) . "\r\n\r\n" . str_replace("\n", "\r\n", $normalizedBody);
        fwrite($fp, $rawMsg . "\r\n.\r\n");
        $dataResp = $read();
        $cmd('QUIT', 221);
        fclose($fp);

        $ok = (int)substr($dataResp, 0, 3) === 250;
        if (!$ok) {
            $errorOut = 'SMTP DATA rejected: ' . trim($dataResp);
            error_log('[EmailNotificationService] ' . $errorOut);
        }
        return $ok;
    }

    /**
     * Build standard email HTML container with elevated Nutronyx botanical luxury styling
     */
    private static function wrapHtml(string $badgeText, string $badgeType, string $headline, string $contentHtml): string
    {
        $badgeBg = '#E8F5E9';
        $badgeColor = '#166534';
        $badgeBorder = '#C8E6C9';
        $badgeDot = '#2E7D32';

        if ($badgeType === 'gold') {
            $badgeBg = '#FEF3C7';
            $badgeColor = '#92400E';
            $badgeBorder = '#FDE68A';
            $badgeDot = '#D97706';
        } elseif ($badgeType === 'purple') {
            $badgeBg = '#F3E8FF';
            $badgeColor = '#6B21A8';
            $badgeBorder = '#E9D5FF';
            $badgeDot = '#7E22CE';
        } elseif ($badgeType === 'amber') {
            $badgeBg = '#FFFBEB';
            $badgeColor = '#B45309';
            $badgeBorder = '#FDE68A';
            $badgeDot = '#F59E0B';
        } elseif ($badgeType === 'blue') {
            $badgeBg = '#E0F2FE';
            $badgeColor = '#0369A1';
            $badgeBorder = '#BAE6FD';
            $badgeDot = '#0284C7';
        }

        $dateFormatted = date('d M Y, h:i A T');

        return <<<HTML
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<title>Nutronyx Storefront Alert</title>
</head>
<body style="margin: 0; padding: 32px 12px; background-color: #F6F4EE; font-family: -apple-system, BlinkMacSystemFont, 'Segoe UI', Roboto, Helvetica, Arial, sans-serif; color: #1F2937; -webkit-font-smoothing: antialiased;">
<table width="100%" cellpadding="0" cellspacing="0" border="0" style="background-color: #F6F4EE; margin: 0; padding: 0;">
    <tr>
        <td align="center" valign="top">
            <!-- Main Email Card -->
            <table width="100%" cellpadding="0" cellspacing="0" border="0" style="max-width: 600px; background-color: #FFFFFF; border-radius: 16px; border: 1px solid #E6E1D6; box-shadow: 0 10px 30px rgba(15, 45, 26, 0.08); overflow: hidden; margin: 0 auto;">
                
                <!-- Top Brand Header -->
                <tr>
                    <td style="background: linear-gradient(135deg, #0D2818 0%, #143D24 55%, #1A4D2E 100%); border-top: 4px solid #C5A059; padding: 32px 36px 26px; text-align: left;">
                        <table width="100%" cellpadding="0" cellspacing="0" border="0">
                            <tr>
                                <td>
                                    <div style="font-size: 11px; font-weight: 700; text-transform: uppercase; letter-spacing: 0.18em; color: #C5A059; margin-bottom: 5px;">
                                        NUTRONYX BOTANICALS &bull; REAL-TIME ALERT
                                    </div>
                                    <div style="font-family: Georgia, 'Playfair Display', serif; font-size: 26px; font-weight: 700; letter-spacing: 0.12em; color: #FFFFFF; text-transform: uppercase; line-height: 1.1;">
                                        NUTRONYX
                                    </div>
                                    <div style="font-size: 12.5px; color: #CBE3D5; letter-spacing: 0.03em; margin-top: 4px;">
                                        Nature, thoughtfully.
                                    </div>
                                </td>
                            </tr>
                            <tr>
                                <td style="padding-top: 16px;">
                                    <div style="display: inline-block; background: rgba(255, 255, 255, 0.1); border: 1px solid rgba(255, 255, 255, 0.18); padding: 5px 13px; border-radius: 20px; font-size: 12px; color: #E8F5E9; letter-spacing: 0.02em;">
                                        {$headline} &bull; {$dateFormatted}
                                    </div>
                                </td>
                            </tr>
                        </table>
                    </td>
                </tr>

                <!-- Content Area -->
                <tr>
                    <td style="padding: 34px 36px 28px; background-color: #FFFFFF;">
                        <!-- Micro-pill Badge -->
                        <div style="margin-bottom: 18px;">
                            <span style="display: inline-block; padding: 6px 14px; font-size: 11.5px; font-weight: 700; text-transform: uppercase; letter-spacing: 0.08em; border-radius: 50px; background: {$badgeBg}; color: {$badgeColor}; border: 1px solid {$badgeBorder};">
                                <span style="display: inline-block; width: 7px; height: 7px; border-radius: 50%; background-color: {$badgeDot}; margin-right: 6px; vertical-align: middle;"></span>
                                {$badgeText}
                            </span>
                        </div>

                        {$contentHtml}
                    </td>
                </tr>

                <!-- Footer -->
                <tr>
                    <td style="background-color: #FAF8F4; padding: 22px 36px; border-top: 1px solid #EDE8DF; text-align: center; font-size: 12px; color: #76867D; line-height: 1.6;">
                        Automated real-time notification dispatched to <strong style="color: #143D24;">support@nutronyx.in</strong><br>
                        Nutronyx Administrative Core &bull; Bengaluru, India
                    </td>
                </tr>
            </table>
        </td>
    </tr>
</table>
</body>
</html>
HTML;
    }

    /**
     * Build the public Track Order URL for a given order number & phone.
     */
    public static function getTrackOrderUrl(string $orderNumber, string $phone = ''): string
    {
        $host = $_SERVER['HTTP_HOST'] ?? 'nutronyx.in';
        if (stripos($host, 'nutronyx.in') !== false) {
            $baseUrl = 'https://nutronyx.in';
        } else {
            $scheme = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') ? 'https' : 'http';
            $baseUrl = $scheme . '://' . $host;
        }
        $qs = 'order_number=' . urlencode($orderNumber);
        if ($phone !== '') {
            $qs .= '&mobile=' . urlencode($phone);
        }
        return $baseUrl . '/track-order?' . $qs;
    }

    /**
     * 1b. Customer Order Confirmation Email (sent to customer's email with Track Order link)
     */
    public static function sendCustomerOrderConfirmation(array $order, array $items = []): bool
    {
        $rawEmail = trim((string)($order['customer_email'] ?? $order['email'] ?? ''));
        if ($rawEmail === '' || !filter_var($rawEmail, FILTER_VALIDATE_EMAIL)) {
            return false;
        }

        $rawOrderNum = (string)($order['order_number'] ?? '');
        $rawPhone = (string)($order['shipping_phone'] ?? $order['customer_phone'] ?? '');
        $orderNumber = htmlspecialchars($rawOrderNum ?: 'N/A', ENT_QUOTES, 'UTF-8');
        $customerName = htmlspecialchars((string)($order['shipping_name'] ?? $order['customer_name'] ?? 'Customer'), ENT_QUOTES, 'UTF-8');

        $rawPayMethod = (string)($order['payment_method'] ?? 'Online Payment');
        $payMethod = htmlspecialchars(strtoupper($rawPayMethod) === 'CASHFREE' ? 'Online Payment' : $rawPayMethod, ENT_QUOTES, 'UTF-8');

        $rawPayStatus = strtoupper((string)($order['payment_status'] ?? 'PENDING'));
        $isPaid = ($rawPayStatus === 'PAID');
        $payStatusLabel = htmlspecialchars(ucfirst(strtolower($rawPayStatus)), ENT_QUOTES, 'UTF-8');
        $payStatusColor = $isPaid ? '#175C31' : '#B7791F';

        $estDelivery = date('l, d M Y', strtotime('+4 days'));
        $totalPaise = (int)($order['grand_total_amount'] ?? 0);
        $totalRupees = number_format($totalPaise / 100, 2);
        $totalHeading = $isPaid ? 'Total Amount Paid' : 'Total Amount Payable';

        $addr1 = htmlspecialchars((string)($order['shipping_address_line1'] ?? ''), ENT_QUOTES, 'UTF-8');
        $addr2 = htmlspecialchars((string)($order['shipping_address_line2'] ?? ''), ENT_QUOTES, 'UTF-8');
        $city = htmlspecialchars((string)($order['shipping_city'] ?? ''), ENT_QUOTES, 'UTF-8');
        $state = htmlspecialchars((string)($order['shipping_state'] ?? ''), ENT_QUOTES, 'UTF-8');
        $pincode = htmlspecialchars((string)($order['shipping_postal_code'] ?? ''), ENT_QUOTES, 'UTF-8');

        $addressHtml = "<div style=\"color:#14221A; font-weight:600;\">{$customerName}</div>";
        if ($addr1 !== '') {
            $addressHtml .= "<div>{$addr1}" . ($addr2 !== '' ? ", {$addr2}" : '') . "</div>";
        }
        $addressHtml .= "<div>{$city}, {$state} &ndash; {$pincode}</div>";

        if (empty($items) && !empty($order['items'])) {
            $items = $order['items'];
        }

        $itemsHtml = '';
        $itemsPlain = '';
        foreach ($items as $it) {
            $title = htmlspecialchars((string)($it['title'] ?? $it['product_title'] ?? 'Item'), ENT_QUOTES, 'UTF-8');
            $qty = (int)($it['quantity'] ?? $it['qty'] ?? 1);
            $lineAmount = isset($it['total_amount'])
                ? ((float)$it['total_amount'] / 100)
                : (isset($it['line_total'])
                    ? ((float)$it['line_total'] / 100)
                    : (isset($it['line_total_rupees'])
                        ? (float)$it['line_total_rupees']
                        : ((isset($it['unit_price_amount']) ? ((float)$it['unit_price_amount'] / 100) : (float)($it['unit_price'] ?? 0)) * $qty)));
            $lineFormatted = number_format($lineAmount, 2);

            $itemsHtml .= "<tr>
                <td style=\"padding: 8px 0; font-size: 13.5px; color: #1C2826;\">{$qty} &times; {$title}</td>
                <td style=\"padding: 8px 0; font-size: 13.5px; font-weight: 600; color: #1C2826; text-align: right; white-space: nowrap;\">₹{$lineFormatted}</td>
            </tr>";
            $itemsPlain .= "- {$qty} x {$title}: Rs. {$lineFormatted}\n";
        }

        $trackUrl = self::getTrackOrderUrl($rawOrderNum, $rawPhone);
        $trackUrlSafe = htmlspecialchars($trackUrl, ENT_QUOTES, 'UTF-8');
        $shopUrlSafe = htmlspecialchars(preg_replace('#/track-order\?.*$#', '/shop', $trackUrl), ENT_QUOTES, 'UTF-8');

        $subject = "Order Confirmed: #{$orderNumber} - Nutronyx";

        $html = <<<HTML
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<title>Order Confirmed — Nutronyx</title>
</head>
<body style="margin: 0; padding: 32px 12px; background-color: #F6F4EE; font-family: -apple-system, BlinkMacSystemFont, 'Segoe UI', Roboto, Helvetica, Arial, sans-serif; color: #1C2826; -webkit-font-smoothing: antialiased;">
<table width="100%" cellpadding="0" cellspacing="0" border="0" style="background-color: #F6F4EE;">
    <tr>
        <td align="center">
            <table width="100%" cellpadding="0" cellspacing="0" border="0" style="max-width: 580px; background-color: #FFFFFF; border: 1px solid #EBE6DC; border-radius: 14px; overflow: hidden; margin: 0 auto;">
                <!-- Brand Wordmark -->
                <tr>
                    <td style="padding: 28px 32px 20px; text-align: center; border-bottom: 1px solid #F0ECE4;">
                        <div style="font-family: Georgia, 'Times New Roman', serif; font-size: 22px; font-weight: 700; letter-spacing: 0.14em; color: #143D24; text-transform: uppercase;">
                            NUTRONYX
                        </div>
                    </td>
                </tr>

                <!-- Confirmation Header -->
                <tr>
                    <td style="padding: 28px 32px 18px; text-align: center;">
                        <div style="width: 48px; height: 48px; line-height: 48px; border-radius: 50%; background-color: #E8F5E9; color: #175C31; font-size: 22px; font-weight: 700; margin: 0 auto 14px; text-align: center;">
                            &#10003;
                        </div>
                        <h1 style="margin: 0 0 8px; font-size: 22px; font-weight: 700; color: #14221A; letter-spacing: -0.01em;">
                            Your Order is Confirmed!
                        </h1>
                        <p style="margin: 0; font-size: 13.5px; line-height: 1.6; color: #556459;">
                            Thank you, {$customerName}! Your order has been successfully placed. We'll notify you once it has been shipped.
                        </p>
                    </td>
                </tr>

                <!-- Receipt Card -->
                <tr>
                    <td style="padding: 0 32px 22px;">
                        <table width="100%" cellpadding="0" cellspacing="0" border="0" style="background-color: #FAF9F5; border: 1px solid #E8E2D6; border-radius: 10px;">
                            <tr>
                                <td style="padding: 20px 22px;">
                                    <!-- 2x2 Meta Grid -->
                                    <table width="100%" cellpadding="0" cellspacing="0" border="0" style="margin-bottom: 16px;">
                                        <tr>
                                            <td width="50%" valign="top" style="padding-bottom: 14px; padding-right: 10px;">
                                                <div style="font-size: 10.5px; text-transform: uppercase; letter-spacing: 0.08em; color: #8C988F; margin-bottom: 3px;">Order Number</div>
                                                <div style="font-size: 14px; font-weight: 700; color: #143D24;">#{$orderNumber}</div>
                                            </td>
                                            <td width="50%" valign="top" style="padding-bottom: 14px;">
                                                <div style="font-size: 10.5px; text-transform: uppercase; letter-spacing: 0.08em; color: #8C988F; margin-bottom: 3px;">Payment Method</div>
                                                <div style="font-size: 14px; font-weight: 700; color: #14221A;">{$payMethod}</div>
                                            </td>
                                        </tr>
                                        <tr>
                                            <td width="50%" valign="top" style="padding-right: 10px;">
                                                <div style="font-size: 10.5px; text-transform: uppercase; letter-spacing: 0.08em; color: #8C988F; margin-bottom: 3px;">Payment Status</div>
                                                <div style="font-size: 14px; font-weight: 700; color: {$payStatusColor};">{$payStatusLabel}</div>
                                            </td>
                                            <td width="50%" valign="top">
                                                <div style="font-size: 10.5px; text-transform: uppercase; letter-spacing: 0.08em; color: #8C988F; margin-bottom: 3px;">Estimated Delivery</div>
                                                <div style="font-size: 14px; font-weight: 700; color: #14221A;">{$estDelivery}</div>
                                            </td>
                                        </tr>
                                    </table>

                                    <!-- Delivery Address -->
                                    <div style="border-top: 1px solid #E8E2D6; padding: 14px 0; font-size: 13px; line-height: 1.6; color: #556459;">
                                        <div style="font-size: 13px; font-weight: 700; color: #14221A; margin-bottom: 6px;">Delivery Address</div>
                                        {$addressHtml}
                                    </div>

                                    <!-- Order Items -->
                                    <div style="border-top: 1px solid #E8E2D6; padding: 12px 0;">
                                        <table width="100%" cellpadding="0" cellspacing="0" border="0">
                                            {$itemsHtml}
                                        </table>
                                    </div>

                                    <!-- Total -->
                                    <div style="border-top: 1px solid #E8E2D6; padding-top: 14px;">
                                        <table width="100%" cellpadding="0" cellspacing="0" border="0">
                                            <tr>
                                                <td style="font-size: 14px; font-weight: 700; color: #14221A;">{$totalHeading}</td>
                                                <td style="font-size: 18px; font-weight: 800; color: #175C31; text-align: right;">₹{$totalRupees}</td>
                                            </tr>
                                        </table>
                                    </div>
                                </td>
                            </tr>
                        </table>
                    </td>
                </tr>

                <!-- Action Buttons -->
                <tr>
                    <td style="padding: 0 32px 26px;">
                        <table width="100%" cellpadding="0" cellspacing="0" border="0">
                            <tr>
                                <td width="48%" style="padding-right: 6px;">
                                    <a href="{$trackUrlSafe}" style="display: block; background-color: #143D24; color: #FFFFFF !important; text-decoration: none; text-align: center; padding: 13px 14px; border-radius: 8px; font-size: 12px; font-weight: 700; letter-spacing: 0.06em; text-transform: uppercase;">
                                        Track Your Order
                                    </a>
                                </td>
                                <td width="48%" style="padding-left: 6px;">
                                    <a href="{$shopUrlSafe}" style="display: block; background-color: #FFFFFF; color: #14221A !important; text-decoration: none; text-align: center; padding: 12px 14px; border-radius: 8px; border: 1px solid #DDD6C9; font-size: 12px; font-weight: 700; letter-spacing: 0.06em; text-transform: uppercase;">
                                        Continue Shopping
                                    </a>
                                </td>
                            </tr>
                        </table>
                    </td>
                </tr>

                <!-- Support Footer -->
                <tr>
                    <td style="padding: 20px 32px 26px; border-top: 1px solid #EBE6DC; text-align: center; background-color: #FFFFFF;">
                        <div style="font-size: 13px; font-weight: 700; color: #14221A; margin-bottom: 4px;">Need help with your order?</div>
                        <div style="font-size: 12.5px; color: #6B7280; margin-bottom: 4px;">For any questions regarding your order, we're here to help.</div>
                        <a href="mailto:support@nutronyx.in" style="font-size: 13px; font-weight: 600; color: #175C31; text-decoration: none;">support@nutronyx.in</a>
                    </td>
                </tr>
            </table>
        </td>
    </tr>
</table>
</body>
</html>
HTML;

        $plain = <<<TXT
NUTRONYX — ORDER CONFIRMED
==================================================
Thank you, {$customerName}! Your order has been successfully placed.

Order Number:       #{$orderNumber}
Payment Method:     {$payMethod}
Payment Status:     {$payStatusLabel}
Estimated Delivery: {$estDelivery}

Delivery Address:
{$customerName}
{$addr1} {$addr2}
{$city}, {$state} - {$pincode}

Items:
{$itemsPlain}
{$totalHeading}: Rs. {$totalRupees}

Track Your Order:
{$trackUrl}

Need help? Email us at support@nutronyx.in
TXT;

        return self::sendEmail($subject, $html, $plain, self::FROM_EMAIL, $rawEmail);
    }

    /**
     * 1. Alert: Customer Placed a New Order
     */
    public static function notifyOrderPlaced(array $order, array $items = []): bool
    {
        $orderNumber = htmlspecialchars((string)($order['order_number'] ?? 'N/A'), ENT_QUOTES, 'UTF-8');
        $customerName = htmlspecialchars((string)($order['shipping_name'] ?? $order['customer_name'] ?? 'Valued Customer'), ENT_QUOTES, 'UTF-8');
        $phone = htmlspecialchars((string)($order['shipping_phone'] ?? $order['customer_phone'] ?? 'N/A'), ENT_QUOTES, 'UTF-8');
        $rawEmail = (string)($order['customer_email'] ?? $order['email'] ?? '');
        $email = !empty($rawEmail) ? htmlspecialchars($rawEmail, ENT_QUOTES, 'UTF-8') : '<span style="color:#9CA3AF; font-style:italic;">Not provided</span>';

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

        $rawNotes = trim((string)($order['customer_notes'] ?? ''));
        $rawCoupon = trim((string)($order['coupon_code'] ?? ''));

        if (empty($items) && !empty($order['items'])) {
            $items = $order['items'];
        }

        // Build items table rows
        $itemsHtml = '';
        $itemsPlain = '';
        foreach ($items as $it) {
            $title = htmlspecialchars((string)($it['title'] ?? 'Item'), ENT_QUOTES, 'UTF-8');
            $qty = (int)($it['quantity'] ?? $it['qty'] ?? 1);
            $unitP = isset($it['unit_price_amount']) ? ($it['unit_price_amount'] / 100) : (float)($it['unit_price'] ?? 0);
            $lineTot = isset($it['line_total']) ? ($it['line_total'] / 100) : ($unitP * $qty);

            $itemsHtml .= "<tr style='border-bottom: 1px solid #F0ECE4;'>
                <td style='padding: 11px 14px; font-size: 13.5px; color: #1F2937;'><strong>{$title}</strong></td>
                <td style='padding: 11px 14px; text-align: center; font-size: 13.5px; color: #374151;'>{$qty}</td>
                <td style='padding: 11px 14px; text-align: right; font-size: 13.5px; color: #374151;'>₹" . number_format($unitP, 2) . "</td>
                <td style='padding: 11px 14px; text-align: right; font-size: 13.5px; font-weight: 700; color: #143D24;'>₹" . number_format($lineTot, 2) . "</td>
            </tr>";

            $itemsPlain .= "- {$title} x {$qty} @ ₹" . number_format($unitP, 2) . " = ₹" . number_format($lineTot, 2) . "\n";
        }

        $subject = "[New Order #{$orderNumber}] Rs. {$totalRupees} placed by {$customerName}";

        // Optional rows for notes and coupon
        $couponRow = '';
        if ($rawCoupon !== '' && strtoupper($rawCoupon) !== 'NONE') {
            $couponSafe = htmlspecialchars($rawCoupon, ENT_QUOTES, 'UTF-8');
            $couponRow = "<tr><th style='width: 140px; text-align: left; padding: 11px 15px; font-size: 11px; font-weight: 700; text-transform: uppercase; letter-spacing: 0.07em; color: #64748B; background: #FAF9F6; border-bottom: 1px solid #EDE8DF;'>Coupon Applied</th><td style='padding: 11px 15px; font-size: 13.5px; color: #15803D; font-weight: 700; border-bottom: 1px solid #EDE8DF;'><span style='background:#DCFCE7; padding:3px 9px; border-radius:6px; border:1px solid #BBF7D0;'>{$couponSafe}</span></td></tr>";
        }

        $notesBlock = '';
        if ($rawNotes !== '' && strtolower($rawNotes) !== 'none') {
            $notesSafe = nl2br(htmlspecialchars($rawNotes, ENT_QUOTES, 'UTF-8'));
            $notesBlock = "<div style='margin-top: 18px; padding: 15px 18px; background: #FAF9F5; border: 1px solid #EAE5D9; border-left: 4px solid #143D24; border-radius: 0 10px 10px 0;'><div style='font-size: 11px; font-weight: 700; text-transform: uppercase; letter-spacing: 0.08em; color: #143D24; margin-bottom: 5px;'>Delivery Notes</div><div style='font-size: 13.5px; color: #2D3748;'>{$notesSafe}</div></div>";
        }

        $trackUrlSafe = htmlspecialchars(self::getTrackOrderUrl((string)($order['order_number'] ?? ''), (string)($order['shipping_phone'] ?? $order['customer_phone'] ?? '')), ENT_QUOTES, 'UTF-8');

        $contentHtml = <<<HTML
        <h2 style="margin: 0 0 16px; font-family: Georgia, 'Playfair Display', serif; font-size: 20px; font-weight: 700; color: #14221A; line-height: 1.35;">
            Order #{$orderNumber} Placed Successfully
        </h2>

        <!-- Order Summary Card Table -->
        <table width="100%" cellpadding="0" cellspacing="0" border="0" style="border: 1px solid #EDE8DF; border-radius: 12px; overflow: hidden; margin-bottom: 22px; background: #FFFFFF;">
            <tr>
                <th style="width: 140px; text-align: left; padding: 11px 15px; font-size: 11px; font-weight: 700; text-transform: uppercase; letter-spacing: 0.07em; color: #64748B; background: #FAF9F6; border-bottom: 1px solid #EDE8DF;">Order Number</th>
                <td style="padding: 11px 15px; font-size: 15px; font-weight: 700; color: #143D24; border-bottom: 1px solid #EDE8DF;">#{$orderNumber}</td>
            </tr>
            <tr>
                <th style="text-align: left; padding: 11px 15px; font-size: 11px; font-weight: 700; text-transform: uppercase; letter-spacing: 0.07em; color: #64748B; background: #FAF9F6; border-bottom: 1px solid #EDE8DF;">Grand Total</th>
                <td style="padding: 11px 15px; font-size: 16px; font-weight: 700; color: #166534; border-bottom: 1px solid #EDE8DF;">₹{$totalRupees}</td>
            </tr>
            <tr>
                <th style="text-align: left; padding: 11px 15px; font-size: 11px; font-weight: 700; text-transform: uppercase; letter-spacing: 0.07em; color: #64748B; background: #FAF9F6; border-bottom: 1px solid #EDE8DF;">Payment</th>
                <td style="padding: 11px 15px; font-size: 13.5px; color: #1F2937; border-bottom: 1px solid #EDE8DF;"><strong>{$payMethod}</strong> &bull; {$payStatus}</td>
            </tr>
            <tr>
                <th style="text-align: left; padding: 11px 15px; font-size: 11px; font-weight: 700; text-transform: uppercase; letter-spacing: 0.07em; color: #64748B; background: #FAF9F6; border-bottom: 1px solid #EDE8DF;">Customer</th>
                <td style="padding: 11px 15px; font-size: 13.5px; font-weight: 600; color: #111827; border-bottom: 1px solid #EDE8DF;">{$customerName}</td>
            </tr>
            <tr>
                <th style="text-align: left; padding: 11px 15px; font-size: 11px; font-weight: 700; text-transform: uppercase; letter-spacing: 0.07em; color: #64748B; background: #FAF9F6; border-bottom: 1px solid #EDE8DF;">Phone</th>
                <td style="padding: 11px 15px; font-size: 13.5px; border-bottom: 1px solid #EDE8DF;"><a href="tel:{$phone}" style="color: #143D24; font-weight: 600; text-decoration: none;">{$phone}</a></td>
            </tr>
            <tr>
                <th style="text-align: left; padding: 11px 15px; font-size: 11px; font-weight: 700; text-transform: uppercase; letter-spacing: 0.07em; color: #64748B; background: #FAF9F6; border-bottom: 1px solid #EDE8DF;">Email</th>
                <td style="padding: 11px 15px; font-size: 13.5px; border-bottom: 1px solid #EDE8DF;">{$email}</td>
            </tr>
            {$couponRow}
            <tr>
                <th style="text-align: left; padding: 11px 15px; font-size: 11px; font-weight: 700; text-transform: uppercase; letter-spacing: 0.07em; color: #64748B; background: #FAF9F6;">Delivery Address</th>
                <td style="padding: 11px 15px; font-size: 13.5px; line-height: 1.5; color: #374151;">{$fullAddress}</td>
            </tr>
        </table>

        {$notesBlock}

        <div style="font-size: 11.5px; font-weight: 700; color: #143D24; text-transform: uppercase; letter-spacing: 0.09em; margin: 24px 0 8px;">
            Order Items Breakdown:
        </div>

        <table width="100%" cellpadding="0" cellspacing="0" border="0" style="border: 1px solid #EDE8DF; border-radius: 12px; overflow: hidden; margin-bottom: 24px;">
            <thead>
                <tr style="background-color: #F8F6F0;">
                    <th style="text-align: left; padding: 10px 14px; font-size: 11px; text-transform: uppercase; letter-spacing: 0.06em; color: #143D24; border-bottom: 2px solid #E5DFD5;">Product / Variant</th>
                    <th style="text-align: center; width: 50px; padding: 10px 14px; font-size: 11px; text-transform: uppercase; letter-spacing: 0.06em; color: #143D24; border-bottom: 2px solid #E5DFD5;">Qty</th>
                    <th style="text-align: right; width: 85px; padding: 10px 14px; font-size: 11px; text-transform: uppercase; letter-spacing: 0.06em; color: #143D24; border-bottom: 2px solid #E5DFD5;">Unit</th>
                    <th style="text-align: right; width: 95px; padding: 10px 14px; font-size: 11px; text-transform: uppercase; letter-spacing: 0.06em; color: #143D24; border-bottom: 2px solid #E5DFD5;">Total</th>
                </tr>
            </thead>
            <tbody>
                {$itemsHtml}
            </tbody>
        </table>

        <div style="text-align: center; margin: 26px 0 8px;">
            <a href="https://nutronyx.in/admin/order-detail.php?id={$orderNumber}" style="display: inline-block; background-color: #143D24; color: #FFFFFF !important; text-decoration: none; padding: 13px 26px; border-radius: 50px; font-weight: 600; font-size: 13px; letter-spacing: 0.03em; margin: 4px;">
                View Order in Admin Core &rarr;
            </a>
            <a href="{$trackUrlSafe}" style="display: inline-block; background-color: #FFFFFF; color: #143D24 !important; text-decoration: none; padding: 12px 26px; border-radius: 50px; border: 1px solid #143D24; font-weight: 600; font-size: 13px; letter-spacing: 0.03em; margin: 4px;">
                Track Order Status
            </a>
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
Email:           {$rawEmail}
Delivery Address:
{$fullAddress}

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
        $customerName = htmlspecialchars((string)($order['shipping_name'] ?? $order['customer_name'] ?? 'Valued Customer'), ENT_QUOTES, 'UTF-8');
        $phone = htmlspecialchars((string)($order['shipping_phone'] ?? $order['customer_phone'] ?? 'N/A'), ENT_QUOTES, 'UTF-8');

        $totalPaise = (int)($order['grand_total_amount'] ?? 0);
        $totalRupees = number_format($totalPaise / 100, 2);
        $gatewaySafe = htmlspecialchars($gateway, ENT_QUOTES, 'UTF-8');
        $refSafe = htmlspecialchars($paymentRef ?: 'Verified', ENT_QUOTES, 'UTF-8');

        $subject = "[Payment Received] Rs. {$totalRupees} confirmed for Order #{$orderNumber}";


        $contentHtml = <<<HTML
        <h2 style="margin: 0 0 16px; font-family: Georgia, 'Playfair Display', serif; font-size: 20px; font-weight: 700; color: #14221A; line-height: 1.35;">
            Payment Confirmed for Order #{$orderNumber}
        </h2>

        <table width="100%" cellpadding="0" cellspacing="0" border="0" style="border: 1px solid #EDE8DF; border-radius: 12px; overflow: hidden; margin-bottom: 24px; background: #FFFFFF;">
            <tr>
                <th style="width: 140px; text-align: left; padding: 11px 15px; font-size: 11px; font-weight: 700; text-transform: uppercase; letter-spacing: 0.07em; color: #64748B; background: #FAF9F6; border-bottom: 1px solid #EDE8DF;">Order Number</th>
                <td style="padding: 11px 15px; font-size: 15px; font-weight: 700; color: #143D24; border-bottom: 1px solid #EDE8DF;">#{$orderNumber}</td>
            </tr>
            <tr>
                <th style="text-align: left; padding: 11px 15px; font-size: 11px; font-weight: 700; text-transform: uppercase; letter-spacing: 0.07em; color: #64748B; background: #FAF9F6; border-bottom: 1px solid #EDE8DF;">Amount Received</th>
                <td style="padding: 11px 15px; font-size: 16px; font-weight: 700; color: #166534; border-bottom: 1px solid #EDE8DF;">₹{$totalRupees} (PAID)</td>
            </tr>
            <tr>
                <th style="text-align: left; padding: 11px 15px; font-size: 11px; font-weight: 700; text-transform: uppercase; letter-spacing: 0.07em; color: #64748B; background: #FAF9F6; border-bottom: 1px solid #EDE8DF;">Payment Gateway</th>
                <td style="padding: 11px 15px; font-size: 13.5px; color: #1F2937; border-bottom: 1px solid #EDE8DF;">{$gatewaySafe}</td>
            </tr>
            <tr>
                <th style="text-align: left; padding: 11px 15px; font-size: 11px; font-weight: 700; text-transform: uppercase; letter-spacing: 0.07em; color: #64748B; background: #FAF9F6; border-bottom: 1px solid #EDE8DF;">Transaction ID</th>
                <td style="padding: 11px 15px; font-size: 13.5px; font-family: monospace; color: #374151; border-bottom: 1px solid #EDE8DF;"><code>{$refSafe}</code></td>
            </tr>
            <tr>
                <th style="text-align: left; padding: 11px 15px; font-size: 11px; font-weight: 700; text-transform: uppercase; letter-spacing: 0.07em; color: #64748B; background: #FAF9F6; border-bottom: 1px solid #EDE8DF;">Customer</th>
                <td style="padding: 11px 15px; font-size: 13.5px; font-weight: 600; color: #111827; border-bottom: 1px solid #EDE8DF;">{$customerName}</td>
            </tr>
            <tr>
                <th style="text-align: left; padding: 11px 15px; font-size: 11px; font-weight: 700; text-transform: uppercase; letter-spacing: 0.07em; color: #64748B; background: #FAF9F6; border-bottom: 1px solid #EDE8DF;">Phone</th>
                <td style="padding: 11px 15px; font-size: 13.5px; border-bottom: 1px solid #EDE8DF;"><a href="tel:{$phone}" style="color: #143D24; font-weight: 600; text-decoration: none;">{$phone}</a></td>
            </tr>
            <tr>
                <th style="text-align: left; padding: 11px 15px; font-size: 11px; font-weight: 700; text-transform: uppercase; letter-spacing: 0.07em; color: #64748B; background: #FAF9F6;">Fulfillment</th>
                <td style="padding: 11px 15px; font-size: 13px; color: #15803D; font-weight: 600;">Auto-registered with Ekart Logistics for dispatch</td>
            </tr>
        </table>

        <div style="text-align: center; margin: 26px 0 8px;">
            <a href="https://nutronyx.in/admin/order-detail.php?id={$orderNumber}" style="display: inline-block; background-color: #143D24; color: #FFFFFF !important; text-decoration: none; padding: 13px 32px; border-radius: 50px; font-weight: 600; font-size: 13.5px; letter-spacing: 0.03em; box-shadow: 0 4px 14px rgba(20, 61, 36, 0.2);">
                Open Order Details &rarr;
            </a>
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
        
        $rawTitle = trim((string)($reviewData['title'] ?? ''));
        $rawComment = trim((string)($reviewData['comment'] ?? ''));
        $comment = nl2br(htmlspecialchars($rawComment, ENT_QUOTES, 'UTF-8'));
        $product = htmlspecialchars($productTitle ?: (string)($reviewData['product_id'] ?? 'ABC+ Botanical Powder'), ENT_QUOTES, 'UTF-8');

        $rawEmail = trim((string)($reviewData['customer_email'] ?? ''));
        $rawPhone = trim((string)($reviewData['customer_phone'] ?? ''));
        $email = !empty($rawEmail) ? htmlspecialchars($rawEmail, ENT_QUOTES, 'UTF-8') : '<span style="color:#9CA3AF; font-style:italic;">Not provided</span>';
        $phone = !empty($rawPhone) ? htmlspecialchars($rawPhone, ENT_QUOTES, 'UTF-8') : '<span style="color:#9CA3AF; font-style:italic;">Not provided</span>';

        $subject = "[New {$rating}-Star Review] {$customerName} reviewed {$product}";

        // Review title row (omit cleanly if empty or just quotes)
        $titleRow = '';
        if ($rawTitle !== '' && $rawTitle !== '""') {
            $cleanTitle = htmlspecialchars($rawTitle, ENT_QUOTES, 'UTF-8');
            $titleRow = "<tr>
                <th style='width: 140px; text-align: left; padding: 11px 15px; font-size: 11px; font-weight: 700; text-transform: uppercase; letter-spacing: 0.07em; color: #64748B; background: #FAF9F6; border-bottom: 1px solid #EDE8DF;'>Review Title</th>
                <td style='padding: 11px 15px; font-size: 13.5px; font-weight: 600; color: #111827; border-bottom: 1px solid #EDE8DF;'>“{$cleanTitle}”</td>
            </tr>";
        }


        $contentHtml = <<<HTML
        <h2 style="margin: 0 0 16px; font-family: Georgia, 'Playfair Display', serif; font-size: 20px; font-weight: 700; color: #14221A; line-height: 1.35;">
            New Product Review Awaiting Moderation
        </h2>

        <!-- Details Card Table -->
        <table width="100%" cellpadding="0" cellspacing="0" border="0" style="border: 1px solid #EDE8DF; border-radius: 12px; overflow: hidden; margin-bottom: 22px; background: #FFFFFF;">
            <tr>
                <th style="width: 140px; text-align: left; padding: 11px 15px; font-size: 11px; font-weight: 700; text-transform: uppercase; letter-spacing: 0.07em; color: #64748B; background: #FAF9F6; border-bottom: 1px solid #EDE8DF;">Rating Score</th>
                <td style="padding: 11px 15px; border-bottom: 1px solid #EDE8DF;">
                    <span style="color: #F59E0B; font-size: 17px; letter-spacing: 2px;">{$stars}</span>
                    <span style="display: inline-block; margin-left: 8px; padding: 2px 9px; border-radius: 12px; background-color: #FEF3C7; color: #92400E; font-size: 12px; font-weight: 700; border: 1px solid #FDE68A;">{$rating}.0 / 5</span>
                </td>
            </tr>
            <tr>
                <th style="text-align: left; padding: 11px 15px; font-size: 11px; font-weight: 700; text-transform: uppercase; letter-spacing: 0.07em; color: #64748B; background: #FAF9F6; border-bottom: 1px solid #EDE8DF;">Product</th>
                <td style="padding: 11px 15px; font-size: 14px; font-weight: 700; color: #143D24; border-bottom: 1px solid #EDE8DF;">{$product}</td>
            </tr>
            {$titleRow}
            <tr>
                <th style="text-align: left; padding: 11px 15px; font-size: 11px; font-weight: 700; text-transform: uppercase; letter-spacing: 0.07em; color: #64748B; background: #FAF9F6; border-bottom: 1px solid #EDE8DF;">Customer</th>
                <td style="padding: 11px 15px; font-size: 13.5px; font-weight: 600; color: #111827; border-bottom: 1px solid #EDE8DF;">{$customerName}</td>
            </tr>
            <tr>
                <th style="text-align: left; padding: 11px 15px; font-size: 11px; font-weight: 700; text-transform: uppercase; letter-spacing: 0.07em; color: #64748B; background: #FAF9F6; border-bottom: 1px solid #EDE8DF;">Email</th>
                <td style="padding: 11px 15px; font-size: 13.5px; border-bottom: 1px solid #EDE8DF;">{$email}</td>
            </tr>
            <tr>
                <th style="text-align: left; padding: 11px 15px; font-size: 11px; font-weight: 700; text-transform: uppercase; letter-spacing: 0.07em; color: #64748B; background: #FAF9F6; border-bottom: 1px solid #EDE8DF;">Phone</th>
                <td style="padding: 11px 15px; font-size: 13.5px; border-bottom: 1px solid #EDE8DF;">{$phone}</td>
            </tr>
            <tr>
                <th style="text-align: left; padding: 11px 15px; font-size: 11px; font-weight: 700; text-transform: uppercase; letter-spacing: 0.07em; color: #64748B; background: #FAF9F6;">Review Status</th>
                <td style="padding: 11px 15px;">
                    <span style="display: inline-block; padding: 3px 11px; border-radius: 12px; background: #FEF3C7; color: #92400E; font-size: 11px; font-weight: 700; letter-spacing: 0.06em; border: 1px solid #FDE68A;">PENDING APPROVAL</span>
                </td>
            </tr>
        </table>

        <!-- Elegant Quotation Box -->
        <div style="margin: 22px 0 26px; padding: 18px 22px; background: #FAF9F5; border: 1px solid #EAE5D9; border-left: 4px solid #143D24; border-radius: 0 12px 12px 0;">
            <div style="font-size: 11px; font-weight: 700; text-transform: uppercase; letter-spacing: 0.09em; color: #143D24; margin-bottom: 8px;">
                Customer Feedback:
            </div>
            <div style="font-size: 14.5px; line-height: 1.65; color: #1C2E24; font-style: italic;">
                “{$comment}”
            </div>
        </div>

        <div style="text-align: center; margin: 26px 0 8px;">
            <a href="https://nutronyx.in/admin/reviews.php" style="display: inline-block; background-color: #143D24; color: #FFFFFF !important; text-decoration: none; padding: 13px 32px; border-radius: 50px; font-weight: 600; font-size: 13.5px; letter-spacing: 0.03em; box-shadow: 0 4px 14px rgba(20, 61, 36, 0.2);">
                Moderate Review in Admin &rarr;
            </a>
        </div>
HTML;

        $plain = <<<TXT
==================================================
NUTRONYX — NEW CUSTOMER REVIEW ALERT
==================================================
Rating:       {$rating}/5 ({$stars})
Product:      {$product}
Title:        {$rawTitle}
Customer:     {$customerName}
Email:        {$rawEmail}
Phone:        {$rawPhone}

FEEDBACK:
{$rawComment}

Moderate reviews in Admin: https://nutronyx.in/admin/reviews.php
Dispatched to support@nutronyx.in
TXT;

        $html = self::wrapHtml("CUSTOMER REVIEW: {$rating} STARS", 'amber', "New Product Review", $contentHtml);
        $replyTo = (!empty($reviewData['customer_email']) && filter_var($reviewData['customer_email'], FILTER_VALIDATE_EMAIL)) 
            ? (string)$reviewData['customer_email'] 
            : self::FROM_EMAIL;

        return self::sendEmail($subject, $html, $plain, $replyTo);
    }

    /**
     * 3b. Customer Review Thank-You Confirmation Email
     */
    public static function sendCustomerReviewConfirmation(array $reviewData, ?string $productTitle = null): bool
    {
        $rawEmail = trim((string)($reviewData['customer_email'] ?? ''));
        if ($rawEmail === '' || !filter_var($rawEmail, FILTER_VALIDATE_EMAIL)) {
            return false;
        }
        $customerName = htmlspecialchars(trim((string)($reviewData['customer_name'] ?? 'Valued Customer')), ENT_QUOTES, 'UTF-8');
        $product = htmlspecialchars($productTitle ?: (string)($reviewData['product_id'] ?? 'Nutronyx Botanical Powder'), ENT_QUOTES, 'UTF-8');
        $rating = max(1, min(5, (int)($reviewData['rating'] ?? 5)));
        $stars = str_repeat('★', $rating) . str_repeat('☆', 5 - $rating);

        $subject = "Thank you for reviewing {$product} - Nutronyx";
        $contentHtml = <<<HTML
        <h2 style="margin: 0 0 12px; font-family: Georgia, 'Playfair Display', serif; font-size: 21px; font-weight: 700; color: #14221A;">
            Thank You for Sharing Your Experience, {$customerName}
        </h2>
        <p style="margin: 0 0 18px; font-size: 14px; line-height: 1.65; color: #3D4F44;">
            We appreciate your <strong>{$rating}/5 ({$stars})</strong> review for <strong>{$product}</strong>. Our wellness team is reviewing your feedback and it will appear on our storefront shortly.
        </p>
        <div style="text-align: center; margin: 24px 0 8px;">
            <a href="https://nutronyx.in/shop" style="display: inline-block; background-color: #143D24; color: #FFFFFF !important; text-decoration: none; padding: 13px 30px; border-radius: 50px; font-weight: 600; font-size: 13.5px;">
                Explore Nutronyx Shop &rarr;
            </a>
        </div>
HTML;
        $plain = "Thank you for your {$rating}/5 review for {$product}, {$customerName}! Visit https://nutronyx.in/shop";
        $html = self::wrapHtml("REVIEW RECEIVED", 'green', "Thank You for Your Review", $contentHtml);
        return self::sendEmail($subject, $html, $plain, self::FROM_EMAIL, $rawEmail);
    }

    /**
     * 4. Alert: Contact Form Submission
     */
    public static function notifyContactInquiry(array $inquiry): bool
    {
        $name = htmlspecialchars((string)($inquiry['name'] ?? 'Visitor'), ENT_QUOTES, 'UTF-8');
        $rawEmail = (string)($inquiry['email'] ?? '');
        $email = !empty($rawEmail) ? htmlspecialchars($rawEmail, ENT_QUOTES, 'UTF-8') : '<span style="color:#9CA3AF; font-style:italic;">Not provided</span>';
        $phone = htmlspecialchars((string)($inquiry['phone'] ?? 'Not provided'), ENT_QUOTES, 'UTF-8');
        $category = htmlspecialchars((string)($inquiry['category'] ?? 'General Inquiry'), ENT_QUOTES, 'UTF-8');
        $rawMessage = (string)($inquiry['message'] ?? '');
        $messageHtml = nl2br(htmlspecialchars($rawMessage, ENT_QUOTES, 'UTF-8'));
        $id = htmlspecialchars((string)($inquiry['id'] ?? ''), ENT_QUOTES, 'UTF-8');

        $subject = "[Contact Enquiry] – {$category} – {$name}";
        $receivedOn = date('d F Y, h:i A') . ' IST';

        $html = <<<HTML
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<title>{$subject}</title>
</head>
<body style="margin: 0; padding: 24px 12px; background-color: #F6F4EE; font-family: -apple-system, BlinkMacSystemFont, 'Segoe UI', Roboto, Helvetica, Arial, sans-serif; color: #1F2937;">
<table width="100%" cellpadding="0" cellspacing="0" border="0" style="max-width: 640px; margin: 0 auto; background-color: #FFFFFF; border-radius: 12px; border: 1px solid #E5E7EB; overflow: hidden;">
    <tr>
        <td style="background-color: #143D24; padding: 24px 28px; text-align: left;">
            <div style="font-size: 11px; font-weight: 700; text-transform: uppercase; letter-spacing: 0.12em; color: #C5A059; margin-bottom: 4px;">
                CUSTOMER SUPPORT
            </div>
            <div style="font-size: 24px; font-weight: 800; letter-spacing: 0.04em; color: #FFFFFF; line-height: 1.2;">
                NUTRONYX
            </div>
            <div style="font-size: 13px; color: #D1E7DD; margin-top: 4px;">
                Daily wellness made easy
            </div>
        </td>
    </tr>
    <tr>
        <td style="padding: 28px 28px 22px;">
            <div style="font-size: 12px; font-weight: 600; text-transform: uppercase; letter-spacing: 0.08em; color: #6B7280; margin-bottom: 8px;">
                CONTACT ENQUIRY
            </div>
            <h2 style="margin: 0 0 10px; font-size: 21px; font-weight: 700; color: #111827; line-height: 1.3;">
                New Customer Enquiry Received
            </h2>
            <p style="margin: 0 0 20px; font-size: 14px; color: #374151; line-height: 1.6;">
                A customer has submitted an enquiry through the NUTRONYX website. Please find the details below.
            </p>

            <table width="100%" cellpadding="0" cellspacing="0" border="0" style="margin-bottom: 20px; border-collapse: collapse;">
                <tr>
                    <td style="width: 170px; padding: 10px 0; font-size: 13px; color: #6B7280; border-bottom: 1px solid #F3F4F6;">Enquiry ID</td>
                    <td style="padding: 10px 0; font-size: 14px; font-weight: 500; color: #111827; border-bottom: 1px solid #F3F4F6;">{$id}</td>
                </tr>
                <tr>
                    <td style="padding: 10px 0; font-size: 13px; color: #6B7280; border-bottom: 1px solid #F3F4F6;">Full Name</td>
                    <td style="padding: 10px 0; font-size: 14px; font-weight: 500; color: #111827; border-bottom: 1px solid #F3F4F6;">{$name}</td>
                </tr>
                <tr>
                    <td style="padding: 10px 0; font-size: 13px; color: #6B7280; border-bottom: 1px solid #F3F4F6;">Email Address</td>
                    <td style="padding: 10px 0; font-size: 14px; color: #111827; border-bottom: 1px solid #F3F4F6;"><a href="mailto:{$rawEmail}" style="color: #111827; text-decoration: none;">{$email}</a></td>
                </tr>
                <tr>
                    <td style="padding: 10px 0; font-size: 13px; color: #6B7280; border-bottom: 1px solid #F3F4F6;">Mobile Number</td>
                    <td style="padding: 10px 0; font-size: 14px; color: #111827; border-bottom: 1px solid #F3F4F6;"><a href="tel:{$phone}" style="color: #111827; text-decoration: none;">{$phone}</a></td>
                </tr>
                <tr>
                    <td style="padding: 10px 0; font-size: 13px; color: #6B7280; border-bottom: 1px solid #F3F4F6;">Subject</td>
                    <td style="padding: 10px 0; font-size: 14px; color: #111827; border-bottom: 1px solid #F3F4F6;">{$category}</td>
                </tr>
                <tr>
                    <td style="padding: 10px 0; font-size: 13px; color: #6B7280; border-bottom: 1px solid #F3F4F6;">Received On</td>
                    <td style="padding: 10px 0; font-size: 14px; color: #111827; border-bottom: 1px solid #F3F4F6;">{$receivedOn}</td>
                </tr>
            </table>

            <div style="background-color: #FAF9F6; border-radius: 10px; padding: 16px 18px; margin-bottom: 24px;">
                <div style="font-size: 14px; font-weight: 700; color: #111827; margin-bottom: 6px;">Customer Message</div>
                <div style="font-size: 14px; line-height: 1.65; color: #374151;">{$messageHtml}</div>
            </div>

            <div style="text-align: center; margin: 10px 0 6px;">
                <a href="mailto:{$rawEmail}?subject=Re:%20Nutronyx%20Enquiry%20-%20{$category}" style="display: inline-block; background-color: #143D24; color: #FFFFFF !important; text-decoration: none; padding: 13px 28px; border-radius: 999px; font-weight: 700; font-size: 14px;">
                    Reply to Customer &rarr;
                </a>
            </div>
        </td>
    </tr>
    <tr>
        <td style="background-color: #FAF9F6; padding: 20px 28px; border-top: 1px solid #E5E7EB; text-align: center; font-size: 12.5px; color: #6B7280; line-height: 1.65;">
            This is an automated notification generated from the NUTRONYX website.<br>
            <strong style="color: #111827;">NUTRONYX | Customer Support</strong><br>
            <a href="mailto:contact@nutronyx.in" style="color: #374151; text-decoration: none;">contact@nutronyx.in</a><br>
            <a href="https://www.nutronyx.in" style="color: #374151; text-decoration: none;">www.nutronyx.in</a>
        </td>
    </tr>
</table>
</body>
</html>
HTML;

        $plain = <<<TXT
NUTRONYX — CUSTOMER SUPPORT
==================================================
New Customer Enquiry Received

Enquiry ID:    {$inquiry['id']}
Full Name:     {$inquiry['name']}
Email Address: {$inquiry['email']}
Mobile Number: {$inquiry['phone']}
Subject:       {$inquiry['category']}
Received On:   {$receivedOn}

Customer Message:
{$rawMessage}

NUTRONYX | Customer Support
contact@nutronyx.in
www.nutronyx.in
TXT;

        return self::sendEmail($subject, $html, $plain, $inquiry['email'] ?? self::FROM_EMAIL);
    }

    /**
     * 4b. Customer Confirmation Email for Contact & Partnership Inquiries
     */
    public static function sendCustomerInquiryConfirmation(array $inquiry): bool
    {
        $rawEmail = trim((string)($inquiry['email'] ?? ''));
        if ($rawEmail === '' || !filter_var($rawEmail, FILTER_VALIDATE_EMAIL)) {
            return false;
        }

        $isPartner = (strtoupper((string)($inquiry['type'] ?? '')) === 'PARTNERSHIP');
        $name = htmlspecialchars((string)($inquiry['name'] ?? 'there'), ENT_QUOTES, 'UTF-8');
        $company = htmlspecialchars((string)($inquiry['company'] ?? 'Not specified'), ENT_QUOTES, 'UTF-8');
        $category = htmlspecialchars((string)($inquiry['category'] ?? ($isPartner ? 'Partnership' : 'General Inquiry')), ENT_QUOTES, 'UTF-8');
        $id = htmlspecialchars((string)($inquiry['id'] ?? ''), ENT_QUOTES, 'UTF-8');
        $rawMessage = (string)($inquiry['message'] ?? '');
        $messageHtml = nl2br(htmlspecialchars($rawMessage, ENT_QUOTES, 'UTF-8'));
        $receivedOn = date('d F Y, h:i A') . ' IST';

        if ($isPartner) {
            $subject = "Partnership Application Received | NUTRONYX";
            $html = <<<HTML
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<title>{$subject}</title>
</head>
<body style="margin: 0; padding: 24px 12px; background-color: #F6F4EE; font-family: -apple-system, BlinkMacSystemFont, 'Segoe UI', Roboto, Helvetica, Arial, sans-serif; color: #1F2937;">
<table width="100%" cellpadding="0" cellspacing="0" border="0" style="max-width: 640px; margin: 0 auto; background-color: #FFFFFF; border-radius: 12px; border: 1px solid #E5E7EB; overflow: hidden;">
    <tr>
        <td style="background-color: #143D24; padding: 24px 28px; text-align: left;">
            <div style="font-size: 11px; font-weight: 700; text-transform: uppercase; letter-spacing: 0.12em; color: #C5A059; margin-bottom: 4px;">
                BUSINESS &amp; PARTNERSHIPS
            </div>
            <div style="font-size: 24px; font-weight: 800; letter-spacing: 0.04em; color: #FFFFFF; line-height: 1.2;">
                NUTRONYX
            </div>
            <div style="font-size: 13px; color: #D1E7DD; margin-top: 4px;">
                Daily wellness made easy
            </div>
        </td>
    </tr>
    <tr>
        <td style="padding: 28px 28px 24px;">
            <div style="font-size: 12px; font-weight: 700; text-transform: uppercase; letter-spacing: 0.06em; color: #166534; margin-bottom: 8px;">
                &#9711; APPLICATION RECEIVED
            </div>
            <h2 style="margin: 0 0 14px; font-size: 22px; font-weight: 700; color: #111827; line-height: 1.3;">
                Thank You for Your Interest in Partnering with Us!
            </h2>
            <p style="margin: 0 0 12px; font-size: 14.5px; color: #1F2937; line-height: 1.6;">
                Dear {$name},
            </p>
            <p style="margin: 0 0 12px; font-size: 14.5px; color: #374151; line-height: 1.65;">
                Thank you for your interest in partnering with NUTRONYX. We have successfully received your partnership application.
            </p>
            <p style="margin: 0 0 22px; font-size: 14.5px; color: #374151; line-height: 1.65;">
                Our team will carefully review your application and get in touch with you within 24&ndash;48 hours to discuss potential collaboration opportunities.
            </p>

            <table width="100%" cellpadding="0" cellspacing="0" border="0" style="margin-bottom: 20px; border-collapse: collapse;">
                <tr>
                    <td style="width: 175px; padding: 10px 0; font-size: 13px; color: #6B7280; border-bottom: 1px solid #F3F4F6;">Application ID</td>
                    <td style="padding: 10px 0; font-size: 14px; font-weight: 500; color: #111827; border-bottom: 1px solid #F3F4F6;">{$id}</td>
                </tr>
                <tr>
                    <td style="padding: 10px 0; font-size: 13px; color: #6B7280; border-bottom: 1px solid #F3F4F6;">Applicant Name</td>
                    <td style="padding: 10px 0; font-size: 14px; color: #111827; border-bottom: 1px solid #F3F4F6;">{$name}</td>
                </tr>
                <tr>
                    <td style="padding: 10px 0; font-size: 13px; color: #6B7280; border-bottom: 1px solid #F3F4F6;">Company / Brand Name</td>
                    <td style="padding: 10px 0; font-size: 14px; color: #111827; border-bottom: 1px solid #F3F4F6;">{$company}</td>
                </tr>
                <tr>
                    <td style="padding: 10px 0; font-size: 13px; color: #6B7280; border-bottom: 1px solid #F3F4F6;">Partnership Type</td>
                    <td style="padding: 10px 0; font-size: 14px; color: #111827; border-bottom: 1px solid #F3F4F6;">{$category}</td>
                </tr>
                <tr>
                    <td style="padding: 10px 0; font-size: 13px; color: #6B7280; border-bottom: 1px solid #F3F4F6;">Submitted On</td>
                    <td style="padding: 10px 0; font-size: 14px; color: #111827; border-bottom: 1px solid #F3F4F6;">{$receivedOn}</td>
                </tr>
            </table>

            <div style="background-color: #FAF9F6; border-radius: 10px; padding: 16px 18px; margin-bottom: 22px;">
                <div style="font-size: 14px; font-weight: 700; color: #111827; margin-bottom: 6px;">Your Partnership Proposal</div>
                <div style="font-size: 14px; line-height: 1.65; color: #374151;">{$messageHtml}</div>
            </div>

            <p style="margin: 0 0 14px; font-size: 14px; color: #374151; line-height: 1.6;">
                We appreciate your interest in NUTRONYX and look forward to exploring opportunities to grow together.
            </p>
            <p style="margin: 0 0 6px; font-size: 14px; color: #374151;">Warm regards,</p>
            <p style="margin: 0 0 24px; font-size: 14px; font-weight: 700; color: #111827;">Team NUTRONYX</p>

            <div style="text-align: center; margin: 6px 0 4px;">
                <a href="https://nutronyx.in" style="display: inline-block; background-color: #143D24; color: #FFFFFF !important; text-decoration: none; padding: 13px 28px; border-radius: 999px; font-weight: 700; font-size: 14px;">
                    Explore NUTRONYX &rarr;
                </a>
            </div>
        </td>
    </tr>
    <tr>
        <td style="background-color: #FAF9F6; padding: 20px 28px; border-top: 1px solid #E5E7EB; text-align: center; font-size: 12.5px; color: #6B7280; line-height: 1.65;">
            This is an automated acknowledgement of your partnership application.<br>
            <strong style="color: #111827;">NUTRONYX | Business &amp; Partnerships</strong><br>
            <a href="mailto:business@nutronyx.in" style="color: #374151; text-decoration: none;">business@nutronyx.in</a><br>
            <a href="https://www.nutronyx.in" style="color: #374151; text-decoration: none;">www.nutronyx.in</a>
        </td>
    </tr>
</table>
</body>
</html>
HTML;

            $plain = <<<TXT
NUTRONYX — BUSINESS & PARTNERSHIPS
==================================================
Thank You for Your Interest in Partnering with Us!

Dear {$inquiry['name']},

Thank you for your interest in partnering with NUTRONYX. We have successfully received your partnership application.
Our team will carefully review your application and get in touch with you within 24-48 hours to discuss potential collaboration opportunities.

Application ID:       {$inquiry['id']}
Applicant Name:       {$inquiry['name']}
Company / Brand Name: {$inquiry['company']}
Partnership Type:     {$inquiry['category']}
Submitted On:         {$receivedOn}

Your Partnership Proposal:
{$rawMessage}

We appreciate your interest in NUTRONYX and look forward to exploring opportunities to grow together.

Warm regards,
Team NUTRONYX
business@nutronyx.in
www.nutronyx.in
TXT;

            return self::sendEmail($subject, $html, $plain, 'business@nutronyx.in', $rawEmail);
        }

        $subject = "We've Received Your Enquiry | NUTRONYX";
        $badgeLabel = "MESSAGE RECEIVED";
        $headingText = "Thank You for Reaching Out!";
        $greetingBody = "Thank you for contacting NUTRONYX. We have successfully received your enquiry, and our team will review your message and get back to you via email as soon as possible.";

        $html = <<<HTML
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<title>{$subject}</title>
</head>
<body style="margin: 0; padding: 24px 12px; background-color: #F6F4EE; font-family: -apple-system, BlinkMacSystemFont, 'Segoe UI', Roboto, Helvetica, Arial, sans-serif; color: #1F2937;">
<table width="100%" cellpadding="0" cellspacing="0" border="0" style="max-width: 640px; margin: 0 auto; background-color: #FFFFFF; border-radius: 12px; border: 1px solid #E5E7EB; overflow: hidden;">
    <tr>
        <td style="background-color: #143D24; padding: 24px 28px; text-align: left;">
            <div style="font-size: 11px; font-weight: 700; text-transform: uppercase; letter-spacing: 0.12em; color: #C5A059; margin-bottom: 4px;">
                CUSTOMER SUPPORT
            </div>
            <div style="font-size: 24px; font-weight: 800; letter-spacing: 0.04em; color: #FFFFFF; line-height: 1.2;">
                NUTRONYX
            </div>
            <div style="font-size: 13px; color: #D1E7DD; margin-top: 4px;">
                Daily wellness made easy
            </div>
        </td>
    </tr>
    <tr>
        <td style="padding: 28px 28px 24px;">
            <div style="font-size: 12px; font-weight: 700; text-transform: uppercase; letter-spacing: 0.06em; color: #166534; margin-bottom: 8px;">
                &#9711; {$badgeLabel}
            </div>
            <h2 style="margin: 0 0 14px; font-size: 22px; font-weight: 700; color: #111827; line-height: 1.3;">
                {$headingText}
            </h2>
            <p style="margin: 0 0 12px; font-size: 14.5px; color: #1F2937; line-height: 1.6;">
                Dear {$name},
            </p>
            <p style="margin: 0 0 22px; font-size: 14.5px; color: #374151; line-height: 1.65;">
                {$greetingBody}
            </p>

            <table width="100%" cellpadding="0" cellspacing="0" border="0" style="margin-bottom: 20px; border-collapse: collapse;">
                <tr>
                    <td style="width: 170px; padding: 10px 0; font-size: 13px; color: #6B7280; border-bottom: 1px solid #F3F4F6;">Reference ID</td>
                    <td style="padding: 10px 0; font-size: 14px; font-weight: 500; color: #111827; border-bottom: 1px solid #F3F4F6;">{$id}</td>
                </tr>
                <tr>
                    <td style="padding: 10px 0; font-size: 13px; color: #6B7280; border-bottom: 1px solid #F3F4F6;">Subject</td>
                    <td style="padding: 10px 0; font-size: 14px; color: #111827; border-bottom: 1px solid #F3F4F6;">{$category}</td>
                </tr>
                <tr>
                    <td style="padding: 10px 0; font-size: 13px; color: #6B7280; border-bottom: 1px solid #F3F4F6;">Received On</td>
                    <td style="padding: 10px 0; font-size: 14px; color: #111827; border-bottom: 1px solid #F3F4F6;">{$receivedOn}</td>
                </tr>
            </table>

            <div style="background-color: #FAF9F6; border-radius: 10px; padding: 16px 18px; margin-bottom: 22px;">
                <div style="font-size: 14px; font-weight: 700; color: #111827; margin-bottom: 6px;">Your Submitted Message</div>
                <div style="font-size: 14px; line-height: 1.65; color: #374151;">{$messageHtml}</div>
            </div>

            <p style="margin: 0 0 14px; font-size: 14px; color: #374151; line-height: 1.6;">
                We appreciate your interest in NUTRONYX and look forward to assisting you.
            </p>
            <p style="margin: 0 0 6px; font-size: 14px; color: #374151;">Warm regards,</p>
            <p style="margin: 0 0 24px; font-size: 14px; font-weight: 700; color: #111827;">Team NUTRONYX</p>

            <div style="text-align: center; margin: 6px 0 4px;">
                <a href="https://nutronyx.in/shop" style="display: inline-block; background-color: #143D24; color: #FFFFFF !important; text-decoration: none; padding: 13px 28px; border-radius: 999px; font-weight: 700; font-size: 14px;">
                    Explore Our Products &rarr;
                </a>
            </div>
        </td>
    </tr>
    <tr>
        <td style="background-color: #FAF9F6; padding: 20px 28px; border-top: 1px solid #E5E7EB; text-align: center; font-size: 12.5px; color: #6B7280; line-height: 1.65;">
            <strong style="color: #111827;">NUTRONYX | Customer Support</strong><br>
            <a href="mailto:contact@nutronyx.in" style="color: #374151; text-decoration: none;">contact@nutronyx.in</a><br>
            <a href="https://www.nutronyx.in" style="color: #374151; text-decoration: none;">www.nutronyx.in</a><br>
            This is an automated acknowledgement of your enquiry.
        </td>
    </tr>
</table>
</body>
</html>
HTML;

        $plain = <<<TXT
NUTRONYX — CUSTOMER SUPPORT
==================================================
{$headingText}

Dear {$inquiry['name']},

{$greetingBody}

Reference ID: {$inquiry['id']}
Subject:      {$inquiry['category']}
Received On:  {$receivedOn}

Your Submitted Message:
{$rawMessage}

We appreciate your interest in NUTRONYX and look forward to assisting you.

Warm regards,
Team NUTRONYX
contact@nutronyx.in
www.nutronyx.in
TXT;

        return self::sendEmail($subject, $html, $plain, 'contact@nutronyx.in', $rawEmail);
    }

    /**
     * 5. Alert: Partnership Application Submitted
     */
    public static function notifyPartnershipApplication(array $inquiry): bool
    {
        $name = htmlspecialchars((string)($inquiry['name'] ?? 'Partner Applicant'), ENT_QUOTES, 'UTF-8');
        $rawEmail = (string)($inquiry['email'] ?? '');
        $email = !empty($rawEmail) ? htmlspecialchars($rawEmail, ENT_QUOTES, 'UTF-8') : '<span style="color:#9CA3AF; font-style:italic;">Not provided</span>';
        $phone = htmlspecialchars((string)($inquiry['phone'] ?? 'Not provided'), ENT_QUOTES, 'UTF-8');
        $company = htmlspecialchars((string)($inquiry['company'] ?? 'Individual / Not specified'), ENT_QUOTES, 'UTF-8');
        $category = htmlspecialchars((string)($inquiry['category'] ?? 'Partnership'), ENT_QUOTES, 'UTF-8');
        $rawMessage = (string)($inquiry['message'] ?? '');
        $messageHtml = nl2br(htmlspecialchars($rawMessage, ENT_QUOTES, 'UTF-8'));
        $id = htmlspecialchars((string)($inquiry['id'] ?? ''), ENT_QUOTES, 'UTF-8');

        $subject = "[New Partnership Application] – {$company} – {$category}";
        $receivedOn = date('d F Y, h:i A') . ' IST';

        $html = <<<HTML
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<title>{$subject}</title>
</head>
<body style="margin: 0; padding: 24px 12px; background-color: #F6F4EE; font-family: -apple-system, BlinkMacSystemFont, 'Segoe UI', Roboto, Helvetica, Arial, sans-serif; color: #1F2937;">
<table width="100%" cellpadding="0" cellspacing="0" border="0" style="max-width: 640px; margin: 0 auto; background-color: #FFFFFF; border-radius: 12px; border: 1px solid #E5E7EB; overflow: hidden;">
    <tr>
        <td style="background-color: #143D24; padding: 24px 28px; text-align: left;">
            <div style="font-size: 11px; font-weight: 700; text-transform: uppercase; letter-spacing: 0.12em; color: #C5A059; margin-bottom: 4px;">
                BUSINESS &amp; PARTNERSHIPS
            </div>
            <div style="font-size: 24px; font-weight: 800; letter-spacing: 0.04em; color: #FFFFFF; line-height: 1.2;">
                NUTRONYX
            </div>
            <div style="font-size: 13px; color: #D1E7DD; margin-top: 4px;">
                Daily wellness made easy
            </div>
        </td>
    </tr>
    <tr>
        <td style="padding: 28px 28px 22px;">
            <div style="font-size: 12px; font-weight: 600; text-transform: uppercase; letter-spacing: 0.08em; color: #6B7280; margin-bottom: 8px;">
                PARTNERSHIP APPLICATION
            </div>
            <h2 style="margin: 0 0 10px; font-size: 21px; font-weight: 700; color: #111827; line-height: 1.3;">
                New Partnership Application Received
            </h2>
            <p style="margin: 0 0 20px; font-size: 14px; color: #374151; line-height: 1.6;">
                A new partnership application has been submitted through the NUTRONYX website. Please find the applicant details below.
            </p>

            <table width="100%" cellpadding="0" cellspacing="0" border="0" style="margin-bottom: 20px; border-collapse: collapse;">
                <tr>
                    <td style="width: 175px; padding: 10px 0; font-size: 13px; color: #6B7280; border-bottom: 1px solid #F3F4F6;">Application ID</td>
                    <td style="padding: 10px 0; font-size: 14px; font-weight: 500; color: #111827; border-bottom: 1px solid #F3F4F6;">{$id}</td>
                </tr>
                <tr>
                    <td style="padding: 10px 0; font-size: 13px; color: #6B7280; border-bottom: 1px solid #F3F4F6;">Applicant Name</td>
                    <td style="padding: 10px 0; font-size: 14px; font-weight: 500; color: #111827; border-bottom: 1px solid #F3F4F6;">{$name}</td>
                </tr>
                <tr>
                    <td style="padding: 10px 0; font-size: 13px; color: #6B7280; border-bottom: 1px solid #F3F4F6;">Company / Brand Name</td>
                    <td style="padding: 10px 0; font-size: 14px; color: #111827; border-bottom: 1px solid #F3F4F6;">{$company}</td>
                </tr>
                <tr>
                    <td style="padding: 10px 0; font-size: 13px; color: #6B7280; border-bottom: 1px solid #F3F4F6;">Partnership Type</td>
                    <td style="padding: 10px 0; font-size: 14px; color: #111827; border-bottom: 1px solid #F3F4F6;">{$category}</td>
                </tr>
                <tr>
                    <td style="padding: 10px 0; font-size: 13px; color: #6B7280; border-bottom: 1px solid #F3F4F6;">Email Address</td>
                    <td style="padding: 10px 0; font-size: 14px; color: #111827; border-bottom: 1px solid #F3F4F6;"><a href="mailto:{$rawEmail}" style="color: #111827; text-decoration: none;">{$email}</a></td>
                </tr>
                <tr>
                    <td style="padding: 10px 0; font-size: 13px; color: #6B7280; border-bottom: 1px solid #F3F4F6;">Mobile Number</td>
                    <td style="padding: 10px 0; font-size: 14px; color: #111827; border-bottom: 1px solid #F3F4F6;"><a href="tel:{$phone}" style="color: #111827; text-decoration: none;">{$phone}</a></td>
                </tr>
                <tr>
                    <td style="padding: 10px 0; font-size: 13px; color: #6B7280; border-bottom: 1px solid #F3F4F6;">Received On</td>
                    <td style="padding: 10px 0; font-size: 14px; color: #111827; border-bottom: 1px solid #F3F4F6;">{$receivedOn}</td>
                </tr>
            </table>

            <div style="background-color: #FAF9F6; border-radius: 10px; padding: 16px 18px; margin-bottom: 24px;">
                <div style="font-size: 14px; font-weight: 700; color: #111827; margin-bottom: 6px;">Partnership Proposal</div>
                <div style="font-size: 14px; line-height: 1.65; color: #374151;">{$messageHtml}</div>
            </div>

            <div style="text-align: center; margin: 10px 0 6px;">
                <a href="mailto:{$rawEmail}?subject=Nutronyx%20Partnership%20Discussion%20-%20{$company}" style="display: inline-block; background-color: #143D24; color: #FFFFFF !important; text-decoration: none; padding: 13px 28px; border-radius: 999px; font-weight: 700; font-size: 14px;">
                    Reply to Applicant &rarr;
                </a>
            </div>
        </td>
    </tr>
    <tr>
        <td style="background-color: #FAF9F6; padding: 20px 28px; border-top: 1px solid #E5E7EB; text-align: center; font-size: 12.5px; color: #6B7280; line-height: 1.65;">
            This is an automated notification generated from the NUTRONYX website.<br>
            <strong style="color: #111827;">NUTRONYX | Business &amp; Partnerships</strong><br>
            <a href="mailto:business@nutronyx.in" style="color: #374151; text-decoration: none;">business@nutronyx.in</a><br>
            <a href="https://www.nutronyx.in" style="color: #374151; text-decoration: none;">www.nutronyx.in</a>
        </td>
    </tr>
</table>
</body>
</html>
HTML;

        $plain = <<<TXT
NUTRONYX — BUSINESS & PARTNERSHIPS
==================================================
New Partnership Application Received

Application ID:       {$inquiry['id']}
Applicant Name:       {$inquiry['name']}
Company / Brand Name: {$inquiry['company']}
Partnership Type:     {$inquiry['category']}
Email Address:        {$inquiry['email']}
Mobile Number:        {$inquiry['phone']}
Received On:          {$receivedOn}

Partnership Proposal:
{$rawMessage}

NUTRONYX | Business & Partnerships
business@nutronyx.in
www.nutronyx.in
TXT;

        return self::sendEmail($subject, $html, $plain, $inquiry['email'] ?? self::FROM_EMAIL);
    }

    /**
     * 6. Alert: Welcome Lead / Discount Claimed
     */
    public static function notifyLeadCapture(string $mobile, string $category = 'Welcome Offer (NUTRONYX10)', ?string $ip = null): bool
    {
        $mobileSafe = htmlspecialchars($mobile, ENT_QUOTES, 'UTF-8');
        $catSafe = htmlspecialchars($category, ENT_QUOTES, 'UTF-8');
        $ipSafe = htmlspecialchars($ip ?: ($_SERVER['REMOTE_ADDR'] ?? '127.0.0.1'), ENT_QUOTES, 'UTF-8');

        $subject = "[New Subscriber Lead] +91 {$mobileSafe} claimed {$catSafe}";


        $contentHtml = <<<HTML
        <h2 style="margin: 0 0 16px; font-family: Georgia, 'Playfair Display', serif; font-size: 20px; font-weight: 700; color: #14221A; line-height: 1.35;">
            New Lead Subscribed to Welcome Offer
        </h2>

        <table width="100%" cellpadding="0" cellspacing="0" border="0" style="border: 1px solid #EDE8DF; border-radius: 12px; overflow: hidden; margin-bottom: 24px; background: #FFFFFF;">
            <tr>
                <th style="width: 140px; text-align: left; padding: 11px 15px; font-size: 11px; font-weight: 700; text-transform: uppercase; letter-spacing: 0.07em; color: #64748B; background: #FAF9F6; border-bottom: 1px solid #EDE8DF;">Mobile Number</th>
                <td style="padding: 11px 15px; font-size: 16px; font-weight: 700; color: #143D24; border-bottom: 1px solid #EDE8DF;">
                    <a href="tel:+91{$mobileSafe}" style="color: #143D24; text-decoration: none;">+91 {$mobileSafe}</a>
                </td>
            </tr>
            <tr>
                <th style="text-align: left; padding: 11px 15px; font-size: 11px; font-weight: 700; text-transform: uppercase; letter-spacing: 0.07em; color: #64748B; background: #FAF9F6; border-bottom: 1px solid #EDE8DF;">Offer Claimed</th>
                <td style="padding: 11px 15px; border-bottom: 1px solid #EDE8DF;">
                    <span style="background: #DCFCE7; color: #166534; padding: 3px 10px; border-radius: 6px; font-weight: 700; font-size: 12px; border: 1px solid #BBF7D0;">10% Off Coupon (NUTRONYX10)</span>
                </td>
            </tr>
            <tr>
                <th style="text-align: left; padding: 11px 15px; font-size: 11px; font-weight: 700; text-transform: uppercase; letter-spacing: 0.07em; color: #64748B; background: #FAF9F6; border-bottom: 1px solid #EDE8DF;">Source Channel</th>
                <td style="padding: 11px 15px; font-size: 13.5px; color: #1F2937; border-bottom: 1px solid #EDE8DF;">Storefront Welcome Popup Modal</td>
            </tr>
            <tr>
                <th style="text-align: left; padding: 11px 15px; font-size: 11px; font-weight: 700; text-transform: uppercase; letter-spacing: 0.07em; color: #64748B; background: #FAF9F6; border-bottom: 1px solid #EDE8DF;">IP Address</th>
                <td style="padding: 11px 15px; font-size: 13px; font-family: monospace; color: #64748B; border-bottom: 1px solid #EDE8DF;"><code>{$ipSafe}</code></td>
            </tr>
            <tr>
                <th style="text-align: left; padding: 11px 15px; font-size: 11px; font-weight: 700; text-transform: uppercase; letter-spacing: 0.07em; color: #64748B; background: #FAF9F6;">Marketing Consent</th>
                <td style="padding: 11px 15px; font-size: 13px; color: #15803D; font-weight: 600;">Opted In (SMS / WhatsApp Concierge)</td>
            </tr>
        </table>

        <div style="text-align: center; margin: 26px 0 8px;">
            <a href="https://nutronyx.in/admin/newsletter.php" style="display: inline-block; background-color: #143D24; color: #FFFFFF !important; text-decoration: none; padding: 13px 32px; border-radius: 50px; font-weight: 600; font-size: 13.5px; letter-spacing: 0.03em; box-shadow: 0 4px 14px rgba(20, 61, 36, 0.2);">
                View Newsletter Subscribers &rarr;
            </a>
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

View subscribers in Admin: https://nutronyx.in/admin/newsletter.php
Dispatched to support@nutronyx.in
TXT;

        $html = self::wrapHtml("NEW SUBSCRIBER LEAD", 'blue', "Welcome Discount Claimed", $contentHtml);
        return self::sendEmail($subject, $html, $plain, self::FROM_EMAIL);
    }

    /**
     * Send 6-digit OTP for Admin Portal password recovery
     */
    public static function sendAdminRecoveryOtp(array $adminUser, string $otp): bool
    {
        $email = trim((string)($adminUser['email'] ?? ''));
        if ($email === '' || !filter_var($email, FILTER_VALIDATE_EMAIL)) {
            return false;
        }
        $name = htmlspecialchars((string)($adminUser['name'] ?? 'Admin'), ENT_QUOTES, 'UTF-8');
        $otpSafe = htmlspecialchars($otp, ENT_QUOTES, 'UTF-8');
        $subject = 'Admin Password Recovery OTP | NUTRONYX';

        $html = <<<HTML
<!DOCTYPE html>
<html lang="en">
<head><meta charset="UTF-8"><meta name="viewport" content="width=device-width, initial-scale=1.0"></head>
<body style="margin: 0; padding: 24px 12px; background-color: #F6F4EE; font-family: -apple-system, BlinkMacSystemFont, 'Segoe UI', Roboto, Helvetica, Arial, sans-serif; color: #1F2937;">
<table width="100%" cellpadding="0" cellspacing="0" border="0" style="max-width: 580px; margin: 0 auto; background-color: #FFFFFF; border-radius: 12px; border: 1px solid #E5E7EB; overflow: hidden;">
    <tr>
        <td style="background-color: #143D24; padding: 24px 28px; text-align: left;">
            <div style="font-size: 11px; font-weight: 700; text-transform: uppercase; letter-spacing: 0.12em; color: #C5A059; margin-bottom: 4px;">
                ADMIN SECURITY
            </div>
            <div style="font-size: 24px; font-weight: 800; letter-spacing: 0.04em; color: #FFFFFF; line-height: 1.2;">
                NUTRONYX
            </div>
            <div style="font-size: 13px; color: #D1E7DD; margin-top: 4px;">
                Daily wellness made easy
            </div>
        </td>
    </tr>
    <tr>
        <td style="padding: 28px;">
            <h2 style="margin: 0 0 12px; font-size: 20px; font-weight: 700; color: #111827;">Password Recovery Verification Code</h2>
            <p style="margin: 0 0 18px; font-size: 14px; color: #374151; line-height: 1.6;">
                Hi {$name}, use the One-Time Password (OTP) below to verify your identity on the NUTRONYX Admin Portal. This code expires in 10 minutes.
            </p>
            <div style="background: #F0FDF4; border: 1px solid #BBF7D0; border-radius: 12px; padding: 18px; text-align: center; margin-bottom: 18px;">
                <div style="font-size: 11px; font-weight: 700; text-transform: uppercase; letter-spacing: 0.1em; color: #166534; margin-bottom: 6px;">Your Verification OTP</div>
                <div style="font-size: 32px; font-weight: 800; letter-spacing: 0.22em; color: #143D24; font-family: monospace;">{$otpSafe}</div>
            </div>
            <p style="margin: 0; font-size: 12.5px; color: #6B7280; line-height: 1.5;">
                If you did not request this password recovery, you can safely ignore this email.
            </p>
        </td>
    </tr>
</table>
</body>
</html>
HTML;

        $plain = "NUTRONYX Admin Portal - Password Recovery OTP\n\nHi {$adminUser['name']},\n\nYour verification OTP is: {$otp}\nThis code expires in 10 minutes.\n";
        return self::sendEmail($subject, $html, $plain, self::FROM_EMAIL, $email);
    }

    /**
     * Send admin account password to their verified email address
     */
    public static function sendAdminPasswordRecoveryEmail(array $adminUser, string $password): bool
    {
        $email = trim((string)($adminUser['email'] ?? ''));
        if ($email === '' || !filter_var($email, FILTER_VALIDATE_EMAIL)) {
            return false;
        }
        $name = htmlspecialchars((string)($adminUser['name'] ?? 'Admin'), ENT_QUOTES, 'UTF-8');
        $emailSafe = htmlspecialchars($email, ENT_QUOTES, 'UTF-8');
        $roleSafe = htmlspecialchars((string)($adminUser['role_name'] ?? $adminUser['role'] ?? 'Admin'), ENT_QUOTES, 'UTF-8');
        $pwdSafe = htmlspecialchars($password, ENT_QUOTES, 'UTF-8');
        $subject = 'Your NUTRONYX Admin Portal Password';

        $html = <<<HTML
<!DOCTYPE html>
<html lang="en">
<head><meta charset="UTF-8"><meta name="viewport" content="width=device-width, initial-scale=1.0"></head>
<body style="margin: 0; padding: 24px 12px; background-color: #F6F4EE; font-family: -apple-system, BlinkMacSystemFont, 'Segoe UI', Roboto, Helvetica, Arial, sans-serif; color: #1F2937;">
<table width="100%" cellpadding="0" cellspacing="0" border="0" style="max-width: 580px; margin: 0 auto; background-color: #FFFFFF; border-radius: 12px; border: 1px solid #E5E7EB; overflow: hidden;">
    <tr>
        <td style="background-color: #143D24; padding: 24px 28px; text-align: left;">
            <div style="font-size: 11px; font-weight: 700; text-transform: uppercase; letter-spacing: 0.12em; color: #C5A059; margin-bottom: 4px;">
                ADMIN SECURITY
            </div>
            <div style="font-size: 24px; font-weight: 800; letter-spacing: 0.04em; color: #FFFFFF; line-height: 1.2;">
                NUTRONYX
            </div>
            <div style="font-size: 13px; color: #D1E7DD; margin-top: 4px;">
                Daily wellness made easy
            </div>
        </td>
    </tr>
    <tr>
        <td style="padding: 28px;">
            <h2 style="margin: 0 0 12px; font-size: 20px; font-weight: 700; color: #111827;">Your Admin Login Credentials</h2>
            <p style="margin: 0 0 18px; font-size: 14px; color: #374151; line-height: 1.6;">
                Hi {$name}, your OTP has been verified. Here are your NUTRONYX Admin Portal login details:
            </p>
            <table width="100%" cellpadding="0" cellspacing="0" border="0" style="border: 1px solid #E5E7EB; border-radius: 10px; overflow: hidden; margin-bottom: 22px;">
                <tr>
                    <th style="text-align: left; padding: 11px 14px; font-size: 12px; color: #6B7280; background: #F9FAFB; border-bottom: 1px solid #E5E7EB; width: 34%;">Account Name</th>
                    <td style="padding: 11px 14px; font-size: 13.5px; color: #111827; font-weight: 600; border-bottom: 1px solid #E5E7EB;">{$name}</td>
                </tr>
                <tr>
                    <th style="text-align: left; padding: 11px 14px; font-size: 12px; color: #6B7280; background: #F9FAFB; border-bottom: 1px solid #E5E7EB;">Role</th>
                    <td style="padding: 11px 14px; font-size: 13.5px; color: #111827; border-bottom: 1px solid #E5E7EB;">{$roleSafe}</td>
                </tr>
                <tr>
                    <th style="text-align: left; padding: 11px 14px; font-size: 12px; color: #6B7280; background: #F9FAFB; border-bottom: 1px solid #E5E7EB;">Login Email</th>
                    <td style="padding: 11px 14px; font-size: 13.5px; color: #111827; font-family: monospace; border-bottom: 1px solid #E5E7EB;">{$emailSafe}</td>
                </tr>
                <tr>
                    <th style="text-align: left; padding: 11px 14px; font-size: 12px; color: #6B7280; background: #F9FAFB;">Password</th>
                    <td style="padding: 11px 14px; font-size: 14px; color: #143D24; font-weight: 700; font-family: monospace;">{$pwdSafe}</td>
                </tr>
            </table>
            <div style="text-align: center;">
                <a href="https://nutronyx.in/admin/login.php" style="display: inline-block; background-color: #143D24; color: #FFFFFF !important; text-decoration: none; padding: 12px 28px; border-radius: 50px; font-weight: 600; font-size: 13.5px;">
                    Go to Admin Login &rarr;
                </a>
            </div>
        </td>
    </tr>
</table>
</body>
</html>
HTML;

        $plain = "NUTRONYX Admin Portal - Your Login Credentials\n\nHi {$adminUser['name']},\n\nEmail: {$email}\nPassword: {$password}\nLogin: https://nutronyx.in/admin/login.php\n";
        return self::sendEmail($subject, $html, $plain, self::FROM_EMAIL, $email);
    }

    /**
     * Send 6-digit verification OTP to a prospective admin user during account creation
     */
    public static function sendNewAdminCreationOtp(string $name, string $email, string $otp): bool
    {
        $email = trim($email);
        if ($email === '' || !filter_var($email, FILTER_VALIDATE_EMAIL)) {
            return false;
        }
        $nameSafe = htmlspecialchars($name !== '' ? $name : 'Team Member', ENT_QUOTES, 'UTF-8');
        $otpSafe = htmlspecialchars($otp, ENT_QUOTES, 'UTF-8');
        $subject = 'Admin Account Verification OTP | NUTRONYX';

        $html = <<<HTML
<!DOCTYPE html>
<html lang="en">
<head><meta charset="UTF-8"><meta name="viewport" content="width=device-width, initial-scale=1.0"></head>
<body style="margin: 0; padding: 24px 12px; background-color: #F6F4EE; font-family: -apple-system, BlinkMacSystemFont, 'Segoe UI', Roboto, Helvetica, Arial, sans-serif; color: #1F2937;">
<table width="100%" cellpadding="0" cellspacing="0" border="0" style="max-width: 580px; margin: 0 auto; background-color: #FFFFFF; border-radius: 12px; border: 1px solid #E5E7EB; overflow: hidden;">
    <tr>
        <td style="background-color: #143D24; padding: 24px 28px; text-align: left;">
            <div style="font-size: 11px; font-weight: 700; text-transform: uppercase; letter-spacing: 0.12em; color: #C5A059; margin-bottom: 4px;">
                ADMIN ACCOUNT VERIFICATION
            </div>
            <div style="font-size: 24px; font-weight: 800; letter-spacing: 0.04em; color: #FFFFFF; line-height: 1.2;">
                NUTRONYX
            </div>
            <div style="font-size: 13px; color: #D1E7DD; margin-top: 4px;">
                Daily wellness made easy
            </div>
        </td>
    </tr>
    <tr>
        <td style="padding: 28px;">
            <h2 style="margin: 0 0 12px; font-size: 20px; font-weight: 700; color: #111827;">Verify Your Admin Account Creation</h2>
            <p style="margin: 0 0 18px; font-size: 14px; color: #374151; line-height: 1.6;">
                Hi {$nameSafe}, an administrator is creating your NUTRONYX Admin Portal account. Please share the 6-digit OTP below with your administrator to complete your account setup. This code expires in 10 minutes.
            </p>
            <div style="background: #F0FDF4; border: 1px solid #BBF7D0; border-radius: 12px; padding: 18px; text-align: center; margin-bottom: 18px;">
                <div style="font-size: 11px; font-weight: 700; text-transform: uppercase; letter-spacing: 0.1em; color: #166534; margin-bottom: 6px;">Account Verification OTP</div>
                <div style="font-size: 32px; font-weight: 800; letter-spacing: 0.22em; color: #143D24; font-family: monospace;">{$otpSafe}</div>
            </div>
            <p style="margin: 0; font-size: 12.5px; color: #6B7280; line-height: 1.5;">
                Once verified, your login password will be sent to this email address.
            </p>
        </td>
    </tr>
</table>
</body>
</html>
HTML;

        $plain = "NUTRONYX Admin Portal - Account Verification OTP\n\nHi {$name},\n\nYour verification OTP is: {$otp}\nPlease share this OTP with your administrator to complete account creation (expires in 10 minutes).\n";
        return self::sendEmail($subject, $html, $plain, self::FROM_EMAIL, $email);
    }

    /**
     * Send newly created admin user their login credentials and password via email
     */
    public static function sendNewAdminWelcomeCredentialsEmail(array $adminUser, string $password): bool
    {
        $email = trim((string)($adminUser['email'] ?? ''));
        if ($email === '' || !filter_var($email, FILTER_VALIDATE_EMAIL)) {
            return false;
        }
        $name = htmlspecialchars((string)($adminUser['name'] ?? 'Admin'), ENT_QUOTES, 'UTF-8');
        $emailSafe = htmlspecialchars($email, ENT_QUOTES, 'UTF-8');
        $roleSafe = htmlspecialchars((string)($adminUser['role'] ?? 'Admin'), ENT_QUOTES, 'UTF-8');
        $pwdSafe = htmlspecialchars($password, ENT_QUOTES, 'UTF-8');
        $subject = 'Your NUTRONYX Admin Account & Password';

        $html = <<<HTML
<!DOCTYPE html>
<html lang="en">
<head><meta charset="UTF-8"><meta name="viewport" content="width=device-width, initial-scale=1.0"></head>
<body style="margin: 0; padding: 24px 12px; background-color: #F6F4EE; font-family: -apple-system, BlinkMacSystemFont, 'Segoe UI', Roboto, Helvetica, Arial, sans-serif; color: #1F2937;">
<table width="100%" cellpadding="0" cellspacing="0" border="0" style="max-width: 580px; margin: 0 auto; background-color: #FFFFFF; border-radius: 12px; border: 1px solid #E5E7EB; overflow: hidden;">
    <tr>
        <td style="background-color: #143D24; padding: 24px 28px; text-align: left;">
            <div style="font-size: 11px; font-weight: 700; text-transform: uppercase; letter-spacing: 0.12em; color: #C5A059; margin-bottom: 4px;">
                WELCOME TO ADMIN PORTAL
            </div>
            <div style="font-size: 24px; font-weight: 800; letter-spacing: 0.04em; color: #FFFFFF; line-height: 1.2;">
                NUTRONYX
            </div>
            <div style="font-size: 13px; color: #D1E7DD; margin-top: 4px;">
                Daily wellness made easy
            </div>
        </td>
    </tr>
    <tr>
        <td style="padding: 28px;">
            <h2 style="margin: 0 0 12px; font-size: 20px; font-weight: 700; color: #111827;">Your Admin Account Is Ready</h2>
            <p style="margin: 0 0 18px; font-size: 14px; color: #374151; line-height: 1.6;">
                Hi {$name}, your NUTRONYX Admin Portal account has been verified and created. Below are your login credentials:
            </p>
            <table width="100%" cellpadding="0" cellspacing="0" border="0" style="border: 1px solid #E5E7EB; border-radius: 10px; overflow: hidden; margin-bottom: 22px;">
                <tr>
                    <th style="text-align: left; padding: 11px 14px; font-size: 12px; color: #6B7280; background: #F9FAFB; border-bottom: 1px solid #E5E7EB; width: 34%;">Account Name</th>
                    <td style="padding: 11px 14px; font-size: 13.5px; color: #111827; font-weight: 600; border-bottom: 1px solid #E5E7EB;">{$name}</td>
                </tr>
                <tr>
                    <th style="text-align: left; padding: 11px 14px; font-size: 12px; color: #6B7280; background: #F9FAFB; border-bottom: 1px solid #E5E7EB;">Role</th>
                    <td style="padding: 11px 14px; font-size: 13.5px; color: #111827; border-bottom: 1px solid #E5E7EB;">{$roleSafe}</td>
                </tr>
                <tr>
                    <th style="text-align: left; padding: 11px 14px; font-size: 12px; color: #6B7280; background: #F9FAFB; border-bottom: 1px solid #E5E7EB;">Login Email</th>
                    <td style="padding: 11px 14px; font-size: 13.5px; color: #111827; font-family: monospace; border-bottom: 1px solid #E5E7EB;">{$emailSafe}</td>
                </tr>
                <tr>
                    <th style="text-align: left; padding: 11px 14px; font-size: 12px; color: #6B7280; background: #F9FAFB;">Password</th>
                    <td style="padding: 11px 14px; font-size: 14px; color: #143D24; font-weight: 700; font-family: monospace;">{$pwdSafe}</td>
                </tr>
            </table>
            <div style="text-align: center;">
                <a href="https://nutronyx.in/admin/login.php" style="display: inline-block; background-color: #143D24; color: #FFFFFF !important; text-decoration: none; padding: 12px 28px; border-radius: 50px; font-weight: 600; font-size: 13.5px;">
                    Log In to Admin Portal &rarr;
                </a>
            </div>
        </td>
    </tr>
</table>
</body>
</html>
HTML;

        $plain = "NUTRONYX Admin Portal - Account Created\n\nHi {$adminUser['name']},\n\nEmail: {$email}\nPassword: {$password}\nRole: {$adminUser['role']}\nLogin: https://nutronyx.in/admin/login.php\n";
        return self::sendEmail($subject, $html, $plain, self::FROM_EMAIL, $email);
    }
}
