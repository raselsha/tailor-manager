<?php
defined('ABSPATH') || exit;

/**
 * Money on an order: the advance taken with the order, every later payment
 * ("টাকা জমা নিন"), and the due that follows from them.
 *
 * Backward compatibility: _tmr_total/_tmr_advance/_tmr_due stay exactly where
 * every existing screen, slip, SMS and report already reads them. What's new:
 *   _tmr_advance_method  where the advance went (cash, bKash, ...)
 *   _tmr_paid            sum of later payments (cached from the cash book)
 *   _tmr_ledger          '1' on orders taken after the cash book existed — only
 *                        those get their advance written into the cash book, so
 *                        old orders never show up as fresh income today.
 * _tmr_due is now always total − advance − paid, recomputed server-side.
 */
class TMR_Order_Payments
{
    public function __construct()
    {
        add_action('tmr_order_saved', array($this, 'on_order_saved'), 10, 2);
        add_action('tmr_txn_deleted', array($this, 'on_txn_deleted'), 10, 3);
        add_action('wp_trash_post', array($this, 'on_order_trashed'));
        add_action('before_delete_post', array($this, 'on_order_trashed'));

        add_action('wp_ajax_tmr_order_add_payment', array($this, 'ajax_add_payment'));
        add_action('wp_ajax_tmr_order_delete_payment', array($this, 'ajax_delete_payment'));
        add_action('wp_ajax_tmr_order_payment_info', array($this, 'ajax_payment_info'));
    }

    /* ---------------------------------------------------------------- */
    /* Sync                                                               */
    /* ---------------------------------------------------------------- */

    public function on_order_saved($order_id, $is_new)
    {
        if ($is_new) {
            update_post_meta($order_id, '_tmr_ledger', '1');
        }

        self::sync_advance($order_id);
        self::recompute_due($order_id);
    }

    /**
     * Keeps the order's single "advance" cash-book entry equal to its advance
     * field — created, updated or removed to match.
     */
    public static function sync_advance($order_id)
    {
        if ('1' !== get_post_meta($order_id, '_tmr_ledger', true)) {
            return;
        }

        $amount   = round((float) get_post_meta($order_id, '_tmr_advance', true), 2);
        $method   = get_post_meta($order_id, '_tmr_advance_method', true);
        $method   = $method ? $method : 'cash';
        $date     = get_post_meta($order_id, '_tmr_order_date', true);
        $existing = TMR_Txn_Post_Type::find(array('kind' => 'advance', 'order_id' => $order_id), 1);
        $title    = sprintf(
            /* translators: %s: order number */
            __('অর্ডার #%s — অগ্রিম', 'tailor-manager'),
            TMR_Orders_Panel::get_order_number($order_id)
        );

        if ($amount <= 0) {
            foreach ($existing as $txn_id) {
                wp_delete_post($txn_id, true);
            }
            return;
        }

        if ($existing) {
            TMR_Txn_Post_Type::update($existing[0], array('amount' => $amount, 'method' => $method, 'date' => $date, 'title' => $title));
            return;
        }

        TMR_Txn_Post_Type::create(array(
            'kind'     => 'advance',
            'amount'   => $amount,
            'method'   => $method,
            'date'     => $date,
            'title'    => $title,
            'order_id' => $order_id,
        ));
    }

    /**
     * @return float sum of later payments on the order, written back as _tmr_paid,
     *               with _tmr_due set to total − advance − paid.
     */
    public static function recompute_due($order_id)
    {
        $paid = 0.0;
        foreach (TMR_Txn_Post_Type::find(array('kind' => 'order_payment', 'order_id' => $order_id)) as $txn_id) {
            $paid += (float) get_post_meta($txn_id, '_tmr_amount', true);
        }
        $paid = round($paid, 2);

        $total   = (float) get_post_meta($order_id, '_tmr_total', true);
        $advance = (float) get_post_meta($order_id, '_tmr_advance', true);

        update_post_meta($order_id, '_tmr_paid', $paid);
        update_post_meta($order_id, '_tmr_due', round($total - $advance - $paid, 2));

        return $paid;
    }

    public function on_txn_deleted($txn_id, $kind, $snapshot)
    {
        if ('order_payment' === $kind && !empty($snapshot['order_id'])) {
            self::recompute_due((int) $snapshot['order_id']);
        }
    }

    /**
     * Deleting an order is a data-entry correction (a real cancellation uses the
     * "বাতিল" status), so its money entries go with it — otherwise the cash book
     * would keep income for an order that no longer exists anywhere else.
     */
    public function on_order_trashed($post_id)
    {
        if (TMR_Order_Post_Type::POST_TYPE !== get_post_type($post_id)) {
            return;
        }

        foreach (array('advance', 'order_payment') as $kind) {
            foreach (TMR_Txn_Post_Type::find(array('kind' => $kind, 'order_id' => $post_id)) as $txn_id) {
                wp_delete_post($txn_id, true);
            }
        }
    }

    public static function render_method_chips($name, $selected, $id_prefix)
    {
        echo TMR_Ledger::method_chips_html($name, $selected, $id_prefix); // phpcs:ignore -- self-escaped
    }

