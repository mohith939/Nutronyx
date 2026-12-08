<?php
declare(strict_types=1);

require_once __DIR__ . '/../src/bootstrap.php';

use Nutronyx\Services\RoleService;

$recoveryCfg = RoleService::getRecoveryQuestion();
$errorMsg = '';
$verifiedCredentials = null;

if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') {
    $answer = trim((string)($_POST['security_answer'] ?? ''));
    if ($answer === '') {
        $errorMsg = 'Please enter your answer to the confirmation question.';
    } elseif (strcasecmp($answer, trim($recoveryCfg['answer'])) === 0) {
        $verifiedCredentials = RoleService::getAllAdminCredentials();
        RoleService::logAudit('auth.recovery_verified', 'admin_users', 'all', ['status' => 'credentials_viewed'], 'SUCCESS');
    } else {
        $errorMsg = 'Incorrect answer. Please try again.';
        RoleService::logAudit('auth.recovery_failed', 'admin_users', 'all', ['status' => 'wrong_answer'], 'FAILED');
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
    </style>
</head>
<body class="admin-body">
    <div class="recovery-wrapper">
        <div class="recovery-card">
            <div class="admin-card-sprout" aria-hidden="true">
                <svg width="32" height="24" viewBox="0 0 40 28" fill="none">
                    <path d="M20 25C20 18 14 9 2 7C2 19 11 25 20 25Z" fill="#2E6B42"/>
                    <path d="M20 25C20 18 26 9 38 7C38 19 29 25 20 25Z" fill="#1E5736"/>
                    <path d="M20 28V24" stroke="#1E5736" stroke-width="2.2" stroke-linecap="round"/>
                </svg>
            </div>
            <h1 class="admin-card-brand-name">Nutronyx<sup>&reg;</sup></h1>
            <h2 style="font-size: 18px; margin-top: 10px; color: #14221A; font-weight: 600;">Admin Credential Recovery</h2>
            
            <?php if ($verifiedCredentials !== null): ?>
                <p class="recovery-desc" style="margin-bottom: 16px;">
                    Confirmation verified. Below are your active admin portal credentials:
                </p>
                <div style="text-align: left; display: flex; flex-direction: column; gap: 10px; margin-bottom: 18px;">
                    <?php foreach ($verifiedCredentials as $cred): ?>
                        <div style="background: #F9FAFB; border: 1px solid #E5E7EB; border-radius: 12px; padding: 12px 14px;">
                            <div style="display: flex; justify-content: space-between; align-items: center; margin-bottom: 4px;">
                                <strong style="font-size: 13.5px; color: #111827;"><?= htmlspecialchars((string)$cred['name']) ?></strong>
                                <span style="font-size: 10.5px; font-weight: 700; padding: 2px 8px; border-radius: 999px; background: #ECFDF5; color: #166534;">
                                    <?= htmlspecialchars((string)$cred['role']) ?>
                                </span>
                            </div>
                            <div style="font-size: 12.5px; color: #374151;">Email: <code><?= htmlspecialchars((string)$cred['email']) ?></code></div>
                            <div style="font-size: 12.5px; color: #143D24; margin-top: 2px;">Password: <strong><code><?= htmlspecialchars((string)$cred['password']) ?></code></strong></div>
                        </div>
                    <?php endforeach; ?>
                </div>
            <?php else: ?>
                <p class="recovery-desc">
                    Answer the confirmation question below to view your admin login credentials.
                </p>

                <?php if (!empty($errorMsg)): ?>
                    <div style="background: #FEF2F2; border: 1px solid #FECACA; color: #991B1B; padding: 10px 14px; border-radius: 10px; font-size: 13px; font-weight: 600; margin-bottom: 16px;">
                        <?= htmlspecialchars($errorMsg, ENT_QUOTES, 'UTF-8') ?>
                    </div>
                <?php endif; ?>

                <form action="forgot-password.php" method="POST" class="admin-form">
                    <div style="background: #F0FDF4; border: 1px solid #BBF7D0; border-radius: 12px; padding: 12px 14px; text-align: left; margin-bottom: 14px;">
                        <div style="font-size: 11px; font-weight: 700; text-transform: uppercase; color: #166534; letter-spacing: 0.04em; margin-bottom: 4px;">Confirmation Question</div>
                        <div style="font-size: 14px; font-weight: 600; color: #14221A;"><?= htmlspecialchars($recoveryCfg['question'], ENT_QUOTES, 'UTF-8') ?></div>
                    </div>
                    <div class="admin-form-group">
                        <label for="security-answer" class="admin-label" style="text-align: left;">Your Answer</label>
                        <div class="admin-input-wrap">
                            <span class="admin-input-icon" aria-hidden="true">
                                <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8">
                                    <rect x="3" y="11" width="18" height="11" rx="2" ry="2"></rect>
                                    <path d="M7 11V7a5 5 0 0 1 10 0v4"></path>
                                </svg>
                            </span>
                            <input type="text" id="security-answer" name="security_answer" class="admin-input" placeholder="Enter confirmation answer" required autofocus>
                        </div>
                    </div>
                    <button type="submit" class="admin-submit-btn">
                        <span>Verify &amp; Show Credentials</span>
                    </button>
                </form>
            <?php endif; ?>

            <a href="login.php" class="back-link">&larr; Back to Admin Login</a>
        </div>
    </div>
</body>
</html>
