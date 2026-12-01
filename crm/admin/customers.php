<?php
require __DIR__ . '/_init.php';
require_login();

$id = isset($_GET['id']) ? (int) $_GET['id'] : null;

// ---- Detail view ----
if ($id) {
    try {
        $c = Customers::byId($id);
    } catch (HttpError $e) {
        flash('error', $e->getMessage());
        redirect('customers.php');
    }
    $timeline = Customers::interactions($id);
    $tickets = Tickets::forCustomer($id);

    layout_start($c['name'], 'customers');
    ?>
    <div class="page-head">
      <div>
        <div class="small"><a href="customers.php">← All customers</a></div>
        <h1><?= h($c['name']) ?></h1>
        <div class="muted"><?= h($c['student_id'] ?: '—') ?> · <?= h($c['email'] ?: 'no email') ?> · Kantina user #<?= (int) $c['kantina_user_id'] ?></div>
      </div>
    </div>

    <div class="grid grid-3">
      <div class="card stat"><div class="label">Orders</div><div class="value"><?= (int) $c['orders_count'] ?></div></div>
      <div class="card stat"><div class="label">Total spent</div><div class="value"><?= peso($c['total_spent']) ?></div></div>
      <div class="card stat"><div class="label">Last order</div><div class="value" style="font-size:18px;"><?= $c['last_order_at'] ? h(date('M j, Y', strtotime($c['last_order_at']))) : '—' ?></div>
        <div class="small muted">Customer since <?= h(date('M j, Y', strtotime($c['first_order_at'] ?: $c['created_at']))) ?></div></div>
    </div>

    <div class="grid grid-2">
      <div class="card">
        <h2>Timeline</h2>
        <?php if (!$timeline): ?><p class="muted">Nothing yet.</p><?php else: ?>
        <ul class="timeline">
          <?php foreach ($timeline as $i): ?>
            <li>
              <div>
                <?php if ($i['type'] === 'order_completed'): ?>
                  <strong>Order <?= h($i['ref']) ?></strong> · <?= peso($i['amount']) ?><div class="small muted"><?= h($i['note']) ?></div>
                <?php else: ?>
                  <strong>Ticket <a href="tickets.php?no=<?= h(urlencode($i['ref'])) ?>"><?= h($i['ref']) ?></a></strong><div class="small muted"><?= h($i['note']) ?></div>
                <?php endif; ?>
                <div class="small muted"><?= h(date('M j, Y g:i A', strtotime($i['created_at']))) ?></div>
              </div>
            </li>
          <?php endforeach; ?>
        </ul>
        <?php endif; ?>
      </div>

      <div>
        <div class="card">
          <h2>Tickets</h2>
          <?php if (!$tickets): ?><p class="muted">No feedback from this customer.</p><?php else: ?>
          <table>
            <tr><th>Ticket</th><th>Category</th><th>Rating</th><th>Status</th></tr>
            <?php foreach ($tickets as $t): ?>
              <tr class="clickable" onclick="location.href='tickets.php?no=<?= h(urlencode($t['ticket_no'])) ?>'">
                <td><a href="tickets.php?no=<?= h(urlencode($t['ticket_no'])) ?>"><?= h($t['ticket_no']) ?></a></td>
                <td><?= h(Tickets::LABELS[$t['category']]) ?></td>
                <td><?= stars($t['rating'] === null ? null : (int) $t['rating']) ?></td>
                <td><?= status_badge($t['status']) ?></td>
              </tr>
            <?php endforeach; ?>
          </table>
          <?php endif; ?>
        </div>
      </div>
    </div>
    <?php
    layout_end();
    exit;
}

// ---- List view ----
$q = trim((string) ($_GET['q'] ?? ''));
$customers = Customers::list($q);

layout_start('Customers', 'customers');
?>
<div class="page-head">
  <div>
    <h1>Customers</h1>
    <div class="muted">Kantina students, their orders and feedback. Customers are added automatically when Kantina sends their first order or feedback.</div>
  </div>
  <form method="get" class="filters">
    <div class="field"><label for="q">Search</label><input type="text" id="q" name="q" value="<?= h($q) ?>" placeholder="Name, student ID or email"></div>
    <button class="btn secondary" type="submit">Search</button>
    <?php if ($q !== ''): ?><a class="btn secondary" href="customers.php">Clear</a><?php endif; ?>
  </form>
</div>

<div class="card table-wrap">
  <?php if (!$customers): ?><p class="muted"><?= $q !== '' ? 'No customers match "' . h($q) . '".' : 'No customers yet.' ?></p><?php else: ?>
  <table>
    <tr><th>Customer</th><th>Student ID</th><th class="num">Orders</th><th class="num">Total spent</th><th>Last order</th></tr>
    <?php foreach ($customers as $c): ?>
      <tr class="clickable" onclick="location.href='customers.php?id=<?= (int) $c['id'] ?>'">
        <td><a href="customers.php?id=<?= (int) $c['id'] ?>"><?= h($c['name']) ?></a><div class="small muted"><?= h($c['email']) ?></div></td>
        <td><?= h($c['student_id']) ?></td>
        <td class="num"><?= (int) $c['orders_count'] ?></td>
        <td class="num"><?= peso($c['total_spent']) ?></td>
        <td class="muted"><?= $c['last_order_at'] ? h(date('M j, Y', strtotime($c['last_order_at']))) : '—' ?></td>
      </tr>
    <?php endforeach; ?>
  </table>
  <?php endif; ?>
</div>
<?php
layout_end();
