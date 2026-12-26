<?php
/**
 * THENASHARA Home WiFi — core engine.
 *
 * Money rules implemented here (single source of truth, adapter-agnostic):
 *
 *  1. One purchase = one order = one bound MAC. Additional devices cost +30%
 *     of the base price each (rounded up), bound to the same session.
 *  2. The clock starts at the FIRST SUCCESSFUL LOGIN, not at payment time.
 *     Until the phone logs in the session sits in "waiting_login" and burns
 *     nothing.
 *  3. remaining = granted_seconds - connected_seconds, where connected_seconds
 *     only grows while the device is online (accounting ticks).
 *  4. A hard cap also applies: paid_at + validity_days * 86400. Unused hours
 *     burn when the validity window closes.
 *  5. sweep() runs every 60s: it charges the elapsed time, expires finished
 *     sessions and queues a router disconnect.
 *  6. Webhooks activate exactly once: unique(provider, provider_txn_id) in
 *     hw_payments. Same txn replayed → "duplicate", no second session, no
 *     second grant. Amount must equal the order price.
 *  7. A late webhook (after the 15-minute prompt window) STILL activates the
 *     customer — money received is money received.
 */

namespace HW;

class Engine
{
    public const PROMPT_TTL = 900;      // 15 minutes to enter the PIN
    public const TICK_INTERVAL = 60;     // sweeper cadence, seconds
    public const MAX_DEVICES = 5;

    private Db $db;
    private Malipopay $mp;
    /** @var callable|null */
    private $router = null;
    /** @var callable|null */
    private $provisioner = null;
    public array $lastSweep = [];

    public function __construct(Db $db, Malipopay $mp)
    {
        $this->db = $db;
        $this->mp = $mp;
    }

    public function db(): Db
    {
        return $this->db;
    }

    public function malipopay(): Malipopay
    {
        return $this->mp;
    }

    public function setRouter(callable $fn): void
    {
        $this->router = $fn;
    }

    /**
     * Called once per paid order, after the home session exists. The NuxBill
     * plugin uses it to create the stock voucher + mirrored plan so radius.php
     * authorizes the device without touching core files.
     */
    public function setProvisioner(callable $fn): void
    {
        $this->provisioner = $fn;
    }

    public static function validMac(string $mac): bool
    {
        return (bool)preg_match('/^[0-9A-F]{2}(:[0-9A-F]{2}){5}$/', $mac);
    }

    public static function normaliseMac(string $mac): string
    {
        $m = strtoupper(str_replace('-', ':', trim($mac)));
        return $m;
    }

    private function event(string $kind, string $ref = '', string $detail = ''): void
    {
        $this->db->insert('hw_events', [
            'ts' => Clock::now(),
            'kind' => $kind,
            'ref' => $ref,
            'detail' => $detail,
        ]);
    }

    private function newRef(): string
    {
        do {
            $ref = 'HW' . date('ymd', Clock::now()) . '-' . strtoupper(bin2hex(random_bytes(3)));
            $dup = $this->db->one('SELECT id FROM hw_orders WHERE ref = ?', [$ref]);
        } while ($dup);
        return $ref;
    }

    /** @return array{ok:bool,error:string|null,ref:string|null,price:int,devices:int,prompt_expires_at:int|null,txn_id:string|null,message:string} */
    public function createOrder(array $in): array
    {
        $sku = (string)($in['plan_sku'] ?? '');
        $phone = (string)($in['phone'] ?? '');
        $mac = self::normaliseMac((string)($in['mac'] ?? ''));
        $devices = (int)($in['devices'] ?? 1);

        $plan = Plans::find($this->db, $sku);
        if (!$plan) {
            return $this->fail('unknown_plan');
        }
        if (!self::validMac($mac)) {
            return $this->fail('bad_mac');
        }
        if ($devices < 1 || $devices > self::MAX_DEVICES) {
            return $this->fail('bad_device_count');
        }
        $phone255 = Malipopay::normaliseMsisdn($phone);
        if ($phone255 === null) {
            return $this->fail('bad_phone');
        }

        $price = Plans::priceForDevices((int)$plan['price'], $devices);
        $ref = $this->newRef();
        $now = Clock::now();

        $this->db->insert('hw_orders', [
            'ref' => $ref,
            'plan_sku' => $plan['sku'],
            'price' => $price,
            'devices' => $devices,
            'mac' => $mac,
            'phone' => $phone255,
            'status' => 'pending',
            'provider' => 'malipopay',
            'created_at' => $now,
            'prompt_expires_at' => $now + self::PROMPT_TTL,
        ]);
        $this->event('order_created', $ref, $sku . ' x' . $devices . ' = ' . $price);

        $collect = $this->mp->collect($ref, $price, $phone255, 'THENASHARA WiFi ' . $plan['sku']);
        if (!$collect['ok']) {
            $this->db->update('hw_orders', ['status' => 'failed'], 'ref = ?', [$ref]);
            $this->event('collect_failed', $ref, (string)$collect['message']);
            return $this->fail('collect_failed: ' . $collect['message']);
        }
        $this->db->update('hw_orders', ['provider_txn_id' => (string)$collect['txn_id']], 'ref = ?', [$ref]);

        return [
            'ok' => true,
            'error' => null,
            'ref' => $ref,
            'price' => $price,
            'devices' => $devices,
            'prompt_expires_at' => $now + self::PROMPT_TTL,
            'txn_id' => $collect['txn_id'],
            'message' => $collect['message'],
        ];
    }

