<?php
/**
 * End-to-end smoke test for Kantina (runs against a live server).
 *
 *   php tests/smoke.php                                                    # dev.sh (port 8000)
 *   php tests/smoke.php http://localhost/IP-Project-Kantina-Group5/kantina   # XAMPP
 *   php tests/smoke.php https://kantina.<domain>                           # live site
 *
 * It uses the REST API like the student app and the store console do, and the
 * admin pages (signed in as the demo admin) to check the ERP module (stock,
 * sales ledger) and the CRM module (customers, feedback tickets).
 * It creates a few test orders, one reservation and one feedback message; the
 * orders end up completed or cancelled, and the stock it changes is put back.
 */
if (PHP_SAPI !== 'cli') {
    exit("Run from the command line.\n");
}
date_default_timezone_set('Asia/Manila');   // same clock as the app ("tomorrow" = the canteen's tomorrow)

$BASE = rtrim($argv[1] ?? 'http://localhost:8000', '/');
$K = "$BASE/api";
$ADMIN = "$BASE/admin";
// The admin password: the demo one locally; on the live site it's changed (docs/DEPLOYMENT.md Step 5b),
// so pass it in ADMIN_PASSWORD (read -s ADMIN_PASSWORD; export ADMIN_PASSWORD) instead of typing it in the command.
$ADMIN_PASSWORD = getenv('ADMIN_PASSWORD') ?: 'kantina123';
$jar = tempnam(sys_get_temp_dir(), 'kantina-admin');
register_shutdown_function(fn() => @unlink($jar));
// Kantina's settings (config.php + config.local.php), e.g. the reservation limit per day.
$config = (function (): array {
    $dir = dirname(__DIR__) . '/kantina';
    $base = require "$dir/config.php";
    return is_file("$dir/config.local.php") ? array_replace_recursive($base, require "$dir/config.local.php") : $base;
})();

$passed = 0;
$failed = 0;

function http(string $method, string $url, $body = null, array $headers = []): array
{
    $ch = curl_init($url);
    $h = ['Accept: application/json'];
    foreach ($headers as $k => $v) {
        $h[] = "$k: $v";
    }
    if ($body !== null) {
        $h[] = 'Content-Type: application/json';
        curl_setopt($ch, CURLOPT_POSTFIELDS, is_string($body) ? $body : json_encode($body));
    }
    curl_setopt_array($ch, [CURLOPT_CUSTOMREQUEST => $method, CURLOPT_RETURNTRANSFER => true, CURLOPT_HTTPHEADER => $h, CURLOPT_TIMEOUT => 20]);
    $raw = curl_exec($ch);
    $status = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $err = curl_error($ch);
    curl_close($ch);
    return [$status, json_decode((string) $raw, true), $err ?: null];
}

function check(string $name, bool $ok, string $detail = ''): bool
{
    global $passed, $failed;
    if ($ok) {
        $passed++;
        echo "  \033[32m✓\033[0m $name\n";
    } else {
        $failed++;
        echo "  \033[31m✗ $name\033[0m" . ($detail ? " — $detail" : '') . "\n";
    }
    return $ok;
}

function section(string $title): void
{
    echo "\n$title\n";
}

/** Says a group of checks could not run, without counting it as a pass or a failure. */
function skipped(string $why): void
{
    echo "  \033[33m–\033[0m $why\n";
}

function bearer(?string $token): array
{
    return $token ? ['Authorization' => "Bearer $token"] : [];
}

/** An admin page (HTML), keeping the admin session in a cookie file. Returns [status, html, final url]. */
function admin(string $path, ?array $form = null): array
{
    global $ADMIN, $jar;
    $ch = curl_init("$ADMIN/$path");
    curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_FOLLOWLOCATION => true, CURLOPT_COOKIEJAR => $jar, CURLOPT_COOKIEFILE => $jar, CURLOPT_TIMEOUT => 20]);
    if ($form !== null) {
        curl_setopt($ch, CURLOPT_POST, true);
        curl_setopt($ch, CURLOPT_POSTFIELDS, http_build_query($form));
    }
    $html = (string) curl_exec($ch);
    $result = [(int) curl_getinfo($ch, CURLINFO_HTTP_CODE), $html, (string) curl_getinfo($ch, CURLINFO_EFFECTIVE_URL)];
    unset($ch);   // writes the cookie file
    return $result;
}

/** Submit an admin form: reads the CSRF token from the page first. */
function adminPost(string $path, array $form): array
{
    [, $page] = admin($path);
    $form['csrf'] = preg_match('/name="csrf" value="([a-f0-9]+)"/', $page, $m) ? $m[1] : '';
    return admin($path, $form);
}

/** The message an admin page shows after a form (the "flash"). */
function flashText(string $html): string
{
    return preg_match('/class="flash (?:ok|error)"[^>]*>(.*?)<\/div>/s', $html, $m) ? html_entity_decode(strip_tags($m[1]), ENT_QUOTES) : '';
}

/** Status of an order's sale in the sales ledger (ERP module): open, paid or cancelled. */
function saleStatus(?string $orderRef): ?string
{
    [, $html] = admin('sales.php?so=' . rawurlencode((string) $orderRef));
    return preg_match('/<h2>SO-\d+ · .*?<span class="badge[^"]*">(open|paid|cancelled)<\/span>/s', $html, $m) ? $m[1] : null;
}

/** Stock students see for an item (null = made to order). */
function stockOf(string $sku): ?int
{
    global $K;
    [, $b] = http('GET', "$K/menu-items/$sku");
    return isset($b['item']['stock']) ? (int) $b['item']['stock'] : null;
}

/** Set an item's stock count from the store console (staff of that stall). */
function setStock(string $sku, int $stock, ?string $staffToken): int
{
    global $K;
    [$s] = http('PATCH', "$K/seller/menu/$sku", ['stock' => $stock], bearer($staffToken));
    return $s;
}

echo "Kantina smoke test\n  API    $K\n  Admin  $ADMIN\n";

// ------------------------------------------------------------------ health
section('Health');
[$s, $b, $err] = http('GET', "$K/health");
check('Kantina is up, with its database', $s === 200 && !empty($b['ok']) && !empty($b['db']), $err ?? "HTTP $s");
[$s] = http('GET', "$BASE/api/docs/");
check('API docs page loads', $s === 200, "HTTP $s");
[$s] = http('GET', "$K/integrations/status");
check('the old /integrations endpoints are gone (404)', $s === 404, "HTTP $s");
[$s] = admin('_init.php');
check('admin helper files are not served (403)', $s === 403, "HTTP $s");
[$s] = http('GET', "$BASE/config.php");
check('config files are not served (403)', $s === 403, "HTTP $s");

