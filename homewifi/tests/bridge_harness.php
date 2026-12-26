<?php
/**
 * THENASHARA Home WiFi — native bridge harness.
 *
 * Proves that the NuxBill-side code (plugin provisioning, radius accounting
 * hook, sweeper revoke) actually writes and flips the stock tables.
 *
 * Honest scope: NuxBill itself needs MySQL, which this VM does not have. So
 * here the stock tables are recreated in SQLite with the same column names and
 * a tiny ORM shim (for_table/where/whereRaw/find_one/create/save) stands in for
 * Idiorm. The plugin code under test is the real file — not a copy.
 *
 * Run:  php homewifi/tests/bridge_harness.php
 */

$GLOBALS['hooks'] = [];
$GLOBALS['menus'] = [];

function register_hook($action, $fn): void
{
    $GLOBALS['hooks'][] = [$action, $fn];
}

function register_menu(...$args): void
{
    $GLOBALS['menus'][] = $args;
}

function run_hook($action, $args = [])
{
    foreach ($GLOBALS['hooks'] as [$a, $fn]) {
        if ($a === $action && function_exists($fn)) {
            return $fn($args);
        }
    }
    return false;
}

/** Minimal Idiorm stand-in over SQLite3 (only what the plugin uses). */
class ORM
{
    /** @var SQLite3 */
    public static $db;

    public static function for_table(string $t): OrmRow
    {
        return new OrmRow($t);
    }
}

class OrmRow implements ArrayAccess
{
    private string $table;
    private array $clauses = [];
    private array $params = [];
    private bool $isNew = false;
    private array $data = [];

    public function __construct(string $table)
    {
        $this->table = $table;
    }

    public function where(string $col, $val): self
    {
        $this->clauses[] = $col . ' = ?';
        $this->params[] = $val;
        return $this;
    }

    public function whereRaw(string $sql, array $params = []): self
    {
        // SQLite has no BINARY keyword; strip it and the MySQL backticks.
        $sql = str_ireplace('BINARY ', '', $sql);
        $sql = str_replace('`', '', $sql);
        $this->clauses[] = $sql;
        foreach ($params as $p) {
            $this->params[] = $p;
        }
        return $this;
    }

    public function create(): self
    {
        $this->isNew = true;
        return $this;
    }

    public function find_one(): ?self
    {
        $sql = 'SELECT * FROM ' . $this->table
            . ($this->clauses ? ' WHERE ' . implode(' AND ', $this->clauses) : '')
            . ' LIMIT 1';
        $stmt = ORM::$db->prepare($sql);
        $i = 1;
        foreach ($this->params as $p) {
            $stmt->bindValue($i++, $p, is_int($p) ? SQLITE3_INTEGER : SQLITE3_TEXT);
        }
        $res = $stmt->execute();
        $row = $res->fetchArray(SQLITE3_ASSOC);
        if (!$row) {
            return null;
        }
        $this->data = $row;
        return $this;
    }

    public function save(): void
    {
        if ($this->isNew) {
            $cols = array_keys($this->data);
            $sql = 'INSERT INTO ' . $this->table . ' (' . implode(',', $cols) . ') VALUES ('
                . implode(',', array_fill(0, count($cols), '?')) . ')';
            $stmt = ORM::$db->prepare($sql);
            $i = 1;
            foreach (array_values($this->data) as $v) {
                $stmt->bindValue($i++, $v, is_int($v) ? SQLITE3_INTEGER : SQLITE3_TEXT);
            }
            $stmt->execute();
            $this->data['id'] = ORM::$db->lastInsertRowID();
            $this->isNew = false;
            return;
        }
        $sets = [];
        $vals = [];
        foreach ($this->data as $k => $v) {
            if ($k === 'id') {
                continue;
            }
            $sets[] = $k . ' = ?';
            $vals[] = $v;
        }
        $sql = 'UPDATE ' . $this->table . ' SET ' . implode(',', $sets) . ' WHERE id = ?';
        $stmt = ORM::$db->prepare($sql);
        $i = 1;
        foreach ($vals as $v) {
            $stmt->bindValue($i++, $v, is_int($v) ? SQLITE3_INTEGER : SQLITE3_TEXT);
        }
        $stmt->bindValue($i, (int)$this->data['id'], SQLITE3_INTEGER);
        $stmt->execute();
    }

    public function offsetExists($o): bool
    {
        return array_key_exists($o, $this->data);
    }

    public function offsetGet($o)
    {
        return $this->data[$o] ?? null;
    }

