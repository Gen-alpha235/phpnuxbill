<?php
/**
 * THENASHARA Home WiFi — PHPNuxBill plugin.
 *
 * Auto-loaded by init.php (glob system/plugin/*.php). Registers:
 *   - admin menu  : Home WiFi  → homewifi_admin
 *   - customer menu: My WiFi   → homewifi_mysession
 *   - cronjob hook : the 60-second sweeper
 *   - routes       : plugin/homewifi_portal · homewifi_buy · homewifi_pay
 *                    homewifi_status · homewifi_admin · homewifi_mysession
 *
 * The heavy lifting lives outside the app tree in /homewifi (engine, adapter,
 * views, tests) so the same code runs in the sandbox and inside NuxBill.
 */

if (!function_exists('register_hook')) {
    // Loaded outside PHPNuxBill (static analysis / accidental include): do nothing.
    return;
}

if (!defined('HW_ROOT')) {
    define('HW_ROOT', dirname(__DIR__, 2) . '/homewifi');
}
require_once HW_ROOT . '/lib/bootstrap.php';

/** Config: tbl_appconfig keys win, env is the fallback, sandbox by default. */
function homewifi_cfg(): array
{
    global $config;
    return [
        'mode' => $config['hw_mode'] ?? (getenv('MALIPOPAY_MODE') ?: 'sandbox'),
        'api_key' => $config['malipopay_api_key'] ?? (getenv('MALIPOPAY_API_KEY') ?: ''),
        'secret' => $config['malipopay_secret'] ?? (getenv('MALIPOPAY_SECRET') ?: 'sandbox-secret-do-not-use-in-production'),
        'shortcode' => $config['malipopay_shortcode'] ?? (getenv('MALIPOPAY_SHORTCODE') ?: ''),
        'base_url' => $config['malipopay_base_url'] ?? (getenv('MALIPOPAY_BASE_URL') ?: 'https://api.malipopay.com'),
        'currency' => 'TZS',
        // Operator-approved money destination (2026-12-27): a CRDB Bank
        // account for settlement plus a mobile wallet for cash-in. Both are
        // deployment values from tbl_appconfig / env, never literals in git.
        'settlement_account' => $config['hw_settlement_account'] ?? (getenv('HW_SETTLEMENT_ACCOUNT') ?: ''),
        'collection_msisdn' => $config['hw_collection_msisdn'] ?? (getenv('HW_COLLECTION_MSISDN') ?: ''),
        'payee_name' => $config['hw_payee_name'] ?? 'Prince Paul Yombo',
    ];
}

/** Test seam: lets the bridge harness inject a SQLite Db instead of MySQL. */
function homewifi_db_override(?\HW\Db $db = null): ?\HW\Db
{
    static $override = null;
    if ($db !== null) {
        $override = $db;
    }
    return $override;
}

function homewifi_engine(): \HW\Engine
{
    static $engine = null;
    if ($engine !== null) {
        return $engine;
    }
    $db = homewifi_db_override();
    if ($db === null) {
        $db = \HW\Db::pdo(\ORM::get_db());
    }
    try {
        $db->one('SELECT id FROM hw_plans LIMIT 1');
    } catch (\Throwable $e) {
        $db->migrate(HW_ROOT . '/sql/homewifi.mysql.sql');
    }
    \HW\Plans::seed($db);
    $engine = new \HW\Engine($db, new \HW\Malipopay(homewifi_cfg()));
    $engine->setRouter('homewifi_router_command');
    $engine->setProvisioner('homewifi_provision_order');
    return $engine;
}

/**
 * Router layer: disconnect requests are appended to a JSONL outbox that is
 * consumed by the RouterOS API job (or by hand while the router model is not
 * confirmed). No credentials, no network calls from this hook.
 */
function homewifi_router_command(array $cmd): void
{
    global $CACHE_PATH;
    // Out of hours: also turn the stock recharge off so a re-login is refused
    // even before the router reads the outbox.
    if (($cmd['action'] ?? '') === 'disconnect' && class_exists('ORM')) {
        $u = \ORM::for_table('tbl_user_recharges')
            ->whereRaw('BINARY username = ?', [(string)($cmd['mac'] ?? '')])
            ->find_one();
        if ($u) {
            $u->status = 'off';
            $u->save();
        }
    }
    $dir = !empty($CACHE_PATH) ? $CACHE_PATH : sys_get_temp_dir();
    $line = json_encode($cmd + ['ts' => time()]);
    @file_put_contents($dir . '/homewifi_disconnect.jsonl', $line . PHP_EOL, FILE_APPEND);
}

/** Route builders so the same views work under ?_route=plugin/homewifi_*. */
function homewifi_url(string $path, array $q = []): string
{
    $map = [
        '/' => 'homewifi_portal',
        '/buy' => 'homewifi_buy',
        '/pay' => 'homewifi_pay',
        '/status' => 'homewifi_status',
        '/admin' => 'homewifi_admin',
        '/sim/pin' => 'homewifi_status',
        '/sim/sweep' => 'homewifi_admin',
        '/sim/login' => 'homewifi_status',
    ];
    $fn = $map[$path] ?? 'homewifi_portal';
    $q = array_filter($q, fn($v) => $v !== null && $v !== '');
    $qs = $q ? '&' . http_build_query($q) : '';
    return '?_route=plugin/' . $fn . $qs;
}

