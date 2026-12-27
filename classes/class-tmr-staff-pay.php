<?php
defined('ABSPATH') || exit;

/**
 * Staff salary and per-piece wages.
 *
 * Each staff record chooses how it's paid (_tmr_pay_type):
 *   piece  — earns a rate per finished piece. Rates live on each dress
 *            (_tmr_rate_tailor, _tmr_rate_cutter; a category-only order line
 *            falls back to the category term's own rates).
 *   salary — a fixed monthly amount (_tmr_salary).
 *
 * Piece wages are credited when an order becomes ready (or is delivered
 * straight away) and are snapshotted on the order itself, so a later rate
 * change never rewrites last month's wages:
 *   _tmr_wage_lines   [{staff_id, name, role, dress, qty, rate, amount}]
 *   _tmr_wage_date    Y-m-d the work was credited
 *   _tmr_wage_s{ID}   that staff member's total on this order (for fast SUMs)
 * Moving an order back to pending removes its wages; cancelling keeps them
 * (the work was done). Payments are cash-book entries (kind staff_pay) with
 * _tmr_staff_id and _tmr_pay_month (the month they're paid for).
 */
class TMR_Staff_Pay
{
    /** @var array<string,int>|null lowercased staff name => staff post ID */
    private static $name_map = null;

    public function __construct()
    {
        add_action('tmr_order_status_changed', array($this, 'on_status_changed'), 5, 3);
        add_action('tmr_order_saved', array($this, 'on_order_saved'), 20, 2);

        add_action('wp_ajax_tmr_staff_pay_save', array($this, 'ajax_save_payment'));
        add_action('wp_ajax_tmr_staff_pay_delete', array($this, 'ajax_delete_payment'));
        add_action('wp_ajax_tmr_staff_pay_details', array($this, 'ajax_details'));
    }

    /* ---------------------------------------------------------------- */
    /* Settings on staff and dress                                        */
    /* ---------------------------------------------------------------- */

    public static function pay_type($staff_id)
    {
        return 'salary' === get_post_meta($staff_id, '_tmr_pay_type', true) ? 'salary' : 'piece';
    }

    public static function salary($staff_id)
    {
        return (float) get_post_meta($staff_id, '_tmr_salary', true);
    }

    /**
     * @return array{tailor: float, cutter: float}
     */
    public static function rates($dress_id, $category_id = 0)
    {
        if ($dress_id > 0) {
            return array(
                'tailor' => (float) get_post_meta($dress_id, '_tmr_rate_tailor', true),
                'cutter' => (float) get_post_meta($dress_id, '_tmr_rate_cutter', true),
            );
        }

        return array(
            'tailor' => $category_id ? (float) get_term_meta($category_id, '_tmr_rate_tailor', true) : 0.0,
            'cutter' => $category_id ? (float) get_term_meta($category_id, '_tmr_rate_cutter', true) : 0.0,
        );
    }

    /**
     * Order lines name staff by free text (the order form's combobox), so this
     * matches that text back to a staff record — same trimmed, case-insensitive
     * rule My Orders already uses.
     */
    public static function staff_id_by_name($name)
    {
        $name = self::normalize_name($name);
        if ('' === $name) {
            return 0;
        }

        if (null === self::$name_map) {
            self::$name_map = array();
            $staff = get_posts(array(
                'post_type'      => TMR_Staff_Post_Type::POST_TYPE,
                'post_status'    => array('publish', 'draft'),
                'posts_per_page' => -1,
                'orderby'        => 'ID',
                'order'          => 'ASC',
            ));
            foreach ($staff as $member) {
                $key = self::normalize_name($member->post_title);
                if ('' !== $key && !isset(self::$name_map[$key])) {
                    self::$name_map[$key] = (int) $member->ID;
                }
            }
        }

        return isset(self::$name_map[$name]) ? self::$name_map[$name] : 0;
    }

    private static function normalize_name($name)
    {
        $name = trim(preg_replace('/\s+/u', ' ', (string) $name));
        if (class_exists('Normalizer')) {
            $normalized = Normalizer::normalize($name, Normalizer::FORM_C);
            if (false !== $normalized) {
                $name = $normalized;
            }
        }
        return function_exists('mb_strtolower') ? mb_strtolower($name) : strtolower($name);
    }

    /* ---------------------------------------------------------------- */
    /* Crediting wages on orders                                          */
    /* ---------------------------------------------------------------- */

