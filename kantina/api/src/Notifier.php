<?php
/**
 * Email notifications through the Brevo transactional email API
 * (third-party cloud service, HTTPS + API key).
 *
 *   order received   after GCash payment, or right away for pay-at-counter orders
 *   order ready      when the stall marks it ready (if the student keeps pickup alerts on)
 *   order cancelled  by the stall or by the 15-minute payment expiry
 *   reservation      when a table is booked, and a reminder 30 minutes before
 *   feedback reply   when the canteen answers a feedback ticket (CRM module, admin pages)
 *
 * Every email is saved in the notifications table. If no Brevo key is set,
 * the address is a demo one (@example.com) or the server can't reach Brevo,
 * the email is just logged — ordering never fails because of email.
 */
final class Notifier
{
    private const BREVO_URL = 'https://api.brevo.com/v3/smtp/email';

    public static function orderReceived(int $checkoutId): void
    {
        $c = Db::one('SELECT c.*, u.id AS uid, u.name, u.email FROM checkouts c JOIN users u ON u.id = c.user_id WHERE c.id = ?', [$checkoutId]);
        if (!$c || !$c['email']) {
            return;
        }
        $checkout = Orders::formatCheckout($c);
        $rows = '';
        foreach ($checkout['items'] as $i) {
            $addons = $i['addons'] ? ' <span style="color:#5D6E64">+ ' . self::e(implode(', ', array_column($i['addons'], 'name'))) . '</span>' : '';
            $rows .= '<tr><td style="padding:6px 0">' . $i['qty'] . '× ' . self::e($i['name']) . $addons
                . '<div style="color:#8B9990;font-size:12px">' . self::e($i['stall_name']) . '</div></td>'
                . '<td style="padding:6px 0;text-align:right">' . self::peso($i['line_total']) . '</td></tr>';
        }
        if ((float) $checkout['service_fee'] > 0) {
            $rows .= '<tr><td style="padding:6px 0;color:#5D6E64">Service fee</td><td style="text-align:right;color:#5D6E64">' . self::peso($checkout['service_fee']) . '</td></tr>';
        }
        $rows .= '<tr><td style="padding:10px 0;border-top:1px solid #E4E7E2"><strong>' . ($c['payment_method'] === 'counter' ? 'To pay when you pick it up' : 'Total paid')
            . '</strong></td><td style="padding:10px 0;border-top:1px solid #E4E7E2;text-align:right"><strong>' . self::peso($checkout['total']) . '</strong></td></tr>';
        $counters = implode(', ', array_map(fn($o) => self::e($o['stall']['name']) . ' (' . self::e($o['counter']) . ')', $checkout['orders']));
        $html = '<p>Hi ' . self::e(explode(' ', $c['name'])[0]) . ', thanks for your order!</p>'
            . '<p><strong>Pickup:</strong> ' . self::e(Support::dayLabel($checkout['pickup_date']) . ' · ' . Support::clockAmPm($checkout['pickup_time'])) . '<br><strong>Where:</strong> ' . $counters . '</p>'
            . '<table style="width:100%;border-collapse:collapse;font-size:14px">' . $rows . '</table>'
            . ($c['payment_method'] === 'counter' && count($checkout['orders']) > 1
                ? '<p style="color:#5D6E64;font-size:13px">You pay each counter for its own food when you pick it up.</p>' : '')
            . '<p style="color:#5D6E64;font-size:13px">Reference ' . self::e($checkout['ref']) . '. We will email you again when your food is ready.</p>';
        self::send((int) $c['uid'], 'order_received', $c['email'], $c['name'], 'Your Kantina order ' . $checkout['ref'], self::layout('Order received', $html));
    }

    public static function orderReady(int $orderId): void
    {
        $o = Db::one(Orders::orderSql() . ' WHERE o.id = ?', [$orderId]);
        if (!$o || !$o['customer_email']) {
            return;
        }
        if (!(int) Db::value('SELECT notify_ready FROM users WHERE id = ?', [$o['user_id']])) {
            return;   // the student turned pickup alerts off
        }
        $items = Orders::itemsText(Orders::itemsFor([(int) $o['id']])[$o['id']] ?? []);
        $html = '<p style="font-size:18px;margin:0 0 8px"><strong>Your food is ready!</strong></p>'
            . '<p>' . self::e($items) . ' from <strong>' . self::e($o['stall_name']) . '</strong> is waiting for you at <strong>' . self::e($o['counter_label']) . '</strong>.</p>'
            . ($o['payment_method'] === 'counter' && $o['paid_at'] === null
                ? '<p>Bring <strong>' . self::peso($o['subtotal']) . '</strong>: you pay when you pick it up.</p>' : '')
            . '<p style="color:#5D6E64;font-size:13px">Show order #' . (int) $o['id'] . ' (' . self::e($o['ref']) . ') at the counter.</p>';
        self::send((int) $o['user_id'], 'order_ready', $o['customer_email'], $o['customer_name'], 'Ready for pickup: ' . $o['stall_name'] . ' #' . $o['id'], self::layout('Ready for pickup', $html));
    }