// ------------------------------------------------------------------ auth
section('Authentication & access control');
[$s, $b] = http('POST', "$K/auth/login", ['login' => '21-0942', 'password' => 'kantina123']);
$student = $b['token'] ?? null;
check('student signs in', $s === 200 && $student, "HTTP $s");
[$s, $b] = http('POST', "$K/auth/login", ['login' => '22-1188', 'password' => 'kantina123']);
$student2 = $b['token'] ?? null;
[$s, $b] = http('POST', "$K/auth/staff/login", ['account' => 'stall-01', 'password' => 'kantina123']);
$staff1 = $b['token'] ?? null;
check("staff signs in (Burp)", $s === 200 && $staff1, "HTTP $s");
[$s, $b] = http('POST', "$K/auth/staff/login", ['account' => 'stall-02', 'password' => 'kantina123']);
$staff2 = $b['token'] ?? null;
[$s] = http('POST', "$K/auth/login", ['login' => '21-0942', 'password' => 'wrong-password']);
check('wrong password is rejected (401)', $s === 401, "HTTP $s");
[$s] = http('GET', "$K/orders");
check('no token → 401', $s === 401, "HTTP $s");
[$s] = http('GET', "$K/seller/orders", null, bearer($student));
check('student on the store console → 403', $s === 403, "HTTP $s");
// Sign-up. Always the same test account, so running the test again doesn't add more users:
// the first run creates it (201), later runs find it already there (409).
$newStudent = ['student_id' => '99000001', 'name' => 'Smoke Test Student', 'email' => 'smoke-student@example.com', 'password' => 'smoke-test-123'];
[$s, $b] = http('POST', "$K/auth/register", $newStudent);
check('create account (201, or 409 if a previous run made it)', ($s === 201 && !empty($b['token'])) || $s === 409, "HTTP $s");
[$s, $b] = http('POST', "$K/auth/login", ['login' => $newStudent['student_id'], 'password' => $newStudent['password']]);
check('the new account can sign in', $s === 200 && ($b['user']['student_id'] ?? '') === '99000001', "HTTP $s");
[$s, $b] = http('POST', "$K/auth/register", ['email' => 'another@example.com'] + $newStudent);
check('same student ID again → 409, with the field named', $s === 409 && isset($b['error']['fields']['student_id']), "HTTP $s");
[$s, $b] = http('POST', "$K/auth/register", ['student_id' => '2410001', 'password' => 'short'] + $newStudent);
check('bad student ID and short password → 422', $s === 422 && isset($b['error']['fields']['student_id'], $b['error']['fields']['password']), "HTTP $s");
[$s, $g] = http('GET', "$K/auth/google");
check('Google sign-in reports whether it is set up', $s === 200 && array_key_exists('enabled', $g ?? []), "HTTP $s");
[$s, $b] = http('POST', "$K/auth/google", ['credential' => 'not-a-real-google-token']);
check(!empty($g['enabled']) ? 'a fake Google token is rejected by Google (401)' : 'Google sign-in not set up → 503',
    !empty($g['enabled']) ? $s === 401 : $s === 503, ($b['error']['code'] ?? '') . " HTTP $s");
// Admin pages: the canteen admin's Kantina account (role admin), with a session.
[$s, , $url] = admin('index.php');
check('admin pages need signing in (sent to login.php)', str_ends_with(parse_url($url, PHP_URL_PATH) ?? '', '/login.php'), $url);
[$s, $html] = adminPost('login.php', ['account' => 'admin', 'password' => 'wrong-password']);
check('admin: wrong password is refused', str_contains($html, 'Wrong account or password'), "HTTP $s");
[$s, $html, $url] = adminPost('login.php', ['account' => 'admin', 'password' => $ADMIN_PASSWORD]);
$adminIn = str_ends_with(parse_url($url, PHP_URL_PATH) ?? '', '/index.php') && str_contains($html, '<h1>Dashboard</h1>');
check('admin signs in and sees the dashboard', $adminIn, "HTTP $s $url");
[$s, $html, $url] = adminPost('login.php', ['account' => 'stall-01', 'password' => 'kantina123']);
check('a staff account can\'t sign in to the admin pages', str_contains($html, 'Wrong account or password'), "HTTP $s");
adminPost('login.php', ['account' => 'admin', 'password' => $ADMIN_PASSWORD]);

if (!$student || !$staff1 || !$staff2 || !$student2 || !$adminIn) {
    exit("\nCannot continue without sign-in. Did you import the demo data (php database/install.php)?\n");
}

// ------------------------------------------------------------------ catalog
section('Catalog (stalls, menus, prices and stock)');
[$s, $b] = http('GET', "$K/stalls");
check('stalls listed', $s === 200 && count($b['stalls'] ?? []) >= 4, "HTTP $s");
[$s, $menu] = http('GET', "$K/stalls/burp/menu");
check("Burp menu has sections", $s === 200 && !empty($menu['sections']), "HTTP $s");

// Dish search behind the home page search bar
[$s, $b] = http('GET', "$K/menu-items?q=tapsilog");
$found = array_values(array_filter($b['items'] ?? [], fn($i) => $i['sku'] === 'BP-TAPSILOG'));
check('dish search finds Tapsilog with its stall', $s === 200 && $found && ($found[0]['stall']['name'] ?? '') === 'Burp', "HTTP $s");
[$s, $b] = http('GET', "$K/menu-items?q=a");
check('one letter searches nothing', $s === 200 && ($b['items'] ?? null) === [], "HTTP $s");
[$s, $b] = http('GET', "$K/menu-items?q=" . rawurlencode('%'));
check('a lone % is searched for, not used as a wildcard', $s === 200 && ($b['items'] ?? null) === [], "HTTP $s " . count($b['items'] ?? []));
[$s, $b] = http('GET', "$K/menu-items?q=rice");
$addons = array_filter($b['items'] ?? [], fn($i) => $i['type'] !== 'menu');
check('dish search leaves out add-ons', $s === 200 && !$addons && count($b['items'] ?? []) > 0, "HTTP $s");
$sku = 'BP-TAPSILOG';
$stockBefore = stockOf($sku);
check('students see the stock of a tracked item', $stockBefore !== null, json_encode($stockBefore));
$stockBefore = (int) $stockBefore;
if ($stockBefore < 3) {
    setStock($sku, $stockBefore + 20, $staff1);
    $stockBefore += 20;
}

