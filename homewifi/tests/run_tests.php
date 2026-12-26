<?php
/**
 * THENASHARA Home WiFi — sandbox test suite (no network, no money, no MySQL).
 *
 * Run:  php homewifi/tests/run_tests.php
 * Exit code 0 = all checks passed.
 */

require_once __DIR__ . '/../lib/bootstrap.php';

use HW\Clock;
use HW\Db;
use HW\Engine;
use HW\Malipopay;
use HW\Plans;
use HW\View;

$pass = 0;
$fail = 0;

function section(string $name): void
{
    echo "\n== $name ==\n";
}

function ok(bool $cond, string $what, string $detail = ''): void
{
    global $pass, $fail;
    if ($cond) {
        $pass++;
        echo "  PASS  $what\n";
    } else {
        $fail++;
        echo "  FAIL  $what" . ($detail !== '' ? "  [$detail]" : '') . "\n";
    }
}

function eq($expected, $actual, string $what): void
{
    ok($expected == $actual, $what,
        'expected ' . var_export($expected, true) . ' got ' . var_export($actual, true));
}

// ---------------------------------------------------------------- fixtures
$dbFile = sys_get_temp_dir() . '/hw_test_' . bin2hex(random_bytes(4)) . '.sqlite';
$db = Db::sqlite($dbFile);
$db->migrate(__DIR__ . '/../sql/homewifi.sqlite.sql');
$db->migrate(__DIR__ . '/../sql/homewifi.sqlite.sql'); // re-run must not throw

$secret = 'test-secret';
$mp = new Malipopay(['mode' => 'sandbox', 'secret' => $secret]);
$engine = new Engine($db, $mp);

$routerCalls = [];
$engine->setRouter(function (array $cmd) use (&$routerCalls) {
    $routerCalls[] = $cmd;
});

Clock::set(1766800000);
$T0 = Clock::now();

function makeOrder(Engine $engine, string $sku, string $phone = '0712345678',
                   string $mac = 'AA:BB:CC:DD:EE:FF', int $devices = 1): array
{
    return $engine->createOrder(['plan_sku' => $sku, 'phone' => $phone, 'mac' => $mac, 'devices' => $devices]);
}

function callback(Malipopay $mp, string $ref, string $txn, int $amount,
                  ?string $sig = null, string $status = 'success'): array
{
    $payload = ['event' => 'payment.success', 'data' => [
        'order_ref' => $ref, 'provider_txn_id' => $txn, 'amount' => $amount,
        'currency' => 'TZS', 'msisdn' => '255712345678', 'status' => $status,
    ]];
    $raw = json_encode($payload, JSON_UNESCAPED_SLASHES);
    return [$raw, [Malipopay::SIG_HEADER => $sig ?? $mp->sign($raw)]];
}

function pay(Engine $engine, Malipopay $mp, string $ref, int $amount, string $txn,
             ?string $sig = null, string $status = 'success'): array
{
    [$raw, $h] = callback($mp, $ref, $txn, $amount, $sig, $status);
    return $engine->handleWebhook($raw, $h);
}

// ---------------------------------------------------------------- 1. catalog
section('1. Plan catalog (16 SKUs, launch prices)');
$cat = Plans::catalog();
eq(16, count($cat), 'catalog = 12 hour packs + 4 anchors');
$expect = [
    'h7-1h' => 700, 'h7-2h' => 1200, 'h7-3h' => 1650, 'h7-4h' => 2000, 'h7-6h' => 2700, 'h7-8h' => 3200,
    'h30-1h' => 800, 'h30-2h' => 1400, 'h30-3h' => 1950, 'h30-4h' => 2400, 'h30-6h' => 3300, 'h30-8h' => 4000,
    'u1h' => 700, 'u1d' => 2000, 'u7d' => 9000, 'u30d' => 25000,
];
foreach ($expect as $sku => $price) {
    ok(isset($cat[$sku]) && (int)$cat[$sku]['price'] === $price, "price $sku = $price TZS");
}
eq(7, (int)$cat['h7-8h']['validity_days'], 'hour packs 7-day window');
eq(30, (int)$cat['h30-8h']['validity_days'], 'hour packs 30-day window');
eq(720.0, (float)$cat['u30d']['hours'], 'anchor 30d = 720 hours');
eq(16, Plans::seed($db), 'seed inserts 16 rows');
eq(0, Plans::seed($db), 'seed idempotent (no duplicates)');

