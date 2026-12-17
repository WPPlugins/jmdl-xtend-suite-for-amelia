<?php

if (!defined('ABSPATH')) {
    exit;
}

/**
 * Display-only Amelia admin calendar status colours.
 *
 * This module intentionally keeps its own option separate from the automation
 * settings so calendar styling can remain active while Production Safety Lock
 * or Test mode blocks booking/payment writes.
 */
class AACPS_Calendar {
    const OPTION = 'aacps_calendar_settings';
    const LEGACY_OPTION = 'aacpsc_settings';

    public function register_hooks() {
        if (did_action('plugins_loaded')) {
            $this->disable_legacy_plugin_hooks();
            $this->maybe_migrate_legacy_settings();
        } else {
            add_action('plugins_loaded', array($this, 'disable_legacy_plugin_hooks'), 100);
            add_action('plugins_loaded', array($this, 'maybe_migrate_legacy_settings'), 101);
        }
        add_action('admin_enqueue_scripts', array($this, 'enqueue_assets'), 20);
        add_action('wp_ajax_aacps_calendar_events', array($this, 'events'));
        add_action('admin_notices', array($this, 'legacy_plugin_notice'));
    }

    public static function defaults() {
        return array(
            'enabled' => 0,
            'compact_layout' => 0,
            'cancelled' => '#dc2626',
            'pending' => '#f97316',
            'paid' => '#16a34a',
            'approved' => '#16a34a',
        );
    }

    public static function get_settings() {
        $saved = get_option(self::OPTION, array());
        if (!is_array($saved)) {
            $saved = array();
        }
        return wp_parse_args($saved, self::defaults());
    }

    public function sanitize_settings($input) {
        $defaults = self::defaults();
        $settings = $defaults;
        $input = is_array($input) ? $input : array();
        $settings['enabled'] = empty($input['enabled']) ? 0 : 1;
        $settings['compact_layout'] = empty($input['compact_layout']) ? 0 : 1;

        foreach (array('cancelled', 'pending', 'paid', 'approved') as $key) {
            $value = isset($input[$key]) ? trim((string) $input[$key]) : $defaults[$key];
            $settings[$key] = preg_match('/^#[a-fA-F0-9]{6}$/', $value)
                ? sanitize_hex_color($value)
                : $defaults[$key];
        }

        return $settings;
    }

    public function save_settings($input) {
        $settings = $this->sanitize_settings($input);
        update_option(self::OPTION, $settings, false);
        return $settings;
    }

    public function maybe_migrate_legacy_settings() {
        if (false !== get_option(self::OPTION, false)) {
            return;
        }

        $legacy = get_option(self::LEGACY_OPTION, false);
        if (!is_array($legacy)) {
            // No standalone calendar-color settings exist. Leave creation of
            // fresh, disabled defaults to the activation routine.
            return;
        }
        if (!array_key_exists('enabled', $legacy)) {
            $legacy['enabled'] = 1;
        }
        add_option(self::OPTION, $this->sanitize_settings($legacy), '', false);
    }

    /**
     * The standalone calendar-colour plugin can remain installed during the
     * upgrade. Its hooks are removed to avoid duplicate AJAX calls and styles.
     */
    public function disable_legacy_plugin_hooks() {
        if (!class_exists('AACPSC_Plugin')) {
            return;
        }

        remove_action('admin_menu', array('AACPSC_Plugin', 'admin_menu'));
        remove_action('admin_enqueue_scripts', array('AACPSC_Plugin', 'assets'));
        remove_action('wp_ajax_aacpsc_events', array('AACPSC_Plugin', 'events'));
    }

    public function legacy_plugin_notice() {
        if (!class_exists('AACPSC_Plugin') || !current_user_can('activate_plugins')) {
            return;
        }

        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only navigation or display filter; no state change.
        $page = (isset($_GET['page']) && is_string($_GET['page'])) ? sanitize_key(wp_unslash($_GET['page'])) : '';
        if (!in_array($page, array('aacps-settings', 'aacps-settings-fallback', 'plugins'), true)) {
            return;
        }

        echo '<div class="notice notice-warning"><p>'
            . esc_html__('The standalone Amelia Calendar Status Colors plugin is still active. Its hooks were disabled because Calendar Colors are now included in JMDL Xtend Suite for Amelia. You can safely deactivate and delete the standalone plugin after confirming the combined plugin works.', 'jmdl-xtend-suite-for-amelia')
            . '</p></div>';
    }

    public function enqueue_assets($hook_suffix) {
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only navigation or display filter; no state change.
        $page = (isset($_GET['page']) && is_string($_GET['page'])) ? sanitize_key(wp_unslash($_GET['page'])) : '';
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only navigation or display filter; no state change.
        $tab = (isset($_GET['tab']) && is_string($_GET['tab'])) ? sanitize_key(wp_unslash($_GET['tab'])) : '';
        $is_settings = in_array($page, array('aacps-settings', 'aacps-settings-fallback'), true);
        $is_calendar_settings = $is_settings && $tab === 'calendar';

        $is_amelia = AACPS_Plugin::is_amelia_admin_request();

        $settings = self::get_settings();
        if (!$is_calendar_settings && (!$is_amelia || empty($settings['enabled']))) {
            return;
        }

        wp_enqueue_style('aacps-calendar-colors', AACPS_URL . 'assets/calendar-colors.css', array(), AACPS_VERSION);
        wp_enqueue_script('aacps-calendar-colors', AACPS_URL . 'assets/calendar-colors.js', array('jquery'), AACPS_VERSION, true);
        wp_localize_script('aacps-calendar-colors', 'AACPSC', array(
            'ajaxUrl' => admin_url('admin-ajax.php'),
            'nonce' => wp_create_nonce('aacps_calendar_events'),
            'colors' => array(
                'cancelled' => $settings['cancelled'],
                'pending' => $settings['pending'],
                'paid' => $settings['paid'],
                'approved' => $settings['approved'],
            ),
            'enabled' => !empty($settings['enabled']),
            'paintEnabled' => $is_amelia && !$is_settings && !empty($settings['enabled']),
            'compactEnabled' => $is_amelia && !$is_settings && !empty($settings['enabled']) && !empty($settings['compact_layout']),
            'version' => AACPS_VERSION,
        ));
    }

