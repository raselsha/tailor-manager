<?php
defined('ABSPATH') || exit;

/**
 * PortPOS online payments (API v2): the shop's customer opens a payment link
 * for an order, pays the current due on PortPOS's own payment page, and the
 * payment lands in the shop's own PortPOS merchant account and on the order.
 *
 * Flow:
 *   1. Each order gets a permanent link /?tmr_pay={token}. Opening it shows a
 *      small page with the due and one "pay" button — no invoice is created
 *      just by opening the link (WhatsApp/Messenger link previews open links
 *      too, and must not create invoices).
 *   2. The button (&go=1) creates a PortPOS invoice for the due at that moment
 *      and redirects to PortPOS's payment page (data.action.url).
 *   3. PortPOS posts an IPN to /wp-json/tailor-manager/v1/portpos-ipn; the IPN
 *      is checked back with PortPOS's own validation endpoint before anything
 *      is trusted. The customer's return to /?tmr_pay_return={token} checks
 *      the invoice too (covers a missed or late IPN).
 *   4. A paid invoice becomes one order_payment cash-book entry (method
 *      portpos), recorded once per invoice no matter how many times either
 *      path reports it.
 *
 * Order meta: _tmr_pay_token, _tmr_portpos_invoices (invoice_id => amount, created, url).
 */
class TMR_PortPOS
{
    const OPTION    = 'tmr_portpos_settings';
    const API_LIVE  = 'https://api.portpos.com/payment/v2/invoice';
    const API_TEST  = 'https://api-sandbox.portpos.com/payment/v2/invoice';
    const REST_NS   = 'tailor-manager/v1';
    const LAST_ERROR_OPTION = 'tmr_portpos_last_error';
    const REUSE_SEC = 1800;

    public function __construct()
    {
        add_action('init', array($this, 'maybe_handle_public'), 99);
        add_action('rest_api_init', array($this, 'register_rest'));
        add_action('wp_ajax_tmr_portpos_save', array($this, 'ajax_save'));
    }

    /* ---------------------------------------------------------------- */
    /* Settings                                                           */
    /* ---------------------------------------------------------------- */

    public static function settings()
    {
        $s = get_option(self::OPTION, array());
        if (!is_array($s)) {
            $s = array();
        }
        return array(
            'enabled'    => !empty($s['enabled']),
            'mode'       => isset($s['mode']) && 'live' === $s['mode'] ? 'live' : 'sandbox',
            'app_key'    => isset($s['app_key']) ? (string) $s['app_key'] : '',
            'secret_key' => isset($s['secret_key']) ? (string) $s['secret_key'] : '',
            'email'      => isset($s['email']) ? (string) $s['email'] : '',
            'city'       => isset($s['city']) && '' !== $s['city'] ? (string) $s['city'] : 'Dhaka',
            'zipcode'    => isset($s['zipcode']) && '' !== $s['zipcode'] ? (string) $s['zipcode'] : '1000',
        );
    }

    public static function is_enabled()
    {
        $s = self::settings();
        return $s['enabled'] && '' !== $s['app_key'] && '' !== $s['secret_key'];
    }

    private static function api_base()
    {
        return 'live' === self::settings()['mode'] ? self::API_LIVE : self::API_TEST;
    }

    /* ---------------------------------------------------------------- */
    /* Links                                                              */
    /* ---------------------------------------------------------------- */

    public static function token($order_id)
    {
        $token = (string) get_post_meta($order_id, '_tmr_pay_token', true);
        if ('' === $token) {
            $token = strtolower(wp_generate_password(24, false, false));
            update_post_meta($order_id, '_tmr_pay_token', $token);
        }
        return $token;
    }

    public static function pay_url($order_id)
    {
        return add_query_arg('tmr_pay', self::token($order_id), home_url('/'));
    }

    private static function order_by_token($token)
    {
        $token = preg_replace('/[^a-z0-9]/', '', strtolower((string) $token));
        if (strlen($token) < 16) {
            return 0;
        }
        $ids = get_posts(array(
            'post_type'      => TMR_Order_Post_Type::POST_TYPE,
            'post_status'    => 'publish',
            'posts_per_page' => 1,
            'fields'         => 'ids',
            'meta_key'       => '_tmr_pay_token',
            'meta_value'     => $token,
            'no_found_rows'  => true,
        ));
        return $ids ? (int) $ids[0] : 0;
    }

