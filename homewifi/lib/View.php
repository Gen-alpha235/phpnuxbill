<?php
/**
 * THENASHARA Home WiFi — server-rendered views (portal, buy, pay, online, admin).
 * Mobile-first, dark navy + signal-yellow, Swahili first with English second.
 * No JS framework, no external assets: everything ships in this repo.
 */

namespace HW;

class View
{
    public const LANG_SW = 'sw';
    public const LANG_EN = 'en';

    public static function lang(?string $in = null): string
    {
        $l = strtolower((string)($in ?? ''));
        return $l === 'en' ? self::LANG_EN : self::LANG_SW;
    }

    public static function t(string $key, string $lang): string
    {
        $sw = [
            'brand' => 'THENASHARA WiFi',
            'tagline' => 'Ungana · Vuka · Fanya zaidi',
            'choose' => 'Chagua muda wako',
            'hour_packs' => 'Pakiti za saa',
            'unlimited' => 'Bila kikomo',
            'valid7' => 'Siku 7',
            'valid30' => 'Siku 30',
            'buy' => 'Nunua',
            'per_device' => 'Kifaa 1 kwa ununuzi · +30% kwa kila kifaa cha ziada',
            'how' => 'Inafanyaje kazi',
            'step1' => 'Chagua pakiti na uingize namba yako',
            'step2' => 'Weka PIN kwenye simu (M-Pesa / Mixx / Airtel / Halo)',
            'step3' => 'Utaunganishwa mara moja — saa inaanza kwenye login ya kwanza',
            'footer' => 'Hakikiwa na THENASHARA',
            'phone' => 'Namba ya simu',
            'mac' => 'MAC ya kifaa',
            'devices' => 'Vifaa',
            'total' => 'Jumla',
            'pay_now' => 'Lipia sasa',
            'back' => 'Rudi',
            'pin_sent' => 'Ombi la PIN limetumwa kwenye simu yako',
            'pin_hint' => 'Weka PIN kwenye simu yako kukamilisha malipo.',
            'sandbox' => 'Sandbox: simulia PIN',
            'online' => 'Uko mtandaoni',
            'left' => 'Muda uliobaki',
            'ref' => 'Kumbukumbu',
            'expired' => 'Muda umeisha',
        ];
        $en = [
            'brand' => 'THENASHARA WiFi',
            'tagline' => 'Connect · Browse · Do More',
            'choose' => 'Choose your time',
            'hour_packs' => 'Hour packs',
            'unlimited' => 'Unlimited',
            'valid7' => '7 days',
            'valid30' => '30 days',
            'buy' => 'Buy',
            'per_device' => '1 device per purchase · +30% for each extra device',
            'how' => 'How it works',
            'step1' => 'Pick a pack and enter your number',
            'step2' => 'Approve the PIN on your phone (M-Pesa / Mixx / Airtel / Halo)',
            'step3' => 'You go online instantly — the clock starts at your first login',
            'footer' => 'Secured by THENASHARA',
            'phone' => 'Phone number',
            'mac' => 'Device MAC',
            'devices' => 'Devices',
            'total' => 'Total',
            'pay_now' => 'Pay now',
            'back' => 'Back',
            'pin_sent' => 'PIN request sent to your phone',
            'pin_hint' => 'Enter your PIN on the phone to complete the payment.',
            'sandbox' => 'Sandbox: simulate PIN',
            'online' => 'You are online',
            'left' => 'Time left',
            'ref' => 'Reference',
            'expired' => 'Time is up',
        ];
        $bank = $lang === self::LANG_EN ? $en : $sw;
        return $bank[$key] ?? $key;
    }

    public static function money(int $n): string
    {
        return number_format($n, 0, '.', ',');
    }

