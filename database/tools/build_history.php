<?php
/**
 * Generates ~5 weeks of past sales for the sales ledger (ERP module) so the
 * analytics pages have real numbers to show. Dates are written relative to the
 * import day (DATE_SUB(CURDATE(), ...)), so the data never goes stale.
 *
 * Usage:  php database/tools/build_history.php
 * Rewrites the block between the GENERATED HISTORY markers in
 * database/kantina.sql. Deterministic (fixed random seed).
 */

mt_srand(2026);

const DAYS_BACK = 35;

$prices = [
    'BP-SISIG' => ['Sisig', 95], 'BP-KATSUDON' => ['Katsudon', 110], 'BP-TAPSILOG' => ['Tapsilog', 85],
    'BP-LONGSILOG' => ['Longsilog', 75], 'BP-BANGSILOG' => ['Bangsilog', 90], 'BP-TOCILOG' => ['Tocilog', 80],
    'BP-ICED-COFFEE' => ['Iced coffee', 60], 'BP-MILO' => ['Milo', 40],
    'BP-ADD-RICE' => ['Extra rice', 15], 'BP-ADD-EGG' => ['Fried egg', 12],
    'BG-BURGER' => ['Burger', 55], 'BG-CHEESEBURGER' => ['Cheeseburger', 70], 'BG-FRIES' => ['Fries', 45],
    'BG-SODA' => ['Soda', 30], 'BG-ADD-CHEESE' => ['Extra cheese', 15], 'BG-ADD-PATTY' => ['Extra patty', 35],
    'PB-PANCIT' => ['Pancit', 55], 'PB-PINAKBET' => ['Pinakbet', 60], 'PB-MENUDO' => ['Menudo', 70],
    'PB-BICOL' => ['Bicol express', 75], 'PB-ISDA' => ['Pritong isda', 65], 'PB-ADD-RICE' => ['Extra rice', 15],
    'SB-LECHON' => ['Lechon', 120], 'SB-LONGGANISA' => ['Longganisa', 60], 'SB-SIOMAI' => ['Siomai (4 pcs)', 40],
    'SB-SODA' => ['Soda', 30], 'SB-ADD-RICE' => ['Extra rice', 15],
];

// stall => [orders per day min, max, open hour, close hour, [sku => weight], [addon skus], [sku => max qty]]
$stalls = [
    'burp'       => [22, 34, 7, 18, ['BP-TAPSILOG' => 24, 'BP-SISIG' => 20, 'BP-KATSUDON' => 14, 'BP-LONGSILOG' => 14, 'BP-TOCILOG' => 10, 'BP-BANGSILOG' => 6, 'BP-ICED-COFFEE' => 18, 'BP-MILO' => 12], ['BP-ADD-RICE', 'BP-ADD-EGG'], 1],
    'burgeran'   => [18, 30, 7, 19, ['BG-BURGER' => 34, 'BG-CHEESEBURGER' => 24, 'BG-FRIES' => 22, 'BG-SODA' => 20], ['BG-ADD-CHEESE', 'BG-ADD-PATTY'], 2],
    'pabugnaone' => [8, 16, 14, 19, ['PB-PANCIT' => 26, 'PB-MENUDO' => 22, 'PB-BICOL' => 18, 'PB-PINAKBET' => 16, 'PB-ISDA' => 18], ['PB-ADD-RICE'], 1],
    'sinugbox'   => [8, 16, 13, 19, ['SB-LECHON' => 26, 'SB-LONGGANISA' => 26, 'SB-SIOMAI' => 28, 'SB-SODA' => 20], ['SB-ADD-RICE'], 4],
];

// Canteen traffic by hour of day
$hourWeights = [7 => 4, 8 => 6, 9 => 5, 10 => 6, 11 => 14, 12 => 16, 13 => 8, 14 => 5, 15 => 7, 16 => 6, 17 => 5, 18 => 3];

function pick(array $weights)
{
    $r = mt_rand(1, array_sum($weights));
    foreach ($weights as $key => $w) {
        if (($r -= $w) <= 0) return $key;
    }
    return array_key_first($weights);
}

function ts(int $daysAgo, string $time): string
{
    return "TIMESTAMP(DATE_SUB(CURDATE(), INTERVAL {$daysAgo} DAY), '{$time}')";
}

