<?php
/**
 * Plugin Name: Ultra eShop Sync
 * Description: Sincronizare automata catalog produse din API-ul Ultra eShop (eshop.ultra.md) in WooCommerce — stocuri, imagini, specificatii ca atribute, pret recomandat lei, categorii ierarhice.
 * Version:     1.0.0
 * Author:      Digital Way Store
 * Requires Plugins: woocommerce
 * Text Domain: ultra-eshop-sync
 * Domain Path: /languages
 */

defined('ABSPATH') || exit;

define('UESYNC_VERSION', '1.0.0');
define('UESYNC_PATH', plugin_dir_path(__FILE__));
define('UESYNC_URL', plugin_dir_url(__FILE__));
define('UESYNC_LOCK_FILE', WP_CONTENT_DIR . '/.ultra_sync.lock');
define('UESYNC_API_BASE', 'https://eshop.ultra.md');
define('UESYNC_MAX_DAILY_REQUESTS', 800);
define('UESYNC_PRODUCTS_PER_PAGE', 100);
define('UESYNC_BATCH_SIZE', 100);

require_once UESYNC_PATH . 'includes/helpers.php';
require_once UESYNC_PATH . 'includes/class-db.php';
require_once UESYNC_PATH . 'includes/class-logger.php';
require_once UESYNC_PATH . 'includes/class-ultra-api.php';
require_once UESYNC_PATH . 'includes/class-settings.php';
require_once UESYNC_PATH . 'includes/class-category-sync.php';
require_once UESYNC_PATH . 'includes/class-brand-sync.php';
require_once UESYNC_PATH . 'includes/class-attribute-sync.php';
require_once UESYNC_PATH . 'includes/class-image-sync.php';
require_once UESYNC_PATH . 'includes/class-price-sync.php';
require_once UESYNC_PATH . 'includes/class-product-sync.php';
require_once UESYNC_PATH . 'includes/class-stock-sync.php';
require_once UESYNC_PATH . 'includes/class-delta-sync.php';
require_once UESYNC_PATH . 'includes/class-sync-manager.php';

function uesync_init() {
    load_plugin_textdomain('ultra-eshop-sync', false, dirname(plugin_basename(__FILE__)) . '/languages');
}
add_action('init', 'uesync_init');

register_activation_hook(__FILE__, 'uesync_activate');
function uesync_activate() {
    UESync_DB::create_tables();
}

register_deactivation_hook(__FILE__, 'uesync_deactivate');
function uesync_deactivate() {
    if (file_exists(UESYNC_LOCK_FILE)) {
        unlink(UESYNC_LOCK_FILE);
    }
}

register_uninstall_hook(__FILE__, 'uesync_uninstall');
function uesync_uninstall() {
    UESync_DB::drop_tables();
    delete_option('uesync_settings');
    delete_option('uesync_sync_state');
}
