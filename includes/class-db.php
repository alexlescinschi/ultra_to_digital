<?php
defined('ABSPATH') || exit;

class UESync_DB {

    public static function table_name($suffix) {
        global $wpdb;
        return $wpdb->prefix . 'ultra_' . $suffix;
    }

    public static function create_tables() {
        global $wpdb;
        $charset = $wpdb->get_charset_collate();

        $log_table = self::table_name('sync_log');
        $sql_log = "CREATE TABLE IF NOT EXISTS {$log_table} (
            id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
            sync_type VARCHAR(20) NOT NULL DEFAULT 'delta',
            status VARCHAR(20) NOT NULL DEFAULT 'running',
            items_processed INT UNSIGNED DEFAULT 0,
            items_created INT UNSIGNED DEFAULT 0,
            items_updated INT UNSIGNED DEFAULT 0,
            items_skipped INT UNSIGNED DEFAULT 0,
            errors TEXT NULL,
            started_at DATETIME NOT NULL,
            finished_at DATETIME NULL,
            duration_ms INT UNSIGNED DEFAULT 0,
            INDEX idx_type (sync_type),
            INDEX idx_status (status),
            INDEX idx_started (started_at)
        ) {$charset};";

        $state_table = self::table_name('sync_state');
        $sql_state = "CREATE TABLE IF NOT EXISTS {$state_table} (
            option_name VARCHAR(100) PRIMARY KEY,
            option_value LONGTEXT NULL
        ) {$charset};";

        require_once ABSPATH . 'wp-admin/includes/upgrade.php';
        dbDelta($sql_log);
        dbDelta($sql_state);
    }

    public static function drop_tables() {
        global $wpdb;
        $wpdb->query('DROP TABLE IF EXISTS ' . self::table_name('sync_log'));
        $wpdb->query('DROP TABLE IF EXISTS ' . self::table_name('sync_state'));
    }

    public static function insert_log($data) {
        global $wpdb;
        $wpdb->insert(self::table_name('sync_log'), $data);
        return $wpdb->insert_id;
    }

    public static function update_log($id, $data) {
        global $wpdb;
        $wpdb->update(self::table_name('sync_log'), $data, ['id' => $id]);
    }

    public static function get_recent_logs($limit = 50) {
        global $wpdb;
        $table = self::table_name('sync_log');
        return $wpdb->get_results(
            $wpdb->prepare("SELECT * FROM {$table} ORDER BY started_at DESC LIMIT %d", $limit),
            ARRAY_A
        );
    }

    public static function cleanup_old_logs($keep = 100) {
        global $wpdb;
        $table = self::table_name('sync_log');
        $wpdb->query(
            $wpdb->prepare(
                "DELETE FROM {$table} WHERE id NOT IN (SELECT id FROM (SELECT id FROM {$table} ORDER BY started_at DESC LIMIT %d) AS t)",
                $keep
            )
        );
    }

    public static function cleanup_old_logs_by_date($days = 30) {
        global $wpdb;
        $table = self::table_name('sync_log');
        $wpdb->query($wpdb->prepare(
            "DELETE FROM {$table} WHERE started_at < DATE_SUB(NOW(), INTERVAL %d DAY)",
            $days
        ));
    }

    public static function cleanup_orphaned_product_meta() {
        global $wpdb;
        $deleted = $wpdb->query(
            "DELETE pm FROM {$wpdb->postmeta} pm " .
            "LEFT JOIN {$wpdb->posts} p ON pm.post_id = p.ID " .
            "WHERE pm.meta_key LIKE '\_ultra\_%' AND p.ID IS NULL"
        );
        return $deleted ?: 0;
    }

    public static function cleanup_wc_lookup_tables() {
        global $wpdb;
        $tables = ['wc_product_meta_lookup', 'wc_product_attributes_lookup'];
        $total = 0;
        foreach ($tables as $table) {
            $full = $wpdb->prefix . $table;
            $total += $wpdb->query("DELETE FROM {$full}");
        }
        return $total;
    }

    public static function cleanup_empty_attribute_taxonomies() {
        global $wpdb;
        $attrs = $wpdb->get_results(
            "SELECT attribute_id, attribute_name FROM {$wpdb->prefix}woocommerce_attribute_taxonomies WHERE attribute_name LIKE 'pa\\_%'"
        );
        $deleted = 0;
        foreach ($attrs as $attr) {
            $tax = wc_attribute_taxonomy_name($attr->attribute_name);
            $count = wp_count_terms(['taxonomy' => $tax, 'hide_empty' => false]);
            if ($count == 0 || is_wp_error($count)) {
                wc_delete_attribute($attr->attribute_id);
                $deleted++;
            }
        }
        return $deleted;
    }

    public static function cleanup_empty_brand_terms() {
        global $wpdb;
        $tax = 'product_brand';
        if (!taxonomy_exists($tax)) {
            return 0;
        }
        $deleted = 0;
        $terms = get_terms(['taxonomy' => $tax, 'hide_empty' => false, 'fields' => 'ids']);
        foreach ($terms as $term_id) {
            $count = get_term($term_id, $tax);
            if ($count && $count->count == 0) {
                wp_delete_term($term_id, $tax);
                $deleted++;
            }
        }
        return $deleted;
    }

    public static function cleanup_orphaned_attachment_ids() {
        global $wpdb;
        return $wpdb->get_col(
            "SELECT ID FROM {$wpdb->posts} WHERE post_type = 'attachment' " .
            "AND post_parent NOT IN (SELECT ID FROM {$wpdb->posts} WHERE post_type IN ('product','product_variation')) " .
            "AND ID IN (SELECT post_id FROM {$wpdb->postmeta} WHERE meta_key = '_ultra_image_url')"
        );
    }

    public static function run_post_sync_cleanup() {
        $results = [
            'orphaned_meta'        => self::cleanup_orphaned_product_meta(),
            'wc_lookup_tables'     => self::cleanup_wc_lookup_tables(),
            'empty_attributes'     => self::cleanup_empty_attribute_taxonomies(),
            'empty_brand_terms'    => self::cleanup_empty_brand_terms(),
            'old_logs'             => self::cleanup_old_logs_by_date(30),
        ];
        self::cleanup_old_logs(100);
        return $results;
    }
}