$orders = [];   // [id, channel, ref, stall, total, daysAgo, time]
$lines = [];    // [orderId, sku, name, qty, price]
$id = 0;

for ($d = DAYS_BACK; $d >= 1; $d--) {
    foreach ($stalls as $code => [$min, $max, $open, $close, $menu, $addons, $maxQty]) {
        $n = mt_rand($min, $max);
        $hours = array_filter($hourWeights, fn($h) => $h >= $open && $h < $close, ARRAY_FILTER_USE_KEY);
        $rows = [];
        for ($i = 0; $i < $n; $i++) {
            $time = sprintf('%02d:%02d:%02d', pick($hours), mt_rand(0, 59), mt_rand(0, 59));
            $rows[] = $time;
        }
        sort($rows);
        foreach ($rows as $time) {
            $id++;
            $total = 0;
            $count = mt_rand(1, 100) <= 75 ? 1 : 2;
            $chosen = [];
            for ($k = 0; $k < $count; $k++) {
                $sku = pick($menu);
                if (isset($chosen[$sku])) continue;
                $qty = mt_rand(1, 100) <= 80 ? 1 : mt_rand(2, max(2, $maxQty));
                $chosen[$sku] = $qty;
            }
            foreach ($chosen as $sku => $qty) {
                [$name, $price] = $prices[$sku];
                $lines[] = [$id, $sku, $name, $qty, $price];
                $total += $qty * $price;
            }
            if (mt_rand(1, 100) <= 30) {
                $sku = $addons[array_rand($addons)];
                [$name, $price] = $prices[$sku];
                $lines[] = [$id, $sku, $name, 1, $price];
                $total += $price;
            }
            $orders[] = [$id, 'walk_in', null, $code, $total, $d, $time];
        }
    }
}

// Two earlier online orders that also exist in the Kantina database (Ana's order history)
$id++;
$orders[] = [$id, 'kantina', 'KTN-90155', 'burgeran', 55, 5, '09:20:00'];
$lines[] = [$id, 'BG-BURGER', 'Burger', 1, 55];
$id++;
$orders[] = [$id, 'kantina', 'KTN-90180', 'burp', 150, 2, '12:10:00'];
$lines[] = [$id, 'BP-LONGSILOG', 'Longsilog', 2, 75];

$sql = "-- BEGIN GENERATED HISTORY (database/tools/build_history.php)\n";
$sql .= "-- " . count($orders) . " past sales orders, " . count($lines) . " lines. Do not edit by hand.\n";
foreach (array_chunk($orders, 250) as $chunk) {
    $sql .= "INSERT INTO erp_sales_orders (id, so_no, channel, external_ref, stall_id, status, total, created_at, paid_at) VALUES\n";
    $vals = [];
    foreach ($chunk as [$oid, $channel, $ref, $stall, $total, $d, $time]) {
        $so = sprintf("'SO-%06d'", $oid);
        $refSql = $ref === null ? 'NULL' : "'{$ref}'";
        $vals[] = "({$oid},{$so},'{$channel}',{$refSql},'{$stall}','paid',{$total}," . ts($d, $time) . ',' . ts($d, $time) . ')';
    }
    $sql .= implode(",\n", $vals) . ";\n";
}
foreach (array_chunk($lines, 400) as $chunk) {
    $sql .= "INSERT INTO erp_sales_order_lines (sales_order_id, sku, name, qty, unit_price, line_total) VALUES\n";
    $vals = [];
    foreach ($chunk as [$oid, $sku, $name, $qty, $price]) {
        $vals[] = "({$oid},'{$sku}','" . str_replace("'", "''", $name) . "',{$qty},{$price}," . ($qty * $price) . ')';
    }
    $sql .= implode(",\n", $vals) . ";\n";
}
$sql .= "-- END GENERATED HISTORY\n";

$file = __DIR__ . '/../kantina.sql';
$content = file_get_contents($file);
$content = preg_replace(
    '/-- BEGIN GENERATED HISTORY.*?-- END GENERATED HISTORY\n?/s',
    str_replace(['\\', '$'], ['\\\\', '\\$'], $sql),
    $content,
    1,
    $count
);
if ($count !== 1) {
    fwrite(STDERR, "Markers not found in kantina.sql\n");
    exit(1);
}
file_put_contents($file, $content);
echo 'Wrote ' . count($orders) . ' orders / ' . count($lines) . " lines into kantina.sql\n";
