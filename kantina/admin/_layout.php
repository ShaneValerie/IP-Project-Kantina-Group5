<?php
/** Page frame for the admin pages. */

function layout_start(string $title, string $active): void
{
    $admin = $_SESSION['admin'] ?? null;
    $nav = [
        'ERP' => [
            'products' => ['products.php', 'Products & stock'],
            'sales' => ['sales.php', 'Sales ledger'],
            'reports' => ['reports.php', 'Reports'],
        ],
        'CRM' => [
            'customers' => ['customers.php', 'Customers'],
            'tickets' => ['tickets.php', 'Feedback tickets'],
        ],
    ];
    ?><!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<title><?= h($title) ?> · Kantina admin</title>
<link rel="stylesheet" href="admin.css">
</head>
<body>
<div class="shell">
  <nav class="side" aria-label="Admin">
    <div class="brand">Kantina admin<small>Lawrence Bunzel Canteen</small></div>
    <a href="index.php"<?= $active === 'index' ? ' class="active" aria-current="page"' : '' ?>>Dashboard</a>
    <?php foreach ($nav as $group => $links): ?>
      <span class="small" style="padding:12px 10px 2px;opacity:.7;text-transform:uppercase;letter-spacing:.06em;"><?= h($group) ?></span>
      <?php foreach ($links as $key => [$href, $label]): ?>
        <a href="<?= $href ?>"<?= $key === $active ? ' class="active" aria-current="page"' : '' ?>><?= h($label) ?></a>
      <?php endforeach; ?>
    <?php endforeach; ?>
    <div class="spacer"></div>
    <a href="../">Open the student app</a>
    <?php if ($admin): ?>
      <span class="small" style="padding:0 10px;opacity:.8;">Signed in as <?= h($admin['name']) ?></span>
      <a href="logout.php">Sign out</a>
    <?php endif; ?>
  </nav>
  <main class="main">
    <?php if ($f = flash()): ?>
      <div class="flash <?= $f[0] === 'ok' ? 'ok' : 'error' ?>" role="status"><?= h($f[1]) ?></div>
    <?php endif; ?>
<?php
}

function layout_end(): void
{
    ?>
  </main>
</div>
</body>
</html>
<?php
}
