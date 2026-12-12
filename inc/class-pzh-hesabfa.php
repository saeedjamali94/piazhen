<?php
/**
 * Hesabfa API client — product stock (quantity) lookup.
 *
 * Endpoint (per https://hesabfa.com/help/api/Item):
 *   POST https://api.hesabfa.com/v1/item/GetQuantity
 *   Body (flat JSON): { apiKey, loginToken, warehouseCode?, codes?: string[] }
 *   Response: { Success, ErrorCode, ErrorMessage, Result: [{ Code, Tag,
 *               Quantity, Barcode, SellPrice, ProductCode, … }] }
 *   When `codes` is omitted all items are returned; omitting warehouseCode
 *   returns the total stock.
 *
 * Credentials live in the DB (تنظیمات پیاژن → حسابفا,
 * option pzh_settings_hesabfa) — never hard-coded. Quantity responses are
 * transient-cached (default 5 minutes) so page renders never wait on the
 * API; failed requests are cached empty for 60 seconds so the API is not
 * hammered during outages.
 *
 * WooCommerce mapping: a product's Hesabfa item code is its SKU, or an
 * explicit _pzh_hesabfa_code meta when set.
 *
 * @package Piazhen
 */

if (!defined('ABSPATH')) {
    exit;
}

class PZH_Hesabfa {

    const ENDPOINT = 'https://api.hesabfa.com/v1/item/GetQuantity';

    // Invoice API (https://www.hesabfa.com/help/api/Invoice) + contacts
    // (https://www.hesabfa.com/help/api/Contact) — used by
    // inc/hesabfa-invoice.php to create a sales invoice per paid order.
    const ENDPOINT_INVOICE_SAVE    = 'https://api.hesabfa.com/v1/invoice/save';
    const ENDPOINT_INVOICE_GET     = 'https://api.hesabfa.com/v1/invoice/get';
    const ENDPOINT_INVOICE_PAYMENT = 'https://api.hesabfa.com/v1/invoice/savePayment';
    const ENDPOINT_INVOICE_PAID    = 'https://api.hesabfa.com/v1/invoice/changePaidStatus';
    const ENDPOINT_CONTACT_SAVE    = 'https://api.hesabfa.com/v1/contact/save';
    const ENDPOINT_CONTACT_LIST    = 'https://api.hesabfa.com/v1/contact/getContacts';

    /**
     * API key from settings.
     *
     * @return string Empty when not configured.
     */
    public static function api_key() {
        $key = pzh_setting('hesabfa', 'api_key');
        return is_string($key) ? trim($key) : '';
    }

    /**
     * Login token from settings.
     *
     * @return string Empty when not configured.
     */
    public static function login_token() {
        $token = pzh_setting('hesabfa', 'login_token');
        return is_string($token) ? trim($token) : '';
    }

    /**
     * Cache lifetime in minutes from settings (default 5).
     *
     * @return int Seconds.
     */
    public static function cache_ttl() {
        $ttl = absint(pzh_setting('hesabfa', 'cache_ttl'));
        return $ttl ? $ttl * MINUTE_IN_SECONDS : 5 * MINUTE_IN_SECONDS;
    }

    /**
     * Fetch current quantities for the given item codes.
     *
     * @param string[] $codes   Hesabfa item codes (کد کالا).
     * @param bool     $refresh Skip the transient and hit the API.
     * @return array code => quantity (float). Empty on failure / missing credentials.
     */
    public static function get_quantities($codes, $refresh = false) {
        $codes = array_values(array_unique(array_filter(array_map('strval', (array) $codes))));
        if (empty($codes) || !self::api_key() || !self::login_token()) {
            return array();
        }

        $transient = 'pzh_hesabfa_qty_' . md5(implode('|', $codes));

        if (!$refresh) {
            $cached = get_transient($transient);
            if (is_array($cached)) {
                return $cached;
            }
        }

        $response = wp_remote_post(self::ENDPOINT, array(
            'timeout' => 10,
            'headers' => array('Content-Type' => 'application/json'),
            'body'    => wp_json_encode(array(
                'apiKey'     => self::api_key(),
                'loginToken' => self::login_token(),
                'codes'      => $codes,
            )),
        ));

        $fail = function () use ($transient) {
            // Don't hammer the API during an outage — cache the failure briefly.
            set_transient($transient, array(), MINUTE_IN_SECONDS);
            return array();
        };

        if (is_wp_error($response) || wp_remote_retrieve_response_code($response) !== 200) {
            return $fail();
        }

        $json = json_decode(wp_remote_retrieve_body($response), true);
        if (!is_array($json) || empty($json['Success']) || !isset($json['Result'])) {
            return $fail();
        }

        $out = array();
        foreach ((array) $json['Result'] as $row) {
            if (is_array($row) && isset($row['Code'], $row['Quantity'])) {
                $out[(string) $row['Code']] = (float) $row['Quantity'];
            }
        }

        set_transient($transient, $out, self::cache_ttl());
        return $out;
    }

