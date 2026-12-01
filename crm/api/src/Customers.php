<?php
/**
 * Customers and their history.
 *
 *   - A customer is a Kantina student. Kantina sends a `customer` object with
 *     every call; the CRM creates the customer the first time and refreshes
 *     the name/email after that (upsert).
 *   - Every order and ticket is stored in crm_interactions (the
 *     customer timeline). UNIQUE (type, ref) makes recordOrder idempotent.
 */
final class Customers
{
    // ------------------------------------------------------------ reading

    public static function format(array $c): array
    {
        return [
            'kantina_user_id' => (int) $c['kantina_user_id'],
            'student_id' => $c['student_id'],
            'name' => $c['name'],
            'email' => $c['email'],
            'orders_count' => (int) $c['orders_count'],
            'total_spent' => money($c['total_spent']),
            'first_order_at' => iso($c['first_order_at']),
            'last_order_at' => iso($c['last_order_at']),
            'created_at' => iso($c['created_at']),
        ];
    }

    public static function formatInteraction(array $i): array
    {
        return [
            'type' => $i['type'],
            'ref' => $i['ref'],
            'amount' => $i['amount'] === null ? null : money($i['amount']),
            'note' => $i['note'],
            'created_at' => iso($i['created_at']),
        ];
    }

    /** Search by name, student ID or email. */
    public static function list(?string $q = null, int $limit = 200): array
    {
        $sql = 'SELECT * FROM crm_customers';
        $args = [];
        if ($q !== null && trim($q) !== '') {
            $sql .= ' WHERE name LIKE ? OR student_id LIKE ? OR email LIKE ?';
            $like = '%' . trim($q) . '%';
            $args = [$like, $like, $like];
        }
        return Db::all($sql . ' ORDER BY total_spent DESC, name LIMIT ' . max(1, $limit), $args);
    }

    public static function byKantinaId(int $kantinaUserId): array
    {
        $c = Db::one('SELECT * FROM crm_customers WHERE kantina_user_id = ?', [$kantinaUserId]);
        if (!$c) {
            throw new HttpError(404, 'customer_not_found', 'No CRM customer for that Kantina user.');
        }
        return $c;
    }

    public static function byId(int $id, bool $lock = false): array
    {
        $c = Db::one('SELECT * FROM crm_customers WHERE id = ?' . ($lock ? ' FOR UPDATE' : ''), [$id]);
        if (!$c) {
            throw new HttpError(404, 'customer_not_found', 'Customer not found.');
        }
        return $c;
    }

    public static function interactions(int $customerId, int $limit = 100): array
    {
        return Db::all("SELECT * FROM crm_interactions WHERE customer_id = ? AND type IN ('order_completed', 'ticket') ORDER BY created_at DESC, id DESC LIMIT " . max(1, $limit), [$customerId]);
    }

    // ------------------------------------------------------------ writing

    /**
     * Create the customer or refresh their name/email. Returns the row (locked
     * when called inside a transaction, so its totals can be updated safely).
     */
    public static function upsert($in): array
    {
        $c = Validator::check(is_array($in) ? $in : [], [
            'kantina_user_id' => 'required|int|min:1',
            'student_id' => 'string|max:20',
            'name' => 'required|string|min:1|max:120',
            'email' => 'email|max:120',
        ]);
        // INSERT … ON DUPLICATE KEY UPDATE: one statement, safe if two calls arrive at once.
        Db::exec(
            'INSERT INTO crm_customers (kantina_user_id, student_id, name, email) VALUES (?, ?, ?, ?)
             ON DUPLICATE KEY UPDATE student_id = COALESCE(VALUES(student_id), student_id),
                                     name = VALUES(name), email = COALESCE(VALUES(email), email)',
            [$c['kantina_user_id'], $c['student_id'] ?? null, $c['name'], isset($c['email']) ? strtolower($c['email']) : null]
        );
        return Db::one('SELECT * FROM crm_customers WHERE kantina_user_id = ? FOR UPDATE', [$c['kantina_user_id']]);
    }

    /**
     * POST /orders: a Kantina order was completed. Adds it to the timeline
     * and the totals. Idempotent by order_ref: a repeat returns the same result
     * and adds nothing.
     *
     * @return array [customerRow, duplicate(bool)]
     */
    public static function recordOrder(array $in): array
    {
        $d = Validator::check($in, [
            'customer' => 'required|array',
            'order_ref' => 'required|string|max:40',
            'stall_id' => 'string|max:40',
            'stall_name' => 'string|max:80',
            'amount' => 'required|number|min:0|max:100000',
            'completed_at' => 'string|max:40',
        ]);
        $at = self::parseTime($d['completed_at'] ?? null);

        try {
            return Db::tx(function () use ($d, $in, $at) {
                $customer = self::upsert($in['customer']);

                $existing = Db::value("SELECT 1 FROM crm_interactions WHERE type = 'order_completed' AND ref = ?", [$d['order_ref']]);
                if ($existing) {
                    return [$customer, true];
                }

                Db::insert('crm_interactions', [
                    'customer_id' => $customer['id'],
                    'type' => 'order_completed',
                    'ref' => $d['order_ref'],
                    'amount' => $d['amount'],
                    'note' => $d['stall_name'] ?? $d['stall_id'] ?? null,
                    'created_at' => $at,
                ]);
                Db::exec(
                    'UPDATE crm_customers
                        SET orders_count = orders_count + 1, total_spent = total_spent + ?,
                            first_order_at = COALESCE(first_order_at, ?),
                            last_order_at = GREATEST(COALESCE(last_order_at, ?), ?)
                      WHERE id = ?',
                    [$d['amount'], $at, $at, $at, $customer['id']]
                );
                return [self::byId((int) $customer['id']), false];
            });
        } catch (PDOException $e) {
            // The same order arrived twice at the same moment: the UNIQUE key let one through.
            if ($e->getCode() === '23000') {
                $row = Db::one("SELECT * FROM crm_interactions WHERE type = 'order_completed' AND ref = ?", [$d['order_ref']]);
                if ($row) {
                    return [self::byId((int) $row['customer_id']), true];
                }
            }
            throw $e;
        }
    }

    /** ISO 8601 or "Y-m-d H:i:s" → MySQL DATETIME in the app's time zone (default: now). */
    public static function parseTime(?string $value): string
    {
        if ($value) {
            $t = strtotime($value);
            if ($t !== false) {
                return date('Y-m-d H:i:s', $t);
            }
        }
        return date('Y-m-d H:i:s');
    }
}
