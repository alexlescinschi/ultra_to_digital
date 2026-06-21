<?php
defined('ABSPATH') || exit;

class UESync_Attribute_Sync {

    private $settings;
    private $lang;

    private static $attr_cache = [];

    public function __construct() {
        $this->settings = uesync_get_settings();
        $this->lang     = $this->settings['language'];
    }

    public function sync_product_attributes($product_id, $property_groups) {
        if ($this->settings['attributes_mode'] === 'none') {
            return;
        }

        if ($this->settings['attributes_mode'] === 'meta') {
            $this->save_as_meta($product_id, $property_groups);
            return;
        }

        $this->sync_as_global_attributes($product_id, $property_groups);
    }

    private function sync_as_global_attributes($product_id, $property_groups) {
        $product = wc_get_product($product_id);
        if (!$product) {
            return;
        }

        $existing_attrs = $product->get_attributes();
        $attributes = [];
        $position   = 0;

        foreach ($property_groups as $group) {
            foreach ($group['properties'] ?? [] as $prop) {
                $taxonomy = $this->ensure_global_attribute($prop);
                if (!$taxonomy) {
                    continue;
                }

                $value_name = $prop['value_name'] ?? uesync_extract_ro($prop['value'] ?? '', '');
                if ($value_name === false || $value_name === '' || $value_name === null) {
                    continue;
                }

                $term_id = $this->ensure_attribute_term($taxonomy, (string) $value_name);
                if (!$term_id) {
                    continue;
                }

                $attr_obj = new WC_Product_Attribute();
                $attr_obj->set_id(wc_attribute_taxonomy_id_by_name(str_replace('pa_', '', $taxonomy)));
                $attr_obj->set_name($taxonomy);
                $attr_obj->set_options([$term_id]);
                $attr_obj->set_position($position++);
                $attr_obj->set_visible(true);
                $attr_obj->set_variation(false);

                $attributes[$taxonomy] = $attr_obj;
            }
        }

        foreach ($existing_attrs as $key => $existing_attr) {
            if (!isset($attributes[$key])) {
                $attributes[$key] = $existing_attr;
            }
        }

        $product->set_attributes($attributes);
        $product->save();

        foreach ($attributes as $taxonomy => $attr_obj) {
            $term_ids = $attr_obj->get_options();
            if (!empty($term_ids)) {
                wp_set_object_terms($product_id, array_map('intval', $term_ids), $taxonomy, false);
            }
        }

        clean_object_term_cache($product_id, 'product');
    }

    private function ensure_global_attribute($prop) {
        $prop_code = $prop['property_code'] ?? '';
        if (empty($prop_code)) {
            return null;
        }

        $cache_key = 'attr_' . $prop_code;
        if (isset(self::$attr_cache[$cache_key])) {
            return self::$attr_cache[$cache_key];
        }

        $prop_name = uesync_extract_lang($prop['property_name'] ?? '', $this->lang, $prop_code);
        $raw_slug  = sanitize_title($prop_code);
        $raw_slug  = substr($raw_slug, 0, 28);
        $taxonomy  = wc_attribute_taxonomy_name($raw_slug);

        $attr_id = wc_attribute_taxonomy_id_by_name($raw_slug);
        if (!$attr_id) {
            $prop_type = $prop['property_type'] ?? 'string';
            $wc_type   = ($prop_type === 'color') ? 'color' : 'select';
            wc_create_attribute([
                'name'         => $prop_name,
                'slug'         => $raw_slug,
                'type'         => $wc_type,
                'order_by'     => 'menu_order',
                'has_archives' => true,
            ]);
            delete_transient('wc_attribute_taxonomies');
        }

        if (!taxonomy_exists($taxonomy)) {
            register_taxonomy($taxonomy, ['product'], [
                'labels'       => ['name' => $prop_name],
                'hierarchical' => false,
                'show_ui'      => false,
                'query_var'    => true,
                'rewrite'      => ['slug' => $raw_slug],
            ]);
        }

        self::$attr_cache[$cache_key] = $taxonomy;
        return $taxonomy;
    }

    private function ensure_attribute_term($taxonomy, $value) {
        $slug  = sanitize_title($value);
        $existing = get_term_by('slug', $slug, $taxonomy);

        if ($existing && !is_wp_error($existing)) {
            return $existing->term_id;
        }

        $result = wp_insert_term($value, $taxonomy, ['slug' => $slug]);
        if (is_wp_error($result)) {
            $existing = get_term_by('name', $value, $taxonomy);
            if ($existing && !is_wp_error($existing)) {
                return $existing->term_id;
            }
            return 0;
        }

        return $result['term_id'];
    }

    private function save_as_meta($product_id, $property_groups) {
        update_post_meta($product_id, '_ultra_property_groups', wp_json_encode($property_groups, JSON_UNESCAPED_UNICODE));

        foreach ($property_groups as $group) {
            foreach ($group['properties'] ?? [] as $prop) {
                $prop_value = $prop['value_name'] ?? uesync_extract_lang($prop['value'] ?? '', $this->lang);
                $meta_key   = '_ultra_prop_' . sanitize_title($prop['property_code'] ?? '');
                update_post_meta($product_id, $meta_key, $prop_value);
            }
        }
    }
}