// ------------------------------------------------------------------ ordering
section('Ordering → sales ledger and stock (ERP module)');
// qty=5: a slot with room for a few more items (each run leaves a couple of completed orders behind)
[$s, $slots] = http('GET', "$K/pickup-slots?stalls=burp&qty=5");
$slot = null;
foreach ($slots['periods'] ?? [] as $p) {
    foreach ($p['slots'] as $sl) {
        if ($sl['available']) { $slot = $sl['time']; break 2; }
    }
}
if ($slot === null) {
    skipped('Ordering and everything after it: no pickup slot left today, and food is same-day only. '
        . 'Re-run during canteen hours (07:00-19:00).');
    goto theEnd;
}
check('a pickup slot is available', $slot !== null, 'no free slot found');
$date = $slots['date'] ?? date('Y-m-d');
[$s, $b] = http('POST', "$K/orders", ['items' => [['sku' => $sku, 'qty' => 1]], 'pickup_date' => $date, 'pickup_time' => $slot, 'payment_method' => 'gcash'], bearer($student));
$checkout = $b['checkout'] ?? null;
$ref = $checkout['orders'][0]['ref'] ?? null;
$orderId = $checkout['orders'][0]['id'] ?? null;
check('order placed (201)', $s === 201 && $ref, json_encode($b['error'] ?? "HTTP $s"));
check('the sales ledger has the sale, open', saleStatus($ref) === 'open', json_encode(saleStatus($ref)));
check('stock went down by 1', stockOf($sku) === $stockBefore - 1, stockOf($sku) . " vs expected " . ($stockBefore - 1));
[$s, $b] = http('POST', "$K/payments/{$checkout['ref']}/confirm", ['result' => 'authorized'], bearer($student));
check('demo GCash payment confirmed', $s === 200 && ($b['checkout']['payment_status'] ?? '') === 'paid', "HTTP $s");
check('the sale is paid in the ledger', saleStatus($ref) === 'paid', json_encode(saleStatus($ref)));
[$s] = http('GET', "$K/orders/$ref", null, bearer($student2));
check("another student can't read the order (404)", $s === 404, "HTTP $s");

[$s, $me] = http('GET', "$K/me", null, bearer($student));

section('Store console workflow');
[$s] = http('PATCH', "$K/seller/orders/$orderId/status", ['status' => 'preparing'], bearer($staff2));
check("another stall can't touch the order (404)", $s === 404, "HTTP $s");
[$s] = http('PATCH', "$K/seller/orders/$orderId/status", ['status' => 'completed'], bearer($staff1));
check('skipping steps is refused (409)', $s === 409, "HTTP $s");
foreach (['preparing', 'ready', 'completed'] as $st) {
    [$s, $b] = http('PATCH', "$K/seller/orders/$orderId/status", ['status' => $st], bearer($staff1));
    check("order → $st", $s === 200 && ($b['order']['status'] ?? '') === $st, "HTTP $s");
}
[$s, $b] = http('GET', "$K/orders/$ref", null, bearer($student));
check('student tracking shows completed', ($b['order']['status'] ?? '') === 'completed', $b['order']['status'] ?? "HTTP $s");

section('Customer history (CRM module)');
[$s, $html] = admin('customers.php?id=' . ($me['user']['id'] ?? 0));
check("the completed order is on the student's customer timeline", $s === 200 && str_contains($html, "Order $ref"), "HTTP $s");
[$s, $html] = admin('customers.php?q=' . rawurlencode('21-0942'));
check('customer search by student ID finds the student', $s === 200 && str_contains($html, 'Ana Reyes'), "HTTP $s");

section('Cancelling returns the stock (ERP module)');
[$s, $b] = http('POST', "$K/orders", ['items' => [['sku' => $sku, 'qty' => 2]], 'pickup_date' => $date, 'pickup_time' => $slot, 'payment_method' => 'counter'], bearer($student));
$ref2 = $b['checkout']['orders'][0]['ref'] ?? null;
check('counter order placed', $s === 201 && $ref2, "HTTP $s");
check('…its 2 items are taken from the stock', stockOf($sku) === $stockBefore - 3, stockOf($sku) . ' vs ' . ($stockBefore - 3));
[$s] = http('POST', "$K/orders/$ref2/cancel", null, bearer($student));
check('student cancels it', $s === 200, "HTTP $s");
check('the sale is cancelled in the ledger', saleStatus($ref2) === 'cancelled', json_encode(saleStatus($ref2)));
check('stock restored', stockOf($sku) === $stockBefore - 1, stockOf($sku) . ' vs ' . ($stockBefore - 1));

section('Stock checks (store console stock count → students → ordering)');
$lowSku = 'BP-LONGSILOG';
$originalStock = (int) stockOf($lowSku);
check('staff sets the stock to 1', setStock($lowSku, 1, $staff1) === 200);
check('students see the new stock right away', stockOf($lowSku) === 1, json_encode(stockOf($lowSku)));
[$s, $b] = http('POST', "$K/orders", ['items' => [['sku' => $lowSku, 'qty' => 2]], 'pickup_date' => $date, 'pickup_time' => $slot, 'payment_method' => 'gcash'], bearer($student));
check('ordering more than the stock is refused (409 sold_out)', $s === 409 && ($b['error']['code'] ?? '') === 'sold_out', "HTTP $s " . ($b['error']['code'] ?? ''));
if ($s === 201) {
    http('POST', "$K/payments/{$b['checkout']['ref']}/confirm", ['result' => 'cancelled'], bearer($student));
}
[$s] = http('PATCH', "$K/seller/menu/$lowSku", ['stock' => 5], bearer($staff2));
check("another stall can't change the stock (404)", $s === 404, "HTTP $s");
[$s, $html] = admin('products.php?stall=burp&history=' . $lowSku);
check('the count is in the stock history (admin)', str_contains($html, 'Stock count set to 1'), "HTTP $s");
setStock($lowSku, $originalStock, $staff1);

section('Payments after cancellations');
[$s, $b] = http('POST', "$K/orders", ['items' => [['sku' => $sku, 'qty' => 1], ['sku' => 'BG-BURGER', 'qty' => 1]], 'pickup_date' => $date, 'pickup_time' => $slot, 'payment_method' => 'gcash'], bearer($student));
$multi = $b['checkout'] ?? null;
check('two-stall GCash checkout placed', $s === 201 && count($multi['orders'] ?? []) === 2, "HTTP $s");
$coffee = null;
$keep = null;
foreach ($multi['orders'] ?? [] as $o) {
    if ($o['stall']['id'] === 'burgeran') { $coffee = $o; } else { $keep = $o; }
}
[$s] = http('POST', "$K/orders/{$coffee['ref']}/cancel", null, bearer($student));
check('one order cancelled before paying', $s === 200, "HTTP $s");
[$s, $b] = http('GET', "$K/checkouts/{$multi['ref']}", null, bearer($student));
$expected = $keep['subtotal'] + $multi['service_fee'];
check('amount to pay drops to the remaining order', ($b['checkout']['total'] ?? null) == $expected, json_encode($b['checkout']['total'] ?? null) . " vs $expected");
[$s, $b] = http('POST', "$K/payments/{$multi['ref']}/confirm", ['result' => 'authorized'], bearer($student));
check('payment charges only the remaining order', $s === 200 && ($b['checkout']['total'] ?? null) == $expected && ($b['checkout']['payment_status'] ?? '') === 'paid', "HTTP $s");
[$s, $b] = http('POST', "$K/orders/{$keep['ref']}/cancel", null, bearer($student));
check('cancelling a paid order flags a refund', $s === 200 && !empty($b['order']['refund_due']), "HTTP $s");
$expectRefund = $keep['subtotal'] + $multi['service_fee'];
check('the last order of a GCash checkout refunds the service fee too', ($b['order']['refund']['amount'] ?? null) == $expectRefund,
    json_encode($b['order']['refund']['amount'] ?? null) . " vs $expectRefund");
