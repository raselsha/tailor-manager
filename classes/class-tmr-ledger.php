<?php
defined('ABSPATH') || exit;

/**
 * Read side of the cash book: balances per money place, profit-and-loss for a
 * date range, and the filtered entry list. All totals come from one prepared
 * SELECT over core wp_posts/wp_postmeta (no custom table), aggregated in PHP —
 * a shop's monthly entry count is small enough that this stays fast.
 */
class TMR_Ledger
{
    const SETTINGS_OPTION = 'tmr_ledger_settings';

    /**
     * @return array{start_date:string,opening:array<string,float>}
     */
    public static function settings()
    {
        $saved = get_option(self::SETTINGS_OPTION, array());
        if (!is_array($saved)) {
            $saved = array();
        }

        $opening = isset($saved['opening']) && is_array($saved['opening']) ? $saved['opening'] : array();
        foreach (array_keys(TMR_Txn_Post_Type::methods()) as $method) {
            $opening[$method] = isset($opening[$method]) ? (float) $opening[$method] : 0.0;
        }

        return array(
            'start_date' => !empty($saved['start_date']) ? $saved['start_date'] : '',
            'opening'    => $opening,
        );
    }

    public static function save_settings($start_date, array $opening)
    {
        $clean = array();
        foreach (array_keys(TMR_Txn_Post_Type::methods()) as $method) {
            $clean[$method] = isset($opening[$method]) ? round((float) $opening[$method], 2) : 0.0;
        }

        update_option(self::SETTINGS_OPTION, array(
            'start_date' => TMR_Txn_Post_Type::sanitize_date($start_date),
            'opening'    => $clean,
        ), false);
    }

    /**
     * Every entry between two dates (inclusive), as plain rows.
     *
     * @return array<int,array{id:int,date:string,kind:string,dir:string,method:string,to_method:string,category:string,amount:float,cost:float}>
     */
    public static function rows($from, $to)
    {
        global $wpdb;

        $sql = "
            SELECT p.ID AS id,
                   d.meta_value  AS date,
                   k.meta_value  AS kind,
                   dir.meta_value AS dir,
                   m.meta_value  AS method,
                   tm.meta_value AS to_method,
                   c.meta_value  AS category,
                   a.meta_value  AS amount,
                   cost.meta_value AS cost
            FROM {$wpdb->posts} p
            INNER JOIN {$wpdb->postmeta} d ON d.post_id = p.ID AND d.meta_key = '_tmr_date'
            INNER JOIN {$wpdb->postmeta} a ON a.post_id = p.ID AND a.meta_key = '_tmr_amount'
            LEFT JOIN {$wpdb->postmeta} k ON k.post_id = p.ID AND k.meta_key = '_tmr_kind'
            LEFT JOIN {$wpdb->postmeta} dir ON dir.post_id = p.ID AND dir.meta_key = '_tmr_dir'
            LEFT JOIN {$wpdb->postmeta} m ON m.post_id = p.ID AND m.meta_key = '_tmr_method'
            LEFT JOIN {$wpdb->postmeta} tm ON tm.post_id = p.ID AND tm.meta_key = '_tmr_to_method'
            LEFT JOIN {$wpdb->postmeta} c ON c.post_id = p.ID AND c.meta_key = '_tmr_category'
            LEFT JOIN {$wpdb->postmeta} cost ON cost.post_id = p.ID AND cost.meta_key = '_tmr_cost'
            WHERE p.post_type = %s
              AND p.post_status = 'publish'
              AND d.meta_value BETWEEN %s AND %s
            ORDER BY d.meta_value DESC, p.ID DESC
        ";

        $results = $wpdb->get_results($wpdb->prepare($sql, TMR_Txn_Post_Type::POST_TYPE, $from, $to), ARRAY_A);

        $rows = array();
        foreach ((array) $results as $r) {
            $rows[] = array(
                'id'        => (int) $r['id'],
                'date'      => (string) $r['date'],
                'kind'      => (string) $r['kind'],
                'dir'       => (string) $r['dir'],
                'method'    => (string) $r['method'],
                'to_method' => (string) $r['to_method'],
                'category'  => (string) $r['category'],
                'amount'    => (float) $r['amount'],
                'cost'      => (float) $r['cost'],
            );
        }

        return $rows;
    }

