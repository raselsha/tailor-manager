<?php
defined('ABSPATH') || exit;

/**
 * SMS updates to customers (and a daily delivery summary to the shop) over
 * the Alpha SMS gateway (sms.net.bd) — the same gateway MedBook uses, so a
 * shop that already has an account there just pastes the same API key.
 *
 * Three rules this class treats as load-bearing, because each one costs the
 * shop real money when it goes wrong:
 *
 *   1. Never send the same event twice for the same order. Every automatic
 *      send is stamped on the order (_tmr_sms_sent_{event}) BEFORE the
 *      gateway call, so a timeout that still delivered can't be re-billed by
 *      the next status toggle. Only the manual "send SMS" button bypasses it.
 *   2. Never message imported history. Orders carried over from a legacy
 *      system (_tmr_legacy_order_id) never trigger automatic SMS — marking an
 *      old order delivered while cleaning up must not text a customer about
 *      something that happened years ago.
 *   3. Count characters the way the gateway bills them: one Bangla character
 *      makes the whole message Unicode, 70 characters per SMS instead of 160.
 *      The settings card shows the same count live while typing.
 *
 * Log entries are a private post type (no custom tables).
 */
class TMR_SMS
{
    const OPTION      = 'tmr_sms_settings';
    const LOG_CPT     = 'tmr_sms_log';
    const API_SEND    = 'https://api.sms.net.bd/sendsms';
    const API_BALANCE = 'https://api.sms.net.bd/user/balance/';
    const PORTAL_URL  = 'https://portal.sms.net.bd/login/';
    const DAILY_HOOK  = 'tmr_sms_daily_cron';
    const MAX_LENGTH  = 700;
    const LOG_DAYS    = 90;

    /** Outcome of the most recent order SMS in this request ('sent' | 'failed' | ''), for the AJAX reply. */
    public static $last_state = '';

    public function __construct()
    {
        add_action('init', array($this, 'register_log_cpt'));
        add_action('init', array($this, 'schedule_daily'), 20);
        add_action(self::DAILY_HOOK, array($this, 'run_daily'));

        add_action('tmr_order_created', array($this, 'on_order_created'), 10, 1);
        add_action('tmr_order_status_changed', array($this, 'on_status_changed'), 10, 3);

        add_action('wp_ajax_tmr_sms_save_settings', array($this, 'ajax_save_settings'));
        add_action('wp_ajax_tmr_sms_balance', array($this, 'ajax_balance'));
        add_action('wp_ajax_tmr_sms_test', array($this, 'ajax_test'));
        add_action('wp_ajax_tmr_sms_send_order', array($this, 'ajax_send_order'));
    }

    /* ---------------------------------------------------------------
     * Events + settings
     * ------------------------------------------------------------- */

    /**
     * Every message this class can send, in the order they happen to an
     * order. 'audience' decides whose number it goes to and is not a setting.
     */
    public static function events()
    {
        return array(
            'order_placed' => array(
                'label'       => __('অর্ডার নেওয়া হলে', 'tailor-manager'),
                'description' => __('নতুন অর্ডার সেভ করার সাথে সাথে কাস্টমারকে যায়।', 'tailor-manager'),
                'audience'    => 'customer',
                'default_on'  => true,
                'template'    => __('{customer_name}, আপনার অর্ডার #{order_no} নেওয়া হয়েছে। ডেলিভারি: {delivery_date}। মোট ৳{total}, অগ্রিম ৳{advance}, বাকি ৳{due}। - {shop_name}', 'tailor-manager'),
            ),
            'order_ready' => array(
                'label'       => __('অর্ডার রেডি হলে', 'tailor-manager'),
                'description' => __('অর্ডারের স্ট্যাটাস "রেডি" করলে কাস্টমারকে যায়।', 'tailor-manager'),
                'audience'    => 'customer',
                'default_on'  => true,
                'template'    => __('{customer_name}, আপনার অর্ডার #{order_no} রেডি। বাকি ৳{due}। দোকানে এসে নিয়ে যান। - {shop_name}', 'tailor-manager'),
            ),
            'order_delivered' => array(
                'label'       => __('ডেলিভারির পর ধন্যবাদ', 'tailor-manager'),
                'description' => __('অর্ডার "ডেলিভারি হয়েছে" করলে কাস্টমারকে যায়।', 'tailor-manager'),
                'audience'    => 'customer',
                'default_on'  => false,
                'template'    => __('ধন্যবাদ {customer_name}! আপনার অর্ডার #{order_no} বুঝে পেয়েছেন। আবার আসবেন। - {shop_name}', 'tailor-manager'),
            ),
            'daily_deliveries' => array(
                'label'       => __('আজকের ডেলিভারির খবর (দোকানে)', 'tailor-manager'),
                'description' => __('প্রতিদিন নির্দিষ্ট সময়ে দোকানের নম্বরে আজকের ডেলিভারির সংখ্যা যায়। দোকানের ফোন নম্বর "দোকানের তথ্য"-তে দিতে হবে।', 'tailor-manager'),
                'audience'    => 'shop',
                'default_on'  => false,
                'template'    => __('আজ ডেলিভারি {count}টি অর্ডার, এখনও রেডি হয়নি {not_ready}টি। - {shop_name}', 'tailor-manager'),
            ),
        );
    }

