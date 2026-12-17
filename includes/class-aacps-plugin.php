<?php

if (!defined('ABSPATH')) {
    exit;
}

class AACPS_Plugin {
    /** Hard safety cap for one reconciliation write batch. */
    const MAX_RECONCILE_PER_RUN = 100;

    /** Read-only repair preview row cap. Matches the stable 1.8.40 review UI. */
    const MAX_RECONCILE_PREVIEW = 100;

    /** @var AACPS_Plugin|null */
    private static $instance = null;

    /** @var AACPS_DB */
    public $db;

    /** @var AACPS_Logger */
    public $logger;

    /** @var AACPS_Audit_Logger */
    public $audit_logger;

    /** @var AACPS_Sync */
    public $sync;

    /** @var AACPS_Cron */
    public $cron;

    /** @var AACPS_Calendar */
    public $calendar;

    /** @var AACPS_Maintenance */
    public $maintenance;

    /** @var AACPS_Shared_Extras */
    public $shared_extras;

    /** @var AACPS_Admin */
    public $admin;

    /** @var AACPS_Notifications */
    public $notifications;

    /** @var AACPS_Email_Logger */
    public $email_logger;

    /** @var AACPS_Export_Created_On */
    public $export_created_on;

    public static function instance() {
        if (self::$instance === null) {
            self::$instance = new self();
        }
        return self::$instance;
    }

    private function __construct() {
        $this->db = new AACPS_DB();
        $this->logger = new AACPS_Logger($this->db);
        $this->audit_logger = new AACPS_Audit_Logger($this->db);
        $this->sync = new AACPS_Sync($this->db, $this->logger);
        $this->cron = new AACPS_Cron($this->sync);
        $this->calendar = new AACPS_Calendar();
        $this->maintenance = new AACPS_Maintenance();
        $this->shared_extras = new AACPS_Shared_Extras($this->db);
        $this->admin = new AACPS_Admin($this->db, $this->sync, $this->calendar, $this->maintenance, $this->shared_extras);
        $this->notifications = new AACPS_Notifications($this->db);
        $this->email_logger = new AACPS_Email_Logger($this->db);
        $this->export_created_on = new AACPS_Export_Created_On($this->db);

        $this->audit_logger->register_hooks();
        $this->sync->register_hooks();
        $this->cron->register_hooks();
        $this->calendar->register_hooks();
        $this->maintenance->register_hooks();
        $this->shared_extras->register_hooks();
        $this->admin->register_hooks();
        $this->notifications->register_hooks();
        $this->email_logger->register_hooks();
        $this->export_created_on->register_hooks();

        // Run the lightweight version check once per request before cron healing.
        // The previous release registered the same upgrade callback on both init
        // and admin_init, which was redundant on admin requests.
        add_action('init', array($this, 'maybe_upgrade'), 1);
        add_action('init', array($this, 'ensure_schedule'), 20);
    }

    public function ensure_schedule() {
        AACPS_Cron::schedule();
    }

    public function maybe_upgrade() {
        $installed = (string) get_option('aacps_db_version', '');
        if ($installed !== AACPS_VERSION) {
            self::apply_live_audit_upgrade($installed);
            self::apply_booking_created_time_upgrade($installed);
            self::apply_reconcile_limit_upgrade($installed);
            self::install_schema();
            self::apply_safety_upgrade($installed);
            update_option('aacps_db_version', AACPS_VERSION, false);
        }
    }

    public static function defaults() {
        return array(
            // Fresh-install policy: every functional module starts disabled.
            // Email and user activity logging are the only enabled features.
            'enabled' => 0,
            'test_mode' => 1,
            'cron_interval' => 'aacps_five_minutes',
            'approved_to_paid_enabled' => 0,
            'paid_to_approved_enabled' => 0,
            'amount_sync_enabled' => 0,
            'use_total_when_zero' => 0,
            'allow_partial_to_full' => 0,
            'show_approval_warning' => 0,
            'default_gateway' => 'onSite',
            'auto_cancel_enabled' => 0,
            'auto_cancel_after_value' => 24,
            'auto_cancel_after_unit' => 'hours',
            'cancel_only_unpaid' => 1,
            'protect_paid' => 1,
            'protect_partially_paid' => 1,
            'service_ids' => array(),
            'employee_bcc_enabled' => 0,
            'employee_bcc_only_employee_notifications' => 1,
            'duplicate_email_guard_enabled' => 0,
            'email_logging_enabled' => 1,
            'admin_modal_html_enabled' => 0,
            'booking_created_time_enabled' => 0,
            'resend_pending_enabled' => 0,
            'activity_logging_enabled' => 1,
            'global_bcc_emails' => '',
            'employee_bcc_map' => array(),
            // Production safety controls. The lock is intentionally enabled on
            // first install and after upgrading from a pre-1.3.0 release.
            'production_lock' => 1,
            'allow_create_missing_payment' => 0,
            'allow_paid_amount_correction' => 0,
            'preserve_payment_datetime' => 1,
            'max_reconcile_per_run' => 100,
            'max_auto_cancel_per_run' => 25,
        );
    }

