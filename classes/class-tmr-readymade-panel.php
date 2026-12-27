<?php
defined('ABSPATH') || exit;

/**
 * "রেডিমেড" screen: readymade stock per size, buying stock in, and selling
 * off the shelf. A stock-in is a cash-book "out" entry (kind stock_in) and a
 * sale is an "in" entry (kind sale) carrying its lines and their cost, so the
 * profit-and-loss can subtract what the sold pieces actually cost.
 */
class TMR_Readymade_Panel
{
    const SALE_COUNTER = 'tmr_sale_counter';

    public function __construct()
    {
        add_action('wp_ajax_tmr_rm_save_product', array($this, 'ajax_save_product'));
        add_action('wp_ajax_tmr_rm_get_product', array($this, 'ajax_get_product'));
        add_action('wp_ajax_tmr_rm_delete_product', array($this, 'ajax_delete_product'));
        add_action('wp_ajax_tmr_rm_stock_in', array($this, 'ajax_stock_in'));
        add_action('wp_ajax_tmr_rm_sale', array($this, 'ajax_sale'));
        add_action('wp_ajax_tmr_rm_delete_txn', array($this, 'ajax_delete_txn'));
        add_action('admin_post_tmr_print_sale', array($this, 'print_sale'));
        add_action('tmr_txn_deleted', array($this, 'on_txn_deleted'), 10, 3);
    }

    /* ---------------------------------------------------------------- */
    /* Screen                                                             */
    /* ---------------------------------------------------------------- */

    public static function render()
    {
        if (!current_user_can(TMR_Panel_Shell::CAPABILITY)) {
            wp_die(esc_html__('এই পেজ দেখার অনুমতি আপনার নেই।', 'tailor-manager'));
        }

        $tab = isset($_GET['tab']) ? sanitize_key($_GET['tab']) : 'stock';
        if (!in_array($tab, array('stock', 'sales', 'purchases'), true)) {
            $tab = 'stock';
        }

        $base = admin_url('admin.php?page=tmr-readymade');
        $tabs = array(
            'stock'     => __('স্টক', 'tailor-manager'),
            'sales'     => __('বিক্রি', 'tailor-manager'),
            'purchases' => __('মাল কেনা', 'tailor-manager'),
        );
        $tabs_html = '<div class="tmr-filters-bar"><div class="tmr-tabs-scroll"><div class="tmr-tabs">';
        foreach ($tabs as $key => $label) {
            $tabs_html .= '<a href="' . esc_url(add_query_arg('tab', $key, $base)) . '" class="' . ($tab === $key ? 'is-active' : '') . '">' . esc_html($label) . '</a>';
        }
        $tabs_html .= '</div></div></div>';

        $header_right = '<button type="button" class="tmr-btn-outline" id="tmr-rm-add-product">' . esc_html__('+ নতুন প্রোডাক্ট', 'tailor-manager') . '</button>'
            . '<button type="button" class="tmr-btn-add" id="tmr-rm-new-sale">' . esc_html__('+ বিক্রি করুন', 'tailor-manager') . '</button>';

        TMR_Panel_Shell::header('readymade', __('রেডিমেড', 'tailor-manager'), __('রেডিমেড জুব্বা-পাঞ্জাবির স্টক, কেনা আর বিক্রি — সাইজ অনুযায়ী।', 'tailor-manager'), $header_right, true, $tabs_html);

        if ('sales' === $tab) {
            self::render_txn_list('sale');
        } elseif ('purchases' === $tab) {
            self::render_txn_list('stock_in');
        } else {
            self::render_stock();
        }

        self::render_modals();
        TMR_Panel_Shell::footer();
    }

