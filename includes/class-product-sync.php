<?php
defined('ABSPATH') || exit;

class UESync_Product_Sync {

    private $api;
    private $settings;
    private $lang;
    private $category_sync;
    private $brand_sync;
    private $attribute_sync;
    private $image_sync;
    private $price_sync;
    private $stock_sync;

    public function __construct(UESync_API $api, UESync_Category_Sync $category_sync, UESync_Brand_Sync $brand_sync) {
        $this->api            = $api;
        $this->settings       = uesync_get_settings();
        $this->lang           = $this->settings['language'];
        $this->category_sync  = $category_sync;
        $this->brand_sync     = $brand_sync;
        $this->attribute_sync = new UESync_Attribute_Sync();
        $this->image_sync     = new UESync_Image_Sync();
        $this->price_sync     = new UESync_Price_Sync();
        $this->stock_sync     = new UESync_Stock_Sync($api);
    }

    public function sync_all_paginated($resume_offset = 0) {
        UESync_Logger::info('Starting full product sync', ['offset' => $resume_offset]);

        $limit  = UESYNC_PRODUCTS_PER_PAGE;
        $offset = $resume_offset;
        $stats  = ['processed' => 0, 'created' => 0, 'updated' => 0, 'skipped' => 0];

        do {
            $params = ['limit' => $limit, 'offset' => $offset];
            if ($this->settings['only_in_stock']) {
                $params['in_stock'] = 'true';
            }
            $result = $this->api->get_products($params);

            if (!$result['success']) {
                UESync_Logger::error('Product page fetch failed', ['offset' => $offset]);
                break;
            }

            $products = $result['data'] ?? [];
            if (empty($products)) {
                break;
            }

            foreach ($products as $index => $product_data) {
                $res = $this->sync_single_product($product_data);
                $stats['processed']++;
                if ($res === 'created') {
                    $stats['created']++;
                } elseif ($res === 'updated') {
                    $stats['updated']++;
                } else {
                    $stats['skipped']++;
                }

                if ($index > 0 && $index % 50 === 0) {
                    wp_cache_flush();
                    if (function_exists('gc_collect_cycles')) {
                        gc_collect_cycles();
                    }
                }
            }

            $offset += $limit;
            uesync_update_sync_state(['full_sync_offset' => $offset]);

            $remaining = uesync_remaining_requests();
            if ($remaining < $limit + 20) {
                UESync_Logger::warning('Pausing full sync, running low on requests', ['remaining' => $remaining, 'offset' => $offset]);
                uesync_update_sync_state([
                    'full_sync_offset'   => $offset,
                    'full_sync_complete' => false,
                ]);
                return $stats;
            }
        } while (count($products) === $limit);

        uesync_update_sync_state([
            'full_sync_offset'   => 0,
            'full_sync_complete' => true,
            'last_full_sync'     => current_time('mysql'),
        ]);

        UESync_Logger::info('Full product sync done', $stats);
        return $stats;
    }

    public function sync_one_page($offset, $limit) {
        UESync_Logger::info('Page sync', ['offset' => $offset, 'limit' => $limit]);

        $params = ['limit' => $limit, 'offset' => $offset];
        if ($this->settings['only_in_stock']) {
            $params['in_stock'] = 'true';
        }
        $result = $this->api->get_products($params);

        if (!$result['success']) {
            UESync_Logger::error('Page fetch failed', ['offset' => $offset]);
            return ['success' => false, 'completed' => false, 'next_offset' => $offset, 'processed' => 0, 'message' => 'API error'];
        }

        $products = $result['data'] ?? [];

        if (empty($products)) {
            UESync_Logger::info('No more products, sync complete');
            uesync_update_sync_state([
                'full_sync_complete' => true,
                'last_full_sync'     => current_time('mysql'),
            ]);
            return ['success' => true, 'completed' => true, 'next_offset' => $offset, 'processed' => 0, 'message' => 'No more products'];
        }

        $processed = 0;
        foreach ($products as $index => $product_data) {
            $res = $this->sync_single_product($product_data);
            if ($res !== 'skipped') {
                $processed++;
            }

            if ($index > 0 && $index % 50 === 0) {
                wp_cache_flush();
                if (function_exists('gc_collect_cycles')) {
                    gc_collect_cycles();
                }
            }
        }

        $page_complete = count($products) < $limit;
        $next_offset = $offset + $limit;

        if ($page_complete) {
            uesync_update_sync_state([
                'full_sync_complete' => true,
                'last_full_sync'     => current_time('mysql'),
            ]);
        }

        UESync_Logger::info('Page done', ['processed' => $processed, 'complete' => $page_complete]);

        return [
            'success'     => true,
            'completed'   => $page_complete,
            'next_offset' => $next_offset,
            'processed'   => $processed,
            'message'     => $page_complete ? 'Sync terminat' : 'Pagina procesata',
        ];
    }