$keepRefundId = $keep['id'];
[$s, $b] = http('POST', "$K/orders", ['items' => [['sku' => $sku, 'qty' => 1]], 'pickup_date' => $date, 'pickup_time' => $slot, 'payment_method' => 'gcash'], bearer($student));
$solo = $b['checkout']['ref'] ?? null;
http('POST', "$K/orders/{$b['checkout']['orders'][0]['ref']}/cancel", null, bearer($student));
[$s, $b] = http('POST', "$K/payments/$solo/confirm", ['result' => 'authorized'], bearer($student));
check('paying a fully cancelled checkout is refused (409)', $s === 409, "HTTP $s");

// ------------------------------------------------------------------ refunds
section('Refunds (store console)');
[$s, $b] = http('POST', "$K/orders", ['items' => [['sku' => $sku, 'qty' => 1], ['sku' => 'BG-BURGER', 'qty' => 1]], 'pickup_date' => $date, 'pickup_time' => $slot, 'payment_method' => 'gcash'], bearer($student));
$rc = $b['checkout'] ?? [];
http('POST', "$K/payments/" . ($rc['ref'] ?? 'none') . '/confirm', ['result' => 'authorized'], bearer($student));
$rCoffee = $rSilog = null;
foreach ($rc['orders'] ?? [] as $o) {
    if ($o['stall']['id'] === 'burgeran') { $rCoffee = $o; } else { $rSilog = $o; }
}
check('paid two-stall checkout for the refund test', $s === 201 && $rCoffee && $rSilog, "HTTP $s");
[$s, $b] = http('POST', "$K/orders/{$rCoffee['ref']}/cancel", null, bearer($student));
check('one of two paid orders cancelled: refund is that order only, no service fee',
    $s === 200 && ($b['order']['refund']['amount'] ?? null) == $rCoffee['subtotal'] && ($b['order']['refund']['status'] ?? '') === 'due',
    json_encode($b['order']['refund'] ?? null));
[$s, $b] = http('GET', "$K/seller/refunds", null, bearer($staff2));
$listed = in_array($rCoffee['id'], array_column($b['due'] ?? [], 'id'), true);
check('the stall sees it under refunds due', $s === 200 && $listed, "HTTP $s");
[$s] = http('GET', "$K/seller/refunds", null, bearer($student));
check('student on the refunds list → 403', $s === 403, "HTTP $s");
[$s] = http('POST', "$K/seller/refunds/{$rCoffee['id']}", ['note' => 'not my stall'], bearer($staff1));
check("another stall can't mark it refunded (404)", $s === 404, "HTTP $s");
[$s, $b] = http('POST', "$K/seller/refunds/{$rCoffee['id']}", ['note' => 'GCash ref SMOKE-1'], bearer($staff2));
check('the stall marks it refunded, with a note', $s === 200 && ($b['refund']['status'] ?? '') === 'refunded' && ($b['refund']['note'] ?? '') === 'GCash ref SMOKE-1', "HTTP $s");
[$s, $b] = http('POST', "$K/seller/refunds/{$rCoffee['id']}", null, bearer($staff2));
check('marking it twice is refused (409)', $s === 409 && ($b['error']['code'] ?? '') === 'already_refunded', "HTTP $s");
[$s, $b] = http('GET', "$K/orders/{$rCoffee['ref']}", null, bearer($student));
check('the student sees "Refunded"', ($b['order']['refund']['status'] ?? '') === 'refunded' && empty($b['order']['refund_due']), json_encode($b['order']['refund'] ?? null));
[$s, $b] = http('POST', "$K/orders/{$rSilog['ref']}/cancel", null, bearer($student));
check('cancelling the other one too: refund includes the service fee', ($b['order']['refund']['amount'] ?? null) == $rSilog['subtotal'] + $rc['service_fee'],
    json_encode($b['order']['refund']['amount'] ?? null));
[$s] = http('POST', "$K/seller/refunds/$orderId", null, bearer($staff1));
check('a completed order has nothing to refund (409)', $s === 409, "HTTP $s");
// Counter order: the stall takes the cash, then cancels it. Refund = the food price, never the service fee.
[$s, $b] = http('POST', "$K/orders", ['items' => [['sku' => $sku, 'qty' => 1]], 'pickup_date' => $date, 'pickup_time' => $slot, 'payment_method' => 'counter'], bearer($student));
$cOrder = $b['checkout']['orders'][0] ?? [];
http('PATCH', "$K/seller/orders/" . ($cOrder['id'] ?? 0) . '/status', ['status' => 'paid'], bearer($staff1));
[$s, $b] = http('PATCH', "$K/seller/orders/" . ($cOrder['id'] ?? 0) . '/status', ['status' => 'cancelled'], bearer($staff1));
[$s, $b] = http('GET', "$K/orders/" . ($cOrder['ref'] ?? 'none'), null, bearer($student));
check('a paid counter order cancelled by the stall: refund is the food price only', ($b['order']['refund']['amount'] ?? null) == ($cOrder['subtotal'] ?? -1),
    json_encode($b['order']['refund'] ?? null));
http('POST', "$K/seller/refunds/" . ($cOrder['id'] ?? 0), ['note' => 'smoke test'], bearer($staff1));
// Leave no refunds owed behind.
http('POST', "$K/seller/refunds/{$rSilog['id']}", ['note' => 'smoke test'], bearer($staff1));
http('POST', "$K/seller/refunds/$keepRefundId", ['note' => 'smoke test'], bearer($staff1));

// ------------------------------------------------------------------ pay at pickup, not picked up, stall cancels
section('Pay at pickup (counter orders), not picked up, stall cancels');
[$s, $b] = http('POST', "$K/orders", ['items' => [['sku' => $sku, 'qty' => 1]], 'pickup_date' => $date, 'pickup_time' => $slot, 'payment_method' => 'counter'], bearer($student));
$pc = $b['checkout'] ?? [];
$pcOrder = $pc['orders'][0] ?? [];
check('counter order has no service fee', $s === 201 && ($pc['service_fee'] ?? null) == 0 && ($pc['total'] ?? null) == ($pcOrder['subtotal'] ?? -1), json_encode([$pc['service_fee'] ?? null, $pc['total'] ?? null]));
[$s, $b] = http('PATCH', "$K/seller/orders/" . ($pcOrder['id'] ?? 0) . '/status', ['status' => 'preparing'], bearer($staff1));
check('the stall starts a counter order before it is paid', $s === 200 && ($b['order']['status'] ?? '') === 'preparing'
    && ($b['order']['pay_at_pickup'] ?? false) === true && ($b['order']['collect'] ?? null) == ($pcOrder['subtotal'] ?? -1), json_encode($b['order'] ?? "HTTP $s"));
