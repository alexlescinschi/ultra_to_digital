<?php
defined('ABSPATH') || exit;

class UESync_Settings {

    public static function init() {
        add_action('admin_menu', [__CLASS__, 'add_menu']);
        add_action('admin_init', [__CLASS__, 'register_settings']);
        add_action('admin_post_uesync_full_sync', [__CLASS__, 'handle_full_sync']);
        add_action('admin_post_uesync_test_connection', [__CLASS__, 'handle_test_connection']);
        add_action('admin_post_uesync_reset_state', [__CLASS__, 'handle_reset_state']);
        add_action('admin_post_uesync_cleanup_cache', [__CLASS__, 'handle_cleanup_cache']);
        add_action('admin_post_uesync_cleanup_attributes', [__CLASS__, 'handle_cleanup_attributes']);
        add_action('admin_post_uesync_cleanup_images', [__CLASS__, 'handle_cleanup_images']);
    }

    public static function add_menu() {
        add_options_page(
            'Ultra eShop Sync',
            'Ultra eShop Sync',
            'manage_options',
            'ultra-eshop-sync',
            [__CLASS__, 'render_page']
        );
    }

    public static function register_settings() {
        register_setting('uesync_settings_group', 'uesync_settings', [
            'sanitize_callback' => [__CLASS__, 'sanitize_settings'],
        ]);
    }

    public static function sanitize_settings($input) {
        $sanitized = [];

        $sanitized['api_email']    = sanitize_email($input['api_email'] ?? '');
        $sanitized['api_password'] = sanitize_text_field($input['api_password'] ?? '');
        $sanitized['api_base_url'] = esc_url_raw($input['api_base_url'] ?? UESYNC_API_BASE);
        $sanitized['language']     = in_array($input['language'] ?? '', ['ro', 'ru', 'en'], true) ? $input['language'] : 'ro';
        $sanitized['import_images'] = in_array($input['import_images'] ?? '', ['stock_positive', 'all', 'none'], true) ? $input['import_images'] : 'stock_positive';
        $sanitized['image_max_count'] = max(1, min(30, (int) ($input['image_max_count'] ?? 10)));
        $sanitized['image_as_featured'] = in_array($input['image_as_featured'] ?? '', ['first', 'none'], true) ? $input['image_as_featured'] : 'first';
        $sanitized['price_type']   = in_array($input['price_type'] ?? '', ['fixed_price', 'user_price', 'both'], true) ? $input['price_type'] : 'fixed_price';
        $sanitized['attributes_mode'] = in_array($input['attributes_mode'] ?? '', ['global', 'meta', 'none'], true) ? $input['attributes_mode'] : 'global';
        $sanitized['out_of_stock_status'] = in_array($input['out_of_stock_status'] ?? '', ['publish', 'draft', 'pending'], true) ? $input['out_of_stock_status'] : 'draft';
        $sanitized['brand_as_attribute'] = !empty($input['brand_as_attribute']) ? '1' : '0';
        $sanitized['only_in_stock']     = !empty($input['only_in_stock']) ? '1' : '0';
        $sanitized['log_level']    = in_array($input['log_level'] ?? '', ['debug', 'info', 'warning', 'error'], true) ? $input['log_level'] : 'info';
        $sanitized['daily_request_limit'] = max(100, min(1000, (int) ($input['daily_request_limit'] ?? UESYNC_MAX_DAILY_REQUESTS)));

        return $sanitized;
    }

    public static function handle_full_sync() {
        if (!current_user_can('manage_options')) {
            wp_die('Unauthorized');
        }
        check_admin_referer('uesync_full_sync_nonce');

        $php_bin   = uesync_get_php_binary();
        $cron_path = UESYNC_PATH . 'cron.php';
        $log_file  = WP_CONTENT_DIR . '/ultra-sync.log';
        $limit     = UESYNC_PRODUCTS_PER_PAGE;

        if (empty($php_bin)) {
            $manager = new UESync_Sync_Manager();
            $result = $manager->run_full_sync();
        } else {
            $php  = escapeshellcmd($php_bin);
            $path = escapeshellarg($cron_path);
            $log  = escapeshellarg($log_file);

            $cmd = "nohup bash -c '"
                 . "o=0; while true; do "
                 . "echo \"--- PAGE \$o ---\" >> $log; "
                 . "out=\$($php $path --full-sync --offset=\$o --limit=$limit 2>&1); "
                 . "echo \"\$out\" >> $log; "
                 . "if echo \"\$out\" | grep -q \"\\\"completed\\\":true\"; then break; fi; "
                 . "o=\$((o + $limit)); "
                 . "done"
                 . "' > /dev/null 2>&1 &";

            shell_exec($cmd);
            $result = ['success' => true, 'message' => 'Sync complet pornit in background (~15 min, 100 produse/proces). Log: wp-content/ultra-sync.log'];
        }

        $notice = $result['success'] ? 'success' : 'error';
        $msg = $result['message'];
        set_transient('uesync_admin_notice', [$notice, $msg], 60);
        wp_redirect(admin_url('options-general.php?page=ultra-eshop-sync'));
        exit;
    }

