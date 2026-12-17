<?php

if (!defined('ABSPATH')) {
    exit;
}

/**
 * Front-end Amelia shortcode maintenance mode.
 *
 * This module short-circuits every shortcode whose tag begins with "amelia"
 * while the configured maintenance window is active. It does not modify any
 * Amelia booking, customer, appointment, payment, service, or employee data.
 */
class AACPS_Maintenance {
    const OPTION = 'aacps_maintenance_settings';

    public static function defaults() {
        return array(
            'enabled' => 0,
            'title' => 'Booking Temporarily Unavailable',
            'message' => 'Booking is currently unavailable while we complete a scheduled system upgrade. Please check back soon.',
            'start_at' => '',
            'end_at' => '',
            'show_schedule' => 1,
            'show_countdown' => 1,
            'auto_restore' => 1,
            'admin_bypass' => 0,
        );
    }

    public static function get_settings() {
        $saved = get_option(self::OPTION, array());
        if (!is_array($saved)) {
            $saved = array();
        }
        return wp_parse_args($saved, self::defaults());
    }

    public static function sanitize_settings(array $input) {
        $defaults = self::defaults();
        $settings = $defaults;

        foreach (array('enabled', 'show_schedule', 'show_countdown', 'auto_restore', 'admin_bypass') as $key) {
            $settings[$key] = empty($input[$key]) ? 0 : 1;
        }

        $settings['title'] = isset($input['title'])
            ? sanitize_text_field($input['title'])
            : $defaults['title'];
        if ($settings['title'] === '') {
            $settings['title'] = $defaults['title'];
        }

        $settings['message'] = isset($input['message'])
            ? wp_kses_post($input['message'])
            : $defaults['message'];
        if (trim(wp_strip_all_tags($settings['message'])) === '') {
            $settings['message'] = $defaults['message'];
        }

        $settings['start_at'] = self::sanitize_datetime(isset($input['start_at']) ? $input['start_at'] : '');
        $settings['end_at'] = self::sanitize_datetime(isset($input['end_at']) ? $input['end_at'] : '');

        $start = self::timestamp_from_local($settings['start_at']);
        $end = self::timestamp_from_local($settings['end_at']);
        if ($start && $end && $end <= $start) {
            wp_die(esc_html__('Maintenance end time must be later than the start time.', 'jmdl-xtend-suite-for-amelia'));
        }

        return $settings;
    }

    public function register_hooks() {
        add_filter('pre_do_shortcode_tag', array($this, 'intercept_shortcode'), 1, 4);
        add_action('wp_enqueue_scripts', array($this, 'enqueue_assets'));
        add_action('template_redirect', array($this, 'disable_page_cache'), 1);
    }

    public function intercept_shortcode($return, $tag, $attr, $m) {
        if ($return !== false || is_admin() || !$this->is_amelia_shortcode($tag)) {
            return $return;
        }

        $settings = self::get_settings();
        if (!$this->is_active($settings) || $this->admin_can_bypass($settings)) {
            return false;
        }

        return $this->render_notice($settings);
    }

    public function enqueue_assets() {
        $settings = self::get_settings();
        if (!$this->is_active($settings) || $this->admin_can_bypass($settings)) {
            return;
        }

        wp_enqueue_style(
            'aacps-maintenance',
            AACPS_URL . 'assets/maintenance.css',
            array(),
            AACPS_VERSION
        );
        wp_enqueue_script(
            'aacps-maintenance',
            AACPS_URL . 'assets/maintenance.js',
            array(),
            AACPS_VERSION,
            true
        );
    }

    public function disable_page_cache() {
        $settings = self::get_settings();
        if (!$this->is_active($settings) || $this->admin_can_bypass($settings)) {
            return;
        }

        $object = function_exists('get_queried_object') ? get_queried_object() : null;
        $content = is_object($object) && isset($object->post_content) ? (string) $object->post_content : '';
        if ($content === '' || !preg_match('/\[amelia[a-z0-9_-]*/i', $content)) {
            return;
        }

        if (!defined('DONOTCACHEPAGE')) {
            define('DONOTCACHEPAGE', true); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedConstantFound -- Shared cache-plugin interoperability constant; must retain its standard name.
        }
        nocache_headers();
    }

    public function is_active($settings = null) {
        $settings = is_array($settings) ? $settings : self::get_settings();
        if (empty($settings['enabled'])) {
            return false;
        }

        $now = time();
        $start = self::timestamp_from_local(isset($settings['start_at']) ? $settings['start_at'] : '');
        $end = self::timestamp_from_local(isset($settings['end_at']) ? $settings['end_at'] : '');

        if ($start && $now < $start) {
            return false;
        }
        if ($end && !empty($settings['auto_restore']) && $now >= $end) {
            return false;
        }

        return true;
    }

