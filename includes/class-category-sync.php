<?php
defined('ABSPATH') || exit;

class UESync_Category_Sync {

    private $api;
    private $settings;
    private $lang;
    private $hierarchy_map = [];

    public function __construct(UESync_API $api) {
        $this->api      = $api;
        $this->settings = uesync_get_settings();
        $this->lang     = $this->settings['language'];
        $this->hierarchy_map = get_option('uesync_category_hierarchy_map', []);
    }

    public function __destruct() {
        if (!empty($this->hierarchy_map)) {
            update_option('uesync_category_hierarchy_map', $this->hierarchy_map);
        }
    }

    public function sync_all() {
        UESync_Logger::info('Starting category sync');
        $result = $this->api->get_categories();
        if (!$result['success']) {
            UESync_Logger::error('Failed to fetch categories', $result);
            return ['created' => 0, 'updated' => 0];
        }

        $categories = $result['data'] ?? [];
        $stats = ['created' => 0, 'updated' => 0, 'skipped' => 0];

        foreach ($categories as $cat) {
            $cat_data = $this->upsert_category($cat);
            if ($cat_data['created']) {
                $stats['created']++;
            } elseif ($cat_data['updated']) {
                $stats['updated']++;
            } else {
                $stats['skipped']++;
            }
        }

        UESync_Logger::info('Category sync done', $stats);
        return $stats;
    }

    public function sync_hierarchy_from_product($product_data) {
        $cat_info = $product_data['category'] ?? [];
        $hierarchy = $cat_info['hierarchy'] ?? [];

        if (empty($hierarchy)) {
            $uuid = $cat_info['uuid'] ?? '';
            if (!empty($uuid)) {
                $hierarchy = $this->fetch_hierarchy_from_api($uuid);
            }
        }

        if (empty($hierarchy)) {
            return null;
        }

        $parent_id = 0;
        $last_id   = null;

        foreach ($hierarchy as $level_cat) {
            $uuid = $level_cat['uuid'] ?? '';
            $name = uesync_extract_lang($level_cat['name'] ?? [], $this->lang, $uuid);
            $term  = $this->upsert_category_term($name, $uuid, $parent_id);
            $parent_id = $term['term_id'];
            $last_id   = $term['term_id'];
        }

        return $last_id;
    }

    private function fetch_hierarchy_from_api($uuid) {
        if (isset($this->hierarchy_map['_fetched_' . $uuid])) {
            return $this->hierarchy_map['_fetched_' . $uuid];
        }

        $result = $this->api->get_category_detail($uuid);
        if ($result['success'] && !empty($result['data']['hierarchy'])) {
            $this->hierarchy_map['_fetched_' . $uuid] = $result['data']['hierarchy'];
            return $result['data']['hierarchy'];
        }

        $this->hierarchy_map['_fetched_' . $uuid] = [];
        return [];
    }

    public function ensure_category_by_uuid($product_data) {
        $cat_info = $product_data['category'] ?? [];
        if (empty($cat_info['uuid'])) {
            return 0;
        }

        $uuid = $cat_info['uuid'];
        $name = uesync_extract_lang($cat_info['name'] ?? [], $this->lang, $uuid);

        if (isset($this->hierarchy_map[$uuid])) {
            return $this->hierarchy_map[$uuid];
        }

        $cat_id = $this->sync_hierarchy_from_product($product_data);
        if ($cat_id) {
            $this->hierarchy_map[$uuid] = $cat_id;
            return $cat_id;
        }

        $term = $this->upsert_category_term($name, $uuid, 0);
        $this->hierarchy_map[$uuid] = $term['term_id'];
        return $term['term_id'];
    }

    private function upsert_category($cat) {
        $uuid = $cat['uuid'] ?? '';
        $name = uesync_extract_lang($cat['name'] ?? [], $this->lang, $uuid);
        if (empty($name) || empty($uuid)) {
            return ['created' => false, 'updated' => false];
        }

        $existing = get_term_by('slug', sanitize_title($uuid), 'product_cat');
        if ($existing) {
            if ($existing->name !== $name) {
                wp_update_term($existing->term_id, 'product_cat', ['name' => $name]);
                update_term_meta($existing->term_id, '_ultra_category_uuid', $uuid);
                return ['created' => false, 'updated' => true, 'term_id' => $existing->term_id];
            }
            return ['created' => false, 'updated' => false, 'term_id' => $existing->term_id];
        }

        $result = wp_insert_term($name, 'product_cat', [
            'slug' => sanitize_title($uuid),
        ]);

        if (is_wp_error($result)) {
            UESync_Logger::warning('Failed to insert category', ['name' => $name, 'error' => $result->get_error_message()]);
            return ['created' => false, 'updated' => false];
        }

        update_term_meta($result['term_id'], '_ultra_category_uuid', $uuid);
        return ['created' => true, 'updated' => false, 'term_id' => $result['term_id']];
    }

    private function upsert_category_term($name, $uuid, $parent_id) {
        $slug = sanitize_title($uuid);
        $existing = get_term_by('slug', $slug, 'product_cat');

        if ($existing) {
            $args = ['name' => $name];
            if ($parent_id > 0) {
                $args['parent'] = $parent_id;
            }
            wp_update_term($existing->term_id, 'product_cat', $args);
            update_term_meta($existing->term_id, '_ultra_category_uuid', $uuid);
            return ['term_id' => $existing->term_id];
        }

        $args = ['slug' => $slug];
        if ($parent_id > 0) {
            $args['parent'] = $parent_id;
        }

        $result = wp_insert_term($name, 'product_cat', $args);
        if (is_wp_error($result)) {
            UESync_Logger::warning('Failed to insert hierarchy category', ['name' => $name, 'error' => $result->get_error_message()]);
            return ['term_id' => 0];
        }

        update_term_meta($result['term_id'], '_ultra_category_uuid', $uuid);
        return ['term_id' => $result['term_id']];
    }
}
