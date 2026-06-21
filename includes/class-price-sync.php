<?php
defined('ABSPATH') || exit;

class UESync_Price_Sync {

    private $settings;

    public function __construct() {
        $this->settings = uesync_get_settings();
    }

    public function set_product_prices($product, $product_data) {
        $price_type = $this->settings['price_type'];

        $fixed_price  = $product_data['fixed_price'] ?? [];
        $user_price   = $product_data['user_price'] ?? [];
        $price_d      = $product_data['price_d'] ?? [];
        $promo_b2b    = $product_data['promo_b2b'] ?? [];

        $fixed_amount  = (float) ($fixed_price['amount'] ?? 0);
        $user_amount   = (float) ($user_price['amount'] ?? 0);
        $user_rate     = (float) ($user_price['currency']['rate'] ?? 1);
        $price_d_amount = (float) ($price_d['amount'] ?? 0);
        $price_d_rate   = (float) ($price_d['currency']['rate'] ?? 1);
        $promo_amount   = (float) ($promo_b2b['amount'] ?? 0);

        $user_mdl  = round($user_amount * $user_rate, 2);
        $price_d_mdl = round($price_d_amount * $price_d_rate, 2);

        if ($price_type === 'fixed_price') {
            $product->set_regular_price((string) $fixed_amount);
            $product->set_price((string) $fixed_amount);
        } elseif ($price_type === 'user_price') {
            $product->set_regular_price((string) $user_mdl);
            $product->set_price((string) $user_mdl);
        } elseif ($price_type === 'both') {
            $product->set_regular_price((string) $fixed_amount);
            if ($user_mdl > 0 && $user_mdl < $fixed_amount) {
                $product->set_sale_price((string) $user_mdl);
            }
            $product->set_price($user_mdl > 0 && $user_mdl < $fixed_amount ? (string) $user_mdl : (string) $fixed_amount);
        }

        $product->update_meta_data('_ultra_user_price', (string) $user_amount);
        $product->update_meta_data('_ultra_user_price_currency', $user_price['currency']['name'] ?? 'USD');
        $product->update_meta_data('_ultra_user_price_rate', (string) $user_rate);
        $product->update_meta_data('_ultra_user_price_mdl', (string) $user_mdl);
        $product->update_meta_data('_ultra_fixed_price_mdl', (string) $fixed_amount);
        $product->update_meta_data('_ultra_price_d', (string) $price_d_amount);
        $product->update_meta_data('_ultra_price_d_mdl', (string) $price_d_mdl);
        $product->update_meta_data('_ultra_promo_b2b', (string) $promo_amount);
    }

    public function update_price_only($product_id, $product_data) {
        $product = wc_get_product($product_id);
        if (!$product) {
            return;
        }
        $this->set_product_prices($product, $product_data);
        $product->save();
    }
}
