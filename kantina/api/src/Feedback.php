<?php
/**
 * Student feedback. Each message is a ticket in the CRM module (TCK-0007).
 *
 *   POST /feedback   send feedback (optionally about one of my orders)
 *   GET  /feedback   my feedback, with its status and the canteen's reply
 *
 * The canteen admin replies on the admin pages (Feedback tickets, see Crm::reply).
 */
final class Feedback
{
    public const CATEGORIES = ['order_issue', 'complaint', 'suggestion', 'praise'];
    private const LABELS = [
        'order_issue' => 'Problem with an order', 'complaint' => 'Complaint',
        'suggestion' => 'Suggestion', 'praise' => 'Praise',
        'open' => 'Sent', 'in_progress' => 'Being looked at', 'resolved' => 'Answered',
    ];

    public static function routes(Router $r): void
    {
        $r->post('/feedback', [self::class, 'create'], [Auth::student()]);
        $r->get('/feedback', [self::class, 'index'], [Auth::student()]);
    }

    public static function format(array $f): array
    {
        return [
            'id' => (int) $f['id'],
            'ticket_no' => Crm::ticketNo((int) $f['id']),
            'order_ref' => $f['order_ref'],
            'stall' => $f['stall_id'] ? ['id' => $f['stall_id'], 'name' => $f['stall_name'] ?? null] : null,
            'category' => $f['category'],
            'category_label' => self::LABELS[$f['category']],
            'rating' => $f['rating'] === null ? null : (int) $f['rating'],
            'message' => $f['message'],
            'status' => $f['status'],
            'status_label' => self::LABELS[$f['status']],
            'reply' => $f['reply'],
            'created_at' => iso($f['created_at']),
            'updated_at' => iso($f['updated_at']),
        ];
    }

    private static function sql(): string
    {
        return 'SELECT f.*, s.name AS stall_name FROM feedback f LEFT JOIN stalls s ON s.id = f.stall_id';
    }

    public static function index(Request $req): array
    {
        return ['feedback' => array_map([self::class, 'format'], Db::all(
            self::sql() . ' WHERE f.user_id = ? ORDER BY f.created_at DESC, f.id DESC LIMIT 50',
            [$req->user['id']]
        ))];
    }

    public static function create(Request $req): array
    {
        $d = Validator::check($req->body(), [
            'category' => 'required|in:' . implode(',', self::CATEGORIES),
            'message' => 'required|string|min:3|max:2000',
            'rating' => 'int|min:1|max:5',
            'order_ref' => 'string|max:20',
        ]);
        $uid = (int) $req->user['id'];

        // An order is optional, but if given it must be one of mine (its stall goes on the ticket).
        $stallId = null;
        if (!empty($d['order_ref'])) {
            $stallId = Db::value('SELECT stall_id FROM orders WHERE ref = ? AND user_id = ?', [$d['order_ref'], $uid]);
            if (!$stallId) {
                throw new HttpError(422, 'validation_error', 'Choose one of your own orders.', ['order_ref' => 'Not one of your orders.']);
            }
        }

        $id = Db::insert('feedback', [
            'user_id' => $uid,
            'order_ref' => $d['order_ref'] ?? null,
            'stall_id' => $stallId,
            'category' => $d['category'],
            'rating' => $d['rating'] ?? null,
            'message' => $d['message'],
        ]);

        return [['feedback' => self::format(Db::one(self::sql() . ' WHERE f.id = ?', [$id]))], 201];
    }
}
