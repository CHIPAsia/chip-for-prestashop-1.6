<?php
/**
 * CHIP for PrestaShop 1.6 - CHIP Collect API client.
 *
 * PHP 5.6 compatible. Singleton keyed by secret_key + brand_id (see CHIP-API-SPEC.md).
 *
 * @author CHIPAsia
 * @license http://opensource.org/licenses/osl-3.0.php Open Software License (OSL 3.0)
 */

if (!defined('_PS_VERSION_')) {
    exit;
}

class ChipApi
{
    const API_BASE = 'https://gate.chip-in.asia/api/v1';

    /** @var string */
    protected $secret_key;

    /** @var string */
    protected $brand_id;

    /** @var int */
    protected $timeout = 15;

    /** @var array of ChipApi instances keyed by md5(secret_key . brand_id) */
    protected static $instances = array();

    protected function __construct($secret_key, $brand_id)
    {
        $this->secret_key = $secret_key;
        $this->brand_id = $brand_id;
    }

    /**
     * Singleton: credentials berbeza => instance berbeza.
     *
     * @param string $secret_key
     * @param string $brand_id
     * @return ChipApi
     */
    public static function getInstance($secret_key, $brand_id)
    {
        $key = md5($secret_key . '|' . $brand_id);
        if (!isset(self::$instances[$key])) {
            self::$instances[$key] = new self($secret_key, $brand_id);
        }

        return self::$instances[$key];
    }

    /**
     * Build full API URL with optional query params.
     * Cache-bust `time` is always added (see CHIP-API-SPEC.md).
     * brand_id is sent in the JSON body (create purchase), not the query string
     * (matches the WooCommerce gateway behavior).
     *
     * @param string $path e.g. /purchases/
     * @param array $params
     * @return string
     */
    protected function buildUrl($path, $params = array())
    {
        $url = self::API_BASE . '/' . ltrim($path, '/');
        $params['time'] = time();
        if (!empty($params)) {
            $url .= '?' . http_build_query($params);
        }

        return $url;
    }

    /**
     * Perform HTTP request (GET/POST) with JSON body.
     * Prefers cURL (proper JSON body), falls back to stream context.
     *
     * @param string $method
     * @param string $path
     * @param array $body
     * @param array $query
     * @return array|false decoded JSON response, or false on failure
     */
    protected function request($method, $path, $body = array(), $query = array())
    {
        $url = $this->buildUrl($path, $query);
        $json = Tools::jsonEncode($body);
        $headers = array(
            'Authorization: Bearer ' . $this->secret_key,
            'Content-Type: application/json',
            'Accept: application/json',
        );

        $status = 0;

        if (function_exists('curl_init')) {
            $curl = curl_init();
            curl_setopt($curl, CURLOPT_URL, $url);
            curl_setopt($curl, CURLOPT_RETURNTRANSFER, true);
            curl_setopt($curl, CURLOPT_CONNECTTIMEOUT, $this->timeout);
            curl_setopt($curl, CURLOPT_TIMEOUT, $this->timeout);
            curl_setopt($curl, CURLOPT_SSL_VERIFYPEER, true);
            curl_setopt($curl, CURLOPT_SSL_VERIFYHOST, 2);
            curl_setopt($curl, CURLOPT_HTTPHEADER, $headers);
            if ($method === 'POST') {
                curl_setopt($curl, CURLOPT_POST, true);
                curl_setopt($curl, CURLOPT_POSTFIELDS, $json);
            }
            $response = curl_exec($curl);
            $status = (int) curl_getinfo($curl, CURLINFO_HTTP_CODE);
            curl_close($curl);
        } else {
            $context = stream_context_create(array(
                'http' => array(
                    'method' => $method,
                    'header' => implode("\r\n", $headers),
                    'content' => $json,
                    'timeout' => $this->timeout,
                    'ignore_errors' => true,
                ),
                'ssl' => array(
                    'verify_peer' => true,
                    'verify_peer_name' => true,
                ),
            ));
            $response = @file_get_contents($url, false, $context);
            if (isset($http_response_header) && is_array($http_response_header)) {
                foreach ($http_response_header as $header_line) {
                    if (preg_match('/^HTTP\/\S+\s+(\d{3})/', $header_line, $matches)) {
                        $status = (int) $matches[1];
                        break;
                    }
                }
            }
        }

        if ($response === false || $status < 200 || $status >= 300) {
            PrestaShopLogger::addLog('CHIP: API request failed for ' . $path . ' (status ' . $status . ')', 3, null, 'ChipApi', null, true);

            return false;
        }
        if ($response === '') {
            PrestaShopLogger::addLog('CHIP: API returned an empty response for ' . $path . ' (status ' . $status . ')', 3, null, 'ChipApi', null, true);

            return false;
        }

        $decoded = Tools::jsonDecode($response, true);
        if ($decoded === null) {
            PrestaShopLogger::addLog('CHIP: API returned invalid JSON for ' . $path, 3, null, 'ChipApi', null, true);

            return false;
        }

        // Some endpoints (e.g. /public_key/) return a plain string (PEM key).
        return $decoded;
    }

