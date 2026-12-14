<?php
defined('ABSPATH') || exit;

/**
 * License key for this install, checked against the Lieusoft license server
 * (lieusoft.com, lsl/v1 REST API): activate, weekly re-check, deactivate.
 *
 * Enforcement is soft, same as the Doctor Appointment plugin: tailor shops
 * often run on flaky internet, so an expired, revoked or unreachable license
 * never switches a feature off. It only shows the status on the Settings
 * page and an admin notice. "Could not reach the server" is never treated as
 * "invalid": the last known status is kept and a notice appears only after
 * GRACE_PERIOD_DAYS without a successful check.
 */
class TMR_Licensing
{
    const STORE_URL         = 'https://lieusoft.com';
    const RENEW_URL         = 'https://lieusoft.com/tailor-order-management-plugin/#pricing';
    const CRON_HOOK         = 'tmr_license_weekly_check';
    const GRACE_PERIOD_DAYS = 14;

    public function __construct()
    {
        add_filter('cron_schedules', array($this, 'register_weekly_schedule'));
        add_action('init', array($this, 'maybe_schedule_check'));
        add_action(self::CRON_HOOK, array($this, 'check'));
        add_action('wp_ajax_tmr_license_activate', array($this, 'ajax_activate'));
        add_action('wp_ajax_tmr_license_deactivate', array($this, 'ajax_deactivate'));
        add_action('wp_ajax_tmr_license_refresh', array($this, 'ajax_refresh'));
        add_action('admin_notices', array($this, 'render_notice'));
    }

    public function register_weekly_schedule($schedules)
    {
        if (!isset($schedules['tmr_weekly'])) {
            $schedules['tmr_weekly'] = array(
                'interval' => 7 * DAY_IN_SECONDS,
                'display'  => __('সপ্তাহে একবার', 'tailor-manager'),
            );
        }
        return $schedules;
    }

    public function maybe_schedule_check()
    {
        if (!wp_next_scheduled(self::CRON_HOOK)) {
            wp_schedule_event(time() + HOUR_IN_SECONDS, 'tmr_weekly', self::CRON_HOOK);
        }
    }

    public static function clear_scheduled_check()
    {
        wp_clear_scheduled_hook(self::CRON_HOOK);
    }

    public static function get_key()
    {
        return (string) get_option('tmr_license_key', '');
    }

    public static function get_status()
    {
        return (string) get_option('tmr_license_status', 'unchecked');
    }

    public static function get_expires()
    {
        return (string) get_option('tmr_license_expires', '');
    }

    public static function get_last_check()
    {
        return (int) get_option('tmr_license_last_check', 0);
    }

    /** First and last group of the key, the middle hidden. */
    public static function masked_key()
    {
        $key = self::get_key();
        if (strlen($key) < 17) {
            return $key;
        }
        return substr($key, 0, 8) . '-••••••••-••••••••-' . substr($key, -8);
    }

    public static function status_label($status)
    {
        $labels = array(
            'active'        => __('সক্রিয়', 'tailor-manager'),
            'expired'       => __('মেয়াদ শেষ', 'tailor-manager'),
            'revoked'       => __('বাতিলকৃত', 'tailor-manager'),
            'invalid'       => __('সঠিক নয়', 'tailor-manager'),
            'limit_reached' => __('সাইট সীমা পূর্ণ', 'tailor-manager'),
        );
        return isset($labels[$status]) ? $labels[$status] : __('যাচাই হয়নি', 'tailor-manager');
    }

    public static function status_badge_class($status)
    {
        if ('active' === $status) {
            return 'tmr-badge-green';
        }
        if (in_array($status, array('expired', 'revoked', 'invalid', 'limit_reached'), true)) {
            return 'tmr-badge-red';
        }
        return 'tmr-badge-gray';
    }

    private function request($endpoint, $key)
    {
        $response = wp_remote_post(self::STORE_URL . '/wp-json/lsl/v1/' . $endpoint, array(
            'timeout' => 15,
            'body'    => array(
                'license'  => $key,
                'site_url' => home_url('/'),
            ),
        ));

        if (is_wp_error($response)) {
            return new WP_Error('tmr_license_unreachable', __('লাইসেন্স সার্ভারে পৌঁছানো যায়নি। ইন্টারনেট সংযোগ দেখে আবার চেষ্টা করুন।', 'tailor-manager'));
        }

        $body = json_decode(wp_remote_retrieve_body($response), true);
        if (200 !== (int) wp_remote_retrieve_response_code($response) || !is_array($body)) {
            return new WP_Error('tmr_license_bad_response', __('লাইসেন্স সার্ভার থেকে অপ্রত্যাশিত উত্তর এসেছে।', 'tailor-manager'));
        }

        return $body;
    }

    private function status_message($status)
    {
        $messages = array(
            'invalid'       => __('এই লাইসেন্স কী সঠিক নয়।', 'tailor-manager'),
            'revoked'       => __('এই লাইসেন্স কী বাতিল করা হয়েছে।', 'tailor-manager'),
            'limit_reached' => __('এই লাইসেন্স কী ইতিমধ্যে সর্বোচ্চ সংখ্যক সাইটে চালু আছে।', 'tailor-manager'),
            'expired'       => __('এই লাইসেন্স কী-র মেয়াদ শেষ হয়ে গেছে।', 'tailor-manager'),
        );
        return isset($messages[$status]) ? $messages[$status] : __('লাইসেন্স কী অ্যাক্টিভেট করা যায়নি।', 'tailor-manager');
    }

