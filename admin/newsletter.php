<?php
declare(strict_types=1);

require_once __DIR__ . '/../src/bootstrap.php';

use Nutronyx\Context;
use Nutronyx\Database;
use Nutronyx\Services\AuthService;
use Nutronyx\Services\InquiryService;

AuthService::requireAuth();

$activePage = 'newsletter';
$activeWebsite = Context::getWebsite();
$websiteId = Context::getWebsiteId() ?: 'web_default_01';
$notice = '';
$error = '';

InquiryService::ensureTables();
$db = Database::getConnection();

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $action = $_POST['action'] ?? '';
    $id = trim((string)($_POST['inquiry_id'] ?? ''));
    $phoneVal = trim((string)($_POST['phone'] ?? ''));

    if ($action === 'update_status' && ($id !== '' || $phoneVal !== '')) {
        try {
            $status = trim((string)($_POST['status'] ?? 'CONTACTED'));
            if ($phoneVal !== '') {
                $st = $db->prepare("UPDATE customer_inquiries SET status = :st, updated_at = CURRENT_TIMESTAMP WHERE website_id = :wid AND type = 'WELCOME_OFFER' AND phone = :phone");
                $st->execute([':st' => strtoupper($status), ':wid' => $websiteId, ':phone' => $phoneVal]);
            } else {
                InquiryService::updateStatus($id, $status, null);
            }
            $notice = "Subscriber status updated to {$status}.";
        } catch (\Throwable $e) {
            $error = 'Error updating subscriber: ' . $e->getMessage();
        }
    } elseif ($action === 'delete_subscriber' && ($id !== '' || $phoneVal !== '')) {
        try {
            if ($phoneVal !== '') {
                $st = $db->prepare("DELETE FROM customer_inquiries WHERE website_id = :wid AND type = 'WELCOME_OFFER' AND phone = :phone");
                $st->execute([':wid' => $websiteId, ':phone' => $phoneVal]);
            } else {
                InquiryService::deleteInquiry($id);
            }
            $notice = 'Subscriber removed successfully.';
        } catch (\Throwable $e) {
            $error = 'Error deleting subscriber: ' . $e->getMessage();
        }
    }
}

$searchQuery = trim((string)($_GET['search'] ?? ''));
$statusFilter = strtoupper(trim((string)($_GET['status'] ?? 'ALL')));
$page = max(1, (int)($_GET['page'] ?? 1));
$perPage = 15;
$offset = ($page - 1) * $perPage;

$where = ["website_id = :wid", "type = 'WELCOME_OFFER'"];
$params = [':wid' => $websiteId];

if ($statusFilter !== 'ALL') {
    $where[] = "status = :status";
    $params[':status'] = $statusFilter;
}

if ($searchQuery !== '') {
    $where[] = "(name LIKE :q OR phone LIKE :q)";
    $params[':q'] = "%{$searchQuery}%";
}

$whereSql = implode(' AND ', $where);
$groupExpr = "COALESCE(NULLIF(TRIM(phone), ''), id)";

$countStmt = $db->prepare("SELECT COUNT(DISTINCT {$groupExpr}) FROM customer_inquiries WHERE {$whereSql}");
$countStmt->execute($params);
$totalSubscribers = (int)$countStmt->fetchColumn();
$totalPages = max(1, (int)ceil($totalSubscribers / $perPage));

$totalUniqueStmt = $db->prepare("SELECT COUNT(DISTINCT {$groupExpr}) FROM customer_inquiries WHERE website_id = :wid AND type = 'WELCOME_OFFER'");
$totalUniqueStmt->execute([':wid' => $websiteId]);
$totalUniqueAll = (int)$totalUniqueStmt->fetchColumn();

