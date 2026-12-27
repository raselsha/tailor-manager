<?php
defined('ABSPATH') || exit;

/**
 * Excel downloads: one list at a time from its own screen, or everything at
 * once from Settings as a backup workbook (a sheet per kind of data, including
 * every order's measurements — the part of a tailor's records hardest to lose).
 */
class TMR_Export
{
    const ACTION = 'tmr_export';

    public function __construct()
    {
        add_action('admin_post_' . self::ACTION, array($this, 'handle'));
    }

    public static function url($type, array $args = array())
    {
        return wp_nonce_url(add_query_arg(array_merge(array('action' => self::ACTION, 'type' => $type), $args), admin_url('admin-post.php')), self::ACTION . '_' . $type);
    }

    /**
     * "Excel" link-button for a list screen.
     */
    public static function button($type, array $args = array(), $label = '')
    {
        $label = '' !== $label ? $label : __('Excel', 'tailor-manager');
        return '<a class="tmr-btn-outline tmr-btn-sm tmr-fin-export" href="' . esc_url(self::url($type, $args)) . '">'
            . '<svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M21 15v4a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2v-4"></path><polyline points="7 10 12 15 17 10"></polyline><line x1="12" y1="15" x2="12" y2="3"></line></svg>'
            . esc_html($label) . '</a>';
    }

    public function handle()
    {
        $type = isset($_GET['type']) ? sanitize_key($_GET['type']) : '';
        if (!current_user_can(TMR_Panel_Shell::CAPABILITY) || !wp_verify_nonce(isset($_GET['_wpnonce']) ? sanitize_text_field(wp_unslash($_GET['_wpnonce'])) : '', self::ACTION . '_' . $type)) {
            wp_die(esc_html__('এই পেজ দেখার অনুমতি আপনার নেই।', 'tailor-manager'));
        }
        if (!TMR_Xlsx::supported()) {
            wp_die(esc_html__('এই সার্ভারে Excel ফাইল বানানো যাচ্ছে না (PHP ZipArchive নেই)। হোস্টিংয়ে PHP zip এক্সটেনশন চালু করতে বলুন।', 'tailor-manager'));
        }

        @set_time_limit(300); // phpcs:ignore -- big shops have thousands of orders
        $from = isset($_GET['from']) ? TMR_Txn_Post_Type::sanitize_date(wp_unslash($_GET['from'])) : '2000-01-01';
        $to   = isset($_GET['to']) ? TMR_Txn_Post_Type::sanitize_date(wp_unslash($_GET['to'])) : current_time('Y-m-d');
        $month = TMR_Txn_Post_Type::sanitize_month(isset($_GET['month']) ? wp_unslash($_GET['month']) : '');

        $x = new TMR_Xlsx();
        $stamp = current_time('Y-m-d');

        switch ($type) {
            case 'orders':
                self::sheet_orders($x, $from, $to);
                $file = 'orders-' . $stamp;
                break;
            case 'customers':
                self::sheet_customers($x);
                $file = 'customers-' . $stamp;
                break;
            case 'ledger':
                self::sheet_ledger($x, $from, $to);
                $file = 'cash-book-' . $stamp;
                break;
            case 'stock':
                self::sheet_stock($x);
                $file = 'readymade-stock-' . $stamp;
                break;
            case 'sales':
                self::sheet_sales($x, $from, $to);
                $file = 'readymade-sales-' . $stamp;
                break;
            case 'staff':
                self::sheet_staff($x, $month);
                $file = 'staff-pay-' . $month;
                break;
            case 'backup':
                self::sheet_orders($x, '2000-01-01', '2999-12-31');
                self::sheet_measurements($x);
                self::sheet_customers($x);
                self::sheet_ledger($x, '2000-01-01', '2999-12-31');
                self::sheet_stock($x);
                self::sheet_sales($x, '2000-01-01', '2999-12-31');
                self::sheet_staff($x, current_time('Y-m'));
                self::sheet_staff_list($x);
                // Plain ASCII name: a Bangla shop name turns into percent-hex
                // garbage after sanitize_title(), so it isn't used here.
                $file = 'tailor-manager-backup-' . $stamp;
                break;
            default:
                wp_die(esc_html__('অজানা এক্সপোর্ট।', 'tailor-manager'));
        }

        $x->download($file . '.xlsx');
    }

    /* ---------------------------------------------------------------- */
    /* Sheets                                                             */
    /* ---------------------------------------------------------------- */