    public function on_status_changed($order_id, $old_status, $new_status)
    {
        if (in_array($new_status, array('ready', 'delivered'), true)) {
            if ('' === (string) get_post_meta($order_id, '_tmr_ready_date', true)) {
                update_post_meta($order_id, '_tmr_ready_date', current_time('Y-m-d'));
            }
            if ('' === (string) get_post_meta($order_id, '_tmr_wage_date', true)) {
                self::credit($order_id, current_time('Y-m-d'));
            }
            return;
        }

        if ('pending' === $new_status) {
            delete_post_meta($order_id, '_tmr_ready_date');
            self::clear($order_id);
        }
    }

    /**
     * An order whose wages are already credited gets them recomputed when it's
     * edited (staff or pieces may have changed) — keeping the original date.
     */
    public function on_order_saved($order_id, $is_new)
    {
        $date = (string) get_post_meta($order_id, '_tmr_wage_date', true);
        if ('' !== $date) {
            self::credit($order_id, $date);
        }
    }

    /**
     * @return array<int,array{staff_id:int,name:string,role:string,dress:string,qty:int,rate:float,amount:float}>
     */
    public static function compute_lines($order_id)
    {
        $lines = array();

        foreach (TMR_Order_Post_Type::get_items($order_id) as $item) {
            $category_id = TMR_Order_Item_Post_Type::get_category_id($item->ID);
            $term        = $category_id ? get_term($category_id, TMR_Category_Taxonomy::TAXONOMY) : null;
            $roles       = array(
                'tailor' => (string) get_post_meta($item->ID, '_tmr_tailor_name', true),
                'cutter' => (string) get_post_meta($item->ID, '_tmr_cutter_name', true),
            );

            foreach (TMR_Order_Item_Post_Type::get_dresses($item->ID) as $d) {
                $dress_id = !empty($d['dress_id']) ? (int) $d['dress_id'] : 0;
                $qty      = max(1, (int) $d['quantity']);
                $rates    = self::rates($dress_id, $category_id);
                $dress    = $dress_id ? get_the_title($dress_id) : ($term && !is_wp_error($term) ? $term->name : '');

                foreach ($roles as $role => $name) {
                    $staff_id = self::staff_id_by_name($name);
                    $rate     = $rates[$role];
                    if (!$staff_id || $rate <= 0 || 'piece' !== self::pay_type($staff_id)) {
                        continue;
                    }
                    $lines[] = array(
                        'staff_id' => $staff_id,
                        'name'     => get_the_title($staff_id),
                        'role'     => $role,
                        'dress'    => $dress,
                        'qty'      => $qty,
                        'rate'     => $rate,
                        'amount'   => round($rate * $qty, 2),
                    );
                }
            }
        }

        return $lines;
    }

    public static function credit($order_id, $date)
    {
        self::clear($order_id);

        $lines = self::compute_lines($order_id);
        $per_staff = array();
        foreach ($lines as $line) {
            $per_staff[$line['staff_id']] = (isset($per_staff[$line['staff_id']]) ? $per_staff[$line['staff_id']] : 0) + $line['amount'];
        }

        update_post_meta($order_id, '_tmr_wage_lines', $lines);
        update_post_meta($order_id, '_tmr_wage_date', TMR_Txn_Post_Type::sanitize_date($date));
        foreach ($per_staff as $staff_id => $amount) {
            update_post_meta($order_id, '_tmr_wage_s' . (int) $staff_id, round($amount, 2));
        }
    }

    public static function clear($order_id)
    {
        $old = get_post_meta($order_id, '_tmr_wage_lines', true);
        if (is_array($old)) {
            foreach ($old as $line) {
                if (!empty($line['staff_id'])) {
                    delete_post_meta($order_id, '_tmr_wage_s' . (int) $line['staff_id']);
                }
            }
        }
        delete_post_meta($order_id, '_tmr_wage_lines');
        delete_post_meta($order_id, '_tmr_wage_date');
    }

    /* ---------------------------------------------------------------- */
    /* Totals                                                             */
    /* ---------------------------------------------------------------- */

