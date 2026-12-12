<?php
/**
 * Hesabfa order→invoice sync — creates a sales invoice in Hesabfa whenever
 * a Piazhen order is paid, and registers the payment against it.
 *
 * Trigger points:
 *  - woocommerce_payment_complete — the wallet gateway (inc/wallet-gateway.php)
 *    and the Zarinpal gateway both funnel through $order->payment_complete(),
 *    so every online/wallet payment lands here with the gateway ref id.
 *  - woocommerce_order_status_completed — fallback for COD orders and orders
 *    completed manually in the admin (also re-runs a failed sync).
 *  - A manual «ارسال/به‌روزرسانی فاکتور حسابفا» action on the order screen.
 *
 * Idempotency — every step is guarded by order meta, so duplicate callbacks
 * and re-runs never create a second invoice or a second receipt:
 *  - _pzh_hesabfa_invoice_number / _pzh_hesabfa_invoice_id
 *  - _pzh_hesabfa_contact_code
 *  - _pzh_hesabfa_paid_wallet / _pzh_hesabfa_paid_gateway /
 *    _pzh_hesabfa_paid_cod / _pzh_hesabfa_paid_status
 *
 * Mapping rules:
 *  - Products → invoice items via the same item-code mapping as the stock
 *    lookup (SKU, or explicit _pzh_hesabfa_code). An unmapped product uses
 *    the configured fallback item code (invoice_fallback_item_code, product
 *    name kept in the description); without a fallback the sync aborts with
 *    an order note (an invoice with a missing item code would be rejected by
 *    the API anyway).
 *  - Shipping → the invoice `freight` field.
 *  - Positive fees and taxes → the invoice `others` array (اضافات). Negative
 *    fees (the wallet-split share) stay OUT of the invoice: the invoice
 *    totals the full order value, and the wallet share is settled as a
 *    receipt from the customer's contact (register_payment below).
 *  - Wallet top-up orders (fee-only) → a single item with the configured
 *    «شارژ کیف پول» item code.
 *  - Amounts are converted from the store unit (Toman) by the configured
 *    currency rate (default 10 → Rial). A final rounding line guarantees the
 *    invoice sums exactly to the order total in the Hesabfa currency.
 *  - Invoice number: base + order id (configurable invoice_number_base),
 *    checked against Hesabfa before use — a colliding number is skipped for
 *    the next free one, because invoice/save EDITS the existing invoice when
 *    the sent number already exists. A re-run after a lost response reuses
 *    the order's own invoice (same Reference → update).
 *  - Customers: logged-in users get a Hesabfa contact created once and cached
 *    in user meta (_pzh_hesabfa_contact_code); guests are looked up by
 *    national ID, otherwise a contact is auto-created (or the configured
 *    default contact code is used).
 *
 * Failures never break the checkout: they are logged (source pzh-hesabfa)
 * and left as an order note; the admin order action re-runs the sync.
 *
 * @package Piazhen
 */

if (!defined('ABSPATH')) {
    exit;
}

/**
 * Whether order→invoice sync is enabled in the settings.
 *
 * @return bool
 */
function pzh_hesabfa_invoice_enabled() {
    return (string) pzh_setting('hesabfa', 'invoice_enabled') === '1';
}

/**
 * Toman → Hesabfa amount multiplier from settings (default 10).
 *
 * @return float
 */
function pzh_hesabfa_invoice_rate() {
    $rate = floatval(pzh_setting('hesabfa', 'invoice_currency_rate'));
    return $rate > 0 ? $rate : 10;
}

/**
 * Convert Persian/Arabic digits in a value to ASCII.
 *
 * @param string $value
 * @return string
 */
function pzh_hesabfa_en_digits($value) {
    $map = array(
        '۰' => '0', '۱' => '1', '۲' => '2', '۳' => '3', '۴' => '4',
        '۵' => '5', '۶' => '6', '۷' => '7', '۸' => '8', '۹' => '9',
        '٠' => '0', '١' => '1', '٢' => '2', '٣' => '3', '٤' => '4',
        '٥' => '5', '٦' => '6', '٧' => '7', '٨' => '8', '٩' => '9',
        '٫' => '.', '٬' => ',',
    );
    return strtr((string) $value, $map);
}

