<?php
defined('ABSPATH') || exit;

/**
 * "হিসাব" — the shop's money in one place, as tabs:
 *   summary  profit-and-loss for a period + money held in each place
 *   ledger   the cash book itself (every entry), with add income/expense/transfer
 *   orders   the original date-range order report (wage, cloth, advance, due),
 *            kept unchanged since it is the only view of orders taken before
 *            the cash book existed.
 *
 * The order report uses a direct $wpdb prepared SUM/GROUP BY against core
 * wp_postmeta/wp_posts for aggregate performance — a read-only report query
 * against core tables, not a new custom table.
 */
class TMR_Accounts_Report
{
    public function __construct()
    {
        add_action('wp_ajax_tmr_save_txn', array($this, 'ajax_save_txn'));
        add_action('wp_ajax_tmr_delete_txn', array($this, 'ajax_delete_txn'));
        add_action('wp_ajax_tmr_save_ledger_settings', array($this, 'ajax_save_settings'));
    }

    /**
     * @return array{0:string,1:string,2:string} from, to and the active preset key
     */
    private static function period()
    {
        $preset = isset($_GET['period']) ? sanitize_key($_GET['period']) : 'month';
        $today  = current_time('Y-m-d');

        switch ($preset) {
            case 'today':
                return array($today, $today, $preset);
            case 'last_month':
                $first = gmdate('Y-m-01', strtotime(current_time('Y-m-01') . ' -1 month'));
                return array($first, gmdate('Y-m-t', strtotime($first)), $preset);
            case 'year':
                return array(current_time('Y') . '-01-01', $today, $preset);
            case 'custom':
                $from = TMR_Txn_Post_Type::sanitize_date(isset($_GET['from']) ? wp_unslash($_GET['from']) : current_time('Y-m-01'));
                $to   = TMR_Txn_Post_Type::sanitize_date(isset($_GET['to']) ? wp_unslash($_GET['to']) : $today);
                return $from <= $to ? array($from, $to, $preset) : array($to, $from, $preset);
            default:
                return array(current_time('Y-m-01'), $today, 'month');
        }
    }

    private static function period_bar($tab, $from, $to, $preset)
    {
        $base = admin_url('admin.php?page=tmr-accounts&tab=' . $tab);
        $presets = array(
            'today'      => __('আজ', 'tailor-manager'),
            'month'      => __('এই মাস', 'tailor-manager'),
            'last_month' => __('গত মাস', 'tailor-manager'),
            'year'       => __('এই বছর', 'tailor-manager'),
        );
        ?>
        <form method="get" class="tmr-fin-period">
            <input type="hidden" name="page" value="tmr-accounts" />
            <input type="hidden" name="tab" value="<?php echo esc_attr($tab); ?>" />
            <input type="hidden" name="period" value="custom" />
            <div class="tmr-fin-period__presets">
                <?php foreach ($presets as $key => $label) : ?>
                    <a class="tmr-fin-period__preset<?php echo $preset === $key ? ' is-active' : ''; ?>" href="<?php echo esc_url(add_query_arg('period', $key, $base)); ?>"><?php echo esc_html($label); ?></a>
                <?php endforeach; ?>
            </div>
            <div class="tmr-fin-period__range<?php echo 'custom' === $preset ? ' is-active' : ''; ?>">
                <?php echo TMR_Staff_Pay::date_field('from', $from, 'tmr-fin-period-from-' . $tab); // phpcs:ignore -- self-escaped ?>
                <span class="tmr-fin-period__dash">–</span>
                <?php echo TMR_Staff_Pay::date_field('to', $to, 'tmr-fin-period-to-' . $tab); // phpcs:ignore -- self-escaped ?>
                <button type="submit" class="tmr-btn-outline tmr-btn-sm"><?php esc_html_e('দেখুন', 'tailor-manager'); ?></button>
            </div>
        </form>
        <?php
    }

    public static function render()
    {
        if (!current_user_can(TMR_Panel_Shell::CAPABILITY)) {
            wp_die(esc_html__('এই পেজ দেখার অনুমতি আপনার নেই।', 'tailor-manager'));
        }

        $tab = isset($_GET['tab']) ? sanitize_key($_GET['tab']) : 'summary';
        if (!in_array($tab, array('summary', 'ledger', 'orders'), true)) {
            $tab = 'summary';
        }

        $tabs = array(
            'summary' => __('সারসংক্ষেপ', 'tailor-manager'),
            'ledger'  => __('খাতা (সব লেনদেন)', 'tailor-manager'),
            'orders'  => __('অর্ডার রিপোর্ট', 'tailor-manager'),
        );
        $tabs_html = '<div class="tmr-filters-bar"><div class="tmr-tabs-scroll"><div class="tmr-tabs">';
        foreach ($tabs as $key => $label) {
            $tabs_html .= '<a href="' . esc_url(admin_url('admin.php?page=tmr-accounts&tab=' . $key)) . '" class="' . ($tab === $key ? 'is-active' : '') . '">' . esc_html($label) . '</a>';
        }
        $tabs_html .= '</div></div></div>';

        $header_right = '<button type="button" class="tmr-btn-outline tmr-fin-open-txn" data-kind="income">' . esc_html__('+ আয়', 'tailor-manager') . '</button>'
            . '<button type="button" class="tmr-btn-outline tmr-fin-open-txn" data-kind="transfer">' . esc_html__('টাকা সরান', 'tailor-manager') . '</button>'
            . '<button type="button" class="tmr-btn-add tmr-fin-open-txn" data-kind="expense">' . esc_html__('+ খরচ লিখুন', 'tailor-manager') . '</button>';

        TMR_Panel_Shell::header('accounts', __('হিসাব', 'tailor-manager'), __('আয়, খরচ, লাভ-লোকসান আর কোন মাধ্যমে কত টাকা আছে।', 'tailor-manager'), $header_right, true, $tabs_html);

        if ('ledger' === $tab) {
            self::render_ledger();
        } elseif ('orders' === $tab) {
            self::render_order_report();
        } else {
            self::render_summary();
        }

        self::render_txn_modal();
        self::render_settings_modal();
        TMR_Panel_Shell::footer();
    }