    private function table($suffix) {
        global $wpdb;
        $candidates = array(
            $wpdb->prefix . 'amelia_' . $suffix,
            $wpdb->prefix . 'amelia' . ucfirst($suffix),
        );
        foreach ($candidates as $table) {
            if ($wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', $wpdb->esc_like($table))) === $table) {
                return $table;
            }
        }
        return false;
    }

    public function events() {
        check_ajax_referer('aacps_calendar_events', 'nonce');

        // The Calendar Colors module is display-only and returns only
        // appointment IDs plus status labels. Restrict it to administrators or
        // users who actually have Amelia capabilities; the nonce still prevents
        // cross-site requests.
        if (!AACPS_Plugin::current_user_can_access_amelia()) {
            wp_send_json_error(array('message' => __('Amelia access is required.', 'jmdl-xtend-suite-for-amelia')), 403);
        }

        $settings = self::get_settings();
        if (empty($settings['enabled'])) {
            wp_send_json_success(array('events' => array(), 'disabled' => true));
        }

        // Amelia renders its Vue/FullCalendar appointment nodes after page
        // load. Until those nodes expose appointment IDs there is nothing useful
        // to query. Return immediately instead of scanning Amelia's full live
        // booking history and competing with the native calendar request.
        $requested_ids = array();
        if (isset($_POST['ids']) && is_array($_POST['ids'])) {
            // Validate each raw value before integer conversion; reject arrays and non-digit strings.
            // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Each array element is strictly validated below, then converted using absint before the prepared query.
            $raw_ids = wp_unslash($_POST['ids']);
            foreach ($raw_ids as $id) {
                if ((is_int($id) && $id > 0) || (is_string($id) && ctype_digit($id))) {
                    $requested_ids[] = absint($id);
                }
            }
            $requested_ids = array_values(array_unique(array_filter($requested_ids)));
        }
        if (empty($requested_ids)) {
            wp_send_json_success(array(
                'events' => array(),
                'waiting_for_ids' => true,
            ));
        }

        // Browser and server caps keep this display-only lookup bounded even if
        // a future Amelia layout unexpectedly emits many appointment nodes.
        $requested_ids = array_slice($requested_ids, 0, 500);

        global $wpdb;
        $appointments = $this->table('appointments');
        $bookings = $this->table('customer_bookings');
        $payments = $this->table('payments');

        if (!$appointments || !$bookings) {
            wp_send_json_error(array('message' => __('Amelia tables were not found.', 'jmdl-xtend-suite-for-amelia')));
        }

        // Only literal %d tokens are interpolated; all identifiers and IDs are bound below.
        $placeholders = implode(',', array_fill(0, count($requested_ids), '%d'));
        if ($payments) {
            $args = array_merge(array($appointments, $bookings, $payments), $requested_ids);
            $rows = $wpdb->get_results(
                $wpdb->prepare(
                    "SELECT a.id, a.status AS appointment_status, cb.status AS booking_status, p.status AS payment_status
                     FROM %i a
                     LEFT JOIN %i cb ON cb.appointmentId = a.id
                     LEFT JOIN %i p ON p.customerBookingId = cb.id
                     WHERE a.id IN ({$placeholders})",
                    $args
                ),
                ARRAY_A
            );
        } else {
            $args = array_merge(array($appointments, $bookings), $requested_ids);
            $rows = $wpdb->get_results(
                $wpdb->prepare(
                    "SELECT a.id, a.status AS appointment_status, cb.status AS booking_status, '' AS payment_status
                     FROM %i a
                     LEFT JOIN %i cb ON cb.appointmentId = a.id
                     WHERE a.id IN ({$placeholders})",
                    $args
                ),
                ARRAY_A
            );
        }

        $events = array();
        $priority = array('' => 0, 'approved' => 1, 'paid' => 2, 'pending' => 3, 'cancelled' => 4);
        foreach ((array) $rows as $row) {
            $statuses = strtolower(implode(' ', array_filter(array(
                isset($row['appointment_status']) ? $row['appointment_status'] : '',
                isset($row['booking_status']) ? $row['booking_status'] : '',
                isset($row['payment_status']) ? $row['payment_status'] : '',
            ))));

            if (preg_match('/cancel|reject/', $statuses)) {
                $status = 'cancelled';
            } elseif (strpos($statuses, 'pending') !== false) {
                $status = 'pending';
            } elseif (strpos($statuses, 'paid') !== false) {
                $status = 'paid';
            } elseif (strpos($statuses, 'approved') !== false) {
                $status = 'approved';
            } else {
                $status = '';
            }

            $id = isset($row['id']) ? absint($row['id']) : 0;
            if ($id && (!isset($events[$id]) || $priority[$status] > $priority[$events[$id]])) {
                $events[$id] = $status;
            }
        }

        wp_send_json_success(array(
            'events' => $events,
        ));
    }
}
