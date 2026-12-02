<?php
/**
 * CRM module (internal): customers and feedback tickets.
 *
 *   Customers   every student account is a customer. Their history and totals
 *               (orders, money spent, last order) come from their completed
 *               orders, so they are always up to date.
 *   Tickets     every feedback message is a ticket (TCK-0007 = feedback #7).
 *               The canteen admin replies and moves it open → in_progress →
 *               resolved on the admin pages; the student sees the reply in the
 *               app and gets it by email.
 *
 * Used by the admin pages (Customers, Feedback tickets, Dashboard) and by
 * Feedback.php for the ticket number.
 */
final class Crm
{
    public const STATUSES = ['open', 'in_progress', 'resolved'];
    public const LABELS = [
        'order_issue' => 'Order issue', 'complaint' => 'Complaint', 'suggestion' => 'Suggestion', 'praise' => 'Praise',
        'open' => 'Open', 'in_progress' => 'In progress', 'resolved' => 'Resolved',
    ];

    // ===================================================================== customers
    private static function customerSql(string $where = ''): string
    {
        return "SELECT u.id, u.student_id, u.name, u.email, u.created_at,
                       COUNT(o.id) AS orders_count, COALESCE(SUM(o.subtotal), 0) AS total_spent,
                       MIN(o.completed_at) AS first_order_at, MAX(o.completed_at) AS last_order_at
                  FROM users u
             LEFT JOIN orders o ON o.user_id = u.id AND o.status = 'completed'
                 WHERE u.role = 'student' $where
              GROUP BY u.id, u.student_id, u.name, u.email, u.created_at";
    }

    /** Search by name, student ID or email; biggest spenders first. */
    public static function customers(?string $q = null, int $limit = 200): array
    {
        $where = '';
        $args = [];
        if ($q !== null && trim($q) !== '') {
            $where = 'AND (u.name LIKE ? OR u.student_id LIKE ? OR u.email LIKE ?)';
            $like = '%' . trim($q) . '%';
            $args = [$like, $like, $like];
        }
        return Db::all(self::customerSql($where) . ' ORDER BY total_spent DESC, u.name LIMIT ' . max(1, $limit), $args);
    }

    public static function customer(int $userId): ?array
    {
        return Db::one(self::customerSql('AND u.id = ?'), [$userId]);
    }

    /** Completed orders and feedback, newest first. */
    public static function timeline(int $userId, int $limit = 100): array
    {
        $events = [];
        foreach (Db::all(
            "SELECT o.ref, o.subtotal, o.completed_at, s.name AS stall_name
               FROM orders o JOIN stalls s ON s.id = o.stall_id
              WHERE o.user_id = ? AND o.status = 'completed' ORDER BY o.completed_at DESC LIMIT " . max(1, $limit),
            [$userId]
        ) as $o) {
            $events[] = ['type' => 'order_completed', 'ref' => $o['ref'], 'amount' => money($o['subtotal']), 'note' => $o['stall_name'], 'created_at' => $o['completed_at']];
        }
        foreach (Db::all('SELECT id, category, order_ref, created_at FROM feedback WHERE user_id = ? ORDER BY created_at DESC LIMIT ' . max(1, $limit), [$userId]) as $f) {
            $events[] = [
                'type' => 'ticket', 'ref' => self::ticketNo((int) $f['id']), 'amount' => null,
                'note' => self::LABELS[$f['category']] . ($f['order_ref'] ? ' · ' . $f['order_ref'] : ''), 'created_at' => $f['created_at'],
            ];
        }
        usort($events, fn($a, $b) => strcmp((string) $b['created_at'], (string) $a['created_at']));
        return array_slice($events, 0, $limit);
    }

    // ===================================================================== tickets
    /** Feedback #7 is ticket TCK-0007. */
    public static function ticketNo(int $feedbackId): string
    {
        return sprintf('TCK-%04d', $feedbackId);
    }