/**
 * Keep only the digits of a value (Persian/Arabic digits converted first).
 * Hesabfa rejects non-numeric phone/national-code values, so contact fields
 * are sent through this before the API call.
 *
 * @param string $value
 * @return string '' when no digit remains.
 */
function pzh_hesabfa_digits_only($value) {
    return preg_replace('/\D+/', '', pzh_hesabfa_en_digits($value));
}

/**
 * Normalized phone number for Hesabfa: digits only, and the +98 / 0098
 * country code rewritten to the leading-zero mobile format (e.g.
 * +989352970353 → 09352970353) so all numbers are stored the same way.
 *
 * @param string $value
 * @return string '' when no digit remains.
 */
function pzh_hesabfa_phone_digits($value) {
    $phone = pzh_hesabfa_digits_only($value);
    if (preg_match('/^(?:0098|98)(9\d{9})$/', $phone, $m)) {
        return '0' . $m[1];
    }
    return $phone;
}

/**
 * Persian label for the order's payment method (for notes / invoice note).
 *
 * @param WC_Order $order
 * @return string
 */
function pzh_hesabfa_payment_method_label($order) {
    switch ($order->get_payment_method()) {
        case 'pzh_wallet':
            return __('کیف پول', 'piazhen');
        case 'WC_ZPal':
            return __('درگاه آنلاین (زرین‌پال)', 'piazhen');
        case 'cod':
            return __('پرداخت در محل', 'piazhen');
    }
    $title = $order->get_payment_method_title();
    return $title !== '' ? $title : (string) $order->get_payment_method();
}

/**
 * Sync one order to Hesabfa: create the invoice when missing, then register
 * the payment. Safe to call repeatedly (idempotent by order meta + a static
 * in-request guard against double fires in the same request).
 *
 * @param int    $order_id
 * @param string $transaction_id Gateway transaction/ref id when known.
 * @return bool True when the invoice exists (or was created) and no error
 *              was thrown.
 */
function pzh_hesabfa_invoice_sync_order($order_id, $transaction_id = '') {
    static $synced = array();

    if (!pzh_hesabfa_invoice_enabled()) {
        return false;
    }

    $order_id = intval($order_id);
    if (!$order_id) {
        return false;
    }
    if (isset($synced[$order_id])) {
        return $synced[$order_id];
    }

    $order = wc_get_order($order_id);
    if (!$order || $order->get_status() === 'trash') {
        return false;
    }

    try {
        $invoice_number = (string) $order->get_meta('_pzh_hesabfa_invoice_number');
        if ($invoice_number === '') {
            $response = pzh_hesabfa_create_invoice($order);
            if (is_wp_error($response)) {
                pzh_hesabfa_sync_failed($order, $response->get_error_message());
                $synced[$order_id] = false;
                return false;
            }
        }
        pzh_hesabfa_register_payment($order, $transaction_id);
        $synced[$order_id] = true;
        return true;
    } catch (Exception $e) {
        pzh_hesabfa_sync_failed($order, $e->getMessage());
        $synced[$order_id] = false;
        return false;
    }
}

/**
 * Log a sync failure and leave a note on the order — never throws.
 *
 * @param WC_Order $order
 * @param string   $message
 */
function pzh_hesabfa_sync_failed($order, $message) {
    if (function_exists('wc_get_logger')) {
        wc_get_logger()->error(
            sprintf('[piazhen hesabfa] sync failed for order #%s: %s', $order->get_id(), $message),
            array('source' => 'pzh-hesabfa')
        );
    }
    $order->add_order_note(sprintf(
        __('ارسال به حسابفا ناموفق بود: %s — پس از رفع مشکل، از منوی «اقدامات سفارش» دوباره ارسال کنید.', 'piazhen'),
        $message
    ));
}

/**
 * Build and save the Hesabfa sales invoice for an order.
 *
 * @param WC_Order $order
 * @return array|WP_Error Success response (Result: Number/Id) or WP_Error.
 */
