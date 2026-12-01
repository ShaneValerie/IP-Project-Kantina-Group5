<?php
/**
 * Ordering: pickup slots, checkout, orders, demo payment, cancellation.
 *
 * One checkout (one payment) contains one order per stall, because each
 * stall cooks and hands out its own food. Order status workflow:
 *
 *   GCash:    pending ──pay──▶ paid ──▶ preparing ──▶ ready ──▶ completed
 *   Counter:  pending ─────────────────▶ preparing ──▶ ready ──▶ completed (paid when picked up)
 *             (a stall may still take the cash first: pending ──▶ paid ──▶ preparing …)
 *   Any of pending / paid / preparing ──▶ cancelled      ready ──▶ unclaimed (never picked up)
 *
 * Every order is mirrored in Kantina ERP as a sales order via the Outbox.
 */
final class Orders
{
    public const STEPS = ['pending' => 1, 'paid' => 2, 'preparing' => 3, 'ready' => 4, 'completed' => 5];
    public const HEADLINES = [
        'pending' => 'We got your order',
        'paid' => 'Payment received',
        'preparing' => 'Your food is cooking',
        'ready' => 'Your food is ready!',
        'completed' => 'Enjoy your meal!',
        'cancelled' => 'Order cancelled',
        'unclaimed' => 'Not picked up',
    ];
    /** Counter orders are paid when picked up, so their steps are placed → preparing → ready → paid and picked up. */
    private const COUNTER_STEPS = ['pending' => 1, 'paid' => 1, 'preparing' => 2, 'ready' => 3, 'completed' => 4];

    /** While true (placing an order), ERP rejections don't email: the student sees the error right away. */
    private static bool $placing = false;
    private const UNPAID_EXPIRY_MINUTES = 15;

    public static function routes(Router $r): void
    {
        $r->get('/pickup-slots', [self::class, 'pickupSlots']);
        $r->post('/orders', [self::class, 'create'], [Auth::student()]);
        $r->get('/orders', [self::class, 'index'], [Auth::student()]);
        $r->get('/orders/{ref}', [self::class, 'show'], [Auth::student()]);
        $r->post('/orders/{ref}/cancel', [self::class, 'cancelByStudent'], [Auth::student()]);
        $r->get('/checkouts/{ref}', [self::class, 'showCheckout'], [Auth::student()]);
        $r->post('/payments/{ref}/confirm', [self::class, 'confirmPayment'], [Auth::student()]);
    }

    // ===================================================================== slots
    public static function pickupSlots(Request $req): array
    {
        $ids = array_values(array_filter(array_map('trim', explode(',', (string) ($req->query['stalls'] ?? '')))));
        $stalls = self::stallRows($ids);
        // Optional "qty=3,1": how many items the tray has for each stall in "stalls" (same order). Default 1 each.
        $qtyList = array_map('intval', explode(',', (string) ($req->query['qty'] ?? '')));
        $qty = [];
        foreach ($ids as $i => $id) {
            $qty[$id] = max(1, min(600, $qtyList[$i] ?? 1));
        }
        $days = [];
        for ($i = 0; $i < 3; $i++) {
            $d = date('Y-m-d', strtotime("+$i day"));
            $days[] = ['date' => $d, 'label' => Support::dayLabel($d)];
        }
        $date = $req->query['date'] ?? null;
        if ($date !== null && !in_array($date, array_column($days, 'date'), true)) {
            throw new HttpError(422, 'validation_error', 'Pickup can be today or the next 2 days.', ['date' => 'Out of range.']);
        }
        if ($date === null) {
            // Today if anything is left, otherwise tomorrow.
            $date = $days[0]['date'];
            if (!self::anyAvailable(self::slotsFor($date, $stalls, $qty))) {
                $date = $days[1]['date'];
            }
        }
        return [
            'date' => $date,
            'date_label' => Support::dayLabel($date),
            'days' => $days,
            'periods' => self::slotsFor($date, $stalls, $qty),
        ];
    }

    private static function anyAvailable(array $periods): bool
    {
        foreach ($periods as $p) {
            foreach ($p['slots'] as $s) {
                if ($s['available']) return true;
            }
        }
        return false;
    }