// ---------------------------------------------------------------- 2. pricing
section('2. Device pricing (+30% per extra device)');
eq(700, Plans::priceForDevices(700, 1), '1 device = base price');
eq(910, Plans::priceForDevices(700, 2), '2 devices = 700 + 210');
eq(1120, Plans::priceForDevices(700, 3), '3 devices = 700 + 2*210');
eq(5120, Plans::priceForDevices(3200, 3), '8h pack on 3 devices = 3200 + 2*960');
eq(32500, Plans::priceForDevices(25000, 2), '30d anchor on 2 devices = 25000 + 30% (7500)');

// ---------------------------------------------------------------- 3. orders
section('3. Order creation + sandbox STK push');
$o1 = makeOrder($engine, 'u1d');
ok($o1['ok'], 'order created', (string)$o1['error']);
eq(2000, $o1['price'], 'u1d order price = 2000');
ok(str_starts_with((string)$o1['txn_id'], 'MP-SBX-'), 'sandbox provider txn minted locally');
$row = $db->one('SELECT * FROM hw_orders WHERE ref = ?', [$o1['ref']]);
eq('pending', $row['status'], 'order starts pending');
eq(900, (int)$row['prompt_expires_at'] - (int)$row['created_at'], 'prompt window = 15 minutes');
eq('AA:BB:CC:DD:EE:FF', $row['mac'], 'MAC normalised + stored on the order');

eq('unknown_plan', makeOrder($engine, 'nope')['error'], 'unknown plan rejected');
eq('bad_mac', makeOrder($engine, 'u1d', '0712345678', 'ZZ:BB:CC:DD:EE:FF')['error'], 'bad MAC rejected');
eq('bad_phone', makeOrder($engine, 'u1d', '12345')['error'], 'bad phone rejected');
eq('bad_device_count', makeOrder($engine, 'u1d', '0712345678', 'AA:BB:CC:DD:EE:FF', 9)['error'],
   'device count above 5 rejected');
$o3 = makeOrder($engine, 'u1d', '0712345678', '11:22:33:44:55:66', 2);
eq(2600, $o3['price'], '2-device order = 2000 + 600');

eq('255712345678', Malipopay::normaliseMsisdn('0712345678'), '07xx normalised');
eq('255712345678', Malipopay::normaliseMsisdn('712345678'), '7xx normalised');
eq('255712345678', Malipopay::normaliseMsisdn('+255 712 345 678'), 'international normalised');
eq(null, Malipopay::normaliseMsisdn('12345'), 'short number rejected');

// ---------------------------------------------------------------- 4. first login
section('4. Clock starts at FIRST LOGIN, not at payment');
Clock::set($T0 + 120);                       // 2 minutes spent entering the PIN
$rp = pay($engine, $mp, $o1['ref'], 2000, 'MP-TXN-0001');
eq(200, $rp['code'], 'webhook accepted');
eq('paid', $rp['body']['status'], 'order marked paid');
$sess = $db->one('SELECT * FROM hw_sessions WHERE order_ref = ?', [$o1['ref']]);
ok($sess !== null, 'session row created at payment time');
eq('waiting_login', $sess['status'], 'session waits for first login');
eq(null, $sess['started_at'], 'no start time before login');
eq(86400, (int)$sess['granted_seconds'], 'u1d grants 86400s (24h)');
eq('AA:BB:CC:DD:EE:FF', $sess['mac'], 'MAC bound to session');
$capSeconds = (int)$sess['hard_expires_at'] - Clock::now();
eq(1 * 86400, $capSeconds, 'u1d validity = 1 day cap from paid_at');