    /**
     * Piece wages credited to one staff member between two dates (inclusive).
     */
    public static function earned_piece($staff_id, $from, $to)
    {
        global $wpdb;

        $sql = "
            SELECT SUM(CAST(w.meta_value AS DECIMAL(12,2)))
            FROM {$wpdb->postmeta} w
            INNER JOIN {$wpdb->postmeta} d ON d.post_id = w.post_id AND d.meta_key = '_tmr_wage_date'
            INNER JOIN {$wpdb->posts} p ON p.ID = w.post_id AND p.post_status = 'publish'
            WHERE w.meta_key = %s AND d.meta_value BETWEEN %s AND %s
        ";

        return round((float) $wpdb->get_var($wpdb->prepare($sql, '_tmr_wage_s' . (int) $staff_id, $from, $to)), 2);
    }

    /**
     * Paid to one staff member for the given month (Y-m), or for all time when $month is ''.
     */
    public static function paid($staff_id, $month = '')
    {
        $meta = array('kind' => 'staff_pay', 'staff_id' => (int) $staff_id);
        if ('' !== $month) {
            $meta['pay_month'] = $month;
        }

        $total = 0.0;
        foreach (TMR_Txn_Post_Type::find($meta) as $txn_id) {
            $total += (float) get_post_meta($txn_id, '_tmr_amount', true);
        }
        return round($total, 2);
    }

    /**
     * One staff member's numbers for a month.
     *
     * @return array{type:string,earned:float,paid:float,remaining:float,balance:float|null}
     */
    public static function month_summary($staff_id, $month)
    {
        $type  = self::pay_type($staff_id);
        $first = $month . '-01';
        $last  = gmdate('Y-m-t', strtotime($first));

        $earned = 'salary' === $type ? self::salary($staff_id) : self::earned_piece($staff_id, $first, $last);
        $paid   = self::paid($staff_id, $month);

        // Piece workers often take money ahead and settle later, so the running
        // balance across every month is what actually matters to them.
        $balance = null;
        if ('piece' === $type) {
            $balance = round(self::earned_piece($staff_id, '2000-01-01', '2999-12-31') - self::paid($staff_id), 2);
        }

        return array(
            'type'      => $type,
            'earned'    => round($earned, 2),
            'paid'      => $paid,
            'remaining' => round($earned - $paid, 2),
            'balance'   => $balance,
        );
    }

    /**
     * Work credited to a staff member in a month, line by line.
     */
    public static function month_lines($staff_id, $month)
    {
        $first = $month . '-01';
        $last  = gmdate('Y-m-t', strtotime($first));

        $order_ids = get_posts(array(
            'post_type'      => TMR_Order_Post_Type::POST_TYPE,
            'post_status'    => 'publish',
            'posts_per_page' => -1,
            'fields'         => 'ids',
            'meta_query'     => array(
                'relation' => 'AND',
                'wage_date' => array('key' => '_tmr_wage_date', 'value' => array($first, $last), 'compare' => 'BETWEEN', 'type' => 'DATE'),
                array('key' => '_tmr_wage_s' . (int) $staff_id, 'compare' => 'EXISTS'),
            ),
            'orderby'        => array('wage_date' => 'ASC'),
            'no_found_rows'  => true,
        ));

        $rows = array();
        foreach ($order_ids as $order_id) {
            $lines = get_post_meta($order_id, '_tmr_wage_lines', true);
            if (!is_array($lines)) {
                continue;
            }
            foreach ($lines as $line) {
                if ((int) $line['staff_id'] !== (int) $staff_id) {
                    continue;
                }
                $rows[] = array(
                    'date'     => TMR_Orders_Panel::format_date_bn(get_post_meta($order_id, '_tmr_wage_date', true), true),
                    'order_no' => TMR_Orders_Panel::get_order_number($order_id),
                    'dress'    => $line['dress'],
                    'role'     => 'cutter' === $line['role'] ? __('কাটিং', 'tailor-manager') : __('সেলাই', 'tailor-manager'),
                    'qty'      => (int) $line['qty'],
                    'rate'     => (float) $line['rate'],
                    'amount'   => (float) $line['amount'],
                );
            }
        }

        return $rows;
    }

    /* ---------------------------------------------------------------- */
    /* Screens                                                            */
    /* ---------------------------------------------------------------- */

    /**
     * @return string[] month names, January first (translatable, same list finance.js gets)
     */
    public static function month_names()
    {
        return array(
            __('জানুয়ারি', 'tailor-manager'), __('ফেব্রুয়ারি', 'tailor-manager'), __('মার্চ', 'tailor-manager'), __('এপ্রিল', 'tailor-manager'),
            __('মে', 'tailor-manager'), __('জুন', 'tailor-manager'), __('জুলাই', 'tailor-manager'), __('আগস্ট', 'tailor-manager'),
            __('সেপ্টেম্বর', 'tailor-manager'), __('অক্টোবর', 'tailor-manager'), __('নভেম্বর', 'tailor-manager'), __('ডিসেম্বর', 'tailor-manager'),
        );
    }