    /**
     * Money held in each place at the end of $as_of: opening balance plus every
     * entry from the book's start date on.
     *
     * @return array<string,float> method => balance (only methods that exist or hold money)
     */
    public static function balances($as_of = '')
    {
        $settings = self::settings();
        $as_of    = $as_of ? $as_of : current_time('Y-m-d');
        $start    = $settings['start_date'] ? $settings['start_date'] : '2000-01-01';

        $balances = $settings['opening'];

        foreach (self::rows($start, $as_of) as $row) {
            $method = $row['method'] ? $row['method'] : 'cash';
            if (!isset($balances[$method])) {
                $balances[$method] = 0.0;
            }

            if ('in' === $row['dir']) {
                $balances[$method] += $row['amount'];
            } elseif ('out' === $row['dir']) {
                $balances[$method] -= $row['amount'];
            } elseif ('move' === $row['dir']) {
                $balances[$method] -= $row['amount'];
                $to = $row['to_method'] ? $row['to_method'] : 'cash';
                if (!isset($balances[$to])) {
                    $balances[$to] = 0.0;
                }
                $balances[$to] += $row['amount'];
            }
        }

        return array_map(function ($v) {
            return round($v, 2);
        }, $balances);
    }

    /**
     * Profit-and-loss plus cash in/out for one date range.
     *
     * @return array{
     *   income: array<string,float>, income_total: float,
     *   cogs: float,
     *   expense: array<string,float>, expense_total: float,
     *   profit: float,
     *   cash_in: float, cash_out: float,
     *   owner_in: float, owner_out: float, stock_in: float,
     *   by_method: array<string,array{in:float,out:float}>,
     *   count: int
     * }
     */
    public static function summary($from, $to)
    {
        $income = array('sewing' => 0.0, 'sale' => 0.0, 'other' => 0.0);
        $expense = array();
        $cogs = $cash_in = $cash_out = $owner_in = $owner_out = $stock_in = 0.0;
        $by_method = array();
        $rows = self::rows($from, $to);

        foreach ($rows as $row) {
            $amount = $row['amount'];
            $method = $row['method'] ? $row['method'] : 'cash';

            if (!isset($by_method[$method])) {
                $by_method[$method] = array('in' => 0.0, 'out' => 0.0);
            }

            if ('in' === $row['dir']) {
                $cash_in += $amount;
                $by_method[$method]['in'] += $amount;
            } elseif ('out' === $row['dir']) {
                $cash_out += $amount;
                $by_method[$method]['out'] += $amount;
            } elseif ('move' === $row['dir']) {
                $to = $row['to_method'] ? $row['to_method'] : 'cash';
                if (!isset($by_method[$to])) {
                    $by_method[$to] = array('in' => 0.0, 'out' => 0.0);
                }
                $by_method[$method]['out'] += $amount;
                $by_method[$to]['in'] += $amount;
            }

            switch ($row['kind']) {
                case 'advance':
                case 'order_payment':
                    $income['sewing'] += $amount;
                    break;
                case 'sale':
                    $income['sale'] += $amount;
                    $cogs += $row['cost'];
                    break;
                case 'income':
                    if ('owner_in' === $row['category']) {
                        $owner_in += $amount;
                    } else {
                        $income['other'] += $amount;
                    }
                    break;
                case 'expense':
                case 'staff_pay':
                    if ('owner_out' === $row['category']) {
                        $owner_out += $amount;
                        break;
                    }
                    $cat = $row['category'] ? $row['category'] : 'other';
                    $expense[$cat] = (isset($expense[$cat]) ? $expense[$cat] : 0) + $amount;
                    break;
                case 'stock_in':
                    $stock_in += $amount;
                    break;
            }
        }

        arsort($expense);
        $income_total  = array_sum($income);
        $expense_total = array_sum($expense);

        return array(
            'income'        => $income,
            'income_total'  => round($income_total, 2),
            'cogs'          => round($cogs, 2),
            'expense'       => $expense,
            'expense_total' => round($expense_total, 2),
            'profit'        => round($income_total - $cogs - $expense_total, 2),
            'cash_in'       => round($cash_in, 2),
            'cash_out'      => round($cash_out, 2),
            'owner_in'      => round($owner_in, 2),
            'owner_out'     => round($owner_out, 2),
            'stock_in'      => round($stock_in, 2),
            'by_method'     => $by_method,
            'count'         => count($rows),
        );
    }