    /** Stored settings merged over the defaults, so a never-opened screen still has a complete shape. */
    public static function settings()
    {
        $stored = get_option(self::OPTION, array());
        if (!is_array($stored)) {
            $stored = array();
        }

        $settings = array(
            'enabled'    => !empty($stored['enabled']),
            'api_key'    => isset($stored['api_key']) ? (string) $stored['api_key'] : '',
            'sender_id'  => isset($stored['sender_id']) ? (string) $stored['sender_id'] : '',
            'daily_hour' => isset($stored['daily_hour']) ? max(0, min(23, (int) $stored['daily_hour'])) : 9,
            'events'     => array(),
        );

        foreach (self::events() as $key => $event) {
            $se = isset($stored['events'][$key]) && is_array($stored['events'][$key]) ? $stored['events'][$key] : array();
            $settings['events'][$key] = array(
                'enabled'  => array_key_exists('enabled', $se) ? !empty($se['enabled']) : $event['default_on'],
                'template' => isset($se['template']) && '' !== trim((string) $se['template']) ? (string) $se['template'] : $event['template'],
            );
        }

        return $settings;
    }

    public static function is_enabled()
    {
        $s = self::settings();
        return $s['enabled'] && '' !== $s['api_key'];
    }

    public static function is_event_enabled($event)
    {
        $s = self::settings();
        return self::is_enabled() && !empty($s['events'][$event]['enabled']);
    }

    /* ---------------------------------------------------------------
     * Message building
     * ------------------------------------------------------------- */

    /** Plain amount for a text message: no decimals unless there are paise. */
    public static function money($amount)
    {
        $amount = (float) $amount;
        return number_format($amount, (abs($amount - round($amount)) > 0.001) ? 2 : 0);
    }

    /** "30 ডিসেম্বর" — always Bangla, whatever language the sender's panel is in. */
    public static function short_date($ymd)
    {
        $months = array(1 => 'জানুয়ারি', 'ফেব্রুয়ারি', 'মার্চ', 'এপ্রিল', 'মে', 'জুন', 'জুলাই', 'আগস্ট', 'সেপ্টেম্বর', 'অক্টোবর', 'নভেম্বর', 'ডিসেম্বর');
        if (!preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', (string) $ymd, $m)) {
            return (string) $ymd;
        }
        return (int) $m[3] . ' ' . $months[(int) $m[2]];
    }

    private static function shop_tokens()
    {
        return array(
            '{shop_name}'  => (string) get_option('tmr_shop_name', get_bloginfo('name')),
            '{shop_phone}' => (string) get_option('tmr_shop_phone', ''),
        );
    }

    private static function order_tokens($order_id)
    {
        $customer_id = (int) get_post_meta($order_id, '_tmr_customer_id', true);
        $customer    = $customer_id ? get_post($customer_id) : null;

        return array_merge(array(
            '{customer_name}' => $customer ? $customer->post_title : '',
            '{order_no}'      => (string) TMR_Orders_Panel::get_order_number($order_id),
            '{order_date}'    => self::short_date(get_post_meta($order_id, '_tmr_order_date', true)),
            '{delivery_date}' => self::short_date(get_post_meta($order_id, '_tmr_delivery_date', true)),
            '{total}'         => self::money(get_post_meta($order_id, '_tmr_total', true)),
            '{advance}'       => self::money(get_post_meta($order_id, '_tmr_advance', true)),
            '{due}'           => self::money(get_post_meta($order_id, '_tmr_due', true)),
            // Online payment link (PortPOS) — empty while online payment is off.
            '{payment_link}'  => TMR_PortPOS::is_enabled() ? TMR_PortPOS::pay_url($order_id) : '',
        ), self::shop_tokens());
    }

    /** Example values the settings card uses to show how long a template really is. */
    public static function sample_tokens()
    {
        return array_merge(array(
            '{customer_name}' => 'রহিম উদ্দিন',
            '{order_no}'      => '1052',
            '{order_date}'    => '24 ডিসেম্বর',
            '{delivery_date}' => '30 ডিসেম্বর',
            '{total}'         => '2,500',
            '{advance}'       => '1,000',
            '{due}'           => '1,500',
            '{payment_link}'  => add_query_arg('tmr_pay', 'a1b2c3d4e5f6g7h8i9j0k1l2', home_url('/')),
            '{count}'         => '6',
            '{not_ready}'     => '2',
        ), self::shop_tokens());
    }

    public static function render_template($template, $tokens)
    {
        $out = strtr((string) $template, $tokens);
        // A name or shop name can be empty; don't leave "  ," gaps behind.
        $out = preg_replace('/[ \t]{2,}/u', ' ', $out);
        $out = preg_replace('/^[\s,]+/u', '', $out);
        return trim($out);
    }

    /* ---------------------------------------------------------------
     * Billing-accurate counting + number normalising
     * ------------------------------------------------------------- */

    private static function gsm_basic()
    {
        return '@£$¥èéùìòÇ' . "\n" . 'Øø' . "\r" . 'ÅåΔ_ΦΓΛΩΠΨΣΘΞÆæßÉ !"#¤%&\'()*+,-./0123456789:;<=>?¡ABCDEFGHIJKLMNOPQRSTUVWXYZÄÖÑÜ§¿abcdefghijklmnopqrstuvwxyzäöñüà';
    }

    private static function gsm_extended()
    {
        return '^{}\\[~]|€';
    }