function pzh_hesabfa_create_invoice($order) {
    if (!PZH_Hesabfa::api_key() || !PZH_Hesabfa::login_token()) {
        return new WP_Error('pzh_hesabfa_auth', __('کلید API یا توکن ورود حسابفا تنظیم نشده است.', 'piazhen'));
    }

    $rate   = pzh_hesabfa_invoice_rate();
    $items  = array();
    $others = array();
    $row    = 0;
    // Sum of negative fees (the wallet-split share). They stay OUT of the
    // invoice `others`: the invoice must total the full order value, and the
    // wallet share is settled as a receipt from the customer's contact in
    // pzh_hesabfa_register_payment().
    $negative_fees = 0.0;

    // Product lines → invoice items (Hesabfa item code = SKU / _pzh_hesabfa_code)
    $fallback_code = trim((string) pzh_setting('hesabfa', 'invoice_fallback_item_code'));
    foreach ($order->get_items() as $item) {
        if (!$item->is_type('line_item')) {
            continue;
        }
        $product_id = $item->get_variation_id() ? $item->get_variation_id() : $item->get_product_id();
        $code       = PZH_Hesabfa::product_code($product_id);
        if ($code === '' && $fallback_code !== '') {
            // Unmapped product → the configured fallback item (product name
            // stays in the description so the accountant can fix the code).
            $code = $fallback_code;
        }
        if ($code === '') {
            return new WP_Error('pzh_hesabfa_item', sprintf(
                __('کد حسابفا برای «%s» تعریف نشده است (کد کالا یا SKU).', 'piazhen'),
                wp_strip_all_tags($item->get_name())
            ));
        }

        $qty        = max(1, intval($item->get_quantity()));
        $subtotal   = (float) $item->get_subtotal(); // pre-discount
        $line_total = (float) $item->get_total();    // post-discount

        $items[] = array(
            'rowNumber'   => ++$row,
            'description' => wp_strip_all_tags($item->get_name()),
            'itemCode'    => $code,
            'quantity'    => $qty,
            'unitPrice'   => round($subtotal * $rate / $qty),
            'discount'    => round(max(0, $subtotal - $line_total) * $rate),
            'tax'         => 0,
        );
    }

    // Positive fees → اضافات. Negative fees (wallet share) are skipped — see
    // $negative_fees above.
    foreach ($order->get_fees() as $fee) {
        $fee_total = (float) $fee->get_total();
        if ($fee_total > 0) {
            $others[] = array(
                'title'  => wp_strip_all_tags($fee->get_name()),
                'amount' => round($fee_total * $rate),
                'add'    => true,
            );
        } elseif ($fee_total < 0) {
            $negative_fees += $fee_total;
        }
    }

    // Taxes → اضافات
    foreach ($order->get_taxes() as $tax) {
        $tax_total = (float) $tax->get_tax_total() + (float) $tax->get_shipping_tax_total();
        if ($tax_total <= 0) {
            continue;
        }
        $others[] = array(
            'title'  => wp_strip_all_tags($tax->get_name()),
            'amount' => round($tax_total * $rate),
            'add'    => true,
        );
    }

    // Fee-only orders (wallet top-up): the fee IS the sold item. Drop the fee
    // additions above so the amount is not counted twice.
    if (empty($items)) {
        $wallet_code = trim((string) pzh_setting('hesabfa', 'invoice_wallet_item_code'));
        if ($wallet_code === '') {
            return new WP_Error('pzh_hesabfa_item', __('سفارش فقط شامل شارژ کیف پول است و «کد کالای شارژ کیف پول» در تنظیمات حسابفا تنظیم نشده است.', 'piazhen'));
        }
        $items  = array(array(
            'rowNumber'   => 1,
            'description' => __('شارژ کیف پول', 'piazhen'),
            'itemCode'    => $wallet_code,
            'quantity'    => 1,
            'unitPrice'   => round((float) $order->get_total() * $rate),
            'discount'    => 0,
            'tax'         => 0,
        ));
        $others = array();
    }

    $freight = round((float) $order->get_shipping_total() * $rate);

    // Rounding correction line — the invoice sums exactly to the order total.
    $items_sum = 0;
    foreach ($items as $it) {
        $items_sum += round($it['quantity'] * $it['unitPrice']) - $it['discount'];
    }
    $others_sum = 0;
    foreach ($others as $o) {
        $others_sum += $o['add'] ? $o['amount'] : -$o['amount'];
    }
    $expected = round(((float) $order->get_total() - $negative_fees) * $rate);
    $diff     = $expected - $items_sum - $freight - $others_sum;
    if ($diff != 0) {
        $others[] = array(
            'title'  => __('گرد کردن مبالغ', 'piazhen'),
            'amount' => abs($diff),
            'add'    => $diff > 0,
        );
    }

    $contact_code = pzh_hesabfa_resolve_contact($order);
    if (is_wp_error($contact_code)) {
        return $contact_code;
    }
    if ($contact_code === '') {
        return new WP_Error('pzh_hesabfa_contact', __('کد شخص حسابفا برای این سفارش مشخص نشد.', 'piazhen'));
    }

    $contact_title = $order->get_formatted_billing_full_name();
    if ($contact_title === '') {
        $contact_title = trim((string) $order->get_billing_company());
    }
    if ($contact_title === '') {
        $contact_title = (string) $order->get_billing_email();
    }

    $invoice = array(
        'reference'    => 'PZ-' . $order->get_id(),
        // current_time('mysql') on purpose: wp_date() is rewritten to Persian
        // digits by wp-parsidate ('۱۴۰۵-۰۹-۱۳ ۰۸:۲۵:۱۹') and Hesabfa rejects
        // those with ErrorCode 100.
        'date'         => current_time('mysql'),
        'dueDate'      => current_time('mysql'),
        'contactCode'  => $contact_code,
        'contactTitle' => $contact_title,
        'note'         => sprintf(
            __('سفارش پیاژن #%s — پرداخت: %s', 'piazhen'),
            $order->get_order_number(),
            pzh_hesabfa_payment_method_label($order)
        ),
        'invoiceType'  => 0, // فروش
        'status'       => intval(pzh_setting('hesabfa', 'invoice_status')),
        'tag'          => 'پیاژن',
        'freight'      => $freight,
        'invoiceItems' => $items,
        'others'       => $others,
    );

    $project = trim((string) pzh_setting('hesabfa', 'invoice_project'));
    if ($project !== '') {
        $invoice['project'] = $project;
    }

    // Unique invoice number. invoice/save EDITS the existing invoice when the
    // sent number already exists, so the candidate (base + order id) is
    // checked against Hesabfa first; a colliding number is skipped for the
    // next free one. A re-run after a lost response reuses this order's own
    // invoice (same Reference → update). Empty base → auto-numbering.
    $number = pzh_hesabfa_invoice_number_for_order($order);
    if (is_wp_error($number)) {
        return $number;
    }
    if ($number !== '') {
        $invoice['number'] = $number;
    }

    $response = PZH_Hesabfa::save_invoice($invoice);
    if (is_wp_error($response)) {
        return $response;
    }

    $number = isset($response['Result']['Number']) ? (string) $response['Result']['Number'] : '';
    if ($number === '') {
        return new WP_Error('pzh_hesabfa_invoice', __('حسابفا شماره فاکتور را برنگرداند.', 'piazhen'));
    }

    $order->update_meta_data('_pzh_hesabfa_invoice_number', $number);
    if (isset($response['Result']['Id'])) {
        $order->update_meta_data('_pzh_hesabfa_invoice_id', (string) $response['Result']['Id']);
    }
    $order->update_meta_data('_pzh_hesabfa_contact_code', $contact_code);
    $order->add_order_note(sprintf(
        __('فاکتور حسابفا به شماره %s برای این سفارش ثبت شد.', 'piazhen'),
        pzh_fa_num($number)
    ));
    $order->save();

    return $response;
}

