<?php
require __DIR__ . '/_init.php';
require_login();

// ---- Reply / change status (POST) ----
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_check();
    $no = (string) ($_POST['ticket_no'] ?? '');
    $t = Crm::ticket($no);
    if ($t && ($_POST['action'] ?? '') === 'update') {
        try {
            [$t, $emailed] = Crm::reply((int) $t['id'], [
                'status' => $_POST['status'] ?? '',
                'reply' => $_POST['reply'] ?? '',
            ]);
            flash('ok', "Saved $no (" . Crm::LABELS[$t['status']] . ')' . ($emailed ? ' — the student sees the reply and was emailed.' : '.'));
        } catch (HttpError $e) {
            flash('error', $e->getMessage());
        }
    }
    redirect('tickets.php?no=' . urlencode($no));
}

// ---- Detail view ----
if (!empty($_GET['no'])) {
    $t = Crm::ticket((string) $_GET['no']);
    if (!$t) {
        flash('error', 'Ticket not found.');
        redirect('tickets.php');
    }
    $no = Crm::ticketNo((int) $t['id']);

    layout_start($no, 'tickets');
    ?>
    <div class="page-head">
      <div>
        <div class="small"><a href="tickets.php">← All tickets</a></div>
        <h1><?= h($no) ?> <?= ticket_badge($t['status']) ?></h1>
        <div class="muted"><?= h(Crm::LABELS[$t['category']]) ?> · received <?= h(date('M j, Y g:i A', strtotime($t['created_at']))) ?></div>
      </div>
    </div>

    <div class="grid grid-2">
      <div class="card">
        <h2>Feedback</h2>
        <p class="message"><?= h($t['message']) ?></p>
        <table>
          <tr><th>Customer</th><td><a href="customers.php?id=<?= (int) $t['user_id'] ?>"><?= h($t['customer_name']) ?></a><div class="small muted"><?= h($t['student_id']) ?></div></td></tr>
          <tr><th>Rating</th><td><?= stars($t['rating'] === null ? null : (int) $t['rating']) ?></td></tr>
          <tr><th>Order</th><td><?= $t['order_ref'] ? '<a href="sales.php?so=' . h(urlencode($t['order_ref'])) . '"><code>' . h($t['order_ref']) . '</code></a>' : '<span class="muted">—</span>' ?></td></tr>
          <tr><th>Stall</th><td><?= $t['stall_name'] ? h($t['stall_name']) : '<span class="muted">—</span>' ?></td></tr>
          <?php if ($t['resolved_at']): ?><tr><th>Resolved</th><td><?= h(date('M j, Y g:i A', strtotime($t['resolved_at']))) ?></td></tr><?php endif; ?>
        </table>
      </div>

      <div class="card">
        <h2>Reply to the student</h2>
        <form method="post">
          <?= csrf_field() ?>
          <input type="hidden" name="action" value="update">
          <input type="hidden" name="ticket_no" value="<?= h($no) ?>">
          <div class="field"><label for="reply">Reply (the student sees this in the app and gets it by email)</label>
            <textarea id="reply" name="reply" maxlength="2000" rows="6"><?= h($t['reply']) ?></textarea></div>
          <div class="field"><label for="status">Status</label>
            <select id="status" name="status">
              <?php foreach (Crm::STATUSES as $s): ?>
                <option value="<?= h($s) ?>"<?= $s === $t['status'] ? ' selected' : '' ?>><?= h(Crm::LABELS[$s]) ?></option>
              <?php endforeach; ?>
            </select></div>
          <button class="btn" type="submit">Save</button>
          <p class="small muted" style="margin:10px 0 0;">A reply is required to resolve a ticket.</p>
        </form>
      </div>
    </div>
    <?php
    layout_end();
    exit;
}

// ---- List view ----
$status = isset($_GET['status']) && in_array($_GET['status'], Crm::STATUSES, true) ? $_GET['status'] : null;
$tickets = Crm::tickets($status);
$counts = Crm::summary()['tickets'];

layout_start('Feedback tickets', 'tickets');
?>
<div class="page-head">
  <div>
    <h1>Feedback tickets</h1>
    <div class="muted">Feedback students send from the app. Reply and resolve them here; the student sees the reply and gets it by email.</div>
  </div>
</div>

<div class="tabs">
  <a href="tickets.php"<?= $status ? '' : ' class="active"' ?>>All (<?= array_sum($counts) ?>)</a>
  <?php foreach (Crm::STATUSES as $s): ?>
    <a href="tickets.php?status=<?= h($s) ?>"<?= $status === $s ? ' class="active"' : '' ?>><?= h(Crm::LABELS[$s]) ?> (<?= (int) $counts[$s] ?>)</a>
  <?php endforeach; ?>
</div>

<div class="card table-wrap">
  <?php if (!$tickets): ?><p class="muted">No tickets<?= $status ? ' with this status' : '' ?>.</p><?php else: ?>
  <table>
    <tr><th>Ticket</th><th>Customer</th><th>Category</th><th>Rating</th><th>Message</th><th>Status</th><th>Received</th></tr>
    <?php foreach ($tickets as $t): $no = Crm::ticketNo((int) $t['id']); ?>
      <tr class="clickable" onclick="location.href='tickets.php?no=<?= h(urlencode($no)) ?>'">
        <td><a href="tickets.php?no=<?= h(urlencode($no)) ?>"><?= h($no) ?></a></td>
        <td><?= h($t['customer_name']) ?><div class="small muted"><?= h($t['student_id']) ?></div></td>
        <td><?= h(Crm::LABELS[$t['category']]) ?></td>
        <td><?= stars($t['rating'] === null ? null : (int) $t['rating']) ?></td>
        <td style="max-width:320px;" class="muted"><?= h(mb_strimwidth($t['message'], 0, 80, '…')) ?></td>
        <td><?= ticket_badge($t['status']) ?></td>
        <td class="muted nowrap"><?= h(date('M j, g:i A', strtotime($t['created_at']))) ?></td>
      </tr>
    <?php endforeach; ?>
  </table>
  <?php endif; ?>
</div>
<?php
layout_end();