    public static function get_settings() {
        $saved = get_option('aacps_settings', array());
        if (!is_array($saved)) {
            $saved = array();
        }
        $settings = wp_parse_args($saved, self::defaults());
        $settings['max_reconcile_per_run'] = self::normalize_reconcile_limit($settings['max_reconcile_per_run']);
        // Stable 1.8.40 Finance-ID safety: missing Amelia payment rows are
        // review-only and are never created directly by Xtend Suite.
        $settings['allow_create_missing_payment'] = 0;
        return $settings;
    }

    public static function normalize_reconcile_limit($value) {
        return max(1, min(self::MAX_RECONCILE_PER_RUN, absint($value)));
    }



    /**
     * Mark a short-lived, user-scoped manual Pending notification resend.
     * The marker is shared with notification dedupe and activity-audit guards
     * during the direct Amelia email-only resend, then cleared by verification.
     */
    public static function mark_manual_pending_resend($appointment_id, array $booking_ids = array(), array $references = array(), $baseline_email_log_id = 0) {
        $user_id = get_current_user_id();
        $appointment_id = absint($appointment_id);
        if (!$user_id || !$appointment_id) {
            return false;
        }

        $booking_ids = array_values(array_unique(array_filter(array_map('absint', $booking_ids))));
        $references = array_values(array_unique(array_filter(array_map('sanitize_text_field', $references))));

        return set_transient(
            'aacps_pending_resend_' . $user_id,
            array(
                'appointment_id' => $appointment_id,
                'booking_ids' => $booking_ids,
                'references' => $references,
                'baseline_email_log_id' => absint($baseline_email_log_id),
                'started_at' => time(),
            ),
            2 * MINUTE_IN_SECONDS
        );
    }

    public static function get_manual_pending_resend() {
        $user_id = get_current_user_id();
        if (!$user_id) {
            return array();
        }
        $value = get_transient('aacps_pending_resend_' . $user_id);
        return is_array($value) ? $value : array();
    }

    public static function is_manual_pending_resend($appointment_id = 0) {
        $value = self::get_manual_pending_resend();
        if (empty($value['appointment_id'])) {
            return false;
        }
        return !$appointment_id || absint($value['appointment_id']) === absint($appointment_id);
    }

    public static function clear_manual_pending_resend() {
        $user_id = get_current_user_id();
        if ($user_id) {
            delete_transient('aacps_pending_resend_' . $user_id);
        }
    }

    public static function environment_type() {
        if (function_exists('wp_get_environment_type')) {
            return (string) wp_get_environment_type();
        }
        return defined('WP_ENVIRONMENT_TYPE') ? (string) WP_ENVIRONMENT_TYPE : 'production';
    }

    /**
     * Shared Amelia-admin request detection used by display-only modules.
     */
    public static function is_amelia_admin_request() {
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only navigation or display filter; no state change.
        $page = (isset($_GET['page']) && is_string($_GET['page'])) ? sanitize_key(wp_unslash($_GET['page'])) : '';
        $screen = function_exists('get_current_screen') ? get_current_screen() : null;
        $screen_id = $screen && !empty($screen->id) ? strtolower((string) $screen->id) : '';
        $request_uri = isset($_SERVER['REQUEST_URI']) ? strtolower(esc_url_raw(wp_unslash($_SERVER['REQUEST_URI']))) : '';

        return ($page && (strpos($page, 'wpamelia') !== false || strpos($page, 'amelia') !== false))
            || strpos($screen_id, 'wpamelia') !== false
            || strpos($screen_id, 'amelia') !== false
            || strpos($request_uri, 'wpamelia') !== false
            || strpos($request_uri, 'amelia') !== false;
    }