/**
 * A Hesabfa invoice number for the order that never collides with an
 * existing Hesabfa invoice.
 *
 * The candidate (base + order id, or base . order id for a non-numeric base)
 * is checked against Hesabfa with invoice/get before use: if that number
 * already belongs to another invoice it is skipped for the next free one,
 * because invoice/save would EDIT the existing invoice. If the existing
 * invoice is this order's own (same Reference — e.g. a re-run after a lost
 * response), the number is returned so invoice/save updates it instead of
 * creating a sibling.
 *
 * Empty invoice_number_base → '' → Hesabfa auto-numbering (unchanged).
 *
 * @param WC_Order $order
 * @return string|WP_Error Number, '' for auto-numbering, WP_Error on failure.
 */
function pzh_hesabfa_invoice_number_for_order($order) {
    $number_base = trim((string) pzh_setting('hesabfa', 'invoice_number_base'));
    if ($number_base === '') {
        return '';
    }

    $numeric   = ctype_digit($number_base);
    $suffix    = intval($order->get_id());
    $reference = 'PZ-' . $order->get_id();

    // 10 attempts: one collision (e.g. a manually created invoice) is normal;
    // more means the base overlaps a run of existing numbers and the admin
    // should raise it in the settings.
    for ($attempt = 0; $attempt < 10; $attempt++) {
        $candidate = $numeric
            ? (string) (intval($number_base) + $suffix)
            : $number_base . $suffix;

        $existing = PZH_Hesabfa::get_invoice($candidate);
        if (is_wp_error($existing)) {
            return $existing;
        }
        if ($existing === null) {
            return $candidate; // free
        }
        if (isset($existing['Reference']) && (string) $existing['Reference'] === $reference) {
            return $candidate; // this order's own invoice → update it
        }
        $suffix++;
    }

    return new WP_Error('pzh_hesabfa_number', sprintf(
        __('هیچ شماره خالی‌ای از «%s» به بعد در حسابفا پیدا نشد — «پایه شماره فاکتور» را بزرگ‌تر کنید.', 'piazhen'),
        $number_base
    ));
}

