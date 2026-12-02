<?php
/**
 * Set a new password for one Kantina account (#127).
 *
 * After `php database/install.php` every demo account has the public password
 * "kantina123". Run this on the live server right after installing, at least for
 * the admin:
 *
 *   php tools/set-password.php admin            asks for the new password twice (hidden)
 *   php tools/set-password.php stall-01         a store account
 *   php tools/set-password.php 21-0942          a student (student ID or email)
 *
 *   echo 'new-password' | php tools/set-password.php admin --stdin
 *                                               for scripts; avoid typing passwords
 *                                               into commands (they end up in history)
 *
 * It uses the same database settings as the app (kantina/config.local.php).
 * The password is never shown or printed: only a bcrypt hash is saved.
 */
if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

$root = dirname(__DIR__);
require "$root/kantina/api/lib/bootstrap.php";
Config::load("$root/kantina", 'kantina');

$args = array_values(array_filter(array_slice($argv, 1), fn($a) => $a !== '--stdin'));
$fromStdin = in_array('--stdin', $argv, true);
$login = strtolower(trim($args[0] ?? ''));
if ($login === '') {
    fwrite(STDERR, "Usage: php tools/set-password.php <account | student ID | email> [--stdin]\n");
    exit(1);
}

// Store and admin accounts sign in with `account`, students with their student ID or email.
$user = Db::one('SELECT id, role, name, account, student_id FROM users WHERE account = ? OR student_id = ? OR email = ?', [$login, $login, $login]);
if (!$user) {
    fwrite(STDERR, "No account \"$login\" in the database.\n");
    exit(1);
}

/** Read one line without showing it on screen (when typed in a terminal). */
function ask(string $prompt): string
{
    fwrite(STDOUT, $prompt);
    $hide = function_exists('posix_isatty') ? posix_isatty(STDIN) : true;
    if ($hide) {
        @shell_exec('stty -echo 2>/dev/null');
    }
    $line = fgets(STDIN);
    if ($hide) {
        @shell_exec('stty echo 2>/dev/null');
        fwrite(STDOUT, "\n");
    }
    return $line === false ? '' : rtrim($line, "\r\n");
}

if ($fromStdin) {
    $password = rtrim((string) fgets(STDIN), "\r\n");
} else {
    $label = $user['account'] ?: $user['student_id'];
    echo "Setting a new password for {$user['name']} ({$label}, {$user['role']}).\n";
    $password = ask('New password: ');
    if (ask('Type it again: ') !== $password) {
        fwrite(STDERR, "The two passwords are different. Nothing was changed.\n");
        exit(1);
    }
}

// Same rule as Create account (8–72 characters; bcrypt only uses the first 72 bytes).
if (strlen($password) < 8 || strlen($password) > 72) {
    fwrite(STDERR, "Use 8 to 72 characters. Nothing was changed.\n");
    exit(1);
}
if ($password === 'kantina123') {
    fwrite(STDERR, "That's the public demo password. Choose another one. Nothing was changed.\n");
    exit(1);
}

Db::exec('UPDATE users SET password_hash = ? WHERE id = ?', [password_hash($password, PASSWORD_DEFAULT), $user['id']]);
echo "✓ Password changed for " . ($user['account'] ?: $user['student_id']) . ". Share it only privately with the team.\n";