    /* ---------------------------------------------------------------- */
    /* Summary                                                            */
    /* ---------------------------------------------------------------- */

    private static function render_summary()
    {
        list($from, $to, $preset) = self::period();
        $s        = TMR_Ledger::summary($from, $to);
        $balances = TMR_Ledger::balances();
        $settings = TMR_Ledger::settings();
        $methods  = TMR_Txn_Post_Type::methods();

        self::period_bar('summary', $from, $to, $preset);
        ?>
        <div class="tmr-fin-kpis">
            <div class="tmr-fin-kpi tmr-fin-kpi--in">
                <span class="tmr-fin-kpi__label"><?php esc_html_e('আয়', 'tailor-manager'); ?></span>
                <strong class="tmr-fin-kpi__value"><?php echo esc_html(TMR_Panel_Shell::format_money($s['income_total'])); ?></strong>
            </div>
            <div class="tmr-fin-kpi tmr-fin-kpi--out">
                <span class="tmr-fin-kpi__label"><?php esc_html_e('খরচ', 'tailor-manager'); ?></span>
                <strong class="tmr-fin-kpi__value"><?php echo esc_html(TMR_Panel_Shell::format_money($s['expense_total'] + $s['cogs'])); ?></strong>
            </div>
            <div class="tmr-fin-kpi <?php echo $s['profit'] >= 0 ? 'tmr-fin-kpi--profit' : 'tmr-fin-kpi--loss'; ?>">
                <span class="tmr-fin-kpi__label"><?php echo $s['profit'] >= 0 ? esc_html__('লাভ', 'tailor-manager') : esc_html__('লোকসান', 'tailor-manager'); ?></span>
                <strong class="tmr-fin-kpi__value"><?php echo esc_html(TMR_Panel_Shell::format_money(abs($s['profit']))); ?></strong>
            </div>
            <div class="tmr-fin-kpi">
                <span class="tmr-fin-kpi__label"><?php esc_html_e('হাতে মোট টাকা', 'tailor-manager'); ?></span>
                <strong class="tmr-fin-kpi__value"><?php echo esc_html(TMR_Panel_Shell::format_money(array_sum($balances))); ?></strong>
            </div>
        </div>

        <div class="tmr-fin-grid">
            <div class="tmr-card-plain tmr-fin-panel">
                <h3 class="tmr-fin-panel__title"><?php esc_html_e('লাভ-লোকসান', 'tailor-manager'); ?></h3>
                <table class="tmr-fin-pl">
                    <tr class="tmr-fin-pl__group"><td colspan="2"><?php esc_html_e('আয়', 'tailor-manager'); ?></td></tr>
                    <tr><td><?php esc_html_e('সেলাই (অগ্রিম + পরে জমা)', 'tailor-manager'); ?></td><td><?php echo esc_html(TMR_Panel_Shell::format_money($s['income']['sewing'])); ?></td></tr>
                    <tr><td><?php esc_html_e('রেডিমেড বিক্রি', 'tailor-manager'); ?></td><td><?php echo esc_html(TMR_Panel_Shell::format_money($s['income']['sale'])); ?></td></tr>
                    <tr><td><?php esc_html_e('অন্যান্য আয়', 'tailor-manager'); ?></td><td><?php echo esc_html(TMR_Panel_Shell::format_money($s['income']['other'])); ?></td></tr>
                    <tr class="tmr-fin-pl__sum"><td><?php esc_html_e('মোট আয়', 'tailor-manager'); ?></td><td><?php echo esc_html(TMR_Panel_Shell::format_money($s['income_total'])); ?></td></tr>

                    <tr class="tmr-fin-pl__group"><td colspan="2"><?php esc_html_e('খরচ', 'tailor-manager'); ?></td></tr>
                    <?php if ($s['cogs'] > 0) : ?>
                        <tr><td><?php esc_html_e('বিক্রি হওয়া রেডিমেডের কেনা দাম', 'tailor-manager'); ?></td><td><?php echo esc_html(TMR_Panel_Shell::format_money($s['cogs'])); ?></td></tr>
                    <?php endif; ?>
                    <?php if (empty($s['expense']) && $s['cogs'] <= 0) : ?>
                        <tr><td colspan="2" class="tmr-fin-muted"><?php esc_html_e('এই সময়ে কোনো খরচ লেখা হয়নি।', 'tailor-manager'); ?></td></tr>
                    <?php endif; ?>
                    <?php foreach ($s['expense'] as $cat => $amount) : ?>
                        <tr><td><?php echo esc_html(TMR_Txn_Post_Type::category_label($cat)); ?></td><td><?php echo esc_html(TMR_Panel_Shell::format_money($amount)); ?></td></tr>
                    <?php endforeach; ?>
                    <tr class="tmr-fin-pl__sum"><td><?php esc_html_e('মোট খরচ', 'tailor-manager'); ?></td><td><?php echo esc_html(TMR_Panel_Shell::format_money($s['expense_total'] + $s['cogs'])); ?></td></tr>

                    <tr class="tmr-fin-pl__result <?php echo $s['profit'] >= 0 ? 'is-profit' : 'is-loss'; ?>">
                        <td><?php echo $s['profit'] >= 0 ? esc_html__('নিট লাভ', 'tailor-manager') : esc_html__('নিট লোকসান', 'tailor-manager'); ?></td>
                        <td><?php echo esc_html(TMR_Panel_Shell::format_money(abs($s['profit']))); ?></td>
                    </tr>
                </table>
                <?php if ($s['stock_in'] > 0 || $s['owner_in'] > 0 || $s['owner_out'] > 0) : ?>
                    <p class="tmr-form-hint">
                        <?php
                        $notes = array();
                        if ($s['stock_in'] > 0) {
                            /* translators: %s: amount */
                            $notes[] = sprintf(__('রেডিমেড মাল কেনা %s (স্টকে আছে, তাই খরচে ধরা হয়নি)', 'tailor-manager'), TMR_Panel_Shell::format_money($s['stock_in']));
                        }
                        if ($s['owner_in'] > 0) {
                            /* translators: %s: amount */
                            $notes[] = sprintf(__('মালিক দিয়েছেন %s', 'tailor-manager'), TMR_Panel_Shell::format_money($s['owner_in']));
                        }
                        if ($s['owner_out'] > 0) {
                            /* translators: %s: amount */
                            $notes[] = sprintf(__('মালিক নিয়েছেন %s', 'tailor-manager'), TMR_Panel_Shell::format_money($s['owner_out']));
                        }
                        echo esc_html(implode(' · ', $notes));
                        ?>
                    </p>
                <?php endif; ?>
            </div>

            <div class="tmr-card-plain tmr-fin-panel">
                <div class="tmr-fin-panel__head">
                    <h3 class="tmr-fin-panel__title"><?php esc_html_e('কোথায় কত টাকা আছে', 'tailor-manager'); ?></h3>
                    <button type="button" class="tmr-fin-link-btn" id="tmr-fin-open-settings"><?php esc_html_e('শুরুর ব্যালেন্স', 'tailor-manager'); ?></button>
                </div>
                <div class="tmr-fin-balances">
                    <?php foreach ($balances as $method => $amount) :
                        if (0.0 === (float) $amount && 'portpos' === $method && !TMR_PortPOS::is_enabled()) {
                            continue;
                        }
                        ?>
                        <div class="tmr-fin-balance tmr-fin-balance--<?php echo esc_attr($method); ?>">
                            <span class="tmr-fin-balance__dot"></span>
                            <span class="tmr-fin-balance__name"><?php echo esc_html(isset($methods[$method]) ? $methods[$method] : TMR_Txn_Post_Type::method_label($method)); ?></span>
                            <strong class="tmr-fin-balance__amount<?php echo $amount < 0 ? ' is-negative' : ''; ?>"><?php echo esc_html(TMR_Panel_Shell::format_money($amount)); ?></strong>
                            <?php if (isset($s['by_method'][$method])) : ?>
                                <span class="tmr-fin-balance__flow">
                                    <span class="tmr-fin-in">+<?php echo esc_html(TMR_Panel_Shell::format_money($s['by_method'][$method]['in'])); ?></span>
                                    <span class="tmr-fin-out">−<?php echo esc_html(TMR_Panel_Shell::format_money($s['by_method'][$method]['out'])); ?></span>
                                </span>
                            <?php endif; ?>
                        </div>
                    <?php endforeach; ?>
                </div>
                <p class="tmr-form-hint">
                    <?php if ($settings['start_date']) : ?>
                        <?php echo esc_html(sprintf(
                            /* translators: %s: date */
                            __('খাতা শুরু %s থেকে — আজ পর্যন্ত। ডান পাশের +/− এই সময়ের আসা-যাওয়া।', 'tailor-manager'),
                            TMR_Orders_Panel::format_date_bn($settings['start_date'])
                        )); ?>
                    <?php else : ?>
                        <?php esc_html_e('আজ ক্যাশে, বিকাশে, ব্যাংকে কত টাকা আছে তা "শুরুর ব্যালেন্স"-এ একবার লিখে দিন — তারপর থেকে হিসাব নিজে থেকেই মিলবে।', 'tailor-manager'); ?>
                    <?php endif; ?>
                </p>
            </div>
        </div>
        <?php
    }