Clock::advance(3600);                        // 1 hour passes, still not logged in
$login = $engine->onLogin('aa-bb-cc-dd-ee-ff');
ok($login['ok'], 'first login accepted (MAC case/dash normalised)');
eq(86400, $login['remaining'], 'remaining is FULL 24h at first login (payment time ignored)');
$sess = $db->one('SELECT * FROM hw_sessions WHERE order_ref = ?', [$o1['ref']]);
eq('online', $sess['status'], 'session online after login');
eq(Clock::now(), (int)$sess['started_at'], 'started_at = login time');

// ---------------------------------------------------------------- 5. charging
section('5. Connected time / remaining');
Clock::advance(1800);                        // 30 minutes online
$sw = $engine->sweep();
eq(1, $sw['charged'], 'sweeper charged one online session');
$sess = $db->one('SELECT * FROM hw_sessions WHERE order_ref = ?', [$o1['ref']]);
eq(1800, (int)$sess['connected_seconds'], 'connected_seconds = 1800');
$rem = $engine->remaining((int)$sess['id']);
eq(86400 - 1800, $rem, 'remaining = granted - connected');

// ---------------------------------------------------------------- 6. expiry
section('6. Sweeper disconnects at zero');
$engine->sweep();
$sess = $db->one('SELECT * FROM hw_sessions WHERE order_ref = ?', [$o1['ref']]);
eq(1800, (int)$sess['connected_seconds'], 'second sweep in the same second adds 0 (no double counting)');
Clock::advance(86400 - 1800 + 5);            // jump past the end
$sw3 = $engine->sweep();
eq(1, $sw3['expired'], 'session expired after time exhausted');
$sess = $db->one('SELECT * FROM hw_sessions WHERE order_ref = ?', [$o1['ref']]);
eq('expired', $sess['status'], 'status = expired');
eq(0, $engine->remaining((int)$sess['id']), 'remaining = 0');
ok(count($routerCalls) === 1 && $routerCalls[0]['action'] === 'disconnect',
   'router disconnect queued once');
$ev = $db->one("SELECT * FROM hw_events WHERE kind = 'session_expired' ORDER BY id DESC LIMIT 1");
ok($ev !== null, 'expiry event recorded');
eq('time_exhausted', $ev['detail'], 'expiry reason = time_exhausted');

// ---------------------------------------------------------------- 7. validity
section('7. Validity window burns unused hours');
Clock::set($T0 + 1000000);
$o4 = makeOrder($engine, 'h7-8h', '0712345678', '99:88:77:66:55:44');
eq(3200, $o4['price'], 'h7-8h = 3200');
pay($engine, $mp, $o4['ref'], 3200, 'MP-TXN-0002');
$s4 = $db->one('SELECT * FROM hw_sessions WHERE order_ref = ?', [$o4['ref']]);
eq(8 * 3600, (int)$s4['granted_seconds'], 'h7-8h grants 28800s');
eq(7 * 86400, (int)$s4['hard_expires_at'] - Clock::now(), 'hard cap = 7 days');
Clock::advance(7 * 86400 + 60);              // never logged in, window closes
$engine->sweep();
$s4 = $db->one('SELECT * FROM hw_sessions WHERE order_ref = ?', [$o4['ref']]);
eq('expired', $s4['status'], 'unused session expired at validity end');
$ev = $db->one("SELECT * FROM hw_events WHERE kind = 'session_expired' ORDER BY id DESC LIMIT 1");
eq('validity_closed', $ev['detail'], 'reason = validity_closed');
eq(1, count($routerCalls), 'no extra disconnect for a session that never logged in');