    /** How the gateway will bill this message: encoding, length, parts. */
    public static function count_message($message)
    {
        $basic    = preg_split('//u', self::gsm_basic(), -1, PREG_SPLIT_NO_EMPTY);
        $extended = preg_split('//u', self::gsm_extended(), -1, PREG_SPLIT_NO_EMPTY);
        $chars    = preg_split('//u', (string) $message, -1, PREG_SPLIT_NO_EMPTY);
        $chars    = is_array($chars) ? $chars : array();

        $unicode = false;
        $length  = 0;
        foreach ($chars as $c) {
            if (in_array($c, $basic, true)) {
                $length += 1;
            } elseif (in_array($c, $extended, true)) {
                $length += 2;
            } else {
                $unicode = true;
                break;
            }
        }

        if ($unicode) {
            $length   = count($chars);
            $single   = 70;
            $per_part = 67;
        } else {
            $single   = 160;
            $per_part = 153;
        }

        $parts = 0 === $length ? 0 : ($length <= $single ? 1 : (int) ceil($length / $per_part));

        return array(
            'encoding' => $unicode ? 'unicode' : 'gsm',
            'length'   => $length,
            'parts'    => $parts,
        );
    }

    /** 8801XXXXXXXXX, or '' for anything that isn't a Bangladeshi mobile number. */
    public static function normalize_number($raw)
    {
        $raw    = str_replace(array('০', '১', '২', '৩', '৪', '৫', '৬', '৭', '৮', '৯'), array('0', '1', '2', '3', '4', '5', '6', '7', '8', '9'), (string) $raw);
        $digits = preg_replace('/\D+/', '', $raw);
        if ('' === $digits) {
            return '';
        }
        if (0 === strpos($digits, '00880')) {
            $digits = substr($digits, 2);
        }
        if (0 === strpos($digits, '880')) {
            $digits = substr($digits, 3);
        }
        if (0 === strpos($digits, '0')) {
            $digits = substr($digits, 1);
        }
        return preg_match('/^1[3-9]\d{8}$/', $digits) ? '880' . $digits : '';
    }

    /* ---------------------------------------------------------------
     * Gateway
     * ------------------------------------------------------------- */

    public static function error_message($code, $gateway_msg = '')
    {
        $map = array(
            400 => __('রিকোয়েস্টে কোনো তথ্য নেই বা ভুল আছে।', 'tailor-manager'),
            403 => __('এই রিকোয়েস্টের অনুমতি নেই।', 'tailor-manager'),
            405 => __('API key ঠিক নেই।', 'tailor-manager'),
            409 => __('SMS গেটওয়েতে অজানা সমস্যা।', 'tailor-manager'),
            410 => __('SMS অ্যাকাউন্টের মেয়াদ শেষ।', 'tailor-manager'),
            413 => __('Sender ID ঠিক নেই — গেটওয়ে থেকে আগে অনুমোদন নিতে হয়।', 'tailor-manager'),
            414 => __('মেসেজ খালি।', 'tailor-manager'),
            415 => __('মেসেজ অনেক বড়।', 'tailor-manager'),
            416 => __('মোবাইল নম্বর ঠিক নেই।', 'tailor-manager'),
            417 => __('SMS ব্যালেন্স নেই।', 'tailor-manager'),
            420 => __('গেটওয়ে এই লেখা আটকে দিয়েছে।', 'tailor-manager'),
        );
        $code = (int) $code;
        if (isset($map[$code])) {
            return $map[$code];
        }
        $gateway_msg = trim(wp_strip_all_tags((string) $gateway_msg));
        /* translators: 1: gateway error code, 2: the gateway's own error text */
        return '' !== $gateway_msg ? sprintf(__('গেটওয়ে সমস্যা %1$d: %2$s', 'tailor-manager'), $code, $gateway_msg) : sprintf(__('গেটওয়ে সমস্যা %d।', 'tailor-manager'), $code);
    }

    /**
     * One gateway call. The gateway answers HTTP 200 with an "error" field even
     * when it rejected the request, so both layers are checked.
     */
    private static function api_request($url, $body = null)
    {
        $args     = array('timeout' => 20);
        $response = is_array($body) ? wp_remote_post($url, array_merge($args, array('body' => $body))) : wp_remote_get($url, $args);

        if (is_wp_error($response)) {
            return array('ok' => false, 'error' => -1, 'message' => $response->get_error_message(), 'data' => array());
        }

        $json = json_decode(wp_remote_retrieve_body($response), true);
        if (!is_array($json)) {
            return array('ok' => false, 'error' => -1, 'message' => __('SMS গেটওয়ের উত্তর বোঝা যায়নি।', 'tailor-manager'), 'data' => array());
        }

        $error = isset($json['error']) ? (int) $json['error'] : -1;
        return array(
            'ok'      => 0 === $error,
            'error'   => $error,
            'message' => 0 === $error ? (isset($json['msg']) ? (string) $json['msg'] : '') : self::error_message($error, isset($json['msg']) ? $json['msg'] : ''),
            'data'    => isset($json['data']) && is_array($json['data']) ? $json['data'] : array(),
        );
    }