    public static function month_label($month)
    {
        $months = self::month_names();
        $ts = strtotime($month . '-01');
        return $months[(int) gmdate('n', $ts) - 1] . ' ' . gmdate('Y', $ts);
    }

    /**
     * "27 ডিসেম্বর, 2026" — the exact text finance.js writes after a pick, so a
     * date field never changes look between page load and the first click.
     */
    public static function date_display($ymd)
    {
        $parts = explode('-', (string) $ymd);
        if (3 !== count($parts)) {
            return '';
        }
        $months = self::month_names();
        $m = (int) $parts[1];
        return isset($months[$m - 1]) ? (int) $parts[2] . ' ' . $months[$m - 1] . ', ' . $parts[0] : '';
    }

    /**
     * "বেতন ও মজুরি" tab of the Staff page.
     */
    public static function render_tab()
    {
        $month = TMR_Txn_Post_Type::sanitize_month(isset($_GET['month']) ? wp_unslash($_GET['month']) : '');
        $prev  = gmdate('Y-m', strtotime($month . '-01 -1 month'));
        $next  = gmdate('Y-m', strtotime($month . '-01 +1 month'));
        $base  = admin_url('admin.php?page=tmr-staff&tab=pay');

        $staff = get_posts(array(
            'post_type'      => TMR_Staff_Post_Type::POST_TYPE,
            'post_status'    => array('publish', 'draft'),
            'posts_per_page' => -1,
            'orderby'        => 'title',
            'order'          => 'ASC',
        ));

        $totals = array('earned' => 0, 'paid' => 0, 'remaining' => 0);
        ?>
        <div class="tmr-fin-toolbar">
            <div class="tmr-fin-month-nav">
                <a class="tmr-fin-month-nav__btn" href="<?php echo esc_url(add_query_arg('month', $prev, $base)); ?>" aria-label="<?php esc_attr_e('আগের মাস', 'tailor-manager'); ?>">&lsaquo;</a>
                <strong class="tmr-fin-month-nav__label"><?php echo esc_html(self::month_label($month)); ?></strong>
                <a class="tmr-fin-month-nav__btn" href="<?php echo esc_url(add_query_arg('month', $next, $base)); ?>" aria-label="<?php esc_attr_e('পরের মাস', 'tailor-manager'); ?>">&rsaquo;</a>
            </div>
            <p class="tmr-form-hint tmr-fin-toolbar__hint"><?php esc_html_e('পিস রেটের স্টাফের মজুরি অর্ডার রেডি হলে নিজে থেকেই জমা হয়। রেট বসাতে হয় "পোশাক" পাতায়, প্রতিটি পোশাকে।', 'tailor-manager'); ?></p>
            <?php echo TMR_Export::button('staff', array('month' => $month)); // phpcs:ignore -- self-escaped ?>
        </div>

        <div class="tmr-card">
            <div class="tmr-table-cards">
            <table class="tmr-table tmr-fin-table">
                <thead>
                    <tr>
                        <th><?php esc_html_e('স্টাফ', 'tailor-manager'); ?></th>
                        <th><?php esc_html_e('ধরন', 'tailor-manager'); ?></th>
                        <th class="tmr-fin-num"><?php esc_html_e('এই মাসের পাওনা', 'tailor-manager'); ?></th>
                        <th class="tmr-fin-num"><?php esc_html_e('দেওয়া হয়েছে', 'tailor-manager'); ?></th>
                        <th class="tmr-fin-num"><?php esc_html_e('এই মাসের বাকি', 'tailor-manager'); ?></th>
                        <th class="tmr-fin-num"><?php esc_html_e('মোট বাকি', 'tailor-manager'); ?></th>
                        <th></th>
                    </tr>
                </thead>
                <tbody>
                    <?php if (empty($staff)) : ?>
                        <tr><td colspan="7" class="tmr-empty"><?php esc_html_e('এখনো কোনো স্টাফ যোগ করা হয়নি।', 'tailor-manager'); ?></td></tr>
                    <?php endif; ?>
                    <?php foreach ($staff as $member) :
                        $s = self::month_summary($member->ID, $month);
                        $totals['earned'] += $s['earned'];
                        $totals['paid'] += $s['paid'];
                        $totals['remaining'] += $s['remaining'];
                        ?>
                        <tr>
                            <td data-label="<?php esc_attr_e('স্টাফ', 'tailor-manager'); ?>"><strong><?php echo esc_html($member->post_title); ?></strong><?php echo 'draft' === $member->post_status ? ' <span class="tmr-badge tmr-badge-gray">' . esc_html__('নিষ্ক্রিয়', 'tailor-manager') . '</span>' : ''; ?></td>
                            <td data-label="<?php esc_attr_e('ধরন', 'tailor-manager'); ?>">
                                <?php if ('salary' === $s['type']) : ?>
                                    <span class="tmr-badge tmr-badge-purple"><?php echo esc_html(sprintf(
                                        /* translators: %s: monthly salary */
                                        __('মাসিক বেতন %s', 'tailor-manager'),
                                        TMR_Panel_Shell::format_money(self::salary($member->ID))
                                    )); ?></span>
                                <?php else : ?>
                                    <span class="tmr-badge tmr-badge-blue"><?php esc_html_e('পিস রেট', 'tailor-manager'); ?></span>
                                <?php endif; ?>
                            </td>
                            <td data-label="<?php esc_attr_e('এই মাসের পাওনা', 'tailor-manager'); ?>" class="tmr-fin-num"><?php echo esc_html(TMR_Panel_Shell::format_money($s['earned'])); ?></td>
                            <td data-label="<?php esc_attr_e('দেওয়া হয়েছে', 'tailor-manager'); ?>" class="tmr-fin-num"><?php echo esc_html(TMR_Panel_Shell::format_money($s['paid'])); ?></td>
                            <td data-label="<?php esc_attr_e('এই মাসের বাকি', 'tailor-manager'); ?>" class="tmr-fin-num <?php echo $s['remaining'] > 0 ? 'tmr-fin-due' : ''; ?>"><?php echo esc_html(TMR_Panel_Shell::format_money($s['remaining'])); ?></td>
                            <td data-label="<?php esc_attr_e('মোট বাকি', 'tailor-manager'); ?>" class="tmr-fin-num"><?php echo null === $s['balance'] ? '—' : esc_html(TMR_Panel_Shell::format_money($s['balance'])); ?></td>
                            <td class="tmr-fin-actions">
                                <button type="button" class="tmr-btn-outline tmr-btn-sm tmr-fin-staff-details" data-id="<?php echo esc_attr($member->ID); ?>" data-name="<?php echo esc_attr($member->post_title); ?>" data-month="<?php echo esc_attr($month); ?>"><?php esc_html_e('বিস্তারিত', 'tailor-manager'); ?></button>
                                <button type="button" class="tmr-btn-add tmr-btn-sm tmr-fin-staff-pay" data-id="<?php echo esc_attr($member->ID); ?>" data-name="<?php echo esc_attr($member->post_title); ?>" data-month="<?php echo esc_attr($month); ?>" data-remaining="<?php echo esc_attr(max(0, $s['remaining'])); ?>"><?php esc_html_e('টাকা দিন', 'tailor-manager'); ?></button>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                    <?php if (!empty($staff)) : ?>
                        <tr class="tmr-fin-total-row">
                            <td><?php esc_html_e('মোট', 'tailor-manager'); ?></td>
                            <td></td>
                            <td class="tmr-fin-num"><?php echo esc_html(TMR_Panel_Shell::format_money($totals['earned'])); ?></td>
                            <td class="tmr-fin-num"><?php echo esc_html(TMR_Panel_Shell::format_money($totals['paid'])); ?></td>
                            <td class="tmr-fin-num"><?php echo esc_html(TMR_Panel_Shell::format_money($totals['remaining'])); ?></td>
                            <td></td>
                            <td></td>
                        </tr>
                    <?php endif; ?>
                </tbody>
            </table>
            </div>
        </div>

        <div class="tmr-modal" id="tmr-fin-staff-pay-modal">
            <div class="tmr-modal-content">
                <div class="tmr-modal-head">
                    <h2><?php esc_html_e('স্টাফকে টাকা দিন', 'tailor-manager'); ?></h2>
                    <button type="button" class="tmr-modal-close">&times;</button>
                </div>
                <form id="tmr-fin-staff-pay-form">
                    <input type="hidden" name="staff_id" value="0" />
                    <input type="hidden" name="month" value="<?php echo esc_attr($month); ?>" />
                    <div class="tmr-modal-body">
                        <p class="tmr-fin-modal-lead"><strong class="tmr-fin-staff-pay-name"></strong> · <?php echo esc_html(self::month_label($month)); ?></p>
                        <div class="tmr-form-row tmr-form-row-duo">
                            <div>
                                <label class="tmr-form-label" for="tmr-fin-staff-pay-amount"><?php esc_html_e('টাকা', 'tailor-manager'); ?> *</label>
                                <div class="tmr-money-field"><input type="number" step="0.01" min="0" name="amount" id="tmr-fin-staff-pay-amount" required /></div>
                            </div>
                            <div>
                                <span class="tmr-form-label"><?php esc_html_e('তারিখ', 'tailor-manager'); ?></span>
                                <?php echo self::date_field('date', current_time('Y-m-d'), 'tmr-fin-staff-pay-date'); // phpcs:ignore -- self-escaped ?>
                            </div>
                        </div>
                        <div class="tmr-form-row">
                            <span class="tmr-form-label"><?php esc_html_e('কোথা থেকে দিলেন', 'tailor-manager'); ?></span>
                            <?php echo TMR_Ledger::method_chips_html('method', 'cash', 'tmr-fin-staff-pay-method'); // phpcs:ignore -- self-escaped ?>
                        </div>
                        <div class="tmr-form-row">
                            <label class="tmr-form-label" for="tmr-fin-staff-pay-note"><?php esc_html_e('নোট', 'tailor-manager'); ?></label>
                            <input type="text" name="note" id="tmr-fin-staff-pay-note" />
                        </div>
                    </div>
                    <div class="tmr-modal-foot">
                        <button type="submit" class="tmr-btn-add"><?php esc_html_e('সেভ করুন', 'tailor-manager'); ?></button>
                    </div>
                </form>
            </div>
        </div>

        <div class="tmr-modal" id="tmr-fin-staff-details-modal">
            <div class="tmr-modal-content tmr-modal-content-lg">
                <div class="tmr-modal-head">
                    <h2 class="tmr-fin-staff-details-title"></h2>
                    <button type="button" class="tmr-modal-close">&times;</button>
                </div>
                <div class="tmr-modal-body" id="tmr-fin-staff-details-body"></div>
            </div>
        </div>
        <?php
    }

