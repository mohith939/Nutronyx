<?php
/**
 * Cron-safe CLI script to automatically sync all active Ekart shipments.
 * Usage: php scripts/sync_ekart.php
 * Example cron (every 15 minutes):
 *   0,15,30,45 * * * * php /path/to/Nutronyx/scripts/sync_ekart.php >/dev/null 2>&1
 */
declare(strict_types=1);

require_once __DIR__ . '/../src/bootstrap.php';

use Nutronyx\Services\OrderService;

$res = OrderService::syncAllActiveEkartShipments(100);
echo sprintf(
    "[%s] Ekart Auto-Sync complete: synced=%d, failed=%d, total=%d\n",
    date('Y-m-d H:i:s'),
    $res['synced'],
    $res['failed'],
    $res['total']
);
