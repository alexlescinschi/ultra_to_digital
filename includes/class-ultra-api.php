<?php
defined('ABSPATH') || exit;

class UESync_API {

    private $base_url;
    private $email;
    private $password;
    private $token      = null;
    private $expires_at = null;

    public function __construct() {
        $settings = uesync_get_settings();
        $this->base_url  = rtrim($settings['api_base_url'], '/');
        $this->email     = $settings['api_email'];
        $this->password  = $settings['api_password'];

        $stored_token = get_option('uesync_api_token', null);
        $stored_expiry = get_option('uesync_api_token_expiry', null);

        if ($stored_token && $stored_expiry && strtotime($stored_expiry) > time()) {
            $this->token      = $stored_token;
            $this->expires_at = $stored_expiry;
        }
    }

    public function authenticate() {
        $result = $this->request('POST', '/api/login', [
            'email'    => $this->email,
            'password' => $this->password,
        ], false);

        if (!$result['success']) {
            UESync_Logger::error('Auth failed', ['error' => $result['error'] ?? 'unknown']);
            return false;
        }

        $this->token = $result['data']['access_token'] ?? null;
        $this->expires_at = $result['data']['expired_at'] ?? null;

        if (!$this->token) {
            UESync_Logger::error('Auth response missing token');
            return false;
        }

        update_option('uesync_api_token', $this->token);
        update_option('uesync_api_token_expiry', $this->expires_at);

        UESync_Logger::info('Authenticated', ['expires' => $this->expires_at]);
        return true;
    }

    public function request($method, $path, $body = null, $use_auth = true) {
        uesync_reset_daily_count();
        $remaining = uesync_remaining_requests();
        if ($remaining <= 0) {
            UESync_Logger::error('Daily request limit reached');
            return ['success' => false, 'http_code' => 429, 'error' => 'Daily request limit reached'];
        }

        if ($use_auth && !$this->token) {
            if (!$this->authenticate()) {
                return ['success' => false, 'http_code' => 401, 'error' => 'Authentication failed'];
            }
        }

        $url = $this->base_url . $path;
        $max_retries = 2;

        for ($attempt = 0; $attempt <= $max_retries; $attempt++) {
            if ($attempt > 0) {
                usleep(500000 * $attempt);
                UESync_Logger::debug('Retrying request', ['attempt' => $attempt + 1, 'path' => $path]);
            }

            $ch = curl_init($url);
            $headers = ['Accept: application/json'];
            if ($body !== null) {
                $headers[] = 'Content-Type: application/json';
            }
            if ($use_auth && $this->token) {
                $headers[] = 'Authorization: Bearer ' . $this->token;
            }

            curl_setopt_array($ch, [
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_TIMEOUT        => 60,
                CURLOPT_FOLLOWLOCATION => true,
                CURLOPT_HTTPHEADER     => $headers,
                CURLOPT_HTTP_VERSION   => CURL_HTTP_VERSION_1_1,
            ]);

            if ($method === 'POST') {
                curl_setopt($ch, CURLOPT_POST, true);
                if ($body !== null) {
                    curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($body));
                }
            }

            $response   = curl_exec($ch);
            $http_code  = curl_getinfo($ch, CURLINFO_HTTP_CODE);
            $curl_error = curl_error($ch);
            $total_time = curl_getinfo($ch, CURLINFO_TOTAL_TIME);
            curl_close($ch);

            uesync_increment_request_count();

            if ($curl_error) {
                UESync_Logger::error("cURL error: {$curl_error}", ['path' => $path]);
                if ($attempt >= $max_retries) {
                    return ['success' => false, 'http_code' => 0, 'error' => $curl_error];
                }
                continue;
            }

            if ($http_code === 401 && $use_auth) {
                UESync_Logger::warning('Token expired, re-authenticating');
                $this->token = null;
                if ($this->authenticate()) {
                    continue;
                }
                return ['success' => false, 'http_code' => 401, 'error' => 'Re-authentication failed'];
            }

            if ($http_code === 429) {
                UESync_Logger::warning('Rate limited (429), waiting');
                sleep(10);
                continue;
            }

            $data = json_decode($response, true);
            if ($http_code >= 200 && $http_code < 300) {
                return ['success' => true, 'http_code' => $http_code, 'data' => $data];
            }

            $error_msg = $data['error']['message'] ?? $data['message'] ?? $response;
            UESync_Logger::error("API error {$http_code}: {$error_msg}", ['path' => $path]);
            return ['success' => false, 'http_code' => $http_code, 'error' => $error_msg, 'data' => $data];
        }

        return ['success' => false, 'http_code' => 0, 'error' => 'Max retries exceeded'];
    }

    public function get_products($params = []) {
        $query = http_build_query($params);
        $path = '/api/product' . ($query ? '?' . $query : '');
        return $this->request('GET', $path);
    }

    public function get_product_detail($identifier) {
        return $this->request('GET', '/api/product/' . urlencode($identifier));
    }

    public function get_products_batch($codes) {
        return $this->request('POST', '/api/product/batch', ['ultra_codes' => $codes]);
    }

    public function get_categories() {
        return $this->request('GET', '/api/category');
    }

    public function get_category_detail($uuid, $include_products = false) {
        $path = '/api/category/' . urlencode($uuid);
        if ($include_products) {
            $path .= '?include_products=true';
        }
        return $this->request('GET', $path);
    }

    public function get_brands() {
        return $this->request('GET', '/api/brand');
    }

    public function get_brand_detail($uuid) {
        return $this->request('GET', '/api/brand/' . urlencode($uuid));
    }

    public function get_quantities($params = []) {
        $query = http_build_query($params);
        $path = '/api/quantity' . ($query ? '?' . $query : '');
        return $this->request('GET', $path);
    }

    public function get_quantity($identifier) {
        return $this->request('GET', '/api/quantity/' . urlencode($identifier));
    }

    public function get_quantities_batch($codes) {
        return $this->request('POST', '/api/quantity/batch', ['ultra_codes' => $codes]);
    }

    public function get_changes($since, $entity = null, $limit = 500) {
        $params = ['since' => $since, 'limit' => $limit];
        if ($entity) {
            $params['entity'] = $entity;
        }
        return $this->request('GET', '/api/changes?' . http_build_query($params));
    }

    public function test_connection() {
        return $this->request('GET', '/api/product?limit=1');
    }
}