/**
 * Hesabfa contact code for the order's customer.
 *
 * Resolution order: cached per-user contact → national-ID / mobile lookup in
 * Hesabfa → configured default contact → auto-created contact (per the
 * setting).
 *
 * @param WC_Order $order
 * @return string|WP_Error Contact code, or WP_Error when it can't be resolved.
 */
function pzh_hesabfa_resolve_contact($order) {
    $user_id = intval($order->get_customer_id());

    if ($user_id) {
        $cached = trim((string) get_user_meta($user_id, '_pzh_hesabfa_contact_code', true));
        if ($cached !== '') {
            return $cached;
        }
    }

    // Best-effort dedupe: look the customer up by national ID, then by mobile.
    $national_id = pzh_hesabfa_digits_only((string) $order->get_meta('billing_national_id'));
    if ($national_id !== '') {
        $found = PZH_Hesabfa::find_contact('NationalCode', $national_id);
        if ($found !== '') {
            if ($user_id) {
                update_user_meta($user_id, '_pzh_hesabfa_contact_code', $found);
            }
            return $found;
        }
    }
    $phone = pzh_hesabfa_phone_digits((string) $order->get_billing_phone());
    if ($phone !== '') {
        $found = PZH_Hesabfa::find_contact('Mobile', $phone);
        if ($found !== '') {
            if ($user_id) {
                update_user_meta($user_id, '_pzh_hesabfa_contact_code', $found);
            }
            return $found;
        }
    }

    $default = trim((string) pzh_setting('hesabfa', 'invoice_contact'));
    if ($default !== '') {
        return $default;
    }

    if ((string) pzh_setting('hesabfa', 'invoice_contact_auto') !== '1') {
        return new WP_Error('pzh_hesabfa_contact', __('شخص حسابفا برای مشتری پیدا نشد — «کد شخص پیش‌فرض» را در تنظیمات حسابفا وارد کنید یا «ساخت خودکار شخص» را فعال کنید.', 'piazhen'));
    }

    $response = PZH_Hesabfa::save_contact(pzh_hesabfa_build_contact($order, $national_id));
    if (is_wp_error($response)) {
        return $response;
    }
    $code = isset($response['Result']['Code']) ? (string) $response['Result']['Code'] : '';
    if ($code === '') {
        return new WP_Error('pzh_hesabfa_contact', __('حسابفا کد شخص را برنگرداند.', 'piazhen'));
    }
    if ($user_id) {
        update_user_meta($user_id, '_pzh_hesabfa_contact_code', $code);
    }
    return $code;
}