    public function activate($key)
    {
        $key = strtoupper(trim(sanitize_text_field($key)));
        if ('' === $key) {
            return new WP_Error('tmr_license_empty', __('অনুগ্রহ করে একটি লাইসেন্স কী দিন।', 'tailor-manager'));
        }

        $result = $this->request('activate', $key);
        if (is_wp_error($result)) {
            return $result;
        }
        if (empty($result['success'])) {
            return new WP_Error('tmr_license_activate_failed', $this->status_message(isset($result['status']) ? $result['status'] : 'invalid'));
        }

        update_option('tmr_license_key', $key, false);
        update_option('tmr_license_status', isset($result['status']) ? sanitize_key($result['status']) : 'active', false);
        update_option('tmr_license_expires', isset($result['expires']) ? sanitize_text_field($result['expires']) : '', false);
        update_option('tmr_license_last_check', time(), false);

        return true;
    }

    public function deactivate()
    {
        $key = self::get_key();
        if ('' !== $key) {
            // Best effort: local state is cleared either way, so an offline
            // site still ends up "not licensed" here instead of stuck.
            $this->request('deactivate', $key);
        }
        delete_option('tmr_license_key');
        delete_option('tmr_license_status');
        delete_option('tmr_license_expires');
        delete_option('tmr_license_last_check');
        return true;
    }

    /**
     * Re-verifies the stored key (weekly cron and the Refresh button). An
     * unreachable server leaves the last known status untouched; only
     * tmr_license_last_check goes stale, which the grace-period notice uses.
     */
    public function check()
    {
        $key = self::get_key();
        if ('' === $key) {
            return;
        }

        $result = $this->request('check', $key);
        if (is_wp_error($result) || !isset($result['status'])) {
            return;
        }

        update_option('tmr_license_status', sanitize_key($result['status']), false);
        update_option('tmr_license_expires', isset($result['expires']) ? sanitize_text_field($result['expires']) : '', false);
        update_option('tmr_license_last_check', time(), false);
    }

    public function render_notice()
    {
        if (!current_user_can(TMR_Panel_Shell::CAPABILITY) || '' === self::get_key()) {
            return;
        }

        $status     = self::get_status();
        $last_check = self::get_last_check();
        $stale_days = $last_check ? (int) floor((time() - $last_check) / DAY_IN_SECONDS) : null;

        $message = '';
        $renew   = false;
        if (in_array($status, array('expired', 'revoked', 'invalid', 'limit_reached'), true)) {
            /* translators: %s: license status message */
            $message = sprintf(__('টেইলর ম্যানেজার লাইসেন্স: %s আপডেট আর সাপোর্ট পেতে রিনিউ করুন।', 'tailor-manager'), $this->status_message($status));
            $renew   = true;
        } elseif (null !== $stale_days && $stale_days > self::GRACE_PERIOD_DAYS) {
            $message = __('টেইলর ম্যানেজার: অনেক দিন লাইসেন্স যাচাই করা যায়নি। সাইটটি কিছুক্ষণের জন্য ইন্টারনেটে যুক্ত করুন, যাতে লাইসেন্স যাচাই হতে পারে।', 'tailor-manager');
        }

        if ('' === $message) {
            return;
        }
        ?>
        <div class="notice notice-warning">
            <p><?php echo esc_html($message); ?><?php if ($renew) : ?> <a href="<?php echo esc_url(self::RENEW_URL); ?>" target="_blank" rel="noopener"><?php esc_html_e('লাইসেন্স রিনিউ করুন', 'tailor-manager'); ?></a><?php endif; ?></p>
        </div>
        <?php
    }

    private function verify_ajax()
    {
        check_ajax_referer('tmr_panel_nonce', 'nonce');
        if (!current_user_can(TMR_Panel_Shell::CAPABILITY)) {
            wp_send_json_error(array('message' => __('অনুমতি নেই।', 'tailor-manager')));
        }
    }

    public function ajax_activate()
    {
        $this->verify_ajax();

        $key    = isset($_POST['license_key']) ? sanitize_text_field(wp_unslash($_POST['license_key'])) : '';
        $result = $this->activate($key);
        if (is_wp_error($result)) {
            wp_send_json_error(array('message' => $result->get_error_message()));
        }

        wp_send_json_success(array('message' => __('লাইসেন্স অ্যাক্টিভেট হয়েছে।', 'tailor-manager')));
    }

    public function ajax_deactivate()
    {
        $this->verify_ajax();
        $this->deactivate();
        wp_send_json_success(array('message' => __('লাইসেন্স ডিঅ্যাক্টিভেট হয়েছে।', 'tailor-manager')));
    }