    /**
     * @return int[] order IDs dated in range, oldest first, in pages of 500 so
     *               meta can be primed per page instead of per order.
     */
    private static function order_ids($from, $to)
    {
        return get_posts(array(
            'post_type'      => TMR_Order_Post_Type::POST_TYPE,
            'post_status'    => 'publish',
            'posts_per_page' => -1,
            'fields'         => 'ids',
            'meta_query'     => array(
                'odate' => array('key' => '_tmr_order_date', 'value' => array($from, $to), 'compare' => 'BETWEEN', 'type' => 'DATE'),
            ),
            'orderby'        => array('odate' => 'ASC', 'ID' => 'ASC'),
            'no_found_rows'  => true,
        ));
    }

    private static function status_text($key)
    {
        $labels = array(
            'pending'   => __('পেন্ডিং', 'tailor-manager'),
            'ready'     => __('রেডি', 'tailor-manager'),
            'delivered' => __('ডেলিভারড', 'tailor-manager'),
            'cancelled' => __('বাতিল', 'tailor-manager'),
        );
        return isset($labels[$key]) ? $labels[$key] : $key;
    }

    private static function sheet_orders(TMR_Xlsx $x, $from, $to)
    {
        $rows = array();
        foreach (array_chunk(self::order_ids($from, $to), 500) as $chunk) {
            update_postmeta_cache($chunk);
            foreach ($chunk as $order_id) {
                $customer_id = (int) get_post_meta($order_id, '_tmr_customer_id', true);
                $summary     = TMR_Orders_Panel::get_row_summary($order_id);
                $method      = get_post_meta($order_id, '_tmr_advance_method', true);
                $rows[] = array(
                    (string) TMR_Orders_Panel::get_order_number($order_id),
                    (string) get_post_meta($order_id, '_tmr_order_date', true),
                    (string) get_post_meta($order_id, '_tmr_delivery_date', true),
                    $customer_id ? get_the_title($customer_id) : __('ওয়াক-ইন', 'tailor-manager'),
                    $customer_id ? (string) TMR_Customer_Post_Type::get_phone($customer_id) : '',
                    $summary['dress'],
                    $summary['staff'],
                    (float) get_post_meta($order_id, '_tmr_wage', true),
                    (float) get_post_meta($order_id, '_tmr_cloth_price', true),
                    (float) get_post_meta($order_id, '_tmr_total', true),
                    (float) get_post_meta($order_id, '_tmr_advance', true),
                    $method ? TMR_Txn_Post_Type::method_label($method) : '',
                    (float) get_post_meta($order_id, '_tmr_paid', true),
                    (float) get_post_meta($order_id, '_tmr_due', true),
                    self::status_text(TMR_Order_Post_Type::status_label($order_id)),
                    '1' === get_post_meta($order_id, '_tmr_urgent', true) ? __('হ্যাঁ', 'tailor-manager') : '',
                );
            }
        }

        $x->add_sheet(__('অর্ডার', 'tailor-manager'), array(
            __('অর্ডার নং', 'tailor-manager'), __('অর্ডারের তারিখ', 'tailor-manager'), __('ডেলিভারি তারিখ', 'tailor-manager'),
            __('কাস্টমার', 'tailor-manager'), __('মোবাইল', 'tailor-manager'), __('পোশাক', 'tailor-manager'), __('স্টাফ', 'tailor-manager'),
            __('মজুরি', 'tailor-manager'), __('কাপড়ের দাম', 'tailor-manager'), __('মোট', 'tailor-manager'), __('অগ্রিম', 'tailor-manager'),
            __('অগ্রিমের মাধ্যম', 'tailor-manager'), __('পরে জমা', 'tailor-manager'), __('বাকি', 'tailor-manager'),
            __('স্ট্যাটাস', 'tailor-manager'), __('জরুরি', 'tailor-manager'),
        ), $rows);
    }