/**
 * Contact payload for contact/save, from the order's billing data.
 *
 * @param WC_Order $order
 * @param string   $national_id ASCII-normalized national ID ('' when missing).
 * @return array
 */
function pzh_hesabfa_build_contact($order, $national_id = '') {
    $phone = pzh_hesabfa_phone_digits((string) $order->get_billing_phone());

    $contact = array(
        'name'         => pzh_hesabfa_contact_name($order),
        'firstName'    => (string) $order->get_billing_first_name(),
        'lastName'     => (string) $order->get_billing_last_name(),
        'contactType'  => 1, // حقیقی
        'nationalCode' => pzh_hesabfa_digits_only($national_id),
        'email'        => (string) $order->get_billing_email(),
        'address'      => trim((string) $order->get_billing_address_1() . ' ' . (string) $order->get_billing_address_2()),
        'city'         => (string) $order->get_billing_city(),
        'state'        => (string) $order->get_billing_state(),
        'postalCode'   => pzh_hesabfa_digits_only((string) $order->get_billing_postcode()),
        'isCustomer'   => true,
        'isVendor'     => false,
        'tag'          => intval($order->get_customer_id()) ? 'پیاژن' : 'پیاژن-مهمان',
        'active'       => true,
    );

    // Phone is sent digits-only (Hesabfa rejects e.g. "0912-345-6789" with
    // [199] Phone-Must-Be-Number) and dropped entirely when nothing is left.
    if ($phone !== '') {
        $contact['mobile'] = $phone;
        $contact['phone']  = $phone;
    }

    return $contact;
}

/**
 * Contact display name from the order's billing data.
 *
 * @param WC_Order $order
 * @return string
 */
function pzh_hesabfa_contact_name($order) {
    $company = trim((string) $order->get_billing_company());
    if ($company !== '') {
        return $company;
    }
    $name = trim((string) $order->get_billing_first_name() . ' ' . (string) $order->get_billing_last_name());
    if ($name !== '') {
        return $name;
    }
    if ((string) $order->get_billing_email() !== '') {
        return (string) $order->get_billing_email();
    }
    $phone = pzh_hesabfa_en_digits((string) $order->get_billing_phone());
    if ($phone !== '') {
        return __('مشتری ', 'piazhen') . $phone;
    }
    return sprintf(__('مشتری سفارش %s', 'piazhen'), $order->get_order_number());
}

/**
 * Register the payment(s) against the invoice created for the order.
 *
 * Each part is guarded by its own meta, so a re-run only completes what is
 * missing. Per the settings, receipts are recorded (bank/cash/contact) or the
 * invoice is simply marked paid.
 *
 * @param WC_Order $order
 * @param string   $transaction_id Gateway ref id when known.
 * @return bool True when everything that could be recorded was recorded.
 */
