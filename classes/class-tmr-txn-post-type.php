<?php
defined('ABSPATH') || exit;

/**
 * One money movement in the shop's cash book ("খাতা") — every taka that comes in
 * or goes out, plus moves between the shop's own money places (cash drawer,
 * bKash, Nagad, bank, PortPOS). Stored as a private CPT with postmeta instead of
 * a custom table (same no-extra-tables standard as every other record in this
 * plugin), so backups, exports and uninstall all keep working the WordPress way.
 *
 * Meta:
 *   _tmr_date      Y-m-d the money moved (reports filter on this, not post_date)
 *   _tmr_amount    always positive; _tmr_dir says which way it went
 *   _tmr_dir       in | out | move
 *   _tmr_kind      advance | order_payment | sale | income | expense | staff_pay | stock_in | transfer
 *   _tmr_method    cash | bkash | nagad | bank | portpos (the "from" side of a move)
 *   _tmr_to_method destination of a move
 *   _tmr_category  expense/income category key (see expense_categories())
 *   _tmr_order_id, _tmr_staff_id, _tmr_pay_month, _tmr_note, ... per kind
 */
class TMR_Txn_Post_Type
{
    const POST_TYPE = 'tmr_txn';

    /** Kinds that are part of the profit-and-loss income line. */
    const INCOME_KINDS = array('advance', 'order_payment', 'sale', 'income');

    /** Kinds that are part of the profit-and-loss expense line (stock_in is inventory, not cost). */
    const EXPENSE_KINDS = array('expense', 'staff_pay');

    /**
     * Owner money is a move between the owner's pocket and the shop, not the
     * shop earning or spending — balances include it, profit-and-loss doesn't.
     */
    const OWNER_CATEGORIES = array('owner_in', 'owner_out');

    public function __construct()
    {
        add_action('init', array($this, 'register'));
    }

    public function register()
    {
        register_post_type(self::POST_TYPE, array(
            'label'           => __('লেনদেন', 'tailor-manager'),
            'public'          => false,
            'show_ui'         => false,
            'show_in_menu'    => false,
            'supports'        => array('title'),
            'capability_type' => 'post',
            'map_meta_cap'    => true,
        ));
    }

    /**
     * @return array<string,string> every money place the shop can hold money in.
     */
    public static function methods()
    {
        $methods = array(
            'cash'    => __('ক্যাশ', 'tailor-manager'),
            'bkash'   => __('বিকাশ', 'tailor-manager'),
            'nagad'   => __('নগদ', 'tailor-manager'),
            'bank'    => __('ব্যাংক', 'tailor-manager'),
            'portpos' => __('PortPOS (অনলাইন)', 'tailor-manager'),
        );

        /**
         * Lets a shop add its own money places (e.g. Rocket) without editing the plugin.
         *
         * @param array<string,string> $methods key => label
         */
        return apply_filters('tmr_payment_methods', $methods);
    }

    /**
     * @return array<string,string> methods a person picks by hand in a form —
     *         PortPOS money only ever arrives through the gateway itself.
     */
    public static function manual_methods()
    {
        $methods = self::methods();
        unset($methods['portpos']);
        return $methods;
    }

    public static function method_label($key)
    {
        $methods = self::methods();
        if (isset($methods[$key])) {
            return $methods[$key];
        }
        return '' === (string) $key ? __('জানা নেই', 'tailor-manager') : (string) $key;
    }

    public static function sanitize_method($key, $allow_portpos = false)
    {
        $key = sanitize_key((string) $key);
        $methods = $allow_portpos ? self::methods() : self::manual_methods();
        return isset($methods[$key]) ? $key : 'cash';
    }

    /**
     * @return array<string,string> built-in expense categories plus the shop's own.
     */
    public static function expense_categories()
    {
        $built_in = array(
            'rent'      => __('দোকান ভাড়া', 'tailor-manager'),
            'utility'   => __('বিদ্যুৎ, গ্যাস ও পানি বিল', 'tailor-manager'),
            'salary'    => __('স্টাফের বেতন', 'tailor-manager'),
            'wage'      => __('কারিগরের মজুরি', 'tailor-manager'),
            'fabric'    => __('কাপড় ও মাল কেনা', 'tailor-manager'),
            'stock'     => __('রেডিমেড মাল কেনা', 'tailor-manager'),
            'tea'       => __('চা-নাস্তা', 'tailor-manager'),
            'transport' => __('যাতায়াত ও ডেলিভারি', 'tailor-manager'),
            'repair'    => __('মেশিন ও মেরামত', 'tailor-manager'),
            'owner_out' => __('মালিকের নেওয়া টাকা', 'tailor-manager'),
            'other'     => __('অন্যান্য খরচ', 'tailor-manager'),
        );

        $custom = get_option('tmr_expense_categories_custom', array());
        if (!is_array($custom)) {
            $custom = array();
        }

        // Shop's own categories go before "অন্যান্য খরচ" so the catch-all stays last.
        $other = array('other' => $built_in['other']);
        unset($built_in['other']);

        return array_merge($built_in, $custom, $other);
    }