    /* ---------------------------------------------------------------- */
    /* API                                                                */
    /* ---------------------------------------------------------------- */

    private static function auth_header()
    {
        $s = self::settings();
        return 'Bearer ' . base64_encode($s['app_key'] . ':' . md5($s['secret_key'] . time()));
    }

    /**
     * @return array|WP_Error decoded JSON body
     */
    private static function request($method, $url, $body = null)
    {
        $args = array(
            'method'  => $method,
            'timeout' => 25,
            'headers' => array(
                'Authorization' => self::auth_header(),
                'Content-Type'  => 'application/json',
                'Accept'        => 'application/json',
            ),
        );
        if (null !== $body) {
            $args['body'] = wp_json_encode($body);
        }

        $response = wp_remote_request($url, $args);
        if (is_wp_error($response)) {
            self::remember_error($response->get_error_message());
            return $response;
        }

        $code = (int) wp_remote_retrieve_response_code($response);
        $data = json_decode(wp_remote_retrieve_body($response), true);

        if ($code < 200 || $code >= 300 || !is_array($data)) {
            $message = is_array($data) ? self::error_text($data) : '';
            $error   = sprintf('PortPOS %d%s', $code, '' !== $message ? ': ' . $message : '');
            self::remember_error($error);
            return new WP_Error('tmr_portpos_http', $error);
        }

        delete_option(self::LAST_ERROR_OPTION);
        return $data;
    }

    /**
     * The last failed PortPOS call, shown on the settings card — a customer
     * only sees "try again later", so this is how the shop finds out why
     * (wrong keys, sandbox keys in live mode, PortPOS down, ...).
     */
    private static function remember_error($message)
    {
        update_option(self::LAST_ERROR_OPTION, array(
            'time'    => current_time('mysql'),
            'message' => sanitize_text_field((string) $message),
        ), false);
    }

    /**
     * PortPOS doesn't document its error body, so collect whatever text it sends.
     */
    private static function error_text(array $data)
    {
        $parts = array();
        array_walk_recursive($data, function ($value, $key) use (&$parts) {
            if (is_string($value) && in_array($key, array('message', 'error', 'errors', 'detail', 'reason'), true)) {
                $parts[] = $value;
            }
        });
        return implode(' · ', array_slice(array_unique($parts), 0, 3));
    }

    private static function clip($text, $min, $max, $fallback)
    {
        $text = trim(preg_replace('/\s+/u', ' ', wp_strip_all_tags((string) $text)));
        $len  = function_exists('mb_strlen') ? mb_strlen($text) : strlen($text);
        if ($len < $min) {
            return $fallback;
        }
        return function_exists('mb_substr') ? mb_substr($text, 0, $max) : substr($text, 0, $max);
    }

