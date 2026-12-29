<?php
declare(strict_types=1);

require_once __DIR__ . '/../src/bootstrap.php';

use Nutronyx\Services\RoleService;
use Nutronyx\Services\EmailNotificationService;

if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

$step = 'email';
$errorMsg = '';
$infoMsg = '';
$recoveryEmail = (string)($_SESSION['admin_recovery_email'] ?? '');

if (isset($_GET['reset'])) {
    unset($_SESSION['admin_recovery_email']);
    $recoveryEmail = '';
    $step = 'email';
} elseif ($recoveryEmail !== '') {
    $step = 'otp';
}

if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') {
    $action = (string)($_POST['action'] ?? 'request_otp');

    if ($action === 'request_otp' || $action === 'resend_otp') {
        $emailInput = strtolower(trim((string)($_POST['email'] ?? $recoveryEmail)));
        if ($emailInput === '' || !filter_var($emailInput, FILTER_VALIDATE_EMAIL)) {
            $errorMsg = 'Please enter a valid admin email address.';
            $step = 'email';
        } else {
            $user = RoleService::getUserByEmail($emailInput);
            if (!$user) {
                $errorMsg = 'No user found with this email address.';
                $step = 'email';
                RoleService::logAudit('auth.recovery_failed', 'admin_users', $emailInput, ['status' => 'no_user_found'], 'FAILED');
            } elseif (strtoupper((string)($user['status'] ?? 'ACTIVE')) !== 'ACTIVE') {
                $errorMsg = 'This admin account is currently suspended. Please contact your Super Admin.';
                $step = 'email';
                RoleService::logAudit('auth.recovery_failed', 'admin_users', (string)$user['id'], ['status' => 'account_suspended'], 'FAILED');
            } else {
                $otp = RoleService::issuePasswordRecoveryOtp((string)$user['id']);
                $sent = EmailNotificationService::sendAdminRecoveryOtp($user, $otp);
                if ($sent) {
                    $_SESSION['admin_recovery_email'] = (string)$user['email'];
                    $recoveryEmail = (string)$user['email'];
                    $step = 'otp';
                    $infoMsg = $action === 'resend_otp'
                        ? 'A new 6-digit OTP has been sent to your email.'
                        : 'A 6-digit verification OTP has been sent to your email.';
                    RoleService::logAudit('auth.recovery_otp_sent', 'admin_users', (string)$user['id'], ['email' => $user['email']], 'SUCCESS');
                } else {
                    $errorMsg = 'Unable to send OTP email right now. Please try again later.';
                    $step = $action === 'resend_otp' ? 'otp' : 'email';
                }
            }
        }
    } elseif ($action === 'verify_otp') {
        $emailInput = strtolower(trim((string)($_POST['email'] ?? $recoveryEmail)));
        $otpInput = trim((string)($_POST['otp'] ?? ''));

        if ($emailInput === '') {
            unset($_SESSION['admin_recovery_email']);
            $recoveryEmail = '';
            $errorMsg = 'Session expired. Please enter your email again.';
            $step = 'email';
        } elseif ($otpInput === '') {
            $errorMsg = 'Please enter the 6-digit OTP sent to your email.';
            $recoveryEmail = $emailInput;
            $step = 'otp';
        } else {
            $verifiedUser = RoleService::verifyPasswordRecoveryOtp($emailInput, $otpInput);
            if (!$verifiedUser) {
                $errorMsg = 'Invalid or expired OTP. Please check your email and try again.';
                $recoveryEmail = $emailInput;
                $step = 'otp';
                RoleService::logAudit('auth.recovery_otp_failed', 'admin_users', $emailInput, ['status' => 'invalid_otp'], 'FAILED');
            } else {
                $sent = EmailNotificationService::sendAdminPasswordRecoveryEmail($verifiedUser, (string)$verifiedUser['resolved_password']);
                unset($_SESSION['admin_recovery_email']);
                if ($sent) {
                    $recoveryEmail = (string)$verifiedUser['email'];
                    $step = 'sent';
                    RoleService::logAudit('auth.recovery_password_sent', 'admin_users', (string)$verifiedUser['id'], ['email' => $verifiedUser['email']], 'SUCCESS');
                } else {
                    $errorMsg = 'OTP verified, but failed to send the password email. Please try again.';
                    $recoveryEmail = $emailInput;
                    $step = 'email';
                }
            }
        }
    }
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Password Recovery &mdash; NUTRONYX Admin Portal</title>
    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <link href="https://fonts.googleapis.com/css2?family=Cormorant+Garamond:wght@500;600;700&family=Playfair+Display:wght@500;600;700&family=Plus+Jakarta+Sans:wght@300;400;500;600;700&display=swap" rel="stylesheet">
    <link rel="stylesheet" href="../assets/css/admin.css?v=20261119_white">
    <style>
    .recovery-wrapper {
        min-height: 100vh;
        display: flex;
        align-items: center;
        justify-content: center;
        padding: 30px 20px;
        background-color: var(--admin-cream);
    }
    .recovery-card {
        max-width: 440px;
        width: 100%;
        background: #FFFFFF;
        border-radius: 28px;
        padding: 40px 36px;
        box-shadow: 0 20px 60px rgba(20, 52, 34, 0.07);
        border: 1px solid rgba(215, 207, 192, 0.5);
        text-align: center;
    }
    .recovery-desc {
        font-size: 14px;
        color: #586B5F;
        line-height: 1.6;
        margin: 16px 0 24px;
    }
    .back-link {
        display: inline-block;
        margin-top: 20px;
        color: var(--admin-forest);
        font-weight: 600;
        font-size: 13.5px;
        text-decoration: none;
    }
    .back-link:hover {
        text-decoration: underline;
    }
    .recovery-secondary-btn {
        background: none;
        border: none;
        color: #143D24;
        font-size: 13px;
        font-weight: 600;
        cursor: pointer;
        padding: 4px 8px;
        text-decoration: underline;
    }
    </style>