    /**
     * @return array<string,string> expense categories a person picks by hand —
     *         staff pay and stock purchases are recorded from their own screens.
     */
    public static function manual_expense_categories()
    {
        $cats = self::expense_categories();
        unset($cats['salary'], $cats['wage'], $cats['stock']);
        return $cats;
    }

    /**
     * @return array<string,string>
     */
    public static function income_categories()
    {
        return array(
            'misc_income' => __('অন্যান্য আয়', 'tailor-manager'),
            'owner_in'    => __('মালিকের দেওয়া টাকা', 'tailor-manager'),
        );
    }

    public static function category_label($key)
    {
        $all = array_merge(self::expense_categories(), self::income_categories());
        return isset($all[$key]) ? $all[$key] : (string) $key;
    }

    /**
     * Adds a shop-defined expense category and returns its key.
     */
    public static function add_custom_category($label)
    {
        $label = sanitize_text_field($label);
        if ('' === $label) {
            return '';
        }

        foreach (self::expense_categories() as $key => $existing) {
            if (0 === strcasecmp($existing, $label)) {
                return $key;
            }
        }

        $custom = get_option('tmr_expense_categories_custom', array());
        if (!is_array($custom)) {
            $custom = array();
        }

        $key = 'c_' . substr(md5($label . microtime()), 0, 8);
        $custom[$key] = $label;
        update_option('tmr_expense_categories_custom', $custom, false);

        return $key;
    }

    /**
     * Readable name for a kind, as shown in the cash book.
     */
    public static function kind_label($kind)
    {
        $labels = array(
            'advance'       => __('অর্ডারের অগ্রিম', 'tailor-manager'),
            'order_payment' => __('অর্ডারের টাকা জমা', 'tailor-manager'),
            'sale'          => __('রেডিমেড বিক্রি', 'tailor-manager'),
            'income'        => __('আয়', 'tailor-manager'),
            'expense'       => __('খরচ', 'tailor-manager'),
            'staff_pay'     => __('বেতন / মজুরি', 'tailor-manager'),
            'stock_in'      => __('স্টক কেনা', 'tailor-manager'),
            'transfer'      => __('টাকা সরানো', 'tailor-manager'),
        );
        return isset($labels[$kind]) ? $labels[$kind] : $kind;
    }

    public static function dir_for_kind($kind)
    {
        if ('transfer' === $kind) {
            return 'move';
        }
        return in_array($kind, self::INCOME_KINDS, true) ? 'in' : 'out';
    }

    /**
     * Creates one cash-book entry.
     *
     * @param array $args kind, amount, date, method, plus any per-kind extras
     *                    (to_method, category, order_id, staff_id, pay_month,
     *                    note, title, lines, ...). Keys map to `_tmr_{key}` meta.
     * @return int|WP_Error new post ID
     */
    public static function create(array $args)
    {
        $kind   = isset($args['kind']) ? sanitize_key($args['kind']) : '';
        $amount = isset($args['amount']) ? round((float) $args['amount'], 2) : 0;

        if ('' === $kind || $amount <= 0) {
            return new WP_Error('tmr_txn_invalid', __('টাকার পরিমাণ শূন্যের বেশি হতে হবে।', 'tailor-manager'));
        }

        $date = isset($args['date']) ? self::sanitize_date($args['date']) : current_time('Y-m-d');

        $post_id = wp_insert_post(array(
            'post_type'   => self::POST_TYPE,
            'post_status' => 'publish',
            'post_title'  => isset($args['title']) ? sanitize_text_field($args['title']) : self::kind_label($kind),
        ), true);

        if (is_wp_error($post_id)) {
            return $post_id;
        }

        update_post_meta($post_id, '_tmr_kind', $kind);
        update_post_meta($post_id, '_tmr_dir', self::dir_for_kind($kind));
        update_post_meta($post_id, '_tmr_amount', $amount);
        update_post_meta($post_id, '_tmr_date', $date);
        update_post_meta($post_id, '_tmr_method', isset($args['method']) ? sanitize_key($args['method']) : 'cash');
        update_post_meta($post_id, '_tmr_created_by', get_current_user_id());

        $skip = array('kind', 'amount', 'date', 'method', 'title');
        foreach ($args as $key => $value) {
            if (in_array($key, $skip, true)) {
                continue;
            }
            update_post_meta($post_id, '_tmr_' . sanitize_key($key), $value);
        }

        do_action('tmr_txn_created', $post_id, $kind);

        return $post_id;
    }