    public static function handle_test_connection() {
        if (!current_user_can('manage_options')) {
            wp_die('Unauthorized');
        }
        check_admin_referer('uesync_test_connection_nonce');

        $api = new UESync_API();
        $result = $api->test_connection();

        $notice = $result['success'] ? 'success' : 'error';
        $msg = $result['success']
            ? 'Conexiune reusita la API-ul Ultra eShop. Token valid.'
            : 'Eroare conexiune: ' . ($result['error'] ?? 'Raspuns necunoscut');
        set_transient('uesync_admin_notice', [$notice, $msg], 60);
        wp_redirect(admin_url('options-general.php?page=ultra-eshop-sync'));
        exit;
    }

    public static function handle_reset_state() {
        if (!current_user_can('manage_options')) {
            wp_die('Unauthorized');
        }
        check_admin_referer('uesync_reset_state_nonce');

        delete_option('uesync_sync_state');
        delete_option('uesync_api_token');
        delete_option('uesync_api_token_expiry');
        uesync_release_lock();

        set_transient('uesync_admin_notice', ['success', 'Starea de sincronizare a fost resetata. Urmatorul sync va fi complet.'], 60);
        wp_redirect(admin_url('options-general.php?page=ultra-eshop-sync'));
        exit;
    }

    public static function handle_cleanup_cache() {
        if (!current_user_can('manage_options')) wp_die('Unauthorized');
        check_admin_referer('uesync_cleanup_cache_nonce');

        $deleted = UESync_DB::cleanup_wc_lookup_tables();
        UESync_DB::cleanup_orphaned_product_meta();

        set_transient('uesync_admin_notice', ['success', "Cache-uri WooCommerce curatate ({$deleted} intrari)."], 60);
        wp_redirect(admin_url('options-general.php?page=ultra-eshop-sync'));
        exit;
    }

    public static function handle_cleanup_attributes() {
        if (!current_user_can('manage_options')) wp_die('Unauthorized');
        check_admin_referer('uesync_cleanup_attributes_nonce');

        $attrs = UESync_DB::cleanup_empty_attribute_taxonomies();
        $brands = UESync_DB::cleanup_empty_brand_terms();

        set_transient('uesync_admin_notice', ['success', "Curatare: {$attrs} atribute goale, {$brands} branduri goale."], 60);
        wp_redirect(admin_url('options-general.php?page=ultra-eshop-sync'));
        exit;
    }

    public static function handle_cleanup_images() {
        if (!current_user_can('manage_options')) wp_die('Unauthorized');
        check_admin_referer('uesync_cleanup_images_nonce');

        $ids = UESync_DB::cleanup_orphaned_attachment_ids();
        $count = 0;
        foreach ($ids as $id) {
            if (wp_delete_attachment((int) $id, true)) {
                $count++;
            }
        }

        set_transient('uesync_admin_notice', ['success', "{$count} imagini orfane sterse din Media Library."], 60);
        wp_redirect(admin_url('options-general.php?page=ultra-eshop-sync'));
        exit;
    }