    /**
     * @return array{invoice_id:string,url:string}|WP_Error
     */
    public static function create_invoice($order_id, $amount)
    {
        $s           = self::settings();
        $token       = self::token($order_id);
        $customer_id = (int) get_post_meta($order_id, '_tmr_customer_id', true);
        $shop        = (string) get_option('tmr_shop_name', get_bloginfo('name'));
        $phone       = $customer_id ? preg_replace('/[^0-9+]/', '', (string) TMR_Customer_Post_Type::get_phone($customer_id)) : '';
        if (strlen($phone) < 9) {
            $phone = preg_replace('/[^0-9+]/', '', (string) get_option('tmr_shop_phone', ''));
        }
        $email = is_email($s['email']) ? $s['email'] : get_option('admin_email');
        $address = $customer_id ? (string) get_post_meta($customer_id, '_tmr_address', true) : '';
        if ('' === trim($address)) {
            $address = (string) get_option('tmr_shop_address', '');
        }
        $order_no = TMR_Orders_Panel::get_order_number($order_id);

        $body = array(
            'order'   => array(
                'amount'       => number_format((float) $amount, 2, '.', ''),
                'currency'     => 'BDT',
                'redirect_url' => add_query_arg('tmr_pay_return', $token, home_url('/')),
                'ipn_url'      => rest_url(self::REST_NS . '/portpos-ipn'),
                'reference'    => 'TMR-' . $order_id . '-' . time(),
                'validity'     => 86400,
            ),
            'product' => array(
                'name'        => self::clip(sprintf('Order #%s', $order_no), 3, 150, 'Tailor order'),
                'description' => self::clip($shop . ' — ' . TMR_Orders_Panel::dress_summary($order_id), 3, 300, 'Tailoring order'),
            ),
            'billing' => array(
                'customer' => array(
                    'name'    => self::clip($customer_id ? get_the_title($customer_id) : '', 2, 50, 'Customer'),
                    'email'   => $email,
                    'phone'   => substr($phone, 0, 15),
                    'address' => array(
                        'street'  => self::clip($address, 2, 200, $s['city']),
                        'city'    => self::clip($s['city'], 2, 200, 'Dhaka'),
                        'state'   => self::clip($s['city'], 2, 50, 'Dhaka'),
                        'zipcode' => self::clip($s['zipcode'], 3, 8, '1000'),
                        'country' => 'BD',
                    ),
                ),
            ),
        );

        $data = self::request('POST', self::api_base(), $body);
        if (is_wp_error($data)) {
            return $data;
        }

        $invoice = isset($data['data']['invoice_id']) ? (string) $data['data']['invoice_id'] : '';
        $url     = isset($data['data']['action']['url']) ? (string) $data['data']['action']['url'] : '';
        if ('' === $invoice || '' === $url) {
            return new WP_Error('tmr_portpos_shape', 'PortPOS did not return an invoice.');
        }

        $invoices = self::invoices($order_id);
        $invoices[$invoice] = array('amount' => round((float) $amount, 2), 'created' => time(), 'url' => $url);
        update_post_meta($order_id, '_tmr_portpos_invoices', $invoices);

        return array('invoice_id' => $invoice, 'url' => $url);
    }

    private static function invoices($order_id)
    {
        $invoices = get_post_meta($order_id, '_tmr_portpos_invoices', true);
        return is_array($invoices) ? $invoices : array();
    }

    /**
     * Asks PortPOS for an invoice's state. "ACCEPTED" is the only paid state
     * PortPOS's documentation shows, so nothing else is treated as paid.
     *
     * @return array{paid:bool,status:string,amount:float}|WP_Error
     */
    public static function check($invoice_id, $amount = null)
    {
        $invoice_id = preg_replace('/[^A-Za-z0-9]/', '', (string) $invoice_id);
        $url = null === $amount
            ? self::api_base() . '/' . rawurlencode($invoice_id)
            : self::api_base() . '/ipn/' . rawurlencode($invoice_id) . '/' . rawurlencode(number_format((float) $amount, 2, '.', ''));

        $data = self::request('GET', $url);
        if (is_wp_error($data)) {
            return $data;
        }

        $status = isset($data['data']['order']['status']) ? strtoupper((string) $data['data']['order']['status']) : '';
        return array(
            'paid'   => 'ACCEPTED' === $status && isset($data['data']['invoice_id']) && (string) $data['data']['invoice_id'] === $invoice_id,
            'status' => $status,
            'amount' => isset($data['data']['order']['amount']) ? (float) $data['data']['order']['amount'] : 0.0,
        );
    }

    /**
     * Writes a confirmed invoice onto its order exactly once.
     *
     * @return bool true when this call recorded it
     */
    private static function record($order_id, $invoice_id, $amount)
    {
        // add_post_meta(..., unique=true) refuses a second copy, so whichever of
        // IPN/return gets here first records the payment and the other stops.
        if (!add_post_meta($order_id, '_tmr_portpos_paid_' . $invoice_id, time(), true)) {
            return false;
        }
        if (TMR_Txn_Post_Type::find(array('portpos_invoice' => $invoice_id), 1)) {
            return false;
        }

        $result = TMR_Order_Payments::record_payment(
            $order_id,
            $amount,
            'portpos',
            current_time('Y-m-d'),
            sprintf('PortPOS %s', $invoice_id),
            array('portpos_invoice' => $invoice_id)
        );
        return !is_wp_error($result);
    }