    private static function render_stock()
    {
        $products = TMR_Product_Post_Type::all();
        $value = 0;
        $pieces = 0;
        foreach ($products as $product) {
            $qty = TMR_Product_Post_Type::total_qty($product->ID);
            $pieces += $qty;
            $value += $qty * (float) get_post_meta($product->ID, '_tmr_buy_price', true);
        }
        ?>
        <div class="tmr-fin-kpis">
            <div class="tmr-fin-kpi"><span class="tmr-fin-kpi__label"><?php esc_html_e('প্রোডাক্ট', 'tailor-manager'); ?></span><strong class="tmr-fin-kpi__value"><?php echo esc_html(count($products)); ?></strong></div>
            <div class="tmr-fin-kpi"><span class="tmr-fin-kpi__label"><?php esc_html_e('স্টকে মোট পিস', 'tailor-manager'); ?></span><strong class="tmr-fin-kpi__value"><?php echo esc_html(number_format($pieces)); ?></strong></div>
            <div class="tmr-fin-kpi"><span class="tmr-fin-kpi__label"><?php esc_html_e('স্টকের দাম (কেনা দামে)', 'tailor-manager'); ?></span><strong class="tmr-fin-kpi__value"><?php echo esc_html(TMR_Panel_Shell::format_money($value)); ?></strong></div>
            <div class="tmr-fin-kpi__actions"><?php echo TMR_Export::button('stock'); // phpcs:ignore -- self-escaped ?></div>
        </div>

        <div class="tmr-card">
            <div class="tmr-table-cards">
            <table class="tmr-table tmr-fin-table">
                <thead>
                    <tr>
                        <th><?php esc_html_e('প্রোডাক্ট', 'tailor-manager'); ?></th>
                        <th><?php esc_html_e('সাইজ অনুযায়ী স্টক', 'tailor-manager'); ?></th>
                        <th class="tmr-fin-num"><?php esc_html_e('মোট', 'tailor-manager'); ?></th>
                        <th class="tmr-fin-num"><?php esc_html_e('কেনা দাম', 'tailor-manager'); ?></th>
                        <th class="tmr-fin-num"><?php esc_html_e('বিক্রি দাম', 'tailor-manager'); ?></th>
                        <th></th>
                    </tr>
                </thead>
                <tbody>
                    <?php if (empty($products)) : ?>
                        <tr><td colspan="6" class="tmr-empty"><?php esc_html_e('এখনো কোনো রেডিমেড প্রোডাক্ট নেই। "+ নতুন প্রোডাক্ট" চাপুন।', 'tailor-manager'); ?></td></tr>
                    <?php endif; ?>
                    <?php foreach ($products as $product) :
                        $p = TMR_Product_Post_Type::to_array($product->ID);
                        ?>
                        <tr class="<?php echo 'publish' === $p['status'] ? '' : 'tmr-fin-row-muted'; ?>">
                            <td data-label="<?php esc_attr_e('প্রোডাক্ট', 'tailor-manager'); ?>">
                                <strong><?php echo esc_html($p['name']); ?></strong>
                                <?php if ($p['type']) : ?><span class="tmr-fin-sub"><?php echo esc_html($p['type']); ?></span><?php endif; ?>
                                <?php if ('publish' !== $p['status']) : ?> <span class="tmr-badge tmr-badge-gray"><?php esc_html_e('নিষ্ক্রিয়', 'tailor-manager'); ?></span><?php endif; ?>
                            </td>
                            <td data-label="<?php esc_attr_e('সাইজ অনুযায়ী স্টক', 'tailor-manager'); ?>">
                                <div class="tmr-fin-sizes">
                                    <?php if (empty($p['stock'])) : ?><span class="tmr-empty-inline">—</span><?php endif; ?>
                                    <?php foreach ($p['stock'] as $size => $qty) : ?>
                                        <span class="tmr-fin-size<?php echo $qty <= $p['low_stock'] ? ' is-low' : ''; ?>"><?php echo esc_html($size); ?> <b><?php echo esc_html($qty); ?></b></span>
                                    <?php endforeach; ?>
                                </div>
                            </td>
                            <td data-label="<?php esc_attr_e('মোট', 'tailor-manager'); ?>" class="tmr-fin-num"><?php echo esc_html($p['total']); ?></td>
                            <td data-label="<?php esc_attr_e('কেনা দাম', 'tailor-manager'); ?>" class="tmr-fin-num"><?php echo esc_html(TMR_Panel_Shell::format_money($p['buy_price'])); ?></td>
                            <td data-label="<?php esc_attr_e('বিক্রি দাম', 'tailor-manager'); ?>" class="tmr-fin-num"><?php echo esc_html(TMR_Panel_Shell::format_money($p['sell_price'])); ?></td>
                            <td class="tmr-fin-actions">
                                <button type="button" class="tmr-btn-outline tmr-btn-sm tmr-rm-stock-in" data-id="<?php echo esc_attr($p['id']); ?>"><?php esc_html_e('+ স্টক', 'tailor-manager'); ?></button>
                                <button type="button" class="tmr-icon-btn tmr-rm-edit-product" data-id="<?php echo esc_attr($p['id']); ?>" title="<?php esc_attr_e('এডিট', 'tailor-manager'); ?>"><svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M11 4H4a2 2 0 0 0-2 2v14a2 2 0 0 0 2 2h14a2 2 0 0 0 2-2v-7"></path><path d="M18.5 2.5a2.121 2.121 0 0 1 3 3L12 15l-4 1 1-4 9.5-9.5z"></path></svg></button>
                                <button type="button" class="tmr-icon-btn tmr-icon-btn-danger tmr-rm-delete-product" data-id="<?php echo esc_attr($p['id']); ?>" title="<?php esc_attr_e('ডিলিট', 'tailor-manager'); ?>"><svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><polyline points="3 6 5 6 21 6"></polyline><path d="M19 6v14a2 2 0 0 1-2 2H7a2 2 0 0 1-2-2V6m3 0V4a2 2 0 0 1 2-2h4a2 2 0 0 1 2 2v2"></path></svg></button>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
            </div>
        </div>
        <?php
    }

