<?php
defined('ABSPATH') || exit;

class UESync_Sync_Manager {

    private $api;
    private $log_id;
    private $start_time;

    public function run_full_sync() {
        if (!uesync_get_lock()) {
            return ['success' => false, 'message' => 'Un sync este deja in desfasurare.'];
        }

        set_time_limit(0);
        wp_raise_memory_limit('admin');

        try {
            $this->start_timer();
            $this->log_id = $this->start_log('full');

            $settings = uesync_get_settings();
            if (empty($settings['api_email']) || empty($settings['api_password'])) {
                $this->finish_log('failed', 0, 0, 0, ['error' => 'Credentiale API lipsa']);
                uesync_release_lock();
                return ['success' => false, 'message' => 'Configurati credentialele API inainte de sincronizare.'];
            }

            if (!class_exists('WooCommerce')) {
                $this->finish_log('failed', 0, 0, 0, ['error' => 'WooCommerce nu este activ']);
                uesync_release_lock();
                return ['success' => false, 'message' => 'Este necesar pluginul WooCommerce.'];
            }

            $this->api = new UESync_API();
            if (!$this->api->authenticate()) {
                $this->finish_log('failed', 0, 0, 0, ['error' => 'Autentificare API esuata']);
                uesync_release_lock();
                return ['success' => false, 'message' => 'Autentificarea la API-ul Ultra a esuat. Verificati credentialele.'];
            }

            uesync_update_sync_state(['full_sync_offset' => 0, 'full_sync_complete' => false]);

            wp_defer_term_counting(true);
            wp_defer_comment_counting(true);

            $category_sync = new UESync_Category_Sync($this->api);
            $brand_sync    = new UESync_Brand_Sync($this->api);
            $product_sync  = new UESync_Product_Sync($this->api, $category_sync, $brand_sync);

            UESync_Logger::info('=== Full sync started ===');

            $cat_stats  = $category_sync->sync_all();
            $brand_stats = $brand_sync->sync_all();

            $resume_offset = uesync_get_sync_state()['full_sync_offset'] ?? 0;
            $prod_stats = $product_sync->sync_all_paginated($resume_offset);

            $total_processed = $prod_stats['processed'] ?? 0;
            $total_created   = ($cat_stats['created'] ?? 0) + ($brand_stats['created'] ?? 0) + ($prod_stats['created'] ?? 0);
            $total_updated   = ($cat_stats['updated'] ?? 0) + ($brand_stats['updated'] ?? 0) + ($prod_stats['updated'] ?? 0);
            $total_skipped   = ($prod_stats['skipped'] ?? 0);

            $complete = uesync_get_sync_state()['full_sync_complete'] ?? false;
            $status = $complete ? 'success' : 'paused';

            $this->finish_log($status, $total_processed, $total_created, $total_updated);
            UESync_DB::cleanup_old_logs(100);

            if ($complete) {
                $cleanup = UESync_DB::run_post_sync_cleanup();
                UESync_Logger::info('Post-sync cleanup done', $cleanup);
            }

            uesync_release_lock();

            $msg = $complete
                ? sprintf('Sync complet terminat: %d produse procesate (%d create, %d actualizate).', $total_processed, $total_created, $total_updated)
                : sprintf('Sync partial: %d produse procesate. Limita de cereri atinsa. Continuati mai tarziu.', $total_processed);

            UESync_Logger::info($msg);
            return ['success' => true, 'message' => $msg];

        } catch (\Exception $e) {
            UESync_Logger::error('Full sync exception: ' . $e->getMessage());
            if ($this->log_id) {
                $this->finish_log('failed', 0, 0, 0, ['error' => $e->getMessage()]);
            }
            uesync_release_lock();
            return ['success' => false, 'message' => 'Eroare in timpul sincronizarii: ' . $e->getMessage()];
        }
    }

