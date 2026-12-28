# THENASHARA Home WiFi — what the home build changes in PHPNuxBill

Status: **sandbox-complete, not live**. No merchant credentials exist in this
repo, nothing charges a customer, and nothing here has been run against MySQL
or a real MikroTik yet.

Target: one home site in Tanzania, one router, neighbours buying WiFi time by
the hour, paid with M-Pesa / Mixx by Yas / Airtel Money / Halopesa / TTCL Pesa
through Malipopay.

---

## 1. Stock PHPNuxBill, as it actually is

Read from this fork (depth-1 clone), not from memory:

| Concern | Where it lives | Shape |
|---|---|---|
| Plan catalog | `tbl_plans` (`install/phpnuxbill.sql` L96) | `price`, `type` Hotspot/PPPOE/Balance, `typebp` Unlimited/Limited, `limit_type` Time/Data/Both, `time_limit` + `time_unit` (Mins/Hrs), `data_limit` + `data_unit`, `validity` + `validity_unit` (Days…), `shared_users`, `routers`, `is_radius`, `device`, `on_login`, `on_logout` |
| Order / online payment | `tbl_payment_gateway` (L72) | `gateway`, `gateway_trx_id`, `plan_id`, `price`, `pg_url_payment`, `expired_date`, `trx_invoice`, `status` 1 unpaid · 2 paid · 3 failed · 4 canceled |
| Recharge record | `tbl_transactions` (L150) | `invoice`, `username`, `plan_name`, `price`, `recharged_on/time`, `expiration`, `method`, `routers`, `type` |
| Active plan | `tbl_user_recharges` (L190) | `customer_id`, `username`, `plan_id`, `expiration` (date) + `time` (time of day), `status` on/off, `method` |
| Hotspot auth | `radius.php` | `switch($_SERVER['HTTP_X_FREERADIUS_SECTION'])`: `authenticate` compares username/password against `tbl_customers`, empty password ⇒ voucher with `code = username`; `authorize` looks up `tbl_user_recharges` by username; `accounting` logs |
| Router actuation | `system/devices/*` | driver per device (`add_customer`, `connect_customer`, `disconnect_customer`, `add_plan`, `online_customer`…), resolved with `Package::getDevice($plan)` |
| Expiry | `system/cron.php` | flock on `$CACHE_PATH/router_monitor.lock`, selects `tbl_user_recharges` where `status='on' AND expiration <= today`, fires `run_hook('cronjob')`, then expires each row by comparing `expiration + time` with now |
| Extension points | `init.php` L105, `system/autoload/Hookers.php` | plugins auto-included `glob(system/plugin/*.php)`, `register_menu()`, `register_hook()`, routes `?_route=plugin/<fn>` |
| Gateways | `system/paymentgateway/<gw>.php` | `{gw}_validate_config`, `_show_config`, `_save_config`, `_create_transaction($trx,$user)`, `_get_status($trx,$user)`, `_payment_notification()`; webhook URL `?_route=callback/<gw>`; config in `tbl_appconfig` |
| Access rules | `.htaccess` | direct PHP blocked except `index.php`, `update.php`, `radius.php` |

The consequence that matters: **stock NuxBill models validity as a calendar
window** (`expiration` date + `time` clock), decided at recharge. It has no
concept of "N hours of *connected* time that start counting at the customer's
first login". That is exactly what the home product sells, so the home build
cannot reuse `tbl_user_recharges` as the source of truth.

---

## 2. What the home build changes

1. **New tables** (`homewifi/sql/homewifi.mysql.sql`, SQLite twin for the sandbox):
   `hw_plans`, `hw_orders`, `hw_payments`, `hw_sessions`, `hw_session_devices`,
   `hw_events`. Stock tables are untouched.
2. **Plan model**: `hw_plans` stores `hours` + `validity_days` per SKU instead of
   `time_limit/time_unit` + `validity/validity_unit`. 12 hour packs + 4 anchors.
3. **Clock**: `hw_sessions.started_at` is set on the **first successful login**,
   `connected_seconds` only grows while online, and
   `remaining = granted_seconds − connected_seconds`.
   Payment time and PIN-entry time are irrelevant. A hard cap
   `paid_at + validity_days × 86400` burns unused hours when the window closes.
4. **Sweeper**: every 60 s `Engine::sweep()` charges elapsed time, expires
   finished sessions, records the event and queues a router disconnect.
   Registered on NuxBill's own `cronjob` hook (`homewifi_cron`).
5. **Payments**: `hw_payments` has `UNIQUE(provider, provider_txn_id)`; amount is
   re-checked against the order; a late webhook still activates. Stock
   `tbl_payment_gateway` status codes are not used for home orders.
6. **Devices**: one purchase binds one MAC; each extra device costs +30 % of the
   plan price (rounded up), capped at 5 devices per session, all sharing the
   same timer.
