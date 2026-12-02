<?php
/**
 * ERP module (internal): item master, stock and the sales ledger.
 *
 *   Item master   menu_items holds each item's price, stock, availability and
 *                 reorder level. Staff change them in the store console, the
 *                 canteen admin on the admin pages (Products & stock).
 *   Stock         every change is recorded in erp_stock_movements with the
 *                 balance after it (sale, cancelled sale, restock, count).
 *   Sales ledger  every stall order is a sales order (erp_sales_orders), with
 *                 the walk-in counter sales: open → paid (counts as revenue),
 *                 or cancelled (the stock goes back).
 *   Reports       revenue by day / hour / channel and top items, from paid sales.
 *
 * Order changes call these functions inside the order's own database
 * transaction, so an order and its stock and ledger entries are saved
 * together or not at all.
 */
final class Erp
{
    // ===================================================================== item master
    public static function item(string $sku, bool $lock = false): ?array
    {
        return Db::one('SELECT * FROM menu_items WHERE sku = ?' . ($lock ? ' FOR UPDATE' : ''), [$sku]);
    }

    private static function mustItem(string $sku, bool $lock = false): array
    {
        $item = self::item($sku, $lock);
        if (!$item) {
            throw new HttpError(404, 'item_not_found', "No item with SKU $sku.");
        }
        return $item;
    }

    /** SKU from the stall and item name: lolas-silog + "Garlic Rice" -> LS-GARLIC-RICE */
    public static function makeSku(string $stallId, string $name): string
    {
        $prefix = implode('', array_map(fn($part) => strtoupper($part[0] ?? ''), explode('-', $stallId)));
        $slug = strtoupper(trim(preg_replace('/[^A-Za-z0-9]+/', '-', $name), '-'));
        $base = substr($prefix . '-' . $slug, 0, 36);
        $sku = $base;
        $n = 2;
        while (self::item($sku)) {
            $sku = $base . '-' . $n++;
        }
        return $sku;
    }

    /** New item (store console or admin). Returns the menu_items row. */
    public static function createProduct(array $in, string $actor): array
    {
        $d = Validator::check($in, [
            'stall_id' => 'required|string',
            'name' => 'required|string|min:2|max:80',
            'type' => 'in:menu,addon',
            'price' => 'required|number|min:0|max:10000',
            'stock' => 'int|min:0|max:10000',
            'track_stock' => 'bool',
            'reorder_level' => 'int|min:0|max:10000',
            'is_active' => 'bool',
        ]);
        if (!Db::value('SELECT 1 FROM stalls WHERE id = ?', [$d['stall_id']])) {
            throw new HttpError(422, 'validation_error', 'Unknown stall.', ['stall_id' => 'Unknown stall.']);
        }
        $type = $d['type'] ?? 'menu';
        $track = $d['track_stock'] ?? true;
        $stock = $track ? ($d['stock'] ?? 0) : 0;
        $sku = self::makeSku($d['stall_id'], $d['name']);
        Db::tx(function () use ($sku, $d, $type, $track, $stock, $actor) {
            $sort = (int) Db::value('SELECT COALESCE(MAX(sort_order), 0) + 1 FROM menu_items WHERE stall_id = ?', [$d['stall_id']]);
            Db::insert('menu_items', [
                'sku' => $sku,
                'stall_id' => $d['stall_id'],
                'type' => $type,
                'section' => $type === 'addon' ? 'Add-ons' : 'Menu',
                'name' => $d['name'],
                'sort_order' => $sort,
                'price' => $d['price'],
                'stock' => $stock,
                'track_stock' => $track ? 1 : 0,
                'reorder_level' => $d['reorder_level'] ?? ($track ? 5 : 0),
                'is_active' => ($d['is_active'] ?? true) ? 1 : 0,
            ]);
            if ($track) {
                Db::insert('erp_stock_movements', [
                    'sku' => $sku, 'qty_change' => $stock, 'balance_after' => $stock, 'reason' => 'opening',
                    'reference' => 'NEW', 'note' => 'New item', 'created_by' => $actor,
                ]);
            }
        });
        return self::mustItem($sku);
    }