    public function offsetSet($o, $v): void
    {
        $this->data[$o] = $v;
    }

    public function offsetUnset($o): void
    {
        unset($this->data[$o]);
    }

    public function __set($k, $v): void
    {
        $this->data[$k] = $v;
    }

    public function __get($k)
    {
        return $this->data[$k] ?? null;
    }
}

// ---------------------------------------------------------------- stubs / setup
require_once __DIR__ . '/../lib/bootstrap.php';

use HW\Clock;
use HW\Db;
use HW\Malipopay;
use HW\Plans;

$dir = sys_get_temp_dir() . '/hw_bridge_' . bin2hex(random_bytes(4));
mkdir($dir, 0775, true);
$GLOBALS['CACHE_PATH'] = $dir;           // where the disconnect outbox lands
$tmp = $dir . '/nuxbill_lite.sqlite';

ORM::$db = new SQLite3($tmp);
ORM::$db->exec(<<<SQL
CREATE TABLE tbl_bandwidth (id INTEGER PRIMARY KEY, name TEXT, rate_down INTEGER, rate_up INTEGER);
INSERT INTO tbl_bandwidth (id, name, rate_down, rate_up) VALUES (1,'default',0,0);

CREATE TABLE tbl_plans (
  id INTEGER PRIMARY KEY AUTOINCREMENT, name_plan TEXT, id_bw INTEGER DEFAULT 1,
  price TEXT, price_old TEXT DEFAULT '', type TEXT DEFAULT 'Hotspot',
  typebp TEXT, limit_type TEXT, time_limit INTEGER, time_unit TEXT,
  data_limit INTEGER, data_unit TEXT, validity INTEGER, validity_unit TEXT,
  shared_users INTEGER, routers TEXT, is_radius INTEGER DEFAULT 0,
  pool TEXT, plan_expired INTEGER DEFAULT 0, expired_date INTEGER DEFAULT 20,
  enabled INTEGER DEFAULT 1, prepaid TEXT DEFAULT 'yes', plan_type TEXT DEFAULT 'Personal',
  device TEXT DEFAULT '', on_login TEXT, on_logout TEXT
);

CREATE TABLE tbl_voucher (
  id INTEGER PRIMARY KEY AUTOINCREMENT, type TEXT DEFAULT 'Hotspot', routers TEXT,
  id_plan INTEGER, code TEXT, user TEXT DEFAULT '', status TEXT DEFAULT '0',
  created_at TEXT DEFAULT '2026-12-27 00:00:00', used_date TEXT, generated_by INTEGER DEFAULT 0
);

CREATE TABLE tbl_user_recharges (
  id INTEGER PRIMARY KEY AUTOINCREMENT, customer_id INTEGER DEFAULT 0, username TEXT,
  plan_id INTEGER, namebp TEXT, recharged_on TEXT, recharged_time TEXT,
  expiration TEXT, time TEXT, status TEXT DEFAULT 'off', method TEXT DEFAULT '',
  routers TEXT, type TEXT DEFAULT 'Hotspot', admin_id INTEGER DEFAULT 1
);

CREATE TABLE tbl_appconfig (id INTEGER PRIMARY KEY AUTOINCREMENT, setting TEXT UNIQUE, value TEXT);
SQL
);

// Home tables on their own SQLite file, injected through the plugin's test seam.
$hwFile = $dir . '/homewifi.sqlite';
$hwDb = Db::sqlite($hwFile);
$hwDb->migrate(__DIR__ . '/../sql/homewifi.sqlite.sql');
Plans::seed($hwDb);

require_once __DIR__ . '/../../system/plugin/homewifi.php';
homewifi_db_override($hwDb);

$pass = 0;
$fail = 0;
function ok(bool $c, string $what, string $detail = ''): void
{
    global $pass, $fail;
    if ($c) {
        $pass++;
        echo "  PASS  $what\n";
    } else {
        $fail++;
        echo "  FAIL  $what" . ($detail ? "  [$detail]" : '') . "\n";
    }
}
function eq($e, $a, string $what): void
{
    ok($e == $a, $what, 'expected ' . var_export($e, true) . ' got ' . var_export($a, true));
}

Clock::set(1766900000);
$engine = homewifi_engine();

echo "\n== A. Payment creates the stock voucher-as-MAC ==\n";
$o = $engine->createOrder(['plan_sku' => 'h7-3h', 'phone' => '0746418232',
    'mac' => 'AB:CD:EF:12:34:56', 'devices' => 1]);
