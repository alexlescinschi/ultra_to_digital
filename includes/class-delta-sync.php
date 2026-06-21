<?php
defined('ABSPATH') || exit;

class UESync_Delta_Sync {

    private $api;
    private $product_sync;
    private $stock_sync;
    private $category_sync;
    private $brand_sync;

    public function __construct(UESync_API $api, UESync_Product_Sync $product_sync, UESync_Stock_Sync $stock_sync, UESync_Category_Sync $category_sync, UESync_Brand_Sync $brand_sync) {
        $this->api           = $api;
        $this->product_sync  = $product_sync;
        $this->stock_sync    = $stock_sync;
        $this->category_sync = $category_sync;
        $this->brand_sync    = $brand_sync;
    }

    public function run() {
        $state = uesync_get_sync_state();
        $since = $state['last_delta_since'];

        if (!$since) {
            $since = $state['last_full_sync'] ?? date('Y-m-d\TH:i:s\Z', strtotime('-24 hours'));
            uesync_update_sync_state(['last_delta_since' => $since]);
        }

        UESync_Logger::info('Starting delta sync', ['since' => $since]);

        $stats = ['products_updated' => 0, 'products_created' => 0, 'quantities_updated' => 0, 'total_changes' => 0];
        $product_codes = [];
        $quantity_codes = [];
        $has_more   = true;
        $iterations = 0;
        $max_iter   = 10;

        while ($has_more && $iterations < $max_iter) {
            $result = $this->api->get_changes($since, null, 500);
            if (!$result['success']) {
                UESync_Logger::error('Delta sync changes fetch failed');
                return $stats;
            }

            $changes   = $result['data']['changes'] ?? [];
            $next_since = $result['data']['next_since'] ?? $since;
            $has_more   = $result['data']['has_more'] ?? false;

            if (empty($changes)) {
                UESync_Logger::info('No changes found');
                break;
            }

            $stats['total_changes'] += count($changes);

            foreach ($changes as $change) {
                $entity      = $change['entity'] ?? '';
                $action      = $change['action'] ?? '';
                $entity_id   = $change['entity_id'] ?? '';

                if (empty($entity_id)) {
                    continue;
                }

                switch ($entity) {
                    case 'product':
                        $product_codes[] = $entity_id;
                        break;
                    case 'quantity':
                        $quantity_codes[] = $entity_id;
                        break;
                    case 'category':
                        $this->handle_category_change($entity_id, $action);
                        break;
                    case 'brand':
                        $this->handle_brand_change($entity_id, $action);
                        break;
                }
            }

            $since   = $next_since;
            $iterations++;
        }

        if ($product_codes) {
            $product_codes = array_unique($product_codes);
            $prod_batches = array_chunk($product_codes, UESYNC_BATCH_SIZE);

            foreach ($prod_batches as $batch) {
                $result = $this->api->get_products_batch($batch);
                if (!$result['success']) {
                    continue;
                }
                foreach ($result['data'] ?? [] as $product_data) {
                    $res = $this->product_sync->sync_single_product($product_data);
                    if ($res === 'created') {
                        $stats['products_created']++;
                    } elseif ($res === 'updated') {
                        $stats['products_updated']++;
                    }
                }
            }
        }

        if ($quantity_codes) {
            $quantity_codes = array_unique(array_diff($quantity_codes, $product_codes));
            if ($quantity_codes) {
                $qty_result = $this->stock_sync->sync_stock_batch_from_changes($quantity_codes);
                $stats['quantities_updated'] = $qty_result['updated'] ?? 0;
            }
        }

        uesync_update_sync_state(['last_delta_since' => $since]);

        UESync_Logger::info('Delta sync done', $stats);
        return $stats;
    }

    private function handle_category_change($uuid, $action) {
        if ($action === 'deleted') {
            $term = get_term_by('slug', sanitize_title($uuid), 'product_cat');
            if ($term && !is_wp_error($term)) {
                wp_delete_term($term->term_id, 'product_cat');
            }
            return;
        }

        $result = $this->api->get_category_detail($uuid);
        if ($result['success'] && !empty($result['data'])) {
            $cat_data = $result['data'];
            $name = uesync_extract_lang($cat_data['name'] ?? [], uesync_get_settings()['language'], $uuid);

            $existing = get_term_by('slug', sanitize_title($uuid), 'product_cat');
            if ($existing) {
                wp_update_term($existing->term_id, 'product_cat', ['name' => $name]);
            } else {
                wp_insert_term($name, 'product_cat', ['slug' => sanitize_title($uuid)]);
            }
        }
    }

    private function handle_brand_change($uuid, $action) {
        $settings = uesync_get_settings();
        if (!$settings['brand_as_attribute']) {
            return;
        }

        $taxonomy = 'product_brand';

        if ($action === 'deleted') {
            $term = get_term_by('slug', sanitize_title($uuid), $taxonomy);
            if ($term && !is_wp_error($term)) {
                wp_delete_term($term->term_id, $taxonomy);
            }
            return;
        }

        $result = $this->api->get_brand_detail($uuid);
        if ($result['success'] && !empty($result['data'])) {
            $name = $result['data']['name'] ?? '';
            if (empty($name)) {
                return;
            }
            $existing = get_term_by('slug', sanitize_title($uuid), $taxonomy);
            if ($existing) {
                wp_update_term($existing->term_id, $taxonomy, ['name' => $name]);
            } else {
                wp_insert_term($name, $taxonomy, ['slug' => sanitize_title($uuid)]);
            }
        }
    }
}
