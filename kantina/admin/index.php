<?php
require __DIR__ . '/_init.php';
require_login();

// ERP module
$today = Erp::salesReport(null, date('Y-m-d'), date('Y-m-d'));
$week = Erp::salesReport(null, date('Y-m-d', strtotime('-6 days')), date('Y-m-d'));
$openSales = (int) Db::value("SELECT COUNT(*) FROM erp_sales_orders WHERE status = 'open'");
$lowStock = Erp::lowStock();
$recent = Erp::sales([], 6);
$names = stall_names();
$max = max(array_map(fn($d) => $d['revenue'], $week['by_day'])) ?: 1;
// CRM module
$crm = Crm::summary();
$latestTickets = array_slice(Crm::tickets(null, 50), 0, 6);
$topCustomers = array_slice(Crm::customers(null, 5), 0, 5);
// Emails (Brevo)
$emails = Db::all('SELECT * FROM notifications ORDER BY id DESC LIMIT 10');

layout_start('Dashboard', 'index');
?>
<div class="page-head">
  <div>
    <h1>Dashboard</h1>
    <div class="muted"><?= h(date('l, F j, Y')) ?></div>
  </div>
</div>

<div class="grid grid-4">
  <div class="card stat"><div class="label">Revenue today</div><div class="value"><?= peso($today['totals']['revenue']) ?></div>
    <div class="small muted"><?= (int) $today['totals']['orders'] ?> paid orders · <?= $openSales ?> unpaid</div></div>
  <div class="card stat"><div class="label">Low-stock items</div><div class="value"><?= count($lowStock) ?></div>
    <div class="small muted">at or below their reorder level</div></div>
  <div class="card stat"><div class="label">Open tickets</div><div class="value"><?= $crm['tickets']['open'] ?></div>
    <div class="small muted"><?= $crm['tickets']['in_progress'] ?> in progress · <?= $crm['tickets']['resolved'] ?> resolved</div></div>
  <div class="card stat"><div class="label">Customers</div><div class="value"><?= $crm['customers'] ?></div>
    <div class="small muted">average rating <?= $crm['average_rating'] === null ? '—' : h($crm['average_rating']) . ' / 5' ?></div></div>
</div>

<div class="grid grid-2">
  <div class="card">
    <h2>Revenue, last 7 days · <?= peso($week['totals']['revenue']) ?></h2>
    <div class="bars">
      <?php foreach ($week['by_day'] as $d): ?>
        <div class="bar" style="height:<?= round($d['revenue'] / $max * 100) ?>%" title="<?= h($d['date'] . ': ' . peso($d['revenue'])) ?>"></div>
      <?php endforeach; ?>
    </div>
    <div class="bar-labels"><?php foreach ($week['by_day'] as $d): ?><span><?= h($d['label']) ?></span><?php endforeach; ?></div>
  </div>
  <div class="card">
    <h2>Needs restocking</h2>
    <?php if (!$lowStock): ?><p class="muted">All items are above their reorder level.</p><?php else: ?>
    <table>
      <tr><th>Item</th><th>Stall</th><th class="num">Stock</th><th class="num">Reorder at</th></tr>
      <?php foreach ($lowStock as $p): ?>
        <tr>
          <td><a href="products.php?stall=<?= h($p['stall_id']) ?>#<?= h($p['sku']) ?>"><?= h($p['name']) ?></a></td>
          <td><?= h($p['stall_name']) ?></td>
          <td class="num"><span class="badge <?= (int) $p['stock'] <= 0 ? 'bad' : 'warn' ?>"><?= (int) $p['stock'] ?></span></td>
          <td class="num"><?= (int) $p['reorder_level'] ?></td>
        </tr>
      <?php endforeach; ?>
    </table>
    <?php endif; ?>
  </div>
</div>