    /**
     * Create a purchase (payment).
     *
     * @param array $params payment params (see CHIP-API-SPEC.md / WooCommerce gateway)
     * @return array purchase data (false on error)
     */
    public function createPurchase($params)
    {
        return $this->request('POST', '/purchases/', $params);
    }

    /**
     * Fetch a purchase by ID.
     *
     * @param string $purchase_id
     * @return array purchase data (false on error)
     */
    public function getPurchase($purchase_id)
    {
        if (empty($purchase_id)) {
            return false;
        }

        return $this->request('GET', '/purchases/' . rawurlencode($purchase_id) . '/', array());
    }

    /**
     * Refund a purchase. Amount is in sen (minor units).
     *
     * @param string $purchase_id
     * @param int $amount_sen
     * @return array|false refund data, or false on error
     */
    public function refundPurchase($purchase_id, $amount_sen)
    {
        if ($purchase_id === '' || $amount_sen <= 0) {
            return false;
        }

        return $this->request('POST', '/purchases/' . rawurlencode($purchase_id) . '/refund/', array(
            'amount' => $amount_sen,
        ));
    }

    /**
     * List available payment methods for the brand.
     * `amount` is mandatory (in sen); use 1000 (RM 10) as the safe default for
     * availability checks so that all methods are returned (see CHIP-API-SPEC.md).
     *
     * @param int $amount_sen
     * @param string $currency optional ISO 4217 code (uppercase)
     * @param string $language optional 2-letter ISO code
     * @return array|false list of payment methods, or false on error
     */
    public function getPaymentMethods($amount_sen = 1000, $currency = '', $language = '')
    {
        $query = array(
            'brand_id' => $this->brand_id,
            'amount' => (int) $amount_sen,
        );
        if ($currency !== '') {
            $query['currency'] = $currency;
        }
        if ($language !== '') {
            $query['language'] = $language;
        }

        return $this->request('GET', '/payment_methods/', array(), $query);
    }