    /** Change price / availability / reorder level, or set the stock to an exact count. */
    public static function updateProduct(string $sku, array $in, string $actor): array
    {
        $d = Validator::check($in, [
            'price' => 'number|min:0|max:10000',
            'stock' => 'int|min:0|max:10000',
            'reorder_level' => 'int|min:0|max:10000',
            'is_active' => 'bool',
        ]);
        Db::tx(function () use ($sku, $d, $actor) {
            $item = self::mustItem($sku, true);
            $sets = [];
            $params = [];
            foreach (['price', 'reorder_level'] as $field) {
                if (array_key_exists($field, $d)) {
                    $sets[] = "$field = ?";
                    $params[] = $d[$field];
                }
            }
            if (array_key_exists('is_active', $d)) {
                $sets[] = 'is_active = ?';
                $params[] = $d['is_active'] ? 1 : 0;
            }
            if ($sets) {
                $params[] = $sku;
                Db::exec('UPDATE menu_items SET ' . implode(', ', $sets) . ' WHERE sku = ?', $params);
            }
            if (array_key_exists('stock', $d) && (int) $item['track_stock'] && (int) $d['stock'] !== (int) $item['stock']) {
                self::changeStock($sku, (int) $d['stock'] - (int) $item['stock'], 'adjustment', 'COUNT', 'Stock count set to ' . $d['stock'], $actor);
            }
        });
        return self::mustItem($sku);
    }

    /** Restock (positive) or remove stock (negative: spoilage, count corrections). */
    public static function adjustStock(string $sku, int $qtyChange, ?string $note, string $actor): array
    {
        if ($qtyChange === 0) {
            throw new HttpError(422, 'validation_error', 'Quantity change cannot be 0.', ['qty_change' => 'Cannot be 0.']);
        }
        return Db::tx(function () use ($sku, $qtyChange, $note, $actor) {
            $item = self::mustItem($sku, true);
            if (!(int) $item['track_stock']) {
                throw new HttpError(422, 'not_tracked', "{$item['name']} is made to order — stock is not tracked.");
            }
            $reason = $qtyChange > 0 ? 'restock' : 'adjustment';
            return self::changeStock($sku, $qtyChange, $reason, strtoupper($reason), $note, $actor);
        });
    }

    /**
     * Add or remove stock and record the movement. Must run inside Db::tx().
     * Items that aren't stock-tracked (made to order) are left alone.
     * Returns the updated menu_items row.
     */
    public static function changeStock(string $sku, int $delta, string $reason, ?string $reference, ?string $note, string $actor): array
    {
        $item = self::mustItem($sku, true);
        if (!(int) $item['track_stock']) {
            return $item;
        }
        $before = (int) $item['stock'];
        $after = $before + $delta;
        if ($after < 0) {
            throw new HttpError(409, 'sold_out', $before <= 0
                ? "{$item['name']} is sold out today."
                : "Only $before {$item['name']} left — please lower the quantity.", ['sku' => $sku]);
        }
        Db::exec('UPDATE menu_items SET stock = ? WHERE sku = ?', [$after, $sku]);
        Db::insert('erp_stock_movements', [
            'sku' => $sku, 'qty_change' => $delta, 'balance_after' => $after, 'reason' => $reason,
            'reference' => $reference, 'note' => $note, 'created_by' => $actor,
        ]);
        $item['stock'] = $after;
        return $item;
    }

    public static function movements(string $sku, int $limit = 20): array
    {
        return Db::all('SELECT * FROM erp_stock_movements WHERE sku = ? ORDER BY id DESC LIMIT ' . max(1, $limit), [$sku]);
    }

    /** Stock-tracked items at or below their reorder level. */
    public static function lowStock(): array
    {
        return Db::all(
            'SELECT m.*, s.name AS stall_name FROM menu_items m JOIN stalls s ON s.id = m.stall_id
              WHERE m.track_stock = 1 AND m.stock <= m.reorder_level ORDER BY m.stock, m.name'
        );
    }