    /* ---------------------------------------------------------------- */
    /* Ledger                                                             */
    /* ---------------------------------------------------------------- */

    private static function render_ledger()
    {
        list($from, $to, $preset) = self::period();
        $type   = isset($_GET['type']) ? sanitize_key($_GET['type']) : 'all';
        $method = isset($_GET['method']) ? sanitize_key($_GET['method']) : '';
        $paged  = isset($_GET['paged']) ? max(1, (int) $_GET['paged']) : 1;

        $query = TMR_Ledger::query(array('from' => $from, 'to' => $to, 'type' => $type, 'method' => $method, 'paged' => $paged, 'per_page' => 30));
        $s     = TMR_Ledger::summary($from, $to);

        self::period_bar('ledger', $from, $to, $preset);

        $base = array('page' => 'tmr-accounts', 'tab' => 'ledger', 'period' => $preset, 'from' => $from, 'to' => $to);
        $types = array('all' => __('সব', 'tailor-manager'), 'in' => __('আসা', 'tailor-manager'), 'out' => __('যাওয়া', 'tailor-manager'), 'move' => __('সরানো', 'tailor-manager'));
        ?>
        <div class="tmr-fin-toolbar">
            <div class="tmr-fin-seg">
                <?php foreach ($types as $key => $label) : ?>
                    <a class="tmr-fin-seg__item<?php echo $type === $key ? ' is-active' : ''; ?>" href="<?php echo esc_url(add_query_arg(array_merge($base, array('type' => $key, 'method' => $method)), admin_url('admin.php'))); ?>"><?php echo esc_html($label); ?></a>
                <?php endforeach; ?>
            </div>
            <div class="tmr-fin-seg">
                <a class="tmr-fin-seg__item<?php echo '' === $method ? ' is-active' : ''; ?>" href="<?php echo esc_url(add_query_arg(array_merge($base, array('type' => $type, 'method' => '')), admin_url('admin.php'))); ?>"><?php esc_html_e('সব মাধ্যম', 'tailor-manager'); ?></a>
                <?php foreach (TMR_Txn_Post_Type::methods() as $key => $label) :
                    if ('portpos' === $key && !TMR_PortPOS::is_enabled()) {
                        continue;
                    }
                    ?>
                    <a class="tmr-fin-seg__item<?php echo $method === $key ? ' is-active' : ''; ?>" href="<?php echo esc_url(add_query_arg(array_merge($base, array('type' => $type, 'method' => $key)), admin_url('admin.php'))); ?>"><?php echo esc_html($label); ?></a>
                <?php endforeach; ?>
            </div>
            <div class="tmr-fin-toolbar__totals">
                <span><?php esc_html_e('আসা', 'tailor-manager'); ?> <strong class="tmr-fin-in"><?php echo esc_html(TMR_Panel_Shell::format_money($s['cash_in'])); ?></strong></span>
                <span><?php esc_html_e('যাওয়া', 'tailor-manager'); ?> <strong class="tmr-fin-out"><?php echo esc_html(TMR_Panel_Shell::format_money($s['cash_out'])); ?></strong></span>
            </div>
            <?php echo TMR_Export::button('ledger', array('from' => $from, 'to' => $to)); // phpcs:ignore -- self-escaped ?>
        </div>

        <div class="tmr-card">
            <div class="tmr-table-cards">
            <table class="tmr-table tmr-fin-table">
                <thead>
                    <tr>
                        <th><?php esc_html_e('তারিখ', 'tailor-manager'); ?></th>
                        <th><?php esc_html_e('বিবরণ', 'tailor-manager'); ?></th>
                        <th><?php esc_html_e('খাত', 'tailor-manager'); ?></th>
                        <th><?php esc_html_e('মাধ্যম', 'tailor-manager'); ?></th>
                        <th class="tmr-fin-num"><?php esc_html_e('আসা', 'tailor-manager'); ?></th>
                        <th class="tmr-fin-num"><?php esc_html_e('যাওয়া', 'tailor-manager'); ?></th>
                        <th></th>
                    </tr>
                </thead>
                <tbody>
                    <?php if (!$query->have_posts()) : ?>
                        <tr><td colspan="7" class="tmr-empty"><?php esc_html_e('এই সময়ে কোনো লেনদেন নেই।', 'tailor-manager'); ?></td></tr>
                    <?php endif; ?>
                    <?php foreach ($query->posts as $post) :
                        $t = TMR_Txn_Post_Type::to_array($post->ID);
                        $cat = $t['category_label'] ? $t['category_label'] : $t['kind_label'];
                        $deletable = !in_array($t['kind'], array('advance'), true);
                        ?>
                        <tr>
                            <td data-label="<?php esc_attr_e('তারিখ', 'tailor-manager'); ?>"><?php echo esc_html(TMR_Orders_Panel::format_date_bn($t['date'])); ?></td>
                            <td data-label="<?php esc_attr_e('বিবরণ', 'tailor-manager'); ?>">
                                <?php if ($t['order_id']) : ?>
                                    <a href="<?php echo esc_url(admin_url('admin.php?page=tmr-orders&view_order=' . $t['order_id'])); ?>"><?php echo esc_html($t['title']); ?></a>
                                <?php else : ?>
                                    <?php echo esc_html($t['title']); ?>
                                <?php endif; ?>
                                <?php if ($t['note']) : ?><span class="tmr-fin-sub"><?php echo esc_html($t['note']); ?></span><?php endif; ?>
                            </td>
                            <td data-label="<?php esc_attr_e('খাত', 'tailor-manager'); ?>"><?php echo esc_html($cat); ?></td>
                            <td data-label="<?php esc_attr_e('মাধ্যম', 'tailor-manager'); ?>">
                                <span class="tmr-fin-method tmr-fin-method--<?php echo esc_attr($t['method']); ?>"><?php echo esc_html($t['method_label']); ?></span>
                                <?php if ('move' === $t['dir']) : ?> → <span class="tmr-fin-method tmr-fin-method--<?php echo esc_attr($t['to_method']); ?>"><?php echo esc_html(TMR_Txn_Post_Type::method_label($t['to_method'])); ?></span><?php endif; ?>
                            </td>
                            <td data-label="<?php esc_attr_e('আসা', 'tailor-manager'); ?>" class="tmr-fin-num"><?php echo 'in' === $t['dir'] ? '<strong class="tmr-fin-in">' . esc_html(TMR_Panel_Shell::format_money($t['amount'])) . '</strong>' : ('move' === $t['dir'] ? esc_html(TMR_Panel_Shell::format_money($t['amount'])) : ''); // phpcs:ignore -- self-escaped ?></td>
                            <td data-label="<?php esc_attr_e('যাওয়া', 'tailor-manager'); ?>" class="tmr-fin-num"><?php echo 'out' === $t['dir'] ? '<strong class="tmr-fin-out">' . esc_html(TMR_Panel_Shell::format_money($t['amount'])) . '</strong>' : ''; // phpcs:ignore -- self-escaped ?></td>
                            <td class="tmr-fin-actions">
                                <?php if ($deletable) : ?>
                                    <button type="button" class="tmr-icon-btn tmr-icon-btn-danger tmr-fin-delete-txn" data-id="<?php echo esc_attr($t['id']); ?>" title="<?php esc_attr_e('ডিলিট', 'tailor-manager'); ?>"><svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><polyline points="3 6 5 6 21 6"></polyline><path d="M19 6v14a2 2 0 0 1-2 2H7a2 2 0 0 1-2-2V6m3 0V4a2 2 0 0 1 2-2h4a2 2 0 0 1 2 2v2"></path></svg></button>
                                <?php else : ?>
                                    <span class="tmr-fin-lock" title="<?php esc_attr_e('অগ্রিম বদলাতে অর্ডারটি এডিট করুন', 'tailor-manager'); ?>"><svg width="13" height="13" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><rect x="3" y="11" width="18" height="11" rx="2"></rect><path d="M7 11V7a5 5 0 0 1 10 0v4"></path></svg></span>
                                <?php endif; ?>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
            </div>
        </div>
        <?php
        TMR_Customers_Panel::render_pagination($query->max_num_pages, $paged, array_merge($base, array('type' => $type, 'method' => $method)));
    }