    /**
     * One row per order line: who it's for, what, every measurement and design.
     */
    private static function sheet_measurements(TMR_Xlsx $x)
    {
        $labels = TMR_Measurement_Fields::get_library();
        $rows   = array();

        foreach (array_chunk(self::order_ids('2000-01-01', '2999-12-31'), 300) as $chunk) {
            update_postmeta_cache($chunk);
            foreach ($chunk as $order_id) {
                $customer_id = (int) get_post_meta($order_id, '_tmr_customer_id', true);
                foreach (TMR_Order_Post_Type::get_items($order_id) as $item) {
                    $cat_id = TMR_Order_Item_Post_Type::get_category_id($item->ID);
                    $term   = $cat_id ? get_term($cat_id, TMR_Category_Taxonomy::TAXONOMY) : null;

                    $dresses = array();
                    foreach (TMR_Order_Item_Post_Type::get_dresses($item->ID) as $d) {
                        $dresses[] = (!empty($d['dress_id']) ? get_the_title($d['dress_id']) : ($term && !is_wp_error($term) ? $term->name : '')) . ' × ' . (int) $d['quantity'];
                    }

                    $measures = array();
                    $m = get_post_meta($item->ID, '_tmr_measurements', true);
                    foreach (is_array($m) ? $m : array() as $slug => $val) {
                        if ('' !== trim((string) $val) && '0' !== (string) $val) {
                            $measures[] = (isset($labels[$slug]) ? $labels[$slug] : $slug) . ': ' . $val;
                        }
                    }

                    $designs = array();
                    $parts = get_post_meta($item->ID, '_tmr_part_selections', true);
                    foreach (is_array($parts) ? $parts : array() as $sel) {
                        $names = array();
                        foreach ((array) $sel['design_type_ids'] as $design_id) {
                            $names[] = get_the_title($design_id);
                        }
                        $designs[] = get_the_title($sel['part_id']) . ': ' . implode(', ', $names) . (!empty($sel['part_measurement']) ? ' (' . $sel['part_measurement'] . ')' : '');
                    }

                    $rows[] = array(
                        (string) TMR_Orders_Panel::get_order_number($order_id),
                        (string) get_post_meta($order_id, '_tmr_order_date', true),
                        $customer_id ? get_the_title($customer_id) : '',
                        $customer_id ? (string) TMR_Customer_Post_Type::get_phone($customer_id) : '',
                        $term && !is_wp_error($term) ? $term->name : '',
                        implode(', ', $dresses),
                        implode(' | ', $measures),
                        implode(' | ', $designs),
                        (string) get_post_meta($item->ID, '_tmr_cutter_name', true),
                        (string) get_post_meta($item->ID, '_tmr_tailor_name', true),
                    );
                }
            }
        }

        $x->add_sheet(__('মাপ ও ডিজাইন', 'tailor-manager'), array(
            __('অর্ডার নং', 'tailor-manager'), __('তারিখ', 'tailor-manager'), __('কাস্টমার', 'tailor-manager'), __('মোবাইল', 'tailor-manager'),
            __('পোশাক টাইপ', 'tailor-manager'), __('পোশাক', 'tailor-manager'), __('মাপ', 'tailor-manager'), __('ডিজাইন', 'tailor-manager'),
            __('কাটিং মাস্টার', 'tailor-manager'), __('সোয়িং অপারেটর', 'tailor-manager'),
        ), $rows);
    }

    private static function sheet_customers(TMR_Xlsx $x)
    {
        global $wpdb;

        // Order count and outstanding due per customer in one aggregate query.
        $sql = "
            SELECT c.meta_value AS customer_id, COUNT(DISTINCT p.ID) AS orders, SUM(CAST(d.meta_value AS DECIMAL(12,2))) AS due
            FROM {$wpdb->posts} p
            INNER JOIN {$wpdb->postmeta} c ON c.post_id = p.ID AND c.meta_key = '_tmr_customer_id'
            LEFT JOIN {$wpdb->postmeta} d ON d.post_id = p.ID AND d.meta_key = '_tmr_due'
            WHERE p.post_type = %s AND p.post_status = 'publish'
            GROUP BY c.meta_value
        ";
        $stats = array();
        foreach ((array) $wpdb->get_results($wpdb->prepare($sql, TMR_Order_Post_Type::POST_TYPE)) as $row) {
            $stats[(int) $row->customer_id] = $row;
        }

        $ids = get_posts(array(
            'post_type'      => TMR_Customer_Post_Type::POST_TYPE,
            'post_status'    => 'publish',
            'posts_per_page' => -1,
            'fields'         => 'ids',
            'orderby'        => 'title',
            'order'          => 'ASC',
            'no_found_rows'  => true,
        ));

        $rows = array();
        foreach (array_chunk($ids, 500) as $chunk) {
            update_postmeta_cache($chunk);
            foreach ($chunk as $id) {
                $rows[] = array(
                    get_the_title($id),
                    (string) TMR_Customer_Post_Type::get_phone($id),
                    (string) get_post_meta($id, '_tmr_address', true),
                    isset($stats[$id]) ? (int) $stats[$id]->orders : 0,
                    isset($stats[$id]) ? (float) $stats[$id]->due : 0.0,
                );
            }
        }

        $x->add_sheet(__('কাস্টমার', 'tailor-manager'), array(
            __('নাম', 'tailor-manager'), __('মোবাইল', 'tailor-manager'), __('ঠিকানা', 'tailor-manager'), __('মোট অর্ডার', 'tailor-manager'), __('মোট বাকি', 'tailor-manager'),
        ), $rows);
    }