check('…and its sale is not paid yet', saleStatus($pcOrder['ref'] ?? null) === 'open', json_encode(saleStatus($pcOrder['ref'] ?? null)));
http('PATCH', "$K/seller/orders/" . ($pcOrder['id'] ?? 0) . '/status', ['status' => 'ready'], bearer($staff1));
[$s, $b] = http('PATCH', "$K/seller/orders/" . ($pcOrder['id'] ?? 0) . '/status', ['status' => 'unclaimed'], bearer($staff1));
check('"not picked up" before 30 minutes after pickup is refused (409 too_early)', $s === 409 && ($b['error']['code'] ?? '') === 'too_early', ($b['error']['code'] ?? '') . " HTTP $s");
[$s, $b] = http('PATCH', "$K/seller/orders/" . ($pcOrder['id'] ?? 0) . '/status', ['status' => 'completed'], bearer($staff1));
check('picked up: the order is paid now', $s === 200 && ($b['order']['paid'] ?? false) === true && ($b['order']['collect'] ?? 1) == 0, json_encode($b['order'] ?? "HTTP $s"));
check('the sale is paid when it is picked up', saleStatus($pcOrder['ref'] ?? null) === 'paid', json_encode(saleStatus($pcOrder['ref'] ?? null)));
[$s, $b] = http('GET', "$K/orders/" . ($pcOrder['ref'] ?? 'none'), null, bearer($student));
$last = end($b['order']['timeline']);
check('tracking shows payment as the last step', ($b['order']['payment_status'] ?? '') === 'paid' && ($last['title'] ?? '') === 'Paid and picked up', json_encode($last));

// Two stalls, pay at pickup: one is picked up, the other cancelled → the checkout is paid (what was collected).
[$s, $b] = http('POST', "$K/orders", ['items' => [['sku' => $sku, 'qty' => 1], ['sku' => 'BG-BURGER', 'qty' => 1]], 'pickup_date' => $date, 'pickup_time' => $slot, 'payment_method' => 'counter'], bearer($student));
$two = $b['checkout'] ?? [];
$twoSilog = $twoCoffee = null;
foreach ($two['orders'] ?? [] as $o) {
    if ($o['stall']['id'] === 'burgeran') { $twoCoffee = $o; } else { $twoSilog = $o; }
}
foreach (['preparing', 'ready', 'completed'] as $st) {
    http('PATCH', "$K/seller/orders/" . ($twoSilog['id'] ?? 0) . '/status', ['status' => $st], bearer($staff1));
}
[$s, $b] = http('GET', "$K/checkouts/" . ($two['ref'] ?? 'none'), null, bearer($student));
check('two-stall counter checkout: not paid while the other stall is still owed', ($b['checkout']['payment_status'] ?? '') === 'unpaid', $b['checkout']['payment_status'] ?? "HTTP $s");
http('PATCH', "$K/seller/orders/" . ($twoCoffee['id'] ?? 0) . '/status', ['status' => 'cancelled'], bearer($staff2));
[$s, $b] = http('GET', "$K/checkouts/" . ($two['ref'] ?? 'none'), null, bearer($student));
check('…paid once the other is cancelled, for what was collected', ($b['checkout']['payment_status'] ?? '') === 'paid' && ($b['checkout']['total'] ?? null) == ($twoSilog['subtotal'] ?? -1),
    json_encode([$b['checkout']['payment_status'] ?? null, $b['checkout']['total'] ?? null]));

[$s, $b] = http('POST', "$K/orders", ['items' => [['sku' => $sku, 'qty' => 1]], 'pickup_date' => $date, 'pickup_time' => $slot, 'payment_method' => 'gcash'], bearer($student));
$gc = $b['checkout'] ?? [];
[$s] = http('PATCH', "$K/seller/orders/" . ($gc['orders'][0]['id'] ?? 0) . '/status', ['status' => 'preparing'], bearer($staff1));
check('an unpaid GCash order can\'t be started (409)', $s === 409, "HTTP $s");
http('POST', "$K/payments/" . ($gc['ref'] ?? 'none') . '/confirm', ['result' => 'authorized'], bearer($student));
http('PATCH', "$K/seller/orders/" . ($gc['orders'][0]['id'] ?? 0) . '/status', ['status' => 'preparing'], bearer($staff1));
[$s, $b] = http('PATCH', "$K/seller/orders/" . ($gc['orders'][0]['id'] ?? 0) . '/status', ['status' => 'cancelled'], bearer($staff1));
check('the stall can cancel while preparing (e.g. ran out of an ingredient)', $s === 200 && ($b['order']['status'] ?? '') === 'cancelled', "HTTP $s");
[$s, $html] = admin('index.php');
$mailed = (bool) preg_match('/order cancelled<\/td>.*?#' . ($gc['orders'][0]['id'] ?? 'x') . '\b/s', $html);
check('the student is emailed when the stall cancels (admin dashboard → Recent emails)', $mailed, "HTTP $s");
http('POST', "$K/seller/refunds/" . ($gc['orders'][0]['id'] ?? 0), ['note' => 'smoke test'], bearer($staff1));

// ------------------------------------------------------------------ kitchen capacity (items, not orders)
section('Pickup slots count food items');
$capItems = [['sku' => 'BG-BURGER', 'qty' => 20], ['sku' => 'BG-CHEESEBURGER', 'qty' => 5]];   // 25 drinks: more than the 20-item limit
$capDay = date('Y-m-d');   // food is same-day only (#103 follow-up)
$restocked = [];   // sku => stock before the test
foreach ($capItems as $ci) {
    $have = (int) stockOf($ci['sku']);
    if ($have < $ci['qty']) {
        setStock($ci['sku'], $have + 30, $staff2);
        $restocked[$ci['sku']] = $have;
    }
}
// An empty slot later today: with qty above the limit, only empty slots come back available.
[, $b] = http('GET', "$K/pickup-slots?stalls=burgeran&qty=21&date=$capDay");
$capSlot = null;
foreach ($b['periods'] ?? [] as $per) {
    foreach ($per['slots'] as $sl) {
        if ($sl['available']) $capSlot = $sl['time'];   // the last empty one of the day
    }
}
$slotFree = function (string $time, int $qty) use ($K, $capDay): ?bool {
    [, $b] = http('GET', "$K/pickup-slots?stalls=burgeran&qty=$qty&date=$capDay");
    foreach ($b['periods'] ?? [] as $per) {
        foreach ($per['slots'] as $sl) {
            if ($sl['time'] === $time) return $sl['available'];
        }
    }
    return null;
};
if ($capSlot === null) {
    skipped('Pickup slot capacity: no empty slot left today for a 25-item order.');
    goto afterCapacity;
}
check('an empty slot takes an order bigger than the limit (25 drinks)', $slotFree($capSlot, 25) === true, "$capSlot " . json_encode($slotFree($capSlot, 25)));
[$s, $b] = http('POST', "$K/orders", ['items' => $capItems, 'pickup_date' => $capDay, 'pickup_time' => $capSlot, 'payment_method' => 'counter'], bearer($student2));
$big = $b['checkout']['orders'][0]['ref'] ?? null;
check('25 drinks ordered for one slot', $s === 201 && $big, json_encode($b['error'] ?? "HTTP $s"));
check('that slot is now full, even for 1 more item', $slotFree($capSlot, 1) === false, json_encode($slotFree($capSlot, 1)));
[$s, $b] = http('POST', "$K/orders", ['items' => [['sku' => 'BG-BURGER', 'qty' => 1]], 'pickup_date' => $capDay, 'pickup_time' => $capSlot, 'payment_method' => 'counter'], bearer($student));
check('ordering into it is refused (409 slot_full)', $s === 409 && ($b['error']['code'] ?? '') === 'slot_full', ($b['error']['code'] ?? '') . " HTTP $s");
http('POST', "$K/orders/$big/cancel", null, bearer($student2));
check('after cancelling, the slot is free again', $slotFree($capSlot, 1) === true);
afterCapacity:
foreach ($restocked as $rs => $was) {   // put the stock back the way it was
    setStock($rs, $was, $staff2);
}