7. **Portal**: bilingual (Swahili default, English toggle), mobile-first, 16
   prices exactly as agreed, at `?_route=plugin/homewifi_portal` (sandbox:
   `/` on the local PHP server).
8. **Payment plugin**: `system/paymentgateway/malipopay.php` +
   `homewifi/lib/Malipopay.php`.

---

## 3. Price list in code (TZS)

| Validity | 1h | 2h | 3h | 4h | 6h | 8h |
|---|---:|---:|---:|---:|---:|---:|
| 7 days | 700 | 1,200 | 1,650 | 2,000 | 2,700 | 3,200 |
| 30 days | 800 | 1,400 | 1,950 | 2,400 | 3,300 | 4,000 |

Anchors: `u1h` 1 hour unlimited **700** · `u1d` full day **2,000** ·
`u7d` 7 days **9,000** · `u30d` 30 days **25,000**.

SKU naming: `h7-1h … h7-8h`, `h30-1h … h30-8h`, `u1h`, `u1d`, `u7d`, `u30d`.
"Unlimited" is a commercial label on a time plan with no data cap; the engine
grants `hours × 3600` in every case.

---

## 4. Payment flow (target < 40 s)

```
phone joins SSID → captive portal (homewifi portal)
  → picks plan (+ device count) → enters 07xx number + MAC
  → POST /buy → Engine::createOrder()
       order pending, prompt window 900 s
       Malipopay::collect() → STK/USSD prompt (sandbox: local id, no network)
  → customer enters PIN → Malipopay webhook → ?_route=callback/malipopay
       signature (hex HMAC-SHA256 raw body, header X-Malipopay-Signature)
       amount == order.price
       INSERT hw_payments (UNIQUE provider+txn) → duplicate = no second grant
       order paid → session waiting_login
  → first login → clock starts, RADIUS/profile allows
  → "You are online — N hours left"
```

Safety properties enforced in code and covered by tests:
signature rejected (401), amount mismatch rejected (409), duplicate callback
(200 + `duplicate`, no re-grant), expired prompt with late money (activates,
flagged `late`), non-success status rejected.

---

## 5. Wiring it into the running NuxBill (operator steps)

1. Copy `system/plugin/homewifi.php`, `system/paymentgateway/malipopay.php` and
   the whole `homewifi/` directory into the app root (they travel together).
2. Run `homewifi/sql/homewifi.mysql.sql` once (or let the plugin create the
   tables on first boot — it tries a `SELECT` and migrates on failure).
3. Enable the gateway: Payment Gateway → tick Malipopay, then set
   `malipopay_api_key`, `malipopay_secret`, `malipopay_shortcode`, `hw_mode`
   (`sandbox` until the merchant account exists). Webhook URL to register with
   Malipopay: `?_route=callback/malipopay`.
4. Keep `system/cron.php` on a 1-minute schedule (`* * * * *`) — the sweeper is
   attached to its `cronjob` hook and self-throttles to one run per 55 s.
5. **Native bridge — implemented, not optional.** On every paid order the
   engine calls its provisioner (`homewifi_provision_order`), which:
   - mirrors the SKU into `tbl_plans` as `HW <sku>` (`routers='radius'`,
     `is_radius=1`, `time_limit` in minutes, `validity` in days)
     — `homewifi_ensure_plan()`;
   - creates (or re-opens) one `tbl_voucher` row whose `code` **is the device
     MAC**, `routers='radius'`, `id_plan` = the mirrored plan.

   The stock path then runs untouched: the phone logs in with MAC-auth
   (username == password) → `radius.php` takes the voucher branch →
   `Package::rechargeUser()` writes `tbl_user_recharges` for that MAC →
   `authorize` serves later logins from that row.
   A provisioning failure is caught and logged (`native_provision_failed`); the
   paid session is never lost.
6. **One core-file change, two lines**: `radius.php` `case 'accounting'` now
   fires `run_hook('radius_accounting', …)` with `acctStatusType` and `macAddr`
   (see `git diff radius.php`). The plugin listens: `START` →
   `Engine::onLogin()` starts the bought clock, `STOP` → `Engine::logout()`.
   Without it the engine cannot know the device actually came online.
7. No `radius.php` authenticate rewrite is needed — the voucher-as-MAC design
   avoids it. What still needs the operator's router model is the last mile:
   hotspot profile names and the MAC-auth switch in MikroTik.
8. When the sweeper expires a session it (a) flips `tbl_user_recharges.status`
   to `off` for that MAC so the next login is refused, and (b) appends a
   disconnect command to `$CACHE_PATH/homewifi_disconnect.jsonl`.
   `homewifi/bin/disconnect_worker.php` consumes that queue:
   `--mode=mock` (default, dedupe + audit only) or `--mode=ssh --host=… --user=…`
   which runs `/ip/hotspot/active/remove [find mac-address="…"]` on the router.
   Run it from cron every minute:
   `* * * * * php /path/homewifi/bin/disconnect_worker.php --mode=mock`.