    /**
     * Checks every unsettled invoice on an order and records the paid ones.
     *
     * @return float amount newly recorded
     */
    public static function settle_order($order_id)
    {
        $recorded = 0.0;
        foreach (self::invoices($order_id) as $invoice_id => $info) {
            if (get_post_meta($order_id, '_tmr_portpos_paid_' . $invoice_id, true)) {
                continue;
            }
            $state = self::check($invoice_id);
            if (!is_wp_error($state) && $state['paid'] && self::record($order_id, $invoice_id, (float) $info['amount'])) {
                $recorded += (float) $info['amount'];
            }
        }
        return $recorded;
    }

    /* ---------------------------------------------------------------- */
    /* IPN                                                                */
    /* ---------------------------------------------------------------- */

    public function register_rest()
    {
        register_rest_route(self::REST_NS, '/portpos-ipn', array(
            'methods'             => array('POST', 'GET'),
            'callback'            => array($this, 'rest_ipn'),
            // Public by design (PortPOS calls it); nothing posted here is trusted
            // until PortPOS's own validation endpoint confirms it.
            'permission_callback' => '__return_true',
        ));
    }

    public function rest_ipn(WP_REST_Request $request)
    {
        $invoice_id = preg_replace('/[^A-Za-z0-9]/', '', (string) $request->get_param('invoice'));
        if ('' === $invoice_id || !self::is_enabled()) {
            return new WP_REST_Response(array('ok' => false), 200);
        }

        $order_ids = get_posts(array(
            'post_type'      => TMR_Order_Post_Type::POST_TYPE,
            'post_status'    => 'publish',
            'posts_per_page' => 1,
            'fields'         => 'ids',
            'meta_query'     => array(array('key' => '_tmr_portpos_invoices', 'value' => '"' . $invoice_id . '"', 'compare' => 'LIKE')),
            'no_found_rows'  => true,
        ));
        $order_id = $order_ids ? (int) $order_ids[0] : 0;
        $invoices = $order_id ? self::invoices($order_id) : array();

        if (!$order_id || !isset($invoices[$invoice_id])) {
            return new WP_REST_Response(array('ok' => false), 200);
        }

        $amount = (float) $invoices[$invoice_id]['amount'];
        $state  = self::check($invoice_id, $amount);
        $paid   = !is_wp_error($state) && $state['paid'];

        if ($paid) {
            self::record($order_id, $invoice_id, $amount);
        }

        return new WP_REST_Response(array('ok' => $paid), 200);
    }

    /* ---------------------------------------------------------------- */
    /* Customer-facing pages                                              */
    /* ---------------------------------------------------------------- */

    public function maybe_handle_public()
    {
        if (isset($_GET['tmr_pay'])) {
            $this->handle_pay(sanitize_text_field(wp_unslash($_GET['tmr_pay'])), !empty($_GET['go']));
        } elseif (isset($_GET['tmr_pay_return'])) {
            $this->handle_return(sanitize_text_field(wp_unslash($_GET['tmr_pay_return'])));
        }
    }

