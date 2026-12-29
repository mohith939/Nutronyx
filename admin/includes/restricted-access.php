<?php
declare(strict_types=1);
?>
<style>
.gov-content-locked {
    filter: blur(5px) !important;
    opacity: 0.35 !important;
    pointer-events: none !important;
    user-select: none !important;
    -webkit-user-select: none !important;
}
.gov-lock-screen-overlay {
    position: absolute;
    inset: 0;
    z-index: 40;
    display: flex;
    align-items: flex-start;
    justify-content: center;
    background: rgba(249, 250, 251, 0.65);
    padding: 90px 24px 24px;
}
.gov-lock-card {
    background: #FFFFFF;
    border: 1px solid #E5E7EB;
    border-radius: 20px;
    padding: 40px 36px;
    max-width: 460px;
    width: 100%;
    text-align: center;
    box-shadow: 0 25px 50px -12px rgba(0, 0, 0, 0.16);
    position: relative;
    z-index: 41;
}
.gov-lock-icon {
    width: 68px;
    height: 68px;
    border-radius: 50%;
    background: #FEF3C7;
    color: #D97706;
    display: flex;
    align-items: center;
    justify-content: center;
    margin: 0 auto 18px;
    box-shadow: 0 6px 16px rgba(217, 119, 6, 0.18);
}
.gov-lock-tag {
    display: inline-block;
    font-size: 11px;
    font-weight: 700;
    text-transform: uppercase;
    letter-spacing: 0.08em;
    color: #B45309;
    background: #FEF3C7;
    padding: 4px 12px;
    border-radius: 9999px;
    margin-bottom: 12px;
}
.gov-lock-title {
    font-size: 22px;
    font-weight: 800;
    color: #111827;
    margin: 0 0 10px;
    font-family: var(--admin-font-serif, inherit);
}
.gov-lock-desc {
    font-size: 14.5px;
    color: #4B5563;
    line-height: 1.6;
    margin: 0 0 26px;
}
.gov-lock-return-btn {
    display: inline-flex;
    align-items: center;
    justify-content: center;
    gap: 8px;
    width: 100%;
    padding: 12px 20px;
    font-size: 14px;
    font-weight: 600;
    text-decoration: none;
    border-radius: 10px;
    background: #143D24;
    color: #FFFFFF !important;
    border: 1px solid #143D24;
    box-sizing: border-box;
    transition: background-color 0.15s ease;
}
.gov-lock-return-btn:hover {
    background: #0F2F1C;
    color: #FFFFFF !important;
}
</style>
<!-- Store Manager Locked Access Overlay -->
<div class="gov-lock-screen-overlay">
    <div class="gov-lock-card">
        <div class="gov-lock-icon">
            <svg width="34" height="34" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round">
                <rect x="3" y="11" width="18" height="11" rx="2" ry="2"></rect>
                <path d="M7 11V7a5 5 0 0 1 10 0v4"></path>
            </svg>
        </div>
        <span class="gov-lock-tag">Restricted Access</span>
        <h2 class="gov-lock-title">Access Restricted</h2>
        <p class="gov-lock-desc">Store Manager is not having the access. Please contact the Super Admin.</p>
        <a href="orders.php" class="gov-lock-return-btn">
            <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><line x1="19" y1="12" x2="5" y2="12"></line><polyline points="12 19 5 12 12 5"></polyline></svg>
            <span>Return to Dashboard</span>
        </a>
    </div>
</div>