    public static function human(int $sec): string
    {
        $sec = max(0, $sec);
        $h = intdiv($sec, 3600);
        $m = intdiv($sec % 3600, 60);
        $s = $sec % 60;
        if ($h > 0) {
            return $m === 0 ? $h . 'h' : $h . 'h ' . str_pad((string)$m, 2, '0', STR_PAD_LEFT) . 'm';
        }
        if ($m > 0) {
            return $m . 'm ' . str_pad((string)$s, 2, '0', STR_PAD_LEFT) . 's';
        }
        return $s . 's';
    }

    private static function head(string $title, string $lang): string
    {
        return '<!DOCTYPE html><html lang="' . $lang . '"><head><meta charset="utf-8">'
            . '<meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover">'
            . '<title>' . htmlspecialchars($title) . '</title>'
            . '<style>' . self::css() . '</style></head><body>';
    }

    private static function css(): string
    {
        return <<<CSS
:root{--navy:#050b16;--panel:#0b1730;--panel2:#0e1f3d;--line:#1c3255;--txt:#eaf2ff;--mut:#8ea6c9;
--yellow:#ffc714;--blue:#2f80ff;--green:#22c55e}
*{box-sizing:border-box}
body{margin:0;background:radial-gradient(1200px 600px at 50% -10%,#0d2246 0%,#050b16 60%);
color:#eaf2ff;font-family:-apple-system,BlinkMacSystemFont,"Segoe UI",Roboto,"Helvetica Neue",Arial,sans-serif;
-webkit-font-smoothing:antialiased}
.wrap{max-width:520px;margin:0 auto;padding:18px 16px 40px}
.top{display:flex;align-items:center;justify-content:space-between;gap:10px;margin-bottom:16px}
.logo{display:flex;align-items:center;gap:10px}
.mark{width:40px;height:40px;border-radius:12px;background:#0b1a33;display:grid;place-items:center;border:1px solid #1c3255}
.mark svg{width:24px;height:24px}
.brand b{display:block;font-size:17px;letter-spacing:.4px}
.brand span{display:block;font-size:11px;color:#8ea6c9}
.lang{display:flex;border:1px solid #1c3255;border-radius:10px;overflow:hidden}
.lang a{padding:7px 10px;font-size:12px;color:#8ea6c9;text-decoration:none}
.lang a.on{background:#ffc714;color:#0a1424;font-weight:700}
h1{font-size:22px;margin:6px 0 4px}
.sub{color:#8ea6c9;font-size:13px;margin-bottom:16px}
.tabs{display:flex;gap:8px;margin:6px 0 12px}
.tabs a{flex:1;text-align:center;padding:9px;border-radius:10px;border:1px solid #1c3255;color:#8ea6c9;
text-decoration:none;font-size:13px}
.tabs a.on{background:#0e1f3d;color:#eaf2ff;border-color:#2f80ff}
.grid{display:grid;grid-template-columns:1fr 1fr;gap:10px}
.card{background:linear-gradient(180deg,#0e1f3d,#0b1730);border:1px solid #1c3255;border-radius:14px;padding:14px}
.card.anchor{border-color:#3a2f0d;background:linear-gradient(180deg,#241c08,#12101f)}
.price{font-size:20px;font-weight:800;letter-spacing:.3px}
.price small{font-size:11px;font-weight:500;color:#8ea6c9;margin-left:3px}
.card h3{margin:0 0 6px;font-size:13px;font-weight:600;line-height:1.35;min-height:34px}
.card p{margin:0 0 10px;font-size:11px;color:#8ea6c9}
.btn{display:block;text-align:center;padding:10px;border-radius:10px;background:#ffc714;color:#0a1424;
font-weight:700;font-size:13px;text-decoration:none;border:0;width:100%;cursor:pointer}
.btn.blue{background:#2f80ff;color:#fff}
.btn.ghost{background:transparent;border:1px solid #1c3255;color:#eaf2ff}
.sect{margin:26px 0 10px;display:flex;align-items:center;justify-content:space-between}
.sect h2{font-size:15px;margin:0}
.sect span{font-size:11px;color:#8ea6c9}
.anchors{display:grid;gap:10px}
.steps{margin-top:18px;background:#0b1730;border:1px solid #1c3255;border-radius:14px;padding:14px}
.steps h2{font-size:14px;margin:0 0 10px}
.steps ol{margin:0;padding-left:18px;color:#8ea6c9;font-size:12.5px;line-height:1.9}
.pays{display:flex;flex-wrap:wrap;gap:6px;margin-top:10px}
.pay{font-size:10.5px;padding:5px 8px;border-radius:999px;border:1px solid #1c3255;color:#8ea6c9}
.foot{margin-top:26px;text-align:center;font-size:10.5px;color:#5d7ba0}
.note{margin-top:10px;font-size:11px;color:#8ea6c9;line-height:1.6}
.form{background:#0b1730;border:1px solid #1c3255;border-radius:14px;padding:14px;margin-top:14px}
label{display:block;font-size:12px;color:#8ea6c9;margin:10px 0 5px}
input,select{width:100%;padding:11px;border-radius:10px;border:1px solid #1c3255;background:#08142a;color:#eaf2ff;font-size:14px}
.err{background:#2a0f14;border:1px solid #7a2430;color:#ffd7dc;padding:9px 11px;border-radius:10px;font-size:12px;margin-top:10px}
.ok{background:#0c2a1a;border:1px solid #1d6b41;color:#c8f7dc;padding:12px;border-radius:12px;font-size:13px}
.hero{background:linear-gradient(160deg,#10305c,#0a1a33);border:1px solid #1c3255;border-radius:16px;padding:18px;margin-bottom:14px}
.big{font-size:28px;font-weight:800}
.small{font-size:12px;color:#8ea6c9}
.kpis{display:grid;grid-template-columns:repeat(auto-fit,minmax(150px,1fr));gap:10px}
.kpi{background:#0e1f3d;border:1px solid #1c3255;border-radius:12px;padding:12px}
.kpi b{display:block;font-size:20px}
.kpi span{font-size:11px;color:#8ea6c9}
table{width:100%;border-collapse:collapse;font-size:11.5px}
th,td{text-align:left;padding:7px 5px;border-bottom:1px solid #14243c;vertical-align:top}
th{color:#8ea6c9;font-weight:500;font-size:10.5px;text-transform:uppercase;letter-spacing:.5px}
.pill{display:inline-block;padding:2px 7px;border-radius:999px;font-size:10px;border:1px solid #1c3255}
.pill.on{background:#0c2a1a;border-color:#1d6b41;color:#86efac}
.pill.wait{background:#2a2107;border-color:#6b531d;color:#fde68a}
.pill.exp{background:#2a0f14;border-color:#7a2430;color:#fca5a5}
CSS;
    }

    /** Optional URL builder (PHPNuxBill mode rewrites to ?_route=plugin/...). */
    private static $urlFn = null;
    private static bool $sandbox = true;

    public static function setUrlBuilder(?callable $fn): void
    {
        self::$urlFn = $fn === null ? null : \Closure::fromCallable($fn);
    }

    public static function setSandbox(bool $on): void
    {
        self::$sandbox = $on;
    }

    public static function u(string $path, array $params = []): string
    {
        $params = array_filter($params, fn($v) => $v !== null && $v !== '');
        if (self::$urlFn !== null) {
            return (self::$urlFn)($path, $params);
        }
        return $path . ($params ? '?' . http_build_query($params) : '');
    }

    private static function topBar(string $lang): string
    {
        $sw = $lang === self::LANG_SW ? 'on' : '';
        $en = $lang === self::LANG_EN ? 'on' : '';
        $mark = '<svg viewBox="0 0 24 24" fill="none" stroke="#ffc714" stroke-width="2" stroke-linecap="round">'
            . '<path d="M4 10a14 14 0 0 1 16 10"/><path d="M7.5 13.5a9 9 0 0 1 9 3"/><circle cx="12" cy="18" r="1.8" fill="#ffc714"/></svg>';
        return '<div class="top"><div class="logo"><div class="mark">' . $mark . '</div>'
            . '<div class="brand"><b>' . self::t('brand', $lang) . '</b><span>' . self::t('tagline', $lang) . '</span></div></div>'
            . '<div class="lang"><a class="' . $sw . '" href="' . self::u('/', ['lang' => 'sw']) . '">SW</a>'
            . '<a class="' . $en . '" href="' . self::u('/', ['lang' => 'en']) . '">EN</a></div></div>';
    }

    public static function portal(array $plans, string $lang, string $base, string $window = '7'): string
    {
        $lang = self::lang($lang);
        $html = self::head('THENASHARA WiFi', $lang) . '<div class="wrap">' . self::topBar($lang);
        $html .= '<h1>' . self::t('choose', $lang) . '</h1><div class="sub">' . self::t('per_device', $lang) . '</div>';

        $byWindow = ['7' => [], '30' => [], 'u' => []];
        foreach ($plans as $p) {
            if ($p['kind'] === 'unlimited') {
                $byWindow['u'][] = $p;
            } else {
                $byWindow[(string)$p['validity_days']][] = $p;
            }
        }

        $window = $window === '30' ? '30' : '7';
        $html .= '<div class="sect"><h2>' . self::t('hour_packs', $lang) . '</h2><span>'
            . self::t('valid7', $lang) . ' / ' . self::t('valid30', $lang) . '</span></div>';
        $html .= '<div class="tabs">';
        foreach (['7', '30'] as $w) {
            $html .= '<a class="' . ($w === $window ? 'on' : '') . '" href="'
                . self::u('/', ['lang' => $lang, 'valid' => $w]) . '">' . self::t('valid' . $w, $lang) . '</a>';
        }
        $html .= '</div><div class="grid">';
        foreach ($byWindow[$window] as $p) {
            $label = $lang === self::LANG_EN ? $p['label_en'] : $p['label_sw'];
            $html .= '<div class="card"><h3>' . htmlspecialchars($label) . '</h3>'
                . '<div class="price">' . self::money((int)$p['price']) . '<small>TZS</small></div>'
                . '<p>' . ($lang === self::LANG_EN ? 'use within ' . $p['validity_days'] . ' days'
                    : 'tumia ndani ya siku ' . $p['validity_days']) . '</p>'
                . '<a class="btn" href="' . self::u('/buy', ['sku' => $p['sku'], 'lang' => $lang]) . '">'
                . self::t('buy', $lang) . '</a></div>';
        }
        $html .= '</div>';

        $html .= '<div class="sect"><h2>' . self::t('unlimited', $lang) . '</h2><span>1h · 24h · 7d · 30d</span></div><div class="anchors">';
        foreach ($byWindow['u'] as $p) {
            $label = $lang === self::LANG_EN ? $p['label_en'] : $p['label_sw'];
            $html .= '<div class="card anchor"><h3>' . htmlspecialchars($label) . '</h3>'
                . '<div class="price">' . self::money((int)$p['price']) . '<small>TZS</small></div>'
                . '<p>' . self::human((int)round((float)$p['hours'] * 3600)) . ' · '
                . ($lang === self::LANG_EN
                    ? 'valid ' . $p['validity_days'] . ' day' . ((int)$p['validity_days'] > 1 ? 's' : '')
                    : 'siku ' . $p['validity_days']) . '</p>'
                . '<a class="btn" href="' . self::u('/buy', ['sku' => $p['sku'], 'lang' => $lang]) . '">'
                . self::t('buy', $lang) . '</a></div>';
        }
        $html .= '</div>';

        $html .= '<div class="steps"><h2>' . self::t('how', $lang) . '</h2><ol><li>' . self::t('step1', $lang)
            . '</li><li>' . self::t('step2', $lang) . '</li><li>' . self::t('step3', $lang) . '</li></ol>'
            . '<div class="pays"><span class="pay">M-Pesa</span><span class="pay">Mixx by Yas</span>'
            . '<span class="pay">Airtel Money</span><span class="pay">Halopesa</span><span class="pay">TTCL Pesa</span></div></div>'
            . '<div class="foot">' . self::t('footer', $lang) . ' · v0.1 sandbox</div></div></body></html>';
        return $html;
    }

    public static function buy(array $plan, string $lang, string $base, ?string $error = null): string
    {
        $lang = self::lang($lang);
        $label = $lang === self::LANG_EN ? $plan['label_en'] : $plan['label_sw'];
        $html = self::head(self::t('buy', $lang), $lang) . '<div class="wrap">' . self::topBar($lang);
        $html .= '<div class="hero"><div class="small">' . htmlspecialchars($label) . '</div>'
            . '<div class="big">' . self::money((int)$plan['price']) . ' <span class="small">TZS</span></div>'
            . '<div class="small">' . self::human((int)round((float)$plan['hours'] * 3600)) . ' · '
            . ($lang === self::LANG_EN ? 'valid ' . $plan['validity_days'] . ' days' : 'siku ' . $plan['validity_days']) . '</div></div>';
        if ($error) {
            $html .= '<div class="err">' . htmlspecialchars($error) . '</div>';
        }
        $devices = (int)($plan['price']);
        $html .= '<form class="form" method="post" action="' . self::u('/buy') . '">'
            . '<input type="hidden" name="sku" value="' . htmlspecialchars((string)$plan['sku']) . '">'
            . '<input type="hidden" name="lang" value="' . $lang . '">'
            . '<label>' . self::t('phone', $lang) . ' (07xx xxx xxx)</label>'
            . '<input name="phone" inputmode="tel" placeholder="0712 345 678" required>'
            . '<label>' . self::t('mac', $lang) . '</label>'
            . '<input name="mac" placeholder="AA:BB:CC:DD:EE:FF" required>'
            . '<label>' . self::t('devices', $lang) . '</label>'
            . '<select name="devices"><option value="1">1 · ' . self::money($devices) . ' TZS</option>'
            . '<option value="2">2 · ' . self::money(Plans::priceForDevices($devices, 2)) . ' TZS (+30%)</option>'
            . '<option value="3">3 · ' . self::money(Plans::priceForDevices($devices, 3)) . ' TZS (+60%)</option></select>'
            . '<div class="note">' . self::t('per_device', $lang) . '</div>'
            . '<div style="margin-top:12px"><button class="btn" type="submit">' . self::t('pay_now', $lang) . '</button></div>'
            . '</form><div style="margin-top:12px"><a class="btn ghost" href="' . self::u('/', ['lang' => $lang]) . '">'
            . self::t('back', $lang) . '</a></div></div></body></html>';
        return $html;
    }

    public static function pay(array $order, string $lang, string $base): string
    {
        $lang = self::lang($lang);
        $html = self::head(self::t('pin_sent', $lang), $lang) . '<div class="wrap">' . self::topBar($lang);
        $html .= '<div class="hero"><div class="small">' . htmlspecialchars((string)$order['plan_sku']) . '</div>'
            . '<div class="big">' . self::money((int)$order['price']) . ' <span class="small">TZS</span></div>'
            . '<div class="small">' . self::t('ref', $lang) . ' ' . htmlspecialchars((string)$order['ref']) . '</div></div>';
        $html .= '<div class="ok">' . self::t('pin_sent', $lang) . ' — ' . htmlspecialchars((string)$order['phone']) . '</div>';
        $html .= '<div class="note">' . self::t('pin_hint', $lang) . '</div>';
        $html .= '<div class="form">';
        if (self::$sandbox) {
            $html .= '<a class="btn blue" href="' . self::u('/sim/pin', ['ref' => $order['ref'], 'lang' => $lang]) . '">'
                . self::t('sandbox', $lang) . '</a>'
                . '<div class="note">Sandbox only: this posts a signed mock Malipopay callback to the same endpoint the real webhook uses. No money moves.</div>';
        }
        $html .= '<div style="margin-top:10px"><a class="btn ghost" href="'
            . self::u('/status', ['ref' => $order['ref'], 'lang' => $lang]) . '">'
            . ($lang === self::LANG_EN ? 'Refresh status' : 'Angalia hali') . '</a></div></div>';
        return $html . '</div></body></html>';
    }

    public static function online(array $session, int $remaining, string $lang, string $base): string
    {
        $lang = self::lang($lang);
        $html = self::head(self::t('online', $lang), $lang) . '<div class="wrap">' . self::topBar($lang);
        if ($session['status'] === 'expired') {
            $html .= '<div class="hero"><div class="small">' . self::t('expired', $lang) . '</div>'
                . '<div class="big">0h 00m</div><div class="small">' . self::t('ref', $lang) . ' '
                . htmlspecialchars((string)$session['order_ref']) . '</div></div>'
                . '<a class="btn" href="' . self::u('/', ['lang' => $lang]) . '">' . self::t('buy', $lang) . '</a>';
            return $html . '</div></body></html>';
        }
        $html .= '<div class="hero"><div class="small">' . self::t('left', $lang) . '</div>'
            . '<div class="big">' . self::human($remaining) . '</div>'
            . '<div class="small">' . self::t('online', $lang) . ' · ' . htmlspecialchars((string)$session['mac']) . '</div></div>';
        $html .= '<div class="form"><table><tr><th>' . self::t('ref', $lang) . '</th><td>' . htmlspecialchars((string)$session['order_ref']) . '</td></tr>'
            . '<tr><th>' . ($lang === self::LANG_EN ? 'Granted' : 'Imepewa') . '</th><td>' . self::human((int)$session['granted_seconds']) . '</td></tr>'
            . '<tr><th>' . ($lang === self::LANG_EN ? 'Used' : 'Imetumika') . '</th><td>' . self::human((int)$session['connected_seconds']) . '</td></tr>'
            . '<tr><th>' . ($lang === self::LANG_EN ? 'Valid until' : 'Halali hadi') . '</th><td>'
            . date('Y-m-d H:i', (int)$session['hard_expires_at']) . '</td></tr></table></div>';
        $html .= '<div style="margin-top:12px"><a class="btn ghost" href="'
            . self::u('/status', ['ref' => $session['order_ref'], 'lang' => $lang]) . '">'
            . ($lang === self::LANG_EN ? 'Refresh' : 'Sasisha') . '</a></div>';
        return $html . '</div></body></html>';
    }

    public static function admin(array $s, string $lang, string $base, ?string $flash = null): string
    {
        $lang = self::lang($lang);
        $html = self::head('THENASHARA WiFi — Admin (sandbox)', $lang) . '<div class="wrap" style="max-width:900px">'
            . self::topBar($lang);
        $html .= '<h1>Console</h1><div class="sub">Sandbox mode · no live Malipopay credentials · '
            . date('Y-m-d H:i', (int)$s['now']) . '</div>';
        if ($flash) {
            $html .= '<div class="ok">' . htmlspecialchars($flash) . '</div>';
        }
        $html .= '<div class="kpis"><div class="kpi"><b>' . self::money((int)$s['revenue_today']) . '</b><span>Revenue today (TZS)</span></div>'
            . '<div class="kpi"><b>' . self::money((int)$s['revenue_all']) . '</b><span>Revenue all-time</span></div>'
            . '<div class="kpi"><b>' . (int)$s['payments'] . '</b><span>Paid transactions</span></div>'
            . '<div class="kpi"><b>' . (int)$s['online'] . '</b><span>Devices online</span></div>'
            . '<div class="kpi"><b>' . (int)$s['waiting_login'] . '</b><span>Waiting for first login</span></div>'
            . '<div class="kpi"><b>' . (int)$s['pending_orders'] . '</b><span>Pending orders</span></div></div>';

        $html .= '<div class="form"><div class="sect" style="margin:0"><h2>Sweeper</h2>'
            . '<span>every 60 s in production</span></div>';
        if (self::$sandbox) {
            $html .= '<a class="btn blue" href="' . self::u('/sim/sweep', ['lang' => $lang])
                . '">Run 60s sweeper now</a>';
        }
        $html .= '<div class="note">Charges connected time, expires exhausted or out-of-validity sessions, queues router disconnects.</div></div>';

        $html .= '<div class="sect"><h2>Online now</h2><span>' . count($s['online_rows']) . '</span></div>'
            . '<div class="form"><table><tr><th>MAC</th><th>Plan</th><th>Remaining</th><th>Status</th></tr>';
        foreach ($s['online_rows'] as $r) {
            $html .= '<tr><td>' . htmlspecialchars((string)$r['mac']) . '</td><td>' . htmlspecialchars((string)$r['plan_sku'])
                . '</td><td>' . self::human((int)$r['granted_seconds'] - (int)$r['connected_seconds']) . '</td>'
                . '<td><span class="pill on">online</span></td></tr>';
        }
        if (!$s['online_rows']) {
            $html .= '<tr><td colspan="4" class="small">No device is currently online.</td></tr>';
        }
        $html .= '</table></div>';

        $html .= '<div class="sect"><h2>Latest orders</h2><span>' . count($s['orders']) . '</span></div>'
            . '<div class="form"><table><tr><th>Ref</th><th>Plan</th><th>Price</th><th>Status</th></tr>';
        foreach ($s['orders'] as $o) {
            $cls = $o['status'] === 'paid' ? 'on' : ($o['status'] === 'pending' ? 'wait' : 'exp');
            $html .= '<tr><td>' . htmlspecialchars((string)$o['ref']) . '</td><td>' . htmlspecialchars((string)$o['plan_sku'])
                . '</td><td>' . self::money((int)$o['price']) . '</td><td><span class="pill ' . $cls . '">'
                . htmlspecialchars((string)$o['status']) . '</span></td></tr>';
        }
        if (!$s['orders']) {
            $html .= '<tr><td colspan="4" class="small">No orders yet.</td></tr>';
        }
        $html .= '</table></div>';

        $html .= '<div class="sect"><h2>Payment ledger</h2><span>unique(provider, txn)</span></div>'
            . '<div class="form"><table><tr><th>Txn</th><th>Order</th><th>Amount</th><th>Late</th><th>Received</th></tr>';
        foreach ($s['payments_rows'] as $p) {
            $html .= '<tr><td>' . htmlspecialchars((string)$p['provider_txn_id']) . '</td><td>'
                . htmlspecialchars((string)$p['order_ref']) . '</td><td>' . self::money((int)$p['amount'])
                . '</td><td>' . ((int)$p['late'] ? 'yes' : 'no') . '</td><td>'
                . date('H:i:s', (int)$p['received_at']) . '</td></tr>';
        }
        if (!$s['payments_rows']) {
            $html .= '<tr><td colspan="5" class="small">Ledger empty — no payment has been recorded.</td></tr>';
        }
        $html .= '</table></div>';

        $html .= '<div class="sect"><h2>Event log</h2><span>last 25</span></div><div class="form"><table>'
            . '<tr><th>Time</th><th>Kind</th><th>Ref</th><th>Detail</th></tr>';
        foreach ($s['events'] as $e) {
            $html .= '<tr><td>' . date('H:i:s', (int)$e['ts']) . '</td><td>' . htmlspecialchars((string)$e['kind'])
                . '</td><td>' . htmlspecialchars((string)$e['ref']) . '</td><td>' . htmlspecialchars((string)$e['detail']) . '</td></tr>';
        }
        if (!$s['events']) {
            $html .= '<tr><td colspan="4" class="small">No events recorded.</td></tr>';
        }
        $html .= '</table></div>';
        return $html . '</div></body></html>';
    }
}