    /* ---------------------------------------------------------------- */
    /* Read                                                               */
    /* ---------------------------------------------------------------- */

    /**
     * Everything the order screens need about the order's money, in one place.
     */
    public static function info($order_id)
    {
        $payments = array();
        foreach (TMR_Txn_Post_Type::find(array('kind' => 'order_payment', 'order_id' => $order_id)) as $txn_id) {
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

        $advance_method = get_post_meta($order_id, '_tmr_advance_method', true);
        $customer_id    = (int) get_post_meta($order_id, '_tmr_customer_id', true);

        return array(
            'order_id'       => (int) $order_id,
            'order_no'       => TMR_Orders_Panel::get_order_number($order_id),
            'phone'          => $customer_id ? TMR_Customer_Post_Type::get_phone($customer_id) : '',
            'total'          => (float) get_post_meta($order_id, '_tmr_total', true),
            'advance'        => (float) get_post_meta($order_id, '_tmr_advance', true),
            'advance_method' => $advance_method ? TMR_Txn_Post_Type::method_label($advance_method) : '',
            'advance_method_key' => (string) $advance_method,
            'paid'           => (float) get_post_meta($order_id, '_tmr_paid', true),
            'due'            => (float) get_post_meta($order_id, '_tmr_due', true),
            'payments'       => $payments,
            'pay_link'       => TMR_PortPOS::is_enabled() ? TMR_PortPOS::pay_url($order_id) : '',
        );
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

    private static function require_order($order_id)
    {
        $order = get_post($order_id);
        if (!$order || TMR_Order_Post_Type::POST_TYPE !== $order->post_type || 'trash' === $order->post_status) {
            wp_send_json_error(array('message' => __('অর্ডার পাওয়া যায়নি।', 'tailor-manager')));
        }
    }

    public function ajax_payment_info()
    {
        self::require_manager();
        $order_id = isset($_POST['order_id']) ? (int) $_POST['order_id'] : 0;
        self::require_order($order_id);
        wp_send_json_success(self::info($order_id));
    }

    public function ajax_add_payment()
    {
        self::require_manager();

        $order_id = isset($_POST['order_id']) ? (int) $_POST['order_id'] : 0;
        self::require_order($order_id);

        $amount = isset($_POST['amount']) ? round((float) $_POST['amount'], 2) : 0;
        $method = TMR_Txn_Post_Type::sanitize_method(isset($_POST['method']) ? wp_unslash($_POST['method']) : 'cash');
        $date   = TMR_Txn_Post_Type::sanitize_date(isset($_POST['date']) ? wp_unslash($_POST['date']) : '');
        $note   = isset($_POST['note']) ? sanitize_text_field(wp_unslash($_POST['note'])) : '';

        self::recompute_due($order_id);
        $due = (float) get_post_meta($order_id, '_tmr_due', true);

        if ($amount <= 0) {
            wp_send_json_error(array('message' => __('টাকার পরিমাণ লিখুন।', 'tailor-manager')));
        }
        if ($amount > $due + 0.001) {
            wp_send_json_error(array('message' => sprintf(
                /* translators: %s: due amount */
                __('বাকি আছে %s — এর বেশি জমা নেওয়া যাবে না।', 'tailor-manager'),
                TMR_Panel_Shell::format_money($due)
            )));
        }

        $result = self::record_payment($order_id, $amount, $method, $date, $note);
        if (is_wp_error($result)) {
            wp_send_json_error(array('message' => $result->get_error_message()));
        }

        wp_send_json_success(self::info($order_id));
    }

    /**
     * One later payment on an order — used by the panel's own button and by
     * the PortPOS gateway once an online payment is confirmed.
     *
     * @return int|WP_Error
     */
    public static function record_payment($order_id, $amount, $method, $date, $note = '', array $extra = array())
    {
        $txn_id = TMR_Txn_Post_Type::create(array_merge(array(
            'kind'     => 'order_payment',
            'amount'   => $amount,
            'method'   => $method,
            'date'     => $date,
            'title'    => sprintf(
                /* translators: %s: order number */
                __('অর্ডার #%s — টাকা জমা', 'tailor-manager'),
                TMR_Orders_Panel::get_order_number($order_id)
            ),
            'order_id' => $order_id,
            'note'     => $note,
        ), $extra));

        if (!is_wp_error($txn_id)) {
            self::recompute_due($order_id);
            do_action('tmr_order_payment_recorded', $order_id, $txn_id, $amount, $method);
        }

        return $txn_id;
    }

    public function ajax_delete_payment()
    {
        self::require_manager();

        $txn_id = isset($_POST['id']) ? (int) $_POST['id'] : 0;
        if (!TMR_Txn_Post_Type::is_txn($txn_id) || 'order_payment' !== get_post_meta($txn_id, '_tmr_kind', true)) {
            wp_send_json_error(array('message' => __('জমাটি পাওয়া যায়নি।', 'tailor-manager')));
        }

        $order_id = (int) get_post_meta($txn_id, '_tmr_order_id', true);
        TMR_Txn_Post_Type::delete($txn_id);

        wp_send_json_success($order_id ? self::info($order_id) : array());
    }
}