function homewifi_boot_views(): \HW\Engine
{
    $engine = homewifi_engine();
    \HW\View::setUrlBuilder('homewifi_url');
    \HW\View::setSandbox(false);
    return $engine;
}

function homewifi_portal(): void
{
    $engine = homewifi_boot_views();
    echo \HW\View::portal(\HW\Plans::all($engine->db()),
        \HW\View::lang($_GET['lang'] ?? null),
        '',
        (string)($_GET['valid'] ?? '7'));
}

function homewifi_buy(): void
{
    global $isApi;
    $engine = homewifi_boot_views();
    $lang = \HW\View::lang($_GET['lang'] ?? $_POST['lang'] ?? null);
    if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
        $res = $engine->createOrder([
            'plan_sku' => (string)($_POST['sku'] ?? ''),
            'phone' => (string)($_POST['phone'] ?? ''),
            'mac' => (string)($_POST['mac'] ?? ''),
            'devices' => (int)($_POST['devices'] ?? 1),
        ]);
        if (!$res['ok']) {
            $plan = \HW\Plans::find($engine->db(), (string)($_POST['sku'] ?? ''))
                ?? ['sku' => '', 'price' => 0, 'label_en' => '', 'label_sw' => '', 'hours' => 0, 'validity_days' => 0];
            echo \HW\View::buy($plan, $lang, '', $res['error']);
            return;
        }
        header('Location: ' . homewifi_url('/pay', ['ref' => $res['ref'], 'lang' => $lang]));
        return;
    }
    $plan = \HW\Plans::find($engine->db(), (string)($_GET['sku'] ?? ''));
    if (!$plan) {
        echo '<p>Unknown plan.</p>';
        return;
    }
    echo \HW\View::buy($plan, $lang, '');
}

function homewifi_pay(): void
{
    $engine = homewifi_boot_views();
    $lang = \HW\View::lang($_GET['lang'] ?? null);
    $order = $engine->db()->one('SELECT * FROM hw_orders WHERE ref = ?', [(string)($_GET['ref'] ?? '')]);
    if (!$order) {
        echo '<p>Order not found.</p>';
        return;
    }
    echo \HW\View::pay($order, $lang, '');
}

function homewifi_status(): void
{
    $engine = homewifi_boot_views();
    $lang = \HW\View::lang($_GET['lang'] ?? null);
    $ref = (string)($_GET['ref'] ?? '');
    $order = $engine->db()->one('SELECT * FROM hw_orders WHERE ref = ?', [$ref]);
    if (!$order) {
        echo '<p>Order not found.</p>';
        return;
    }
    $session = $engine->db()->one('SELECT * FROM hw_sessions WHERE order_ref = ?', [$ref]);
    if (!$session) {
        echo '<div style="font-family:sans-serif;padding:20px">Order ' . htmlspecialchars($ref)
            . ' is ' . htmlspecialchars((string)$order['status']) . '. Waiting for the operator callback.</div>';
        return;
    }
    echo \HW\View::online($session, $engine->remaining((int)$session['id']), $lang, '');
}

function homewifi_admin(): void
{
    $engine = homewifi_boot_views();
    echo \HW\View::admin($engine->summary(), \HW\View::lang($_GET['lang'] ?? null), '');
}

function homewifi_mysession(): void
{
    $engine = homewifi_boot_views();
    $lang = \HW\View::lang($_GET['lang'] ?? null);
    $mac = strtoupper((string)($_GET['mac'] ?? ''));
    $session = $engine->db()->one(
        "SELECT * FROM hw_sessions WHERE mac = ? AND status IN ('waiting_login','online','offline') ORDER BY id DESC LIMIT 1",
        [$mac]
    );
    if (!$session) {
        echo '<div style="font-family:sans-serif;padding:20px">No active home-WiFi session for this device. '
            . '<a href="' . homewifi_url('/', ['lang' => $lang]) . '">Buy a pack</a></div>';
        return;
    }
    echo \HW\View::online($session, $engine->remaining((int)$session['id']), $lang, '');
}

/** 60-second sweeper: registered on NuxBill's cronjob hook. */
function homewifi_cron(): void
{
    static $last = 0;
    if (time() - $last < 55) {
        return; // guard against overlapping cron runs
    }
    $last = time();
    homewifi_engine()->sweep();
}

