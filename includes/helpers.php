<?php
defined('ABSPATH') || exit;

function uesync_decode_maybe($data) {
    if (is_string($data) && $data !== '' && ($data[0] === '{' || $data[0] === '[')) {
        $decoded = json_decode($data, true);
        if (json_last_error() === JSON_ERROR_NONE && is_array($decoded)) {
            return $decoded;
        }
    }
    return $data;
}

function uesync_extract_ro($data, $default = '') {
    $data = uesync_decode_maybe($data);
    if (is_array($data)) {
        return $data['ro'] ?? ($data['ru'] ?? ($data['en'] ?? $default));
    }
    if ($data === '' || $data === null || $data === false) {
        return $default;
    }
    return (string) $data;
}

function uesync_extract_lang($data, $lang, $default = '') {
    $data = uesync_decode_maybe($data);
    if (is_array($data)) {
        return $data[$lang] ?? uesync_extract_ro($data, $default);
    }
    if ($data === '' || $data === null || $data === false) {
        return $default;
    }
    return (string) $data;
}

function uesync_get_settings() {
    $defaults = [
        'api_email'        => '',
        'api_password'     => '',
        'api_base_url'     => UESYNC_API_BASE,
        'language'         => 'ro',
        'import_images'    => 'stock_positive',
        'image_max_count'  => 10,
        'image_as_featured'=> 'first',
        'price_type'       => 'fixed_price',
        'attributes_mode'  => 'global',
        'out_of_stock_status' => 'draft',
        'brand_as_attribute' => '1',
        'only_in_stock'     => '1',
        'log_level'        => 'info',
        'daily_request_limit' => UESYNC_MAX_DAILY_REQUESTS,
    ];
    $saved = get_option('uesync_settings', []);
    $settings = wp_parse_args($saved, $defaults);
    $settings['brand_as_attribute'] = !empty($settings['brand_as_attribute']);
    $settings['only_in_stock']     = !empty($settings['only_in_stock']);
    return $settings;
}

function uesync_get_sync_state() {
    $defaults = [
        'last_full_sync'    => null,
        'last_delta_since'  => null,
        'last_stock_sync'   => null,
        'last_price_sync'   => null,
        'full_sync_offset'  => 0,
        'full_sync_complete'=> false,
        'request_count_today' => 0,
        'request_day'       => date('Y-m-d'),
    ];
    $saved = get_option('uesync_sync_state', []);
    return wp_parse_args($saved, $defaults);
}

function uesync_update_sync_state($data) {
    $state = uesync_get_sync_state();
    $merged = array_merge($state, $data);
    update_option('uesync_sync_state', $merged);
    return $merged;
}

function uesync_reset_daily_count() {
    $state = uesync_get_sync_state();
    $today = date('Y-m-d');
    if ($state['request_day'] !== $today) {
        $state['request_count_today'] = 0;
        $state['request_day'] = $today;
        update_option('uesync_sync_state', $state);
    }
}

function uesync_increment_request_count($count = 1) {
    $state = uesync_get_sync_state();
    $state['request_count_today'] += $count;
    update_option('uesync_sync_state', $state);
}

function uesync_remaining_requests() {
    $settings = uesync_get_settings();
    $state = uesync_get_sync_state();
    $limit = (int) $settings['daily_request_limit'];
    return max(0, $limit - $state['request_count_today']);
}

function uesync_get_lock() {
    if (file_exists(UESYNC_LOCK_FILE)) {
        $pid = (int) file_get_contents(UESYNC_LOCK_FILE);
        if ($pid > 0 && uesync_pid_alive($pid)) {
            return false;
        }
        unlink(UESYNC_LOCK_FILE);
    }
    file_put_contents(UESYNC_LOCK_FILE, getmypid());
    return true;
}

function uesync_is_locked() {
    if (!file_exists(UESYNC_LOCK_FILE)) {
        return false;
    }
    $pid = (int) file_get_contents(UESYNC_LOCK_FILE);
    if ($pid <= 0) {
        unlink(UESYNC_LOCK_FILE);
        return false;
    }
    if (!uesync_pid_alive($pid)) {
        unlink(UESYNC_LOCK_FILE);
        return false;
    }
    return true;
}

function uesync_pid_alive($pid) {
    if (function_exists('posix_kill')) {
        return posix_kill($pid, 0);
    }
    $result = shell_exec(sprintf('kill -0 %d 2>/dev/null && echo 1 || echo 0', (int) $pid));
    return trim($result) === '1';
}

function uesync_release_lock() {
    if (file_exists(UESYNC_LOCK_FILE)) {
        $pid = (int) file_get_contents(UESYNC_LOCK_FILE);
        if ($pid === getmypid()) {
            unlink(UESYNC_LOCK_FILE);
        }
    }
}

function uesync_get_product_by_ultra_code($ultra_code) {
    $args = [
        'post_type'      => 'product',
        'post_status'    => 'any',
        'posts_per_page' => 1,
        'meta_query'     => [
            [
                'key'   => '_ultra_code',
                'value' => $ultra_code,
            ],
        ],
        'fields' => 'ids',
    ];
    $ids = get_posts($args);
    return $ids ? $ids[0] : 0;
}

function uesync_get_product_by_sku($sku) {
    $id = wc_get_product_id_by_sku($sku);
    return $id ?: 0;
}

function uesync_get_php_binary() {
    if (defined('PHP_BINARY') && is_executable(PHP_BINARY) && stripos(PHP_BINARY, 'php') !== false) {
        return PHP_BINARY;
    }
    $common = ['/usr/local/bin/php', '/usr/bin/php', '/usr/bin/php82', '/usr/bin/php8.2', '/opt/cpanel/ea-php82/root/usr/bin/php'];
    foreach ($common as $path) {
        if (is_executable($path)) {
            return $path;
        }
    }
    $shell = shell_exec('which php 2>/dev/null');
    if ($shell) {
        $shell = trim($shell);
        if (is_executable($shell)) {
            return $shell;
        }
    }
    return '';
}