    /* ---------------------------------------------------------------- */
    /* Original order report                                              */
    /* ---------------------------------------------------------------- */

    private static function render_order_report()
    {
        global $wpdb;

        list($from, $to, $preset) = self::period();
        $post_type = TMR_Order_Post_Type::POST_TYPE;

        $sql = "
            SELECT
                pm_date.meta_value AS order_date,
                COUNT(DISTINCT p.ID) AS order_count,
                SUM(CAST(pm_wage.meta_value AS DECIMAL(12,2))) AS wage,
                SUM(CAST(pm_cloth.meta_value AS DECIMAL(12,2))) AS cloth_price,
                SUM(CAST(pm_advance.meta_value AS DECIMAL(12,2))) AS advance,
                SUM(CAST(pm_due.meta_value AS DECIMAL(12,2))) AS due,
                SUM(CAST(pm_total.meta_value AS DECIMAL(12,2))) AS total
            FROM {$wpdb->posts} p
            INNER JOIN {$wpdb->postmeta} pm_date ON pm_date.post_id = p.ID AND pm_date.meta_key = '_tmr_order_date'
            LEFT JOIN {$wpdb->postmeta} pm_wage ON pm_wage.post_id = p.ID AND pm_wage.meta_key = '_tmr_wage'
            LEFT JOIN {$wpdb->postmeta} pm_cloth ON pm_cloth.post_id = p.ID AND pm_cloth.meta_key = '_tmr_cloth_price'
            LEFT JOIN {$wpdb->postmeta} pm_advance ON pm_advance.post_id = p.ID AND pm_advance.meta_key = '_tmr_advance'
            LEFT JOIN {$wpdb->postmeta} pm_due ON pm_due.post_id = p.ID AND pm_due.meta_key = '_tmr_due'
            LEFT JOIN {$wpdb->postmeta} pm_total ON pm_total.post_id = p.ID AND pm_total.meta_key = '_tmr_total'
            WHERE p.post_type = %s
              AND p.post_status != 'trash'
              AND pm_date.meta_value BETWEEN %s AND %s
            GROUP BY pm_date.meta_value
            ORDER BY pm_date.meta_value DESC
        ";

        $rows = $wpdb->get_results($wpdb->prepare($sql, $post_type, $from, $to));

        $grand = array('order_count' => 0, 'wage' => 0, 'cloth_price' => 0, 'advance' => 0, 'due' => 0, 'total' => 0);
        foreach ($rows as $row) {
            $grand['order_count'] += (int) $row->order_count;
            $grand['wage']        += (float) $row->wage;
            $grand['cloth_price'] += (float) $row->cloth_price;
            $grand['advance']     += (float) $row->advance;
            $grand['due']         += (float) $row->due;
            $grand['total']       += (float) $row->total;
        }

        self::period_bar('orders', $from, $to, $preset);
        ?>
        <div class="tmr-fin-toolbar">
            <p class="tmr-form-hint tmr-fin-toolbar__hint"><?php esc_html_e('অর্ডারের তারিখ ধরে মজুরি, কাপড়ের দাম, অগ্রিম আর এখনকার বাকি।', 'tailor-manager'); ?></p>
            <?php echo TMR_Export::button('orders', array('from' => $from, 'to' => $to)); // phpcs:ignore -- self-escaped ?>
        </div>
        <div class="tmr-card">
            <div class="tmr-table-cards">
            <table class="tmr-table tmr-fin-table">
                <thead>
                    <tr>
                        <th><?php esc_html_e('তারিখ', 'tailor-manager'); ?></th>
                        <th class="tmr-fin-num"><?php esc_html_e('অর্ডার', 'tailor-manager'); ?></th>
                        <th class="tmr-fin-num"><?php esc_html_e('মজুরি', 'tailor-manager'); ?></th>
                        <th class="tmr-fin-num"><?php esc_html_e('কাপড়ের দাম', 'tailor-manager'); ?></th>
                        <th class="tmr-fin-num"><?php esc_html_e('অগ্রিম', 'tailor-manager'); ?></th>
                        <th class="tmr-fin-num"><?php esc_html_e('বাকি', 'tailor-manager'); ?></th>
                        <th class="tmr-fin-num"><?php esc_html_e('মোট', 'tailor-manager'); ?></th>
                    </tr>
                </thead>
                <tbody>
                    <?php if (empty($rows)) : ?>
                        <tr><td colspan="7" class="tmr-empty"><?php esc_html_e('এই সময়ে কোনো অর্ডার নেই।', 'tailor-manager'); ?></td></tr>
                    <?php else : ?>
                        <?php foreach ($rows as $row) : ?>
                            <tr>
                                <td data-label="<?php esc_attr_e('তারিখ', 'tailor-manager'); ?>"><?php echo esc_html(TMR_Orders_Panel::format_date_bn($row->order_date)); ?></td>
                                <td data-label="<?php esc_attr_e('অর্ডার', 'tailor-manager'); ?>" class="tmr-fin-num"><?php echo esc_html($row->order_count); ?></td>
                                <td data-label="<?php esc_attr_e('মজুরি', 'tailor-manager'); ?>" class="tmr-fin-num"><?php echo esc_html(number_format((float) $row->wage, 2)); ?></td>
                                <td data-label="<?php esc_attr_e('কাপড়ের দাম', 'tailor-manager'); ?>" class="tmr-fin-num"><?php echo esc_html(number_format((float) $row->cloth_price, 2)); ?></td>
                                <td data-label="<?php esc_attr_e('অগ্রিম', 'tailor-manager'); ?>" class="tmr-fin-num"><?php echo esc_html(number_format((float) $row->advance, 2)); ?></td>
                                <td data-label="<?php esc_attr_e('বাকি', 'tailor-manager'); ?>" class="tmr-fin-num"><?php echo esc_html(number_format((float) $row->due, 2)); ?></td>
                                <td data-label="<?php esc_attr_e('মোট', 'tailor-manager'); ?>" class="tmr-fin-num"><?php echo esc_html(number_format((float) $row->total, 2)); ?></td>
                            </tr>
                        <?php endforeach; ?>
                        <tr class="tmr-fin-total-row">
                            <td><?php esc_html_e('মোট', 'tailor-manager'); ?></td>
                            <td class="tmr-fin-num"><?php echo esc_html($grand['order_count']); ?></td>
                            <td class="tmr-fin-num"><?php echo esc_html(number_format($grand['wage'], 2)); ?></td>
                            <td class="tmr-fin-num"><?php echo esc_html(number_format($grand['cloth_price'], 2)); ?></td>
                            <td class="tmr-fin-num"><?php echo esc_html(number_format($grand['advance'], 2)); ?></td>
                            <td class="tmr-fin-num"><?php echo esc_html(number_format($grand['due'], 2)); ?></td>
                            <td class="tmr-fin-num"><?php echo esc_html(number_format($grand['total'], 2)); ?></td>
                        </tr>
                    <?php endif; ?>
                </tbody>
            </table>
            </div>
        </div>
        <?php
    }