    /**
     * Read-only display + hidden value + popover calendar — the same custom
     * date picker every finance form uses (finance.js wires it), never the
     * browser's native date input.
     */
    public static function date_field($name, $value, $id)
    {
        return '<div class="tmr-fin-date" data-tmr-date>'
            . '<input type="text" class="tmr-date-display-input tmr-fin-date__display" id="' . esc_attr($id) . '" readonly autocomplete="off" value="' . esc_attr(self::date_display($value)) . '" />'
            . '<input type="hidden" class="tmr-fin-date__value" name="' . esc_attr($name) . '" value="' . esc_attr($value) . '" />'
            . '<div class="tmr-cal-popover tmr-fin-date__popover"></div>'
            . '</div>';
    }

    /**
     * The logged-in karigor's own wage numbers on "আমার অর্ডার" — nothing about
     * anyone else's money, the shop's income, or order prices.
     */
    public static function render_my_wage_strip()
    {
        $staff_id = (int) get_user_meta(get_current_user_id(), TMR_Staff_Panel::LINKED_STAFF_META, true);
        if (!$staff_id || TMR_Staff_Post_Type::POST_TYPE !== get_post_type($staff_id)) {
            return;
        }

        $month = current_time('Y-m');
        $s     = self::month_summary($staff_id, $month);
        ?>
        <div class="tmr-fin-my-wage">
            <span class="tmr-fin-my-wage__title"><?php echo esc_html(sprintf(
                /* translators: %s: month name and year */
                __('আপনার %s মাসের হিসাব', 'tailor-manager'),
                self::month_label($month)
            )); ?></span>
            <span class="tmr-fin-my-wage__item"><?php echo 'salary' === $s['type'] ? esc_html__('বেতন', 'tailor-manager') : esc_html__('মজুরি', 'tailor-manager'); ?> <strong><?php echo esc_html(TMR_Panel_Shell::format_money($s['earned'])); ?></strong></span>
            <span class="tmr-fin-my-wage__item"><?php esc_html_e('পেয়েছেন', 'tailor-manager'); ?> <strong><?php echo esc_html(TMR_Panel_Shell::format_money($s['paid'])); ?></strong></span>
            <span class="tmr-fin-my-wage__item tmr-fin-my-wage__item--due"><?php esc_html_e('বাকি', 'tailor-manager'); ?> <strong><?php echo esc_html(TMR_Panel_Shell::format_money($s['remaining'])); ?></strong></span>
        </div>
        <?php
    }

