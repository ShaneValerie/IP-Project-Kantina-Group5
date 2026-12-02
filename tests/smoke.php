<?php
/**
 * End-to-end smoke test for Kantina + ERP + CRM (runs against live servers).
 *
 *   php tests/smoke.php                                   # dev.sh defaults (ports 8000/8001/8002)
 *   php tests/smoke.php http://localhost/IP-Project-Kantina-Group5/kantina \
 *                       http://localhost/IP-Project-Kantina-Group5/erp \
 *                       http://localhost/IP-Project-Kantina-Group5/crm
 *   php tests/smoke.php https://kantina.<domain> https://kantina-erp.<domain> https://kantina-crm.<domain>
 *
 * API keys and webhook secrets are read from erp/config.local.php and
 * crm/config.local.php when present (otherwise the development defaults).
 * It creates a few test orders, one reservation and one feedback message; the orders end
 * up completed or cancelled (the completed one joins the student's CRM history),
 * and the stock it changes in the ERP is put back.
 */
if (PHP_SAPI !== 'cli') {
    exit("Run from the command line.\n");
}
date_default_timezone_set('Asia/Manila');   // same clock as the apps ("tomorrow" = the canteen's tomorrow)

$K = rtrim($argv[1] ?? 'http://localhost:8000', '/') . '/api';
$E = rtrim($argv[2] ?? 'http://localhost:8001', '/') . '/api/v1';
$C = rtrim($argv[3] ?? 'http://localhost:8002', '/') . '/api/v1';
$root = dirname(__DIR__);
$cfg = function (string $app) use ($root): array {
    $base = require "$root/$app/config.php";
    $local = "$root/$app/config.local.php";
    return is_file($local) ? array_replace_recursive($base, require $local) : $base;
};
$erpCfg = $cfg('erp');
$crmCfg = $cfg('crm');
$ERP_KEY = $erpCfg['api_keys']['kantina'];
$ERP_SECRET = $erpCfg['webhook_secret'];
$CRM_KEY = $crmCfg['api_keys']['kantina'];
$CRM_SECRET = $crmCfg['webhook_secret'];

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

function bearer(?string $token): array
{
    return $token ? ['Authorization' => "Bearer $token"] : [];
}

function signed(string $secret, array $payload): array
{
    $body = json_encode($payload);
    $t = time();
    return [$body, ['X-Kantina-Signature' => "t=$t,v1=" . hash_hmac('sha256', "$t.$body", $secret)]];
}

echo "Kantina smoke test\n  Kantina $K\n  ERP     $E\n  CRM     $C\n";

// ------------------------------------------------------------------ health
section('Health');
foreach (['Kantina' => "$K/health", 'ERP' => "$E/health", 'CRM' => "$C/health"] as $name => $url) {
    [$s, $b, $err] = http('GET', $url);
    check("$name is up", $s === 200 && !empty($b['ok']), $err ?? "HTTP $s");
}
[$s] = http('GET', substr($K, 0, -strlen('/api')) . '/api/docs/');
check('API docs page loads', $s === 200, "HTTP $s");

// ------------------------------------------------------------------ auth
section('Authentication & access control');
[$s, $b] = http('POST', "$K/auth/login", ['login' => '21-0942', 'password' => 'kantina123']);
$student = $b['token'] ?? null;
check('student signs in', $s === 200 && $student, "HTTP $s");
[$s, $b] = http('POST', "$K/auth/login", ['login' => '22-1188', 'password' => 'kantina123']);
$student2 = $b['token'] ?? null;
[$s, $b] = http('POST', "$K/auth/staff/login", ['account' => 'stall-01', 'password' => 'kantina123']);
$staff1 = $b['token'] ?? null;
check("staff signs in (Lola's Silog)", $s === 200 && $staff1, "HTTP $s");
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
if (!$student || !$staff1 || !$staff2 || !$student2) {
    exit("\nCannot continue without sign-in. Did you import the demo data (php database/install.php)?\n");
}

