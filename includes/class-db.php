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
}