// ------------------------------------------------------------------ menu editing
section('Store console menu editing (description and price)');
[$s, $b] = http('GET', "$K/menu-items/$sku");
$original = $b['item'] ?? [];
$marker = 'Smoke test ' . date('H:i:s');
[$s, $b] = http('PATCH', "$K/seller/menu/$sku", ['description' => $marker, 'price' => $original['price'] + 1], bearer($staff1));
check('staff can edit their own menu item', $s === 200, "HTTP $s");
[$s, $b] = http('GET', "$K/menu-items/$sku");
check('students see the new description', ($b['item']['description'] ?? '') === $marker, $b['item']['description'] ?? "HTTP $s");
check('students see the new price', ($b['item']['price'] ?? null) == $original['price'] + 1, json_encode($b['item']['price'] ?? null));
[$s] = http('PATCH', "$K/seller/menu/$sku", ['description' => 'not mine'], bearer($staff2));
check("another stall can't edit the item (404)", $s === 404, "HTTP $s");
http('PATCH', "$K/seller/menu/$sku", ['description' => $original['description'], 'price' => $original['price']], bearer($staff1));

// ------------------------------------------------------------------ stall settings
section('Stall settings');
[$s, $b] = http('GET', "$K/seller/stall", null, bearer($staff1));
$stallBefore = $b['stall'] ?? [];
check('staff reads their own stall settings', $s === 200 && ($stallBefore['id'] ?? '') === 'burp', "HTTP $s");
[$s] = http('GET', "$K/seller/stall", null, bearer($student));
check('student on the stall settings → 403', $s === 403, "HTTP $s");
[$s, $b] = http('PATCH', "$K/seller/stall", ['opens_at' => '18:00', 'closes_at' => '07:00'], bearer($staff1));
check('closing before opening is refused (422)', $s === 422 && isset($b['error']['fields']['closes_at']), "HTTP $s");
[$s, $b] = http('PATCH', "$K/seller/stall", ['prep_minutes' => 0], bearer($staff1));
check('prep time 0 is refused (422)', $s === 422 && isset($b['error']['fields']['prep_minutes']), "HTTP $s");
[$s, $b] = http('PATCH', "$K/seller/stall", ['closed_note' => str_repeat('x', 81)], bearer($staff1));
check('a note over 80 characters is refused (422)', $s === 422 && isset($b['error']['fields']['closed_note']), "HTTP $s");

[$s, $b] = http('PATCH', "$K/seller/stall", ['temporarily_closed' => true, 'closed_note' => 'Back tomorrow (smoke test)'], bearer($staff1));
check('staff closes the stall for today', $s === 200 && ($b['stall']['temporarily_closed'] ?? false) === true, "HTTP $s");
[$s, $b] = http('GET', "$K/stalls/burp");
check('students see the stall as closed, with the note', ($b['stall']['accepts_orders'] ?? true) === false && ($b['stall']['status_text'] ?? '') === 'Back tomorrow (smoke test)', $b['stall']['status_text'] ?? "HTTP $s");
[$s, $b] = http('POST', "$K/orders", ['items' => [['sku' => $sku, 'qty' => 1]], 'pickup_date' => $date, 'pickup_time' => $slot, 'payment_method' => 'counter'], bearer($student));
check('ordering from a closed stall is refused (409)', $s === 409, ($b['error']['code'] ?? '') . " HTTP $s");

[$s, $b] = http('PATCH', "$K/seller/stall", ['opens_at' => '07:00', 'closes_at' => '09:00'], bearer($staff1));
check('staff changes the opening hours', $s === 200 && ($b['stall']['closes_at'] ?? '') === '09:00', "HTTP $s");
[$s, $b] = http('GET', "$K/stalls/burp");
check('students see the new hours', ($b['stall']['opens_at'] ?? '') === '07:00' && ($b['stall']['closes_at'] ?? '') === '09:00', ($b['stall']['closes_at'] ?? '') . " HTTP $s");

$burgeranBefore = http('GET', "$K/seller/stall", null, bearer($staff2))[1]['stall'] ?? [];
[$s, $b] = http('PATCH', "$K/seller/stall", ['description' => 'Smoke test ' . date('H:i:s')], bearer($staff2));
check('another stall\'s PATCH changes Burgeran, not Burp', $s === 200 && ($b['stall']['id'] ?? '') === 'burgeran'
    && (http('GET', "$K/stalls/burp")[1]['stall']['description'] ?? '') === ($stallBefore['description'] ?? null), "HTTP $s");
http('PATCH', "$K/seller/stall", ['description' => $burgeranBefore['description'] ?? ''], bearer($staff2));

// Put Burp back the way it was.
[$s, $b] = http('PATCH', "$K/seller/stall", [
    'temporarily_closed' => $stallBefore['temporarily_closed'] ?? false,
    'closed_note' => $stallBefore['closed_note'] ?? '',
    'opens_at' => $stallBefore['opens_at'] ?? '07:00',
    'closes_at' => $stallBefore['closes_at'] ?? '18:00',
    'prep_minutes' => $stallBefore['prep_minutes'] ?? 10,
    'description' => $stallBefore['description'] ?? '',
], bearer($staff1));
check('stall reopened with its original settings', $s === 200 && ($b['stall']['temporarily_closed'] ?? true) === ($stallBefore['temporarily_closed'] ?? false)
    && ($b['stall']['opens_at'] ?? '') === ($stallBefore['opens_at'] ?? '') && ($b['stall']['closes_at'] ?? '') === ($stallBefore['closes_at'] ?? ''), "HTTP $s");