    /** Sends one message and writes one log entry, whatever the outcome. */
    public static function send($to, $message, $context = array())
    {
        $settings = self::settings();
        $number   = self::normalize_number($to);
        $message  = trim((string) $message);

        if (!self::is_enabled()) {
            return array('ok' => false, 'message' => __('SMS বন্ধ আছে, বা API key দেওয়া হয়নি।', 'tailor-manager'));
        }

        if ('' === $number) {
            $result = array('ok' => false, 'error' => 416, 'message' => self::error_message(416));
        } elseif ('' === $message) {
            $result = array('ok' => false, 'error' => 414, 'message' => self::error_message(414));
        } elseif (mb_strlen($message) > self::MAX_LENGTH) {
            $result = array('ok' => false, 'error' => 415, 'message' => self::error_message(415));
        } else {
            $body = array('api_key' => $settings['api_key'], 'msg' => $message, 'to' => $number);
            if ('' !== $settings['sender_id']) {
                $body['sender_id'] = $settings['sender_id'];
            }
            $result = self::api_request(self::API_SEND, $body);
            delete_transient('tmr_sms_balance');
        }

        self::log('' !== $number ? $number : (string) $to, $message, $result, $context);
        return $result;
    }

    /** Account balance, cached for five minutes. */
    public static function balance($force = false)
    {
        $settings = self::settings();
        if ('' === $settings['api_key']) {
            return array('ok' => false, 'message' => __('API key দেওয়া হয়নি।', 'tailor-manager'), 'balance' => '', 'validity' => '');
        }
        if (!$force) {
            $cached = get_transient('tmr_sms_balance');
            if (is_array($cached)) {
                return $cached;
            }
        }
        $result = self::api_request(self::API_BALANCE . '?api_key=' . rawurlencode($settings['api_key']));
        $out    = array(
            'ok'       => $result['ok'],
            'message'  => $result['message'],
            'balance'  => isset($result['data']['balance']) ? (string) $result['data']['balance'] : '',
            'validity' => isset($result['data']['validity']) ? substr((string) $result['data']['validity'], 0, 10) : '',
        );
        if ($out['ok']) {
            set_transient('tmr_sms_balance', $out, 5 * MINUTE_IN_SECONDS);
        }
        return $out;
    }

    /* ---------------------------------------------------------------
     * Order events
     * ------------------------------------------------------------- */

    private static function already_sent($event, $order_id)
    {
        return 'yes' === get_post_meta($order_id, '_tmr_sms_sent_' . $event, true);
    }

    /**
     * Sends one order event to the order's customer.
     *
     * @return string 'sent' | 'failed' | 'skipped'
     */
    public static function send_order_event($event, $order_id, $manual = false)
    {
        $order_id = (int) $order_id;
        $events   = self::events();
        if (!$order_id || !isset($events[$event]) || 'customer' !== $events[$event]['audience']) {
            return 'skipped';
        }
        if (TMR_Order_Post_Type::POST_TYPE !== get_post_type($order_id) || TMR_Order_Post_Type::is_cancelled($order_id)) {
            return 'skipped';
        }

        if ($manual) {
            if (!self::is_enabled()) {
                return 'skipped';
            }
        } else {
            if (!self::is_event_enabled($event) || self::already_sent($event, $order_id)) {
                return 'skipped';
            }
            // Imported history never triggers an automatic message (see class doc).
            if ('' !== (string) get_post_meta($order_id, '_tmr_legacy_order_id', true)) {
                return 'skipped';
            }
        }

        $customer_id = (int) get_post_meta($order_id, '_tmr_customer_id', true);
        $to          = $customer_id ? TMR_Customer_Post_Type::get_phone($customer_id) : '';
        if ('' === self::normalize_number($to)) {
            return 'skipped';
        }

        $settings = self::settings();
        $message  = self::render_template($settings['events'][$event]['template'], self::order_tokens($order_id));

        if (!$manual) {
            // Stamped BEFORE the call: a timeout that still delivered must not
            // be billed again on the next status change.
            update_post_meta($order_id, '_tmr_sms_sent_' . $event, 'yes');
        }

        $result = self::send($to, $message, array('event' => $event, 'order_id' => $order_id, 'manual' => $manual));
        $state  = !empty($result['ok']) ? 'sent' : 'failed';
        update_post_meta($order_id, '_tmr_sms_last_' . $event, $state);
        self::$last_state = $state;
        return $state;
    }

    /** What happened to an order's automatic SMS for one event: 'sent' | 'failed' | ''. */
    public static function order_event_state($order_id, $event)
    {
        return (string) get_post_meta((int) $order_id, '_tmr_sms_last_' . $event, true);
    }

    public function on_order_created($order_id)
    {
        self::send_order_event('order_placed', $order_id);
    }

    public function on_status_changed($order_id, $old_status, $new_status)
    {
        if ($old_status === $new_status) {
            return;
        }
        if ('ready' === $new_status) {
            self::send_order_event('order_ready', $order_id);
        } elseif ('delivered' === $new_status) {
            self::send_order_event('order_delivered', $order_id);
        }
    }

    /* ---------------------------------------------------------------
     * Daily summary to the shop
     * ------------------------------------------------------------- */

    public function schedule_daily()
    {
        if (!wp_next_scheduled(self::DAILY_HOOK)) {
            // Hourly tick; run_daily() itself decides whether this is the hour.
            wp_schedule_event(time() + 120, 'hourly', self::DAILY_HOOK);
        }
    }

    public static function clear_scheduled()
    {
        wp_clear_scheduled_hook(self::DAILY_HOOK);
    }