9. `tbl_plans.id_bw` defaults to `1` when mirroring — confirm a bandwidth row
   with id `1` exists (stock installs ship one), otherwise pass a real id.

## 5b. Money destination (approved 2026-12-27)

| Purpose | Value |
|---|---|
| Settlement account (registered collection) | CRDB Bank, `<SETTLEMENT_ACCOUNT>` |
| Mobile number (fallback cash-in / payer line) | `<MOBILE_FALLBACK>` → `<MOBILE_FALLBACK_E164>` |
| Payee name | Prince Paul Yombo |

Config keys: `hw_settlement_account`, `hw_collection_msisdn`, `hw_payee_name`
(`tbl_appconfig`, env fallback `HW_SETTLEMENT_ACCOUNT`, `HW_COLLECTION_MSISDN`).
These go into the Malipopay merchant application; no credential is stored in git.

---

## 6. Run the sandbox (what was actually executed)

```bash
PHP=/home/user/.local/php/php          # static PHP 8.4 CLI in this VM (no system php, apt blocked)
cd nuxbill
$PHP homewifi/tests/run_tests.php        # 148 engine/adapter/view checks, exit 0
$PHP homewifi/tests/bridge_harness.php   # 37 NuxBill-bridge checks, exit 0
$PHP homewifi/bin/disconnect_worker.php --file=/tmp/out.jsonl --mode=mock

HW_DB=/tmp/hw_demo.sqlite $PHP -S 127.0.0.1:8099 -t homewifi/web
# /                portal (Swahili/English, ?valid=7|30)
# /buy             order form (phone, MAC, devices)
# /pay             PIN prompt page (sandbox: signed mock callback)
# /status          countdown / waiting-for-first-login
# /admin           console: revenue, online, orders, ledger, events, manual sweep
# /webhooks/malipopay   the real webhook contract (HMAC verified)
# /sim/*           sandbox-only helpers, never shipped to production
```

`/admin` shows sandbox data only. Fresh DB = 0 revenue, empty ledger, honest
empty states.

---

## 7. Verified behaviour (185 checks: 148 engine + 37 bridge)

- catalog: 16 SKUs at the exact launch prices; seeding idempotent.
- `priceForDevices`: 700→910 (2 devices), →1120 (3), 3200→5120, 25000→32500.
- order guards: unknown plan, bad MAC, bad phone, > 5 devices rejected.
- clock: pay at T+120 s, login at T+3600 s ⇒ remaining is the **full** grant.
- charging: 30 min online ⇒ `connected_seconds = 1800`, remaining −1800;
  a second sweep in the same second adds nothing.
- expiry: at zero ⇒ status `expired`, event `time_exhausted`, exactly one router
  disconnect queued; a session that never logged in burns at the validity
  window without a disconnect (`validity_closed`, `session_burned_unused`).
- idempotency: replayed callback ⇒ one ledger row, one session, grant unchanged.
- guards: amount mismatch 409 + nothing recorded; forged signature 401;
  non-success status rejected.
- late money: prompt expired ⇒ callback still pays, flagged `late`, full grant.
- devices: unbound MAC denied, bound MAC logs in, +30 % add-on binds, duplicate
  rejected, extra MAC shares the same session.
- views: every price present in Swahili and English, 10 buy buttons per window,
  payment rails listed, mobile viewport, admin KPI/ledger/event log render.
- provisioning bridge: called exactly once per paid order with the bound MAC and
  the 3h grant, never on a replayed callback; a throwing provisioner still leaves
  the order `paid` and logs `native_provision_failed` with the reason.
- phone `<MOBILE_FALLBACK>` accepted end-to-end through the order path.

Bridge harness (`homewifi/tests/bridge_harness.php`) runs the **real plugin file**
against the stock table names recreated in SQLite, with a minimal Idiorm
stand-in (`for_table/where/whereRaw/find_one/create/save`):

- payment ⇒ `tbl_plans` row `HW h7-3h` (`routers='radius'`, `is_radius=1`,
  `validity=7`, `time_limit=180`, `price=1650`) and one `tbl_voucher`
  (`code='AB:CD:EF:12:34:56'`, `status='0'`, `id_plan` = that plan, `user` = order ref);
- accounting `Start` ⇒ session online, `started_at` = that moment, 10,800 s grant;
- 30 min ⇒ `connected_seconds=1800`, 2 h 30 m left;
- time up ⇒ session `expired`, stock recharge `status='off'`, one kick queued;
- accounting `Stop` ⇒ offline with 600 s charged, 50 min left;
- re-buy on the same MAC ⇒ the same voucher row reopened and repointed at the
  new plan (never a duplicate voucher or plan);