function pzh_hesabfa_register_payment($order, $transaction_id = '') {
    $invoice_number = (string) $order->get_meta('_pzh_hesabfa_invoice_number');
    if ($invoice_number === '') {
        return false;
    }

    $mode = (string) pzh_setting('hesabfa', 'invoice_payment_mode');
    if ($mode === 'none') {
        return true;
    }

    // Mark-paid only (no receipts)
    if ($mode === 'paidstatus') {
        if ($order->get_meta('_pzh_hesabfa_paid_status')) {
            return true;
        }
        $response = PZH_Hesabfa::mark_invoice_paid($invoice_number, true);
        if (is_wp_error($response)) {
            $order->add_order_note(sprintf(
                __('علامت‌گذاری «پرداخت‌شده» فاکتور حسابفا ناموفق بود: %s', 'piazhen'),
                $response->get_error_message()
            ));
            return false;
        }
        $order->update_meta_data('_pzh_hesabfa_paid_status', '1');
        $order->add_order_note(__('فاکتور حسابفا به عنوان پرداخت‌شده علامت‌گذاری شد.', 'piazhen'));
        $order->save();
        return true;
    }

    // savepayment mode — record real receipts per payment source
    $rate = pzh_hesabfa_invoice_rate();

    $negative_fees = 0.0;
    foreach ($order->get_fees() as $fee) {
        $fee_total = (float) $fee->get_total();
        if ($fee_total < 0) {
            $negative_fees += $fee_total;
        }
    }
    $wallet_share = round(-$negative_fees * $rate);

    $method = $order->get_payment_method();
    $gateway_share = 0;
    $cod_share     = 0;
    if ($method === 'cod') {
        $cod_share = round((float) $order->get_total() * $rate);
    } elseif ($method === 'pzh_wallet') {
        // Whole amount settled from the wallet — incl. a share of a previous
        // split payment that this payment covers (the invoice totals the full
        // order value, see pzh_hesabfa_create_invoice()).
        $wallet_share = round(((float) $order->get_total() - $negative_fees) * $rate);
    } elseif ($method === 'WC_ZPal') {
        // Pure gateway, or the gateway share of a split payment (the order
        // total was reduced by the wallet's negative fee).
        $gateway_share = round((float) $order->get_total() * $rate);
    }

    $date   = current_time('mysql'); // ASCII digits — see pzh_hesabfa_create_invoice()
    $prefix = 'PZ-' . $order->get_id();
    $ok     = true;

    // Wallet share — settled as a credit receipt from the customer's contact
    // (the wallet was paid earlier via a top-up order).
    if ($wallet_share > 0 && !$order->get_meta('_pzh_hesabfa_paid_wallet')) {
        $contact_code = (string) $order->get_meta('_pzh_hesabfa_contact_code');
        if ($contact_code === '') {
            $order->add_order_note(__('سهم کیف پول ثبت نشد: کد شخص حسابفا برای این سفارش موجود نیست.', 'piazhen'));
            $ok = false;
        } else {
            $response = PZH_Hesabfa::save_payment(array(
                'type'              => 0,
                'number'            => $invoice_number,
                'contactCode'       => $contact_code,
                'date'              => $date,
                'amount'            => $wallet_share,
                'transactionNumber' => $prefix . '-W',
                'description'       => sprintf(__('تسویه کیف پول — سفارش #%s', 'piazhen'), $order->get_order_number()),
                'transactionFee'    => 0,
            ));
            if (is_wp_error($response)) {
                $order->add_order_note(sprintf(
                    __('ثبت سهم کیف پول (%s) در حسابفا ناموفق بود: %s', 'piazhen'),
                    pzh_fa_num(number_format($wallet_share)),
                    $response->get_error_message()
                ));
                $ok = false;
            } else {
                $order->update_meta_data('_pzh_hesabfa_paid_wallet', '1');
                $order->add_order_note(sprintf(
                    __('سهم کیف پول (%s) به عنوان دریافت از مشتری در فاکتور حسابفا ثبت شد.', 'piazhen'),
                    pzh_fa_num(number_format($wallet_share))
                ));
            }
        }
    }

    // Gateway share — bank receipt.
    if ($gateway_share > 0 && !$order->get_meta('_pzh_hesabfa_paid_gateway')) {
        $bank_code = trim((string) pzh_setting('hesabfa', 'invoice_bank_code'));
        if ($bank_code === '') {
            $order->add_order_note(__('دریافت درگاه ثبت نشد: «کد بانک پرداخت آنلاین» در تنظیمات حسابفا خالی است.', 'piazhen'));
            $ok = false;
        } else {
            $ref      = trim((string) $transaction_id);
            $response = PZH_Hesabfa::save_payment(array(
                'type'              => 0,
                'number'            => $invoice_number,
                'bankCode'          => $bank_code,
                'date'              => $date,
                'amount'            => $gateway_share,
                'transactionNumber' => $ref !== '' ? 'ZP-' . $ref : $prefix . '-G',
                'description'       => sprintf(__('پرداخت آنلاین — سفارش #%s', 'piazhen'), $order->get_order_number()),
                'transactionFee'    => 0,
            ));
            if (is_wp_error($response)) {
                $order->add_order_note(sprintf(
                    __('ثبت دریافت درگاه (%s) در حسابفا ناموفق بود: %s', 'piazhen'),
                    pzh_fa_num(number_format($gateway_share)),
                    $response->get_error_message()
                ));
                $ok = false;
            } else {
                $order->update_meta_data('_pzh_hesabfa_paid_gateway', '1');
                $order->add_order_note(sprintf(
                    __('دریافت درگاه (%s) در فاکتور حسابفا ثبت شد.', 'piazhen'),
                    pzh_fa_num(number_format($gateway_share))
                ));
            }
        }
    }

    // COD share — cash receipt (the order was completed = money collected).
    if ($cod_share > 0 && !$order->get_meta('_pzh_hesabfa_paid_cod')) {
        $cash_code = trim((string) pzh_setting('hesabfa', 'invoice_cash_code'));
        if ($cash_code === '') {
            $order->add_order_note(__('دریافت نقدی ثبت نشد: «کد صندوق پرداخت در محل» در تنظیمات حسابفا خالی است.', 'piazhen'));
            $ok = false;
        } else {
            $response = PZH_Hesabfa::save_payment(array(
                'type'              => 0,
                'number'            => $invoice_number,
                'cashCode'          => $cash_code,
                'date'              => $date,
                'amount'            => $cod_share,
                'transactionNumber' => $prefix . '-COD',
                'description'       => sprintf(__('پرداخت در محل — سفارش #%s', 'piazhen'), $order->get_order_number()),
                'transactionFee'    => 0,
            ));
            if (is_wp_error($response)) {
                $order->add_order_note(sprintf(
                    __('ثبت دریافت نقدی (%s) در حسابفا ناموفق بود: %s', 'piazhen'),
                    pzh_fa_num(number_format($cod_share)),
                    $response->get_error_message()
                ));
                $ok = false;
            } else {
                $order->update_meta_data('_pzh_hesabfa_paid_cod', '1');
                $order->add_order_note(sprintf(
                    __('دریافت نقدی (%s) در فاکتور حسابفا ثبت شد.', 'piazhen'),
                    pzh_fa_num(number_format($cod_share))
                ));
            }
        }
    }

    $order->save();
    return $ok;
}