/** Mirror one home SKU into tbl_plans (routers='radius', is_radius=1). */
function homewifi_ensure_plan(string $sku): ?int
{
    if (!class_exists('ORM')) {
        return null;
    }
    $p = \HW\Plans::find(homewifi_engine()->db(), $sku);
    if (!$p) {
        return null;
    }
    $name = 'HW ' . $sku;
    $row = \ORM::for_table('tbl_plans')->where('name_plan', $name)->find_one();
    if ($row) {
        return (int)$row['id'];
    }
    $row = \ORM::for_table('tbl_plans')->create();
    $row->name_plan = $name;
    $row->id_bw = 1;
    $row->price = (string)$p['price'];
    $row->type = 'Hotspot';
    $row->typebp = 'Unlimited';
    $row->limit_type = 'Time_Limit';
    $row->time_limit = (int)round((float)$p['hours'] * 60);
    $row->time_unit = 'Mins';
    $row->validity = (int)$p['validity_days'];
    $row->validity_unit = 'Days';
    $row->shared_users = 1;
    $row->routers = 'radius';
    $row->is_radius = 1;
    $row->enabled = 1;
    $row->prepaid = 'yes';
    $row->plan_type = 'Personal';
    $row->device = '';
    $row->save();
    return (int)$row['id'];
}

/**
 * Runs once per paid order (Engine::setProvisioner).
 *
 * Creates the stock voucher whose code IS the device MAC, pointing at the
 * mirrored plan. radius.php then does the native work untouched:
 * MAC-auth login (username == password) hits the voucher branch, activates it
 * with Package::rechargeUser(), and creates tbl_user_recharges for that MAC.
 * The home engine still owns the countdown: its sweeper kicks the device and
 * flips that recharge to status 'off' when the bought hours run out.
 */
function homewifi_provision_order($order, $session): void
{
    if (!class_exists('ORM')) {
        return;
    }
    $planId = homewifi_ensure_plan((string)$order['plan_sku']);
    if ($planId === null) {
        throw new \RuntimeException('cannot mirror plan ' . $order['plan_sku']);
    }
    $mac = strtoupper((string)$order['mac']);
    $v = \ORM::for_table('tbl_voucher')
        ->where('code', $mac)->where('routers', 'radius')->find_one();
    if (!$v) {
        $v = \ORM::for_table('tbl_voucher')->create();
        $v->type = 'Hotspot';
        $v->routers = 'radius';
        $v->code = $mac;
        $v->user = (string)$order['ref'];
        $v->generated_by = 0;
    }
    // New purchase on the same device re-opens the voucher for the new plan.
    $v->id_plan = $planId;
    $v->status = '0';
    $v->used_date = null;
    $v->save();
}

/** radius.php accounting hook: Start opens the home clock, Stop closes it. */
function homewifi_radius_accounting($args = []): void
{
    $status = strtoupper((string)($args['status'] ?? ''));
    $mac = strtoupper((string)($args['mac'] ?? '')) ?: strtoupper((string)($args['username'] ?? ''));
    if ($mac === '') {
        return;
    }
    $engine = homewifi_engine();
    if ($status === 'START') {
        $engine->onLogin($mac);
    } elseif ($status === 'STOP') {
        $s = $engine->db()->one(
            "SELECT * FROM hw_sessions WHERE mac = ? AND status = 'online' ORDER BY id DESC LIMIT 1",
            [$mac]
        );
        if ($s) {
            $engine->logout((int)$s['id']);
        }
    }
}

/**
 * Optional bridge to stock PHPNuxBill plans. Call once after install so the
 * native admin screens, vouchers and RADIUS profiles can see the home packs.
 * Kept manual: tbl_plans needs a router + bandwidth id that only the operator
 * knows.
 */
function homewifi_mirror_plans(string $routerName = '', int $bandwidthId = 1): int
{
    $engine = homewifi_engine();
    $n = 0;
    foreach (\HW\Plans::all($engine->db()) as $p) {
        $name = 'HW ' . $p['sku'];
        $exists = \ORM::for_table('tbl_plans')->where('name_plan', $name)->find_one();
        if ($exists) {
            continue;
        }
        $row = \ORM::for_table('tbl_plans')->create();
        $row->name_plan = $name;
        $row->id_bw = $bandwidthId;
        $row->price = (string)$p['price'];
        $row->type = 'Hotspot';
        $row->typebp = 'Unlimited';
        $row->limit_type = 'Time_Limit';
        $row->time_limit = (int)round((float)$p['hours'] * 60);
        $row->time_unit = 'Mins';
        $row->validity = (int)$p['validity_days'];
        $row->validity_unit = 'Days';
        $row->shared_users = 1;
        $row->routers = $routerName;
        $row->is_radius = 1;
        $row->enabled = 1;
        $row->prepaid = 'yes';
        $row->plan_type = 'Personal';
        $row->device = '';
        $row->save();
        $n++;
    }
    return $n;
}

register_menu('Home WiFi', true, 'homewifi_admin', 'AFTER_DASHBOARD', 'wifi', '', 'success', ['SuperAdmin', 'Admin']);
register_menu('My WiFi', false, 'homewifi_mysession', 'ORDER', 'wifi');
register_hook('cronjob', 'homewifi_cron');
register_hook('radius_accounting', 'homewifi_radius_accounting');