    /** The canteen replied to the student's feedback ticket (admin pages, Crm::reply). */
    public static function feedbackReplied(int $feedbackId): void
    {
        $f = Db::one('SELECT f.*, u.name, u.email FROM feedback f JOIN users u ON u.id = f.user_id WHERE f.id = ?', [$feedbackId]);
        if (!$f || !$f['email'] || !$f['reply']) {
            return;
        }
        $html = '<p>Hi ' . self::e(explode(' ', $f['name'])[0]) . ', the canteen replied to your feedback'
            . ' (' . self::e(Crm::ticketNo((int) $f['id'])) . '):</p>'
            . '<p style="background:#F3F5F1;border-radius:10px;padding:12px">' . nl2br(self::e($f['reply'])) . '</p>'
            . '<p style="color:#5D6E64;font-size:13px">Your message: “' . self::e(mb_strimwidth($f['message'], 0, 160, '…')) . '”</p>';
        self::send((int) $f['user_id'], 'feedback_reply', $f['email'], $f['name'], 'Reply to your Kantina feedback', self::layout('We replied to your feedback', $html));
    }

    public static function reservationConfirmed(array $r): void
    {
        $u = Db::one('SELECT id, name, email FROM users WHERE id = ?', [$r['user_id']]);
        if (!$u || !$u['email']) {
            return;
        }
        // 12-hour times like the app ("1 PM – 1:45 PM"), #121
        $when = Support::dayLabel($r['res_date']) . ', ' . date('F j', strtotime($r['res_date'])) . ' · ' . Support::clockAmPm($r['start_time']) . ' – ' . Support::clockAmPm($r['end_time']);
        $hold = Support::addMinutes(hm($r['start_time']), (int) Config::get('reservations.grace_minutes', 10));
        $html = '<p>Hi ' . self::e(explode(' ', $u['name'])[0]) . ', your table is booked.</p>'
            . '<p><strong>Table:</strong> ' . self::e($r['table_code']) . '<br><strong>When:</strong> ' . self::e($when)
            . '<br><strong>Party:</strong> ' . (int) $r['party_size'] . '<br><strong>Where:</strong> Lawrence Bunzel Canteen</p>'
            . '<p style="color:#5D6E64;font-size:13px">Check in from the Kantina app when you arrive. Tables are released if nobody checks in by ' . self::e($hold) . '. Reference ' . self::e($r['ref']) . '.</p>';
        self::send((int) $u['id'], 'reservation_confirmed', $u['email'], $u['name'], 'Table ' . $r['table_code'] . ' reserved · ' . Support::dayLabel($r['res_date']) . ' ' . Support::clockAmPm($r['start_time']), self::layout('Table reserved', $html));
    }

    /** Sent about 30 minutes before the table time (see Reservations::sendReminders). */
    public static function reservationReminder(array $r): void
    {
        $u = Db::one('SELECT id, name, email FROM users WHERE id = ?', [$r['user_id']]);
        if (!$u || !$u['email']) {
            return;
        }
        $start = hm($r['start_time']);
        $hold = Support::addMinutes($start, (int) Config::get('reservations.grace_minutes', 10));
        $html = '<p>Hi ' . self::e(explode(' ', $u['name'])[0]) . ', your table is coming up.</p>'
            . '<p><strong>Table:</strong> ' . self::e($r['table_code']) . '<br><strong>When:</strong> ' . self::e(Support::dayLabel($r['res_date']) . ' · ' . Support::clockAmPm($start) . ' – ' . Support::clockAmPm($r['end_time']))
            . '<br><strong>Where:</strong> Lawrence Bunzel Canteen</p>'
            . '<p>Check in from the Kantina app when you get there. We hold the table until <strong>' . self::e(Support::clockAmPm($hold)) . '</strong>, then it is released for other students.</p>'
            . '<p style="color:#5D6E64;font-size:13px">Can\'t make it? Cancel it in the app so someone else can use it. Reference ' . self::e($r['ref']) . '.</p>';
        self::send((int) $u['id'], 'reservation_reminder', $u['email'], $u['name'], 'Reminder: table ' . $r['table_code'] . ' at ' . Support::clockAmPm($start), self::layout('Your table is coming up', $html));
    }