    public function ajax_refresh()
    {
        $this->verify_ajax();
        $before = self::get_last_check();
        $this->check();
        if (self::get_last_check() === $before) {
            wp_send_json_error(array('message' => __('লাইসেন্স সার্ভারে পৌঁছানো যায়নি। ইন্টারনেট সংযোগ দেখে আবার চেষ্টা করুন।', 'tailor-manager')));
        }
        wp_send_json_success(array('message' => __('লাইসেন্স স্ট্যাটাস হালনাগাদ হয়েছে।', 'tailor-manager')));
    }

    /** The License card on the Settings page. */
    public static function render_card()
    {
        $key     = self::get_key();
        $status  = self::get_status();
        $expires = self::get_expires();
        ?>
        <div class="tmr-card-plain" id="tmr-license-card">
            <h3 style="margin:0 0 16px;font-size:15px;"><?php esc_html_e('লাইসেন্স', 'tailor-manager'); ?></h3>
            <?php if ('' !== $key) : ?>
                <div class="tmr-form-row">
                    <label class="tmr-form-label"><?php esc_html_e('লাইসেন্স কী', 'tailor-manager'); ?></label>
                    <code style="font-size:13px;"><?php echo esc_html(self::masked_key()); ?></code>
                </div>
                <div class="tmr-form-row" style="display:flex;flex-wrap:wrap;align-items:center;gap:10px;">
                    <span class="tmr-badge <?php echo esc_attr(self::status_badge_class($status)); ?>"><?php echo esc_html(self::status_label($status)); ?></span>
                    <span class="tmr-form-hint" style="margin:0;">
                        <?php
                        if ('' === $expires) {
                            esc_html_e('আজীবন লাইসেন্স', 'tailor-manager');
                        } else {
                            /* translators: %s: expiry date, Y-m-d */
                            echo esc_html(sprintf(__('মেয়াদ: %s পর্যন্ত', 'tailor-manager'), $expires));
                        }
                        ?>
                    </span>
                </div>
                <div class="tmr-form-save-row">
                    <button type="button" class="tmr-btn-outline tmr-btn-sm" id="tmr-license-refresh"><?php esc_html_e('স্ট্যাটাস রিফ্রেশ', 'tailor-manager'); ?></button>
                    <button type="button" class="tmr-btn-outline tmr-btn-sm" id="tmr-license-deactivate"><?php esc_html_e('ডিঅ্যাক্টিভেট', 'tailor-manager'); ?></button>
                </div>
            <?php else : ?>
                <form id="tmr-license-form">
                    <div class="tmr-form-row">
                        <label class="tmr-form-label" for="tmr-license-key"><?php esc_html_e('লাইসেন্স কী', 'tailor-manager'); ?></label>
                        <input type="text" id="tmr-license-key" name="license_key" autocomplete="off" spellcheck="false" placeholder="<?php esc_attr_e('যেমন: A1B2C3D4-E5F6A7B8-C9D0E1F2-A3B4C5D6', 'tailor-manager'); ?>" />
                        <p class="tmr-form-hint"><?php esc_html_e('lieusoft.com থেকে কেনার পর ইমেইলে যে লাইসেন্স কী পেয়েছেন, সেটি দিন। লাইসেন্স চালু থাকলে আপডেট আর সাপোর্ট পাবেন।', 'tailor-manager'); ?></p>
                    </div>
                    <div class="tmr-form-save-row">
                        <button type="submit" class="tmr-btn-add"><?php esc_html_e('অ্যাক্টিভেট করুন', 'tailor-manager'); ?></button>
                    </div>
                </form>
            <?php endif; ?>
            <p id="tmr-license-msg" class="tmr-form-hint" style="margin-top:10px;" role="status" aria-live="polite"></p>
        </div>
        <script>
        jQuery(function ($) {
            var $msg = $('#tmr-license-msg');
            function busy($btn, on) { $btn.prop('disabled', on).css('opacity', on ? 0.6 : 1); }
            function fail($btn) { return function (message) { busy($btn, false); $msg.css('color', '#dc2626').text(message); }; }
            function done(data) { $msg.css('color', '#16a34a').text(data && data.message ? data.message : ''); setTimeout(function () { window.location.reload(); }, 700); }

            $('#tmr-license-form').on('submit', function (e) {
                e.preventDefault();
                var $btn = $(this).find('button[type="submit"]');
                busy($btn, true);
                $msg.text('');
                TMRPanel.call('tmr_license_activate', { license_key: $('#tmr-license-key').val() }, done, fail($btn));
            });
            $('#tmr-license-refresh').on('click', function () {
                var $btn = $(this);
                busy($btn, true);
                TMRPanel.call('tmr_license_refresh', {}, done, fail($btn));
            });
            $('#tmr-license-deactivate').on('click', function () {
                if (!window.confirm(<?php echo wp_json_encode(__('এই সাইট থেকে লাইসেন্স সরিয়ে দেবেন? পরে আবার একই কী দিয়ে চালু করা যাবে।', 'tailor-manager')); ?>)) {
                    return;
                }
                var $btn = $(this);
                busy($btn, true);
                TMRPanel.call('tmr_license_deactivate', {}, done, fail($btn));
            });
        });
        </script>
        <?php
    }
}