    private function handle_pay($token, $go)
    {
        $order_id = self::order_by_token($token);
        if (!$order_id) {
            self::page(__('লিংকটি সঠিক নয়', 'tailor-manager'), '<p>' . esc_html__('এই পেমেন্ট লিংকটি খুঁজে পাওয়া যায়নি। দোকানে যোগাযোগ করুন।', 'tailor-manager') . '</p>');
        }

        $due = (float) get_post_meta($order_id, '_tmr_due', true);
        $head = self::order_head($order_id);

        if ($due <= 0) {
            self::page(__('পরিশোধিত', 'tailor-manager'), $head . '<p class="tmr-pay-ok">' . esc_html__('এই অর্ডারের কোনো টাকা বাকি নেই। ধন্যবাদ!', 'tailor-manager') . '</p>');
        }
        if (!self::is_enabled()) {
            self::page(__('অনলাইন পেমেন্ট বন্ধ', 'tailor-manager'), $head . '<p>' . esc_html__('এই মুহূর্তে অনলাইনে টাকা নেওয়া হচ্ছে না। দোকানে যোগাযোগ করুন।', 'tailor-manager') . '</p>');
        }

        if (!$go) {
            $button = '<a class="tmr-pay-btn" href="' . esc_url(add_query_arg(array('tmr_pay' => self::token($order_id), 'go' => 1), home_url('/'))) . '">'
                . esc_html(sprintf(
                    /* translators: %s: amount */
                    __('%s পরিশোধ করুন', 'tailor-manager'),
                    TMR_Panel_Shell::format_money($due)
                )) . '</a>';
            self::page(__('অনলাইনে পেমেন্ট', 'tailor-manager'), $head
                . '<div class="tmr-pay-due"><span>' . esc_html__('বাকি', 'tailor-manager') . '</span><strong>' . esc_html(TMR_Panel_Shell::format_money($due)) . '</strong></div>'
                . $button
                . '<p class="tmr-pay-note">' . esc_html__('PortPOS-এর নিরাপদ পেমেন্ট পেজে যাবেন — সেখানে আপনার সুবিধামতো মাধ্যমে টাকা দিতে পারবেন।', 'tailor-manager') . '</p>');
        }

        // Reuse a recent unpaid invoice for the same amount instead of piling up new ones.
        foreach (array_reverse(self::invoices($order_id), true) as $invoice_id => $info) {
            if (abs((float) $info['amount'] - $due) < 0.01 && (time() - (int) $info['created']) < self::REUSE_SEC && !get_post_meta($order_id, '_tmr_portpos_paid_' . $invoice_id, true)) {
                wp_redirect($info['url']); // phpcs:ignore -- external PortPOS payment page
                exit;
            }
        }

        $invoice = self::create_invoice($order_id, $due);
        if (is_wp_error($invoice)) {
            self::page(__('পেমেন্ট শুরু করা যায়নি', 'tailor-manager'), $head . '<p>' . esc_html__('এই মুহূর্তে পেমেন্ট পেজ খোলা যাচ্ছে না। একটু পরে আবার চেষ্টা করুন, অথবা দোকানে যোগাযোগ করুন।', 'tailor-manager') . '</p>');
        }

        wp_redirect($invoice['url']); // phpcs:ignore -- external PortPOS payment page
        exit;
    }

    private function handle_return($token)
    {
        $order_id = self::order_by_token($token);
        if (!$order_id) {
            self::page(__('লিংকটি সঠিক নয়', 'tailor-manager'), '<p>' . esc_html__('এই পেমেন্ট লিংকটি খুঁজে পাওয়া যায়নি। দোকানে যোগাযোগ করুন।', 'tailor-manager') . '</p>');
        }

        $recorded = self::is_enabled() ? self::settle_order($order_id) : 0;
        $due      = (float) get_post_meta($order_id, '_tmr_due', true);
        $head     = self::order_head($order_id);
        $paid_any = false;
        foreach (array_keys(self::invoices($order_id)) as $invoice_id) {
            if (get_post_meta($order_id, '_tmr_portpos_paid_' . $invoice_id, true)) {
                $paid_any = true;
            }
        }

        if ($recorded > 0 || ($paid_any && $due <= 0)) {
            $body = $head . '<p class="tmr-pay-ok">' . esc_html__('ধন্যবাদ! আপনার পেমেন্ট পাওয়া গেছে।', 'tailor-manager') . '</p>';
            $body .= '<div class="tmr-pay-due"><span>' . esc_html__('এখন বাকি', 'tailor-manager') . '</span><strong>' . esc_html(TMR_Panel_Shell::format_money(max(0, $due))) . '</strong></div>';
            self::page(__('পেমেন্ট সফল', 'tailor-manager'), $body);
        }

        self::page(__('পেমেন্ট নিশ্চিত হয়নি', 'tailor-manager'), $head
            . '<p>' . esc_html__('আপনার পেমেন্ট এখনো নিশ্চিত হয়নি। টাকা কেটে থাকলে কয়েক মিনিটের মধ্যে নিজে থেকেই জমা হয়ে যাবে — না হলে দোকানে যোগাযোগ করুন।', 'tailor-manager') . '</p>'
            . '<a class="tmr-pay-btn tmr-pay-btn--ghost" href="' . esc_url(self::pay_url($order_id)) . '">' . esc_html__('আবার চেষ্টা করুন', 'tailor-manager') . '</a>');
    }

