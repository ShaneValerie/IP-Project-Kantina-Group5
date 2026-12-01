<?php
/**
 * Shared setup for the admin pages: library, modules, session login, helpers.
 *
 * The admin pages are where the canteen admin uses the two internal modules:
 *   ERP module  Products & stock, Sales ledger, Reports   (api/src/Erp.php)
 *   CRM module  Customers, Feedback tickets               (api/src/Crm.php)
 * They sign in with a Kantina account whose role is "admin" (demo: admin / kantina123).
 *
 * New admin page? Start it with:
 *   require __DIR__ . '/_init.php';
 *   require_login();
 *   layout_start('Title', 'key');   ...   layout_end();
 * and add it to the $nav list in _layout.php. Every POST form needs
 * csrf_field() inside the form and csrf_check() in the handler.
 * (_init.php and _layout.php can't be opened directly: see kantina/.htaccess.)
 */
require_once __DIR__ . '/../api/lib/bootstrap.php';
Config::load(dirname(__DIR__), 'kantina');
foreach (['Support', 'Auth', 'Catalog', 'Erp', 'Orders', 'Reservations', 'Crm', 'Feedback', 'Notifier'] as $module) {
    require_once __DIR__ . "/../api/src/$module.php";
}
require_once __DIR__ . '/_layout.php';

session_name('kantina_admin');
session_start();

function h($value): string
{
    return htmlspecialchars((string) $value, ENT_QUOTES, 'UTF-8');
}

function peso($amount): string
{
    $amount = (float) $amount;
    return '₱' . number_format($amount, fmod($amount, 1.0) ? 2 : 0);
}

function redirect(string $to): void
{
    header('Location: ' . $to);
    exit;
}

function flash(?string $type = null, ?string $message = null): ?array
{
    if ($type !== null) {
        $_SESSION['flash'] = [$type, $message];
        return null;
    }
    $f = $_SESSION['flash'] ?? null;
    unset($_SESSION['flash']);
    return $f;
}

function csrf_token(): string
{
    if (empty($_SESSION['csrf'])) {
        $_SESSION['csrf'] = bin2hex(random_bytes(16));
    }
    return $_SESSION['csrf'];
}

function csrf_field(): string
{
    return '<input type="hidden" name="csrf" value="' . h(csrf_token()) . '">';
}

/** Call at the top of every POST handler. */
function csrf_check(): void
{
    if (!hash_equals($_SESSION['csrf'] ?? '', (string) ($_POST['csrf'] ?? ''))) {
        http_response_code(400);
        exit('Your session expired. Go back and try again.');
    }
}

/** The signed-in admin, or a redirect to the sign-in page. */
function require_login(): array
{
    if (empty($_SESSION['admin'])) {
        redirect('login.php');
    }
    return $_SESSION['admin'];
}

/** Who made a change, for the stock movement history: "admin:admin". */
function actor(): string
{
    return 'admin:' . ($_SESSION['admin']['account'] ?? 'admin');
}

/** Run an action and turn API-style errors into a flash message. */
function attempt(callable $fn, string $success): void
{
    try {
        $fn();
        flash('ok', $success);
    } catch (HttpError $e) {
        flash('error', $e->getMessage());
    } catch (Throwable $e) {
        flash('error', Config::get('debug') ? $e->getMessage() : 'Something went wrong.');
    }
}

/** ['lolas-silog' => "Lola's Silog", …] */
function stall_names(): array
{
    $names = [];
    foreach (Db::all('SELECT id, name FROM stalls ORDER BY sort_order, name') as $s) {
        $names[$s['id']] = $s['name'];
    }
    return $names;
}

/** Sales ledger status: open / paid / cancelled. */
function sale_badge(string $status): string
{
    $class = ['paid' => 'ok', 'open' => 'warn', 'cancelled' => 'gray'][$status] ?? '';
    return '<span class="badge ' . $class . '">' . h($status) . '</span>';
}

/** Feedback ticket status: open / in progress / resolved. */
function ticket_badge(string $status): string
{
    $class = ['open' => 'bad', 'in_progress' => 'warn', 'resolved' => 'ok'][$status] ?? 'gray';
    return '<span class="badge ' . $class . '">' . h(Crm::LABELS[$status] ?? $status) . '</span>';
}

function stars(?int $rating): string
{
    return $rating ? '<span class="stars" title="' . $rating . ' of 5">' . str_repeat('★', $rating) . str_repeat('☆', 5 - $rating) . '</span>' : '<span class="muted">—</span>';
}