    public function run_daily()
    {
        self::prune_log();

        if (!self::is_event_enabled('daily_deliveries')) {
            return;
        }
        $settings = self::settings();
        $today    = current_time('Y-m-d');
        if ((int) current_time('G') < $settings['daily_hour'] || get_option('tmr_sms_daily_last') === $today) {
            return;
        }
        $shop_phone = (string) get_option('tmr_shop_phone', '');
        if ('' === self::normalize_number($shop_phone)) {
            return;
        }

        $orders = get_posts(array(
            'post_type'      => TMR_Order_Post_Type::POST_TYPE,
            'post_status'    => 'publish',
            'posts_per_page' => -1,
            'fields'         => 'ids',
            'meta_query'     => array(array('key' => '_tmr_delivery_date', 'value' => $today)),
        ));
        $count     = 0;
        $not_ready = 0;
        foreach ($orders as $id) {
            if (TMR_Order_Post_Type::is_cancelled($id) || TMR_Order_Post_Type::is_delivered($id)) {
                continue;
            }
            $count++;
            if (!TMR_Order_Post_Type::is_ready($id)) {
                $not_ready++;
            }
        }

        update_option('tmr_sms_daily_last', $today, false);
        if (0 === $count) {
            return;
        }

        $message = self::render_template($settings['events']['daily_deliveries']['template'], array_merge(self::shop_tokens(), array(
            '{count}'     => (string) $count,
            '{not_ready}' => (string) $not_ready,
        )));
        self::send($shop_phone, $message, array('event' => 'daily_deliveries'));
    }

    /* ---------------------------------------------------------------
     * Log
     * ------------------------------------------------------------- */

    public function register_log_cpt()
    {
        register_post_type(self::LOG_CPT, array(
            'label'               => 'SMS Log',
            'public'              => false,
            'show_ui'             => false,
            'show_in_menu'        => false,
            'show_in_rest'        => false,
            'exclude_from_search' => true,
            'publicly_queryable'  => false,
            'has_archive'         => false,
            'rewrite'             => false,
            'supports'            => array('title'),
        ));
    }

    private static function log($to, $message, $result, $context = array())
    {
        $event  = isset($context['event']) ? (string) $context['event'] : 'manual';
        $counts = self::count_message($message);
        $id     = wp_insert_post(array(
            'post_type'   => self::LOG_CPT,
            'post_status' => 'publish',
            'post_title'  => $to . ' — ' . $event,
        ));
        if (!$id || is_wp_error($id)) {
            return 0;
        }
        update_post_meta($id, '_tmr_sms_to', $to);
        update_post_meta($id, '_tmr_sms_message', $message);
        update_post_meta($id, '_tmr_sms_event', $event);
        update_post_meta($id, '_tmr_sms_order_id', isset($context['order_id']) ? (int) $context['order_id'] : 0);
        update_post_meta($id, '_tmr_sms_manual', !empty($context['manual']) ? 1 : 0);
        update_post_meta($id, '_tmr_sms_status', !empty($result['ok']) ? 'sent' : 'failed');
        update_post_meta($id, '_tmr_sms_error', !empty($result['ok']) ? '' : (isset($result['message']) ? $result['message'] : ''));
        update_post_meta($id, '_tmr_sms_parts', $counts['parts']);
        return $id;
    }

    public static function recent_log($limit = 10)
    {
        $rows = array();
        foreach (get_posts(array('post_type' => self::LOG_CPT, 'post_status' => 'publish', 'posts_per_page' => $limit, 'orderby' => 'date', 'order' => 'DESC')) as $p) {
            $rows[] = array(
                'time'    => get_the_date('Y-m-d H:i', $p),
                'to'      => get_post_meta($p->ID, '_tmr_sms_to', true),
                'event'   => get_post_meta($p->ID, '_tmr_sms_event', true),
                'status'  => get_post_meta($p->ID, '_tmr_sms_status', true),
                'error'   => get_post_meta($p->ID, '_tmr_sms_error', true),
                'parts'   => (int) get_post_meta($p->ID, '_tmr_sms_parts', true),
                'message' => get_post_meta($p->ID, '_tmr_sms_message', true),
            );
        }
        return $rows;
    }

    public static function prune_log()
    {
        $old = get_posts(array(
            'post_type'      => self::LOG_CPT,
            'post_status'    => 'publish',
            'posts_per_page' => 200,
            'fields'         => 'ids',
            'date_query'     => array(array('before' => self::LOG_DAYS . ' days ago')),
        ));
        foreach ($old as $id) {
            wp_delete_post($id, true);
        }
    }

    /* ---------------------------------------------------------------
     * AJAX
     * ------------------------------------------------------------- */

    private static function require_manager()
    {
        check_ajax_referer('tmr_panel_nonce', 'nonce');
        if (!current_user_can(TMR_Panel_Shell::CAPABILITY)) {
            wp_send_json_error(array('message' => __('অনুমতি নেই।', 'tailor-manager')));
        }
    }