    /**
     * Updates the amount/date/method of an existing entry in place.
     */
    public static function update($txn_id, array $args)
    {
        if (isset($args['amount'])) {
            update_post_meta($txn_id, '_tmr_amount', round((float) $args['amount'], 2));
        }
        if (isset($args['date'])) {
            update_post_meta($txn_id, '_tmr_date', self::sanitize_date($args['date']));
        }
        if (isset($args['method'])) {
            update_post_meta($txn_id, '_tmr_method', sanitize_key($args['method']));
        }
        if (isset($args['title'])) {
            wp_update_post(array('ID' => $txn_id, 'post_title' => sanitize_text_field($args['title'])));
        }
    }

    /**
     * Deletes an entry, then tells listeners what it was (order due, stock and
     * staff balances depend on it) with a snapshot of its meta, since the post
     * itself no longer exists by then.
     */
    public static function delete($txn_id)
    {
        $post = get_post($txn_id);
        if (!$post || self::POST_TYPE !== $post->post_type) {
            return false;
        }

        $snapshot = array();
        foreach (get_post_meta($txn_id) as $key => $values) {
            if (0 === strpos($key, '_tmr_')) {
                $snapshot[substr($key, 5)] = maybe_unserialize($values[0]);
            }
        }

        $deleted = (bool) wp_delete_post($txn_id, true);
        if ($deleted) {
            do_action('tmr_txn_deleted', (int) $txn_id, isset($snapshot['kind']) ? $snapshot['kind'] : '', $snapshot);
        }
        return $deleted;
    }

    public static function is_txn($txn_id)
    {
        $post = get_post($txn_id);
        return $post && self::POST_TYPE === $post->post_type;
    }

    /**
     * @return array plain data for one entry, ready for JSON or a table row.
     */
    public static function to_array($txn_id)
    {
        $kind     = get_post_meta($txn_id, '_tmr_kind', true);
        $method   = get_post_meta($txn_id, '_tmr_method', true);
        $category = get_post_meta($txn_id, '_tmr_category', true);

        return array(
            'id'             => (int) $txn_id,
            'kind'           => $kind,
            'kind_label'     => self::kind_label($kind),
            'dir'            => get_post_meta($txn_id, '_tmr_dir', true),
            'amount'         => (float) get_post_meta($txn_id, '_tmr_amount', true),
            'date'           => get_post_meta($txn_id, '_tmr_date', true),
            'method'         => $method,
            'method_label'   => self::method_label($method),
            'to_method'      => get_post_meta($txn_id, '_tmr_to_method', true),
            'category'       => $category,
            'category_label' => $category ? self::category_label($category) : '',
            'title'          => get_the_title($txn_id),
            'note'           => (string) get_post_meta($txn_id, '_tmr_note', true),
            'order_id'       => (int) get_post_meta($txn_id, '_tmr_order_id', true),
            'staff_id'       => (int) get_post_meta($txn_id, '_tmr_staff_id', true),
        );
    }

    /**
     * @return int[] IDs of entries matching the given meta, newest date first.
     */
    public static function find(array $meta, $limit = -1)
    {
        $meta_query = array('relation' => 'AND');
        foreach ($meta as $key => $value) {
            $meta_query[] = array('key' => '_tmr_' . $key, 'value' => $value);
        }

        return get_posts(array(
            'post_type'      => self::POST_TYPE,
            'post_status'    => 'publish',
            'posts_per_page' => $limit,
            'fields'         => 'ids',
            'meta_query'     => $meta_query,
            'meta_key'       => '_tmr_date',
            'orderby'        => array('meta_value' => 'DESC', 'ID' => 'DESC'),
            'no_found_rows'  => true,
        ));
    }

    public static function sanitize_date($value)
    {
        $value = sanitize_text_field((string) $value);
        $parsed = DateTime::createFromFormat('Y-m-d', $value);
        if ($parsed && $parsed->format('Y-m-d') === $value) {
            return $value;
        }
        return current_time('Y-m-d');
    }

    public static function sanitize_month($value)
    {
        $value = sanitize_text_field((string) $value);
        return preg_match('/^\d{4}-(0[1-9]|1[0-2])$/', $value) ? $value : current_time('Y-m');
    }
}