// ------------------------------------------------------------------ catalog
section('Catalog (Kantina content + ERP prices)');
[$s, $b] = http('GET', "$K/stalls");
check('stalls listed', $s === 200 && count($b['stalls'] ?? []) >= 4, "HTTP $s");
[$s, $menu] = http('GET', "$K/stalls/lolas-silog/menu");
check("Lola's Silog menu has sections", $s === 200 && !empty($menu['sections']), "HTTP $s");

// Dish search behind the home page search bar
[$s, $b] = http('GET', "$K/menu-items?q=tapsilog");
$found = array_values(array_filter($b['items'] ?? [], fn($i) => $i['sku'] === 'LS-TAPSILOG'));
check('dish search finds Tapsilog with its stall', $s === 200 && $found && ($found[0]['stall']['name'] ?? '') === "Lola's Silog", "HTTP $s");
[$s, $b] = http('GET', "$K/menu-items?q=a");
check('one letter searches nothing', $s === 200 && ($b['items'] ?? null) === [], "HTTP $s");
[$s, $b] = http('GET', "$K/menu-items?q=" . rawurlencode('%'));
check('a lone % is searched for, not used as a wildcard', $s === 200 && ($b['items'] ?? null) === [], "HTTP $s " . count($b['items'] ?? []));
[$s, $b] = http('GET', "$K/menu-items?q=rice");
$addons = array_filter($b['items'] ?? [], fn($i) => $i['type'] !== 'menu');
check('dish search leaves out add-ons', $s === 200 && !$addons && count($b['items'] ?? []) > 0, "HTTP $s");
$sku = 'LS-TAPSILOG';
[$s, $erpProduct] = http('GET', "$E/products/$sku", null, ['X-Api-Key' => $ERP_KEY]);
check('ERP product readable with API key', $s === 200, "HTTP $s");
[$s] = http('GET', "$E/products/$sku");
check('ERP rejects calls without API key (401)', $s === 401, "HTTP $s");
$stockBefore = (int) ($erpProduct['product']['stock'] ?? 0);
if ($stockBefore < 3) {
    http('POST', "$E/stock-adjustments", ['sku' => $sku, 'qty_change' => 20, 'note' => 'smoke test restock'], ['X-Api-Key' => $ERP_KEY]);
    $stockBefore += 20;
    sleep(1);
}

// ------------------------------------------------------------------ ordering
section('Ordering → ERP sales orders');
// qty=5: a slot with room for a few more items (each run leaves a couple of completed orders behind)
[$s, $slots] = http('GET', "$K/pickup-slots?stalls=lolas-silog&qty=5");
$slot = null;
foreach ($slots['periods'] ?? [] as $p) {
    foreach ($p['slots'] as $sl) {
        if ($sl['available']) { $slot = $sl['time']; break 2; }
    }
}
check('a pickup slot is available', $slot !== null, 'no free slot found');
$date = $slots['date'] ?? date('Y-m-d');
[$s, $b] = http('POST', "$K/orders", ['items' => [['sku' => $sku, 'qty' => 1]], 'pickup_date' => $date, 'pickup_time' => $slot, 'payment_method' => 'gcash'], bearer($student));
$checkout = $b['checkout'] ?? null;
$ref = $checkout['orders'][0]['ref'] ?? null;
$orderId = $checkout['orders'][0]['id'] ?? null;
check('order placed (201)', $s === 201 && $ref, json_encode($b['error'] ?? "HTTP $s"));
[$s, $so] = http('GET', "$E/sales-orders/$ref", null, ['X-Api-Key' => $ERP_KEY]);
check('ERP received the sales order', $s === 200 && ($so['sales_order']['status'] ?? '') === 'open', "HTTP $s");
[$s, $p] = http('GET', "$E/products/$sku", null, ['X-Api-Key' => $ERP_KEY]);
check('ERP stock went down by 1', ($p['product']['stock'] ?? -1) === $stockBefore - 1, ($p['product']['stock'] ?? '?') . " vs expected " . ($stockBefore - 1));
[$s, $b] = http('POST', "$K/payments/{$checkout['ref']}/confirm", ['result' => 'authorized'], bearer($student));
check('demo GCash payment confirmed', $s === 200 && ($b['checkout']['payment_status'] ?? '') === 'paid', "HTTP $s");
[$s, $so] = http('GET', "$E/sales-orders/$ref", null, ['X-Api-Key' => $ERP_KEY]);
check('ERP sales order is paid', ($so['sales_order']['status'] ?? '') === 'paid', $so['sales_order']['status'] ?? "HTTP $s");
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