    private static function order_head($order_id)
    {
        $customer_id = (int) get_post_meta($order_id, '_tmr_customer_id', true);
        return '<div class="tmr-pay-order">'
            . '<span>' . esc_html(sprintf(
                /* translators: %s: order number */
                __('অর্ডার #%s', 'tailor-manager'),
                TMR_Orders_Panel::get_order_number($order_id)
            )) . '</span>'
            . ($customer_id ? '<strong>' . esc_html(get_the_title($customer_id)) . '</strong>' : '')
            . '</div>';
    }

    /**
     * Standalone, theme-independent page for the customer (they are never
     * logged in), then ends the request.
     */
    private static function page($title, $body_html)
    {
        nocache_headers();
        status_header(200);
        header('Content-Type: text/html; charset=utf-8');
        header('X-Robots-Tag: noindex, nofollow');

        $shop  = (string) get_option('tmr_shop_name', get_bloginfo('name'));
        $phone = (string) get_option('tmr_shop_phone', '');
        ?>
<!DOCTYPE html>
<html lang="bn">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="robots" content="noindex, nofollow">
<title><?php echo esc_html($title . ' — ' . $shop); ?></title>
<style>
    :root { --tmr-pay-accent: #0061d5; --tmr-pay-ink: #0f172a; --tmr-pay-muted: #64748b; --tmr-pay-line: #e2e8f0; }
    * { box-sizing: border-box; }
    body { margin: 0; min-height: 100vh; display: flex; align-items: center; justify-content: center; padding: 20px; background: #f1f5f9; font-family: "Hind Siliguri", "Noto Sans Bengali", -apple-system, BlinkMacSystemFont, "Segoe UI", Roboto, sans-serif; color: var(--tmr-pay-ink); }
    .tmr-pay-card { width: 100%; max-width: 420px; background: #fff; border: 1px solid var(--tmr-pay-line); border-radius: 20px; padding: 28px 24px; box-shadow: 0 20px 50px rgba(15, 23, 42, .08); text-align: center; }
    .tmr-pay-shop { margin: 0; font-size: 18px; font-weight: 700; }
    .tmr-pay-phone { margin: 4px 0 0; font-size: 13px; color: var(--tmr-pay-muted); }
    .tmr-pay-title { margin: 22px 0 14px; font-size: 15px; font-weight: 700; color: var(--tmr-pay-muted); text-transform: uppercase; letter-spacing: .04em; }
    .tmr-pay-order { display: flex; flex-direction: column; gap: 2px; margin-bottom: 16px; font-size: 14px; color: var(--tmr-pay-muted); }
    .tmr-pay-order strong { font-size: 16px; color: var(--tmr-pay-ink); }
    .tmr-pay-due { display: flex; flex-direction: column; gap: 4px; padding: 16px; margin: 0 0 18px; border-radius: 14px; background: #eff6ff; }
    .tmr-pay-due span { font-size: 13px; color: var(--tmr-pay-muted); }
    .tmr-pay-due strong { font-size: 30px; color: var(--tmr-pay-accent); }
    .tmr-pay-btn { display: block; padding: 14px 18px; border-radius: 14px; background: var(--tmr-pay-accent); color: #fff; font-size: 16px; font-weight: 700; text-decoration: none; }
    .tmr-pay-btn:hover { background: #004fb0; }
    .tmr-pay-btn--ghost { background: #fff; color: var(--tmr-pay-accent); border: 1.5px solid var(--tmr-pay-accent); margin-top: 14px; }
    .tmr-pay-note { margin: 14px 0 0; font-size: 12px; color: var(--tmr-pay-muted); line-height: 1.5; }
    .tmr-pay-ok { color: #15803d; font-weight: 700; font-size: 16px; }
    p { line-height: 1.6; }
</style>
</head>
<body>
    <div class="tmr-pay-card">
        <p class="tmr-pay-shop"><?php echo esc_html($shop); ?></p>
        <?php if ('' !== $phone) : ?><p class="tmr-pay-phone"><?php echo esc_html($phone); ?></p><?php endif; ?>
        <p class="tmr-pay-title"><?php echo esc_html($title); ?></p>
        <?php echo $body_html; // phpcs:ignore -- built from escaped parts above ?>
    </div>
</body>
</html>
        <?php
        exit;
    }

    /* ---------------------------------------------------------------- */
    /* Settings card                                                      */
    /* ---------------------------------------------------------------- */

    public function ajax_save()
    {
        check_ajax_referer('tmr_panel_nonce', 'nonce');
        if (!current_user_can(TMR_Panel_Shell::CAPABILITY)) {
            wp_send_json_error(array('message' => __('অনুমতি নেই।', 'tailor-manager')));
        }

        $current = self::settings();
        $keep = function ($field) use ($current) {
            $value = isset($_POST[$field]) ? sanitize_text_field(wp_unslash($_POST[$field])) : '';
            return ('' === $value || false !== strpos($value, '•')) ? $current[$field] : $value;
        };

        $email = isset($_POST['email']) ? sanitize_email(wp_unslash($_POST['email'])) : '';
        $new = array(
            'enabled'    => !empty($_POST['enabled']),
            'mode'       => isset($_POST['mode']) && 'live' === $_POST['mode'] ? 'live' : 'sandbox',
            'app_key'    => $keep('app_key'),
            'secret_key' => $keep('secret_key'),
            'email'      => $email,
            'city'       => isset($_POST['city']) ? sanitize_text_field(wp_unslash($_POST['city'])) : '',
            'zipcode'    => isset($_POST['zipcode']) ? sanitize_text_field(wp_unslash($_POST['zipcode'])) : '',
        );

        if ($new['enabled'] && ('' === $new['app_key'] || '' === $new['secret_key'])) {
            wp_send_json_error(array('message' => __('চালু করতে App Key আর Secret Key দুটোই লাগবে।', 'tailor-manager')));
        }

        update_option(self::OPTION, $new, false);
        delete_option(self::LAST_ERROR_OPTION);
        wp_send_json_success(array('enabled' => self::is_enabled()));
    }

    private static function mask($value)
    {
        return '' === $value ? '' : str_repeat('•', 8) . substr($value, -4);
    }

    public static function render_card()
    {
        $s = self::settings();
        ?>
        <div class="tmr-card-plain tmr-sms-card">
            <div class="tmr-sms-card__head">
                <h3 class="tmr-sms-card__title"><?php esc_html_e('অনলাইন পেমেন্ট (PortPOS)', 'tailor-manager'); ?></h3>
                <span id="tmr-portpos-state-badge" class="tmr-badge <?php echo self::is_enabled() ? 'tmr-badge-green' : 'tmr-badge-gray'; ?>"><?php echo self::is_enabled() ? esc_html__('চালু', 'tailor-manager') : esc_html__('বন্ধ', 'tailor-manager'); ?></span>
            </div>
            <p class="tmr-form-hint tmr-sms-card__intro"><?php esc_html_e('চালু থাকলে প্রতিটি অর্ডারের একটি পেমেন্ট লিংক থাকবে — কাস্টমারকে WhatsApp বা SMS-এ পাঠালে তিনি অনলাইনে বাকি টাকা দিতে পারবেন, আর টাকাটা নিজে থেকেই অর্ডারে জমা হবে। টাকা যাবে আপনার নিজের PortPOS অ্যাকাউন্টে।', 'tailor-manager'); ?></p>
            <form id="tmr-portpos-form">
                <div class="tmr-form-row">
                    <label class="tmr-toggle">
                        <input type="checkbox" name="enabled" value="1" <?php checked($s['enabled']); ?> />
                        <span class="tmr-toggle-slider"></span>
                        <span class="tmr-form-label" style="margin:0;"><?php esc_html_e('অনলাইন পেমেন্ট চালু', 'tailor-manager'); ?></span>
                    </label>
                </div>
                <div class="tmr-form-row">
                    <span class="tmr-form-label"><?php esc_html_e('মোড', 'tailor-manager'); ?></span>
                    <div class="tmr-fin-chips" role="radiogroup">
                        <label class="tmr-fin-chip" for="tmr-portpos-mode-sandbox"><input type="radio" id="tmr-portpos-mode-sandbox" name="mode" value="sandbox" <?php checked('sandbox', $s['mode']); ?> /><span><?php esc_html_e('Sandbox (পরীক্ষা)', 'tailor-manager'); ?></span></label>
                        <label class="tmr-fin-chip" for="tmr-portpos-mode-live"><input type="radio" id="tmr-portpos-mode-live" name="mode" value="live" <?php checked('live', $s['mode']); ?> /><span><?php esc_html_e('Live (আসল টাকা)', 'tailor-manager'); ?></span></label>
                    </div>
                </div>
                <div class="tmr-form-row tmr-form-row-duo">
                    <div>
                        <label class="tmr-form-label" for="tmr-portpos-app"><?php esc_html_e('App Key', 'tailor-manager'); ?></label>
                        <input type="text" id="tmr-portpos-app" name="app_key" value="<?php echo esc_attr(self::mask($s['app_key'])); ?>" autocomplete="off" spellcheck="false" />
                    </div>
                    <div>
                        <label class="tmr-form-label" for="tmr-portpos-secret"><?php esc_html_e('Secret Key', 'tailor-manager'); ?></label>
                        <input type="text" id="tmr-portpos-secret" name="secret_key" value="<?php echo esc_attr(self::mask($s['secret_key'])); ?>" autocomplete="off" spellcheck="false" />
                    </div>
                </div>
                <p class="tmr-form-hint" style="margin:-6px 0 14px;"><?php
                    printf(
                        /* translators: 1: sandbox merchant panel URL, 2: live merchant panel URL */
                        esc_html__('Key পাবেন PortPOS মার্চেন্ট প্যানেলে: পরীক্ষার জন্য %1$s, আসলের জন্য %2$s।', 'tailor-manager'),
                        '<a href="https://merchant-sandbox.portpos.com" target="_blank" rel="noopener">merchant-sandbox.portpos.com</a>',
                        '<a href="https://merchant.portpos.com" target="_blank" rel="noopener">merchant.portpos.com</a>'
                    );
                ?></p>
                <div class="tmr-form-row tmr-form-row-duo">
                    <div>
                        <label class="tmr-form-label" for="tmr-portpos-city"><?php esc_html_e('শহর', 'tailor-manager'); ?></label>
                        <input type="text" id="tmr-portpos-city" name="city" value="<?php echo esc_attr($s['city']); ?>" />
                    </div>
                    <div>
                        <label class="tmr-form-label" for="tmr-portpos-zip"><?php esc_html_e('পোস্ট কোড', 'tailor-manager'); ?></label>
                        <input type="text" id="tmr-portpos-zip" name="zipcode" value="<?php echo esc_attr($s['zipcode']); ?>" />
                    </div>
                </div>
                <div class="tmr-form-row">
                    <label class="tmr-form-label" for="tmr-portpos-email"><?php esc_html_e('রসিদের ইমেইল', 'tailor-manager'); ?></label>
                    <input type="email" id="tmr-portpos-email" name="email" value="<?php echo esc_attr($s['email']); ?>" placeholder="<?php echo esc_attr(get_option('admin_email')); ?>" />
                    <p class="tmr-form-hint"><?php esc_html_e('PortPOS প্রতিটি পেমেন্টে একটি ইমেইল ঠিকানা চায়। কাস্টমারের ইমেইল রাখা হয় না, তাই দোকানের এই ঠিকানা আর দোকানের ঠিকানা ব্যবহার হবে।', 'tailor-manager'); ?></p>
                </div>
                <?php $last_error = get_option(self::LAST_ERROR_OPTION);
                if (is_array($last_error) && !empty($last_error['message'])) : ?>
                    <p class="tmr-fin-portpos-error"><?php echo esc_html(sprintf(
                        /* translators: 1: date and time, 2: error text from PortPOS */
                        __('শেষ সমস্যা (%1$s): %2$s — App Key, Secret Key আর মোড ঠিক আছে কিনা দেখুন।', 'tailor-manager'),
                        mysql2date('j M, g:i a', $last_error['time']),
                        $last_error['message']
                    )); ?></p>
                <?php endif; ?>
                <div class="tmr-form-save-row">
                    <button type="submit" class="tmr-btn-add"><?php esc_html_e('সেভ করুন', 'tailor-manager'); ?></button>
                    <span class="tmr-inline-save-msg" id="tmr-portpos-msg"><span>&#10003;</span> <?php esc_html_e('সেভ হয়েছে।', 'tailor-manager'); ?></span>
                </div>
            </form>
        </div>
        <?php
    }
}
