# THENASHARA Home WiFi — MikroTik hotspot + RADIUS
# Target: hAP ax² (RouterOS 7 "wifi" package) or hAP ac² (legacy "wireless").
# NOT executed against any router yet. Replace every {{PLACEHOLDER}} first.
# Reference: docs/HOME-WIFI.md §5 (voucher-as-MAC bridge).

# ---------------------------------------------------------------- 1. bridge + DHCP
/interface bridge add name={{LAN_BRIDGE}} comment="THENASHARA home LAN"
/ip pool add name=hw-dhcp ranges={{HOTSPOT_RANGE}}
/ip dhcp-server add name=hw-dhcp interface={{LAN_BRIDGE}} address-pool=hw-dhcp disabled=no
/ip address add address={{HOTSPOT_IP}}/24 interface={{LAN_BRIDGE}}
/ip dhcp-server network add address={{HOTSPOT_NET}}/24 gateway={{HOTSPOT_IP}} dns-server={{HOTSPOT_IP}}
/ip dns set allow-remote-requests=yes

# ---------------------------------------------------------------- 2. wifi SSID
# --- hAP ax² (wifi package) — comment this block out on ac² ---
/interface wifi set [ find default-name=wifi1 ] disabled=no ssid={{SSID}} \
    security.authentication-type=wpa2-psk security.passphrase={{WIFI_PASSWORD}}
# --- hAP ac² (legacy wireless) — comment this block out on ax² ---
# /interface wireless set [ find default-name=wlan1 ] disabled=no ssid={{SSID}} \
#     security-profile=default band=2ghz-g/n mode=ap

# ---------------------------------------------------------------- 3. RADIUS
/radius add service=hotspot address={{VPS_IP}} secret={{RADIUS_SECRET}} \
    authentication-port=1812 accounting-port=1813 timeout=3s comment="THENASHARA portal"

# ---------------------------------------------------------------- 4. hotspot profile
# login-by=mac,http-chap  -> MAC-auth arrives as username=MAC password=MAC,
# which radius.php resolves through the voucher branch (code = MAC).
/ip hotspot profile add name=hw-profile hotspot-address={{HOTSPOT_IP}} \
    dns-name={{PORTAL_DOMAIN}} login-by=mac,http-chap use-radius=yes \
    nas-port-type=wireless-802.11

# ---------------------------------------------------------------- 5. hotspot server
/ip hotspot add name=hw interfaces={{LAN_BRIDGE}} profile=hw-profile \
    addresses-per-mac=1 disabled=no

# ---------------------------------------------------------------- 6. walled garden
# The captive portal and the payment page must stay reachable before login.
/ip hotspot walled-garden add server=hw dst-host={{PORTAL_DOMAIN}}
/ip hotspot walled-garden add server=hw dst-host=*.malipopay.com
/ip hotspot walled-garden ip add server=hw dst-address={{VPS_IP}} action=accept
/ip hotspot walled-garden ip add server=hw dst-address={{VPS_IP}}/32 action=accept

# ---------------------------------------------------------------- 7. captive redirect
# Make sure the login page is the portal, not the router's built-in page.
/ip hotspot profile set hw-profile html-directory=flash/hotspot login-by=mac,http-chap
# Optional: force http (not https) redirect to the portal:
# /ip hotspot set hw address-pool=hw-dhcp

# ---------------------------------------------------------------- 8. accounting note
# RouterOS sends accounting Start/Stop for hotspot sessions; the home engine
# opens the bought clock on Start and closes it on Stop (radius.php hook).
# If a device disappears without a Stop, the engine keeps charging until the
# bought hours run out — acceptable, never a free ride.

# ---------------------------------------------------------------- 9. verification
# /radius print
# /ip hotspot profile print
# /log print where topics~"radius"
# On the VPS: tail the NuxBill log and watch hw_events for session_started.