// ---------------------------------------------------------------- 8. idempotency
section('8. Idempotent payment ledger');
Clock::set($T0 + 2000000);
$o5 = makeOrder($engine, 'h7-2h', '0712345678', 'AB:CD:EF:01:23:45');
eq(1200, $o5['price'], 'h7-2h = 1200');
$r1 = pay($engine, $mp, $o5['ref'], 1200, 'MP-TXN-0003');
eq(200, $r1['code'], 'first callback accepted');
$r2 = pay($engine, $mp, $o5['ref'], 1200, 'MP-TXN-0003');   // replay
eq(200, $r2['code'], 'replay answered 200 (provider stops retrying)');
eq('duplicate', $r2['body']['status'], 'replay flagged duplicate');
eq(1, (int)$db->scalar('SELECT COUNT(*) FROM hw_payments WHERE provider_txn_id = ?', ['MP-TXN-0003']),
   'exactly one ledger row');
eq(1, (int)$db->scalar('SELECT COUNT(*) FROM hw_sessions WHERE order_ref = ?', [$o5['ref']]),
   'exactly one session');
$s5 = $db->one('SELECT * FROM hw_sessions WHERE order_ref = ?', [$o5['ref']]);
eq(7200, (int)$s5['granted_seconds'], 'grant not doubled by replay');

// ---------------------------------------------------------------- 9. guards
section('9. Amount + signature guards');
Clock::set($T0 + 2100000);
$o6 = makeOrder($engine, 'u1d', '0712345678', 'DE:AD:BE:EF:00:01');
$bad = pay($engine, $mp, $o6['ref'], 1000, 'MP-TXN-0004');       // wrong amount
eq(409, $bad['code'], 'amount mismatch rejected 409');
eq('amount_mismatch', $bad['body']['status'], 'reason = amount_mismatch');
eq(0, (int)$db->scalar('SELECT COUNT(*) FROM hw_payments WHERE order_ref = ?', [$o6['ref']]), 'nothing recorded');
$o6row = $db->one('SELECT * FROM hw_orders WHERE ref = ?', [$o6['ref']]);
eq('pending', $o6row['status'], 'order still pending after mismatch');
eq(0, (int)$db->scalar('SELECT COUNT(*) FROM hw_sessions WHERE order_ref = ?', [$o6['ref']]), 'no session created');

$forged = pay($engine, $mp, $o6['ref'], 2000, 'MP-TXN-0005', 'deadbeef');
eq(401, $forged['code'], 'bad signature rejected 401');
eq(0, (int)$db->scalar('SELECT COUNT(*) FROM hw_payments WHERE provider_txn_id = ?', ['MP-TXN-0005']),
   'forged callback records nothing');
$notSuccess = pay($engine, $mp, $o6['ref'], 2000, 'MP-TXN-0006', null, 'failed');
eq(401, $notSuccess['code'], 'non-success status rejected');

// ---------------------------------------------------------------- 10. late money
section('10. Late webhook still activates');
Clock::advance(1000);                        // prompt window gone
$engine->sweep();
$lateOrder = $db->one('SELECT * FROM hw_orders WHERE ref = ?', [$o6['ref']]);
eq('expired', $lateOrder['status'], 'unpaid prompt expired first');
$late = pay($engine, $mp, $o6['ref'], 2000, 'MP-TXN-0007');
eq(200, $late['code'], 'late payment accepted');
eq(true, $late['body']['late'], 'flagged late');
$s6 = $db->one('SELECT * FROM hw_sessions WHERE order_ref = ?', [$o6['ref']]);
eq('waiting_login', $s6['status'], 'late payment still grants a session');
eq(86400, (int)$s6['granted_seconds'], 'late payment grants full 24h');

