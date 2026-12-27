<?php
defined('ABSPATH') || exit;

/**
 * A readymade item the shop keeps in stock and sells off the shelf (jubba,
 * punjabi, ...), with quantities per size. post_status publish/draft =
 * active/inactive, like every other catalog CPT here.
 *
 * Meta:
 *   _tmr_type        free-text kind, e.g. "পাঞ্জাবি"
 *   _tmr_buy_price   average buying price per piece (moves with each stock-in)
 *   _tmr_sell_price  default selling price per piece
 *   _tmr_stock       array size => quantity, in the shop's own size order
 *   _tmr_low_stock   per-size quantity at or under which it counts as low
 */
class TMR_Product_Post_Type
{
    const POST_TYPE = 'tmr_product';

    public function __construct()
    {
        add_action('init', array($this, 'register'));
    }

    public function register()
    {
        register_post_type(self::POST_TYPE, array(
            'label'           => __('রেডিমেড', 'tailor-manager'),
            'public'          => false,
            'show_ui'         => false,
            'show_in_menu'    => false,
            'supports'        => array('title', 'thumbnail'),
            'capability_type' => 'post',
            'map_meta_cap'    => true,
        ));
    }

    public static function is_product($id)
    {
        return $id && self::POST_TYPE === get_post_type($id);
    }

    /**
     * @return array<string,int> size => quantity
     */
    public static function stock($product_id)
    {
        $stock = get_post_meta($product_id, '_tmr_stock', true);
        if (!is_array($stock)) {
            return array();
        }
        $clean = array();
        foreach ($stock as $size => $qty) {
            $clean[(string) $size] = (int) $qty;
        }
        return $clean;
    }

    public static function set_stock($product_id, array $stock)
    {
        $clean = array();
        foreach ($stock as $size => $qty) {
            $size = trim(sanitize_text_field((string) $size));
            if ('' === $size) {
                continue;
            }
            $clean[$size] = max(0, (int) $qty);
        }
        update_post_meta($product_id, '_tmr_stock', $clean);
    }

    public static function total_qty($product_id)
    {
        return array_sum(self::stock($product_id));
    }

    public static function low_stock_level($product_id)
    {
        $level = get_post_meta($product_id, '_tmr_low_stock', true);
        return '' === $level ? 2 : max(0, (int) $level);
    }

    /**
     * Adds (positive) or removes (negative) pieces of one size.
     * Removing never goes below zero.
     */
    public static function adjust($product_id, $size, $delta)
    {
        $stock = self::stock($product_id);
        $size  = (string) $size;
        $now   = isset($stock[$size]) ? $stock[$size] : 0;
        $stock[$size] = max(0, $now + (int) $delta);
        self::set_stock($product_id, $stock);
    }

    /**
     * New stock arrives: quantities go up and the buying price becomes the
     * weighted average of what was on the shelf and what just came in, so the
     * profit on each later sale reflects what those pieces really cost.
     *
     * @param array<string,int> $sizes size => quantity received
     */
    public static function receive($product_id, array $sizes, $unit_cost)
    {
        $old_qty  = self::total_qty($product_id);
        $old_cost = (float) get_post_meta($product_id, '_tmr_buy_price', true);
        $in_qty   = 0;

        foreach ($sizes as $size => $qty) {
            $qty = (int) $qty;
            if ($qty > 0) {
                self::adjust($product_id, $size, $qty);
                $in_qty += $qty;
            }
        }

        if ($in_qty > 0 && $unit_cost > 0) {
            $avg = ($old_qty * $old_cost + $in_qty * $unit_cost) / ($old_qty + $in_qty);
            update_post_meta($product_id, '_tmr_buy_price', round($avg, 2));
        }

        return $in_qty;
    }

    /**
     * @return WP_Post[] products, active first then by name
     */
    public static function all($include_inactive = true)
    {
        $posts = get_posts(array(
            'post_type'      => self::POST_TYPE,
            'post_status'    => $include_inactive ? array('publish', 'draft') : 'publish',
            'posts_per_page' => -1,
            'orderby'        => 'title',
            'order'          => 'ASC',
        ));

        // Stable sort: active before inactive, each group still by name.
        $active = $inactive = array();
        foreach ($posts as $post) {
            if ('publish' === $post->post_status) {
                $active[] = $post;
            } else {
                $inactive[] = $post;
            }
        }
        return array_merge($active, $inactive);
    }

    /**
     * @return array<int,array{id:int,name:string,size:string,qty:int}> sizes at or under their low-stock level
     */
    public static function low_stock_list()
    {
        $low = array();
        foreach (self::all(false) as $product) {
            $level = self::low_stock_level($product->ID);
            foreach (self::stock($product->ID) as $size => $qty) {
                if ($qty <= $level) {
                    $low[] = array('id' => $product->ID, 'name' => $product->post_title, 'size' => (string) $size, 'qty' => $qty);
                }
            }
        }
        return $low;
    }

    /**
     * @return array plain data for one product (forms, JSON, exports)
     */
    public static function to_array($product_id)
    {
        $post     = get_post($product_id);
        $image_id = get_post_thumbnail_id($product_id);

        return array(
            'id'         => (int) $product_id,
            'name'       => $post ? $post->post_title : '',
            'type'       => (string) get_post_meta($product_id, '_tmr_type', true),
            'buy_price'  => (float) get_post_meta($product_id, '_tmr_buy_price', true),
            'sell_price' => (float) get_post_meta($product_id, '_tmr_sell_price', true),
            'stock'      => self::stock($product_id),
            'total'      => self::total_qty($product_id),
            'low_stock'  => self::low_stock_level($product_id),
            'status'     => $post ? $post->post_status : 'draft',
            'image_id'   => $image_id ? (int) $image_id : 0,
            'image_url'  => $image_id ? wp_get_attachment_image_url($image_id, 'thumbnail') : '',
        );
    }
}