    private function fail(string $err): array
    {
        return ['ok' => false, 'error' => $err, 'ref' => null, 'price' => 0, 'devices' => 0,
                'prompt_expires_at' => null, 'txn_id' => null, 'message' => $err];
    }

    /**
     * @return array{code:int,body:array<string,mixed>}
     */
    public function handleWebhook(string $rawBody, array $headers): array
    {
        $parsed = $this->mp->parseWebhook($rawBody, $headers);
        if (!$parsed['ok']) {
            $this->event('webhook_rejected', '', (string)$parsed['error']);
            return ['code' => 401, 'body' => ['status' => 'rejected', 'reason' => $parsed['error']]];
        }
        $d = $parsed['data'];
        $ref = $d['order_ref'];
        $order = $this->db->one('SELECT * FROM hw_orders WHERE ref = ?', [$ref]);
        if (!$order) {
            $this->event('webhook_unknown_order', $ref);
            return ['code' => 404, 'body' => ['status' => 'unknown_order']];
        }

        // Idempotency first: has this provider txn already been recorded?
        $seen = $this->db->one(
            'SELECT * FROM hw_payments WHERE provider = ? AND provider_txn_id = ?',
            [$order['provider'], $d['provider_txn_id']]
        );
        if ($seen) {
            $this->event('webhook_duplicate', $ref, $d['provider_txn_id']);
            return ['code' => 200, 'body' => ['status' => 'duplicate', 'order_ref' => $ref]];
        }

        // Amount must match the order exactly (never trust the callback alone).
        if ((int)$d['amount'] !== (int)$order['price']) {
            $this->event('amount_mismatch', $ref, 'expected ' . $order['price'] . ' got ' . $d['amount']);
            return ['code' => 409, 'body' => ['status' => 'amount_mismatch',
                                             'expected' => (int)$order['price'],
                                             'got' => (int)$d['amount']]];
        }

        $now = Clock::now();
        $late = $now > (int)$order['prompt_expires_at'];

        // Record the payment row inside a transaction; the unique index is the
        // real guard against two simultaneous callbacks.
        $this->db->begin();
        try {
            $inserted = $this->db->exec(
                'INSERT INTO hw_payments (order_ref, provider, provider_txn_id, amount, currency, late, received_at, raw)
                 VALUES (?,?,?,?,?,?,?,?)',
                [$ref, $order['provider'], $d['provider_txn_id'], (int)$d['amount'],
                 $d['currency'], $late ? 1 : 0, $now, $rawBody]
            );
        } catch (\Throwable $e) {
            $this->db->rollback();
            $this->event('webhook_duplicate', $ref, 'race:' . $d['provider_txn_id']);
            return ['code' => 200, 'body' => ['status' => 'duplicate', 'order_ref' => $ref]];
        }
        if (!$inserted) {
            $this->db->rollback();
            return ['code' => 200, 'body' => ['status' => 'duplicate', 'order_ref' => $ref]];
        }
        $this->db->commit();

        $this->db->update('hw_orders', [
            'status' => 'paid',
            'paid_at' => $now,
            'provider_txn_id' => $d['provider_txn_id'],
        ], 'ref = ?', [$ref]);

        $session = $this->db->one('SELECT * FROM hw_sessions WHERE order_ref = ?', [$ref]);
        if (!$session) {
            $plan = Plans::find($this->db, (string)$order['plan_sku']);
            $granted = (int)round((float)$plan['hours'] * 3600);
            $hardCap = $now + (int)$plan['validity_days'] * 86400;
            $sid = $this->db->insert('hw_sessions', [
                'order_ref' => $ref,
                'plan_sku' => $order['plan_sku'],
                'mac' => $order['mac'],
                'extra_devices' => max(0, (int)$order['devices'] - 1),
                'granted_seconds' => $granted,
                'connected_seconds' => 0,
                'started_at' => null,
                'last_seen' => null,
                'hard_expires_at' => $hardCap,
                'status' => 'waiting_login',
                'created_at' => $now,
                'updated_at' => $now,
            ]);
            $session = $this->db->one('SELECT * FROM hw_sessions WHERE id = ?', [$sid]);
        }

        $this->event('payment_activated', $ref, ($late ? 'late ' : '') . $d['provider_txn_id']);

        if ($this->provisioner !== null) {
            try {
                ($this->provisioner)($order, $session);
                $this->event('native_provisioned', $ref, (string)$order['mac']);
            } catch (\Throwable $e) {
                // Never let a provisioning failure lose a paid customer: the
                // home session already exists and can be activated by hand.
                $this->event('native_provision_failed', $ref, substr($e->getMessage(), 0, 180));
            }
        }

        return ['code' => 200, 'body' => [
            'status' => 'paid',
            'order_ref' => $ref,
            'late' => $late,
            'session' => [
                'id' => (int)$session['id'],
                'status' => $session['status'],
                'granted_seconds' => (int)$session['granted_seconds'],
                'hard_expires_at' => (int)$session['hard_expires_at'],
            ],
        ]];
    }