// ============================================================================
// Hooks
// ============================================================================

/**
 * Online/wallet payments — the wallet gateway and the Zarinpal gateway both
 * call $order->payment_complete(), which fires this hook with the gateway's
 * transaction id as the second argument.
 */
add_action('woocommerce_payment_complete', function ($order_id, $transaction_id) {
    pzh_hesabfa_invoice_sync_order($order_id, (string) $transaction_id);
}, 20, 2);

/**
 * Fallback trigger — COD orders get completed in the admin, and this also
 * re-runs a sync that failed earlier (e.g. an API outage during payment).
 */
add_action('woocommerce_order_status_completed', function ($order_id, $order = null) {
    pzh_hesabfa_invoice_sync_order($order_id, '');
}, 20, 2);

/**
 * Manual «ارسال/به‌روزرسانی فاکتور حسابفا» action in the order screen
 * Actions dropdown (also re-registers missing payment receipts).
 */
add_filter('woocommerce_order_actions', function ($actions) {
    $actions['pzh_hesabfa_sync'] = __('ارسال/به‌روزرسانی فاکتور حسابفا', 'piazhen');
    return $actions;
});

add_action('woocommerce_order_action_pzh_hesabfa_sync', function ($order) {
    if (!pzh_hesabfa_invoice_enabled()) {
        $order->add_order_note(__('همگام‌سازی حسابفا غیرفعال است (تنظیمات پیاژن → حسابفا).', 'piazhen'));
        return;
    }
    pzh_hesabfa_invoice_sync_order($order->get_id(), '');
});