    private static function ticketSql(): string
    {
        return 'SELECT f.*, u.name AS customer_name, u.student_id, s.name AS stall_name
                  FROM feedback f JOIN users u ON u.id = f.user_id LEFT JOIN stalls s ON s.id = f.stall_id';
    }

    /** Open tickets first, then newest. */
    public static function tickets(?string $status = null, int $limit = 200): array
    {
        $sql = self::ticketSql();
        $args = [];
        if ($status !== null && $status !== '') {
            if (!in_array($status, self::STATUSES, true)) {
                throw new HttpError(422, 'validation_error', 'Unknown status.');
            }
            $sql .= ' WHERE f.status = ?';
            $args[] = $status;
        }
        return Db::all($sql . " ORDER BY FIELD(f.status, 'open', 'in_progress', 'resolved'), f.created_at DESC LIMIT " . max(1, $limit), $args);
    }

    public static function ticketsFor(int $userId): array
    {
        return Db::all(self::ticketSql() . ' WHERE f.user_id = ? ORDER BY f.created_at DESC', [$userId]);
    }

    /** By feedback id (7) or ticket number (TCK-0007). */
    public static function ticket($ref): ?array
    {
        $id = preg_match('/^TCK-(\d+)$/i', (string) $ref, $m) ? (int) $m[1] : (int) $ref;
        return Db::one(self::ticketSql() . ' WHERE f.id = ?', [$id]);
    }

    /**
     * Save a reply and/or a new status. A ticket can only be resolved with a reply.
     * Emails the student when the reply is new or changed. Returns [ticket, emailed].
     */
    public static function reply(int $feedbackId, array $in): array
    {
        $d = Validator::check($in, [
            'status' => 'required|in:' . implode(',', self::STATUSES),
            'reply' => 'string|max:2000',
        ]);
        $ticket = self::ticket($feedbackId);
        if (!$ticket) {
            throw new HttpError(404, 'ticket_not_found', 'Ticket not found.');
        }
        $reply = array_key_exists('reply', $d) ? $d['reply'] : $ticket['reply'];
        $reply = $reply === '' ? null : $reply;
        if ($d['status'] === 'resolved' && $reply === null) {
            throw new HttpError(422, 'validation_error', 'Write a reply to the student before resolving the ticket.', ['reply' => 'Required to resolve.']);
        }
        if ($d['status'] === $ticket['status'] && (string) $reply === (string) $ticket['reply']) {
            return [$ticket, false];   // nothing changed
        }
        Db::exec(
            "UPDATE feedback SET status = ?, reply = ?,
                    resolved_at = CASE WHEN ? = 'resolved' THEN COALESCE(resolved_at, NOW()) ELSE NULL END
              WHERE id = ?",
            [$d['status'], $reply, $d['status'], $feedbackId]
        );
        $emailed = false;
        if ($reply !== null && $reply !== $ticket['reply'] && class_exists('Notifier')) {
            Notifier::feedbackReplied($feedbackId);
            $emailed = true;
        }
        return [self::ticket($feedbackId), $emailed];
    }

    // ===================================================================== dashboard
    public static function summary(): array
    {
        $tickets = ['open' => 0, 'in_progress' => 0, 'resolved' => 0];
        foreach (Db::all('SELECT status, COUNT(*) AS n FROM feedback GROUP BY status') as $row) {
            $tickets[$row['status']] = (int) $row['n'];
        }
        $rating = Db::one('SELECT AVG(rating) AS avg_rating, COUNT(rating) AS rated FROM feedback WHERE rating IS NOT NULL');
        $orders = Db::one("SELECT COUNT(*) AS n, COALESCE(SUM(subtotal), 0) AS spent FROM orders WHERE status = 'completed'");
        return [
            'customers' => (int) Db::value("SELECT COUNT(*) FROM users WHERE role = 'student'"),
            'orders' => (int) $orders['n'],
            'revenue' => money($orders['spent']),
            'tickets' => $tickets,
            'average_rating' => $rating['rated'] ? round((float) $rating['avg_rating'], 1) : null,
            'rated_tickets' => (int) $rating['rated'],
        ];
    }
}