// CSV Export
if (isset($_GET['export']) && $_GET['export'] === 'csv') {
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="nutronyx_newsletter_subscribers_' . date('Y-m-d') . '.csv"');
    $out = fopen('php://output', 'w');
    fputcsv($out, ['ID', 'Name', 'Phone', 'Offer / Source', 'Count', 'Status', 'Last Subscribed At']);
    $expStmt = $db->prepare("
        SELECT
            MAX(id) as id,
            MAX(name) as name,
            MAX(phone) as phone,
            MAX(category) as category,
            COUNT(*) as submit_count,
            MAX(status) as status,
            MAX(created_at) as created_at
        FROM customer_inquiries
        WHERE {$whereSql}
        GROUP BY {$groupExpr}
        ORDER BY MAX(created_at) DESC
    ");
    $expStmt->execute($params);
    foreach ($expStmt->fetchAll(PDO::FETCH_ASSOC) as $sub) {
        fputcsv($out, [
            $sub['id'] ?? '',
            $sub['name'] ?? '',
            $sub['phone'] ?? '',
            $sub['category'] ?? 'Welcome Offer (NUTRONYX10)',
            (int)($sub['submit_count'] ?? 1),
            $sub['status'] ?? 'NEW',
            $sub['created_at'] ?? '',
        ]);
    }
    fclose($out);
    exit;
}

$listStmt = $db->prepare("
    SELECT
        MAX(id) as id,
        MAX(name) as name,
        MAX(phone) as phone,
        MAX(category) as category,
        COUNT(*) as submit_count,
        MAX(status) as status,
        MAX(created_at) as created_at
    FROM customer_inquiries
    WHERE {$whereSql}
    GROUP BY {$groupExpr}
    ORDER BY MAX(created_at) DESC
    LIMIT :limit OFFSET :offset
");
foreach ($params as $k => $v) {
    $listStmt->bindValue($k, $v);
}
$listStmt->bindValue(':limit', $perPage, PDO::PARAM_INT);
$listStmt->bindValue(':offset', $offset, PDO::PARAM_INT);
$listStmt->execute();
$subscribers = $listStmt->fetchAll(PDO::FETCH_ASSOC);
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Newsletter Subscriptions &mdash; Nutronyx Admin Core</title>
    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <link href="https://fonts.googleapis.com/css2?family=Cormorant+Garamond:ital,wght@0,500;0,600;0,700;1,500&family=Playfair+Display:ital,wght@0,500;0,600;0,700;1,500&family=Plus+Jakarta+Sans:wght@400;500;600;700;800&display=swap" rel="stylesheet">
    <link rel="stylesheet" href="../assets/css/admin.css?v=<?= filemtime(__DIR__ . '/../assets/css/admin.css') ?>">
</head>
<body class="admin-body">
    <div class="admin-shell">
        <?php include __DIR__ . '/includes/sidebar.php'; ?>
        <div class="admin-main">
            <?php include __DIR__ . '/includes/header.php'; ?>

            <main style="padding: 24px 32px 64px; max-width: 1440px; margin: 0 auto;">
                <?php if ($notice): ?>
                    <div class="dash-panel" style="background: #ECFDF5; border: 1px solid #A7F3D0; color: #065F46; padding: 12px 16px; border-radius: 10px; margin-bottom: 18px; font-size: 13.5px; font-weight: 600;">
                        <?= htmlspecialchars($notice) ?>
                    </div>
                <?php endif; ?>
                <?php if ($error): ?>
                    <div class="dash-panel" style="background: #FEF2F2; border: 1px solid #FECACA; color: #991B1B; padding: 12px 16px; border-radius: 10px; margin-bottom: 18px; font-size: 13.5px; font-weight: 600;">
                        <?= htmlspecialchars($error) ?>
                    </div>
                <?php endif; ?>

                <div style="display: flex; align-items: center; justify-content: space-between; flex-wrap: wrap; gap: 16px; margin-bottom: 22px;">
                    <div>
                        <h1 style="font-family: 'Playfair Display', serif; font-size: 28px; font-weight: 700; color: #111827; margin: 0 0 4px;">Newsletter Subscriptions</h1>
                        <p style="font-size: 13.5px; color: #6B7280; margin: 0;">Manage storefront welcome offer &amp; newsletter subscribers separately from orders and inquiries.</p>
                    </div>
                    <a href="newsletter.php?export=csv<?= $searchQuery ? '&search=' . urlencode($searchQuery) : '' ?><?= $statusFilter !== 'ALL' ? '&status=' . urlencode($statusFilter) : '' ?>" class="btn-emerald-outline" style="text-decoration: none; display: inline-flex; align-items: center; gap: 6px;">
                        <svg width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M21 15v4a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2v-4"></path><polyline points="7 10 12 15 17 10"></polyline><line x1="12" y1="15" x2="12" y2="3"></line></svg>
                        <span>Export CSV</span>
                    </a>
                </div>

                <!-- Summary KPI -->
                <div style="display: grid; grid-template-columns: repeat(auto-fit, minmax(220px, 1fr)); gap: 16px; margin-bottom: 22px;">
                    <div style="background: #FFFFFF; border: 1px solid #E5E7EB; border-radius: 14px; padding: 18px 20px;">
                        <div style="font-size: 12px; font-weight: 700; color: #6B7280; text-transform: uppercase; letter-spacing: 0.05em;">Total Subscribers</div>
                        <div style="font-size: 26px; font-weight: 800; color: #143D24; margin-top: 6px;"><?= number_format($totalUniqueAll) ?></div>
                    </div>
                </div>

                <!-- Filter Bar -->
                <form method="GET" action="newsletter.php" style="background: #FFFFFF; border: 1px solid #E5E7EB; border-radius: 12px; padding: 12px 16px; margin-bottom: 18px; display: flex; gap: 12px; align-items: center; flex-wrap: wrap;">
                    <div style="position: relative; flex: 1; min-width: 240px;">
                        <svg width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="#9CA3AF" stroke-width="2" style="position: absolute; left: 12px; top: 50%; transform: translateY(-50%);"><circle cx="11" cy="11" r="8"></circle><line x1="21" y1="21" x2="16.65" y2="16.65"></line></svg>
                        <input type="text" name="search" value="<?= htmlspecialchars($searchQuery) ?>" placeholder="Search by phone or name..." oninput="clearTimeout(window._nlSearchT); window._nlSearchT = setTimeout(() => this.form.submit(), 450);" style="width: 100%; height: 38px; padding: 0 12px 0 36px; border: 1px solid #E5E7EB; border-radius: 8px; font-size: 13px; box-sizing: border-box;">
                    </div>
                    <select name="status" onchange="this.form.submit()" style="height: 38px; padding: 0 12px; border: 1px solid #E5E7EB; border-radius: 8px; font-size: 13px; background: #FFFFFF;">
                        <option value="ALL" <?= $statusFilter === 'ALL' ? 'selected' : '' ?>>All Statuses</option>
                        <option value="NEW" <?= $statusFilter === 'NEW' ? 'selected' : '' ?>>New</option>
                        <option value="CONTACTED" <?= $statusFilter === 'CONTACTED' ? 'selected' : '' ?>>Contacted</option>
                        <option value="RESOLVED" <?= $statusFilter === 'RESOLVED' ? 'selected' : '' ?>>Resolved</option>
                    </select>
                    <?php if ($searchQuery !== '' || $statusFilter !== 'ALL'): ?>
                        <a href="newsletter.php" style="font-size: 12.5px; font-weight: 600; color: #DC2626; text-decoration: none;">Reset</a>
                    <?php endif; ?>
                </form>

                <!-- Subscribers Table -->
                <div class="catalog-table-wrap">
                    <table class="catalog-table">
                        <thead>
                            <tr>
                                <th>Subscriber</th>
                                <th>Phone</th>
                                <th>Offer / Source</th>
                                <th style="text-align: center;">Count</th>
                                <th>Subscribed On</th>
                                <th>Status</th>
                                <th style="text-align: right; padding-right: 20px;">Actions</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php if (empty($subscribers)): ?>
                                <tr>
                                    <td colspan="7" style="padding: 48px 20px; text-align: center; color: #6B7280;">
                                        No newsletter subscribers found.
                                    </td>
                                </tr>
                            <?php else: ?>
                                <?php foreach ($subscribers as $sub):
                                    $st = strtoupper((string)($sub['status'] ?? 'NEW'));
                                    $cnt = max(1, (int)($sub['submit_count'] ?? 1));
                                    $subPhone = (string)($sub['phone'] ?? '');
                                ?>
                                    <tr>
                                        <td>
                                            <div style="font-weight: 600; color: #111827;"><?= htmlspecialchars((string)($sub['name'] ?? 'Subscriber')) ?></div>
                                        </td>
                                        <td style="font-weight: 600; color: #143D24;"><?= htmlspecialchars($subPhone !== '' ? $subPhone : '—') ?></td>
                                        <td>
                                            <span style="font-size: 11.5px; font-weight: 700; background: #ECFDF5; color: #166534; padding: 3px 9px; border-radius: 999px; border: 1px solid #A7F3D0;">
                                                <?= htmlspecialchars((string)($sub['category'] ?? 'Welcome Offer')) ?>
                                            </span>
                                        </td>
                                        <td style="text-align: center;">
                                            <span style="font-size: 12px; font-weight: 700; padding: 3px 9px; border-radius: 999px; background: <?= $cnt > 1 ? '#EFF6FF' : '#F3F4F6' ?>; color: <?= $cnt > 1 ? '#1D4ED8' : '#374151' ?>;">
                                                <?= $cnt ?>
                                            </span>
                                        </td>
                                        <td style="font-size: 12.5px; color: #4B5563;">
                                            <?php
                                            if (!empty($sub['created_at'])) {
                                                try {
                                                    echo (new \DateTimeImmutable((string)$sub['created_at'], new \DateTimeZone('UTC')))->setTimezone(new \DateTimeZone('Asia/Kolkata'))->format('d M Y, h:i A');
                                                } catch (\Throwable $e) {
                                                    echo date('d M Y, h:i A', strtotime((string)$sub['created_at']));
                                                }
                                            } else {
                                                echo '—';
                                            }
                                            ?>
                                        </td>
                                        <td>
                                            <span style="font-size: 11.5px; font-weight: 700; padding: 3px 9px; border-radius: 999px; background: <?= $st === 'NEW' ? '#FEF3C7' : '#ECFDF5' ?>; color: <?= $st === 'NEW' ? '#92400E' : '#166534' ?>;">
                                                <?= htmlspecialchars(ucfirst(strtolower($st))) ?>
                                            </span>
                                        </td>
                                        <td style="text-align: right; padding-right: 20px;">
                                            <div class="action-dropdown-wrap">
                                                <button type="button" class="action-dots-btn" onclick="window.NutronyxDropdown.toggle('nl-menu-<?= htmlspecialchars((string)$sub['id']) ?>', event)" title="Actions">&bull;&bull;&bull;</button>
                                                <div id="nl-menu-<?= htmlspecialchars((string)$sub['id']) ?>" class="action-dropdown-menu">
                                                    <form method="POST" action="newsletter.php" style="margin: 0;">
                                                        <input type="hidden" name="action" value="update_status">
                                                        <input type="hidden" name="inquiry_id" value="<?= htmlspecialchars((string)$sub['id']) ?>">
                                                        <input type="hidden" name="phone" value="<?= htmlspecialchars($subPhone) ?>">
                                                        <input type="hidden" name="status" value="CONTACTED">
                                                        <button type="submit" class="action-menu-item">Mark Contacted</button>
                                                    </form>
                                                    <form method="POST" action="newsletter.php" style="margin: 0;">
                                                        <input type="hidden" name="action" value="update_status">
                                                        <input type="hidden" name="inquiry_id" value="<?= htmlspecialchars((string)$sub['id']) ?>">
                                                        <input type="hidden" name="phone" value="<?= htmlspecialchars($subPhone) ?>">
                                                        <input type="hidden" name="status" value="RESOLVED">
                                                        <button type="submit" class="action-menu-item">Mark Resolved</button>
                                                    </form>
                                                    <div style="height: 1px; background: #F3F4F6; margin: 4px 0;"></div>
                                                    <form method="POST" action="newsletter.php" style="margin: 0;" onsubmit="return confirm('Remove this subscriber?');">
                                                        <input type="hidden" name="action" value="delete_subscriber">
                                                        <input type="hidden" name="inquiry_id" value="<?= htmlspecialchars((string)$sub['id']) ?>">
                                                        <input type="hidden" name="phone" value="<?= htmlspecialchars($subPhone) ?>">
                                                        <button type="submit" class="action-menu-item danger">Delete</button>
                                                    </form>
                                                </div>
                                            </div>
                                        </td>
                                    </tr>
                                <?php endforeach; ?>
                            <?php endif; ?>
                        </tbody>
                    </table>
                </div>

                <?php if ($totalPages > 1): ?>
                    <div style="display: flex; justify-content: flex-end; gap: 6px; margin-top: 16px;">
                        <?php for ($p = 1; $p <= $totalPages; $p++): ?>
                            <a href="newsletter.php?page=<?= $p ?><?= $searchQuery ? '&search=' . urlencode($searchQuery) : '' ?><?= $statusFilter !== 'ALL' ? '&status=' . urlencode($statusFilter) : '' ?>" class="page-num-btn <?= $p === $page ? 'active' : '' ?>" style="text-decoration: none;"><?= $p ?></a>
                        <?php endfor; ?>
                    </div>
                <?php endif; ?>
            </main>
        </div>
    </div>
    <script src="../assets/js/admin.js?v=<?= filemtime(__DIR__ . '/../assets/js/admin.js') ?>"></script>
</body>
</html>
