<?php
/**
 * Ultra eShop Sync — Cron CLI Entrypoint
 *
 * Ruleaza sincronizarea incrementala fara a depinde de vizitatori.
 * Comanda cPanel: php -f /cale/wp-content/plugins/ultra-eshop-sync/cron.php
 *
 * Argumente:
 *   --full-sync  Ruleaza sincronizare completa (in loc de delta)
 */

define('UESYNC_DEBUG_LOG', true);
define('WP_USE_THEMES', false);

if (!defined('STDERR')) {
    define('STDERR', fopen('php://stderr', 'w'));
}

$is_full_sync = in_array('--full-sync', $argv ?? []);

$wp_load_paths = [
    __DIR__ . '/../../../wp-load.php',
    __DIR__ . '/../../../../wp-load.php',
    __DIR__ . '/../../wp-load.php',
    dirname(__DIR__, 3) . '/wp-load.php',
    dirname(__DIR__, 4) . '/wp-load.php',
];

$loaded = false;
foreach ($wp_load_paths as $path) {
    if (file_exists($path)) {
        fwrite(STDERR, 'wp-load.php found: ' . $path . "\n");
        require_once $path;
        $loaded = true;
        break;
    }
}

if (!$loaded) {
    fwrite(STDERR, 'Eroare: nu s-a gasit wp-load.php. Verifica structura de directoare.' . "\n");
    exit(1);
}

if (!class_exists('WooCommerce')) {
    fwrite(STDERR, 'Eroare: WooCommerce nu este activ.' . "\n");
    exit(1);
}

$mode  = $is_full_sync ? 'FULL' : 'DELTA';
fwrite(STDERR, 'Ultra eShop Sync — ' . $mode . ' job: ' . date('Y-m-d H:i:s') . "\n");

$manager = new UESync_Sync_Manager();

if ($is_full_sync) {
    $result = $manager->run_full_sync();
} else {
    $result = $manager->run_scheduled_sync();
}

fwrite(STDERR, 'Rezultat: ' . $result['message'] . "\n");

exit($result['success'] ? 0 : 1);