    /* ---------------------------------------------------------------- */
    /* AJAX                                                               */
    /* ---------------------------------------------------------------- */

    private static function require_manager()
    {
        check_ajax_referer('tmr_panel_nonce', 'nonce');
        if (!current_user_can(TMR_Panel_Shell::CAPABILITY)) {
            wp_send_json_error(array('message' => __('অনুমতি নেই।', 'tailor-manager')));
        }
    }

    private static function require_staff($staff_id)
    {
        if (!$staff_id || TMR_Staff_Post_Type::POST_TYPE !== get_post_type($staff_id)) {
            wp_send_json_error(array('message' => __('স্টাফ পাওয়া যায়নি।', 'tailor-manager')));
        }
    }

    public function ajax_save_payment()
    {
        self::require_manager();

        $staff_id = isset($_POST['staff_id']) ? (int) $_POST['staff_id'] : 0;
        self::require_staff($staff_id);

        $amount = isset($_POST['amount']) ? round((float) $_POST['amount'], 2) : 0;
        if ($amount <= 0) {
            wp_send_json_error(array('message' => __('টাকার পরিমাণ লিখুন।', 'tailor-manager')));
        }

        $month = TMR_Txn_Post_Type::sanitize_month(isset($_POST['month']) ? wp_unslash($_POST['month']) : '');
        $type  = self::pay_type($staff_id);

        $txn_id = TMR_Txn_Post_Type::create(array(
            'kind'      => 'staff_pay',
            'amount'    => $amount,
            'method'    => TMR_Txn_Post_Type::sanitize_method(isset($_POST['method']) ? wp_unslash($_POST['method']) : 'cash'),
            'date'      => isset($_POST['date']) ? wp_unslash($_POST['date']) : '',
            'title'     => get_the_title($staff_id) . ' — ' . self::month_label($month),
            'category'  => 'salary' === $type ? 'salary' : 'wage',
            'staff_id'  => $staff_id,
            'pay_month' => $month,
            'note'      => isset($_POST['note']) ? sanitize_text_field(wp_unslash($_POST['note'])) : '',
        ));

        if (is_wp_error($txn_id)) {
            wp_send_json_error(array('message' => $txn_id->get_error_message()));
        }

        wp_send_json_success();
    }

