<?php
/**
 * THENASHARA Home WiFi — Malipopay adapter.
 *
 * Two responsibilities only:
 *   1. ask Malipopay to push a USSD/STK prompt to the buyer's phone (collect);
 *   2. verify the webhook signature and normalise the payload.
 *
 * Everything financial (idempotency, amount equality, activation) lives in
 * Engine::handleWebhook(), so the adapter can be swapped for Selcom later
 * without touching the money rules.
 *
 * Signature contract (documented for the merchant onboarding):
 *   X-Malipopay-Signature: hex( HMAC_SHA256( raw_request_body, api_secret ) )
 *
 * No live credentials in this repo. Without them the adapter refuses to call
 * the network and runs in sandbox mode: it mints a provider transaction id
 * locally and never leaves the machine.
 */

namespace HW;

class Malipopay
{
    public const SIG_HEADER = 'X-Malipopay-Signature';

    private array $cfg;
    /** @var callable|null */
    private $http;

    public function __construct(array $cfg, ?callable $http = null)
    {
        $this->cfg = $cfg + [
            'base_url' => 'https://api.malipopay.com',
            'api_key' => '',
            'secret' => '',
            'shortcode' => '',
            'mode' => 'sandbox', // sandbox | live
            'currency' => 'TZS',
        ];
        $this->http = $http;
    }

    public function mode(): string
    {
        return $this->cfg['mode'];
    }

    public function hasCredentials(): bool
    {
        return $this->cfg['api_key'] !== '' && $this->cfg['secret'] !== '';
    }

    /** 07xxxxxxxx / 7xxxxxxxx / 2557xxxxxxxx → 2557xxxxxxxx */
    public static function normaliseMsisdn(string $raw): ?string
    {
        $d = preg_replace('/\D+/', '', $raw);
        if ($d === null || $d === '') {
            return null;
        }
        if (str_starts_with($d, '255')) {
            $d = substr($d, 3);
        }
        if (str_starts_with($d, '0')) {
            $d = substr($d, 1);
        }
        if (strlen($d) !== 9) {
            return null;
        }
        return '255' . $d;
    }

    /**
     * Start a collect (STK push) for one order.
     *
     * @return array{ok:bool,txn_id:string|null,mode:string,message:string,raw:mixed}
     */
    public function collect(string $orderRef, int $amount, string $msisdn, string $description = ''): array
    {
        $phone = self::normaliseMsisdn($msisdn);
        if ($phone === null) {
            return ['ok' => false, 'txn_id' => null, 'mode' => $this->mode(),
                    'message' => 'invalid phone number', 'raw' => null];
        }
        if ($amount <= 0) {
            return ['ok' => false, 'txn_id' => null, 'mode' => $this->mode(),
                    'message' => 'invalid amount', 'raw' => null];
        }

        $body = [
            'reference' => $orderRef,
            'amount' => $amount,
            'currency' => $this->cfg['currency'],
            'msisdn' => $phone,
            'shortcode' => $this->cfg['shortcode'],
            'description' => $description !== '' ? $description : 'THENASHARA WiFi',
        ];

        if (!$this->hasCredentials() || $this->cfg['mode'] !== 'live') {
            // Sandbox: mint a local id, do not touch the network.
            $txn = 'MP-SBX-' . strtoupper(bin2hex(random_bytes(6)));
            return [
                'ok' => true,
                'txn_id' => $txn,
                'mode' => 'sandbox',
                'message' => 'sandbox prompt queued (no network call, no money moved)',
                'raw' => $body + ['provider_txn_id' => $txn],
            ];
        }

        $json = json_encode($body, JSON_UNESCAPED_SLASHES);
        $signature = hash_hmac('sha256', $json, $this->cfg['secret']);
        $call = $this->http ?? 'HW\Malipopay::curlPost';
        $res = $call(
            rtrim($this->cfg['base_url'], '/') . '/v1/collect',
            $json,
            [
                'Authorization: Bearer ' . $this->cfg['api_key'],
                'Content-Type: application/json',
                'X-Malipopay-Signature: ' . $signature,
            ]
        );

        $decoded = json_decode((string)($res['body'] ?? ''), true);
        $txn = $decoded['provider_txn_id'] ?? ($decoded['data']['provider_txn_id'] ?? null);
        $ok = ($res['status'] ?? 0) >= 200 && ($res['status'] ?? 0) < 300 && $txn !== null;
        return [
            'ok' => $ok,
            'txn_id' => $txn,
            'mode' => 'live',
            'message' => $ok ? 'prompt sent' : ('collect failed: HTTP ' . ($res['status'] ?? 0)),
            'raw' => $decoded,
        ];
    }

    public static function curlPost(string $url, string $body, array $headers): array
    {
        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_POST => true,
            CURLOPT_POSTFIELDS => $body,
            CURLOPT_HTTPHEADER => $headers,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT => 20,
        ]);
        $out = curl_exec($ch);
        $status = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);
        return ['status' => $status, 'body' => $out === false ? '' : $out];
    }

    public function sign(string $rawBody): string
    {
        return hash_hmac('sha256', $rawBody, (string)$this->cfg['secret']);
    }

    public function verifySignature(string $rawBody, ?string $signature): bool
    {
        if ($signature === null || $signature === '' || $this->cfg['secret'] === '') {
            return false;
        }
        return hash_equals($this->sign($rawBody), strtolower(trim($signature)));
    }

    /**
     * Verify + normalise a webhook.
     *
     * @return array{ok:bool,error:string|null,data:array<string,mixed>}
     */
    public function parseWebhook(string $rawBody, array $headers): array
    {
        $sig = null;
        foreach ($headers as $k => $v) {
            if (strcasecmp($k, self::SIG_HEADER) === 0) {
                $sig = is_array($v) ? ($v[0] ?? null) : $v;
            }
        }
        if (!$this->verifySignature($rawBody, $sig)) {
            return ['ok' => false, 'error' => 'bad_signature', 'data' => []];
        }
        $j = json_decode($rawBody, true);
        if (!is_array($j)) {
            return ['ok' => false, 'error' => 'bad_json', 'data' => []];
        }
        $data = $j['data'] ?? $j;
        $req = ['order_ref', 'provider_txn_id', 'amount'];
        foreach ($req as $f) {
            if (!isset($data[$f])) {
                return ['ok' => false, 'error' => 'missing_' . $f, 'data' => $data];
            }
        }
        $status = strtolower((string)($data['status'] ?? 'success'));
        if (!in_array($status, ['success', 'paid', 'completed'], true)) {
            return ['ok' => false, 'error' => 'not_success:' . $status, 'data' => $data];
        }
        return [
            'ok' => true,
            'error' => null,
            'data' => [
                'order_ref' => (string)$data['order_ref'],
                'provider_txn_id' => (string)$data['provider_txn_id'],
                'amount' => (int)$data['amount'],
                'currency' => (string)($data['currency'] ?? 'TZS'),
                'msisdn' => (string)($data['msisdn'] ?? ''),
            ],
        ];
    }

    public function config(): array
    {
        return $this->cfg;
    }
}