ok($o['ok'], 'order created', (string)$o['error']);
$payload = ['event' => 'payment.success', 'data' => [
    'order_ref' => $o['ref'], 'provider_txn_id' => 'MP-TXN-B1', 'amount' => 1650,
    'currency' => 'TZS', 'msisdn' => '255746418232', 'status' => 'success']];
$raw = json_encode($payload, JSON_UNESCAPED_SLASHES);
$res = $engine->handleWebhook($raw, [Malipopay::SIG_HEADER => $engine->malipopay()->sign($raw)]);
eq(200, $res['code'], 'webhook accepted');

$plan = ORM::$db->querySingle("SELECT * FROM tbl_plans WHERE name_plan = 'HW h7-3h'", true);
ok($plan !== false && !empty($plan['id']), 'mirrored plan HW h7-3h exists');
eq('radius', $plan['routers'], 'mirrored plan uses the radius pseudo-router');
eq(1, (int)$plan['is_radius'], 'mirrored plan flagged is_radius');
eq(7, (int)$plan['validity'], 'validity 7 days mirrored');
eq(180, (int)$plan['time_limit'], '3h mirrored as 180 minutes');
eq('1650', (string)$plan['price'], 'price mirrored');

$v = ORM::$db->querySingle("SELECT * FROM tbl_voucher WHERE code = 'AB:CD:EF:12:34:56'", true);
ok($v !== false, 'voucher created with the MAC as its code');
eq('radius', $v['routers'], 'voucher scoped to radius (matches radius.php query)');
eq((int)$plan['id'], (int)$v['id_plan'], 'voucher points at the mirrored plan');
eq('0', (string)$v['status'], 'voucher starts unused');
eq($o['ref'], $v['user'], 'voucher carries the home order reference');

$sess = $hwDb->one('SELECT * FROM hw_sessions WHERE order_ref = ?', [$o['ref']]);
eq('waiting_login', $sess['status'], 'home session still waiting for login');
$ev = $hwDb->one("SELECT * FROM hw_events WHERE kind = 'native_provisioned' ORDER BY id DESC LIMIT 1");
ok($ev !== null, 'native_provisioned event recorded');

echo "\n== B. RADIUS accounting starts the bought clock ==\n";
// radius.php would have activated the voucher and written this row first.
ORM::$db->exec("INSERT INTO tbl_user_recharges (username, plan_id, namebp, recharged_on,
    recharged_time, expiration, time, status, method, routers, type)
    VALUES ('AB:CD:EF:12:34:56', " . (int)$plan['id'] . ", 'HW h7-3h', '2026-12-27', '00:00:00',
    '2027-01-03', '00:00:00', 'on', 'Voucher', 'radius', 'Hotspot')");

run_hook('radius_accounting', ['username' => 'AB:CD:EF:12:34:56', 'status' => 'Start', 'mac' => 'AB:cd:ef:12:34:56']);
$sess = $hwDb->one('SELECT * FROM hw_sessions WHERE order_ref = ?', [$o['ref']]);
eq('online', $sess['status'], 'Start event sets the session online');
eq(Clock::now(), (int)$sess['started_at'], 'clock starts on the accounting Start');
eq(10800, (int)$sess['granted_seconds'], '3h grant in seconds');

echo "\n== C. Sweeper charges real connected time ==\n";
Clock::advance(1800);
$engine->sweep();
$sess = $hwDb->one('SELECT * FROM hw_sessions WHERE id = ?', [(int)$sess['id']]);
eq(1800, (int)$sess['connected_seconds'], '30 min charged');
eq(9000, $engine->remaining((int)$sess['id']), '2h30m left');

echo "\n== D. Expiry revokes the native recharge and queues a kick ==\n";
Clock::advance(9000);
$engine->sweep();
$sess = $hwDb->one('SELECT * FROM hw_sessions WHERE id = ?', [(int)$sess['id']]);
eq('expired', $sess['status'], 'session expired at zero');
$nr = ORM::$db->querySingle("SELECT * FROM tbl_user_recharges WHERE username = 'AB:CD:EF:12:34:56'", true);
eq('off', $nr['status'], 'stock recharge flipped to off (re-login refused)');
$outbox = $dir . '/homewifi_disconnect.jsonl';
ok(file_exists($outbox), 'disconnect outbox written');
$lines = array_filter(explode("\n", (string)file_get_contents($outbox)));
eq(1, count($lines), 'exactly one kick queued');
$cmd = json_decode($lines[0], true);
eq('disconnect', $cmd['action'], 'outbox action = disconnect');
eq('AB:CD:EF:12:34:56', $cmd['mac'], 'outbox carries the MAC');