    /**
     * Hesabfa item code for a WooCommerce product / variation.
     *
     * An explicit _pzh_hesabfa_code meta wins; otherwise the SKU is used.
     *
     * @param int $product_id Product or variation ID.
     * @return string Empty when the product is not mapped to a Hesabfa item.
     */
    public static function product_code($product_id) {
        $product_id = intval($product_id);
        if (!$product_id) {
            return '';
        }
        $code = (string) get_post_meta($product_id, '_pzh_hesabfa_code', true);
        if ($code !== '') {
            return trim($code);
        }
        return trim((string) get_post_meta($product_id, '_sku', true));
    }

    /**
     * Stock of one product / variation.
     *
     * @param int  $product_id Product or variation ID.
     * @param bool $refresh    Skip the quantity cache.
     * @return array|null array('quantity' => float, 'in_stock' => bool), or
     *                    null when unmapped / the item wasn't found.
     */
    public static function product_stock($product_id, $refresh = false) {
        $code = self::product_code($product_id);
        if ($code === '') {
            return null;
        }
        $quantities = self::get_quantities(array($code), $refresh);
        if (!array_key_exists($code, $quantities)) {
            return null;
        }
        $quantity = $quantities[$code];
        return array('quantity' => $quantity, 'in_stock' => $quantity > 0);
    }

    /**
     * Batched stock lookup for many products/variations — one API request
     * per unique code set.
     *
     * @param int[] $product_ids
     * @param bool  $refresh Skip the quantity cache.
     * @return array product_id => array('quantity' => float, 'in_stock' => bool)
     */
    public static function stocks($product_ids, $refresh = false) {
        $by_code = array();
        foreach ((array) $product_ids as $id) {
            $id   = intval($id);
            $code = self::product_code($id);
            if ($code === '') {
                continue;
            }
            if (!isset($by_code[$code])) {
                $by_code[$code] = array();
            }
            $by_code[$code][] = $id;
        }
        if (empty($by_code)) {
            return array();
        }

        $quantities = self::get_quantities(array_keys($by_code), $refresh);

        $out = array();
        foreach ($by_code as $code => $ids) {
            if (!array_key_exists($code, $quantities)) {
                continue;
            }
            $quantity = $quantities[$code];
            foreach ($ids as $id) {
                $out[$id] = array('quantity' => $quantity, 'in_stock' => $quantity > 0);
            }
        }
        return $out;
    }

    // ========================================================================
    // Invoice + contact API
    // ========================================================================

    /**
     * POST a JSON payload to a Hesabfa endpoint.
     *
     * @param string $endpoint
     * @param array  $payload  Extra fields next to apiKey/loginToken.
     * @param bool   $allow_failed_response Return the decoded body even when
     *                                      Success is false (callers that need
     *                                      to inspect ErrorCode themselves).
     * @return array|WP_Error Decoded JSON when Success (or when allowed),
     *                        WP_Error otherwise.
     */
    public static function post($endpoint, $payload, $allow_failed_response = false) {
        if (!self::api_key() || !self::login_token()) {
            return new WP_Error('pzh_hesabfa_auth', __('کلید API یا توکن ورود حسابفا تنظیم نشده است.', 'piazhen'));
        }

        $body = array_merge(
            array(
                'apiKey'     => self::api_key(),
                'loginToken' => self::login_token(),
            ),
            $payload
        );

        $response = wp_remote_post($endpoint, array(
            'timeout' => 15,
            'headers' => array('Content-Type' => 'application/json'),
            'body'    => wp_json_encode($body),
        ));

        if (is_wp_error($response)) {
            return $response;
        }

        $code = wp_remote_retrieve_response_code($response);
        if ($code !== 200) {
            return new WP_Error('pzh_hesabfa_http', sprintf(__('حسابفا پاسخ HTTP %d داد.', 'piazhen'), $code));
        }

        $json = json_decode(wp_remote_retrieve_body($response), true);
        if (!is_array($json)) {
            return new WP_Error('pzh_hesabfa_parse', __('پاسخ حسابفا قابل خواندن نبود.', 'piazhen'));
        }
        if (empty($json['Success'])) {
            if ($allow_failed_response) {
                return $json;
            }
            return new WP_Error('pzh_hesabfa_api', sprintf(
                '[%s] %s',
                isset($json['ErrorCode']) ? $json['ErrorCode'] : '?',
                (isset($json['ErrorMessage']) && $json['ErrorMessage'] !== '')
                    ? $json['ErrorMessage']
                    : __('خطای ناشناخته حسابفا', 'piazhen')
            ));
        }

        return $json;
    }