    /**
     * Kitchen capacity is counted in food items, not orders: a stall cooks up to
     * pickup.capacity_items_per_stall items per 15-minute slot. A bigger order still fits
     * in an empty slot (it just gets that slot to itself).
     *
     * @param array $stalls stall rows (from the stalls table) the order includes
     * @param array $qty    items in this order per stall id (default 1)
     */
    private static function slotsFor(string $date, array $stalls, array $qty = []): array
    {
        $step = (int) Config::get('pickup.slot_minutes', 15);
        $capacity = (int) Config::get('pickup.capacity_items_per_stall', 20);
        $earliest = time() + (int) Config::get('pickup.lead_minutes', 10) * 60;
        $counts = [];
        if ($stalls) {
            $ids = array_keys($stalls);
            $rows = Db::all(
                "SELECT o.stall_id, o.pickup_time, SUM(oi.qty) AS n FROM orders o JOIN order_items oi ON oi.order_id = o.id
                 WHERE o.pickup_date = ? AND o.status <> 'cancelled'
                 AND o.stall_id IN (" . implode(',', array_fill(0, count($ids), '?')) . ') GROUP BY o.stall_id, o.pickup_time',
                array_merge([$date], $ids)
            );
            foreach ($rows as $row) {
                $counts[$row['stall_id']][hm($row['pickup_time'])] = (int) $row['n'];
            }
        }
        $periods = [];
        foreach (Config::get('pickup.periods') as $period) {
            $slots = [];
            for ($t = strtotime("$date {$period['from']}"); $t < strtotime("$date {$period['to']}"); $t += $step * 60) {
                $time = date('H:i', $t);
                $available = $t >= $earliest;
                foreach ($stalls as $s) {
                    $used = $counts[$s['id']][$time] ?? 0;
                    if ((int) $s['temporarily_closed'] || "$time:00" < $s['opens_at'] || "$time:00" >= $s['closes_at']
                        || ($used > 0 && $used + ($qty[$s['id']] ?? 1) > $capacity)) {
                        $available = false;
                    }
                }
                $slots[] = ['time' => $time, 'label' => Support::clock($time), 'available' => $available];
            }
            $periods[] = ['name' => $period['name'], 'slots' => $slots];
        }
        return $periods;
    }

    private static function assertSlot(string $date, string $time, array $stalls, array $qty = []): void
    {
        foreach (self::slotsFor($date, $stalls, $qty) as $period) {
            foreach ($period['slots'] as $slot) {
                if ($slot['time'] === $time) {
                    if ($slot['available']) {
                        return;
                    }
                    if (strtotime("$date $time") < time() + (int) Config::get('pickup.lead_minutes', 10) * 60) {
                        throw new HttpError(409, 'slot_unavailable', 'That pickup time has already passed — please choose a later one.');
                    }
                    foreach ($stalls as $s) {
                        if ("$time:00" < $s['opens_at'] || "$time:00" >= $s['closes_at']) {
                            throw new HttpError(409, 'slot_unavailable', "{$s['name']} is closed at " . Support::clockAmPm($time) . '. Please choose another pickup time.');
                        }
                    }
                    throw new HttpError(409, 'slot_full', 'The kitchen is too busy for this order at that time — please choose another pickup time.');
                }
            }
        }
        throw new HttpError(422, 'validation_error', 'Choose one of the pickup times shown.', ['pickup_time' => 'Not a pickup slot.']);
    }

    /** @return array<string, array> stall rows keyed by id */
    private static function stallRows(array $ids): array
    {
        $ids = array_values(array_unique(array_filter(array_map('trim', $ids))));
        if (!$ids) {
            return [];
        }
        $rows = Db::all('SELECT * FROM stalls WHERE id IN (' . implode(',', array_fill(0, count($ids), '?')) . ')', $ids);
        return array_column($rows, null, 'id');
    }

    // ===================================================================== checkout
    public static function create(Request $req): array
    {
        self::expireUnpaid();
        $user = $req->user;
        $d = Validator::check($req->body(), [
            'items' => 'required|array',
            'pickup_date' => 'date',
            'pickup_time' => 'required|time',
            'payment_method' => 'required|in:gcash,counter',
            'reservation_ref' => 'string|max:20',
        ]);
        $items = array_values($d['items']);
        if (count($items) < 1 || count($items) > 30) {
            throw new HttpError(422, 'validation_error', 'Your tray needs between 1 and 30 items.', ['items' => 'Invalid size.']);
        }
        $date = $d['pickup_date'] ?? date('Y-m-d');
        if ($date < date('Y-m-d') || $date > date('Y-m-d', strtotime('+2 days'))) {
            throw new HttpError(422, 'validation_error', 'Pickup can be today or the next 2 days.', ['pickup_date' => 'Out of range.']);
        }

        // ---- validate every line against the catalog (never trust prices from the browser)
        $byStall = [];
        $stallRows = [];
        $qtyBySku = [];
        foreach ($items as $i => $raw) {
            $it = Validator::check(is_array($raw) ? $raw : [], [
                'sku' => 'required|string|max:40',
                'qty' => 'required|int|min:1|max:20',
                'addons' => 'array',
                'note' => 'string|max:200',
            ]);
            $row = Db::one('SELECT * FROM menu_items WHERE sku = ? AND is_published = 1', [$it['sku']]);
            if (!$row) {
                throw new HttpError(422, 'item_not_found', 'An item in your tray is no longer on the menu.', ['sku' => $it['sku']]);
            }
            $stallRows[$row['stall_id']] = $stallRows[$row['stall_id']] ?? Catalog::stall($row['stall_id']);
            $stall = Catalog::formatStall($stallRows[$row['stall_id']]);
            if (!$stall['accepts_orders']) {
                throw new HttpError(409, 'stall_closed', "{$stall['name']} is not taking orders right now.", ['sku' => $row['sku']]);
            }
            if (!(int) $row['is_active'] || $row['erp_synced_at'] === null) {
                throw new HttpError(409, 'not_available', "{$row['name']} is not available right now.", ['sku' => $row['sku']]);
            }
            $qtyBySku[$row['sku']] = ($qtyBySku[$row['sku']] ?? 0) + $it['qty'];
            if ((int) $row['track_stock'] && (int) $row['stock'] < $qtyBySku[$row['sku']]) {
                throw new HttpError(409, 'sold_out', (int) $row['stock'] <= 0
                    ? "{$row['name']} is sold out today."
                    : "Only {$row['stock']} {$row['name']} left — please lower the quantity.", ['sku' => $row['sku']]);
            }
            $allowed = array_filter(array_map('trim', explode(',', (string) $row['addon_skus'])));
            $addons = [];
            foreach (array_unique($it['addons'] ?? []) as $addonSku) {
                $addon = in_array($addonSku, $allowed, true) ? Db::one('SELECT * FROM menu_items WHERE sku = ? AND is_published = 1', [$addonSku]) : null;
                if (!$addon || !Catalog::isAvailable($addon, $stall)) {
                    throw new HttpError(422, 'invalid_addon', "An add-on for {$row['name']} is not available.", ['sku' => $addonSku]);
                }
                $qtyBySku[$addon['sku']] = ($qtyBySku[$addon['sku']] ?? 0) + $it['qty'];
                $addons[] = ['sku' => $addon['sku'], 'name' => $addon['name'], 'price' => money($addon['price'])];
            }
            $unit = money($row['price']);
            $addonsTotal = array_sum(array_column($addons, 'price'));
            $byStall[$row['stall_id']][] = [
                'sku' => $row['sku'], 'name' => $row['name'], 'qty' => $it['qty'], 'unit_price' => $unit,
                'addons' => $addons, 'addons_total' => $addonsTotal, 'note' => $it['note'] ?? null,
                'line_total' => round(($unit + $addonsTotal) * $it['qty'], 2),
            ];
        }
        $qtyByStall = array_map(fn($lines) => array_sum(array_column($lines, 'qty')), $byStall);
        self::assertSlot($date, $d['pickup_time'], $stallRows, $qtyByStall);

        // ---- optional table reservation for dine-in: same day, and the food is picked up around the table time
        $reservation = null;
        if (!empty($d['reservation_ref'])) {
            Reservations::housekeeping();   // release no-shows first, so a lapsed table can't be used
            $reservation = Db::one('SELECT * FROM reservations WHERE ref = ? AND user_id = ?', [$d['reservation_ref'], $user['id']]);
            if (!$reservation) {
                throw new HttpError(404, 'reservation_not_found', 'That table reservation was not found.');
            }
            if (!in_array($reservation['status'], ['booked', 'checked_in'], true)) {
                throw new HttpError(409, 'reservation_mismatch', 'Your table reservation is no longer active. Remove the table to order for takeout.');
            }
            if ($reservation['res_date'] !== $date) {
                throw new HttpError(409, 'reservation_mismatch', 'Your table reservation is not for this pickup day.');
            }
            $window = Reservations::pickupWindow($reservation);
            if ($d['pickup_time'] < $window['from'] || $d['pickup_time'] > $window['to']) {
                throw new HttpError(409, 'reservation_mismatch',
                    "Your table {$reservation['table_code']} is at " . Support::clockAmPm(hm($reservation['start_time']))
                    . ', so pick up your food between ' . Support::clockAmPm($window['from']) . ' and ' . Support::clockAmPm($window['to'])
                    . ', or remove the table to order for takeout.',
                    ['pickup_time' => 'Must be between ' . $window['from'] . ' and ' . $window['to'] . '.']);
            }
        }

        // ---- save checkout + one order per stall + ERP messages, all in one transaction
        $subtotal = 0;
        foreach ($byStall as $lines) {
            $subtotal += array_sum(array_column($lines, 'line_total'));
        }
        // The service fee is charged online only: counter orders are paid to each stall when picked up (#82).
        $fee = $d['payment_method'] === 'counter' ? 0.0 : money(Config::get('service_fee', 5));
        $refs = [];
        $checkoutId = Db::tx(function () use ($user, $d, $date, $byStall, $subtotal, $fee, $reservation, $stallRows, $qtyByStall, &$refs) {
            if ($reservation) {
                // Lock the table booking (same order as cancelling it: reservation, then checkouts),
                // so it can't be cancelled between the check above and saving this order.
                $status = Db::value('SELECT status FROM reservations WHERE id = ? FOR UPDATE', [$reservation['id']]);
                if (!in_array($status, ['booked', 'checked_in'], true)) {
                    throw new HttpError(409, 'reservation_mismatch', 'Your table reservation is no longer active. Remove the table to order for takeout.');
                }
            }
            // Lock the stalls of this order and check the pickup slot again, so two orders sent at the
            // same moment can't both squeeze into the last room of a slot (orders for a stall go one by one).
            $ids = array_keys($stallRows);
            sort($ids);
            Db::all('SELECT id FROM stalls WHERE id IN (' . implode(',', array_fill(0, count($ids), '?')) . ') ORDER BY id FOR UPDATE', $ids);
            self::assertSlot($date, $d['pickup_time'], $stallRows, $qtyByStall);
            $checkoutId = Db::insert('checkouts', [
                'user_id' => $user['id'],
                'payment_method' => $d['payment_method'],
                'subtotal' => $subtotal,
                'service_fee' => $fee,
                'total' => $subtotal + $fee,
                'pickup_date' => $date,
                'pickup_time' => $d['pickup_time'] . ':00',
                'reservation_id' => $reservation['id'] ?? null,
            ]);
            Db::exec('UPDATE checkouts SET ref = ? WHERE id = ?', ['CHK-' . $checkoutId, $checkoutId]);
            foreach ($byStall as $stallId => $lines) {
                $orderId = Db::insert('orders', [
                    'checkout_id' => $checkoutId,
                    'user_id' => $user['id'],
                    'stall_id' => $stallId,
                    'status' => 'pending',
                    'subtotal' => array_sum(array_column($lines, 'line_total')),
                    'pickup_date' => $date,
                    'pickup_time' => $d['pickup_time'] . ':00',
                ]);
                $ref = 'KTN-' . $orderId;
                Db::exec('UPDATE orders SET ref = ? WHERE id = ?', [$ref, $orderId]);
                $erpLines = [];
                foreach ($lines as $line) {
                    Db::insert('order_items', [
                        'order_id' => $orderId, 'sku' => $line['sku'], 'name' => $line['name'], 'qty' => $line['qty'],
                        'unit_price' => $line['unit_price'], 'addons' => json_encode($line['addons'], JSON_UNESCAPED_UNICODE),
                        'addons_total' => $line['addons_total'], 'note' => $line['note'], 'line_total' => $line['line_total'],
                    ]);
                    self::addErpLine($erpLines, $line['sku'], $line['qty'], $line['unit_price']);
                    foreach ($line['addons'] as $addon) {
                        self::addErpLine($erpLines, $addon['sku'], $line['qty'], $addon['price']);
                    }
                }
                Outbox::enqueue('erp.sales_order.create', $ref, [
                    'external_ref' => $ref,
                    'stall_code' => $stallId,
                    'channel' => 'kantina',
                    'lines' => array_values($erpLines),
                ]);
                $refs[] = $ref;
            }
            return $checkoutId;
        });

        // ---- tell the ERP now (reserves the stock). If it is offline, the outbox retries later.
        self::$placing = true;
        try {
            $results = Outbox::process($refs);
        } finally {
            self::$placing = false;
        }
        foreach ($results as $result) {
            if ($result['status'] === 'rejected') {
                self::cancelCheckout($checkoutId, 'Not enough stock: ' . $result['message']);
                if (!empty($result['sku'])) {
                    $p = ErpClient::call('GET', '/products/' . rawurlencode($result['sku']), null, 3);
                    if ($p['ok']) {
                        Catalog::applyErpProduct($p['body']['product']);
                    }
                }
                throw new HttpError(409, 'sold_out', str_replace('Kantina ERP: ', '', $result['message']) . ' Your tray was not charged.', ['sku' => $result['sku']]);
            }
        }
        if ($d['payment_method'] === 'counter' && class_exists('Notifier')) {
            Notifier::orderReceived($checkoutId);
        }
        return [['checkout' => self::formatCheckout(self::checkoutRow($checkoutId))], 201];
    }

    private static function addErpLine(array &$lines, string $sku, int $qty, float $price): void
    {
        $key = $sku . '@' . $price;
        if (isset($lines[$key])) {
            $lines[$key]['qty'] += $qty;
        } else {
            $lines[$key] = ['sku' => $sku, 'qty' => $qty, 'unit_price' => $price];
        }
    }

    public static function confirmPayment(Request $req): array
    {
        $checkout = self::ownCheckout($req, $req->params['ref']);
        $d = Validator::check($req->body(), ['result' => 'required|in:authorized,cancelled']);
        if ($checkout['payment_method'] !== 'gcash') {
            throw new HttpError(409, 'not_online_payment', 'This order is paid at the counter.');
        }
        $id = (int) $checkout['id'];
        if ($d['result'] === 'cancelled') {
            if ($checkout['payment_status'] === 'paid') {
                throw new HttpError(409, 'already_paid', 'This order is already paid.');
            }
            self::cancelCheckout($id, 'Payment was cancelled', ['pending']);
            return ['checkout' => self::formatCheckout(self::checkoutRow($id))];
        }

        $refs = [];
        // Lock the checkout so a payment and an expiry/cancel can't both win.
        $outcome = Db::tx(function () use ($id, &$refs) {
            $c = Db::one('SELECT * FROM checkouts WHERE id = ? FOR UPDATE', [$id]);
            if ($c['payment_status'] === 'paid') {
                return 'already_paid';
            }
            if ($c['payment_status'] === 'cancelled') {
                return 'cancelled';
            }
            if (strtotime($c['created_at']) < time() - self::UNPAID_EXPIRY_MINUTES * 60) {
                return 'expired';
            }
            $pending = Db::all("SELECT * FROM orders WHERE checkout_id = ? AND status = 'pending' FOR UPDATE", [$id]);
            if (!$pending) {
                return 'nothing_to_pay';
            }
            // Charge only for the orders that are still going ahead.
            $subtotal = 0;
            foreach ($pending as $o) {
                Db::exec("UPDATE orders SET status = 'paid', paid_at = NOW(), status_changed_at = NOW() WHERE id = ?", [$o['id']]);
                Outbox::enqueue('erp.sales_order.pay', $o['ref']);
                $refs[] = $o['ref'];
                $subtotal += (float) $o['subtotal'];
            }
            Db::exec(
                "UPDATE checkouts SET payment_status = 'paid', paid_at = NOW(), subtotal = ?, total = ? + service_fee
                 WHERE id = ? AND payment_status = 'unpaid'",
                [$subtotal, $subtotal, $id]
            );
            return 'paid';
        });

        switch ($outcome) {
            case 'expired':
                $ids = self::cancelCheckout($id, 'Payment was not completed within ' . self::UNPAID_EXPIRY_MINUTES . ' minutes', ['pending']);
                if ($ids && class_exists('Notifier')) {
                    Notifier::ordersCancelled($ids);
                }
                throw new HttpError(409, 'payment_expired', 'The payment window closed after ' . self::UNPAID_EXPIRY_MINUTES . ' minutes, so this order was cancelled and nothing was charged. Please order again.');
            case 'cancelled':
            case 'nothing_to_pay':
                self::cancelCheckout($id, 'Payment was cancelled', ['pending']);
                throw new HttpError(409, 'checkout_cancelled', 'This order was cancelled, so nothing was charged. Please order again.');
            case 'paid':
                Outbox::process($refs);
                if (class_exists('Notifier')) {
                    Notifier::orderReceived($id);
                }
        }
        return ['checkout' => self::formatCheckout(self::checkoutRow($id))];
    }

    // ===================================================================== cancelling
    public static function cancelByStudent(Request $req): array
    {
        $order = self::own($req, $req->params['ref']);
        if (!in_array($order['status'], ['pending', 'paid'], true)) {
            throw new HttpError(409, 'cannot_cancel', [
                'cancelled' => 'This order is already cancelled.',
                'completed' => 'This order was already picked up.',
                'unclaimed' => 'This order was closed because it was not picked up.',
            ][$order['status']] ?? 'The stall has already started your order, so it can no longer be cancelled.');
        }
        if (!self::cancelOrder($order, 'Cancelled by you', ['pending', 'paid'])) {
            throw new HttpError(409, 'cannot_cancel', 'The stall has already started your order, so it can no longer be cancelled.');
        }
        return ['order' => self::formatDetail(self::own($req, $order['ref']))];
    }

    /**
     * Cancel one order and give its stock back in the ERP.
     * The order is re-read under a lock: it is only cancelled if its status is
     * still one of $onlyFrom (default: anything not finished). Returns true if cancelled.
     */
    public static function cancelOrder(array $order, string $reason, ?array $onlyFrom = null): bool
    {
        $onlyFrom = $onlyFrom ?? ['pending', 'paid', 'preparing', 'ready'];
        $done = Db::tx(function () use ($order, $reason, $onlyFrom) {
            // Lock the checkout first, then the order (same order as payment confirmation — no deadlocks).
            Db::one('SELECT id FROM checkouts WHERE id = ? FOR UPDATE', [$order['checkout_id']]);
            $fresh = Db::one('SELECT * FROM orders WHERE id = ? FOR UPDATE', [$order['id']]);
            if (!$fresh || !in_array($fresh['status'], $onlyFrom, true)) {
                return false;
            }
            self::markCancelled($fresh, $reason);
            // Always tell the ERP. If its "create" is still waiting, the outbox sends create first and
            // cancel after it; if the ERP never saved the order, cancelling it is answered with 404 = fine.
            Outbox::enqueue('erp.sales_order.cancel', $fresh['ref']);
            self::refreshCheckout((int) $fresh['checkout_id']);
            return true;
        });
        if ($done) {
            Outbox::process([$order['ref']]);
        }
        return $done;
    }

    /** @return int[] ids of the orders this call cancelled */
    public static function cancelCheckout(int $checkoutId, string $reason, ?array $onlyFrom = null): array
    {
        $cancelled = [];
        foreach (Db::all('SELECT * FROM orders WHERE checkout_id = ?', [$checkoutId]) as $order) {
            if (self::cancelOrder($order, $reason, $onlyFrom)) {
                $cancelled[] = (int) $order['id'];
            }
        }
        return $cancelled;
    }

    /**
     * Keep an unpaid checkout in line with its orders: the amount to pay covers only
     * orders still going ahead, and with none left the checkout is cancelled.
     * (A paid checkout keeps the amount that was charged; cancelled paid orders show a refund.)
     */
    private static function refreshCheckout(int $checkoutId): void
    {
        $c = Db::one('SELECT * FROM checkouts WHERE id = ? FOR UPDATE', [$checkoutId]);
        if (!$c || $c['payment_status'] !== 'unpaid') {
            return;
        }
        $live = Db::one("SELECT COUNT(*) AS n, COALESCE(SUM(subtotal), 0) AS subtotal FROM orders WHERE checkout_id = ? AND status <> 'cancelled'", [$checkoutId]);
        if ((int) $live['n'] === 0) {
            Db::exec("UPDATE checkouts SET payment_status = 'cancelled' WHERE id = ?", [$checkoutId]);
        } else {
            Db::exec('UPDATE checkouts SET subtotal = ?, total = ? + service_fee WHERE id = ?', [$live['subtotal'], $live['subtotal'], $checkoutId]);
            self::settleCounterCheckout($checkoutId);   // e.g. the other stall already took the cash
        }
    }

    /**
     * A counter checkout is paid once nothing in it is still owed: at least one order was paid
     * (when picked up, or with the old Accept) and every other order is paid, cancelled or
     * never picked up (unclaimed, nothing collected). Its total becomes what was collected.
     * Call with the checkout already locked (FOR UPDATE), after any order of it changes.
     */
    public static function settleCounterCheckout(int $checkoutId): void
    {
        $c = Db::one('SELECT payment_method, payment_status FROM checkouts WHERE id = ? FOR UPDATE', [$checkoutId]);
        if (!$c || $c['payment_method'] !== 'counter' || $c['payment_status'] !== 'unpaid') {
            return;
        }
        $r = Db::one(
            "SELECT SUM(paid_at IS NOT NULL) AS paid,
                    SUM(paid_at IS NULL AND status NOT IN ('cancelled', 'unclaimed')) AS owed,
                    COALESCE(SUM(CASE WHEN paid_at IS NOT NULL AND status <> 'cancelled' THEN subtotal END), 0) AS collected
             FROM orders WHERE checkout_id = ? LOCK IN SHARE MODE",
            [$checkoutId]
        );
        if ((int) $r['paid'] > 0 && (int) $r['owed'] === 0) {
            Db::exec(
                "UPDATE checkouts SET payment_status = 'paid', paid_at = NOW(), subtotal = ?, total = ? + service_fee WHERE id = ?",
                [$r['collected'], $r['collected'], $checkoutId]
            );
        }
    }

    /** Called by the Outbox when the ERP refuses a sales order (e.g. sold out while it was offline). */
    public static function erpRejected(string $ref, string $message): void
    {
        $done = Db::tx(function () use ($ref, $message) {
            $checkoutId = Db::value('SELECT checkout_id FROM orders WHERE ref = ?', [$ref]);
            Db::one('SELECT id FROM checkouts WHERE id = ? FOR UPDATE', [$checkoutId]);
            $order = Db::one('SELECT * FROM orders WHERE ref = ? FOR UPDATE', [$ref]);
            if (!$order || in_array($order['status'], ['completed', 'cancelled', 'unclaimed'], true)) {
                return null;
            }
            self::markCancelled($order, 'Not enough stock: ' . str_replace('Kantina ERP: ', '', $message));
            self::refreshCheckout((int) $order['checkout_id']);
            return (int) $order['id'];
        });
        // Found out later (the ERP was offline when the order was placed): tell the student by email.
        if ($done && !self::$placing && class_exists('Notifier')) {
            Notifier::ordersCancelled([$done]);
        }
    }

    /**
     * Set an order (already locked, with its checkout) to cancelled. A paid order gets a refund
     * amount: its own price, plus the service fee when it is the last order of a paid GCash
     * checkout to be cancelled (the student then gets back everything they paid).
     * Counter orders never include the fee: the stall only collected the food price.
     */
    private static function markCancelled(array $order, string $reason): void
    {
        $refund = null;
        if ($order['paid_at'] !== null) {
            $refund = (float) $order['subtotal'];
            // Locking reads: callers already hold the checkout lock, and these must see the latest
            // committed rows (a plain read could use an older snapshot and miss a cancel that just happened).
            $c = Db::one('SELECT payment_method, payment_status, service_fee FROM checkouts WHERE id = ? FOR UPDATE', [$order['checkout_id']]);
            $othersLeft = (int) Db::value("SELECT COUNT(*) FROM orders WHERE checkout_id = ? AND id <> ? AND status <> 'cancelled' LOCK IN SHARE MODE", [$order['checkout_id'], $order['id']]);
            if ($c['payment_method'] === 'gcash' && $c['payment_status'] === 'paid' && $othersLeft === 0) {
                $refund += (float) $c['service_fee'];
            }
        }
        Db::exec(
            "UPDATE orders SET status = 'cancelled', cancel_reason = ?, cancelled_at = NOW(), status_changed_at = NOW(), refund_amount = ? WHERE id = ?",
            [mb_substr($reason, 0, 160), $refund === null ? null : round($refund, 2), $order['id']]
        );
    }

    /**
     * GCash checkouts left unpaid for 15 minutes are cancelled so their stock and slots free up.
     * With $checkoutId, only that checkout is checked (used when a student opens it).
     * Returns true if anything was cancelled.
     */
    public static function expireUnpaid(?int $checkoutId = null, int $limit = 5): bool
    {
        $sql = "SELECT id FROM checkouts WHERE payment_method = 'gcash' AND payment_status = 'unpaid' AND created_at < DATE_SUB(NOW(), INTERVAL ? MINUTE)";
        $params = [self::UNPAID_EXPIRY_MINUTES];
        if ($checkoutId !== null) {
            $sql .= ' AND id = ?';
            $params[] = $checkoutId;
        }
        $stale = Db::all("$sql ORDER BY created_at LIMIT " . max(1, $limit), $params);
        foreach ($stale as $c) {
            // Only orders that are still unpaid — never one that was paid a moment ago.
            $ids = self::cancelCheckout((int) $c['id'], 'Payment was not completed within ' . self::UNPAID_EXPIRY_MINUTES . ' minutes', ['pending']);
            if ($ids && class_exists('Notifier')) {
                Notifier::ordersCancelled($ids);
            }
        }
        return (bool) $stale;
    }

    /**
     * Food that was ready but never picked up is closed as "unclaimed" at the end of its pickup
     * day (#88): it leaves the stall's board and the student's active orders. No refund (the food
     * was made), no stock back, no loyalty points. Stalls can also do this themselves 30 minutes
     * after the pickup time (Seller::updateStatus).
     */
    public static function closeUnclaimed(): void
    {
        // A plain read on the (status, pickup_date) index first: usually nothing to do, and no locks.
        $due = Db::all("SELECT id, checkout_id FROM orders WHERE status = 'ready' AND pickup_date < CURDATE() ORDER BY id LIMIT 50");
        foreach ($due as $row) {
            // Then each one like any other status change: checkout lock first, then the order.
            Db::tx(function () use ($row) {
                Db::one('SELECT id FROM checkouts WHERE id = ? FOR UPDATE', [$row['checkout_id']]);
                $changed = Db::exec(
                    "UPDATE orders SET status = 'unclaimed', status_changed_at = NOW() WHERE id = ? AND status = 'ready' AND pickup_date < CURDATE()",
                    [$row['id']]
                );
                if ($changed) {
                    self::settleCounterCheckout((int) $row['checkout_id']);
                }
            });
        }
    }

    // ===================================================================== reading
    public static function index(Request $req): array
    {
        self::expireUnpaid();
        self::closeUnclaimed();
        $status = $req->query['status'] ?? 'all';
        $where = 'o.user_id = ?';
        $order = 'o.placed_at DESC';
        if ($status === 'active') {
            $where .= " AND o.status IN ('pending', 'paid', 'preparing', 'ready')";
            $order = 'o.pickup_date, o.pickup_time, o.id';
        } elseif ($status === 'history') {
            $where .= " AND o.status IN ('completed', 'cancelled', 'unclaimed')";
        }
        $rows = Db::all(self::orderSql() . " WHERE $where ORDER BY $order LIMIT 50", [$req->user['id']]);
        return ['orders' => self::formatSummaries($rows)];
    }

    /** GET /orders/{ref}: an unpaid GCash order past its 15 minutes is expired first, so tracking shows it cancelled. */
    public static function show(Request $req): array
    {
        $order = self::own($req, $req->params['ref']);
        if ($order['status'] === 'pending' && self::expireUnpaid((int) $order['checkout_id'])) {
            $order = self::own($req, $order['ref']);
        }
        if ($order['status'] === 'ready' && $order['pickup_date'] < date('Y-m-d')) {
            self::closeUnclaimed();
            $order = self::own($req, $order['ref']);
        }
        return ['order' => self::formatDetail($order)];
    }

    /** GET /checkouts/{ref}: same expiry check as show(). */
    public static function showCheckout(Request $req): array
    {
        $c = self::ownCheckout($req, $req->params['ref']);
        if ($c['payment_status'] === 'unpaid' && self::expireUnpaid((int) $c['id'])) {
            $c = self::ownCheckout($req, $c['ref']);
        }
        return ['checkout' => self::formatCheckout($c)];
    }

    public static function own(Request $req, string $ref): array
    {
        $row = Db::one(self::orderSql() . ' WHERE o.ref = ? AND o.user_id = ?', [$ref, $req->user['id']]);
        if (!$row) {
            throw new HttpError(404, 'order_not_found', 'Order not found.');
        }
        return $row;
    }

    public static function orderSql(): string
    {
        return 'SELECT o.*, s.name AS stall_name, s.counter_label, s.prep_minutes, c.ref AS checkout_ref,
                       c.payment_method, c.payment_status, r.table_code, r.start_time AS res_start, r.end_time AS res_end,
                       u.name AS customer_name, u.email AS customer_email
                FROM orders o
                JOIN checkouts c ON c.id = o.checkout_id
                JOIN users u ON u.id = o.user_id
                LEFT JOIN stalls s ON s.id = o.stall_id
                LEFT JOIN reservations r ON r.id = c.reservation_id AND r.status IN (\'booked\', \'checked_in\', \'completed\')';
    }

    private static function ownCheckout(Request $req, string $ref): array
    {
        $c = Db::one('SELECT * FROM checkouts WHERE ref = ? AND user_id = ?', [$ref, $req->user['id']]);
        if (!$c) {
            throw new HttpError(404, 'checkout_not_found', 'Order not found.');
        }
        return $c;
    }

    private static function checkoutRow(int $id): array
    {
        return Db::one('SELECT * FROM checkouts WHERE id = ?', [$id]);
    }

    /** Items for many orders at once: [order_id => rows] */
    public static function itemsFor(array $orderIds): array
    {
        if (!$orderIds) {
            return [];
        }
        $rows = Db::all('SELECT * FROM order_items WHERE order_id IN (' . implode(',', array_fill(0, count($orderIds), '?')) . ') ORDER BY id', $orderIds);
        $out = [];
        foreach ($rows as $row) {
            $out[$row['order_id']][] = $row;
        }
        return $out;
    }

    public static function itemsText(array $items): string
    {
        return implode(', ', array_map(fn($i) => $i['qty'] . '× ' . $i['name'], $items));
    }

    public static function statusLabel(array $o): string
    {
        switch ($o['status']) {
            case 'pending': return $o['payment_method'] === 'counter' ? 'Pay at pickup' : 'Awaiting payment';
            case 'paid': return 'Paid';
            case 'preparing': return 'Preparing';
            case 'ready': return 'Ready';
            case 'completed': return 'Done';
            case 'unclaimed': return 'Not picked up';
            default: return 'Cancelled';
        }
    }

    // ===================================================================== formatting
    public static function formatSummaries(array $rows): array
    {
        $items = self::itemsFor(array_map(fn($r) => (int) $r['id'], $rows));
        return array_map(fn($r) => self::formatSummary($r, $items[$r['id']] ?? []), $rows);
    }

    public static function formatSummary(array $o, array $items): array
    {
        return [
            'ref' => $o['ref'],
            'id' => (int) $o['id'],
            'checkout_ref' => $o['checkout_ref'],
            'stall' => ['id' => $o['stall_id'], 'name' => $o['stall_name']],
            'status' => $o['status'],
            'status_label' => self::statusLabel($o),
            'progress' => $o['payment_method'] === 'counter' && !self::paidEarly($o)
                ? ['step' => self::COUNTER_STEPS[$o['status']] ?? (self::COUNTER_STEPS[self::lastReached($o)] ?? 0), 'total' => 4]
                : ['step' => self::STEPS[$o['status']] ?? (self::STEPS[self::lastReached($o)] ?? 0), 'total' => 5],
            'pay_at_pickup' => $o['payment_method'] === 'counter' && $o['paid_at'] === null && !in_array($o['status'], ['cancelled', 'unclaimed'], true),
            'pickup_date' => $o['pickup_date'],
            'pickup_day' => Support::dayLabel($o['pickup_date']),
            'pickup_time' => hm($o['pickup_time']),
            'table' => $o['table_code'],
            'total' => money($o['subtotal']),
            'items_count' => array_sum(array_map(fn($i) => (int) $i['qty'], $items)),
            'items_text' => self::itemsText($items),
            'payment_method' => $o['payment_method'],
            'placed_at' => iso($o['placed_at']),
            'refund_due' => ($refund = self::refundInfo($o)) !== null && $refund['status'] === 'due',
            'refund' => $refund,
        ];
    }

    /**
     * Refund of a cancelled paid order: null when nothing is owed,
     * otherwise its amount and whether the stall has refunded it yet.
     */
    public static function refundInfo(array $o): ?array
    {
        if ($o['status'] !== 'cancelled' || $o['refund_amount'] === null || (float) $o['refund_amount'] <= 0) {
            return null;
        }
        $done = $o['refunded_at'] !== null;
        $amount = Support::peso($o['refund_amount']);
        return [
            'status' => $done ? 'refunded' : 'due',
            'amount' => money($o['refund_amount']),
            'refunded_at' => iso($o['refunded_at']),
            'note' => $o['refund_note'],
            'text' => $done
                ? "$amount refunded on " . date('M j, g:i A', strtotime($o['refunded_at']))
                : "$amount to be refunded by {$o['stall_name']}",
        ];
    }

    /** A counter order whose cash was taken before pickup (the old Accept): it has a separate "paid" step. */
    private static function paidEarly(array $o): bool
    {
        return $o['payment_method'] === 'counter' && $o['paid_at'] !== null
            && ($o['completed_at'] === null || strtotime($o['paid_at']) < strtotime($o['completed_at']) - 1);
    }

    /** For a cancelled/unclaimed order: the last step it reached before that. */
    private static function lastReached(array $o): string
    {
        foreach (['completed' => 'completed_at', 'ready' => 'ready_at', 'preparing' => 'preparing_at', 'paid' => 'paid_at'] as $step => $col) {
            if (!empty($o[$col])) return $step;
        }
        return 'pending';
    }

    public static function formatItems(array $items): array
    {
        return array_map(fn($i) => [
            'sku' => $i['sku'],
            'name' => $i['name'],
            'qty' => (int) $i['qty'],
            'unit_price' => money($i['unit_price']),
            'addons' => array_map(fn($a) => ['name' => $a['name'], 'price' => money($a['price'])], json_decode((string) $i['addons'], true) ?: []),
            'note' => $i['note'],
            'line_total' => money($i['line_total']),
        ], $items);
    }

    public static function formatDetail(array $o): array
    {
        $items = self::itemsFor([(int) $o['id']])[$o['id']] ?? [];
        $out = self::formatSummary($o, $items);
        $time = fn(?string $dt) => $dt ? date('g:i A', strtotime($dt)) : null;
        $payLabel = $o['payment_method'] === 'gcash' ? 'GCash' : 'Cash at counter';
        if ($o['payment_method'] === 'counter') {
            // Pay when you pick it up (#82): payment is the last step. A stall that took the cash
            // early (the old Accept) still shows it as its own step.
            $paidEarly = self::paidEarly($o);
            $steps = array_values(array_filter([
                ['key' => 'placed', 'title' => 'Order placed', 'at' => $time($o['placed_at']), 'extra' => null],
                $paidEarly ? ['key' => 'paid', 'title' => 'Paid at the counter', 'at' => $time($o['paid_at']), 'extra' => $payLabel] : null,
                ['key' => 'preparing', 'title' => 'Preparing', 'at' => $time($o['preparing_at']), 'extra' => $o['stall_name']],
                ['key' => 'ready', 'title' => 'Ready for pickup', 'at' => $time($o['ready_at']), 'extra' => $o['counter_label']],
                ['key' => 'completed', 'title' => $paidEarly ? 'Picked up' : 'Paid and picked up', 'at' => $time($o['completed_at']),
                 'extra' => $paidEarly ? null : $payLabel . ' · ' . Support::peso($o['subtotal'])],
            ]));
        } else {
            $steps = [
                ['key' => 'placed', 'title' => 'Order placed', 'at' => $time($o['placed_at']), 'extra' => null],
                ['key' => 'paid', 'title' => 'Payment confirmed', 'at' => $time($o['paid_at']), 'extra' => $payLabel],
                ['key' => 'preparing', 'title' => 'Preparing', 'at' => $time($o['preparing_at']), 'extra' => $o['stall_name']],
                ['key' => 'ready', 'title' => 'Ready for pickup', 'at' => $time($o['ready_at']), 'extra' => $o['counter_label']],
                ['key' => 'completed', 'title' => 'Completed', 'at' => $time($o['completed_at']), 'extra' => null],
            ];
        }
        $refund = self::refundInfo($o);
        if ($o['status'] === 'unclaimed') {
            $steps = array_values(array_filter($steps, fn($s) => $s['at'] !== null));
            $steps[] = ['key' => 'unclaimed', 'title' => 'Not picked up', 'at' => $time($o['status_changed_at']), 'extra' => $o['stall_name']];
        }
        if ($o['status'] === 'cancelled') {
            $steps = array_values(array_filter($steps, fn($s) => $s['at'] !== null));
            $steps[] = ['key' => 'cancelled', 'title' => 'Cancelled', 'at' => $time($o['cancelled_at']), 'extra' => $o['cancel_reason']];
            if ($refund) {
                $steps[] = $refund['status'] === 'refunded'
                    ? ['key' => 'refund', 'title' => 'Refunded', 'at' => $time($o['refunded_at']), 'extra' => Support::peso($refund['amount'])]
                    : ['key' => 'refund', 'title' => 'Refund of ' . Support::peso($refund['amount']) . ' due', 'at' => null, 'extra' => null];
            }
        }
        $lastDone = -1;
        foreach ($steps as $i => $s) {
            if ($s['at'] !== null) $lastDone = $i;
        }
        $timeline = [];
        foreach ($steps as $i => $s) {
            $timeline[] = [
                'key' => $s['key'],
                'title' => $s['title'],
                'at' => $s['at'],
                'sub' => $s['at'] ? trim($s['at'] . ($s['extra'] ? ' · ' . $s['extra'] : '')) : null,
                'done' => $s['at'] !== null,
                'current' => $i === $lastDone,
            ];
        }
        return $out + [
            'headline' => self::HEADLINES[$o['status']] ?? '',
            'eta_text' => self::etaText($o),
            'counter' => $o['counter_label'],
            'payment_status' => $o['payment_status'],
            'cancel_reason' => $o['cancel_reason'],
            'can_cancel' => in_array($o['status'], ['pending', 'paid'], true),
            'items' => self::formatItems($items),
            'timeline' => $timeline,
        ];
    }

    private static function etaText(array $o): string
    {
        $pickup = Support::dayLabel($o['pickup_date']) . ' ' . Support::clockAmPm(hm($o['pickup_time']));
        switch ($o['status']) {
            case 'pending':
                return $o['payment_method'] === 'counter'
                    ? "The kitchen will start soon · pay " . Support::peso($o['subtotal']) . " at {$o['counter_label']} when you pick it up · pickup $pickup"
                    : 'Waiting for your GCash payment';
            case 'paid':
                return "The kitchen will start soon · pickup $pickup";
            case 'preparing':
                $elapsed = (int) floor((time() - strtotime($o['preparing_at'])) / 60);
                $left = max(1, (int) $o['prep_minutes'] - $elapsed);
                return "Ready in about $left minute" . ($left === 1 ? '' : 's');
            case 'ready':
                return $o['payment_method'] === 'counter' && $o['paid_at'] === null
                    ? 'Pay ' . Support::peso($o['subtotal']) . " and pick it up at {$o['counter_label']}"
                    : "Pick it up at {$o['counter_label']}";
            case 'completed':
                return 'Picked up at ' . date('g:i A', strtotime($o['completed_at']));
            case 'unclaimed':
                return 'This order was not picked up, so it was closed. '
                    . ($o['paid_at'] !== null ? 'Food that was already made is not refunded.' : 'Nothing was charged.');
            default:
                $refund = self::refundInfo($o);
                return ($o['cancel_reason'] ?: 'This order was cancelled.') . ($refund ? ' · ' . $refund['text'] : '');
        }
    }

    public static function formatCheckout(array $c): array
    {
        $orders = Db::all(self::orderSql() . ' WHERE o.checkout_id = ? ORDER BY o.id', [$c['id']]);
        $items = self::itemsFor(array_map(fn($o) => (int) $o['id'], $orders));
        $flatItems = [];
        foreach ($orders as $o) {
            foreach (self::formatItems($items[$o['id']] ?? []) as $item) {
                $flatItems[] = $item + ['stall_name' => $o['stall_name']];
            }
        }
        $table = null;
        if ($c['reservation_id']) {
            // A released (no-show) table is no longer theirs: the food is takeout.
            $r = Db::one("SELECT * FROM reservations WHERE id = ? AND status IN ('booked', 'checked_in', 'completed')", [$c['reservation_id']]);
            if ($r) {
                $table = ['code' => $r['table_code'], 'ref' => $r['ref'], 'window' => hm($r['start_time']) . ' – ' . hm($r['end_time'])];
            }
        }
        return [
            'ref' => $c['ref'],
            'payment_method' => $c['payment_method'],
            'payment_status' => $c['payment_status'],
            'subtotal' => money($c['subtotal']),
            'service_fee' => money($c['service_fee']),
            'total' => money($c['total']),
            'pickup_date' => $c['pickup_date'],
            'pickup_time' => hm($c['pickup_time']),
            'pickup_label' => Support::dayLabel($c['pickup_date']) . ' · ' . Support::clock(hm($c['pickup_time'])),
            'table' => $table,
            'created_at' => iso($c['created_at']),
            'paid_at' => iso($c['paid_at']),
            'orders' => array_map(fn($o) => [
                'ref' => $o['ref'],
                'id' => (int) $o['id'],
                'stall' => ['id' => $o['stall_id'], 'name' => $o['stall_name']],
                'counter' => $o['counter_label'],
                'status' => $o['status'],
                'status_label' => self::statusLabel($o),
                'subtotal' => money($o['subtotal']),
                'cancel_reason' => $o['cancel_reason'],
                'refund_due' => ($refund = self::refundInfo($o)) !== null && $refund['status'] === 'due',
                'refund' => $refund,
            ], $orders),
            'items' => $flatItems,
        ];
    }
}