- worker ⇒ one kick executed, audit line carries
  `/ip/hotspot/active/remove [find mac-address="…"]`, rerun is a no-op.

---

## 8. Known limits

- No data caps: "unlimited" is a time label, we do not meter bytes.
- No refunds, no transfers between MACs; a wrong MAC means the buyer must buy
  again (operator can `addDevice`).
- MAC randomisation on modern phones will produce a "no purchase for this MAC"
  denial — support flow: operator re-binds via `add_device`.
- Countdown depends on the sweeper running; a dead cron under-charges (never
  over-charges) until it resumes.
- Sandbox clock is process-global (`Clock::set`) — tests only.
- Not executed against MySQL or MikroTik in this session; SQL is written for
  InnoDB and only the SQLite twin has been exercised. The provisioning bridge
  (`tbl_voucher` / `tbl_plans` writes) is syntax- and guard-checked, not yet
  exercised against a live NuxBill database.
- `radius.php` now carries one home-specific hook call; remember it when merging
  upstream (the stock voucher and monitor logic is otherwise untouched).
- The bridge harness proves the logic against SQLite stand-ins of the stock
  tables, not against a live NuxBill MySQL install; `Package::rechargeUser()`
  itself is simulated by inserting the row it would write.
- Worker `--mode=ssh` is implemented but has not been executed against a router;
  only `--mode=mock` was run here.
- Files are **staged, not committed** in this clone (`git add -f`, including
  `.gitignore` exceptions for the two extension points). No push: this VM holds
  no GitHub credentials.

---

## 9. Blocked on the operator

1. Malipopay merchant account / Selcom — merchant id, API key, secret, shortcode
   (application takes days to 2 weeks). Until then `hw_mode = sandbox`.
   Money destination is settled: CRDB Bank account `<SETTLEMENT_ACCOUNT>`, mobile
   `<MOBILE_FALLBACK>` — those are the numbers to put on the application.
2. Router model confirmation (hAP ax² / ac²) and the hotspot profile names —
   the only blocker left for an end-to-end device test.
3. `tbl_plans.id_bw` must point at a real bandwidth row (default `1`).

---

## 10. Deploy files (added 2026-12-27, syntax-checked)

| File | Purpose | Verified how |
|---|---|---|
| `deploy/nginx-nuxbill.conf` | server block mirroring `.htaccess`: only `index.php`, `update.php`, `radius.php` execute; `/homewifi/` denied; pretty URLs via `?_route=` | `nginx -t` on a wrapped test config → *syntax is ok / test is successful* |
| `deploy/systemd/homewifi-worker.service` + `.timer` | runs `homewifi/bin/disconnect_worker.php` every 60 s | `systemd-analyze verify` clean |
| `deploy/systemd/homewifi-sweeper.service` + `.timer` | runs `system/cron.php` every 60 s (home sweeper rides the `cronjob` hook) | `systemd-analyze verify` clean |
| `deploy/mikrotik-hotspot.rsc` | bridge/DHCP, SSID, RADIUS client, hotspot profile with `login-by=mac,http-chap`, walled garden for portal + Malipopay, captive redirect | **Not executed** — needs the real router |
| `docs/MALIPOPAY-APPLICATION.md` | merchant application pack: profile, price list, volume scenario, integration contract, KYC document list, go-live gate | text only |

Install order on a VPS:

```
cp -r nuxbill /var/www/nuxbill
# nginx: include deploy/nginx-nuxbill.conf (replace portal.example.com)
# systemd:
cp deploy/systemd/*.service deploy/systemd/*.timer /etc/systemd/system/
systemctl daemon-reload && systemctl enable --now homewifi-sweeper.timer homewifi-worker.timer
```

Scope note: the nginx test was run with the log paths and listen port remapped
for the sandbox (no root, no port 80); the shipped file keeps
`listen 80` and `/var/log/nginx/`. The RouterOS script has never touched a
router, so treat it as a reviewed draft, not a proven one.

## 11. Go-live gate

1. Merchant credentials in hand → fill `malipopay_api_key`, `malipopay_secret`,
   `malipopay_shortcode`; keep `hw_mode=sandbox`.
2. One **live** 700 TZS collect to your own phone; confirm it lands in
   `<SETTLEMENT_ACCOUNT>`.
3. Confirm the webhook hit `?_route=callback/malipopay` and the admin ledger
   shows `paid`; then set `hw_mode=live`.
4. Apply `deploy/mikrotik-hotspot.rsc` with real placeholders; buy one 1-hour
   pack on a phone, watch `session_started`, countdown, and the 60 s kick at
   zero.