section('Admin pages: products, stock and reports (ERP module)');
$adminSku = 'SB-LECHON';
$liempo = (int) stockOf($adminSku);
[$s, $html] = admin('products.php?stall=sinugbox');
check('Products & stock lists the item', $s === 200 && str_contains($html, 'id="' . $adminSku . '"'), "HTTP $s");
[$s, $html] = adminPost('products.php?stall=sinugbox', ['action' => 'restock', 'sku' => $adminSku, 'qty_change' => 6]);
check('admin restocks +6', str_contains(flashText($html), "Stock updated for $adminSku"), flashText($html));
check('students see the restocked amount', stockOf($adminSku) === $liempo + 6, stockOf($adminSku) . ' vs ' . ($liempo + 6));
[$s, $html] = admin("products.php?stall=sinugbox&history=$adminSku");
check('the restock is in the stock history', str_contains($html, 'Restock from the admin pages'), "HTTP $s");
adminPost('products.php?stall=sinugbox', ['action' => 'restock', 'sku' => $adminSku, 'qty_change' => -6]);
check('…and taking 6 back works too', stockOf($adminSku) === $liempo, json_encode(stockOf($adminSku)));
[$s, $html] = adminPost('products.php?stall=sinugbox', ['action' => 'update', 'sku' => $adminSku, 'price' => '95', 'reorder_level' => '4']);
check('admin turns the item off (not for sale)', str_contains(flashText($html), "Saved $adminSku"), flashText($html));
[$s, $b] = http('GET', "$K/menu-items/$adminSku");
check('students see it as not available', ($b['item']['available'] ?? true) === false, json_encode($b['item']['available'] ?? null));
adminPost('products.php?stall=sinugbox', ['action' => 'update', 'sku' => $adminSku, 'price' => '95', 'reorder_level' => '4', 'is_active' => 'on']);
check('…and back on', (http('GET', "$K/menu-items/$adminSku")[1]['item']['available'] ?? false) === true);
[$s, $html] = admin('reports.php?days=30');
check('the sales report shows revenue for the last 30 days', $s === 200 && preg_match('/<div class="label">Revenue<\/div><div class="value">₱[1-9]/u', $html) === 1, "HTTP $s");
[$s, $html] = admin('sales.php?channel=walk_in');
check('the sales ledger lists walk-in sales too', $s === 200 && str_contains($html, 'Walk-in'), "HTTP $s");

// ------------------------------------------------------------------ reservations
section('Reservations');
// Tables are same-day only (#103), so every check below needs a slot still to come
// today. Outside the canteen's booking hours there is nothing to test.
$day = date('Y-m-d');
[$s, $slotList] = http('GET', "$K/tables/availability?date=$day");
$future = array_values(array_filter(
    $slotList['slots'] ?? [],
    fn($time) => strtotime("$day $time") > time() + 50 * 60   // room to order food for it too
));
$resTime = $future[0] ?? null;
if ($resTime === null) {
    skipped('Reservations: no table slot left today (bookings run ' . ($slotList['slots'][0] ?? '07:30')
        . '-' . (end($slotList['slots']) ?: '17:30') . '). Re-run during canteen hours.');
    goto afterReservations;
}
$resLabel = date('g:i A', strtotime("$day $resTime"));
$foodOk = date('H:i', strtotime("$day $resTime") - 15 * 60);     // inside the pickup window
$plusHour = strtotime("$day $resTime") + 60 * 60;                // well outside it
$foodBad = date('Y-m-d', $plusHour) === $day ? date('H:i', $plusHour) : date('H:i', strtotime("$day $resTime") - 60 * 60);
[$s, $av] = http('GET', "$K/tables/availability?date=$day&time=$resTime&party=2");
$free = null;
$bigFree = null;
foreach ($av['tables'] ?? [] as $t) {
    if ($t['status'] === 'free' && $t['fits'] && $free === null) { $free = $t['code']; }
    if ($t['status'] === 'free' && $t['seats'] === 6 && $bigFree === null) { $bigFree = $t; }
}
check('availability lists a free table', $free !== null, "HTTP $s");
check('a 6-seat table is marked too big for 2 people', ($bigFree['fit_issue'] ?? '') === 'too_big' && ($bigFree['min_party'] ?? 0) === 3, json_encode($bigFree));
[$s, $b] = http('POST', "$K/reservations", ['table' => $bigFree['code'] ?? 'T-07', 'date' => $day, 'time' => $resTime, 'party_size' => 1], bearer($student));
check('1 person on a 6-seat table is refused (409 table_too_big)', $s === 409 && ($b['error']['code'] ?? '') === 'table_too_big', ($b['error']['code'] ?? '') . " HTTP $s");
[$s, $b] = http('POST', "$K/reservations", ['table' => $free, 'date' => $day, 'time' => $resTime, 'party_size' => 2], bearer($student));
$rsv = $b['reservation']['ref'] ?? null;
check("table $free reserved", $s === 201 && $rsv, json_encode($b['error'] ?? "HTTP $s"));
[$s] = http('POST', "$K/reservations", ['table' => $free, 'date' => $day, 'time' => $resTime, 'party_size' => 2], bearer($student2));
check('same table and time refused for someone else (409)', $s === 409, "HTTP $s");
[$s, $b] = http('GET', "$K/seller/tables?date=$day", null, bearer($staff1));
$onMap = false;
foreach ($b['tables'] ?? [] as $t) {
    foreach ($t['code'] === $free ? $t['slots'] : [] as $cell) {
        $onMap = $onMap || $cell['reservation_ref'] === $rsv;
    }
}
check('reservation shows on the store console map', $onMap);

// Food for the table: pickup has to be around the table time (30 min before to 15 min after).
[$s, $b] = http('POST', "$K/orders", ['items' => [['sku' => $sku, 'qty' => 1]], 'pickup_date' => $day, 'pickup_time' => $foodBad, 'payment_method' => 'counter', 'reservation_ref' => $rsv], bearer($student));
check("food for a $resLabel table with a $foodBad pickup is refused (409 reservation_mismatch)", $s === 409 && ($b['error']['code'] ?? '') === 'reservation_mismatch', ($b['error']['code'] ?? '') . " HTTP $s");
[$s, $b] = http('POST', "$K/orders", ['items' => [['sku' => $sku, 'qty' => 1]], 'pickup_date' => $day, 'pickup_time' => $foodOk, 'payment_method' => 'counter', 'reservation_ref' => $rsv], bearer($student));
$tableOrder = $b['checkout']['orders'][0]['ref'] ?? null;
check("food for the table with a $foodOk pickup is accepted", $s === 201 && ($b['checkout']['table']['code'] ?? '') === $free, json_encode($b['error'] ?? "HTTP $s"));

// Daily limit: fill up to the limit for today, then one more is refused.
$maxPerDay = (int) ($config['reservations']['max_per_day'] ?? 2);
[$s, $mine] = http('GET', "$K/reservations", null, bearer($student));
$held = array_values(array_filter($mine['upcoming'] ?? [], fn($r) => $r['date'] === $day));
$haveToday = count($held);
$held = array_map(fn($r) => [$r['time'], $r['end_time']], $held);
$extra = [];
$limitHit = null;
foreach ($future as $time) {
    $end = date('H:i', strtotime("2000-01-01 $time") + 45 * 60);
    foreach ($held as [$hs, $he]) {
        if ($time < $he && $end > $hs) continue 2;   // overlaps a table this student already has
    }
    $held[] = [$time, $end];
    [$s, $avt] = http('GET', "$K/tables/availability?date=$day&time=$time&party=2");
    $t = array_values(array_filter($avt['tables'] ?? [], fn($t) => $t['status'] === 'free' && $t['fits']))[0]['code'] ?? null;
    [$s, $b] = http('POST', "$K/reservations", ['table' => $t, 'date' => $day, 'time' => $time, 'party_size' => 2], bearer($student));
    if ($s === 201) { $extra[] = $b['reservation']['ref']; continue; }
    $limitHit = [$s, $b['error']['code'] ?? '', $haveToday + count($extra)];
    break;
}
check("more than $maxPerDay tables a day is refused (409 daily_limit)", $limitHit !== null && $limitHit[0] === 409 && $limitHit[1] === 'daily_limit' && $limitHit[2] === $maxPerDay, json_encode($limitHit));
foreach ($extra as $x) {
    http('DELETE', "$K/reservations/$x", null, bearer($student));
}

