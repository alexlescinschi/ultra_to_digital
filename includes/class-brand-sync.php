<?php
defined('ABSPATH') || exit;

class UESync_Brand_Sync {

    private $api;
    private $settings;
    private $taxonomy = 'product_brand';

    public function __construct(UESync_API $api) {
        $this->api      = $api;
        $this->settings = uesync_get_settings();
    }

    public function sync_all() {
        if (!$this->settings['brand_as_attribute']) {
            UESync_Logger::info('Brand sync skipped (disabled)');
            return ['created' => 0, 'updated' => 0];
        }

        UESync_Logger::info('Starting brand sync');
        $result = $this->api->get_brands();
        if (!$result['success']) {
            UESync_Logger::error('Failed to fetch brands', $result);
            return ['created' => 0, 'updated' => 0];
        }

        $brands = $result['data'] ?? [];
        $stats = ['created' => 0, 'updated' => 0, 'skipped' => 0];

        foreach ($brands as $brand) {
            $res = $this->upsert_brand_term($brand);
            if ($res['created']) {
                $stats['created']++;
            } elseif ($res['updated']) {
                $stats['updated']++;
            } else {
                $stats['skipped']++;
            }
        }

        UESync_Logger::info('Brand sync done', $stats);
        return $stats;
    }

    public function get_brand_term_id($brand_uuid) {
        $terms = get_terms([
            'taxonomy'   => $this->taxonomy,
            'hide_empty' => false,
            'meta_key'   => '_ultra_brand_uuid',
            'meta_value' => $brand_uuid,
            'number'     => 1,
        ]);

        return is_wp_error($terms) || empty($terms) ? 0 : $terms[0]->term_id;
    }

    public function set_product_brand($product_id, $brand_name, $brand_uuid) {
        if (empty($brand_name)) {
            return;
        }

        $term_result = $this->upsert_brand_term(['name' => $brand_name, 'uuid' => $brand_uuid]);

        if ($term_result['term_id'] > 0) {
            wp_set_object_terms($product_id, [$term_result['term_id']], $this->taxonomy, false);
        }
    }

    private function upsert_brand_term($brand) {
        $uuid = $brand['uuid'] ?? '';
        $name = $brand['name'] ?? '';
        if (empty($name)) {
            return ['created' => false, 'updated' => false, 'term_id' => 0];
        }

        $slug     = sanitize_title($uuid ?: $name);
        $existing = get_term_by('slug', $slug, $this->taxonomy);

        if ($existing && !is_wp_error($existing)) {
            if ($existing->name !== $name) {
                wp_update_term($existing->term_id, $this->taxonomy, ['name' => $name]);
                update_term_meta($existing->term_id, '_ultra_brand_uuid', $uuid);
                return ['created' => false, 'updated' => true, 'term_id' => $existing->term_id];
            }
            return ['created' => false, 'updated' => false, 'term_id' => $existing->term_id];
        }

        $result = wp_insert_term($name, $this->taxonomy, ['slug' => $slug]);
        if (is_wp_error($result)) {
            UESync_Logger::warning('Failed to insert brand term', ['name' => $name, 'error' => $result->get_error_message()]);
            return ['created' => false, 'updated' => false, 'term_id' => 0];
        }

        update_term_meta($result['term_id'], '_ultra_brand_uuid', $uuid);
        return ['created' => true, 'updated' => false, 'term_id' => $result['term_id']];
    }
}