    public static function render_page() {
        $settings = uesync_get_settings();
        $state    = uesync_get_sync_state();

        if ($notice = get_transient('uesync_admin_notice')) {
            echo '<div class="notice notice-' . esc_attr($notice[0]) . ' is-dismissible"><p>' . esc_html($notice[1]) . '</p></div>';
            delete_transient('uesync_admin_notice');
        }

        $is_syncing = uesync_is_locked();
        ?>
        <div class="wrap">
            <h1>Ultra eShop Sync</h1>

            <form method="post" action="options.php">
                <?php settings_fields('uesync_settings_group'); ?>
                <table class="form-table">
                    <tr>
                        <th colspan="2"><h2>Credentiale API</h2></th>
                    </tr>
                    <tr>
                        <th><label for="uesync_api_email">Email dealer</label></th>
                        <td>
                            <input type="email" name="uesync_settings[api_email]" id="uesync_api_email"
                                   value="<?php echo esc_attr($settings['api_email']); ?>"
                                   class="regular-text" required>
                        </td>
                    </tr>
                    <tr>
                        <th><label for="uesync_api_password">Parola API</label></th>
                        <td>
                            <input type="password" name="uesync_settings[api_password]" id="uesync_api_password"
                                   value="<?php echo esc_attr($settings['api_password']); ?>"
                                   class="regular-text" required>
                        </td>
                    </tr>
                    <tr>
                        <th><label for="uesync_api_base_url">URL API</label></th>
                        <td>
                            <input type="text" name="uesync_settings[api_base_url]" id="uesync_api_base_url"
                                   value="<?php echo esc_attr($settings['api_base_url']); ?>"
                                   class="regular-text">
                        </td>
                    </tr>

                    <tr>
                        <th colspan="2"><h2>Sincronizare</h2></th>
                    </tr>
                    <tr>
                        <th>Limba implicita</th>
                        <td>
                            <select name="uesync_settings[language]">
                                <option value="ro" <?php selected($settings['language'], 'ro'); ?>>Romana</option>
                                <option value="ru" <?php selected($settings['language'], 'ru'); ?>>Rusa</option>
                                <option value="en" <?php selected($settings['language'], 'en'); ?>>Engleza</option>
                            </select>
                            <p class="description">Limba extrasa din numele si descrierile multilingve.</p>
                        </td>
                    </tr>
                    <tr>
                        <th>Pret publicat</th>
                        <td>
                            <select name="uesync_settings[price_type]">
                                <option value="fixed_price" <?php selected($settings['price_type'], 'fixed_price'); ?>>fixed_price (lei, direct)</option>
                                <option value="user_price" <?php selected($settings['price_type'], 'user_price'); ?>>user_price (convertit din USD in lei)</option>
                                <option value="both" <?php selected($settings['price_type'], 'both'); ?>>Ambele: fixed_price regular, user_price sale</option>
                            </select>
                            <p class="description">fixed_price e deja in MDL. user_price se converteste din USD la cursul zilnic.</p>
                        </td>
                    </tr>
                    <tr>
                        <th>Import imagini</th>
                        <td>
                            <select name="uesync_settings[import_images]">
                                <option value="stock_positive" <?php selected($settings['import_images'], 'stock_positive'); ?>>Doar produse cu stoc > 0</option>
                                <option value="all" <?php selected($settings['import_images'], 'all'); ?>>Toate produsele</option>
                                <option value="none" <?php selected($settings['import_images'], 'none'); ?>>Fara imagini</option>
                            </select>
                        </td>
                    </tr>
                    <tr>
                        <th>Imagine principala</th>
                        <td>
                            <select name="uesync_settings[image_as_featured]">
                                <option value="first" <?php selected($settings['image_as_featured'], 'first'); ?>>Prima imagine din lista</option>
                                <option value="none" <?php selected($settings['image_as_featured'], 'none'); ?>>Fara featured image</option>
                            </select>
                        </td>
                    </tr>
                    <tr>
                        <th>Nr. maxim imagini per produs</th>
                        <td>
                            <input type="number" name="uesync_settings[image_max_count]" value="<?php echo esc_attr($settings['image_max_count']); ?>" min="1" max="30" style="width:70px">
                        </td>
                    </tr>
                    <tr>
                        <th>Atribute (specificatii)</th>
                        <td>
                            <select name="uesync_settings[attributes_mode]">
                                <option value="global" <?php selected($settings['attributes_mode'], 'global'); ?>>Atribute globale WooCommerce (filtre)</option>
                                <option value="meta" <?php selected($settings['attributes_mode'], 'meta'); ?>>Doar ca meta _ultra_property</option>
                                <option value="none" <?php selected($settings['attributes_mode'], 'none'); ?>>Nu importa</option>
                            </select>
                            <p class="description">property_groups din API devin atribute globale (apar in filtre layered nav) sau meta.</p>
                        </td>
                    </tr>
                    <tr>
                        <th>Brand ca atribut</th>
                        <td>
                            <label>
                                <input type="checkbox" name="uesync_settings[brand_as_attribute]" value="1" <?php checked($settings['brand_as_attribute']); ?>>
                                Creeaza atribut global "Brand" cu termeni din API
                            </label>
                        </td>
                    </tr>
                    <tr>
                        <th>Status produse fara stoc</th>
                        <td>
                            <select name="uesync_settings[out_of_stock_status]">
                                <option value="publish" <?php selected($settings['out_of_stock_status'], 'publish'); ?>>Published (stoc 0)</option>
                                <option value="draft" <?php selected($settings['out_of_stock_status'], 'draft'); ?>>Draft</option>
                                <option value="pending" <?php selected($settings['out_of_stock_status'], 'pending'); ?>>Pending review</option>
                            </select>
                            <p class="description">Se aplica doar cand "Import doar cu stoc" e debifat sau la produse care ajung la stoc 0 via delta sync.</p>
                        </td>
                    </tr>
                    <tr>
                        <th>Import doar cu stoc</th>
                        <td>
                            <label>
                                <input type="checkbox" name="uesync_settings[only_in_stock]" value="1" <?php checked($settings['only_in_stock']); ?>>
                                Importa doar produsele cu stoc > 0
                            </label>
                            <p class="description">Reduce de la ~37k la ~11.5k produse. Sync mai rapid, memorie mai putina.</p>
                        </td>
                    </tr>

                    <tr>
                        <th colspan="2"><h2>Cron si limite</h2></th>
                    </tr>
                    <tr>
                        <th>Limita cereri/zi</th>
                        <td>
                            <input type="number" name="uesync_settings[daily_request_limit]" value="<?php echo esc_attr($settings['daily_request_limit']); ?>" min="100" max="1000" style="width:70px">
                            <p class="description">API-ul Ultra are limita 1000/zi. Sync complet: ~120 cereri (doar stoc>0) sau ~370 (toate).</p>
                        </td>
                    </tr>
                    <tr>
                        <th>Log level</th>
                        <td>
                            <select name="uesync_settings[log_level]">
                                <option value="debug" <?php selected($settings['log_level'], 'debug'); ?>>Debug</option>
                                <option value="info" <?php selected($settings['log_level'], 'info'); ?>>Info</option>
                                <option value="warning" <?php selected($settings['log_level'], 'warning'); ?>>Warning</option>
                                <option value="error" <?php selected($settings['log_level'], 'error'); ?>>Error only</option>
                            </select>
                        </td>
                    </tr>
                    <tr>
                        <th>Comanda cron sugerata</th>
                        <td>
                            <code style="display:block;padding:10px;background:#f0f0f1;max-width:750px;word-break:break-all;">
                                0 * * * * /usr/local/bin/php <?php echo esc_html(UESYNC_PATH . 'cron.php'); ?> > /dev/null 2>&1
                            </code>
                            <p class="description">Se ruleaza la fiecare ora. Face sync incremental (doar modificarile). Nu depinde de vizitatori.</p>
                        </td>
                    </tr>
                </table>

                <?php submit_button('Salveaza setarile'); ?>
            </form>

            <hr>

            <h2>Actiuni</h2>
            <table class="form-table">
                <tr>
                    <th>
                        Sync complet manual<br>
                        <small style="font-weight:normal;">Importa toate produsele, categoriile, imaginile si atributele. Dureaza 25-40 min.</small>
                    </th>
                    <td>
                        <?php if ($is_syncing): ?>
                            <p><strong style="color:#d63638;">Sync in desfasurare...</strong> Asteptati finalizarea.</p>
                        <?php else: ?>
                            <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>" style="display:inline;">
                                <?php wp_nonce_field('uesync_full_sync_nonce'); ?>
                                <input type="hidden" name="action" value="uesync_full_sync">
                                <button type="submit" class="button button-primary">Ruleaza sync complet acum</button>
                            </form>
                        <?php endif; ?>
                    </td>
                </tr>
                <tr>
                    <th>Testeaza conexiunea API</th>
                    <td>
                        <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>" style="display:inline;">
                            <?php wp_nonce_field('uesync_test_connection_nonce'); ?>
                            <input type="hidden" name="action" value="uesync_test_connection">
                            <button type="submit" class="button">Testeaza conexiunea</button>
                        </form>
                    </td>
                </tr>
                <tr>
                    <th>Reseteaza starea sincronizarii<br>
                        <small style="font-weight:normal;">Sterge timestamp-urile incremental, token-ul si lock-ul. Urmatorul sync va fi complet.</small>
                    </th>
                    <td>
                        <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>" style="display:inline;" onsubmit="return confirm('Sigur doresti sa resetezi starea de sincronizare?');">
                            <?php wp_nonce_field('uesync_reset_state_nonce'); ?>
                            <input type="hidden" name="action" value="uesync_reset_state">
                            <button type="submit" class="button button-link-delete">Reseteaza stare</button>
                        </form>
                    </td>
                </tr>
                <tr>
                    <th>Curatare<br>
                        <small style="font-weight:normal;">Elimina datele orfane ramase dupa sincronizari.</small>
                    </th>
                    <td>
                        <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>" style="display:inline;margin-right:6px;">
                            <?php wp_nonce_field('uesync_cleanup_cache_nonce'); ?>
                            <input type="hidden" name="action" value="uesync_cleanup_cache">
                            <button type="submit" class="button button-small">Curata cache WC</button>
                        </form>
                        <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>" style="display:inline;margin-right:6px;">
                            <?php wp_nonce_field('uesync_cleanup_attributes_nonce'); ?>
                            <input type="hidden" name="action" value="uesync_cleanup_attributes">
                            <button type="submit" class="button button-small">Curata atribute goale</button>
                        </form>
                        <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>" style="display:inline;">
                            <?php wp_nonce_field('uesync_cleanup_images_nonce'); ?>
                            <input type="hidden" name="action" value="uesync_cleanup_images">
                            <button type="submit" class="button button-small" onclick="return confirm('Sigur? Aceasta actiune sterge definitiv imaginile orfane.');">Curata imagini orfane</button>
                        </form>
                    </td>
                </tr>
            </table>

            <h2>Stare sincronizare</h2>
            <table class="widefat striped" style="max-width:600px;">
                <tbody>
                    <tr><td><strong>Ultimul sync complet</strong></td><td><?php echo $state['last_full_sync'] ? esc_html($state['last_full_sync']) : 'Niciodata'; ?></td></tr>
                    <tr><td><strong>Ultimul sync delta</strong></td><td><?php echo $state['last_delta_since'] ? esc_html($state['last_delta_since']) : 'Niciodata'; ?></td></tr>
                    <tr><td><strong>Cereri astazi</strong></td><td><?php echo (int) $state['request_count_today']; ?> / <?php echo (int) $settings['daily_request_limit']; ?></td></tr>
                    <tr><td><strong>Sync in desfasurare</strong></td><td><?php echo $is_syncing ? 'DA' : 'NU'; ?></td></tr>
                </tbody>
            </table>

            <?php self::render_log_table(); ?>
        </div>
        <?php
    }

