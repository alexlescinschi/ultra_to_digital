<?php
defined('ABSPATH') || exit;

class UESync_Stock_Sync {

    private $api;

    public function __construct(UESync_API $api) {
        $this->api = $api;
    }

    public function sync_stock_for_product($product_id, $ultra_code, $quantity) {
        $product = wc_get_product($product_id);
        if (!$product) {
            return;
        }

        $settings = uesync_get_settings();
        $qty = (int) $quantity;
        $old_qty = (int) $product->get_stock_quantity();

        if ($old_qty !== $qty) {
            update_post_meta($product_id, '_ultra_quantity', $qty);
            update_post_meta($product_id, '_ultra_quantity_updated', current_time('mysql'));

            if ($qty > 0) {
                $product->set_stock_quantity($qty);
                $product->set_stock_status('instock');
                if ($product->get_status() === 'draft' && $settings['out_of_stock_status'] === 'draft') {
                    wp_update_post(['ID' => $product_id, 'post_status' => 'publish']);
                }
            } else {
                $product->set_stock_quantity(0);
                $product->set_stock_status('outofstock');
                if ($settings['out_of_stock_status'] !== 'publish') {
                    wp_update_post(['ID' => $product_id, 'post_status' => $settings['out_of_stock_status']]);
                }
            }

            $product->save();
            UESync_Logger::debug('Stock updated', ['code' => $ultra_code, 'old' => $old_qty, 'new' => $qty]);
        }
    }

    public function sync_all_quantities() {
        UESync_Logger::info('Starting bulk stock sync');

        $result = $this->api->get_quantities();
        if (!$result['success']) {
            UESync_Logger::error('Failed to fetch quantities');
            return ['updated' => 0, 'skipped' => 0];
        }

        $quantities = $result['data'] ?? [];
        if (empty($quantities)) {
            return ['updated' => 0, 'skipped' => 0];
        }

        $codes = array_column($quantities, 'ultra_code');
        $batches = array_chunk($codes, UESYNC_BATCH_SIZE);
        $updated = 0;

        foreach ($batches as $batch) {
            $batch_result = $this->api->get_quantities_batch($batch);
            if (!$batch_result['success']) {
                UESync_Logger::warning('Stock batch failed', ['count' => count($batch)]);
                continue;
            }

            foreach ($batch_result['data'] ?? [] as $qty_item) {
                $code  = $qty_item['ultra_code'] ?? '';
                $qty   = $qty_item['quantity'] ?? 0;
                $pid   = uesync_get_product_by_ultra_code($code);
                if ($pid) {
                    $this->sync_stock_for_product($pid, $code, $qty);
                    $updated++;
                }
            }
        }

        uesync_update_sync_state(['last_stock_sync' => current_time('mysql')]);
        UESync_Logger::info('Stock sync complete', ['updated' => $updated]);
        return ['updated' => $updated, 'skipped' => 0];
    }

    public function sync_stock_batch_from_changes($codes) {
        if (empty($codes)) {
            return ['updated' => 0];
        }

        $batches = array_chunk($codes, UESYNC_BATCH_SIZE);
        $updated = 0;

        foreach ($batches as $batch) {
            $result = $this->api->get_products_batch($batch);
            if (!$result['success']) {
                continue;
            }

            foreach ($result['data'] ?? [] as $product_data) {
                $code = $product_data['ultra_code'] ?? '';
                $qty  = $product_data['quantity'] ?? 0;
                $pid  = uesync_get_product_by_ultra_code($code);
                if ($pid) {
                    $this->sync_stock_for_product($pid, $code, $qty);
                    $updated++;
                }
            }
        }

        return ['updated' => $updated];
    }
}