// ---------------------------------------------------------------- 11. MAC
section('11. One purchase = one MAC; extra device +30%');
$denied = $engine->onLogin('FF:FF:FF:FF:FF:FF');
eq(false, $denied['ok'], 'unbound MAC denied');
eq('no_purchase_for_mac', $denied['reason'], 'reason = no_purchase_for_mac');
$okLogin = $engine->onLogin('DE:AD:BE:EF:00:01');
ok($okLogin['ok'], 'bound MAC logs in');
eq(86400, $okLogin['remaining'], '24h untouched by the denied attempt');

$quote = $engine->quoteAddDevice('u1d');
eq(600, $quote, 'add-device quote for u1d = 30% of 2000');
$add = $engine->addDevice((int)$s6['id'], 'FF:FF:FF:FF:FF:FF');
ok($add['ok'], 'extra device bound', (string)$add['reason']);
eq(600, $add['surcharge'], 'surcharge recorded on the device row');
$dupAdd = $engine->addDevice((int)$s6['id'], 'FF:FF:FF:FF:FF:FF');
eq('already_bound', $dupAdd['reason'], 'duplicate device rejected');
$extraLogin = $engine->onLogin('ff:ff:ff:ff:ff:ff');
ok($extraLogin['ok'], 'extra device logs in');
eq((int)$okLogin['session_id'], (int)$extraLogin['session_id'], 'shares the same session/timer');

// ---------------------------------------------------------------- 12. views
section('12. Portal renders every price (SW + EN)');
$plans = Plans::all($db);
$portSw = View::portal($plans, 'sw', '');
$portSw30 = View::portal($plans, 'sw', '', '30');
$portEn = View::portal($plans, 'en', '');
foreach ($expect as $sku => $price) {
    $page = str_starts_with($sku, 'h30-') ? $portSw30 : $portSw;
    ok(str_contains($page, number_format($price, 0, '.', ',')),
       "SW portal shows $sku price " . $price);
}
ok(str_contains($portSw, 'Chagua muda wako'), 'SW headline present');
ok(str_contains($portEn, 'Choose your time'), 'EN headline present');
ok(str_contains($portSw, 'Bila kikomo'), 'SW anchor section present');
ok(str_contains($portSw, 'Saa 1 · siku 7'), 'SW hour-pack label present');
ok(str_contains($portEn, '1 hour · valid 7 days'), 'EN hour-pack label present');
ok(str_contains($portSw, 'M-Pesa') && str_contains($portSw, 'Mixx by Yas')
   && str_contains($portSw, 'Airtel Money') && str_contains($portSw, 'Halopesa'),
   'payment rails listed');
ok(str_contains($portSw, 'viewport'), 'mobile-first viewport meta');
eq(10, substr_count($portSw, 'class="btn"'), 'window 7 shows 6 hour packs + 4 anchors');
eq(10, substr_count($portSw30, 'class="btn"'), 'window 30 shows 6 hour packs + 4 anchors');
ok(str_contains($portSw, 'href="/?lang=sw&valid=30"') || str_contains($portSw, 'valid=30'),
   'tab switch between 7-day and 30-day packs');
ok(str_contains($portSw30, 'Saa 8 · siku 30'), '30-day window renders its own prices');

$summary = $engine->summary();
$admin = View::admin($summary, 'en', '');
ok(str_contains($admin, 'Revenue all-time'), 'admin KPI block renders');
ok(str_contains($admin, 'Payment ledger'), 'admin ledger renders');
ok(!str_contains($admin, 'Warning'), 'admin renders without warnings');

// ---------------------------------------------------------------- 13. summary maths
section('13. Summary numbers come from the ledger');
Clock::set($T0 + 2000000);
$sum = $engine->summary();
$paidSum = (int)$db->scalar('SELECT SUM(amount) FROM hw_payments');
eq($paidSum, (int)$sum['revenue_all'], 'revenue all-time equals ledger sum');
eq(4, (int)$sum['payments'], 'four payment rows (0001, 0002, 0003, 0007)');
$today = (int)$db->scalar('SELECT SUM(amount) FROM hw_payments WHERE received_at >= ?',
   [strtotime('today', Clock::now())]);