    /**
     * Orders cancelled by the stall or by the 15-minute payment expiry (#89): one email with
     * each order's reason, and the refund if one is owed.
     * Not sent when the student cancels it themselves.
     *
     * @param int[] $orderIds orders of the same student (e.g. one checkout)
     */
    public static function ordersCancelled(array $orderIds): void
    {
        if (!$orderIds) {
            return;
        }
        $rows = Db::all(Orders::orderSql() . ' WHERE o.id IN (' . implode(',', array_fill(0, count($orderIds), '?')) . ") AND o.status = 'cancelled' ORDER BY o.id", array_map('intval', $orderIds));
        if (!$rows || !$rows[0]['customer_email']) {
            return;
        }
        $first = $rows[0];
        $items = Orders::itemsFor(array_map(fn($o) => (int) $o['id'], $rows));
        $blocks = '';
        foreach ($rows as $o) {
            $refund = Orders::refundInfo($o);
            $blocks .= '<div style="background:#F3F5F1;border-radius:10px;padding:12px;margin:10px 0">'
                . '<strong>' . self::e($o['stall_name']) . '</strong> · order #' . (int) $o['id'] . ' (' . self::e($o['ref']) . ')<br>'
                . self::e(Orders::itemsText($items[$o['id']] ?? [])) . '<br>'
                . '<span style="color:#5D6E64">Reason: ' . self::e((string) $o['cancel_reason']) . '</span>'
                . ($refund ? '<br><strong>' . self::e($refund['text']) . '.</strong> Show order #' . (int) $o['id'] . ' at ' . self::e((string) $o['counter_label']) . ' to get it back.' : '')
                . '</div>';
        }
        $html = '<p>Hi ' . self::e(explode(' ', $first['customer_name'])[0]) . ', sorry: '
            . (count($rows) > 1 ? 'these orders were' : 'this order was') . ' cancelled.</p>' . $blocks
            . '<p style="color:#5D6E64;font-size:13px">You can order again in the Kantina app.</p>';
        $subject = count($rows) > 1
            ? 'Your Kantina orders were cancelled'
            : 'Order cancelled: ' . $first['stall_name'] . ' #' . (int) $first['id'];
        self::send((int) $first['user_id'], 'order_cancelled', $first['customer_email'], $first['customer_name'], $subject, self::layout('Order cancelled', $html));
    }

    // ------------------------------------------------------------------ sending
    private static function send(?int $userId, string $kind, string $to, string $name, string $subject, string $html): void
    {
        $status = 'logged';
        $providerId = null;
        $error = null;
        try {
            $key = (string) Config::get('email.brevo_api_key');
            $from = (string) Config::get('email.from_email');
            if ($key === '' || $from === '') {
                $error = 'Email not configured (no Brevo API key) — logged only';
            } elseif (preg_match('/@example\.(com|org|net)$/i', $to)) {
                $error = 'Demo address — logged only';
            } else {
                $res = HttpClient::request('POST', self::BREVO_URL, [
                    'sender' => ['name' => (string) Config::get('email.from_name', 'Kantina'), 'email' => $from],
                    'to' => [['email' => $to, 'name' => $name]],
                    'subject' => $subject,
                    'htmlContent' => $html,
                ], ['api-key' => $key], 8);
                if ($res['ok']) {
                    $status = 'sent';
                    $providerId = $res['body']['messageId'] ?? null;
                } else {
                    $status = 'failed';
                    $error = 'Brevo: ' . ($res['body']['message'] ?? $res['error']);
                }
            }
        } catch (Throwable $e) {
            $status = 'failed';
            $error = $e->getMessage();
        }
        try {
            Db::insert('notifications', [
                'user_id' => $userId, 'kind' => $kind, 'to_email' => $to, 'subject' => $subject,
                'body' => $html, 'status' => $status, 'provider_id' => $providerId, 'error' => $error,
            ]);
        } catch (Throwable $e) {
            error_log('[kantina] could not log notification: ' . $e->getMessage());
        }
    }

    private static function layout(string $title, string $content): string
    {
        return '<!DOCTYPE html><html><body style="margin:0;background:#F3F5F1;font-family:Segoe UI,Roboto,Helvetica,Arial,sans-serif;color:#132A1E">'
            . '<div style="max-width:520px;margin:0 auto;padding:24px 16px">'
            . '<div style="background:#015E2F;color:#fff;border-radius:14px 14px 0 0;padding:18px 22px;font-size:20px;font-weight:700">Kantina'
            . '<div style="font-size:13px;font-weight:400;opacity:.85">' . self::e($title) . '</div></div>'
            . '<div style="background:#fff;border-radius:0 0 14px 14px;padding:20px 22px;font-size:15px;line-height:1.5">' . $content . '</div>'
            . '<p style="text-align:center;color:#8B9990;font-size:12px">Lawrence Bunzel Canteen · University of San Carlos<br>You get this email because you used Kantina.</p>'
            . '</div></body></html>';
    }

    private static function e(?string $s): string
    {
        return htmlspecialchars((string) $s, ENT_QUOTES, 'UTF-8');
    }

    private static function peso($n): string
    {
        $n = (float) $n;
        return '₱' . number_format($n, fmod($n, 1.0) ? 2 : 0);
    }
}