<div class="grid grid-2">
  <div class="card">
    <h2>Latest feedback tickets</h2>
    <?php if (!$latestTickets): ?><p class="muted">No tickets yet.</p><?php else: ?>
    <table>
      <tr><th>Ticket</th><th>Customer</th><th>Category</th><th>Status</th></tr>
      <?php foreach ($latestTickets as $t): $no = Crm::ticketNo((int) $t['id']); ?>
        <tr class="clickable" onclick="location.href='tickets.php?no=<?= h(urlencode($no)) ?>'">
          <td><a href="tickets.php?no=<?= h(urlencode($no)) ?>"><?= h($no) ?></a></td>
          <td><?= h($t['customer_name']) ?></td>
          <td><?= h(Crm::LABELS[$t['category']]) ?></td>
          <td><?= ticket_badge($t['status']) ?></td>
        </tr>
      <?php endforeach; ?>
    </table>
    <?php endif; ?>
  </div>
  <div class="card">
    <h2>Top customers by spending</h2>
    <table>
      <tr><th>Customer</th><th class="num">Orders</th><th class="num">Total spent</th></tr>
      <?php foreach ($topCustomers as $c): ?>
        <tr class="clickable" onclick="location.href='customers.php?id=<?= (int) $c['id'] ?>'">
          <td><a href="customers.php?id=<?= (int) $c['id'] ?>"><?= h($c['name']) ?></a><div class="small muted"><?= h($c['student_id']) ?></div></td>
          <td class="num"><?= (int) $c['orders_count'] ?></td>
          <td class="num"><?= peso($c['total_spent']) ?></td>
        </tr>
      <?php endforeach; ?>
    </table>
  </div>
</div>

<div class="card">
  <h2>Latest sales</h2>
  <table>
    <tr><th>SO</th><th>Channel</th><th>Reference</th><th>Stall</th><th>Status</th><th class="num">Total</th><th>Time</th></tr>
    <?php foreach ($recent as $so): ?>
      <tr>
        <td><a href="sales.php?so=<?= h($so['so_no']) ?>"><?= h($so['so_no']) ?></a></td>
        <td><?= $so['channel'] === 'kantina' ? '<span class="badge">Kantina app</span>' : '<span class="badge gray">Walk-in</span>' ?></td>
        <td><?= h($so['external_ref'] ?? '—') ?></td>
        <td><?= h($names[$so['stall_id']] ?? $so['stall_id']) ?></td>
        <td><?= sale_badge($so['status']) ?></td>
        <td class="num"><?= peso($so['total']) ?></td>
        <td class="muted"><?= h(date('M j, g:i A', strtotime($so['created_at']))) ?></td>
      </tr>
    <?php endforeach; ?>
  </table>
</div>

<div class="card table-wrap" id="emails">
  <h2>Recent emails</h2>
  <p class="small muted" style="margin-top:-6px;">Sent through Brevo. <strong>logged</strong> = not sent (no Brevo key yet, or a demo <code>@example.com</code> address). <strong>failed</strong> shows Brevo's error.</p>
  <?php if (!$emails): ?><p class="muted">No emails yet.</p><?php else: ?>
  <table>
    <tr><th>When</th><th>Kind</th><th>To</th><th>Subject</th><th>Status</th></tr>
    <?php foreach ($emails as $e): ?>
      <tr>
        <td class="muted nowrap"><?= h(date('M j, g:i A', strtotime($e['created_at']))) ?></td>
        <td class="small"><?= h(str_replace('_', ' ', $e['kind'])) ?></td>
        <td class="small"><?= h($e['to_email']) ?></td>
        <td><?= h($e['subject']) ?></td>
        <td><span class="badge <?= ['sent' => 'ok', 'logged' => 'gray', 'failed' => 'bad'][$e['status']] ?? '' ?>" title="<?= h((string) $e['error']) ?>"><?= h($e['status']) ?></span>
          <?php if ($e['status'] === 'failed' && $e['error']): ?><div class="small muted"><?= h($e['error']) ?></div><?php endif; ?></td>
      </tr>
    <?php endforeach; ?>
  </table>
  <?php endif; ?>
</div>
<?php
layout_end();
