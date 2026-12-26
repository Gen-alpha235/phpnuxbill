<?php
/**
 * THENASHARA Home WiFi — module bootstrap.
 * require_once this file, then use HW\Engine, HW\Plans, HW\Malipopay…
 */
require_once __DIR__ . '/Clock.php';
require_once __DIR__ . '/Db.php';
require_once __DIR__ . '/Plans.php';
require_once __DIR__ . '/Malipopay.php';
require_once __DIR__ . '/Engine.php';
require_once __DIR__ . '/View.php';

if (!function_exists('hw_config')) {
    /**
     * Sandbox-first config. Live keys are read from env only, never committed.
     */
    function hw_config(): array
    {
        return [
            'mode' => getenv('MALIPOPAY_MODE') ?: 'sandbox',
            'api_key' => getenv('MALIPOPAY_API_KEY') ?: '',
            'secret' => getenv('MALIPOPAY_SECRET') ?: 'sandbox-secret-do-not-use-in-production',
            'shortcode' => getenv('MALIPOPAY_SHORTCODE') ?: '',
            'base_url' => getenv('MALIPOPAY_BASE_URL') ?: 'https://api.malipopay.com',
            'currency' => 'TZS',
            'settlement_account' => getenv('HW_SETTLEMENT_ACCOUNT') ?: '0152989255000',
            'collection_msisdn' => getenv('HW_COLLECTION_MSISDN') ?: '255746418232',
            'payee_name' => 'Prince Paul Yombo',
        ];
    }

    function hw_engine(?string $sqliteFile = null): \HW\Engine
    {
        $file = $sqliteFile ?? (getenv('HW_DB') ?: __DIR__ . '/../var/homewifi.sqlite');
        $dir = dirname($file);
        if (!is_dir($dir)) {
            mkdir($dir, 0775, true);
        }
        $db = \HW\Db::sqlite($file);
        $db->migrate(__DIR__ . '/../sql/homewifi.sqlite.sql');
        \HW\Plans::seed($db);
        return new \HW\Engine($db, new \HW\Malipopay(hw_config()));
    }
}
