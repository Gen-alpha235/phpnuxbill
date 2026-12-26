<?php
/**
 * THENASHARA Home WiFi — plan catalog.
 *
 * Two families × six hour packs + four "unlimited" anchors. Prices are TZS
 * and are the launch prices fixed in WiFi-Home-Plan.md (do not drift).
 *
 *   hours packs : sku h7-1h .. h7-8h  (7-day validity)
 *                 sku h30-1h .. h30-8h (30-day validity)
 *   anchors     : u1h (1h = 700), u1d (24h = 2000), u7d (168h = 9000), u30d (720h = 25000)
 *
 * "Unlimited" arrows are a commercial label on a time plan with no data cap.
 * The engine treats every plan the same: granted seconds + validity window.
 */

namespace HW;

class Plans
{
    public const EXTRA_DEVICE_RATE = 0.30; // +30% per additional device

    /** @return array<string,array<string,mixed>> */
    public static function catalog(): array
    {
        $out = [];
        $hourRows7 = [1 => 700, 2 => 1200, 3 => 1650, 4 => 2000, 6 => 2700, 8 => 3200];
        $hourRows30 = [1 => 800, 2 => 1400, 3 => 1950, 4 => 2400, 6 => 3300, 8 => 4000];

        $sort = 10;
        foreach ($hourRows7 as $h => $price) {
            $sku = 'h7-' . $h . 'h';
            $out[$sku] = [
                'sku' => $sku,
                'kind' => 'hours',
                'hours' => (float)$h,
                'validity_days' => 7,
                'price' => $price,
                'label_en' => $h . ' hour' . ($h > 1 ? 's' : '') . ' · valid 7 days',
                'label_sw' => 'Saa ' . $h . ' · siku 7',
                'sort' => $sort++,
                'enabled' => 1,
            ];
        }
        $sort = 30;
        foreach ($hourRows30 as $h => $price) {
            $sku = 'h30-' . $h . 'h';
            $out[$sku] = [
                'sku' => $sku,
                'kind' => 'hours',
                'hours' => (float)$h,
                'validity_days' => 30,
                'price' => $price,
                'label_en' => $h . ' hour' . ($h > 1 ? 's' : '') . ' · valid 30 days',
                'label_sw' => 'Saa ' . $h . ' · siku 30',
                'sort' => $sort++,
                'enabled' => 1,
            ];
        }

        $anchors = [
            ['sku' => 'u1h', 'hours' => 1, 'validity_days' => 7, 'price' => 700,
             'label_en' => '1 hour unlimited', 'label_sw' => 'Saa 1 bila kikomo'],
            ['sku' => 'u1d', 'hours' => 24, 'validity_days' => 1, 'price' => 2000,
             'label_en' => 'Full day unlimited', 'label_sw' => 'Siku nzima bila kikomo'],
            ['sku' => 'u7d', 'hours' => 168, 'validity_days' => 7, 'price' => 9000,
             'label_en' => '7 days unlimited', 'label_sw' => 'Siku 7 bila kikomo'],
            ['sku' => 'u30d', 'hours' => 720, 'validity_days' => 30, 'price' => 25000,
             'label_en' => '30 days unlimited', 'label_sw' => 'Siku 30 bila kikomo'],
        ];
        $sort = 50;
        foreach ($anchors as $a) {
            $out[$a['sku']] = $a + [
                'kind' => 'unlimited',
                'sort' => $sort++,
                'enabled' => 1,
            ];
        }

        uasort($out, fn($a, $b) => $a['sort'] <=> $b['sort']);
        return $out;
    }

    public static function seed(Db $db): int
    {
        $n = 0;
        foreach (self::catalog() as $p) {
            $existing = $db->one('SELECT sku FROM hw_plans WHERE sku = ?', [$p['sku']]);
            if ($existing) {
                continue;
            }
            $db->insert('hw_plans', $p);
            $n++;
        }
        return $n;
    }

    /** @return array<string,mixed>|null */
    public static function find(Db $db, string $sku): ?array
    {
        $row = $db->one('SELECT * FROM hw_plans WHERE sku = ? AND enabled = 1', [$sku]);
        if (!$row) {
            // fall back to the in-code catalog so the engine also works pre-seed
            $cat = self::catalog();
            return $cat[$sku] ?? null;
        }
        return $row;
    }

    /** @return array<int,array<string,mixed>> */
    public static function all(Db $db): array
    {
        $rows = $db->all('SELECT * FROM hw_plans WHERE enabled = 1 ORDER BY sort ASC');
        if (!$rows) {
            $rows = array_values(self::catalog());
        }
        return $rows;
    }

    /** Price for N devices: base + 30% of base per extra device (rounded up). */
    public static function priceForDevices(int $basePrice, int $devices): int
    {
        $extra = max(0, $devices - 1);
        if ($extra === 0) {
            return $basePrice;
        }
        $surcharge = (int)ceil($basePrice * self::EXTRA_DEVICE_RATE);
        return $basePrice + $surcharge * $extra;
    }
}