    /**
     * True for administrators and WordPress users granted at least one Amelia
     * capability. This keeps display-only data limited to users with Amelia
     * access instead of every authenticated account.
     */
    public static function current_user_can_access_amelia() {
        if (!is_user_logged_in()) {
            return false;
        }

        $user = wp_get_current_user();
        if (!$user || !$user->exists()) {
            return false;
        }

        if (user_can($user, 'manage_options')) {
            return true;
        }

        foreach ((array) $user->allcaps as $capability => $granted) {
            if ($granted && strpos((string) $capability, 'amelia_') === 0) {
                return true;
            }
        }

        return false;
    }

    /**
     * One-time live-rollout gate for the audited 1.8.15 release. Existing module
     * choices are preserved, but automation is paused in Test Mode and the two
     * high-risk payment override switches are reset. This protects sites that
     * upgrade by replacing an already-active plugin without first changing its
     * saved automation settings.
     */
    private static function apply_live_audit_upgrade($installed) {
        $installed = trim((string) $installed);
        if ($installed === '' || version_compare($installed, '1.8.15', '>=')) {
            return;
        }

        $settings = get_option('aacps_settings', array());
        if (!is_array($settings)) {
            $settings = array();
        }
        $settings = wp_parse_args($settings, self::defaults());
        $settings['production_lock'] = 1;
        $settings['test_mode'] = 1;
        $settings['allow_create_missing_payment'] = 0;
        $settings['allow_paid_amount_correction'] = 0;
        update_option('aacps_settings', $settings, false);

        if (class_exists('AACPS_Cron', false)) {
            AACPS_Cron::unschedule();
        }
    }

    /**
     * Enable the new Created On timestamp display for sites upgrading from an
     * earlier Xtend Suite release, while keeping it opt-in on a completely fresh
     * installation to preserve the established fresh-install policy. This is a
     * display-only setting and never changes Amelia booking data.
     */
    private static function apply_booking_created_time_upgrade($installed) {
        $installed = trim((string) $installed);
        if ($installed === '' || version_compare($installed, '1.8.16', '>=')) {
            return;
        }

        $settings = get_option('aacps_settings', array());
        if (!is_array($settings)) {
            $settings = array();
        }

        if (!array_key_exists('booking_created_time_enabled', $settings)) {
            $settings['booking_created_time_enabled'] = 1;
            update_option('aacps_settings', $settings, false);
        }
    }

    /**
     * Persist the v2 hard reconciliation cap once on upgrade so installations
     * that previously saved a value above 100 cannot silently keep it.
     */
    private static function apply_reconcile_limit_upgrade($installed) {
        $installed = trim((string) $installed);
        if ($installed !== '' && version_compare($installed, '2.0.0-dev21', '>=')) {
            return;
        }

        $settings = get_option('aacps_settings', array());
        if (!is_array($settings) || empty($settings)) {
            return;
        }

        $current = isset($settings['max_reconcile_per_run']) ? $settings['max_reconcile_per_run'] : self::defaults()['max_reconcile_per_run'];
        $clamped = self::normalize_reconcile_limit($current);
        if (!isset($settings['max_reconcile_per_run']) || absint($settings['max_reconcile_per_run']) !== $clamped) {
            $settings['max_reconcile_per_run'] = $clamped;
            update_option('aacps_settings', $settings, false);
        }
    }

    private static function apply_safety_upgrade($installed) {
        // Existing live installations are paused once when upgrading to the
        // production-safety release. An administrator must review the preview
        // tools and explicitly unlock automation from the settings page.
        if ($installed !== '' && version_compare($installed, '1.3.0', '>=')) {
            return;
        }

        $settings = get_option('aacps_settings', array());
        if (!is_array($settings)) {
            $settings = array();
        }
        $settings = wp_parse_args($settings, self::defaults());
        $settings['production_lock'] = 1;
        $settings['test_mode'] = 1;
        $settings['allow_create_missing_payment'] = 0;
        $settings['allow_paid_amount_correction'] = 0;
        $settings['preserve_payment_datetime'] = 1;
        $settings['max_reconcile_per_run'] = self::normalize_reconcile_limit($settings['max_reconcile_per_run']);
        $settings['max_auto_cancel_per_run'] = max(1, min(100, absint($settings['max_auto_cancel_per_run'])));
        update_option('aacps_settings', $settings, false);
    }