    /**
     * Sales or stock purchases for one month, newest first.
     */
    private static function render_txn_list($kind)
    {
        $month = TMR_Txn_Post_Type::sanitize_month(isset($_GET['month']) ? wp_unslash($_GET['month']) : '');
        $from  = $month . '-01';
        $to    = gmdate('Y-m-t', strtotime($from));
        $tab   = 'sale' === $kind ? 'sales' : 'purchases';
        $base  = admin_url('admin.php?page=tmr-readymade&tab=' . $tab);

        $query = TMR_Ledger::query(array('from' => $from, 'to' => $to, 'kind' => $kind, 'per_page' => -1));
        $sum = $profit = 0;
        foreach ($query->posts as $post) {
            $amount = (float) get_post_meta($post->ID, '_tmr_amount', true);
            $sum += $amount;
            $profit += $amount - (float) get_post_meta($post->ID, '_tmr_cost', true);
        }
        ?>
        <div class="tmr-fin-toolbar">
            <div class="tmr-fin-month-nav">
                <a class="tmr-fin-month-nav__btn" href="<?php echo esc_url(add_query_arg('month', gmdate('Y-m', strtotime($from . ' -1 month')), $base)); ?>">&lsaquo;</a>
                <strong class="tmr-fin-month-nav__label"><?php echo esc_html(TMR_Staff_Pay::month_label($month)); ?></strong>
                <a class="tmr-fin-month-nav__btn" href="<?php echo esc_url(add_query_arg('month', gmdate('Y-m', strtotime($from . ' +1 month')), $base)); ?>">&rsaquo;</a>
            </div>
            <div class="tmr-fin-toolbar__totals">
                <?php if ('sale' === $kind) : ?>
                    <span><?php esc_html_e('মোট বিক্রি', 'tailor-manager'); ?> <strong><?php echo esc_html(TMR_Panel_Shell::format_money($sum)); ?></strong></span>
                    <span><?php esc_html_e('লাভ', 'tailor-manager'); ?> <strong class="tmr-fin-in"><?php echo esc_html(TMR_Panel_Shell::format_money($profit)); ?></strong></span>
                <?php else : ?>
                    <span><?php esc_html_e('মোট কেনা', 'tailor-manager'); ?> <strong><?php echo esc_html(TMR_Panel_Shell::format_money($sum)); ?></strong></span>
                <?php endif; ?>
            </div>
            <?php if ('sale' === $kind) : ?>
                <?php echo TMR_Export::button('sales', array('from' => $from, 'to' => $to)); // phpcs:ignore -- self-escaped ?>
            <?php endif; ?>
        </div>

        <div class="tmr-card">
            <div class="tmr-table-cards">
            <table class="tmr-table tmr-fin-table">
                <thead>
                    <tr>
                        <?php if ('sale' === $kind) : ?><th><?php esc_html_e('বিক্রি নং', 'tailor-manager'); ?></th><?php endif; ?>
                        <th><?php esc_html_e('তারিখ', 'tailor-manager'); ?></th>
                        <th><?php echo 'sale' === $kind ? esc_html__('কাস্টমার', 'tailor-manager') : esc_html__('নোট', 'tailor-manager'); ?></th>
                        <th><?php esc_html_e('আইটেম', 'tailor-manager'); ?></th>
                        <th><?php esc_html_e('মাধ্যম', 'tailor-manager'); ?></th>
                        <th class="tmr-fin-num"><?php esc_html_e('টাকা', 'tailor-manager'); ?></th>
                        <th></th>
                    </tr>
                </thead>
                <tbody>
                    <?php if (!$query->have_posts()) : ?>
                        <tr><td colspan="7" class="tmr-empty"><?php echo 'sale' === $kind ? esc_html__('এই মাসে কোনো বিক্রি নেই।', 'tailor-manager') : esc_html__('এই মাসে কোনো মাল কেনা হয়নি।', 'tailor-manager'); ?></td></tr>
                    <?php endif; ?>
                    <?php foreach ($query->posts as $post) :
                        $lines = get_post_meta($post->ID, '_tmr_lines', true);
                        $lines = is_array($lines) ? $lines : array();
                        $line_text = array();
                        foreach ($lines as $line) {
                            $line_text[] = $line['name'] . ' (' . $line['size'] . ') × ' . (int) $line['qty'];
                        }
                        $who = 'sale' === $kind
                            ? trim(get_post_meta($post->ID, '_tmr_customer_name', true) . ' ' . get_post_meta($post->ID, '_tmr_customer_phone', true))
                            : (string) get_post_meta($post->ID, '_tmr_note', true);
                        ?>
                        <tr>
                            <?php if ('sale' === $kind) : ?><td data-label="<?php esc_attr_e('বিক্রি নং', 'tailor-manager'); ?>">#<?php echo esc_html(get_post_meta($post->ID, '_tmr_sale_no', true)); ?></td><?php endif; ?>
                            <td data-label="<?php esc_attr_e('তারিখ', 'tailor-manager'); ?>"><?php echo esc_html(TMR_Orders_Panel::format_date_bn(get_post_meta($post->ID, '_tmr_date', true))); ?></td>
                            <td data-label="<?php echo 'sale' === $kind ? esc_attr__('কাস্টমার', 'tailor-manager') : esc_attr__('নোট', 'tailor-manager'); ?>"><?php echo '' !== $who ? esc_html($who) : '<span class="tmr-empty-inline">—</span>'; // phpcs:ignore -- self-escaped ?></td>
                            <td data-label="<?php esc_attr_e('আইটেম', 'tailor-manager'); ?>"><?php echo esc_html(implode(', ', $line_text)); ?></td>
                            <td data-label="<?php esc_attr_e('মাধ্যম', 'tailor-manager'); ?>"><span class="tmr-fin-method tmr-fin-method--<?php echo esc_attr(get_post_meta($post->ID, '_tmr_method', true)); ?>"><?php echo esc_html(TMR_Txn_Post_Type::method_label(get_post_meta($post->ID, '_tmr_method', true))); ?></span></td>
                            <td data-label="<?php esc_attr_e('টাকা', 'tailor-manager'); ?>" class="tmr-fin-num"><strong class="<?php echo 'sale' === $kind ? 'tmr-fin-in' : 'tmr-fin-out'; ?>"><?php echo esc_html(TMR_Panel_Shell::format_money(get_post_meta($post->ID, '_tmr_amount', true))); ?></strong></td>
                            <td class="tmr-fin-actions">
                                <?php if ('sale' === $kind) : ?>
                                    <a class="tmr-icon-btn" target="_blank" href="<?php echo esc_url(wp_nonce_url(admin_url('admin-post.php?action=tmr_print_sale&id=' . $post->ID), 'tmr_print_sale_' . $post->ID)); ?>" title="<?php esc_attr_e('রসিদ প্রিন্ট', 'tailor-manager'); ?>"><svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><polyline points="6 9 6 2 18 2 18 9"></polyline><path d="M6 18H4a2 2 0 0 1-2-2v-5a2 2 0 0 1 2-2h16a2 2 0 0 1 2 2v5a2 2 0 0 1-2 2h-2"></path><rect x="6" y="14" width="12" height="8"></rect></svg></a>
                                <?php endif; ?>
                                <button type="button" class="tmr-icon-btn tmr-icon-btn-danger tmr-rm-delete-txn" data-id="<?php echo esc_attr($post->ID); ?>" title="<?php esc_attr_e('ডিলিট', 'tailor-manager'); ?>"><svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><polyline points="3 6 5 6 21 6"></polyline><path d="M19 6v14a2 2 0 0 1-2 2H7a2 2 0 0 1-2-2V6m3 0V4a2 2 0 0 1 2-2h4a2 2 0 0 1 2 2v2"></path></svg></button>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
            </div>
        </div>
        <?php
    }