    /* ---------------------------------------------------------------- */
    /* Modals                                                             */
    /* ---------------------------------------------------------------- */

    private static function render_txn_modal()
    {
        $methods = TMR_Txn_Post_Type::manual_methods();
        if (TMR_PortPOS::is_enabled()) {
            $methods['portpos'] = TMR_Txn_Post_Type::method_label('portpos');
        }
        ?>
        <div class="tmr-modal" id="tmr-fin-txn-modal">
            <div class="tmr-modal-content">
                <div class="tmr-modal-head">
                    <h2 class="tmr-fin-txn-title"></h2>
                    <button type="button" class="tmr-modal-close">&times;</button>
                </div>
                <form id="tmr-fin-txn-form">
                    <input type="hidden" name="kind" value="expense" />
                    <div class="tmr-modal-body">
                        <div class="tmr-form-row tmr-form-row-duo">
                            <div>
                                <label class="tmr-form-label" for="tmr-fin-txn-amount"><?php esc_html_e('টাকা', 'tailor-manager'); ?> *</label>
                                <div class="tmr-money-field"><input type="number" step="0.01" min="0" name="amount" id="tmr-fin-txn-amount" required /></div>
                            </div>
                            <div>
                                <span class="tmr-form-label"><?php esc_html_e('তারিখ', 'tailor-manager'); ?></span>
                                <?php echo TMR_Staff_Pay::date_field('date', current_time('Y-m-d'), 'tmr-fin-txn-date'); // phpcs:ignore -- self-escaped ?>
                            </div>
                        </div>

                        <div class="tmr-form-row tmr-fin-only" data-for="expense">
                            <span class="tmr-form-label"><?php esc_html_e('খাত', 'tailor-manager'); ?></span>
                            <div class="tmr-fin-chips tmr-fin-chips--wrap" role="radiogroup">
                                <?php $first = true; foreach (TMR_Txn_Post_Type::manual_expense_categories() as $key => $label) : ?>
                                    <label class="tmr-fin-chip" for="tmr-fin-cat-<?php echo esc_attr($key); ?>"><input type="radio" id="tmr-fin-cat-<?php echo esc_attr($key); ?>" name="category" value="<?php echo esc_attr($key); ?>" <?php checked($first); ?> /><span><?php echo esc_html($label); ?></span></label>
                                <?php $first = false; endforeach; ?>
                                <label class="tmr-fin-chip tmr-fin-chip--new" for="tmr-fin-cat-new"><input type="radio" id="tmr-fin-cat-new" name="category" value="__new" /><span><?php esc_html_e('+ নতুন খাত', 'tailor-manager'); ?></span></label>
                            </div>
                            <input type="text" name="new_category" class="tmr-fin-new-cat" placeholder="<?php esc_attr_e('নতুন খাতের নাম', 'tailor-manager'); ?>" style="display:none;margin-top:10px;" />
                        </div>

                        <div class="tmr-form-row tmr-fin-only" data-for="income">
                            <span class="tmr-form-label"><?php esc_html_e('খাত', 'tailor-manager'); ?></span>
                            <div class="tmr-fin-chips" role="radiogroup">
                                <?php $first = true; foreach (TMR_Txn_Post_Type::income_categories() as $key => $label) : ?>
                                    <label class="tmr-fin-chip" for="tmr-fin-icat-<?php echo esc_attr($key); ?>"><input type="radio" id="tmr-fin-icat-<?php echo esc_attr($key); ?>" name="income_category" value="<?php echo esc_attr($key); ?>" <?php checked($first); ?> /><span><?php echo esc_html($label); ?></span></label>
                                <?php $first = false; endforeach; ?>
                            </div>
                        </div>

                        <div class="tmr-form-row">
                            <span class="tmr-form-label tmr-fin-method-label" data-expense="<?php esc_attr_e('কোথা থেকে দিলেন', 'tailor-manager'); ?>" data-income="<?php esc_attr_e('কোথায় রাখলেন', 'tailor-manager'); ?>" data-transfer="<?php esc_attr_e('কোথা থেকে', 'tailor-manager'); ?>"></span>
                            <?php echo TMR_Ledger::method_chips_html('method', 'cash', 'tmr-fin-txn-method', TMR_PortPOS::is_enabled()); // phpcs:ignore -- self-escaped ?>
                        </div>
                        <div class="tmr-form-row tmr-fin-only" data-for="transfer">
                            <span class="tmr-form-label"><?php esc_html_e('কোথায়', 'tailor-manager'); ?></span>
                            <?php echo TMR_Ledger::method_chips_html('to_method', 'bank', 'tmr-fin-txn-to'); // phpcs:ignore -- self-escaped ?>
                        </div>
                        <div class="tmr-form-row">
                            <label class="tmr-form-label" for="tmr-fin-txn-note"><?php esc_html_e('বিবরণ / নোট', 'tailor-manager'); ?></label>
                            <input type="text" name="note" id="tmr-fin-txn-note" />
                        </div>
                    </div>
                    <div class="tmr-modal-foot">
                        <button type="submit" class="tmr-btn-add"><?php esc_html_e('সেভ করুন', 'tailor-manager'); ?></button>
                    </div>
                </form>
            </div>
        </div>
        <?php
    }