    /** MACs allowed for a session (bound MAC + purchased extra devices). */
    private function allowedMacs(array $session): array
    {
        $macs = [strtoupper((string)$session['mac'])];
        $rows = $this->db->all('SELECT mac FROM hw_session_devices WHERE session_id = ?', [(int)$session['id']]);
        foreach ($rows as $r) {
            $macs[] = strtoupper($r['mac']);
        }
        return $macs;
    }

    private function findByMac(string $mac): ?array
    {
        $session = $this->db->one(
            'SELECT * FROM hw_sessions WHERE mac = ? AND status IN (?,?,?) ORDER BY id DESC LIMIT 1',
            [$mac, 'waiting_login', 'online', 'offline']
        );
        if ($session) {
            return $session;
        }
        $row = $this->db->one(
            'SELECT s.* FROM hw_session_devices d JOIN hw_sessions s ON s.id = d.session_id
             WHERE d.mac = ? AND s.status IN (?,?,?) ORDER BY s.id DESC LIMIT 1',
            [$mac, 'waiting_login', 'online', 'offline']
        );
        return $row ?: null;
    }

    /**
     * Hotspot login attempt (called from radius.php authenticate or the portal
     * "connect" button). Starts the clock only on the first successful login.
     *
     * @return array{ok:bool,reason:string|null,session_id:int|null,remaining:int|null,status:string|null}
     */
    public function onLogin(string $mac): array
    {
        $mac = self::normaliseMac($mac);
        if (!self::validMac($mac)) {
            return ['ok' => false, 'reason' => 'bad_mac', 'session_id' => null, 'remaining' => null, 'status' => null];
        }
        $session = $this->findByMac($mac);
        if (!$session) {
            return ['ok' => false, 'reason' => 'no_purchase_for_mac', 'session_id' => null, 'remaining' => null, 'status' => null];
        }
        $now = Clock::now();
        if ($session['status'] === 'waiting_login') {
            $this->db->update('hw_sessions', [
                'started_at' => $now,
                'last_seen' => $now,
                'status' => 'online',
                'updated_at' => $now,
            ], 'id = ?', [(int)$session['id']]);
            $this->event('session_started', (string)$session['order_ref'], 'first login ' . $mac);
            $session['started_at'] = $now;
            $session['last_seen'] = $now;
            $session['status'] = 'online';
        } elseif ($session['status'] === 'offline') {
            $this->db->update('hw_sessions', [
                'last_seen' => $now,
                'status' => 'online',
                'updated_at' => $now,
            ], 'id = ?', [(int)$session['id']]);
            $this->event('session_resumed', (string)$session['order_ref'], $mac);
            $session['status'] = 'online';
            $session['last_seen'] = $now;
        } else {
            $this->charge((int)$session['id']);
            $session = $this->db->one('SELECT * FROM hw_sessions WHERE id = ?', [(int)$session['id']]);
            if ($session['status'] === 'expired') {
                return ['ok' => false, 'reason' => 'session_expired', 'session_id' => (int)$session['id'],
                        'remaining' => 0, 'status' => 'expired'];
            }
        }

        $remaining = $this->remaining((int)$session['id']);
        return ['ok' => true, 'reason' => null, 'session_id' => (int)$session['id'],
                'remaining' => $remaining, 'status' => $session['status']];
    }