    private static function render_modals()
    {
        $types = array();
        foreach (TMR_Product_Post_Type::all() as $product) {
            $type = (string) get_post_meta($product->ID, '_tmr_type', true);
            if ('' !== $type) {
                $types[$type] = true;
            }
        }
        $types = array_merge(array_keys($types), array(__('পাঞ্জাবি', 'tailor-manager'), __('জুব্বা', 'tailor-manager'), __('পায়জামা', 'tailor-manager'), __('টুপি', 'tailor-manager')));
        $types = array_slice(array_values(array_unique($types)), 0, 8);
        ?>
        <div class="tmr-modal" id="tmr-rm-product-modal">
            <div class="tmr-modal-content">
                <div class="tmr-modal-head">
                    <h2 class="tmr-rm-product-title"><?php esc_html_e('নতুন প্রোডাক্ট', 'tailor-manager'); ?></h2>
                    <button type="button" class="tmr-modal-close">&times;</button>
                </div>
                <form id="tmr-rm-product-form">
                    <input type="hidden" name="id" value="0" />
                    <div class="tmr-modal-body">
                        <div class="tmr-form-row tmr-form-row-duo">
                            <div>
                                <label class="tmr-form-label" for="tmr-rm-name"><?php esc_html_e('প্রোডাক্টের নাম', 'tailor-manager'); ?> *</label>
                                <input type="text" name="name" id="tmr-rm-name" required placeholder="<?php esc_attr_e('যেমন: সাদা সুতি পাঞ্জাবি', 'tailor-manager'); ?>" />
                            </div>
                            <div>
                                <label class="tmr-form-label" for="tmr-rm-type"><?php esc_html_e('ধরন', 'tailor-manager'); ?></label>
                                <input type="text" name="type" id="tmr-rm-type" autocomplete="off" />
                                <div class="tmr-fin-suggest">
                                    <?php foreach ($types as $type) : ?>
                                        <button type="button" class="tmr-fin-suggest__item" data-value="<?php echo esc_attr($type); ?>"><?php echo esc_html($type); ?></button>
                                    <?php endforeach; ?>
                                </div>
                            </div>
                        </div>
                        <div class="tmr-form-row tmr-form-row-duo">
                            <div>
                                <label class="tmr-form-label" for="tmr-rm-buy"><?php esc_html_e('কেনা দাম (প্রতি পিস)', 'tailor-manager'); ?></label>
                                <div class="tmr-money-field"><input type="number" step="0.01" min="0" name="buy_price" id="tmr-rm-buy" /></div>
                            </div>
                            <div>
                                <label class="tmr-form-label" for="tmr-rm-sell"><?php esc_html_e('বিক্রি দাম (প্রতি পিস)', 'tailor-manager'); ?> *</label>
                                <div class="tmr-money-field"><input type="number" step="0.01" min="0" name="sell_price" id="tmr-rm-sell" required /></div>
                            </div>
                        </div>
                        <div class="tmr-form-row">
                            <div class="tmr-form-label-row">
                                <span class="tmr-form-label"><?php esc_html_e('সাইজ ও স্টক', 'tailor-manager'); ?></span>
                                <span class="tmr-fin-size-presets">
                                    <button type="button" class="tmr-fin-link-btn" data-sizes="36,38,40,42,44,46"><?php esc_html_e('৩৬–৪৬', 'tailor-manager'); ?></button>
                                    <button type="button" class="tmr-fin-link-btn" data-sizes="S,M,L,XL,XXL"><?php esc_html_e('S–XXL', 'tailor-manager'); ?></button>
                                </span>
                            </div>
                            <div class="tmr-fin-size-rows" id="tmr-rm-size-rows"></div>
                            <button type="button" class="tmr-btn-outline tmr-btn-sm" id="tmr-rm-add-size"><?php esc_html_e('+ সাইজ যোগ করুন', 'tailor-manager'); ?></button>
                            <p class="tmr-form-hint"><?php esc_html_e('এখানে লেখা সংখ্যাই এখনকার স্টক — নতুন মাল কিনলে "+ স্টক" দিয়ে যোগ করুন, তাহলে খরচও খাতায় উঠবে।', 'tailor-manager'); ?></p>
                        </div>
                        <div class="tmr-form-row" style="max-width:220px;">
                            <label class="tmr-form-label" for="tmr-rm-low"><?php esc_html_e('কম স্টকের সতর্কতা (পিস)', 'tailor-manager'); ?></label>
                            <input type="number" min="0" step="1" name="low_stock" id="tmr-rm-low" value="2" />
                        </div>
                    </div>
                    <div class="tmr-modal-foot" style="justify-content:space-between;">
                        <label class="tmr-toggle">
                            <input type="checkbox" name="status" value="publish" class="tmr-status-toggle" checked />
                            <span class="tmr-toggle-slider"></span>
                            <span class="tmr-form-label tmr-status-toggle-label" style="margin:0;"><?php esc_html_e('সক্রিয়', 'tailor-manager'); ?></span>
                        </label>
                        <button type="submit" class="tmr-btn-add"><?php esc_html_e('সেভ করুন', 'tailor-manager'); ?></button>
                    </div>
                </form>
            </div>
        </div>

        <div class="tmr-modal" id="tmr-rm-stock-modal">
            <div class="tmr-modal-content">
                <div class="tmr-modal-head">
                    <h2><?php esc_html_e('স্টক যোগ করুন (মাল কেনা)', 'tailor-manager'); ?></h2>
                    <button type="button" class="tmr-modal-close">&times;</button>
                </div>
                <form id="tmr-rm-stock-form">
                    <input type="hidden" name="product_id" value="0" />
                    <div class="tmr-modal-body">
                        <p class="tmr-fin-modal-lead"><strong class="tmr-rm-stock-name"></strong></p>
                        <div class="tmr-form-row">
                            <span class="tmr-form-label"><?php esc_html_e('কোন সাইজ কয়টা এল', 'tailor-manager'); ?></span>
                            <div class="tmr-fin-size-rows" id="tmr-rm-stock-rows"></div>
                            <button type="button" class="tmr-btn-outline tmr-btn-sm" id="tmr-rm-stock-add-size"><?php esc_html_e('+ নতুন সাইজ', 'tailor-manager'); ?></button>
                        </div>
                        <div class="tmr-form-row tmr-form-row-duo">
                            <div>
                                <label class="tmr-form-label" for="tmr-rm-stock-cost"><?php esc_html_e('কেনা দাম (প্রতি পিস)', 'tailor-manager'); ?> *</label>
                                <div class="tmr-money-field"><input type="number" step="0.01" min="0" name="unit_cost" id="tmr-rm-stock-cost" required /></div>
                            </div>
                            <div>
                                <span class="tmr-form-label"><?php esc_html_e('তারিখ', 'tailor-manager'); ?></span>
                                <?php echo TMR_Staff_Pay::date_field('date', current_time('Y-m-d'), 'tmr-rm-stock-date'); // phpcs:ignore -- self-escaped ?>
                            </div>
                        </div>
                        <div class="tmr-form-row">
                            <span class="tmr-form-label"><?php esc_html_e('টাকা কোথা থেকে দিলেন', 'tailor-manager'); ?></span>
                            <?php echo TMR_Ledger::method_chips_html('method', 'cash', 'tmr-rm-stock-method'); // phpcs:ignore -- self-escaped ?>
                        </div>
                        <div class="tmr-form-row">
                            <label class="tmr-form-label" for="tmr-rm-stock-note"><?php esc_html_e('কার কাছ থেকে / নোট', 'tailor-manager'); ?></label>
                            <input type="text" name="note" id="tmr-rm-stock-note" />
                        </div>
                        <div class="tmr-fin-total-line"><?php esc_html_e('মোট খরচ', 'tailor-manager'); ?> <strong id="tmr-rm-stock-total">৳ 0</strong></div>
                    </div>
                    <div class="tmr-modal-foot">
                        <button type="submit" class="tmr-btn-add"><?php esc_html_e('স্টক যোগ করুন', 'tailor-manager'); ?></button>
                    </div>
                </form>
            </div>
        </div>

        <div class="tmr-modal" id="tmr-rm-sale-modal">
            <div class="tmr-modal-content tmr-modal-content-lg">
                <div class="tmr-modal-head">
                    <h2><?php esc_html_e('রেডিমেড বিক্রি', 'tailor-manager'); ?></h2>
                    <button type="button" class="tmr-modal-close">&times;</button>
                </div>
                <form id="tmr-rm-sale-form">
                    <div class="tmr-modal-body">
                        <div class="tmr-fin-sale-lines" id="tmr-rm-sale-lines"></div>
                        <button type="button" class="tmr-btn-outline tmr-btn-sm" id="tmr-rm-sale-add-line"><?php esc_html_e('+ আরেকটি আইটেম', 'tailor-manager'); ?></button>

                        <div class="tmr-form-row tmr-form-row-duo" style="margin-top:18px;">
                            <div>
                                <label class="tmr-form-label" for="tmr-rm-sale-customer"><?php esc_html_e('কাস্টমারের নাম', 'tailor-manager'); ?></label>
                                <input type="text" name="customer_name" id="tmr-rm-sale-customer" />
                            </div>
                            <div>
                                <label class="tmr-form-label" for="tmr-rm-sale-phone"><?php esc_html_e('মোবাইল', 'tailor-manager'); ?></label>
                                <input type="text" name="customer_phone" id="tmr-rm-sale-phone" />
                            </div>
                        </div>
                        <div class="tmr-form-row tmr-form-row-duo">
                            <div>
                                <label class="tmr-form-label" for="tmr-rm-sale-discount"><?php esc_html_e('ছাড়', 'tailor-manager'); ?></label>
                                <div class="tmr-money-field"><input type="number" step="0.01" min="0" name="discount" id="tmr-rm-sale-discount" /></div>
                            </div>
                            <div>
                                <span class="tmr-form-label"><?php esc_html_e('তারিখ', 'tailor-manager'); ?></span>
                                <?php echo TMR_Staff_Pay::date_field('date', current_time('Y-m-d'), 'tmr-rm-sale-date'); // phpcs:ignore -- self-escaped ?>
                            </div>
                        </div>
                        <div class="tmr-form-row">
                            <span class="tmr-form-label"><?php esc_html_e('টাকা কোথায় নিলেন', 'tailor-manager'); ?></span>
                            <?php echo TMR_Ledger::method_chips_html('method', 'cash', 'tmr-rm-sale-method'); // phpcs:ignore -- self-escaped ?>
                        </div>
                        <div class="tmr-fin-total-line"><?php esc_html_e('মোট', 'tailor-manager'); ?> <strong id="tmr-rm-sale-total">৳ 0</strong></div>
                    </div>
                    <div class="tmr-modal-foot">
                        <button type="submit" class="tmr-btn-add"><?php esc_html_e('বিক্রি সেভ করুন', 'tailor-manager'); ?></button>
                    </div>
                </form>
            </div>
        </div>
        <?php
    }

