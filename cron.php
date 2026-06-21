<?php
/**
 * Ultra eShop Sync — Cron CLI Entrypoint
 *
 * Delta sync (orar): php -f /cale/ultra-eshop-sync/cron.php
 *
 * Full sync complet (spawneaza bash loop):  php cron.php --full-sync
 * O singura pagina (chemat de bash):        php cron.php --full-sync --offset=0 --limit=100
 */

define('UESYNC_DEBUG_LOG', true);
define('WP_USE_THEMES', false);

if (!defined('STDERR')) {
    define('STDERR', fopen('php://stderr', 'w'));
}

$is_full_sync = in_array('--full-sync', $argv ?? []);
$offset = null;
$limit  = null;

foreach ($argv ?? [] as $arg) {
    if (str_starts_with($arg, '--offset=')) {
        $offset = (int) substr($arg, strlen('--offset='));
    }
    if (str_starts_with($arg, '--limit=')) {
        $limit = (int) substr($arg, strlen('--limit='));
    }
}
$is_page = ($offset !== null && $limit !== null);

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
        require_once $path;
        $loaded = true;
        break;
    }
}

if (!$loaded) {
    fwrite(STDERR, 'Eroare: nu s-a gasit wp-load.php.' . "\n");
    exit(1);
}

if (!class_exists('WooCommerce')) {
    fwrite(STDERR, 'Eroare: WooCommerce nu este activ.' . "\n");
    exit(1);
}

if ($is_page) {
    $mode = 'PAGE offset=' . $offset . ' limit=' . $limit;
} elseif ($is_full_sync) {
    $mode = 'FULL';
} else {
    $mode = 'DELTA';
}
fwrite(STDERR, 'Ultra eShop Sync — ' . $mode . ' job: ' . date('Y-m-d H:i:s') . "\n");

$manager = new UESync_Sync_Manager();

if ($is_page) {
    $result = $manager->run_page_sync($offset, $limit);
    fwrite(STDERR, 'PAGE_RESULT:' . json_encode($result) . "\n");
} elseif ($is_full_sync) {
    $result = $manager->run_full_sync();
    fwrite(STDERR, 'Rezultat: ' . $result['message'] . "\n");
} else {
    $result = $manager->run_scheduled_sync();
    fwrite(STDERR, 'Rezultat: ' . $result['message'] . "\n");
}

exit($result['success'] ? 0 : 1);