    public function run_delta_sync() {
        if (!uesync_get_lock()) {
            UESync_Logger::info('Delta sync skipped - lock active');
            return ['success' => false, 'message' => 'Sync in desfasurare.'];
        }

        try {
            $this->start_timer();
            $this->log_id = $this->start_log('delta');

            $settings = uesync_get_settings();
            if (empty($settings['api_email']) || empty($settings['api_password'])) {
                $this->finish_log('failed', 0, 0, 0, ['error' => 'Credentiale API lipsa']);
                uesync_release_lock();
                return ['success' => false, 'message' => 'Credentiale API lipsa.'];
            }

            if (!class_exists('WooCommerce')) {
                $this->finish_log('failed', 0, 0, 0, ['error' => 'WooCommerce nu este activ']);
                uesync_release_lock();
                return ['success' => false, 'message' => 'WooCommerce lipseste.'];
            }

            $state = uesync_get_sync_state();
            if (!$state['last_full_sync'] && !$state['last_delta_since']) {
                UESync_Logger::info('Delta sync skipped - no prior sync');
                $this->finish_log('skipped', 0, 0, 0, ['error' => 'No prior sync']);
                uesync_release_lock();
                return ['success' => true, 'message' => 'Primul sync trebuie sa fie complet. Folositi butonul de sync complet.'];
            }

            $this->api = new UESync_API();
            if (!$this->api->authenticate()) {
                $this->finish_log('failed', 0, 0, 0, ['error' => 'Auth failed']);
                uesync_release_lock();
                return ['success' => false, 'message' => 'Autentificare API esuata.'];
            }

            $category_sync = new UESync_Category_Sync($this->api);
            $brand_sync    = new UESync_Brand_Sync($this->api);
            $product_sync  = new UESync_Product_Sync($this->api, $category_sync, $brand_sync);
            $stock_sync    = new UESync_Stock_Sync($this->api);
            $delta_sync    = new UESync_Delta_Sync($this->api, $product_sync, $stock_sync, $category_sync, $brand_sync);

            UESync_Logger::info('=== Delta sync started ===');

            $stats = $delta_sync->run();

            $total = ($stats['products_created'] ?? 0) + ($stats['products_updated'] ?? 0) + ($stats['quantities_updated'] ?? 0);
            $this->finish_log('success', $total, $stats['products_created'] ?? 0, $stats['products_updated'] ?? 0);

            uesync_release_lock();

            $msg = sprintf('Sync delta terminat: %d modificari procesate.', $total);
            UESync_Logger::info($msg);
            return ['success' => true, 'message' => $msg];

        } catch (\Exception $e) {
            UESync_Logger::error('Delta sync exception: ' . $e->getMessage());
            if ($this->log_id) {
                $this->finish_log('failed', 0, 0, 0, ['error' => $e->getMessage()]);
            }
            uesync_release_lock();
            return ['success' => false, 'message' => 'Eroare delta sync: ' . $e->getMessage()];
        }
    }

    public function run_page_sync($offset, $limit) {
        if (!uesync_get_lock()) {
            return ['success' => false, 'message' => 'Sync in desfasurare.'];
        }

        set_time_limit(0);
        wp_raise_memory_limit('admin');

        try {
            $settings = uesync_get_settings();
            if (empty($settings['api_email']) || empty($settings['api_password'])) {
                uesync_release_lock();
                return ['success' => false, 'message' => 'Credentiale API lipsa.'];
            }

            if (!class_exists('WooCommerce')) {
                uesync_release_lock();
                return ['success' => false, 'message' => 'WooCommerce nu este activ.'];
            }

            $this->api = new UESync_API();
            if (!$this->api->authenticate()) {
                uesync_release_lock();
                return ['success' => false, 'message' => 'Autentificare API esuata.'];
            }

            $category_sync = new UESync_Category_Sync($this->api);
            $brand_sync    = new UESync_Brand_Sync($this->api);
            $product_sync  = new UESync_Product_Sync($this->api, $category_sync, $brand_sync);

            if ($offset === 0) {
                UESync_Logger::info('=== Page sync: initial (categories + brands + products) ===');
                $category_sync->sync_all();
                $brand_sync->sync_all();
            } else {
                UESync_Logger::info('=== Page sync: offset ' . $offset . ' ===');
            }

            $result = $product_sync->sync_one_page($offset, $limit);

            if (!empty($result['completed'])) {
                $cleanup = UESync_DB::run_post_sync_cleanup();
                UESync_Logger::info('Post-sync cleanup done', $cleanup);
            }

            uesync_release_lock();
            return $result;

        } catch (\Exception $e) {
            UESync_Logger::error('Page sync exception: ' . $e->getMessage());
            uesync_release_lock();
            return ['success' => false, 'message' => $e->getMessage()];
        }
    }

    public function run_scheduled_sync() {
        return $this->run_delta_sync();
    }

    private function start_timer() {
        $this->start_time = microtime(true);
    }

    private function start_log($type) {
        return UESync_DB::insert_log([
            'sync_type'       => $type,
            'status'          => 'running',
            'items_processed' => 0,
            'items_created'   => 0,
            'items_updated'   => 0,
            'items_skipped'   => 0,
            'started_at'      => current_time('mysql'),
        ]);
    }

    private function finish_log($status, $processed, $created, $updated, $extra = []) {
        $duration = $this->start_time ? round((microtime(true) - $this->start_time) * 1000) : 0;
        $data = [
            'status'           => $status,
            'items_processed'  => $processed,
            'items_created'    => $created,
            'items_updated'    => $updated,
            'finished_at'      => current_time('mysql'),
            'duration_ms'      => $duration,
        ];
        if (!empty($extra['error'])) {
            $data['errors'] = wp_json_encode(['message' => $extra['error']], JSON_UNESCAPED_UNICODE);
        }
        UESync_DB::update_log($this->log_id, $data);
    }
}