    /**
     * Resolve the configured payment method whitelist against the merchant's
     * actual /payment_methods/ response, with preferred-method priority for
     * the DuitNow QR and ShopeePay groups (mirrors chip-for-fluent-cart):
     *
     *   - DuitNow QR group: dnqr wins when both {duitnow_qr, dnqr} are present.
     *   - Shopee Pay group: shopee_pay wins when both {razer_shopeepay, shopee_pay}
     *     are present; razer_shopeepay is the fallback.
     *
     * @param array  $whitelist Configured payment_method_whitelist.
     * @param string $currency  Order currency code (e.g. 'MYR').
     * @param int    $amount    Order total in sen (e.g. 12345 = RM 123.45).
     * @return array Final whitelist to send to CHIP.
     */
    public function resolvePaymentMethodGroups($whitelist, $currency, $amount)
    {
        $duitnow_group = array('duitnow_qr', 'dnqr');
        $shopee_group = array('razer_shopeepay', 'shopee_pay');

        $has_dnqr = count(array_intersect($whitelist, $duitnow_group)) > 0;
        $has_shopee = count(array_intersect($whitelist, $shopee_group)) > 0;

        // Short-circuit: no group member configured -> return untouched.
        if (!$has_dnqr && !$has_shopee) {
            return $whitelist;
        }

        $expanded = $whitelist;
        if ($has_dnqr) {
            $expanded = array_values(array_unique(array_merge($expanded, $duitnow_group)));
        }
        if ($has_shopee) {
            $expanded = array_values(array_unique(array_merge($expanded, $shopee_group)));
        }

        $response = $this->getPaymentMethods($amount, $currency, '');
        if (!is_array($response) || !isset($response['available_payment_methods'])) {
            // API failed -> fallback to expanded whitelist unchanged.
            return $expanded;
        }
        $available = $response['available_payment_methods'];

        $resolved_dnqr = $has_dnqr ? array_values(array_intersect($duitnow_group, $available)) : array();
        $resolved_shopee = $has_shopee ? array_values(array_intersect($shopee_group, $available)) : array();

        // Priority: dnqr wins over duitnow_qr; shopee_pay wins over razer_shopeepay.
        if (in_array('dnqr', $resolved_dnqr, true)) {
            $resolved_dnqr = array_values(array_diff($resolved_dnqr, array('duitnow_qr')));
        }
        if (in_array('shopee_pay', $resolved_shopee, true)) {
            $resolved_shopee = array_values(array_diff($resolved_shopee, array('razer_shopeepay')));
        }

        $all_groups = array_merge($duitnow_group, $shopee_group);
        $final = array_values(array_diff($expanded, $all_groups));

        return array_merge($final, $resolved_dnqr, $resolved_shopee);
    }

    /**
     * Fetch the public key used to verify webhook signatures.
     * Result is cached in Configuration (CHIP_PUBLIC_KEY) for 1 hour.
     *
     * @return string|false PEM public key
     */
    public function getPublicKey()
    {
        $cached = Configuration::get('CHIP_PUBLIC_KEY');
        if (!empty($cached) && openssl_pkey_get_public((string) $cached) !== false) {
            return $cached;
        }

        $response = $this->request('GET', '/public_key/');
        if ($response === false || $response === null) {
            PrestaShopLogger::addLog('CHIP: Unable to fetch public key', 3, null, 'ChipApi', null, true);

            return false;
        }

        // The endpoint returns the PEM key either as a raw JSON string
        // ("-----BEGIN PUBLIC KEY-----\n...") or as {"key": "..."}.
        $key = '';
        if (is_array($response)) {
            $key = isset($response['key']) ? (string) $response['key'] : '';
        } elseif (is_string($response)) {
            $key = $response;
        }
        if ($key === '') {
            PrestaShopLogger::addLog('CHIP: Unable to fetch public key', 3, null, 'ChipApi', null, true);

            return false;
        }

        // Normalize escaped newlines (mirrors WooCommerce get_public_key behavior)
        $key = str_replace(array('\r\n', '\n'), array("\r\n", "\n"), $key);
        if (openssl_pkey_get_public($key) === false) {
            PrestaShopLogger::addLog('CHIP: Fetched public key is not a valid PEM key', 3, null, 'ChipApi', null, true);

            return false;
        }
        Configuration::updateValue('CHIP_PUBLIC_KEY', $key, false, 0, 0);

        return $key;
    }

    /**
     * Verify the X-Signature header against the raw callback body.
     *
     * @param string $content raw request body
     * @param string $signature base64 encoded signature from X-Signature header
     * @return bool
     */
    public function verifySignature($content, $signature)
    {
        $public_key = $this->getPublicKey();
        if ($public_key === false) {
            return false;
        }

        $decoded = base64_decode($signature, true);
        if ($decoded === false || $decoded === '') {
            return false;
        }

        return openssl_verify($content, $decoded, $public_key, 'sha256WithRSAEncryption') === 1;
    }
}