section('CRM: history of completed orders');
[$s, $b] = http('GET', "$C/customers/" . ($me['user']['id'] ?? 0), null, ['X-Api-Key' => $CRM_KEY]);
$inCrm = false;
foreach ($b['interactions'] ?? [] as $i) {
    $inCrm = $inCrm || ($i['type'] === 'order_completed' && $i['ref'] === $ref);
}
check('the CRM recorded the completed order', $s === 200 && $inCrm, "HTTP $s");
section('Cancelling returns stock to the ERP');
[$s, $b] = http('POST', "$K/orders", ['items' => [['sku' => $sku, 'qty' => 2]], 'pickup_date' => $date, 'pickup_time' => $slot, 'payment_method' => 'counter'], bearer($student));
$ref2 = $b['checkout']['orders'][0]['ref'] ?? null;
check('counter order placed', $s === 201 && $ref2, "HTTP $s");
[$s] = http('POST', "$K/orders/$ref2/cancel", null, bearer($student));
check('student cancels it', $s === 200, "HTTP $s");
[$s, $so] = http('GET', "$E/sales-orders/$ref2", null, ['X-Api-Key' => $ERP_KEY]);
check('ERP sales order cancelled', ($so['sales_order']['status'] ?? '') === 'cancelled', $so['sales_order']['status'] ?? "HTTP $s");
[$s, $p] = http('GET', "$E/products/$sku", null, ['X-Api-Key' => $ERP_KEY]);
check('ERP stock restored', ($p['product']['stock'] ?? -1) === $stockBefore - 1, ($p['product']['stock'] ?? '?') . ' vs ' . ($stockBefore - 1));

section('Stock checks (ERP stock change → webhook → Kantina)');
$lowSku = 'LS-LONGSILOG';
[$s, $p] = http('GET', "$E/products/$lowSku", null, ['X-Api-Key' => $ERP_KEY]);
$originalStock = (int) ($p['product']['stock'] ?? 0);
[$s] = http('PATCH', "$E/products/$lowSku", ['stock' => 1], ['X-Api-Key' => $ERP_KEY]);
check('ERP stock set to 1', $s === 200, "HTTP $s");
[$s, $b] = http('GET', "$K/menu-items/$lowSku");
check('Kantina received the new stock by webhook', ($b['item']['stock'] ?? null) === 1, 'stock ' . json_encode($b['item']['stock'] ?? null));
[$s, $b] = http('POST', "$K/orders", ['items' => [['sku' => $lowSku, 'qty' => 2]], 'pickup_date' => $date, 'pickup_time' => $slot, 'payment_method' => 'gcash'], bearer($student));
check('ordering more than the stock is refused (409 sold_out)', $s === 409 && ($b['error']['code'] ?? '') === 'sold_out', "HTTP $s " . ($b['error']['code'] ?? ''));
if ($s === 201) {
    http('POST', "$K/payments/{$b['checkout']['ref']}/confirm", ['result' => 'cancelled'], bearer($student));
}
http('PATCH', "$E/products/$lowSku", ['stock' => $originalStock], ['X-Api-Key' => $ERP_KEY]);

