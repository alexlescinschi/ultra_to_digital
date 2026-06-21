<?php
defined('ABSPATH') || exit;

class UESync_Image_Sync {

    private $settings;

    public function __construct() {
        $this->settings = uesync_get_settings();
    }

    public function sync_product_images($product_id, $image_urls, $stock_quantity) {
        if ($this->settings['import_images'] === 'none') {
            return ['downloaded' => 0, 'skipped' => 0];
        }

        if ($this->settings['import_images'] === 'stock_positive' && $stock_quantity <= 0) {
            return ['downloaded' => 0, 'skipped' => 0, 'reason' => 'zero_stock'];
        }

        if (empty($image_urls)) {
            return ['downloaded' => 0, 'skipped' => 0, 'reason' => 'empty'];
        }

        $max_count = (int) $this->settings['image_max_count'];
        $image_urls = array_slice($image_urls, 0, $max_count);

        $saved_hash = get_post_meta($product_id, '_ultra_image_hash', true);
        $current_hash = md5(serialize($image_urls));

        if ($saved_hash === $current_hash) {
            return ['downloaded' => 0, 'skipped' => count($image_urls), 'reason' => 'unchanged'];
        }

        $attachment_ids = [];
        $downloaded = 0;

        foreach ($image_urls as $index => $url) {
            $attachment_id = $this->download_and_attach($url, $product_id, $index);
            if ($attachment_id) {
                $attachment_ids[] = $attachment_id;
                $downloaded++;
            }
        }

        if (empty($attachment_ids)) {
            update_post_meta($product_id, '_ultra_image_hash', $current_hash);
            return ['downloaded' => 0, 'skipped' => 0, 'reason' => 'download_failed'];
        }

        if ($this->settings['image_as_featured'] === 'first') {
            set_post_thumbnail($product_id, $attachment_ids[0]);
        }

        $gallery_ids = array_slice($attachment_ids, 1);
        if ($gallery_ids) {
            $product = wc_get_product($product_id);
            if ($product) {
                $product->set_gallery_image_ids($gallery_ids);
                $product->save();
            }
        }

        update_post_meta($product_id, '_ultra_image_hash', $current_hash);
        return ['downloaded' => $downloaded, 'skipped' => count($image_urls) - $downloaded];
    }

    private function download_and_attach($url, $product_id, $index) {
        $existing = $this->find_existing_attachment($url);
        if ($existing) {
            return $existing;
        }

        require_once ABSPATH . 'wp-admin/includes/media.php';
        require_once ABSPATH . 'wp-admin/includes/file.php';
        require_once ABSPATH . 'wp-admin/includes/image.php';

        $response = wp_remote_get($url, [
            'timeout'   => 60,
            'sslverify' => true,
        ]);

        if (is_wp_error($response) || wp_remote_retrieve_response_code($response) !== 200) {
            UESync_Logger::debug('Image download failed', ['url' => $url, 'error' => is_wp_error($response) ? $response->get_error_message() : 'http_error']);
            return 0;
        }

        $image_data = wp_remote_retrieve_body($response);
        if (empty($image_data)) {
            return 0;
        }

        $filename = sanitize_file_name(basename(parse_url($url, PHP_URL_PATH)));
        if (empty($filename) || !preg_match('/\.(webp|jpg|jpeg|png|gif)$/i', $filename)) {
            $ext = pathinfo(parse_url($url, PHP_URL_PATH), PATHINFO_EXTENSION);
            $filename = 'ultra-product-' . $product_id . '-' . ($index + 1) . '.' . ($ext ?: 'webp');
        }

        $upload = wp_upload_bits($filename, null, $image_data);
        if ($upload['error']) {
            UESync_Logger::debug('Image upload failed', ['filename' => $filename, 'error' => $upload['error']]);
            return 0;
        }

        $attachment = [
            'post_mime_type' => $upload['type'],
            'post_title'     => sanitize_file_name(pathinfo($filename, PATHINFO_FILENAME)),
            'post_content'   => '',
            'post_status'    => 'inherit',
        ];

        $attach_id = wp_insert_attachment($attachment, $upload['file'], $product_id);
        if (is_wp_error($attach_id)) {
            unlink($upload['file']);
            return 0;
        }

        $attach_data = wp_generate_attachment_metadata($attach_id, $upload['file']);
        wp_update_attachment_metadata($attach_id, $attach_data);

        update_post_meta($attach_id, '_ultra_image_url', $url);

        return $attach_id;
    }

    private function find_existing_attachment($url) {
        $args = [
            'post_type'      => 'attachment',
            'post_status'    => 'inherit',
            'posts_per_page' => 1,
            'meta_query'     => [
                [
                    'key'   => '_ultra_image_url',
                    'value' => $url,
                ],
            ],
            'fields' => 'ids',
        ];

        $ids = get_posts($args);
        return $ids ? $ids[0] : 0;
    }
}
