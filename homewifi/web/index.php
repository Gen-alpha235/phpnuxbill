<?php
/**
 * THENASHARA Home WiFi — sandbox web app.
 *
 * Run:  php -S 127.0.0.1:8099 -t nuxbill/homewifi/web
 *
 * This is the demo/test front for the same engine and the same webhook endpoint
 * that runs inside PHPNuxBill. It has no real payment credentials: /sim/* routes
 * exist only here, produce signed sandbox callbacks, and never move money.
 * Inside PHPNuxBill the plugin exposes the same portal and the gateway file
 * provides the real callback URL.
 */

require_once __DIR__ . '/../lib/bootstrap.php';

use HW\Clock;
use HW\Engine;
use HW\Malipopay;
use HW\Plans;
use HW\View;

$engine = hw_engine();
$mp = $engine->malipopay();

$path = parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH) ?: '/';
$q = $_GET;
$lang = View::lang($_GET['lang'] ?? $_POST['lang'] ?? null);
$base = '';

$send = function (string $html, int $code = 200): void {
    http_response_code($code);
    header('Content-Type: text/html; charset=utf-8');
    echo $html;
    exit;
};

$redirect = function (string $to): void {
    header('Location: ' . $to);
    exit;
};

$findOrder = function (string $ref) use ($engine): ?array {
    return $engine->db()->one('SELECT * FROM hw_orders WHERE ref = ?', [$ref]);
};

switch (true) {
    case $path === '/' || $path === '/index.php':
        $send(View::portal(Plans::all($engine->db()), $lang, $base, (string)($_GET['valid'] ?? '7')));
        break;

    case $path === '/buy' && ($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST':
        $res = $engine->createOrder([
            'plan_sku' => (string)($_POST['sku'] ?? ''),
            'phone' => (string)($_POST['phone'] ?? ''),
            'mac' => (string)($_POST['mac'] ?? ''),
            'devices' => (int)($_POST['devices'] ?? 1),
        ]);
        if (!$res['ok']) {
            $plan = Plans::find($engine->db(), (string)($_POST['sku'] ?? '')) ?? ['sku' => '', 'price' => 0,
                'label_en' => '', 'label_sw' => '', 'hours' => 0, 'validity_days' => 0];
            $send(View::buy($plan, $lang, $base, $res['error']), 400);
        }
        $redirect('/pay?ref=' . urlencode((string)$res['ref']) . '&lang=' . $lang);
        break;

    case $path === '/buy':
        $plan = Plans::find($engine->db(), (string)($q['sku'] ?? ''));
        if (!$plan) {
            $send('<div style="font-family:sans-serif;padding:24px">Unknown plan. <a href="/">Back</a></div>', 404);
        }
        $send(View::buy($plan, $lang, $base));
        break;

    case $path === '/pay':
        $order = $findOrder((string)($q['ref'] ?? ''));
        if (!$order) {
            $send('Order not found', 404);
        }
        $send(View::pay($order, $lang, $base));
        break;

    case $path === '/status':
        $ref = (string)($q['ref'] ?? '');
        $order = $findOrder($ref);
        if (!$order) {
            $send('Order not found', 404);
        }
        $session = $engine->db()->one('SELECT * FROM hw_sessions WHERE order_ref = ?', [$ref]);
        if (!$session) {
            $body = '<html><body style="font-family:sans-serif;background:#050b16;color:#eaf2ff;padding:24px">'
                . '<h2>Waiting for payment</h2><p>Order <b>' . htmlspecialchars($ref) . '</b> is '
                . htmlspecialchars((string)$order['status']) . '.</p>'
                . '<p><a style="color:#ffc714" href="/sim/pin?ref=' . urlencode($ref) . '&lang=' . $lang
                . '">Sandbox: simulate the customer PIN</a></p></body></html>';
            $send($body);
        }
        $remaining = $engine->remaining((int)$session['id']);
        if ($session['status'] === 'waiting_login') {
            $body = '<html><body style="font-family:sans-serif;background:#050b16;color:#eaf2ff;padding:24px">'
                . '<h2>Paid — waiting for first login</h2><p>The clock has not started. Granted '
                . View::human((int)$session['granted_seconds']) . '.</p>'
                . '<p><a style="color:#ffc714" href="/sim/login?ref=' . urlencode($ref) . '&lang=' . $lang
                . '">Sandbox: simulate device login</a></p></body></html>';
            $send($body);
        }
        $send(View::online($session, $remaining, $lang, $base));
        break;

    case $path === '/webhooks/malipopay':
        $raw = file_get_contents('php://input') ?: '';
        $headers = function_exists('getallheaders') ? getallheaders() : [];
        $res = $engine->handleWebhook($raw, $headers);
        http_response_code($res['code']);
        header('Content-Type: application/json');
        echo json_encode($res['body']);
        break;

    // ---- sandbox-only simulation endpoints (never shipped to production) ----
    case $path === '/sim/pin':
        $order = $findOrder((string)($q['ref'] ?? ''));
        if (!$order) {
            $send('Order not found', 404);
        }
        $payload = [
            'event' => 'payment.success',
            'data' => [
                'order_ref' => $order['ref'],
                'provider_txn_id' => $order['provider_txn_id'] ?: ('MP-SBX-' . strtoupper(bin2hex(random_bytes(4)))), 
                'amount' => (int)$order['price'],
                'currency' => 'TZS',
                'msisdn' => $order['phone'],
                'status' => 'success',
            ],
        ];
        $raw = json_encode($payload, JSON_UNESCAPED_SLASHES);
        $sig = $mp->sign($raw);
        $engine->handleWebhook($raw, [Malipopay::SIG_HEADER => $sig]);
        $redirect('/status?ref=' . urlencode((string)$order['ref']) . '&lang=' . $lang);
        break;

    case $path === '/sim/login':
        $order = $findOrder((string)($q['ref'] ?? ''));
        if (!$order) {
            $send('Order not found', 404);
        }
        $engine->onLogin((string)$order['mac']);
        $redirect('/status?ref=' . urlencode((string)$order['ref']) . '&lang=' . $lang);
        break;

    case $path === '/sim/sweep':
        // Advance the sandbox clock by N seconds, then run the real 60s sweeper.
        $advance = (int)($q['advance'] ?? 0);
        if ($advance > 0) {
            Clock::advance($advance);
        }
        $res = $engine->sweep();
        $redirect('/admin?lang=' . $lang . '&flash=' . urlencode(
            'Swept: ' . $res['charged'] . ' charged, ' . $res['expired'] . ' expired, '
            . $res['prompts_expired'] . ' prompts expired' . ($advance ? ' (+' . $advance . 's simulated)' : '')
        ));
        break;

    case $path === '/admin':
        $flash = isset($q['flash']) ? (string)$q['flash'] : null;
        $send(View::admin($engine->summary(), $lang, $base, $flash));
        break;

    default:
        $send('<div style="font-family:sans-serif;padding:24px">404 — <a href="/">portal</a> · <a href="/admin">admin</a></div>', 404);
}