    public function ajax_delete_payment()
    {
        self::require_manager();

        $txn_id = isset($_POST['id']) ? (int) $_POST['id'] : 0;
        if (!TMR_Txn_Post_Type::is_txn($txn_id) || 'staff_pay' !== get_post_meta($txn_id, '_tmr_kind', true)) {
            wp_send_json_error(array('message' => __('এন্ট্রিটি পাওয়া যায়নি।', 'tailor-manager')));
        }

        TMR_Txn_Post_Type::delete($txn_id);
        wp_send_json_success();
    }

    public function ajax_details()
    {
        self::require_manager();

        $staff_id = isset($_POST['staff_id']) ? (int) $_POST['staff_id'] : 0;
        self::require_staff($staff_id);
        $month = TMR_Txn_Post_Type::sanitize_month(isset($_POST['month']) ? wp_unslash($_POST['month']) : '');

        $payments = array();
        foreach (TMR_Txn_Post_Type::find(array('kind' => 'staff_pay', 'staff_id' => $staff_id, 'pay_month' => $month)) as $txn_id) {
            $row = TMR_Txn_Post_Type::to_array($txn_id);
            $payments[] = array(
                'id'           => $row['id'],
                'date'         => TMR_Orders_Panel::format_date_bn($row['date'], true),
                'amount'       => $row['amount'],
                'method'       => $row['method'],
                'method_label' => $row['method_label'],
                'note'         => $row['note'],
            );
        }

        wp_send_json_success(array(
            'summary'  => self::month_summary($staff_id, $month),
            'lines'    => 'piece' === self::pay_type($staff_id) ? self::month_lines($staff_id, $month) : array(),
            'payments' => $payments,
        ));
    }
}
