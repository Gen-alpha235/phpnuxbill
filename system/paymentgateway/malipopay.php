<?php
/**
 * THENASHARA Home WiFi — Malipopay payment gateway for PHPNuxBill.
 *
 * Contract expected by NuxBill (see AGENTS.md → Payment Gateways):
 *   malipopay_validate_config() · _show_config() · _save_config()
 *   malipopay_create_transaction($trx, $user) · _get_status($trx, $user)
 *   malipopay_payment_notification()  ← webhook endpoint (?_route=callback/malipopay)
 *
 * The gateway is deliberately thin: it hands the customer to the home portal
 * (which collects the phone + MAC and starts the STK push through Engine) and
 * it forwards webhooks to Engine::handleWebhook(), where every money rule
 * (signature, amount, idempotency, activation) lives once.
 */

if (!defined('HW_ROOT')) {
    define('HW_ROOT', dirname(__DIR__, 2) . '/homewifi');
}
require_once HW_ROOT . '/lib/bootstrap.php';
if (!function_exists('homewifi_engine')) {
    require_once dirname(__DIR__) . '/plugin/homewifi.php';
}

function malipopay_validate_config(): void
{
    $cfg = homewifi_cfg();
    if ($cfg['mode'] === 'live' && !(new \HW\Malipopay($cfg))->hasCredentials()) {
        echo '<p style="color:#b00">Malipopay: live mode needs an API key and secret. '
            . 'Configure them under Payment Gateway → Malipopay.</div>';
    }
}

function malipopay_show_config(): void
{
    $cfg = homewifi_cfg();
    echo '<div class="box box-solid"><div class="box-header with-border"><h3 class="box-title">Malipopay</h3></div>'
        . '<div class="box-body"><form method="post" action="?_route=paymentgateway/malipopay">'
        . '<p><b>Mode</b><br><select name="hw_mode">'
        . '<option value="sandbox"' . ($cfg['mode'] === 'sandbox' ? ' selected' : '') . '>sandbox (no money)</option>'
        . '<option value="live"' . ($cfg['mode'] === 'live' ? ' selected' : '') . '>live</option></select></p>'
        . '<p><b>API key</b><br><input name="malipopay_api_key" value="' . htmlspecialchars($cfg['api_key']) . '"></p>'
        . '<p><b>API secret</b><br><input name="malipopay_secret" value=""></p>'
        . '<p><b>Shortcode</b><br><input name="malipopay_shortcode" value="' . htmlspecialchars($cfg['shortcode']) . '"></p>'
        . '<p><b>Base URL</b><br><input name="malipopay_base_url" value="' . htmlspecialchars($cfg['base_url']) . '"></p>'
        . '<p><small>Webhook URL: <code>?_route=callback/malipopay</code> · '
        . 'signature header <code>' . \HW\Malipopay::SIG_HEADER . '</code> (hex HMAC-SHA256 of the raw body)</small></p>'
        . '</form></div></div>';
}

function malipopay_save_config(): void
{
    $keys = ['malipopay_api_key', 'malipopay_secret', 'malipopay_shortcode', 'malipopay_base_url', 'hw_mode'];
    foreach ($keys as $k) {
        if (!isset($_POST[$k])) {
            continue;
        }
        $v = (string)$_POST[$k];
        $row = \ORM::for_table('tbl_appconfig')->where('setting', $k)->find_one();
        if (!$row) {
            $row = \ORM::for_table('tbl_appconfig')->create();
            $row->setting = $k;
        }
        $row->value = $v;
        $row->save();
    }
    echo '<p>Saved. Sandbox mode moves no money; live mode requires merchant credentials.</p>';
}

/** Resolve a NuxBill plan to a home SKU ('HW h7-2h' or a price match). */
function malipopay_resolve_sku($trx): ?string
{
    $planName = (string)($trx['plan_name'] ?? '');
    if (preg_match('/HW\s+(h7-[0-9]+h|h30-[0-9]+h|u1h|u1d|u7d|u30d)/i', $planName, $m)) {
        return $m[1];
    }
    if (preg_match('/^(h7-[0-9]+h|h30-[0-9]+h|u1h|u1d|u7d|u30d)$/i', trim($planName), $m)) {
        return $m[1];
    }
    $price = (int)preg_replace('/\D+/', '', (string)($trx['price'] ?? ''));
    if ($price > 0) {
        foreach (\HW\Plans::all(homewifi_engine()->db()) as $p) {
            if ((int)$p['price'] === $price) {
                return (string)$p['sku'];
            }
        }
    }
    return null;
}

function malipopay_create_transaction($trx, $user): void
{
    $sku = malipopay_resolve_sku($trx);
    $phone = (string)($user['phonenumber'] ?? '');
    $lang = \HW\View::lang($_GET['lang'] ?? null);
    if ($sku === null) {
        echo '<div style="font-family:sans-serif;padding:20px">This plan is not a home-WiFi pack. '
            . 'Add it to the home catalog first (hw_plans) or use "HW &lt;sku&gt;" as the plan name.</div>';
        return;
    }
    \HW\View::setUrlBuilder('homewifi_url');
    \HW\View::setSandbox(false);
    echo '<div style="font-family:sans-serif;padding:20px;max-width:520px">'
        . '<h3>Continue on the WiFi portal</h3>'
        . '<p>Pack: <b>' . htmlspecialchars($sku) . '</b> · phone ' . htmlspecialchars($phone) . '</p>'
        . '<p>The portal collects your device MAC and pushes the Malipopay prompt to your phone.</p>'
        . '<p><a style="display:inline-block;background:#ffc714;color:#0a1424;padding:10px 16px;border-radius:10px;'
        . 'text-decoration:none;font-weight:700" href="' . homewifi_url('/buy', ['sku' => $sku, 'lang' => $lang])
        . '">Open portal</a></p>'
        . '<p style="color:#666;font-size:12px">Reference: ' . htmlspecialchars((string)($trx['trx_invoice'] ?? ''))
        . '</p></div>';
}

function malipopay_get_status($trx, $user): void
{
    echo '<div style="font-family:sans-serif;padding:20px">Waiting for the Malipopay callback for '
        . htmlspecialchars((string)($trx['trx_invoice'] ?? '')) . '. '
        . 'The account is activated the moment the webhook is verified — a late webhook still activates.</div>';
}

function malipopay_payment_notification(): void
{
    $raw = file_get_contents('php://input') ?: '';
    $headers = function_exists('getallheaders') ? getallheaders() : [];
    $res = homewifi_engine()->handleWebhook($raw, $headers);
    http_response_code($res['code']);
    header('Content-Type: application/json');
    echo json_encode($res['body']);
}