    private static function render_settings_modal()
    {
        $settings = TMR_Ledger::settings();
        ?>
        <div class="tmr-modal" id="tmr-fin-settings-modal">
            <div class="tmr-modal-content">
                <div class="tmr-modal-head">
                    <h2><?php esc_html_e('শুরুর ব্যালেন্স', 'tailor-manager'); ?></h2>
                    <button type="button" class="tmr-modal-close">&times;</button>
                </div>
                <form id="tmr-fin-settings-form">
                    <div class="tmr-modal-body">
                        <p class="tmr-form-hint" style="margin:0 0 16px;"><?php esc_html_e('যেদিন থেকে খাতা ধরবেন, সেদিন সকালে কোথায় কত টাকা ছিল লিখুন। এর আগের তারিখের লেনদেন ব্যালেন্সে ধরা হবে না।', 'tailor-manager'); ?></p>
                        <div class="tmr-form-row" style="max-width:240px;">
                            <span class="tmr-form-label"><?php esc_html_e('খাতা শুরুর তারিখ', 'tailor-manager'); ?></span>
                            <?php echo TMR_Staff_Pay::date_field('start_date', $settings['start_date'] ? $settings['start_date'] : current_time('Y-m-d'), 'tmr-fin-start-date'); // phpcs:ignore -- self-escaped ?>
                        </div>
                        <div class="tmr-fin-opening">
                            <?php foreach (TMR_Txn_Post_Type::methods() as $key => $label) :
                                if ('portpos' === $key && !TMR_PortPOS::is_enabled()) {
                                    continue;
                                }
                                ?>
                                <div class="tmr-form-row">
                                    <label class="tmr-form-label" for="tmr-fin-open-<?php echo esc_attr($key); ?>"><?php echo esc_html($label); ?></label>
                                    <div class="tmr-money-field"><input type="number" step="0.01" name="opening[<?php echo esc_attr($key); ?>]" id="tmr-fin-open-<?php echo esc_attr($key); ?>" value="<?php echo esc_attr($settings['opening'][$key] ? $settings['opening'][$key] : ''); ?>" /></div>
                                </div>
                            <?php endforeach; ?>
                        </div>
                    </div>
                    <div class="tmr-modal-foot">
                        <button type="submit" class="tmr-btn-add"><?php esc_html_e('সেভ করুন', 'tailor-manager'); ?></button>
                    </div>
                </form>
            </div>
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

    public function ajax_save_txn()
    {
        self::require_manager();

        $kind = isset($_POST['kind']) ? sanitize_key($_POST['kind']) : '';
        if (!in_array($kind, array('expense', 'income', 'transfer'), true)) {
            wp_send_json_error(array('message' => __('অজানা ধরন।', 'tailor-manager')));
        }

        $amount = isset($_POST['amount']) ? round((float) $_POST['amount'], 2) : 0;
        $method = TMR_Txn_Post_Type::sanitize_method(isset($_POST['method']) ? wp_unslash($_POST['method']) : 'cash', true);
        $note   = isset($_POST['note']) ? sanitize_text_field(wp_unslash($_POST['note'])) : '';
        $args   = array(
            'kind'   => $kind,
            'amount' => $amount,
            'method' => $method,
            'date'   => isset($_POST['date']) ? wp_unslash($_POST['date']) : '',
            'note'   => $note,
        );

        if ('expense' === $kind) {
            $category = isset($_POST['category']) ? sanitize_key(wp_unslash($_POST['category'])) : 'other';
            if ('__new' === $category) {
                $category = TMR_Txn_Post_Type::add_custom_category(isset($_POST['new_category']) ? wp_unslash($_POST['new_category']) : '');
                if ('' === $category) {
                    wp_send_json_error(array('message' => __('নতুন খাতের নাম লিখুন।', 'tailor-manager')));
                }
            }
            $cats = TMR_Txn_Post_Type::expense_categories();
            $args['category'] = isset($cats[$category]) ? $category : 'other';
            $args['title']    = '' !== $note ? $note : $cats[$args['category']];
        } elseif ('income' === $kind) {
            $category = isset($_POST['income_category']) ? sanitize_key(wp_unslash($_POST['income_category'])) : 'misc_income';
            $cats = TMR_Txn_Post_Type::income_categories();
            $args['category'] = isset($cats[$category]) ? $category : 'misc_income';
            $args['title']    = '' !== $note ? $note : $cats[$args['category']];
        } else {
            $to = TMR_Txn_Post_Type::sanitize_method(isset($_POST['to_method']) ? wp_unslash($_POST['to_method']) : 'bank');
            if ($to === $method) {
                wp_send_json_error(array('message' => __('একই জায়গায় টাকা সরানো যায় না — আলাদা মাধ্যম বেছে নিন।', 'tailor-manager')));
            }
            $args['to_method'] = $to;
            $args['title'] = sprintf(
                /* translators: 1: from method, 2: to method */
                __('%1$s থেকে %2$s', 'tailor-manager'),
                TMR_Txn_Post_Type::method_label($method),
                TMR_Txn_Post_Type::method_label($to)
            );
        }

        $txn_id = TMR_Txn_Post_Type::create($args);
        if (is_wp_error($txn_id)) {
            wp_send_json_error(array('message' => $txn_id->get_error_message()));
        }

        wp_send_json_success(array('id' => $txn_id));
    }

    public function ajax_delete_txn()
    {
        self::require_manager();

        $id = isset($_POST['id']) ? (int) $_POST['id'] : 0;
        if (!TMR_Txn_Post_Type::is_txn($id)) {
            wp_send_json_error(array('message' => __('এন্ট্রিটি পাওয়া যায়নি।', 'tailor-manager')));
        }
        if ('advance' === get_post_meta($id, '_tmr_kind', true)) {
            wp_send_json_error(array('message' => __('অগ্রিম বদলাতে বা মুছতে অর্ডারটি এডিট করুন।', 'tailor-manager')));
        }

        TMR_Txn_Post_Type::delete($id);
        wp_send_json_success();
    }

    public function ajax_save_settings()
    {
        self::require_manager();

        $opening = isset($_POST['opening']) && is_array($_POST['opening']) ? wp_unslash($_POST['opening']) : array();
        TMR_Ledger::save_settings(isset($_POST['start_date']) ? wp_unslash($_POST['start_date']) : '', $opening);

        wp_send_json_success();
    }
}