    public function ajax_save_settings()
    {
        self::require_manager();

        $current = self::settings();
        $api_key = isset($_POST['api_key']) ? sanitize_text_field(wp_unslash($_POST['api_key'])) : '';
        $new     = array(
            'enabled'    => !empty($_POST['enabled']),
            // The key field is shown masked; an untouched mask keeps the stored key.
            'api_key'    => ('' === $api_key || false !== strpos($api_key, '•')) ? $current['api_key'] : $api_key,
            'sender_id'  => isset($_POST['sender_id']) ? sanitize_text_field(wp_unslash($_POST['sender_id'])) : '',
            'daily_hour' => isset($_POST['daily_hour']) ? max(0, min(23, (int) $_POST['daily_hour'])) : 9,
            'events'     => array(),
        );
        if (!empty($_POST['clear_api_key'])) {
            $new['api_key'] = '';
        }

        $posted = isset($_POST['events']) && is_array($_POST['events']) ? wp_unslash($_POST['events']) : array();
        foreach (array_keys(self::events()) as $key) {
            $row = isset($posted[$key]) && is_array($posted[$key]) ? $posted[$key] : array();
            $new['events'][$key] = array(
                'enabled'  => !empty($row['enabled']),
                'template' => isset($row['template']) ? sanitize_textarea_field($row['template']) : '',
            );
        }

        update_option(self::OPTION, $new, false);
        delete_transient('tmr_sms_balance');
        wp_send_json_success(array('has_key' => '' !== $new['api_key']));
    }

    public function ajax_balance()
    {
        self::require_manager();
        $b = self::balance(true);
        if (!$b['ok']) {
            wp_send_json_error(array('message' => $b['message']));
        }
        wp_send_json_success($b);
    }

    public function ajax_test()
    {
        self::require_manager();
        $to      = isset($_POST['to']) ? sanitize_text_field(wp_unslash($_POST['to'])) : '';
        $message = isset($_POST['message']) ? sanitize_textarea_field(wp_unslash($_POST['message'])) : '';

        if ('' === self::normalize_number($to)) {
            wp_send_json_error(array('message' => __('মোবাইল নম্বর ঠিক নেই। যেমন: 01700000000', 'tailor-manager')));
        }
        if ('' === trim($message)) {
            wp_send_json_error(array('message' => __('মেসেজ লিখুন।', 'tailor-manager')));
        }
        $result = self::send($to, self::render_template($message, self::shop_tokens()), array('event' => 'test', 'manual' => true));
        if (empty($result['ok'])) {
            wp_send_json_error(array('message' => $result['message']));
        }
        wp_send_json_success(array('message' => __('SMS পাঠানো হয়েছে।', 'tailor-manager')));
    }

    /** The order modal's "SMS" button: re-sends the message that fits the order's current status. */
    public function ajax_send_order()
    {
        self::require_manager();
        $order_id = isset($_POST['id']) ? (int) $_POST['id'] : 0;
        if (!$order_id || TMR_Order_Post_Type::POST_TYPE !== get_post_type($order_id)) {
            wp_send_json_error(array('message' => __('অর্ডার পাওয়া যায়নি।', 'tailor-manager')));
        }
        if (!self::is_enabled()) {
            wp_send_json_error(array('message' => __('SMS বন্ধ আছে। সেটিংস থেকে চালু করুন।', 'tailor-manager')));
        }
        $customer_id = (int) get_post_meta($order_id, '_tmr_customer_id', true);
        if ('' === self::normalize_number($customer_id ? TMR_Customer_Post_Type::get_phone($customer_id) : '')) {
            wp_send_json_error(array('message' => __('কাস্টমারের মোবাইল নম্বর ঠিক নেই।', 'tailor-manager')));
        }

        $status = TMR_Order_Post_Type::status_label($order_id);
        $event  = 'ready' === $status ? 'order_ready' : ('delivered' === $status ? 'order_delivered' : 'order_placed');
        $state  = self::send_order_event($event, $order_id, true);

        if ('sent' !== $state) {
            $log = self::recent_log(1);
            wp_send_json_error(array('message' => !empty($log[0]['error']) ? $log[0]['error'] : __('SMS পাঠানো যায়নি।', 'tailor-manager')));
        }
        wp_send_json_success(array('message' => __('কাস্টমারকে SMS পাঠানো হয়েছে।', 'tailor-manager')));
    }

    /* ---------------------------------------------------------------
     * Settings card (Settings page)
     * ------------------------------------------------------------- */