    /**
     * Active products with stock, for the sale form's picker.
     */
    public static function sale_catalog()
    {
        $catalog = array();
        foreach (TMR_Product_Post_Type::all(false) as $product) {
            $p = TMR_Product_Post_Type::to_array($product->ID);
            $catalog[] = array(
                'id'    => $p['id'],
                'name'  => $p['name'],
                'type'  => $p['type'],
                'price' => $p['sell_price'],
                'stock' => $p['stock'],
            );
        }
        return $catalog;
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

    /**
     * @return array<string,int> size => qty from the form's parallel size[]/qty[] arrays
     */
    private static function posted_sizes($sizes_key = 'sizes', $qty_key = 'qty')
    {
        $sizes = isset($_POST[$sizes_key]) && is_array($_POST[$sizes_key]) ? array_map('sanitize_text_field', wp_unslash($_POST[$sizes_key])) : array();
        $qtys  = isset($_POST[$qty_key]) && is_array($_POST[$qty_key]) ? array_map('intval', $_POST[$qty_key]) : array();

        $out = array();
        foreach ($sizes as $i => $size) {
            $size = trim($size);
            if ('' === $size) {
                continue;
            }
            $out[$size] = (isset($out[$size]) ? $out[$size] : 0) + max(0, isset($qtys[$i]) ? $qtys[$i] : 0);
        }
        return $out;
    }

    public function ajax_get_product()
    {
        self::require_manager();
        $id = isset($_POST['id']) ? (int) $_POST['id'] : 0;
        if (!TMR_Product_Post_Type::is_product($id)) {
            wp_send_json_error(array('message' => __('প্রোডাক্ট পাওয়া যায়নি।', 'tailor-manager')));
        }
        wp_send_json_success(TMR_Product_Post_Type::to_array($id));
    }

    public function ajax_save_product()
    {
        self::require_manager();

        $id   = isset($_POST['id']) ? (int) $_POST['id'] : 0;
        $name = isset($_POST['name']) ? sanitize_text_field(wp_unslash($_POST['name'])) : '';
        if ('' === $name) {
            wp_send_json_error(array('message' => __('প্রোডাক্টের নাম আবশ্যক।', 'tailor-manager')));
        }
        if ($id && !TMR_Product_Post_Type::is_product($id)) {
            wp_send_json_error(array('message' => __('প্রোডাক্ট পাওয়া যায়নি।', 'tailor-manager')));
        }

        $post_data = array(
            'post_type'   => TMR_Product_Post_Type::POST_TYPE,
            'post_title'  => $name,
            'post_status' => !empty($_POST['status']) ? 'publish' : 'draft',
        );
        if ($id) {
            $post_data['ID'] = $id;
            $result = wp_update_post($post_data, true);
        } else {
            $result = wp_insert_post($post_data, true);
        }
        if (is_wp_error($result)) {
            wp_send_json_error(array('message' => $result->get_error_message()));
        }

        update_post_meta($result, '_tmr_type', isset($_POST['type']) ? sanitize_text_field(wp_unslash($_POST['type'])) : '');
        update_post_meta($result, '_tmr_buy_price', isset($_POST['buy_price']) ? max(0, round((float) $_POST['buy_price'], 2)) : 0);
        update_post_meta($result, '_tmr_sell_price', isset($_POST['sell_price']) ? max(0, round((float) $_POST['sell_price'], 2)) : 0);
        update_post_meta($result, '_tmr_low_stock', isset($_POST['low_stock']) ? max(0, (int) $_POST['low_stock']) : 2);
        TMR_Product_Post_Type::set_stock($result, self::posted_sizes());

        wp_send_json_success(array('id' => $result));
    }

    public function ajax_delete_product()
    {
        self::require_manager();
        $id = isset($_POST['id']) ? (int) $_POST['id'] : 0;
        if (!TMR_Product_Post_Type::is_product($id)) {
            wp_send_json_error(array('message' => __('প্রোডাক্ট পাওয়া যায়নি।', 'tailor-manager')));
        }
        // Past sales and purchases keep their own copy of the name and price,
        // so the cash book stays correct after the product is gone.
        wp_delete_post($id, true);
        wp_send_json_success();
    }

    public function ajax_stock_in()
    {
        self::require_manager();

        $product_id = isset($_POST['product_id']) ? (int) $_POST['product_id'] : 0;
        if (!TMR_Product_Post_Type::is_product($product_id)) {
            wp_send_json_error(array('message' => __('প্রোডাক্ট পাওয়া যায়নি।', 'tailor-manager')));
        }

        $sizes = array_filter(self::posted_sizes());
        $unit_cost = isset($_POST['unit_cost']) ? round((float) $_POST['unit_cost'], 2) : 0;
        $qty = array_sum($sizes);

        if ($qty <= 0) {
            wp_send_json_error(array('message' => __('কমপক্ষে একটি সাইজের সংখ্যা লিখুন।', 'tailor-manager')));
        }
        if ($unit_cost <= 0) {
            wp_send_json_error(array('message' => __('কেনা দাম লিখুন।', 'tailor-manager')));
        }

        $name  = get_the_title($product_id);
        $lines = array();
        foreach ($sizes as $size => $n) {
            $lines[] = array('product_id' => $product_id, 'name' => $name, 'size' => (string) $size, 'qty' => (int) $n, 'price' => $unit_cost, 'cost' => $unit_cost);
        }

        $txn_id = TMR_Txn_Post_Type::create(array(
            'kind'       => 'stock_in',
            'amount'     => round($qty * $unit_cost, 2),
            'method'     => TMR_Txn_Post_Type::sanitize_method(isset($_POST['method']) ? wp_unslash($_POST['method']) : 'cash'),
            'date'       => isset($_POST['date']) ? wp_unslash($_POST['date']) : '',
            'title'      => sprintf(
                /* translators: 1: product name, 2: number of pieces */
                __('%1$s — %2$d পিস কেনা', 'tailor-manager'),
                $name,
                $qty
            ),
            'category'   => 'stock',
            'product_id' => $product_id,
            'lines'      => $lines,
            'note'       => isset($_POST['note']) ? sanitize_text_field(wp_unslash($_POST['note'])) : '',
        ));

        if (is_wp_error($txn_id)) {
            wp_send_json_error(array('message' => $txn_id->get_error_message()));
        }

        TMR_Product_Post_Type::receive($product_id, $sizes, $unit_cost);
        wp_send_json_success();
    }

    public function ajax_sale()
    {
        self::require_manager();

        $raw = isset($_POST['lines']) ? json_decode(wp_unslash($_POST['lines']), true) : array();
        if (!is_array($raw) || empty($raw)) {
            wp_send_json_error(array('message' => __('কমপক্ষে একটি আইটেম যোগ করুন।', 'tailor-manager')));
        }

        // Validate every line against stock first, nothing is written until all pass.
        $need  = array();
        $lines = array();
        foreach ($raw as $line) {
            $product_id = isset($line['product_id']) ? (int) $line['product_id'] : 0;
            $size       = isset($line['size']) ? sanitize_text_field((string) $line['size']) : '';
            $qty        = isset($line['qty']) ? (int) $line['qty'] : 0;
            $price      = isset($line['price']) ? round((float) $line['price'], 2) : 0;

            if (!TMR_Product_Post_Type::is_product($product_id) || '' === $size || $qty <= 0) {
                wp_send_json_error(array('message' => __('প্রতিটি আইটেমে প্রোডাক্ট, সাইজ আর সংখ্যা দিন।', 'tailor-manager')));
            }

            $key = $product_id . '|' . $size;
            $need[$key] = (isset($need[$key]) ? $need[$key] : 0) + $qty;
            $stock = TMR_Product_Post_Type::stock($product_id);
            $have  = isset($stock[$size]) ? $stock[$size] : 0;
            if ($need[$key] > $have) {
                wp_send_json_error(array('message' => sprintf(
                    /* translators: 1: product name, 2: size, 3: pieces in stock */
                    __('%1$s (সাইজ %2$s) স্টকে আছে মাত্র %3$d পিস।', 'tailor-manager'),
                    get_the_title($product_id),
                    $size,
                    $have
                )));
            }

            $lines[] = array(
                'product_id' => $product_id,
                'name'       => get_the_title($product_id),
                'size'       => $size,
                'qty'        => $qty,
                'price'      => $price,
                'cost'       => (float) get_post_meta($product_id, '_tmr_buy_price', true),
            );
        }

        $subtotal = 0;
        $cost = 0;
        foreach ($lines as $line) {
            $subtotal += $line['qty'] * $line['price'];
            $cost += $line['qty'] * $line['cost'];
        }
        $discount = isset($_POST['discount']) ? max(0, round((float) $_POST['discount'], 2)) : 0;
        $total    = round($subtotal - $discount, 2);

        if ($total <= 0) {
            wp_send_json_error(array('message' => __('মোট টাকা শূন্যের বেশি হতে হবে।', 'tailor-manager')));
        }

        $sale_no = (int) get_option(self::SALE_COUNTER, 0) + 1;
        update_option(self::SALE_COUNTER, $sale_no, false);

        $txn_id = TMR_Txn_Post_Type::create(array(
            'kind'           => 'sale',
            'amount'         => $total,
            'method'         => TMR_Txn_Post_Type::sanitize_method(isset($_POST['method']) ? wp_unslash($_POST['method']) : 'cash'),
            'date'           => isset($_POST['date']) ? wp_unslash($_POST['date']) : '',
            'title'          => sprintf(
                /* translators: %d: sale number */
                __('রেডিমেড বিক্রি #%d', 'tailor-manager'),
                $sale_no
            ),
            'sale_no'        => $sale_no,
            'lines'          => $lines,
            'subtotal'       => round($subtotal, 2),
            'discount'       => $discount,
            'cost'           => round($cost, 2),
            'customer_name'  => isset($_POST['customer_name']) ? sanitize_text_field(wp_unslash($_POST['customer_name'])) : '',
            'customer_phone' => isset($_POST['customer_phone']) ? sanitize_text_field(wp_unslash($_POST['customer_phone'])) : '',
        ));

        if (is_wp_error($txn_id)) {
            wp_send_json_error(array('message' => $txn_id->get_error_message()));
        }

        foreach ($lines as $line) {
            TMR_Product_Post_Type::adjust($line['product_id'], $line['size'], -$line['qty']);
        }

        wp_send_json_success(array(
            'id'        => $txn_id,
            'sale_no'   => $sale_no,
            // Raw URL for JS (wp_nonce_url() returns it HTML-escaped with &amp;).
            'print_url' => add_query_arg(array(
                'action'   => 'tmr_print_sale',
                'id'       => $txn_id,
                '_wpnonce' => wp_create_nonce('tmr_print_sale_' . $txn_id),
            ), admin_url('admin-post.php')),
        ));
    }

    public function ajax_delete_txn()
    {
        self::require_manager();
        $id   = isset($_POST['id']) ? (int) $_POST['id'] : 0;
        $kind = get_post_meta($id, '_tmr_kind', true);
        if (!TMR_Txn_Post_Type::is_txn($id) || !in_array($kind, array('sale', 'stock_in'), true)) {
            wp_send_json_error(array('message' => __('এন্ট্রিটি পাওয়া যায়নি।', 'tailor-manager')));
        }
        TMR_Txn_Post_Type::delete($id);
        wp_send_json_success();
    }

    /**
     * Undoing a sale puts the pieces back on the shelf; undoing a purchase
     * takes them off again (never below zero).
     */
    public function on_txn_deleted($txn_id, $kind, $snapshot)
    {
        if (!in_array($kind, array('sale', 'stock_in'), true) || empty($snapshot['lines']) || !is_array($snapshot['lines'])) {
            return;
        }
        $sign = 'sale' === $kind ? 1 : -1;
        foreach ($snapshot['lines'] as $line) {
            if (!empty($line['product_id']) && TMR_Product_Post_Type::is_product((int) $line['product_id'])) {
                TMR_Product_Post_Type::adjust((int) $line['product_id'], (string) $line['size'], $sign * (int) $line['qty']);
            }
        }
    }

    /* ---------------------------------------------------------------- */
    /* Receipt                                                            */
    /* ---------------------------------------------------------------- */

    public function print_sale()
    {
        $id = isset($_GET['id']) ? (int) $_GET['id'] : 0;
        if (!current_user_can(TMR_Panel_Shell::CAPABILITY) || !wp_verify_nonce(isset($_GET['_wpnonce']) ? sanitize_text_field(wp_unslash($_GET['_wpnonce'])) : '', 'tmr_print_sale_' . $id)) {
            wp_die(esc_html__('এই পেজ দেখার অনুমতি আপনার নেই।', 'tailor-manager'));
        }
        if (!TMR_Txn_Post_Type::is_txn($id) || 'sale' !== get_post_meta($id, '_tmr_kind', true)) {
            wp_die(esc_html__('বিক্রিটি পাওয়া যায়নি।', 'tailor-manager'));
        }

        $lines = get_post_meta($id, '_tmr_lines', true);
        $data  = array(
            'shop_name'      => get_option('tmr_shop_name', get_bloginfo('name')),
            'shop_address'   => get_option('tmr_shop_address', ''),
            'shop_phone'     => get_option('tmr_shop_phone', ''),
            'sale_no'        => get_post_meta($id, '_tmr_sale_no', true),
            'date'           => TMR_Orders_Panel::format_date_bn(get_post_meta($id, '_tmr_date', true)),
            'customer_name'  => get_post_meta($id, '_tmr_customer_name', true),
            'customer_phone' => get_post_meta($id, '_tmr_customer_phone', true),
            'lines'          => is_array($lines) ? $lines : array(),
            'subtotal'       => (float) get_post_meta($id, '_tmr_subtotal', true),
            'discount'       => (float) get_post_meta($id, '_tmr_discount', true),
            'total'          => (float) get_post_meta($id, '_tmr_amount', true),
            'method'         => TMR_Txn_Post_Type::method_label(get_post_meta($id, '_tmr_method', true)),
        );

        include TMR_PLUGIN_PATH . 'templates/print-sale.php';
        exit;
    }
}
