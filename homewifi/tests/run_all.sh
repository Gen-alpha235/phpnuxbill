#!/usr/bin/env bash
# THENASHARA Home WiFi — run every sandbox check.
# Usage: bash homewifi/tests/run_all.sh
set -u
PHP_BIN="${PHP_BIN:-/home/user/.local/php/php}"
[ -x "$PHP_BIN" ] || PHP_BIN="$(command -v php || true)"
if [ -z "$PHP_BIN" ]; then echo "no php binary (set PHP_BIN=...)"; exit 1; fi
cd "$(dirname "$0")/../.." || exit 1

rc=0
echo "== engine, adapter, views =="
"$PHP_BIN" homewifi/tests/run_tests.php | tail -3 || rc=1
echo "== nuxbill bridge (voucher-as-MAC, accounting, worker) =="
"$PHP_BIN" homewifi/tests/bridge_harness.php | tail -3 || rc=1
echo "== syntax =="
for f in homewifi/lib/*.php homewifi/web/index.php homewifi/bin/*.php \
         homewifi/tests/*.php system/plugin/homewifi.php \
         system/paymentgateway/malipopay.php radius.php; do
  "$PHP_BIN" -l "$f" >/dev/null || { echo "lint failed: $f"; rc=1; }
done
echo "syntax ok"
exit $rc