echo "\n== E. Operator Stop closes the clock ==\n";
Clock::set(1766900000 + 5000);
$o2 = $engine->createOrder(['plan_sku' => 'u1h', 'phone' => '0712345678',
    'mac' => 'DE:AD:BE:EF:00:02', 'devices' => 1]);
$raw2 = json_encode(['event' => 'payment.success', 'data' => [
    'order_ref' => $o2['ref'], 'provider_txn_id' => 'MP-TXN-B2', 'amount' => 700,
    'currency' => 'TZS', 'status' => 'success']], JSON_UNESCAPED_SLASHES);
$engine->handleWebhook($raw2, [Malipopay::SIG_HEADER => $engine->malipopay()->sign($raw2)]);
run_hook('radius_accounting', ['username' => 'DE:AD:BE:EF:00:02', 'status' => 'Start', 'mac' => 'DE:AD:BE:EF:00:02']);
Clock::advance(600);
run_hook('radius_accounting', ['username' => 'DE:AD:BE:EF:00:02', 'status' => 'Stop', 'mac' => 'DE:AD:BE:EF:00:02']);
$s2 = $hwDb->one('SELECT * FROM hw_sessions WHERE order_ref = ?', [$o2['ref']]);
eq('offline', $s2['status'], 'Stop event sets offline');
eq(600, (int)$s2['connected_seconds'], '10 minutes charged before Stop');
eq(3000, $engine->remaining((int)$s2['id']), '50 min left after Stop');

echo "\n== F. Re-buy on the same MAC reuses the voucher ==\n";
$o3 = $engine->createOrder(['plan_sku' => 'h7-8h', 'phone' => '0746418232',
    'mac' => 'AB:CD:EF:12:34:56', 'devices' => 1]);
$raw3 = json_encode(['event' => 'payment.success', 'data' => [
    'order_ref' => $o3['ref'], 'provider_txn_id' => 'MP-TXN-B3', 'amount' => 3200,
    'currency' => 'TZS', 'status' => 'success']], JSON_UNESCAPED_SLASHES);
$engine->handleWebhook($raw3, [Malipopay::SIG_HEADER => $engine->malipopay()->sign($raw3)]);
$v2 = ORM::$db->querySingle("SELECT * FROM tbl_voucher WHERE code = 'AB:CD:EF:12:34:56'", true);
eq('0', (string)$v2['status'], 'voucher reopened for the new purchase');
$p8 = ORM::$db->querySingle("SELECT * FROM tbl_plans WHERE name_plan = 'HW h7-8h'", true);
eq((int)$p8['id'], (int)$v2['id_plan'], 'voucher repointed at the 8h plan');
eq(1, (int)ORM::$db->querySingle("SELECT COUNT(*) FROM tbl_voucher WHERE code = 'AB:CD:EF:12:34:56'"),
   'still a single voucher row per device');
eq(3, (int)ORM::$db->querySingle("SELECT COUNT(*) FROM tbl_plans"), 'three mirrored plans (3h, 1h, 8h), no duplicates');

echo "\n== G. Disconnect worker consumes the queue once ==\n";
$worker = __DIR__ . '/../bin/disconnect_worker.php';
$audit = $dir . '/worker.audit.jsonl';
$stateF = $dir . '/worker.state.json';
$run = function () use ($worker, $outbox, $stateF, $audit): string {
    $cmd = escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($worker)
        . ' --file=' . escapeshellarg($outbox)
        . ' --state=' . escapeshellarg($stateF)
        . ' --audit=' . escapeshellarg($audit) . ' --mode=mock 2>&1';
    return (string)shell_exec($cmd);
};
$first = $run();
ok(str_contains($first, 'executed=1'), 'one kick executed from the real outbox', $first);
$lines = array_filter(explode("\n", (string)file_get_contents($audit)));
eq(1, count($lines), 'audit has one entry');
$rec = json_decode(array_values($lines)[0], true);
eq('/ip/hotspot/active/remove [find mac-address="AB:CD:EF:12:34:56"]', $rec['command'],
   'RouterOS kick command built for the MAC');
$second = $run();
ok(str_contains($second, 'up to date'), 'rerun does nothing (state offset)', $second);

echo "\n----------------------------------------\n";
echo "PASS: $pass   FAIL: $fail\n";
echo $fail === 0 ? "ALL BRIDGE CHECKS PASSED\n" : "BRIDGE CHECKS FAILED\n";
exit($fail === 0 ? 0 : 1);
