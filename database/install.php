<?php
/**
 * Kantina installer — creates the database and imports database/kantina.sql.
 * Works on Windows and Mac (XAMPP). Run it from the project folder:
 *
 *   php database/install.php
 *   php database/install.php --port=3307 --password=secret
 *   php database/install.php --db=s24104801_kantina --user=s24104801_kantina --password=...
 *
 * Options: --host (127.0.0.1) --port (3306) --user (root) --password ('')
 *          --db (kantina)  --yes (skip the question)
 *
 * WARNING: re-importing drops and recreates the Kantina tables (only ours —
 * other databases on your MySQL server are not touched).
 *
 * On a server without a terminal, import database/kantina.sql with
 * phpMyAdmin instead (see docs/DEPLOYMENT.md).
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit("Run this from the command line: php database/install.php\n");
}

$opts = getopt('', ['host:', 'port:', 'user:', 'password::', 'db:', 'yes', 'help']);
if (isset($opts['help'])) {
    echo file_get_contents(__FILE__, false, null, 0, 900);
    exit(0);
}

$host = $opts['host'] ?? '127.0.0.1';
$port = (int) ($opts['port'] ?? 3306);
$user = $opts['user'] ?? 'root';
$pass = isset($opts['password']) && $opts['password'] !== false ? (string) $opts['password'] : '';
$db = $opts['db'] ?? 'kantina';
$file = __DIR__ . '/kantina.sql';

if (!preg_match('/^[A-Za-z0-9_]+$/', $db)) {
    exit("Invalid database name: $db\n");
}

echo "Kantina installer\n";
echo "MySQL: {$user}@{$host}:{$port}, database `{$db}`\n";
if (!isset($opts['yes'])) {
    echo "This will (re)create the Kantina tables in this database. Continue? [y/N] ";
    $answer = strtolower(trim((string) fgets(STDIN)));
    if ($answer !== 'y' && $answer !== 'yes') {
        exit("Cancelled.\n");
    }
}

try {
    $pdo = new PDO("mysql:host=$host;port=$port;charset=utf8mb4", $user, $pass, [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
    ]);
    // Import with MySQL 8's strict defaults so the file is known to work on any server.
    $pdo->exec("SET SESSION sql_mode = 'ONLY_FULL_GROUP_BY,STRICT_TRANS_TABLES,NO_ZERO_IN_DATE,NO_ZERO_DATE,ERROR_FOR_DIVISION_BY_ZERO,NO_ENGINE_SUBSTITUTION'");
} catch (PDOException $e) {
    fwrite(STDERR, "Could not connect to MySQL: {$e->getMessage()}\n");
    fwrite(STDERR, "Is MySQL running in the XAMPP control panel? Wrong port? Try --port=3307\n");
    exit(1);
}

$pdo->exec("CREATE DATABASE IF NOT EXISTS `$db` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");
$pdo->exec("USE `$db`");
$sql = file_get_contents($file);
// Remove full-line comments, then split into statements at ";" + newline.
$sql = preg_replace('/^\s*--.*$/m', '', $sql);
$statements = array_filter(array_map('trim', preg_split('/;\s*\n/', $sql)), 'strlen');
$count = 0;
foreach ($statements as $statement) {
    try {
        $pdo->exec($statement);
        $count++;
    } catch (PDOException $e) {
        fwrite(STDERR, "\nError in kantina.sql: {$e->getMessage()}\nStatement starts with: " . substr($statement, 0, 160) . "\n");
        exit(1);
    }
}
echo "✓ {$count} statements imported into `{$db}`\n";

echo "\nDone. Demo logins (password for all: kantina123)\n";
echo "  Student app ........ 21-0942\n";
echo "  Store console ...... stall-01 (Lola's Silog) … stall-04 (Grill Station)\n";
echo "  Admin pages ........ admin  (ERP: stock, sales, reports · CRM: customers, feedback)\n";
if ($port !== 3306 || $user !== 'root' || $pass !== '' || $db !== 'kantina') {
    echo "\nYour MySQL settings differ from the defaults — put them in kantina/config.local.php\n";
    echo "(copy kantina/config.sample.php).\n";
}