eq($today, (int)$sum['revenue_today'], 'revenue today equals ledger sum for today');

// ---------------------------------------------------------------- 14. db portability
section('14. Engine is adapter-agnostic');
eq('sqlite', $db->driver(), 'driver surface exposes sqlite in sandbox');
$rawSql = file_get_contents(__DIR__ . '/../sql/homewifi.mysql.sql');
ok(str_contains($rawSql, 'UNIQUE KEY `provider_txn` (`provider`,`provider_txn_id`)'),
   'MySQL schema enforces unique(provider, provider_txn_id)');
ok(str_contains($rawSql, 'hw_sessions') && str_contains($rawSql, 'hw_payments'),
   'MySQL schema has sessions + payments');

// ---------------------------------------------------------------- 15. provisioning
section('15. Native provisioning hook (stock RADIUS bridge)');
$db2File = sys_get_temp_dir() . '/hw_test2_' . bin2hex(random_bytes(4)) . '.sqlite';
$db2 = Db::sqlite($db2File);
$db2->migrate(__DIR__ . '/../sql/homewifi.sqlite.sql');
Plans::seed($db2);
$e2 = new Engine($db2, new Malipopay(['mode' => 'sandbox', 'secret' => 'sec2']));
$prov = [];
$e2->setProvisioner(function ($order, $session) use (&$prov) {
    $prov[] = [$order['ref'], (int)$session['granted_seconds'], $order['mac']];
});
Clock::set($T0 + 3000000);
$oP = $e2->createOrder(['plan_sku' => 'h7-3h', 'phone' => '0746418232',
    'mac' => 'AB:CD:EF:12:34:56', 'devices' => 1]);
eq(1650, $oP['price'], 'h7-3h = 1650 (operator mobile 0746418232 accepted)');
$rr = $e2->handleWebhook(...callback($e2->malipopay(), $oP['ref'], 'MP-TXN-9001', 1650));
eq(200, $rr['code'], 'paid');
eq(1, count($prov), 'provisioner called exactly once');
eq('AB:CD:EF:12:34:56', $prov[0][2], 'provisioner receives the bound MAC');
eq(10800, $prov[0][1], 'provisioner sees the 3h grant');
$dup = $e2->handleWebhook(...callback($e2->malipopay(), $oP['ref'], 'MP-TXN-9001', 1650));
eq('duplicate', $dup['body']['status'], 'replay is duplicate');
eq(1, count($prov), 'replay does NOT provision twice');
$ev = $db2->one("SELECT * FROM hw_events WHERE kind = 'native_provisioned' ORDER BY id DESC LIMIT 1");
ok($ev !== null, 'provisioning event logged');

$e2->setProvisioner(function () {
    throw new RuntimeException('nuxbill ORM unavailable');
});
$oQ = $e2->createOrder(['plan_sku' => 'u1h', 'phone' => '0746418232',
    'mac' => 'AA:11:22:33:44:55', 'devices' => 1]);
$rq = $e2->handleWebhook(...callback($e2->malipopay(), $oQ['ref'], 'MP-TXN-9002', 700));
eq(200, $rq['code'], 'paid customer is never lost when provisioning fails');
eq('paid', $rq['body']['status'], 'order still paid');
$failEv = $db2->one("SELECT * FROM hw_events WHERE kind = 'native_provision_failed' ORDER BY id DESC LIMIT 1");
ok($failEv !== null, 'provisioning failure logged for the operator');
ok(str_contains((string)$failEv['detail'], 'ORM unavailable'), 'failure reason recorded');
@unlink($db2File);

// ---------------------------------------------------------------- report
echo "\n----------------------------------------\n";
echo "PASS: $pass   FAIL: $fail\n";
echo $fail === 0 ? "ALL CHECKS PASSED\n" : "SOME CHECKS FAILED\n";
@unlink($dbFile);
exit($fail === 0 ? 0 : 1);