    public static function render_card()
    {
        $s        = self::settings();
        $events   = self::events();
        $log      = self::recent_log(10);
        $has_key  = '' !== $s['api_key'];
        $masked   = $has_key ? str_repeat('•', 8) . substr($s['api_key'], -4) : '';
        $ev_names = array();
        foreach ($events as $k => $e) {
            $ev_names[$k] = $e['label'];
        }
        $ev_names['manual'] = __('হাতে পাঠানো', 'tailor-manager');
        $ev_names['test']   = __('টেস্ট', 'tailor-manager');
        ?>
        <div class="tmr-card-plain tmr-sms-card">
            <div class="tmr-sms-card__head">
                <h3 class="tmr-sms-card__title"><?php esc_html_e('SMS', 'tailor-manager'); ?></h3>
                <span class="tmr-badge <?php echo self::is_enabled() ? 'tmr-badge-green' : 'tmr-badge-gray'; ?>" id="tmr-sms-state-badge"><?php echo self::is_enabled() ? esc_html__('চালু', 'tailor-manager') : esc_html__('বন্ধ', 'tailor-manager'); ?></span>
            </div>
            <p class="tmr-form-hint tmr-sms-card__intro"><?php esc_html_e('অর্ডার নেওয়া হলে আর জামা রেডি হলে কাস্টমারের মোবাইলে নিজে থেকেই SMS যাবে। Alpha SMS (sms.net.bd)-এর অ্যাকাউন্ট থেকে API key নিয়ে এখানে দিন।', 'tailor-manager'); ?></p>

            <form id="tmr-sms-form">
                <div class="tmr-form-row">
                    <label class="tmr-toggle">
                        <input type="checkbox" name="enabled" value="1" <?php checked($s['enabled']); ?> />
                        <span class="tmr-toggle-slider"></span>
                        <span class="tmr-form-label" style="margin:0;"><?php esc_html_e('SMS চালু', 'tailor-manager'); ?></span>
                    </label>
                </div>
                <div class="tmr-sms-card__keys">
                    <div class="tmr-form-row">
                        <label class="tmr-form-label" for="tmr-sms-api-key"><?php esc_html_e('API key', 'tailor-manager'); ?></label>
                        <input type="text" id="tmr-sms-api-key" name="api_key" value="<?php echo esc_attr($masked); ?>" autocomplete="off" spellcheck="false" placeholder="<?php esc_attr_e('sms.net.bd থেকে পাওয়া key', 'tailor-manager'); ?>" />
                    </div>
                    <div class="tmr-form-row">
                        <label class="tmr-form-label" for="tmr-sms-sender"><?php esc_html_e('Sender ID (ঐচ্ছিক)', 'tailor-manager'); ?></label>
                        <input type="text" id="tmr-sms-sender" name="sender_id" value="<?php echo esc_attr($s['sender_id']); ?>" autocomplete="off" />
                    </div>
                </div>
                <div class="tmr-sms-card__balance" id="tmr-sms-balance-row"<?php echo $has_key ? '' : ' style="display:none;"'; ?>>
                    <span><?php esc_html_e('ব্যালেন্স:', 'tailor-manager'); ?> <strong id="tmr-sms-balance">—</strong></span>
                    <button type="button" class="tmr-btn-outline tmr-btn-sm" id="tmr-sms-balance-btn"><?php esc_html_e('দেখুন', 'tailor-manager'); ?></button>
                    <a href="<?php echo esc_url(self::PORTAL_URL); ?>" target="_blank" rel="noopener"><?php esc_html_e('রিচার্জ', 'tailor-manager'); ?></a>
                </div>

                <div class="tmr-sms-events">
                    <?php foreach ($events as $key => $event) : $ev = $s['events'][$key]; ?>
                        <div class="tmr-sms-event">
                            <label class="tmr-toggle tmr-sms-event__toggle">
                                <input type="checkbox" name="events[<?php echo esc_attr($key); ?>][enabled]" value="1" <?php checked($ev['enabled']); ?> />
                                <span class="tmr-toggle-slider"></span>
                                <span class="tmr-sms-event__label"><?php echo esc_html($event['label']); ?></span>
                            </label>
                            <p class="tmr-form-hint"><?php echo esc_html($event['description']); ?></p>
                            <textarea class="tmr-sms-template" name="events[<?php echo esc_attr($key); ?>][template]" rows="3"><?php echo esc_textarea($ev['template']); ?></textarea>
                            <div class="tmr-sms-count" data-for="<?php echo esc_attr($key); ?>"></div>
                        </div>
                    <?php endforeach; ?>
                    <div class="tmr-form-row tmr-sms-daily-hour">
                        <label class="tmr-form-label" for="tmr-sms-daily-hour"><?php esc_html_e('আজকের ডেলিভারির খবর পাঠানোর সময়', 'tailor-manager'); ?></label>
                        <select id="tmr-sms-daily-hour" name="daily_hour">
                            <?php for ($h = 6; $h <= 12; $h++) : ?>
                                <option value="<?php echo esc_attr($h); ?>" <?php selected($s['daily_hour'], $h); ?>><?php echo esc_html(sprintf('%d:00', $h)); ?></option>
                            <?php endfor; ?>
                        </select>
                    </div>
                    <p class="tmr-form-hint"><?php esc_html_e('লেখায় এগুলো বসালে আসল তথ্য দিয়ে বদলে যাবে:', 'tailor-manager'); ?> <code>{customer_name}</code> <code>{order_no}</code> <code>{delivery_date}</code> <code>{total}</code> <code>{advance}</code> <code>{due}</code> <code>{shop_name}</code> <code>{shop_phone}</code> <code>{payment_link}</code> <span><?php esc_html_e('({payment_link} শুধু অনলাইন পেমেন্ট চালু থাকলে কাজ করে)', 'tailor-manager'); ?></span></p>
                </div>

                <div class="tmr-form-save-row">
                    <button type="submit" class="tmr-btn-add"><?php esc_html_e('সেভ করুন', 'tailor-manager'); ?></button>
                    <span class="tmr-inline-save-msg" id="tmr-sms-msg"><span>&#10003;</span> <?php esc_html_e('সেভ হয়েছে।', 'tailor-manager'); ?></span>
                </div>
            </form>

            <div class="tmr-sms-test">
                <h4 class="tmr-sms-test__title"><?php esc_html_e('টেস্ট SMS', 'tailor-manager'); ?></h4>
                <div class="tmr-sms-test__row">
                    <input type="text" id="tmr-sms-test-to" placeholder="01XXXXXXXXX" />
                    <input type="text" id="tmr-sms-test-msg" value="<?php echo esc_attr__('টেস্ট SMS - {shop_name}', 'tailor-manager'); ?>" />
                    <button type="button" class="tmr-btn-outline tmr-btn-sm" id="tmr-sms-test-btn"><?php esc_html_e('পাঠান', 'tailor-manager'); ?></button>
                </div>
                <div class="tmr-sms-test__result" id="tmr-sms-test-result"></div>
            </div>

            <?php if (!empty($log)) : ?>
                <div class="tmr-sms-log">
                    <h4 class="tmr-sms-test__title"><?php esc_html_e('সাম্প্রতিক SMS', 'tailor-manager'); ?></h4>
                    <?php foreach ($log as $row) : ?>
                        <div class="tmr-sms-log__row" title="<?php echo esc_attr($row['message']); ?>">
                            <span class="tmr-sms-log__time"><?php echo esc_html($row['time']); ?></span>
                            <span class="tmr-sms-log__to"><?php echo esc_html($row['to']); ?></span>
                            <span class="tmr-sms-log__event"><?php echo esc_html(isset($ev_names[$row['event']]) ? $ev_names[$row['event']] : $row['event']); ?></span>
                            <?php if ('sent' === $row['status']) : ?>
                                <span class="tmr-badge tmr-badge-green"><?php echo esc_html(sprintf(/* translators: %d: number of SMS parts billed */ __('গেছে · %dটি SMS', 'tailor-manager'), $row['parts'])); ?></span>
                            <?php else : ?>
                                <span class="tmr-badge tmr-badge-red" title="<?php echo esc_attr($row['error']); ?>"><?php esc_html_e('যায়নি', 'tailor-manager'); ?></span>
                            <?php endif; ?>
                        </div>
                    <?php endforeach; ?>
                </div>
            <?php endif; ?>
        </div>

        <script>
        jQuery(function ($) {
            var sample = <?php echo wp_json_encode(self::sample_tokens()); ?>;
            var gsm = <?php echo wp_json_encode(self::gsm_basic()); ?>;
            var gsmExt = <?php echo wp_json_encode(self::gsm_extended()); ?>;
            var tOne = <?php echo wp_json_encode(__('প্রায় %1$d অক্ষর · %2$dটি SMS', 'tailor-manager')); ?>;
            var tUni = <?php echo wp_json_encode(__('বাংলা লেখায় ৭০ অক্ষরে ১টি SMS', 'tailor-manager')); ?>;

            function count(text) {
                var chars = Array.from(text), len = 0, uni = false;
                for (var i = 0; i < chars.length; i++) {
                    if (gsm.indexOf(chars[i]) !== -1) { len += 1; }
                    else if (gsmExt.indexOf(chars[i]) !== -1) { len += 2; }
                    else { uni = true; break; }
                }
                if (uni) { len = chars.length; }
                var single = uni ? 70 : 160, per = uni ? 67 : 153;
                return { len: len, uni: uni, parts: len === 0 ? 0 : (len <= single ? 1 : Math.ceil(len / per)) };
            }

            function refreshCount($ta) {
                var text = $ta.val();
                Object.keys(sample).forEach(function (k) { text = text.split(k).join(sample[k]); });
                var c = count(text.trim());
                var $out = $ta.siblings('.tmr-sms-count');
                $out.text(tOne.replace('%1$d', c.len).replace('%2$d', c.parts) + (c.uni ? ' — ' + tUni : ''));
                $out.toggleClass('is-many', c.parts > 2);
            }

            $('.tmr-sms-template').each(function () { refreshCount($(this)); }).on('input', function () { refreshCount($(this)); });

            $('#tmr-sms-api-key').on('focus', function () {
                if (this.value.indexOf('•') !== -1) { this.select(); }
            });

            $('#tmr-sms-form').on('submit', function (e) {
                e.preventDefault();
                var $form = $(this);
                TMRPanel.call('tmr_sms_save_settings', $form.serialize(), function (data) {
                    var on = $form.find('input[name="enabled"]').is(':checked') && data.has_key;
                    $('#tmr-sms-state-badge').toggleClass('tmr-badge-green', on).toggleClass('tmr-badge-gray', !on)
                        .text(on ? <?php echo wp_json_encode(__('চালু', 'tailor-manager')); ?> : <?php echo wp_json_encode(__('বন্ধ', 'tailor-manager')); ?>);
                    $('#tmr-sms-balance-row').toggle(!!data.has_key);
                    $('#tmr-sms-msg').stop(true, true).css('display', 'inline-flex').hide().fadeIn(150).delay(1800).fadeOut(400);
                });
            });

            $('#tmr-sms-balance-btn').on('click', function () {
                $('#tmr-sms-balance').text('…');
                TMRPanel.call('tmr_sms_balance', {}, function (data) {
                    $('#tmr-sms-balance').text('৳' + data.balance + (data.validity ? ' (' + data.validity + ')' : ''));
                }, function (msg) { $('#tmr-sms-balance').text(msg); });
            });

            $('#tmr-sms-test-btn').on('click', function () {
                var $r = $('#tmr-sms-test-result').removeClass('is-error').text('…');
                TMRPanel.call('tmr_sms_test', { to: $('#tmr-sms-test-to').val(), message: $('#tmr-sms-test-msg').val() }, function (data) {
                    $r.text('✓ ' + data.message);
                }, function (msg) { $r.addClass('is-error').text(msg); });
            });
        });
        </script>
        <?php
    }
}