</head>
<body class="admin-body">
    <div class="recovery-wrapper">
        <div class="recovery-card">
            <img src="../assets/images/logo.png" alt="NUTRONYX — Daily Wellness, Made Easy" style="height: 62px; width: auto; display: block; margin: 0 auto 10px;">
            <h2 style="font-size: 18px; margin-top: 10px; color: #14221A; font-weight: 600;">Admin Password Recovery</h2>

            <?php if ($step === 'sent'): ?>
                <div style="background: #F0FDF4; border: 1px solid #BBF7D0; border-radius: 14px; padding: 18px 16px; margin: 20px 0 18px; text-align: left;">
                    <div style="font-size: 12px; font-weight: 700; text-transform: uppercase; letter-spacing: 0.05em; color: #166534; margin-bottom: 6px;">
                        &#10003; Password Sent
                    </div>
                    <p style="margin: 0; font-size: 13.5px; color: #14221A; line-height: 1.6;">
                        Your OTP has been verified. We have sent your admin login password to <strong><?= htmlspecialchars($recoveryEmail, ENT_QUOTES, 'UTF-8') ?></strong>.
                    </p>
                </div>
                <a href="login.php" class="admin-submit-btn" style="display: inline-flex; align-items: center; justify-content: center; text-decoration: none;">
                    <span>Return to Admin Login</span>
                </a>

            <?php elseif ($step === 'otp'): ?>
                <p class="recovery-desc" style="margin-bottom: 16px;">
                    Enter the 6-digit OTP sent to <strong><?= htmlspecialchars($recoveryEmail, ENT_QUOTES, 'UTF-8') ?></strong> to receive your password by email.
                </p>

                <?php if ($infoMsg !== ''): ?>
                    <div style="background: #F0FDF4; border: 1px solid #BBF7D0; color: #166534; padding: 10px 14px; border-radius: 10px; font-size: 13px; font-weight: 600; margin-bottom: 16px;">
                        <?= htmlspecialchars($infoMsg, ENT_QUOTES, 'UTF-8') ?>
                    </div>
                <?php endif; ?>

                <?php if ($errorMsg !== ''): ?>
                    <div style="background: #FEF2F2; border: 1px solid #FECACA; color: #991B1B; padding: 10px 14px; border-radius: 10px; font-size: 13px; font-weight: 600; margin-bottom: 16px;">
                        <?= htmlspecialchars($errorMsg, ENT_QUOTES, 'UTF-8') ?>
                    </div>
                <?php endif; ?>

                <form action="forgot-password.php" method="POST" class="admin-form">
                    <input type="hidden" name="action" value="verify_otp">
                    <input type="hidden" name="email" value="<?= htmlspecialchars($recoveryEmail, ENT_QUOTES, 'UTF-8') ?>">
                    <div class="admin-form-group">
                        <label for="recovery-otp" class="admin-label" style="text-align: left;">6-Digit Verification OTP</label>
                        <div class="admin-input-wrap">
                            <span class="admin-input-icon" aria-hidden="true">
                                <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8">
                                    <rect x="3" y="11" width="18" height="11" rx="2" ry="2"></rect>
                                    <path d="M7 11V7a5 5 0 0 1 10 0v4"></path>
                                </svg>
                            </span>
                            <input type="text" id="recovery-otp" name="otp" class="admin-input" inputmode="numeric" pattern="[0-9]{6}" maxlength="6" placeholder="Enter 6-digit OTP" required autofocus autocomplete="one-time-code">
                        </div>
                    </div>
                    <button type="submit" class="admin-submit-btn">
                        <span>Verify OTP &amp; Send Password</span>
                    </button>
                </form>

                <div style="display: flex; justify-content: space-between; align-items: center; margin-top: 14px;">
                    <form action="forgot-password.php" method="POST" style="margin: 0;">
                        <input type="hidden" name="action" value="resend_otp">
                        <input type="hidden" name="email" value="<?= htmlspecialchars($recoveryEmail, ENT_QUOTES, 'UTF-8') ?>">
                        <button type="submit" class="recovery-secondary-btn">Resend OTP</button>
                    </form>
                    <a href="forgot-password.php?reset=1" style="font-size: 13px; color: #586B5F; text-decoration: none; font-weight: 500;">Change email</a>
                </div>

            <?php else: ?>
                <p class="recovery-desc">
                    Enter your registered admin email address. We will send a 6-digit OTP to verify your account and email your password.
                </p>

                <?php if ($errorMsg !== ''): ?>
                    <div style="background: #FEF2F2; border: 1px solid #FECACA; color: #991B1B; padding: 10px 14px; border-radius: 10px; font-size: 13px; font-weight: 600; margin-bottom: 16px;">
                        <?= htmlspecialchars($errorMsg, ENT_QUOTES, 'UTF-8') ?>
                    </div>
                <?php endif; ?>

                <form action="forgot-password.php" method="POST" class="admin-form">
                    <input type="hidden" name="action" value="request_otp">
                    <div class="admin-form-group">
                        <label for="recovery-email" class="admin-label" style="text-align: left;">Admin Email Address</label>
                        <div class="admin-input-wrap">
                            <span class="admin-input-icon" aria-hidden="true">
                                <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8">
                                    <path d="M4 4h16c1.1 0 2 .9 2 2v12c0 1.1-.9 2-2 2H4c-1.1 0-2-.9-2-2V6c0-1.1.9-2 2-2z"></path>
                                    <polyline points="22,6 12,13 2,6"></polyline>
                                </svg>
                            </span>
                            <input type="email" id="recovery-email" name="email" class="admin-input" placeholder="admin@nutronyx.in" value="<?= htmlspecialchars((string)($_POST['email'] ?? ''), ENT_QUOTES, 'UTF-8') ?>" required autofocus>
                        </div>
                    </div>
                    <button type="submit" class="admin-submit-btn">
                        <span>Send Verification OTP</span>
                    </button>
                </form>
            <?php endif; ?>

            <?php if ($step !== 'sent'): ?>
                <a href="login.php" class="back-link">&larr; Back to Admin Login</a>
            <?php endif; ?>
        </div>
    </div>
</body>
</html>