section('Payments after cancellations');
[$s, $b] = http('POST', "$K/orders", ['items' => [['sku' => $sku, 'qty' => 1], ['sku' => 'KK-ICED-COFFEE', 'qty' => 1]], 'pickup_date' => $date, 'pickup_time' => $slot, 'payment_method' => 'gcash'], bearer($student));
$multi = $b['checkout'] ?? null;
check('two-stall GCash checkout placed', $s === 201 && count($multi['orders'] ?? []) === 2, "HTTP $s");
$coffee = null;
$keep = null;
foreach ($multi['orders'] ?? [] as $o) {
    if ($o['stall']['id'] === 'kape-kanto') { $coffee = $o; } else { $keep = $o; }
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
[$s, $b] = http('POST', "$K/orders", ['items' => [['sku' => $sku, 'qty' => 1], ['sku' => 'KK-ICED-COFFEE', 'qty' => 1]], 'pickup_date' => $date, 'pickup_time' => $slot, 'payment_method' => 'gcash'], bearer($student));
$rc = $b['checkout'] ?? [];
http('POST', "$K/payments/" . ($rc['ref'] ?? 'none') . '/confirm', ['result' => 'authorized'], bearer($student));
$rCoffee = $rSilog = null;
foreach ($rc['orders'] ?? [] as $o) {
    if ($o['stall']['id'] === 'kape-kanto') { $rCoffee = $o; } else { $rSilog = $o; }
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
[$s, $so] = http('GET', "$E/sales-orders/" . ($pcOrder['ref'] ?? 'none'), null, ['X-Api-Key' => $ERP_KEY]);
check('…and the ERP sale is not paid yet', ($so['sales_order']['status'] ?? '') === 'open', $so['sales_order']['status'] ?? "HTTP $s");
http('PATCH', "$K/seller/orders/" . ($pcOrder['id'] ?? 0) . '/status', ['status' => 'ready'], bearer($staff1));
[$s, $b] = http('PATCH', "$K/seller/orders/" . ($pcOrder['id'] ?? 0) . '/status', ['status' => 'unclaimed'], bearer($staff1));
check('"not picked up" before 30 minutes after pickup is refused (409 too_early)', $s === 409 && ($b['error']['code'] ?? '') === 'too_early', ($b['error']['code'] ?? '') . " HTTP $s");
[$s, $b] = http('PATCH', "$K/seller/orders/" . ($pcOrder['id'] ?? 0) . '/status', ['status' => 'completed'], bearer($staff1));
check('picked up: the order is paid now', $s === 200 && ($b['order']['paid'] ?? false) === true && ($b['order']['collect'] ?? 1) == 0, json_encode($b['order'] ?? "HTTP $s"));
[$s, $so] = http('GET', "$E/sales-orders/" . ($pcOrder['ref'] ?? 'none'), null, ['X-Api-Key' => $ERP_KEY]);
check('the ERP sales order is paid when it is picked up', ($so['sales_order']['status'] ?? '') === 'paid', $so['sales_order']['status'] ?? "HTTP $s");
[$s, $b] = http('GET', "$K/orders/" . ($pcOrder['ref'] ?? 'none'), null, bearer($student));
$last = end($b['order']['timeline']);
check('tracking shows payment as the last step', ($b['order']['payment_status'] ?? '') === 'paid' && ($last['title'] ?? '') === 'Paid and picked up', json_encode($last));

// Two stalls, pay at pickup: one is picked up, the other cancelled → the checkout is paid (what was collected).
[$s, $b] = http('POST', "$K/orders", ['items' => [['sku' => $sku, 'qty' => 1], ['sku' => 'KK-ICED-COFFEE', 'qty' => 1]], 'pickup_date' => $date, 'pickup_time' => $slot, 'payment_method' => 'counter'], bearer($student));
$two = $b['checkout'] ?? [];
$twoSilog = $twoCoffee = null;
foreach ($two['orders'] ?? [] as $o) {
    if ($o['stall']['id'] === 'kape-kanto') { $twoCoffee = $o; } else { $twoSilog = $o; }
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
[$s, $b] = http('GET', "$K/integrations/status", null, bearer($staff1));
$mailed = false;
foreach ($b['notifications'] ?? [] as $n) {
    $mailed = $mailed || ($n['kind'] === 'order_cancelled' && str_contains($n['subject'], '#' . ($gc['orders'][0]['id'] ?? 'x')));
}
check('the student is emailed when the stall cancels', $mailed, json_encode(array_slice($b['notifications'] ?? [], 0, 2)));
http('POST', "$K/seller/refunds/" . ($gc['orders'][0]['id'] ?? 0), ['note' => 'smoke test'], bearer($staff1));

// ------------------------------------------------------------------ kitchen capacity (items, not orders)
section('Pickup slots count food items');
$capItems = [['sku' => 'KK-ICED-COFFEE', 'qty' => 20], ['sku' => 'KK-HOT-BREWED', 'qty' => 5]];   // 25 drinks: more than the 20-item limit
$tomorrowCap = date('Y-m-d', strtotime('+1 day'));
$restocked = [];
foreach ($capItems as $ci) {
    [$s, $p] = http('GET', "$E/products/{$ci['sku']}", null, ['X-Api-Key' => $ERP_KEY]);
    if ((int) ($p['product']['stock'] ?? 0) < $ci['qty']) {
        http('POST', "$E/stock-adjustments", ['sku' => $ci['sku'], 'qty_change' => 30, 'note' => 'smoke test restock'], ['X-Api-Key' => $ERP_KEY]);
        $restocked[] = $ci['sku'];
    }
}
if ($restocked) sleep(2);
// An empty slot tomorrow: with qty above the limit, only empty slots come back available.
[, $b] = http('GET', "$K/pickup-slots?stalls=kape-kanto&qty=21&date=$tomorrowCap");
$capSlot = null;
foreach ($b['periods'] ?? [] as $per) {
    foreach ($per['slots'] as $sl) {
        if ($sl['available']) $capSlot = $sl['time'];   // the last empty one of the day
    }
}
$slotFree = function (string $time, int $qty) use ($K, $tomorrowCap): ?bool {
    [, $b] = http('GET', "$K/pickup-slots?stalls=kape-kanto&qty=$qty&date=$tomorrowCap");
    foreach ($b['periods'] ?? [] as $per) {
        foreach ($per['slots'] as $sl) {
            if ($sl['time'] === $time) return $sl['available'];
        }
    }
    return null;
};
$capSlot = $capSlot ?? '18:45';
check('an empty slot takes an order bigger than the limit (25 drinks)', $slotFree($capSlot, 25) === true, "$capSlot " . json_encode($slotFree($capSlot, 25)));
[$s, $b] = http('POST', "$K/orders", ['items' => $capItems, 'pickup_date' => $tomorrowCap, 'pickup_time' => $capSlot, 'payment_method' => 'counter'], bearer($student2));
$big = $b['checkout']['orders'][0]['ref'] ?? null;
check('25 drinks ordered for one slot', $s === 201 && $big, json_encode($b['error'] ?? "HTTP $s"));
check('that slot is now full, even for 1 more item', $slotFree($capSlot, 1) === false, json_encode($slotFree($capSlot, 1)));
[$s, $b] = http('POST', "$K/orders", ['items' => [['sku' => 'KK-ICED-COFFEE', 'qty' => 1]], 'pickup_date' => $tomorrowCap, 'pickup_time' => $capSlot, 'payment_method' => 'counter'], bearer($student));
check('ordering into it is refused (409 slot_full)', $s === 409 && ($b['error']['code'] ?? '') === 'slot_full', ($b['error']['code'] ?? '') . " HTTP $s");
http('POST', "$K/orders/$big/cancel", null, bearer($student2));
check('after cancelling, the slot is free again', $slotFree($capSlot, 1) === true);
foreach ($restocked as $rs) {   // put the stock back the way it was
    http('POST', "$E/stock-adjustments", ['sku' => $rs, 'qty_change' => -30, 'note' => 'smoke test: undo restock'], ['X-Api-Key' => $ERP_KEY]);
}

// ------------------------------------------------------------------ menu editing
section('Store console menu editing (content → Kantina, price → ERP)');
[$s, $b] = http('GET', "$K/menu-items/$sku");
$original = $b['item'] ?? [];
$marker = 'Smoke test ' . date('H:i:s');
[$s, $b] = http('PATCH', "$K/seller/menu/$sku", ['description' => $marker, 'price' => $original['price'] + 1], bearer($staff1));
check('staff can edit their own menu item', $s === 200, "HTTP $s");
[$s, $b] = http('GET', "$K/menu-items/$sku");
check('students see the new description', ($b['item']['description'] ?? '') === $marker, $b['item']['description'] ?? "HTTP $s");
[$s, $p] = http('GET', "$E/products/$sku", null, ['X-Api-Key' => $ERP_KEY]);
check('the new price is saved in the ERP', ($p['product']['price'] ?? null) == $original['price'] + 1, json_encode($p['product']['price'] ?? null));
[$s] = http('PATCH', "$K/seller/menu/$sku", ['description' => 'not mine'], bearer($staff2));
check("another stall can't edit the item (404)", $s === 404, "HTTP $s");
http('PATCH', "$K/seller/menu/$sku", ['description' => $original['description'], 'price' => $original['price']], bearer($staff1));

// ------------------------------------------------------------------ stall settings
section('Stall settings');
[$s, $b] = http('GET', "$K/seller/stall", null, bearer($staff1));
$stallBefore = $b['stall'] ?? [];
check('staff reads their own stall settings', $s === 200 && ($stallBefore['id'] ?? '') === 'lolas-silog', "HTTP $s");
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
[$s, $b] = http('GET', "$K/stalls/lolas-silog");
check('students see the stall as closed, with the note', ($b['stall']['accepts_orders'] ?? true) === false && ($b['stall']['status_text'] ?? '') === 'Back tomorrow (smoke test)', $b['stall']['status_text'] ?? "HTTP $s");
[$s, $b] = http('POST', "$K/orders", ['items' => [['sku' => $sku, 'qty' => 1]], 'pickup_date' => $date, 'pickup_time' => $slot, 'payment_method' => 'counter'], bearer($student));
check('ordering from a closed stall is refused (409)', $s === 409, ($b['error']['code'] ?? '') . " HTTP $s");

[$s, $b] = http('PATCH', "$K/seller/stall", ['opens_at' => '07:00', 'closes_at' => '09:00'], bearer($staff1));
check('staff changes the opening hours', $s === 200 && ($b['stall']['closes_at'] ?? '') === '09:00', "HTTP $s");
[$s, $b] = http('GET', "$K/stalls/lolas-silog");
check('students see the new hours', ($b['stall']['opens_at'] ?? '') === '07:00' && ($b['stall']['closes_at'] ?? '') === '09:00', ($b['stall']['closes_at'] ?? '') . " HTTP $s");

$kapeBefore = http('GET', "$K/seller/stall", null, bearer($staff2))[1]['stall'] ?? [];
[$s, $b] = http('PATCH', "$K/seller/stall", ['description' => 'Smoke test ' . date('H:i:s')], bearer($staff2));
check('another stall\'s PATCH changes Kape Kanto, not Lola\'s Silog', $s === 200 && ($b['stall']['id'] ?? '') === 'kape-kanto'
    && (http('GET', "$K/stalls/lolas-silog")[1]['stall']['description'] ?? '') === ($stallBefore['description'] ?? null), "HTTP $s");
http('PATCH', "$K/seller/stall", ['description' => $kapeBefore['description'] ?? ''], bearer($staff2));

// Put Lola's Silog back the way it was.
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

section('ERP webhooks: signatures and duplicates');
[$s, $p] = http('GET', "$E/products/$sku", null, ['X-Api-Key' => $ERP_KEY]);
[$body, $headers] = signed($ERP_SECRET, ['id' => 'evt_smoke_' . bin2hex(random_bytes(6)), 'event' => 'product.updated', 'source' => 'erp', 'created_at' => date('c'), 'data' => ['product' => $p['product'] ?? []]]);
[$s] = http('POST', "$K/integrations/erp/webhook", $body, $headers);
check('signed ERP webhook accepted', $s === 200, "HTTP $s");
[$s, $b] = http('POST', "$K/integrations/erp/webhook", $body, $headers);
check('same event again is ignored as a duplicate', $s === 200 && ($b['status'] ?? '') === 'duplicate', "HTTP $s " . ($b['status'] ?? ''));
[$s] = http('POST', "$K/integrations/erp/webhook", '{"id":"evt_fake","event":"product.updated","data":{}}', ['X-Kantina-Signature' => 't=' . time() . ',v1=' . str_repeat('0', 64)]);
check('webhook with a forged signature is rejected (401)', $s === 401, "HTTP $s");

// ------------------------------------------------------------------ reservations
section('Reservations');
$tomorrow = date('Y-m-d', strtotime('+1 day'));
[$s, $av] = http('GET', "$K/tables/availability?date=$tomorrow&time=14:30&party=2");
$free = null;
$bigFree = null;
foreach ($av['tables'] ?? [] as $t) {
    if ($t['status'] === 'free' && $t['fits'] && $free === null) { $free = $t['code']; }
    if ($t['status'] === 'free' && $t['seats'] === 6 && $bigFree === null) { $bigFree = $t; }
}
check('availability lists a free table', $free !== null, "HTTP $s");
check('a 6-seat table is marked too big for 2 people', ($bigFree['fit_issue'] ?? '') === 'too_big' && ($bigFree['min_party'] ?? 0) === 3, json_encode($bigFree));
[$s, $b] = http('POST', "$K/reservations", ['table' => $bigFree['code'] ?? 'T-07', 'date' => $tomorrow, 'time' => '14:30', 'party_size' => 1], bearer($student));
check('1 person on a 6-seat table is refused (409 table_too_big)', $s === 409 && ($b['error']['code'] ?? '') === 'table_too_big', ($b['error']['code'] ?? '') . " HTTP $s");
[$s, $b] = http('POST', "$K/reservations", ['table' => $free, 'date' => $tomorrow, 'time' => '14:30', 'party_size' => 2], bearer($student));
$rsv = $b['reservation']['ref'] ?? null;
check("table $free reserved", $s === 201 && $rsv, json_encode($b['error'] ?? "HTTP $s"));
[$s] = http('POST', "$K/reservations", ['table' => $free, 'date' => $tomorrow, 'time' => '14:30', 'party_size' => 2], bearer($student2));
check('same table and time refused for someone else (409)', $s === 409, "HTTP $s");
[$s, $b] = http('GET', "$K/seller/tables?date=$tomorrow", null, bearer($staff1));
$onMap = false;
foreach ($b['tables'] ?? [] as $t) {
    foreach ($t['code'] === $free ? $t['slots'] : [] as $cell) {
        $onMap = $onMap || $cell['reservation_ref'] === $rsv;
    }
}
check('reservation shows on the store console map', $onMap);

// Food for the table: pickup has to be around the table time (30 min before to 15 min after).
[$s, $b] = http('POST', "$K/orders", ['items' => [['sku' => $sku, 'qty' => 1]], 'pickup_date' => $tomorrow, 'pickup_time' => '17:00', 'payment_method' => 'counter', 'reservation_ref' => $rsv], bearer($student));
check('food for a 2:30 PM table with a 5 PM pickup is refused (409 reservation_mismatch)', $s === 409 && ($b['error']['code'] ?? '') === 'reservation_mismatch', ($b['error']['code'] ?? '') . " HTTP $s");
[$s, $b] = http('POST', "$K/orders", ['items' => [['sku' => $sku, 'qty' => 1]], 'pickup_date' => $tomorrow, 'pickup_time' => '14:15', 'payment_method' => 'counter', 'reservation_ref' => $rsv], bearer($student));
$tableOrder = $b['checkout']['orders'][0]['ref'] ?? null;
check('food for the table with a 2:15 PM pickup is accepted', $s === 201 && ($b['checkout']['table']['code'] ?? '') === $free, json_encode($b['error'] ?? "HTTP $s"));

// Daily limit: fill up to the limit for tomorrow, then one more is refused.
$maxPerDay = (int) ($cfg('kantina')['reservations']['max_per_day'] ?? 2);
[$s, $mine] = http('GET', "$K/reservations", null, bearer($student));
$held = array_values(array_filter($mine['upcoming'] ?? [], fn($r) => $r['date'] === $tomorrow));
$haveTomorrow = count($held);
$held = array_map(fn($r) => [$r['time'], $r['end_time']], $held);
$extra = [];
$limitHit = null;
foreach ($av['slots'] ?? [] as $time) {
    $end = date('H:i', strtotime("2000-01-01 $time") + 45 * 60);
    foreach ($held as [$hs, $he]) {
        if ($time < $he && $end > $hs) continue 2;   // overlaps a table this student already has
    }
    $held[] = [$time, $end];
    [$s, $avt] = http('GET', "$K/tables/availability?date=$tomorrow&time=$time&party=2");
    $t = array_values(array_filter($avt['tables'] ?? [], fn($t) => $t['status'] === 'free' && $t['fits']))[0]['code'] ?? null;
    [$s, $b] = http('POST', "$K/reservations", ['table' => $t, 'date' => $tomorrow, 'time' => $time, 'party_size' => 2], bearer($student));
    if ($s === 201) { $extra[] = $b['reservation']['ref']; continue; }
    $limitHit = [$s, $b['error']['code'] ?? '', $haveTomorrow + count($extra)];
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

// ------------------------------------------------------------------ CRM feedback
section('CRM: feedback → tickets, replies by webhook');
[$s, $b] = http('POST', "$K/feedback", ['category' => 'order_issue', 'rating' => 3, 'message' => 'Smoke test: the order was a bit late.', 'order_ref' => $ref], bearer($student));
$fb = $b['feedback'] ?? [];
check('feedback saved (201)', $s === 201 && !empty($fb['id']), "HTTP $s " . json_encode($b['error'] ?? null));
check('feedback became a CRM ticket', !empty($fb['ticket_no']), json_encode($fb['status_label'] ?? null));
[$s, $t] = http('GET', "$C/tickets/" . ($fb['ref'] ?? 'none'), null, ['X-Api-Key' => $CRM_KEY]);
check('the CRM has the ticket for this order', $s === 200 && ($t['ticket']['order_ref'] ?? '') === $ref, "HTTP $s");
[$s] = http('POST', "$K/feedback", ['category' => 'complaint', 'message' => 'Not my order', 'order_ref' => 'KTN-00000'], bearer($student));
check("feedback about someone else's order is refused (422)", $s === 422, "HTTP $s");
$reply = 'Smoke test reply ' . bin2hex(random_bytes(3));
[$body, $headers] = signed($CRM_SECRET, ['id' => 'evt_smoke_' . bin2hex(random_bytes(6)), 'event' => 'ticket.updated', 'source' => 'crm', 'created_at' => date('c'),
    'data' => ['ticket' => ['external_ref' => $fb['ref'] ?? '', 'ticket_no' => $fb['ticket_no'] ?? '', 'status' => 'resolved', 'reply' => $reply]]]);
[$s] = http('POST', "$K/integrations/crm/webhook", $body, $headers);
check('signed CRM ticket.updated webhook accepted', $s === 200, "HTTP $s");
[$s, $b] = http('GET', "$K/feedback", null, bearer($student));
$mine = array_values(array_filter($b['feedback'] ?? [], fn($f) => $f['id'] === ($fb['id'] ?? null)))[0] ?? [];
check('the student sees the reply and "resolved"', ($mine['reply'] ?? '') === $reply && ($mine['status'] ?? '') === 'resolved', json_encode([$mine['status'] ?? null, $mine['reply'] ?? null]));
[$s] = http('POST', "$K/integrations/crm/webhook", '{"id":"evt_fake","event":"ticket.updated","data":{}}', ['X-Kantina-Signature' => 't=' . time() . ',v1=' . str_repeat('0', 64)]);
check('CRM webhook with a forged signature is rejected (401)', $s === 401, "HTTP $s");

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
section('Analytics & integration status');
[$s, $b] = http('GET', "$K/seller/analytics?range=7", null, bearer($staff1));
check('analytics come from the ERP', $s === 200 && ($b['source'] ?? '') === 'erp' && ($b['orders'] ?? 0) > 0, "HTTP $s");
[$s, $b] = http('GET', "$K/integrations/status", null, bearer($staff1));
check('status page sees the ERP online', !empty($b['erp']['online']), $b['erp']['error'] ?? "HTTP $s");
check('status page sees the CRM online', !empty($b['crm']['online']), $b['crm']['error'] ?? "HTTP $s");
[$s] = http('GET', "$C/whoami");
check('CRM rejects calls without API key (401)', $s === 401, "HTTP $s");
[$s, $b] = http('GET', "$C/whoami", null, ['X-Api-Key' => $CRM_KEY]);
check('CRM accepts Kantina\'s API key', $s === 200 && ($b['client'] ?? '') === 'kantina', "HTTP $s");

echo "\n" . ($failed ? "\033[31m$failed failed\033[0m, " : '') . "\033[32m$passed passed\033[0m\n";
exit($failed ? 1 : 0);