    // ===================================================================== sales ledger
    /**
     * Record a stall order as an open sales order and take its stock.
     * $lines: [['sku' => …, 'qty' => …, 'unit_price' => …], …] (add-ons as their own lines).
     * Must run inside the order's transaction: a sold-out line throws 409 and nothing is saved.
     */
    public static function recordSale(string $orderRef, string $stallId, array $lines, string $actor): string
    {
        $id = Db::insert('erp_sales_orders', [
            'channel' => 'kantina',
            'external_ref' => $orderRef,
            'stall_id' => $stallId,
            'status' => 'open',
        ]);
        $soNo = sprintf('SO-%06d', $id);
        Db::exec('UPDATE erp_sales_orders SET so_no = ? WHERE id = ?', [$soNo, $id]);
        usort($lines, fn($a, $b) => strcmp($a['sku'], $b['sku']));   // same lock order everywhere
        $total = 0;
        foreach ($lines as $line) {
            $item = self::mustItem($line['sku'], true);
            if (!(int) $item['is_active']) {
                throw new HttpError(409, 'not_available', "{$item['name']} is not available right now.", ['sku' => $line['sku']]);
            }
            self::changeStock($line['sku'], -(int) $line['qty'], 'sale', $soNo, null, $actor);
            $lineTotal = round((float) $line['unit_price'] * (int) $line['qty'], 2);
            $total += $lineTotal;
            Db::insert('erp_sales_order_lines', [
                'sales_order_id' => $id, 'sku' => $line['sku'], 'name' => $item['name'],
                'qty' => (int) $line['qty'], 'unit_price' => $line['unit_price'], 'line_total' => $lineTotal,
            ]);
        }
        Db::exec('UPDATE erp_sales_orders SET total = ? WHERE id = ?', [$total, $id]);
        return $soNo;
    }

    /** The order was paid (GCash, or cash when picked up): the sale now counts as revenue. */
    public static function paySale(string $orderRef): void
    {
        Db::exec("UPDATE erp_sales_orders SET status = 'paid', paid_at = COALESCE(paid_at, NOW()) WHERE external_ref = ? AND status = 'open'", [$orderRef]);
    }

    /** The order was cancelled: cancel its sale and put the stock back. Run inside the order's transaction. */
    public static function cancelSale(string $orderRef, string $actor): void
    {
        $so = Db::one('SELECT * FROM erp_sales_orders WHERE external_ref = ? FOR UPDATE', [$orderRef]);
        if (!$so || $so['status'] === 'cancelled') {
            return;
        }
        $lines = Db::all('SELECT sku, qty FROM erp_sales_order_lines WHERE sales_order_id = ? ORDER BY sku', [$so['id']]);
        foreach ($lines as $line) {
            self::changeStock($line['sku'], (int) $line['qty'], 'sale_cancel', $so['so_no'], 'Order cancelled', $actor);
        }
        Db::exec("UPDATE erp_sales_orders SET status = 'cancelled', cancelled_at = NOW() WHERE id = ?", [$so['id']]);
    }

    /** By SO number (SO-000123) or order ref (KTN-90214). */
    public static function sale(string $ref): ?array
    {
        return Db::one('SELECT * FROM erp_sales_orders WHERE so_no = ? OR external_ref = ?', [$ref, $ref]);
    }

    public static function saleLines(int $saleId): array
    {
        return Db::all('SELECT * FROM erp_sales_order_lines WHERE sales_order_id = ? ORDER BY id', [$saleId]);
    }

    /** Filters: stall, status, channel, from, to (Y-m-d), q (SO number or order ref). */
    public static function sales(array $f, int $limit = 50, int $offset = 0): array
    {
        [$where, $params] = self::saleFilters($f);
        return Db::all(
            'SELECT * FROM erp_sales_orders' . $where . ' ORDER BY created_at DESC, id DESC LIMIT ' . max(1, $limit) . ' OFFSET ' . max(0, $offset),
            $params
        );
    }

    public static function countSales(array $f): int
    {
        [$where, $params] = self::saleFilters($f);
        return (int) Db::value('SELECT COUNT(*) FROM erp_sales_orders' . $where, $params);
    }

    private static function saleFilters(array $f): array
    {
        $where = [];
        $params = [];
        foreach (['stall' => 'stall_id', 'status' => 'status', 'channel' => 'channel'] as $key => $col) {
            if (!empty($f[$key])) {
                $where[] = "$col = ?";
                $params[] = $f[$key];
            }
        }
        if (!empty($f['from'])) {
            $where[] = 'created_at >= ?';
            $params[] = $f['from'] . ' 00:00:00';
        }
        if (!empty($f['to'])) {
            $where[] = 'created_at <= ?';
            $params[] = $f['to'] . ' 23:59:59';
        }
        if (!empty($f['q'])) {
            $where[] = '(so_no LIKE ? OR external_ref LIKE ?)';
            $params[] = '%' . $f['q'] . '%';
            $params[] = '%' . $f['q'] . '%';
        }
        return [$where ? ' WHERE ' . implode(' AND ', $where) : '', $params];
    }