    public function logout(int $sessionId): array
    {
        $s = $this->db->one('SELECT * FROM hw_sessions WHERE id = ?', [$sessionId]);
        if (!$s) {
            return ['ok' => false, 'reason' => 'unknown_session'];
        }
        $remaining = $this->charge($sessionId);
        if ($this->db->one('SELECT status FROM hw_sessions WHERE id = ?', [$sessionId])['status'] !== 'expired') {
            $this->db->update('hw_sessions', ['status' => 'offline', 'updated_at' => Clock::now()], 'id = ?', [$sessionId]);
            $this->event('session_offline', (string)$s['order_ref']);
        }
        return ['ok' => true, 'remaining' => $remaining];
    }

    /** Charge elapsed connected time to one session and expire it if finished. */
    public function charge(int $sessionId): int
    {
        $s = $this->db->one('SELECT * FROM hw_sessions WHERE id = ?', [$sessionId]);
        if (!$s) {
            return 0;
        }
        $now = Clock::now();
        if ($s['status'] === 'online' && $s['last_seen'] !== null) {
            $delta = max(0, $now - (int)$s['last_seen']);
            $connected = (int)$s['connected_seconds'] + $delta;
            $remain = max(0, (int)$s['granted_seconds'] - $connected);
            $this->db->update('hw_sessions', [
                'connected_seconds' => $connected,
                'last_seen' => $now,
                'updated_at' => $now,
            ], 'id = ?', [$sessionId]);

            if ($remain <= 0 || $now >= (int)$s['hard_expires_at']) {
                $this->expire($s, $remain <= 0 ? 'time_exhausted' : 'validity_closed');
                return 0;
            }
            return $remain;
        }
        $remain = max(0, (int)$s['granted_seconds'] - (int)$s['connected_seconds']);
        if ($now >= (int)$s['hard_expires_at'] && in_array($s['status'], ['waiting_login', 'online', 'offline'], true)) {
            $this->expire($s, 'validity_closed');
            return 0;
        }
        return $remain;
    }

    private function expire(array $s, string $reason): void
    {
        $this->db->update('hw_sessions', [
            'status' => 'expired',
            'updated_at' => Clock::now(),
        ], 'id = ?', [(int)$s['id']]);
        $this->event('session_expired', (string)$s['order_ref'], $reason);
        // Only a session that actually came online needs a disconnect. A
        // waiting_login session that ran out of validity was never connected.
        if ($s['started_at'] === null) {
            $this->event('session_burned_unused', (string)$s['order_ref'], $reason);
            return;
        }
        // Hand the disconnect to the router layer; the plugin wires this to
        // MikroTik (device driver / RouterOS API). Sandbox just records it.
        if ($this->router !== null) {
            ($this->router)(['action' => 'disconnect', 'mac' => $s['mac'], 'order_ref' => $s['order_ref']]);
        } else {
            $this->event('router_disconnect_queued', (string)$s['order_ref'], (string)$s['mac']);
        }
    }

    public function remaining(int $sessionId): int
    {
        $s = $this->db->one('SELECT * FROM hw_sessions WHERE id = ?', [$sessionId]);
        if (!$s) {
            return 0;
        }
        return max(0, (int)$s['granted_seconds'] - (int)$s['connected_seconds']);
    }

    /** Quote price for adding a device to an existing session. */
    public function quoteAddDevice(string $sku): int
    {
        $plan = Plans::find($this->db, $sku);
        if (!$plan) {
            return 0;
        }
        return (int)ceil((int)$plan['price'] * Plans::EXTRA_DEVICE_RATE);
    }

    /**
     * Extra device: 30% of the plan price, bound to the same session.
     *
     * @return array{ok:bool,reason:string|null,surcharge:int,session_id:int|null}
     */
    public function addDevice(int $sessionId, string $mac): array
    {
        $mac = self::normaliseMac($mac);
        if (!self::validMac($mac)) {
            return ['ok' => false, 'reason' => 'bad_mac', 'surcharge' => 0, 'session_id' => null];
        }
        $s = $this->db->one('SELECT * FROM hw_sessions WHERE id = ?', [$sessionId]);
        if (!$s || $s['status'] === 'expired') {
            return ['ok' => false, 'reason' => 'session_not_usable', 'surcharge' => 0, 'session_id' => null];
        }
        if (in_array($mac, array_map('strtoupper', $this->allowedMacs($s)), true)) {
            return ['ok' => false, 'reason' => 'already_bound', 'surcharge' => 0, 'session_id' => $sessionId];
        }
        $count = count($this->allowedMacs($s));
        if ($count >= self::MAX_DEVICES) {
            return ['ok' => false, 'reason' => 'device_limit', 'surcharge' => 0, 'session_id' => $sessionId];
        }
        $surcharge = $this->quoteAddDevice((string)$s['plan_sku']);
        $this->db->insert('hw_session_devices', [
            'session_id' => $sessionId,
            'mac' => $mac,
            'surcharge' => $surcharge,
        ]);
        $this->db->update('hw_sessions', [
            'extra_devices' => (int)$s['extra_devices'] + 1,
            'updated_at' => Clock::now(),
        ], 'id = ?', [$sessionId]);
        $this->event('device_added', (string)$s['order_ref'], $mac . ' +' . $surcharge);
        return ['ok' => true, 'reason' => null, 'surcharge' => $surcharge, 'session_id' => $sessionId];
    }