[$s, $b] = http('GET', "$K/reservations/$rsv", null, bearer($student));
check('the reservation lists its food order', in_array($tableOrder, $b['reservation']['orders'] ?? [], true), json_encode($b['reservation']['orders'] ?? null));
[$s, $b] = http('DELETE', "$K/reservations/$rsv", null, bearer($student));
check('reservation cancelled; its food order becomes takeout', $s === 200 && in_array($tableOrder, $b['orders_now_takeout'] ?? [], true), "HTTP $s");
[$s, $b] = http('GET', "$K/orders/$tableOrder", null, bearer($student));
check('the order no longer has a table', $s === 200 && array_key_exists('table', $b['order'] ?? []) && $b['order']['table'] === null && $b['order']['status'] === 'pending',
    json_encode($b['order'] ?? "HTTP $s"));
http('POST', "$K/orders/$tableOrder/cancel", null, bearer($student));

afterReservations:

// ------------------------------------------------------------------ CRM feedback
section('Feedback tickets (CRM module): student → admin reply → student');
[$s, $b] = http('POST', "$K/feedback", ['category' => 'order_issue', 'rating' => 3, 'message' => 'Smoke test: the order was a bit late.', 'order_ref' => $ref], bearer($student));
$fb = $b['feedback'] ?? [];
$ticketNo = $fb['ticket_no'] ?? '';
check('feedback saved (201)', $s === 201 && !empty($fb['id']), "HTTP $s " . json_encode($b['error'] ?? null));
check('…as a ticket with a number', (bool) preg_match('/^TCK-\d{4,}$/', $ticketNo), json_encode($ticketNo));
[$s] = http('POST', "$K/feedback", ['category' => 'complaint', 'message' => 'Not my order', 'order_ref' => 'KTN-00000'], bearer($student));
check("feedback about someone else's order is refused (422)", $s === 422, "HTTP $s");
[$s, $html] = admin('tickets.php?no=' . rawurlencode($ticketNo));
check('the admin sees the ticket, with its order', $s === 200 && str_contains($html, $ticketNo) && str_contains($html, $ref), "HTTP $s");
[$s, $html] = adminPost('tickets.php?no=' . rawurlencode($ticketNo), ['action' => 'update', 'ticket_no' => $ticketNo, 'status' => 'resolved', 'reply' => '']);
check('resolving without a reply is refused', str_contains(flashText($html), 'Write a reply'), flashText($html));
$reply = 'Smoke test reply ' . bin2hex(random_bytes(3));
[$s, $html] = adminPost('tickets.php?no=' . rawurlencode($ticketNo), ['action' => 'update', 'ticket_no' => $ticketNo, 'status' => 'resolved', 'reply' => $reply]);
check('the admin replies and resolves it', str_contains(flashText($html), "Saved $ticketNo (Resolved)"), flashText($html));
[$s, $b] = http('GET', "$K/feedback", null, bearer($student));
$mine = array_values(array_filter($b['feedback'] ?? [], fn($f) => $f['id'] === ($fb['id'] ?? null)))[0] ?? [];
check('the student sees the reply and "resolved"', ($mine['reply'] ?? '') === $reply && ($mine['status'] ?? '') === 'resolved', json_encode([$mine['status'] ?? null, $mine['reply'] ?? null]));
[$s, $html] = admin('index.php');
check('the reply email is in Recent emails', str_contains($html, 'feedback reply'), "HTTP $s");

// ------------------------------------------------------------------ QR codes (external QR API)
section('QR codes');
[$s] = http('GET', "$K/qr?data=KTN-SMOKE");
check('QR without signing in → 401', $s === 401, "HTTP $s");
[$s, $b] = http('GET', "$K/qr?data=" . rawurlencode('<script>'), null, bearer($student));
check('QR refuses odd text (422)', $s === 422, "HTTP $s");
[$s, $b] = http('GET', "$K/qr?data=KTN-SMOKE", null, bearer($student));
check('QR code made by the QR API', $s === 200 && str_starts_with($b['image'] ?? '', 'data:image/svg+xml;base64,'), ($b['error']['message'] ?? '') . " HTTP $s");
[$s, $b] = http('GET', "$K/qr?data=KTN-SMOKE", null, bearer($student));
check('the same QR again comes from Kantina\'s copy', $s === 200 && ($b['cached'] ?? false) === true, "HTTP $s");
[$s, $b] = http('GET', "$K/qr?data=KTN-99999", null, bearer($student));
check('an order QR holds the store console scan link (#112)', $s === 200 && str_ends_with($b['content'] ?? '', '/seller/scan.html?ref=KTN-99999'), $b['content'] ?? "HTTP $s");
[$s, $b] = http('GET', "$K/qr?data=21-0942", null, bearer($student));
check('a student ID QR stays plain text', $s === 200 && ($b['content'] ?? '') === '21-0942', $b['content'] ?? "HTTP $s");
[$s, $b] = http('GET', "$K/seller/orders", null, bearer($staff1));
check('board orders include checkout_ref (for receipt QR scans)', $s === 200 && (!($b['orders'] ?? []) || isset($b['orders'][0]['checkout_ref'])), "HTTP $s");

// ------------------------------------------------------------------ analytics + status
section('Store console analytics');
[$s, $b] = http('GET', "$K/seller/analytics?range=7", null, bearer($staff1));
check('analytics come from the sales ledger', $s === 200 && ($b['source'] ?? '') === 'ledger' && ($b['orders'] ?? 0) > 0, "HTTP $s");
check('…with app and walk-in sales', isset($b['by_channel']['kantina'], $b['by_channel']['walk_in']), json_encode(array_keys($b['by_channel'] ?? [])));
[$s] = http('GET', "$K/seller/analytics?range=7", null, bearer($student));
check('student on analytics → 403', $s === 403, "HTTP $s");
admin('logout.php');
[$s, , $url] = admin('customers.php');
check('after signing out, the admin pages need signing in again', str_ends_with(parse_url($url, PHP_URL_PATH) ?? '', '/login.php'), $url);

theEnd:
echo "\n" . ($failed ? "\033[31m$failed failed\033[0m, " : '') . "\033[32m$passed passed\033[0m\n";
exit($failed ? 1 : 0);