    private static function render_log_table() {
        $logs = UESync_DB::get_recent_logs(20);
        if (empty($logs)) {
            return;
        }
        ?>
        <h2>Ultimele sincronizari (log)</h2>
        <table class="widefat striped">
            <thead>
                <tr>
                    <th>Tip</th>
                    <th>Status</th>
                    <th>Procesate</th>
                    <th>Create</th>
                    <th>Actualizate</th>
                    <th>Durata</th>
                    <th>Inceput</th>
                    <th>Sfarsit</th>
                </tr>
            </thead>
            <tbody>
                <?php foreach ($logs as $log): ?>
                <tr>
                    <td><?php echo esc_html($log['sync_type']); ?></td>
                    <td>
                        <span style="color:<?php echo $log['status'] === 'success' ? 'green' : ($log['status'] === 'running' ? 'orange' : 'red'); ?>">
                            <?php echo esc_html($log['status']); ?>
                        </span>
                    </td>
                    <td><?php echo (int) $log['items_processed']; ?></td>
                    <td><?php echo (int) $log['items_created']; ?></td>
                    <td><?php echo (int) $log['items_updated']; ?></td>
                    <td><?php echo $log['duration_ms'] ? round($log['duration_ms'] / 1000, 1) . 's' : '-'; ?></td>
                    <td><?php echo esc_html($log['started_at']); ?></td>
                    <td><?php echo esc_html($log['finished_at'] ?? '-'); ?></td>
                </tr>
                <?php endforeach; ?>
            </tbody>
        </table>
        <?php
    }
}

UESync_Settings::init();