    private static function sheet_ledger(TMR_Xlsx $x, $from, $to)
    {
        $rows = array();
        foreach (array_reverse(TMR_Ledger::rows($from, $to)) as $r) {
            $rows[] = array(
                $r['date'],
                TMR_Txn_Post_Type::kind_label($r['kind']),
                get_the_title($r['id']),
                $r['category'] ? TMR_Txn_Post_Type::category_label($r['category']) : '',
                TMR_Txn_Post_Type::method_label($r['method']),
                'move' === $r['dir'] ? TMR_Txn_Post_Type::method_label($r['to_method']) : '',
                'in' === $r['dir'] ? $r['amount'] : '',
                'out' === $r['dir'] ? $r['amount'] : '',
                'move' === $r['dir'] ? $r['amount'] : '',
                (string) get_post_meta($r['id'], '_tmr_note', true),
            );
        }

        $x->add_sheet(__('খাতা', 'tailor-manager'), array(
            __('তারিখ', 'tailor-manager'), __('ধরন', 'tailor-manager'), __('বিবরণ', 'tailor-manager'), __('খাত', 'tailor-manager'),
            __('মাধ্যম', 'tailor-manager'), __('যেখানে সরানো', 'tailor-manager'), __('আসা', 'tailor-manager'), __('যাওয়া', 'tailor-manager'),
            __('সরানো', 'tailor-manager'), __('নোট', 'tailor-manager'),
        ), $rows);
    }

    private static function sheet_stock(TMR_Xlsx $x)
    {
        $rows = array();
        foreach (TMR_Product_Post_Type::all() as $product) {
            $p = TMR_Product_Post_Type::to_array($product->ID);
            $stock = $p['stock'] ? $p['stock'] : array('' => 0);
            foreach ($stock as $size => $qty) {
                $rows[] = array($p['name'], $p['type'], (string) $size, (int) $qty, $p['buy_price'], $p['sell_price'], round($qty * $p['buy_price'], 2), 'publish' === $p['status'] ? __('সক্রিয়', 'tailor-manager') : __('নিষ্ক্রিয়', 'tailor-manager'));
            }
        }

        $x->add_sheet(__('রেডিমেড স্টক', 'tailor-manager'), array(
            __('প্রোডাক্ট', 'tailor-manager'), __('ধরন', 'tailor-manager'), __('সাইজ', 'tailor-manager'), __('সংখ্যা', 'tailor-manager'),
            __('কেনা দাম', 'tailor-manager'), __('বিক্রি দাম', 'tailor-manager'), __('স্টকের দাম', 'tailor-manager'), __('অবস্থা', 'tailor-manager'),
        ), $rows);
    }

    private static function sheet_sales(TMR_Xlsx $x, $from, $to)
    {
        $query = TMR_Ledger::query(array('from' => $from, 'to' => $to, 'kind' => 'sale', 'per_page' => -1));
        $rows  = array();
        foreach (array_reverse($query->posts) as $post) {
            $lines = get_post_meta($post->ID, '_tmr_lines', true);
            foreach (is_array($lines) ? $lines : array() as $i => $line) {
                $rows[] = array(
                    '#' . get_post_meta($post->ID, '_tmr_sale_no', true),
                    (string) get_post_meta($post->ID, '_tmr_date', true),
                    (string) get_post_meta($post->ID, '_tmr_customer_name', true),
                    (string) get_post_meta($post->ID, '_tmr_customer_phone', true),
                    (string) $line['name'],
                    (string) $line['size'],
                    (int) $line['qty'],
                    (float) $line['price'],
                    round($line['qty'] * $line['price'], 2),
                    0 === $i ? (float) get_post_meta($post->ID, '_tmr_discount', true) : '',
                    0 === $i ? (float) get_post_meta($post->ID, '_tmr_amount', true) : '',
                    0 === $i ? TMR_Txn_Post_Type::method_label(get_post_meta($post->ID, '_tmr_method', true)) : '',
                );
            }
        }

        $x->add_sheet(__('রেডিমেড বিক্রি', 'tailor-manager'), array(
            __('বিক্রি নং', 'tailor-manager'), __('তারিখ', 'tailor-manager'), __('কাস্টমার', 'tailor-manager'), __('মোবাইল', 'tailor-manager'),
            __('আইটেম', 'tailor-manager'), __('সাইজ', 'tailor-manager'), __('সংখ্যা', 'tailor-manager'), __('দাম', 'tailor-manager'),
            __('লাইন মোট', 'tailor-manager'), __('ছাড়', 'tailor-manager'), __('বিক্রি মোট', 'tailor-manager'), __('মাধ্যম', 'tailor-manager'),
        ), $rows);
    }