    public function sync_single_product($product_data) {
        $ultra_code = $product_data['ultra_code'] ?? '';
        $ultra_uuid = $product_data['ultra_uuid'] ?? '';

        if (empty($ultra_code)) {
            UESync_Logger::debug('Skipping product without ultra_code');
            return 'skipped';
        }

        if ($this->settings['only_in_stock'] && ($product_data['quantity'] ?? 0) <= 0) {
            return 'skipped';
        }

        $existing_id = $this->find_product($ultra_code);
        $is_new      = !$existing_id;

        $product_id = $this->create_or_update_product($product_data, $existing_id);
        if (!$product_id) {
            return 'skipped';
        }

        $product = wc_get_product($product_id);
        if (!$product) {
            return 'skipped';
        }

        $lang   = $this->lang;
        $name   = uesync_extract_lang($product_data['product_name'] ?? '', $lang, $ultra_code);
        $desc   = $product_data['description_by_language'][$this->language_map()] ?? ($product_data['description'] ?? '');
        $brand_data = $product_data['brand'] ?? null;
        $brand      = is_array($brand_data) ? ($brand_data['name'] ?? '') : (string) ($brand_data ?? '');
        $brand_uuid = is_array($brand_data) ? ($brand_data['uuid'] ?? '') : '';

        $product->set_name(wp_strip_all_tags($name));
        $product->set_description($desc);
        $product->set_sku($ultra_code);

        $this->price_sync->set_product_prices($product, $product_data);

        $cat_id = $this->category_sync->ensure_category_by_uuid($product_data);
        if ($cat_id) {
            $product->set_category_ids([$cat_id]);
        }

        $product->set_manage_stock(true);
        $quantity = (int) ($product_data['quantity'] ?? 0);
        $product->set_stock_quantity($quantity);
        $product->set_stock_status($quantity > 0 ? 'instock' : 'outofstock');

        if ($quantity <= 0 && $this->settings['out_of_stock_status'] !== 'publish' && !$is_new) {
            $product->set_status($this->settings['out_of_stock_status']);
        } elseif ($is_new && $quantity <= 0) {
            $product->set_status($this->settings['out_of_stock_status']);
        } else {
            $product->set_status('publish');
        }

        $product->update_meta_data('_ultra_uuid', $ultra_uuid);
        $product->update_meta_data('_ultra_code', $ultra_code);
        $product->update_meta_data('_ultra_synced_at', current_time('mysql'));

        if ($this->settings['brand_as_attribute'] && !empty($brand)) {
            $product->update_meta_data('_ultra_brand_pending', wp_json_encode(['name' => $brand, 'uuid' => $brand_uuid]));
        }

        $product->save();

        $this->attribute_sync->sync_product_attributes(
            $product_id,
            $product_data['property_groups'] ?? []
        );

        if ($this->settings['brand_as_attribute'] && !empty($brand)) {
            $this->brand_sync->set_product_brand($product_id, $brand, $brand_uuid);
        }

        $this->image_sync->sync_product_images(
            $product_id,
            $product_data['image_urls'] ?? [],
            $quantity
        );

        $this->stock_sync->sync_stock_for_product($product_id, $ultra_code, $quantity);

        delete_transient('wc_products_onsale');
        wp_cache_delete($product_id, 'posts');

        return $is_new ? 'created' : 'updated';
    }

    public function update_product_from_change($product_data) {
        $ultra_code = $product_data['ultra_code'] ?? '';
        $product_id = $this->find_product($ultra_code);

        if (!$product_id) {
            UESync_Logger::debug('Product not found for delta update, creating', ['code' => $ultra_code]);
            return $this->sync_single_product($product_data) === 'created';
        }

        $result = $this->sync_single_product($product_data);
        return $result !== 'skipped';
    }

    public function sync_products_batch($codes) {
        if (empty($codes)) {
            return ['created' => 0, 'updated' => 0, 'skipped' => 0];
        }

        $stats = ['created' => 0, 'updated' => 0, 'skipped' => 0];
        $batches = array_chunk($codes, UESYNC_BATCH_SIZE);

        foreach ($batches as $batch) {
            $result = $this->api->get_products_batch($batch);
            if (!$result['success']) {
                continue;
            }

            foreach ($result['data'] ?? [] as $product_data) {
                $res = $this->sync_single_product($product_data);
                $stats[$res]++;
            }
        }

        return $stats;
    }

    private function find_product($ultra_code) {
        $id = uesync_get_product_by_ultra_code($ultra_code);
        if ($id) {
            return $id;
        }

        $id = uesync_get_product_by_sku($ultra_code);
        if ($id) {
            update_post_meta($id, '_ultra_code', $ultra_code);
            return $id;
        }

        return 0;
    }

    private function create_or_update_product($product_data, $existing_id) {
        if ($existing_id) {
            return $existing_id;
        }

        $lang = $this->lang;
        $name = uesync_extract_lang($product_data['product_name'] ?? '', $lang, $product_data['ultra_code'] ?? '');
        $code = $product_data['ultra_code'] ?? '';

        $post_data = [
            'post_type'    => 'product',
            'post_title'   => wp_strip_all_tags($name),
            'post_status'  => 'draft',
            'post_content' => '',
        ];

        $post_id = wp_insert_post($post_data);
        if (is_wp_error($post_id) || !$post_id) {
            UESync_Logger::error('Failed to create product', ['code' => $code]);
            return 0;
        }

        update_post_meta($post_id, '_ultra_code', $code);
        update_post_meta($post_id, '_ultra_uuid', $product_data['ultra_uuid'] ?? '');

        wp_set_object_terms($post_id, 'simple', 'product_type');

        return $post_id;
    }

    private function language_map() {
        $map = [
            'ro' => 'romanian',
            'ru' => 'russian',
            'en' => 'english',
        ];
        return $map[$this->lang] ?? 'romanian';
    }
}