    public static function install_schema() {
        global $wpdb;
        require_once ABSPATH . 'wp-admin/includes/upgrade.php';

        $charset_collate = $wpdb->get_charset_collate();
        $log_table = $wpdb->prefix . 'aacps_logs';
        $email_table = $wpdb->prefix . 'aacps_email_logs';
        $audit_table = $wpdb->prefix . 'aacps_audit_logs';

        $log_sql = "CREATE TABLE {$log_table} (
            id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
            action varchar(80) NOT NULL DEFAULT '',
            appointment_id bigint(20) unsigned NULL,
            customer_booking_id bigint(20) unsigned NULL,
            payment_id bigint(20) unsigned NULL,
            old_status varchar(40) NOT NULL DEFAULT '',
            new_status varchar(40) NOT NULL DEFAULT '',
            amount decimal(18,4) NULL,
            message text NULL,
            created_at datetime NOT NULL,
            PRIMARY KEY  (id),
            KEY appointment_id (appointment_id),
            KEY customer_booking_id (customer_booking_id),
            KEY payment_id (payment_id),
            KEY created_at (created_at)
        ) {$charset_collate};";

        $audit_sql = "CREATE TABLE {$audit_table} (
            id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
            reference_number varchar(100) NOT NULL DEFAULT '',
            appointment_id bigint(20) unsigned NULL,
            customer_booking_id bigint(20) unsigned NULL,
            action varchar(40) NOT NULL DEFAULT '',
            user_id bigint(20) unsigned NULL,
            username varchar(100) NOT NULL DEFAULT '',
            display_name varchar(191) NOT NULL DEFAULT '',
            user_roles varchar(255) NOT NULL DEFAULT '',
            role_labels varchar(255) NOT NULL DEFAULT '',
            old_status varchar(40) NOT NULL DEFAULT '',
            new_status varchar(40) NOT NULL DEFAULT '',
            details text NULL,
            created_at datetime NOT NULL,
            PRIMARY KEY  (id),
            KEY reference_number (reference_number),
            KEY action (action),
            KEY action_id (action, id),
            KEY user_id (user_id),
            KEY username (username),
            KEY appointment_id (appointment_id),
            KEY customer_booking_id (customer_booking_id),
            KEY created_at (created_at)
        ) {$charset_collate};";

        $email_sql = "CREATE TABLE {$email_table} (
            id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
            audience varchar(20) NOT NULL DEFAULT 'customer',
            delivery_status varchar(20) NOT NULL DEFAULT 'submitted',
            reference_number varchar(100) NOT NULL DEFAULT '',
            appointment_id bigint(20) unsigned NULL,
            customer_booking_id bigint(20) unsigned NULL,
            payment_id bigint(20) unsigned NULL,
            recipient text NULL,
            cc text NULL,
            bcc text NULL,
            subject text NULL,
            error_message text NULL,
            created_at datetime NOT NULL,
            PRIMARY KEY  (id),
            KEY audience_status (audience, delivery_status),
            KEY audience_id (audience, id),
            KEY reference_number (reference_number),
            KEY appointment_id (appointment_id),
            KEY customer_booking_id (customer_booking_id),
            KEY created_at (created_at)
        ) {$charset_collate};";

        dbDelta($log_sql);
        dbDelta($email_sql);
        dbDelta($audit_sql);

        // Clean only legacy Xtend Suite email-log references that were stored
        // as the literal text "No.". Amelia booking data is never modified.
        $db = new AACPS_DB();
        $db->repair_email_log_references();
    }

    public static function activate() {
        $installed = (string) get_option('aacps_db_version', '');
        self::apply_live_audit_upgrade($installed);
        self::apply_booking_created_time_upgrade($installed);
        self::apply_reconcile_limit_upgrade($installed);
        self::install_schema();

        if (false === get_option('aacps_settings', false)) {
            add_option('aacps_settings', self::defaults(), '', false);
        }
        if (false === get_option(AACPS_Calendar::OPTION, false)) {
            // Calendar coloring is display-only, but it is still opt-in on a
            // fresh installation. A real standalone-calendar configuration is
            // migrated separately by AACPS_Calendar.
            add_option(AACPS_Calendar::OPTION, AACPS_Calendar::defaults(), '', false);
        }
        if (false === get_option(AACPS_Maintenance::OPTION, false)) {
            add_option(AACPS_Maintenance::OPTION, AACPS_Maintenance::defaults(), '', false);
        }
        if (false === get_option(AACPS_Shared_Extras::OPTION, false)) {
            add_option(AACPS_Shared_Extras::OPTION, AACPS_Shared_Extras::defaults(), '', false);
        }
        update_option('aacps_db_version', AACPS_VERSION, false);
        AACPS_Cron::reschedule();
    }

    public static function deactivate() {
        AACPS_Cron::unschedule();
    }
}