    private static function sheet_staff(TMR_Xlsx $x, $month)
    {
        $rows = array();
        foreach (get_posts(array('post_type' => TMR_Staff_Post_Type::POST_TYPE, 'post_status' => array('publish', 'draft'), 'posts_per_page' => -1, 'orderby' => 'title', 'order' => 'ASC')) as $member) {
            $s = TMR_Staff_Pay::month_summary($member->ID, $month);
            $rows[] = array(
                $member->post_title,
                'salary' === $s['type'] ? __('মাসিক বেতন', 'tailor-manager') : __('পিস রেট', 'tailor-manager'),
                'salary' === $s['type'] ? TMR_Staff_Pay::salary($member->ID) : '',
                $s['earned'],
                $s['paid'],
                $s['remaining'],
                null === $s['balance'] ? '' : $s['balance'],
            );
        }

        $x->add_sheet(sprintf(
            /* translators: %s: month and year */
            __('বেতন-মজুরি %s', 'tailor-manager'),
            TMR_Staff_Pay::month_label($month)
        ), array(
            __('স্টাফ', 'tailor-manager'), __('ধরন', 'tailor-manager'), __('মাসিক বেতন', 'tailor-manager'), __('এই মাসের পাওনা', 'tailor-manager'),
            __('দেওয়া হয়েছে', 'tailor-manager'), __('এই মাসের বাকি', 'tailor-manager'), __('মোট বাকি', 'tailor-manager'),
        ), $rows);
    }

    private static function sheet_staff_list(TMR_Xlsx $x)
    {
        $rows = array();
        foreach (get_posts(array('post_type' => TMR_Staff_Post_Type::POST_TYPE, 'post_status' => array('publish', 'draft'), 'posts_per_page' => -1, 'orderby' => 'title', 'order' => 'ASC')) as $member) {
            $rows[] = array(
                $member->post_title,
                'salary' === TMR_Staff_Pay::pay_type($member->ID) ? __('মাসিক বেতন', 'tailor-manager') : __('পিস রেট', 'tailor-manager'),
                TMR_Staff_Pay::salary($member->ID),
                'publish' === $member->post_status ? __('সক্রিয়', 'tailor-manager') : __('নিষ্ক্রিয়', 'tailor-manager'),
            );
        }
        $x->add_sheet(__('স্টাফ', 'tailor-manager'), array(__('নাম', 'tailor-manager'), __('পারিশ্রমিক', 'tailor-manager'), __('মাসিক বেতন', 'tailor-manager'), __('অবস্থা', 'tailor-manager')), $rows);
    }

    /**
     * Settings card: one-click backup of everything as Excel.
     */
    public static function render_card()
    {
        ?>
        <div class="tmr-card-plain">
            <h3 style="margin:0 0 8px;font-size:15px;"><?php esc_html_e('ডেটা ব্যাকআপ (Excel)', 'tailor-manager'); ?></h3>
            <p class="tmr-form-hint" style="margin:0 0 16px;"><?php esc_html_e('এক ক্লিকে সব অর্ডার, প্রতিটি অর্ডারের মাপ ও ডিজাইন, কাস্টমার, টাকার খাতা, রেডিমেড স্টক ও বিক্রি আর স্টাফের হিসাব — আলাদা আলাদা শিটে একটি Excel ফাইলে নেমে যাবে। মাসে অন্তত একবার নামিয়ে নিরাপদ জায়গায় রাখুন।', 'tailor-manager'); ?></p>
            <?php if (TMR_Xlsx::supported()) : ?>
                <a class="tmr-btn-add" href="<?php echo esc_url(self::url('backup')); ?>"><?php esc_html_e('সব ডেটা Excel-এ নামান', 'tailor-manager'); ?></a>
            <?php else : ?>
                <p class="tmr-form-hint" style="color:#b91c1c;"><?php esc_html_e('এই সার্ভারে Excel ফাইল বানানো যাচ্ছে না (PHP ZipArchive নেই)। হোস্টিংয়ে PHP zip এক্সটেনশন চালু করতে বলুন।', 'tailor-manager'); ?></p>
            <?php endif; ?>
        </div>
        <?php
    }
}