    public function get_state($settings = null) {
        $settings = is_array($settings) ? $settings : self::get_settings();
        if (empty($settings['enabled'])) {
            return array('key' => 'off', 'label' => __('Off', 'jmdl-xtend-suite-for-amelia'));
        }

        $now = time();
        $start = self::timestamp_from_local(isset($settings['start_at']) ? $settings['start_at'] : '');
        $end = self::timestamp_from_local(isset($settings['end_at']) ? $settings['end_at'] : '');

        if ($start && $now < $start) {
            return array('key' => 'scheduled', 'label' => __('Scheduled', 'jmdl-xtend-suite-for-amelia'));
        }
        if ($end && !empty($settings['auto_restore']) && $now >= $end) {
            return array('key' => 'expired', 'label' => __('Expired / forms restored', 'jmdl-xtend-suite-for-amelia'));
        }
        return array('key' => 'active', 'label' => __('Active', 'jmdl-xtend-suite-for-amelia'));
    }

    public function render_notice($settings = null, $preview = false) {
        $settings = is_array($settings) ? $settings : self::get_settings();
        $end = self::timestamp_from_local(isset($settings['end_at']) ? $settings['end_at'] : '');
        $show_countdown = !empty($settings['show_countdown']) && $end && $end > time();
        $show_schedule = !empty($settings['show_schedule']) && $end;
        $auto_restore = !empty($settings['auto_restore']);

        ob_start();
        ?>
        <section class="aacps-maintenance-notice<?php echo $preview ? ' is-preview' : ''; ?>" role="status" aria-live="polite">
            <div class="aacps-maintenance-icon" aria-hidden="true">&#9881;</div>
            <div class="aacps-maintenance-content">
                <h2><?php echo esc_html($settings['title']); ?></h2>
                <div class="aacps-maintenance-message"><?php echo wp_kses_post(wpautop($settings['message'])); ?></div>

                <?php if ($show_schedule) : ?>
                    <p class="aacps-maintenance-availability">
                        <strong><?php esc_html_e('Expected booking availability:', 'jmdl-xtend-suite-for-amelia'); ?></strong>
                        <time datetime="<?php echo esc_attr(gmdate('c', $end)); ?>"><?php echo esc_html(wp_date(get_option('date_format') . ' ' . get_option('time_format'), $end, wp_timezone())); ?></time>
                        <span class="aacps-maintenance-timezone"><?php echo esc_html(wp_timezone_string()); ?></span>
                    </p>
                <?php endif; ?>

                <?php if ($show_countdown) : ?>
                    <div class="aacps-maintenance-countdown" data-end="<?php echo esc_attr($end); ?>" data-auto-restore="<?php echo $auto_restore ? '1' : '0'; ?>" aria-label="<?php esc_attr_e('Time remaining until booking is available', 'jmdl-xtend-suite-for-amelia'); ?>">
                        <?php foreach (array('days' => __('Days', 'jmdl-xtend-suite-for-amelia'), 'hours' => __('Hours', 'jmdl-xtend-suite-for-amelia'), 'minutes' => __('Minutes', 'jmdl-xtend-suite-for-amelia'), 'seconds' => __('Seconds', 'jmdl-xtend-suite-for-amelia')) as $part => $label) : ?>
                            <span class="aacps-maintenance-countdown-part"><strong data-part="<?php echo esc_attr($part); ?>">00</strong><small><?php echo esc_html($label); ?></small></span>
                        <?php endforeach; ?>
                    </div>
                <?php endif; ?>
            </div>
        </section>
        <?php
        return ob_get_clean();
    }

    private function admin_can_bypass(array $settings) {
        return !empty($settings['admin_bypass']) && is_user_logged_in() && current_user_can('manage_options');
    }

    private function is_amelia_shortcode($tag) {
        $tag = strtolower(trim((string) $tag));
        return $tag !== '' && strpos($tag, 'amelia') === 0;
    }

    private static function sanitize_datetime($value) {
        $value = trim(sanitize_text_field((string) $value));
        if ($value === '') {
            return '';
        }
        if (!preg_match('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}$/', $value)) {
            return '';
        }
        return self::timestamp_from_local($value) ? $value : '';
    }

    private static function timestamp_from_local($value) {
        $value = trim((string) $value);
        if ($value === '') {
            return 0;
        }

        $date = DateTimeImmutable::createFromFormat('!Y-m-d\TH:i', $value, wp_timezone());
        $errors = DateTimeImmutable::getLastErrors();
        if (!$date || (is_array($errors) && (!empty($errors['warning_count']) || !empty($errors['error_count'])))) {
            return 0;
        }
        return $date->getTimestamp();
    }
}