    /**
     * Paged, filtered entry list for the cash-book screen.
     *
     * @param array $args from, to, type (all|in|out|move), method, category, paged, per_page
     */
    public static function query(array $args)
    {
        $args = wp_parse_args($args, array(
            'from'     => current_time('Y-m-01'),
            'to'       => current_time('Y-m-d'),
            'type'     => 'all',
            'method'   => '',
            'category' => '',
            'kind'     => '',
            'paged'    => 1,
            'per_page' => 30,
        ));

        $meta_query = array(
            'relation' => 'AND',
            'tmr_date' => array('key' => '_tmr_date', 'value' => array($args['from'], $args['to']), 'compare' => 'BETWEEN', 'type' => 'DATE'),
        );

        if (in_array($args['type'], array('in', 'out', 'move'), true)) {
            $meta_query[] = array('key' => '_tmr_dir', 'value' => $args['type']);
        }
        if ('' !== $args['method']) {
            $meta_query[] = array(
                'relation' => 'OR',
                array('key' => '_tmr_method', 'value' => $args['method']),
                array('key' => '_tmr_to_method', 'value' => $args['method']),
            );
        }
        if ('' !== $args['category']) {
            $meta_query[] = array('key' => '_tmr_category', 'value' => $args['category']);
        }
        if ('' !== $args['kind']) {
            $meta_query[] = array('key' => '_tmr_kind', 'value' => (array) $args['kind'], 'compare' => 'IN');
        }

        return new WP_Query(array(
            'post_type'      => TMR_Txn_Post_Type::POST_TYPE,
            'post_status'    => 'publish',
            'posts_per_page' => (int) $args['per_page'],
            'paged'          => max(1, (int) $args['paged']),
            'meta_query'     => $meta_query,
            'orderby'        => array('tmr_date' => 'DESC', 'ID' => 'DESC'),
        ));
    }

    /**
     * Pill-style radio group for picking where money went (ক্যাশ / বিকাশ / নগদ /
     * ব্যাংক) — a custom control instead of a native <select>, same look in
     * every form. Each radio gets its own id so the order form's draft
     * save/restore can tell them apart.
     */
    public static function method_chips_html($name, $selected = 'cash', $id_prefix = 'tmr-method', $allow_portpos = false)
    {
        $methods = $allow_portpos ? TMR_Txn_Post_Type::methods() : TMR_Txn_Post_Type::manual_methods();
        $html = '<div class="tmr-fin-chips" role="radiogroup">';
        foreach ($methods as $key => $label) {
            $id = $id_prefix . '-' . $key;
            $html .= '<label class="tmr-fin-chip tmr-fin-chip--' . esc_attr($key) . '" for="' . esc_attr($id) . '">'
                . '<input type="radio" id="' . esc_attr($id) . '" name="' . esc_attr($name) . '" value="' . esc_attr($key) . '"' . checked($selected, $key, false) . ' />'
                . '<span>' . esc_html($label) . '</span></label>';
        }
        return $html . '</div>';
    }

    /**
     * Today's money in and out — for the dashboard strip.
     */
    public static function today()
    {
        $today = current_time('Y-m-d');
        $s = self::summary($today, $today);
        return array('in' => $s['cash_in'], 'out' => $s['cash_out']);
    }
}
