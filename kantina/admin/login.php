<?php
require __DIR__ . '/_init.php';

$error = null;
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_check();
    $account = strtolower(trim((string) ($_POST['account'] ?? '')));
    $req = new Request();
    try {
        // Same lockout as the app's sign-in: 5 wrong passwords lock this login for 10 minutes.
        Auth::checkThrottle($req, 'admin:' . $account);
        $user = Db::one("SELECT * FROM users WHERE role = 'admin' AND account = ?", [$account]);
        if ($user && password_verify((string) ($_POST['password'] ?? ''), $user['password_hash'])) {
            Support::kvDelete(Auth::throttleKey($req, 'admin:' . $account));
            session_regenerate_id(true);
            $_SESSION['admin'] = ['id' => (int) $user['id'], 'account' => $user['account'], 'name' => $user['name']];
            redirect('index.php');
        }
        Auth::recordFailure($req, 'admin:' . $account);
        $error = 'Wrong account or password.';
    } catch (HttpError $e) {
        $error = $e->getMessage();
    }
}
?><!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<title>Sign in · Kantina admin</title>
<link rel="stylesheet" href="admin.css">
</head>
<body>
<div class="login">
  <form class="card" method="post">
    <div class="brand-big">Kantina admin</div>
    <p class="muted" style="margin-top:0;">Stock, sales and reports (ERP) · customers and feedback (CRM), for the canteen admin.</p>
    <?php if ($error): ?><div class="flash error" role="alert"><?= h($error) ?></div><?php endif; ?>
    <?= csrf_field() ?>
    <div class="field">
      <label for="account">Account</label>
      <input type="text" id="account" name="account" autocomplete="username" required autofocus value="<?= h($_POST['account'] ?? '') ?>">
    </div>
    <div class="field">
      <label for="password">Password</label>
      <input type="password" id="password" name="password" autocomplete="current-password" required>
    </div>
    <button class="btn" type="submit" style="width:100%;justify-content:center;">Sign in</button>
    <p class="small muted" style="margin-bottom:0;">Demo: admin / kantina123</p>
  </form>
</div>
</body>
</html>