    /**
     * Create or update an invoice (invoice/save). Without a `number` Hesabfa
     * assigns its own next invoice number.
     *
     * @param array $invoice Invoice object (fields per the Invoice API docs).
     * @return array|WP_Error Success response; Result holds Number and Id.
     */
    public static function save_invoice($invoice) {
        return self::post(self::ENDPOINT_INVOICE_SAVE, array('invoice' => $invoice));
    }

    /**
     * Fetch one sales invoice by number (invoice/get).
     *
     * Used to check a candidate invoice number before invoice/save, because
     * invoice/save EDITS the existing invoice when the sent number already
     * exists.
     *
     * @param string|int $number
     * @return array|null|WP_Error Invoice Result array when found, null when
     *                             no invoice has that number (ErrorCode 112),
     *                             WP_Error on any other failure.
     */
    public static function get_invoice($number) {
        $number = trim((string) $number);
        if ($number === '') {
            return new WP_Error('pzh_hesabfa_number', __('شماره فاکتور برای جستجو ارسال نشد.', 'piazhen'));
        }

        $result = self::post(self::ENDPOINT_INVOICE_GET, array(
            'number' => ctype_digit($number) ? intval($number) : $number,
            'type'   => 0, // فروش
        ), true);

        if (is_wp_error($result)) {
            return $result;
        }
        if (!empty($result['Success']) && isset($result['Result'])) {
            return $result['Result'];
        }
        // 112 ObjectNotFound → the number is free.
        if (isset($result['ErrorCode']) && intval($result['ErrorCode']) === 112) {
            return null;
        }
        return new WP_Error('pzh_hesabfa_api', sprintf(
            '[%s] %s',
            isset($result['ErrorCode']) ? $result['ErrorCode'] : '?',
            (isset($result['ErrorMessage']) && $result['ErrorMessage'] !== '')
                ? $result['ErrorMessage']
                : __('خطای ناشناخته حسابفا', 'piazhen')
        ));
    }

    /**
     * Record a receipt/payment against an invoice (invoice/savePayment).
     * Exactly one of accountPath / contactCode / bankCode / cashCode /
     * pettyCashCode must be set; transactionNumber is required.
     *
     * @return array|WP_Error
     */
    public static function save_payment($payment) {
        return self::post(self::ENDPOINT_INVOICE_PAYMENT, $payment);
    }

    /**
     * Mark a sales invoice (type 0) as paid/unpaid (invoice/changePaidStatus).
     * Only works on confirmed invoices.
     *
     * @return array|WP_Error
     */
    public static function mark_invoice_paid($number, $paid = true) {
        return self::post(self::ENDPOINT_INVOICE_PAID, array(
            'number' => $number,
            'type'   => 0,
            'paid'   => (bool) $paid,
        ));
    }

    /**
     * Create or update a contact (contact/save). Without a `code` a new
     * contact is created; with an existing code it is updated.
     *
     * @return array|WP_Error Success response; Result holds Code and Id.
     */
    public static function save_contact($contact) {
        return self::post(self::ENDPOINT_CONTACT_SAVE, array('contact' => $contact));
    }

    /**
     * Find a contact by a property (contact/getContacts) — best effort.
     *
     * @param string $property One of Code, Name, NationalCode, Mobile, Email.
     * @param string $value
     * @return string Contact code, or '' when not found / on error.
     */
    public static function find_contact($property, $value) {
        $value = trim((string) $value);
        if ($value === '' || !in_array($property, array('Code', 'Name', 'NationalCode', 'Mobile', 'Email'), true)) {
            return '';
        }

        $result = self::post(self::ENDPOINT_CONTACT_LIST, array(
            'queryInfo' => array(
                'sortBy'   => 'Code',
                'sortDesc' => false,
                'take'     => 1,
                'skip'     => 0,
                'filters'  => array(
                    array('property' => $property, 'operator' => '=', 'value' => $value),
                ),
            ),
        ));

        if (is_wp_error($result) || empty($result['Result']['List'])) {
            return '';
        }
        $first = $result['Result']['List'][0];
        return isset($first['Code']) ? (string) $first['Code'] : '';
    }
}
