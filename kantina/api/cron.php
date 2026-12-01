<?php
/**
 * Optional background job. Kantina works without it (the same clean-up runs
 * whenever students and staff use the app), but if the server allows cron,
 * run it every minute so it also happens when nobody is online:
 *
 *   * * * * * php /path/to/kantina/api/cron.php >/dev/null 2>&1
 *
 *   - cancels GCash checkouts left unpaid for 15 minutes (their stock comes back)
 *   - closes ready orders nobody picked up (end of their pickup day)
 *   - releases no-show tables and sends table reminder emails
 *
 * Needs the public URL in config.local.php (there is no web request to guess it from).
 */
if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}
require __DIR__ . '/lib/bootstrap.php';
Config::load(dirname(__DIR__), 'kantina');
foreach (['Support', 'Auth', 'Catalog', 'Erp', 'Orders', 'Reservations', 'Crm', 'Feedback', 'Notifier'] as $module) {
    require_once __DIR__ . "/src/$module.php";
}

$expired = Orders::expireUnpaid(null, 50);
Orders::closeUnclaimed();
Reservations::housekeeping(20);   // up to 20 reminder emails per run
echo date('c') . ' done' . ($expired ? ' (cancelled unpaid GCash checkouts)' : '') . "\n";