    // ===================================================================== reports (paid sales only)
    /** [from, to] as Y-m-d strings; defaults to the last 7 days including today. */
    public static function range(?string $from, ?string $to, int $defaultDays = 7): array
    {
        $to = $to && strtotime($to) ? date('Y-m-d', strtotime($to)) : date('Y-m-d');
        $from = $from && strtotime($from) ? date('Y-m-d', strtotime($from)) : date('Y-m-d', strtotime($to . ' -' . ($defaultDays - 1) . ' days'));
        if ($from > $to) {
            [$from, $to] = [$to, $from];
        }
        return [$from, $to];
    }

    private static function reportWhere(?string $stall, string $from, string $to): array
    {
        $sql = " WHERE so.status = 'paid' AND so.created_at BETWEEN ? AND ?";
        $params = ["$from 00:00:00", "$to 23:59:59"];
        if ($stall) {
            $sql .= ' AND so.stall_id = ?';
            $params[] = $stall;
        }
        return [$sql, $params];
    }

    public static function salesReport(?string $stall, string $from, string $to): array
    {
        [$where, $params] = self::reportWhere($stall, $from, $to);
        $totals = Db::one("SELECT COUNT(*) AS orders, COALESCE(SUM(so.total), 0) AS revenue FROM erp_sales_orders so $where", $params);
        $orders = (int) $totals['orders'];
        $revenue = money($totals['revenue']);

        $days = [];
        for ($d = strtotime($from); $d <= strtotime($to); $d += 86400) {
            $key = date('Y-m-d', $d);
            $days[$key] = ['date' => $key, 'label' => date('D', $d), 'revenue' => 0.0, 'orders' => 0];
        }
        foreach (Db::all("SELECT DATE(so.created_at) AS d, COUNT(*) AS orders, SUM(so.total) AS revenue FROM erp_sales_orders so $where GROUP BY DATE(so.created_at)", $params) as $row) {
            if (isset($days[$row['d']])) {
                $days[$row['d']]['revenue'] = money($row['revenue']);
                $days[$row['d']]['orders'] = (int) $row['orders'];
            }
        }

        $hours = [];
        foreach (Db::all("SELECT HOUR(so.created_at) AS h, COUNT(*) AS orders, SUM(so.total) AS revenue FROM erp_sales_orders so $where GROUP BY HOUR(so.created_at) ORDER BY h", $params) as $row) {
            $hours[] = ['hour' => (int) $row['h'], 'orders' => (int) $row['orders'], 'revenue' => money($row['revenue'])];
        }

        $byChannel = [];
        foreach (Db::all("SELECT so.channel, COUNT(*) AS orders, SUM(so.total) AS revenue FROM erp_sales_orders so $where GROUP BY so.channel", $params) as $row) {
            $byChannel[$row['channel']] = ['orders' => (int) $row['orders'], 'revenue' => money($row['revenue'])];
        }

        return [
            'stall' => $stall,
            'from' => $from,
            'to' => $to,
            'totals' => [
                'revenue' => $revenue,
                'orders' => $orders,
                'avg_ticket' => $orders ? round($revenue / $orders, 2) : 0,
            ],
            'by_channel' => $byChannel,
            'by_day' => array_values($days),
            'by_hour' => $hours,
        ];
    }

    public static function topItems(?string $stall, string $from, string $to, int $limit = 5, ?string $type = 'menu'): array
    {
        [$where, $params] = self::reportWhere($stall, $from, $to);
        $typeSql = '';
        if ($type) {
            $typeSql = ' AND m.type = ?';
            $params[] = $type;
        }
        return array_map(fn($r) => [
            'sku' => $r['sku'],
            'name' => $r['name'],
            'qty' => (int) $r['qty'],
            'revenue' => money($r['revenue']),
        ], Db::all(
            "SELECT l.sku, m.name, SUM(l.qty) AS qty, SUM(l.line_total) AS revenue
             FROM erp_sales_order_lines l
             JOIN erp_sales_orders so ON so.id = l.sales_order_id
             JOIN menu_items m ON m.sku = l.sku
             $where $typeSql
             GROUP BY l.sku, m.name
             ORDER BY qty DESC, revenue DESC
             LIMIT " . max(1, min(50, $limit)),
            $params
        ));
    }
}
