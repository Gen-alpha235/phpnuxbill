# Malipopay merchant application pack — THENASHARA Home WiFi

Prepared 2026-12-27. Fill the `{{placeholders}}` with the operator's legal
details; everything technical is final and matches the code in this repo.

## 1. Business profile

| Field | Value |
|---|---|
| Trading name | THENASHARA WiFi (`THENASHARA`, never `NASHARA`) |
| Product | Home WiFi time resale: neighbours buy hour packs from one household router |
| Location | Tanzania (home site), single router, single portal |
| Settlement bank | CRDB Bank (Tanzania) |
| Settlement account | `<SETTLEMENT_ACCOUNT>` (bank account, not a card) |
| Mobile money / fallback number | `<MOBILE_FALLBACK>` (`<MOBILE_FALLBACK_E164>`) |
| Payee name | Prince Paul Yombo |
| Legal entity | `{{COMPANY_OR_SOLE_PROPRIETOR_NAME}}` |
| BRELA registration no. | `{{BRELA_NO}}` |
| TIN | `{{TIN}}` |
| NIDA / ID | `{{ID_NO}}` |
| Contact e-mail / phone | `{{EMAIL}}` / `<MOBILE_FALLBACK>` |
| Website / portal | `{{PORTAL_URL}}` |

## 2. What we sell (final prices, TZS)

| Validity | 1h | 2h | 3h | 4h | 6h | 8h |
|---|---:|---:|---:|---:|---:|---:|
| 7 days | 700 | 1,200 | 1,650 | 2,000 | 2,700 | 3,200 |
| 30 days | 800 | 1,400 | 1,950 | 2,400 | 3,300 | 4,000 |

Anchors: 1 hour **700** · full day **2,000** · 7 days **9,000** · 30 days
**25,000**. Extra device: +30 % of the pack price, per device, max 5 per
purchase. Ticket range 700 – 25,000 TZS, average basket ≈ 1,400 TZS.

## 3. Expected volume (scenario, not a promise)

Average basket 1,418 TZS, four weeks ≈ 4.33 weeks/month:

| Packs per week | Weekly GMV | Monthly GMV (approx) |
|---:|---:|---:|
| 25 | 35,450 | 153,498 |
| 45 | 63,810 | 276,297 |
| 70 | 99,260 | 429,796 |

Peak concurrency: 3–5 devices online; daily transaction count 5–15. These are
the numbers to put on the application form.

## 4. Integration contract (already implemented, sandbox-verified)

| Item | Value |
|---|---|
| Collect call | `POST {{MALIPOPAY_BASE_URL}}/v1/collect` with `reference`, `amount`, `currency=TZS`, `msisdn=2557…`, `shortcode` |
| Auth | `Authorization: Bearer <api_key>` |
| Request signing | `X-Malipopay-Signature: hex(HMAC_SHA256(raw_body, api_secret))` |
| Webhook URL | `{{PORTAL_URL}}?_route=callback/malipopay` (sandbox: `/webhooks/malipopay`) |
| Webhook payload | `{"event":"payment.success","data":{"order_ref","provider_txn_id","amount","currency","msisdn","status"}}` |
| Success statuses accepted | `success`, `paid`, `completed` |
| Idempotency | `UNIQUE(provider, provider_txn_id)`; replays answered `200 duplicate`, never re-granted |
| Amount check | exact equality with the order price; mismatch → `409`, nothing recorded |
| Timeout | 15-minute PIN window; a late webhook still activates, flagged `late` |
| Retries expected | webhook retried by the provider; duplicates are safe by design |
| Channels wanted | M-Pesa, Mixx by Yas, Airtel Money, Halopesa, TTCL Pesa |

## 5. Policy statements to declare

- No refunds after activation; unused time burns at the validity window
  (7 or 30 days from purchase).
- One purchase binds one device MAC; an extra device is +30 %, self-service.
- Service is best-effort on one household router; no SLA, no static IP.
- Customer data kept: phone number, MAC, purchase and session timestamps only.
  No ID documents, no card data.
- Complaints channel: `<MOBILE_FALLBACK>` (WhatsApp/voice), response within 24 h.

## 6. Documents to attach

1. BRELA business licence / certificate of registration.
2. TIN certificate.
3. NIDA ID of the account holder (both sides).
4. CRDB Bank statement or bank letter confirming account `<SETTLEMENT_ACCOUNT>`
   in the payee's name.
5. Mobile money statement for `<MOBILE_FALLBACK>` (last 3 months) if the mobile
   number is used as a collection line.
6. Portal screenshots (attached separately: portal SW/EN, admin console).
7. This document as the technical description.

## 7. Go-live gate (do not skip)

1. Merchant credentials received → set `malipopay_api_key`, `malipopay_secret`,
   `malipopay_shortcode` in Payment Gateway settings.
2. Keep `hw_mode=sandbox`, run one **live** collect for 700 TZS to your own
   phone, confirm the money lands in the CRDB account `<SETTLEMENT_ACCOUNT>`.
3. Verify the webhook reached `?_route=callback/malipopay` with `result=paid`
   in the admin ledger, then flip `hw_mode=live`.
4. Only then change the router from the test profile to the production
   hotspot (`deploy/mikrotik-hotspot.rsc`).