    /**
     * 60-second sweeper: charge all live sessions, expire finished ones and
     * time out un-paid prompts. Safe to run from cron or radius accounting.
     *
     * @return array{charged:int,expired:int,prompts_expired:int,remaining_min:int|null}
     */
    public function sweep(): array
    {
        $now = Clock::now();
        $live = $this->db->all(
            "SELECT * FROM hw_sessions WHERE status IN ('online','waiting_login','offline')"
        );
        $charged = 0;
        $expired = 0;
        $minRemain = null;
        foreach ($live as $s) {
            $before = $s['status'];
            $remain = $this->charge((int)$s['id']);
            $after = $this->db->one('SELECT status FROM hw_sessions WHERE id = ?', [(int)$s['id']])['status'];
            if ($before === 'online') {
                $charged++;
            }
            if ($after === 'expired') {
                $expired++;
            } else {
                $minRemain = $minRemain === null ? $remain : min($minRemain, $remain);
            }
        }
        $prompts = $this->db->all(
            "SELECT * FROM hw_orders WHERE status = 'pending' AND prompt_expires_at < ?", [$now]
        );
        foreach ($prompts as $o) {
            $this->db->update('hw_orders', ['status' => 'expired'], 'ref = ?', [$o['ref']]);
            $this->event('prompt_expired', (string)$o['ref']);
        }
        $this->lastSweep = [
            'charged' => $charged,
            'expired' => $expired,
            'prompts_expired' => count($prompts),
            'remaining_min' => $minRemain,
        ];
        return $this->lastSweep;
    }

    /** KPI roll-up for the admin console. */
    public function summary(): array
    {
        $now = Clock::now();
        $todayStart = strtotime('today', $now);
        $revenueToday = (int)$this->db->scalar(
            'SELECT COALESCE(SUM(amount),0) FROM hw_payments WHERE received_at >= ?', [$todayStart]
        );
        $revenueAll = (int)$this->db->scalar('SELECT COALESCE(SUM(amount),0) FROM hw_payments');
        $payCount = (int)$this->db->scalar('SELECT COUNT(*) FROM hw_payments');
        $online = $this->db->all("SELECT * FROM hw_sessions WHERE status = 'online' ORDER BY last_seen DESC");
        $waiting = (int)$this->db->scalar("SELECT COUNT(*) FROM hw_sessions WHERE status = 'waiting_login'");
        $pendingOrders = (int)$this->db->scalar("SELECT COUNT(*) FROM hw_orders WHERE status = 'pending'");
        $sessions = $this->db->all('SELECT * FROM hw_sessions ORDER BY id DESC LIMIT 20');
        $payments = $this->db->all('SELECT * FROM hw_payments ORDER BY id DESC LIMIT 20');
        $orders = $this->db->all('SELECT * FROM hw_orders ORDER BY id DESC LIMIT 20');
        $events = $this->db->all('SELECT * FROM hw_events ORDER BY id DESC LIMIT 25');
        $byPlan = $this->db->all(
            'SELECT o.plan_sku, COUNT(*) AS n, SUM(p.amount) AS amount
             FROM hw_payments p JOIN hw_orders o ON o.ref = p.order_ref
             GROUP BY o.plan_sku ORDER BY amount DESC'
        );

        return [
            'now' => $now,
            'revenue_today' => $revenueToday,
            'revenue_all' => $revenueAll,
            'payments' => $payCount,
            'online' => count($online),
            'waiting_login' => $waiting,
            'pending_orders' => $pendingOrders,
            'online_rows' => $online,
            'sessions' => $sessions,
            'payments_rows' => $payments,
            'orders' => $orders,
            'events' => $events,
            'by_plan' => $byPlan,
        ];
    }
}
