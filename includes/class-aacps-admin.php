<?php

if (!defined('ABSPATH')) {
    exit;
}

class AACPS_Admin {
    /** @var AACPS_DB */
    private $db;

    /** @var AACPS_Sync */
    private $sync;

    /** @var AACPS_Calendar */
    private $calendar;

    /** @var AACPS_Maintenance */
    private $maintenance;

    /** @var AACPS_Shared_Extras */
    private $shared_extras;

    /** @var array<string,array{title:string,capability:string,slug:string}> */
    private $jmdl_grouped_menu_items = array();

    /** @var array<string> */
    private $jmdl_hidden_top_level_slugs = array();

    /** @var string Shared JMDL parent slug selected at runtime. */
    private $jmdl_parent_slug = 'jmdl';

    public function __construct(AACPS_DB $db, AACPS_Sync $sync, AACPS_Calendar $calendar, AACPS_Maintenance $maintenance, AACPS_Shared_Extras $shared_extras) {
        $this->db = $db;
        $this->sync = $sync;
        $this->calendar = $calendar;
        $this->maintenance = $maintenance;
        $this->shared_extras = $shared_extras;
    }

    /**
     * Official JMDL menu icon shared with the WBAM admin UI.
     *
     * @return string
     */
    private function jmdl_brand_icon_url() {
        return AACPS_URL . 'assets/admin/images/jmdl-menu-icon.png';
    }

    /**
     * Official JMDL Plugins wordmark used in the Xtend Suite admin header.
     *
     * @return string
     */
    private function jmdl_title_logo_url() {
        return AACPS_URL . 'assets/admin/images/jmdl-plugins-title-logo.png';
    }

    /**
     * Sidebar page slug for an Xtend Suite settings tab.
     *
     * @param string $tab Tab key.
     * @return string
     */
    private function tab_page_slug($tab) {
        $tab = sanitize_key($tab);
        return $tab === 'settings' ? 'aacps-settings' : 'aacps-settings-' . $tab;
    }

    /**
     * Map an Xtend Suite admin page slug back to the settings tab key.
     *
     * @param string $page WordPress page slug.
     * @return string
     */
    private function tab_from_page_slug($page) {
        $page = sanitize_key($page);
        if ($page === 'aacps-settings' || $page === 'aacps-settings-fallback') {
            return 'settings';
        }
        if (strpos($page, 'aacps-settings-') === 0) {
            return substr($page, strlen('aacps-settings-'));
        }
        return '';
    }

    /**
     * Xtend Suite navigation shared by the top tabs and WordPress sidebar.
     *
     * @return array<string,string>
     */
    private function admin_navigation_tabs() {
        return array(
            'settings' => __('Settings', 'jmdl-xtend-suite-for-amelia'),
            'maintenance' => __('Booking Maintenance', 'jmdl-xtend-suite-for-amelia'),
            'calendar' => __('Calendar Colors', 'jmdl-xtend-suite-for-amelia'),
            'shared-extras' => __('Shared Extras', 'jmdl-xtend-suite-for-amelia'),
            'auto-cancel' => __('Auto-Cancel', 'jmdl-xtend-suite-for-amelia'),
            'employee-notifications' => __('Employee Notifications', 'jmdl-xtend-suite-for-amelia'),
            'email-logs' => __('Email Logs', 'jmdl-xtend-suite-for-amelia'),
            'activity' => __('Activity Logs', 'jmdl-xtend-suite-for-amelia'),
        );
    }

    public function register_hooks() {
        add_action('admin_menu', array($this, 'admin_menu'), 99);
        // Run after other JMDL plugins have registered their menus so we can
        // reuse an existing shared parent instead of creating a duplicate.
        add_action('admin_menu', array($this, 'group_jmdl_admin_menus'), 999999);
        add_action('admin_head', array($this, 'hide_grouped_jmdl_top_level_menus'), 9999);
        add_action('admin_head', array($this, 'output_jmdl_menu_icon_styles'), 10000);
        add_filter('parent_file', array($this, 'jmdl_parent_file'), 99);
        add_filter('submenu_file', array($this, 'jmdl_submenu_file'), 99);
        add_action('admin_enqueue_scripts', array($this, 'enqueue_assets'));
        add_filter('admin_body_class', array($this, 'admin_body_class'));
        add_action('admin_post_aacps_save_settings', array($this, 'save_settings'));
        add_action('admin_post_aacps_save_auto_cancel_settings', array($this, 'save_auto_cancel_settings'));
        add_action('admin_post_aacps_save_notification_settings', array($this, 'save_notification_settings'));
        add_action('admin_post_aacps_save_calendar_settings', array($this, 'save_calendar_settings'));
        add_action('admin_post_aacps_save_maintenance_settings', array($this, 'save_maintenance_settings'));
        add_action('admin_post_aacps_run_reconcile', array($this, 'run_reconcile'));
        add_action('admin_post_aacps_apply_reconcile', array($this, 'apply_reconcile'));
        add_action('admin_post_aacps_run_auto_cancel', array($this, 'run_auto_cancel'));
        add_action('admin_post_aacps_apply_auto_cancel', array($this, 'apply_auto_cancel'));
        add_action('admin_post_aacps_unlock_automation', array($this, 'unlock_automation'));
        add_action('admin_post_aacps_lock_automation', array($this, 'lock_automation'));
        add_action('admin_post_aacps_clear_logs', array($this, 'clear_logs'));
        add_action('admin_post_aacps_clear_email_logs', array($this, 'clear_email_logs'));
        add_action('wp_ajax_aacps_get_booking_created_times', array($this, 'get_booking_created_times'));
        add_action('wp_ajax_aacps_get_booking_created_filter_ids', array($this, 'get_booking_created_filter_ids'));
        add_action('wp_ajax_aacps_get_pending_approvals', array($this, 'get_pending_approvals'));
        add_action('wp_ajax_aacps_prepare_payment_approval', array($this, 'prepare_payment_approval'));
        add_action('wp_ajax_aacps_report_native_approval', array($this, 'report_native_approval'));
        add_action('wp_ajax_aacps_prepare_pending_resend', array($this, 'prepare_pending_resend'));
        add_action('wp_ajax_aacps_execute_pending_resend', array($this, 'execute_pending_resend'));
        add_action('wp_ajax_aacps_verify_pending_resend', array($this, 'verify_pending_resend'));
        add_filter('plugin_action_links_' . plugin_basename(AACPS_FILE), array($this, 'plugin_action_links'));
        add_action('wp_enqueue_scripts', array($this, 'enqueue_booking_enhancement_css'), 999);
    }

    /**
     * Load fixed Xtend Suite booking-form enhancements on the public frontend.
     *
     * These styles are shipped by the plugin. The WordPress.org build does
     * not provide an arbitrary CSS/code editor.
     */
    public function enqueue_booking_enhancement_css() {
        wp_enqueue_style(
            'aacps-booking-enhancements',
            AACPS_URL . 'assets/booking-enhancements.css',
            array(),
            AACPS_VERSION
        );
    }

    public function admin_menu() {
        add_menu_page(
            __('JMDL Xtend Suite for Amelia', 'jmdl-xtend-suite-for-amelia'),
            __('JMDL Xtend Suite for Amelia', 'jmdl-xtend-suite-for-amelia'),
            'manage_options',
            'aacps-settings',
            array($this, 'render_page'),
            $this->jmdl_brand_icon_url(),
            66
        );

        foreach ($this->admin_navigation_tabs() as $tab => $label) {
            if ($tab === 'settings') {
                continue;
            }
            $page_slug = $this->tab_page_slug($tab);
            add_submenu_page(
                'aacps-settings',
                sprintf(
                    /* translators: %s: Xtend Suite section label. */
                    __('JMDL Xtend Suite — %s', 'jmdl-xtend-suite-for-amelia'),
                    $label
                ),
                $label,
                'manage_options',
                $page_slug,
                function () {
                    $this->render_page();
                }
            );
        }

        // WordPress automatically mirrors the top-level label as the first
        // submenu. Rename that entry to the more useful Settings label.
        global $submenu;
        if (isset($submenu['aacps-settings'][0][0])) {
            $submenu['aacps-settings'][0][0] = __('Settings', 'jmdl-xtend-suite-for-amelia');
        }
    }

    /**
     * Keep the JMDL image icon aligned to WordPress native menu dimensions.
     */
    public function output_jmdl_menu_icon_styles() {
        echo '<style id="aacps-jmdl-menu-icon-layout">' .
            '#adminmenu #toplevel_page_jmdl>a.menu-top>.wp-menu-image,' .
            '#adminmenu #toplevel_page_aacps-settings>a.menu-top>.wp-menu-image{' .
                'width:36px!important;height:34px!important;display:flex!important;' .
                'align-items:center!important;justify-content:center!important;' .
                'overflow:hidden!important;box-sizing:border-box!important;text-align:center!important;' .
            '}' .
            '#adminmenu #toplevel_page_jmdl>a.menu-top>.wp-menu-image img,' .
            '#adminmenu #toplevel_page_aacps-settings>a.menu-top>.wp-menu-image img{' .
                'display:block!important;position:static!important;' .
                'width:20px!important;height:20px!important;min-width:20px!important;min-height:20px!important;' .
                'max-width:20px!important;max-height:20px!important;padding:0!important;margin:0!important;' .
                'object-fit:contain!important;opacity:1!important;filter:none!important;transform:none!important;' .
            '}' .
            '#adminmenu #toplevel_page_jmdl>a.menu-top>.wp-menu-image:before,' .
            '#adminmenu #toplevel_page_aacps-settings>a.menu-top>.wp-menu-image:before{' .
                'display:none!important;content:none!important;' .
            '}' .
        '</style>';
    }

    /**
     * Group active top-level JMDL plugins under one shared JMDL parent.
     *
     * Each JMDL plugin can continue registering its own normal top-level menu.
     * When this plugin sees two or more active top-level menu entries whose
     * visible title begins with "JMDL", it adds a shared JMDL parent and mirrors
     * those entries as submenus. The original top-level entries remain
     * registered (so their existing callbacks/hooks keep working) but are
     * hidden from the rendered sidebar with admin CSS.
     *
     * With only one active JMDL plugin, nothing is grouped and that plugin keeps
     * its normal standalone top-level menu.
     */
    public function group_jmdl_admin_menus() {
        global $menu, $submenu;

        if (!is_array($menu)) {
            return;
        }

        $items = array();
        $parents = array();

        foreach ($menu as $menu_key => $entry) {
            if (!is_array($entry) || !isset($entry[0], $entry[1], $entry[2])) {
                continue;
            }

            $title = trim(wp_strip_all_tags((string) $entry[0]));
            $slug = (string) $entry[2];

            // Another JMDL plugin may already own the shared parent. Reuse it
            // instead of registering a second top-level menu with the same
            // visible name.
            if (strcasecmp($title, 'JMDL') === 0) {
                $parents[] = array(
                    'menu_key' => $menu_key,
                    'title' => $title,
                    'capability' => (string) $entry[1],
                    'slug' => $slug,
                );
                continue;
            }

            if (stripos($title, 'JMDL ') !== 0) {
                continue;
            }

            $items[$slug] = array(
                'title' => $title,
                'capability' => (string) $entry[1],
                'slug' => $slug,
            );
        }

        $parent_exists = !empty($parents);

        // If more than one plugin has already registered a visible JMDL parent,
        // keep the first one as canonical and merge/remove duplicate parents.
        // This makes the shared menu resilient to plugin load order.
        if ($parent_exists) {
            $canonical = array_shift($parents);
            $this->jmdl_parent_slug = (string) $canonical['slug'];

            if (!isset($submenu[$this->jmdl_parent_slug]) || !is_array($submenu[$this->jmdl_parent_slug])) {
                $submenu[$this->jmdl_parent_slug] = array();
            }

            foreach ($parents as $duplicate) {
                $duplicate_slug = (string) $duplicate['slug'];

                if ($duplicate_slug !== $this->jmdl_parent_slug && isset($submenu[$duplicate_slug]) && is_array($submenu[$duplicate_slug])) {
                    foreach ($submenu[$duplicate_slug] as $child) {
                        if (!is_array($child) || !isset($child[0], $child[1], $child[2])) {
                            continue;
                        }
                        $child_slug = (string) $child[2];
                        $already_present = false;
                        foreach ($submenu[$this->jmdl_parent_slug] as $existing_child) {
                            if (is_array($existing_child) && isset($existing_child[2]) && (string) $existing_child[2] === $child_slug) {
                                $already_present = true;
                                break;
                            }
                        }
                        if (!$already_present) {
                            $submenu[$this->jmdl_parent_slug][] = $child;
                        }
                    }
                    unset($submenu[$duplicate_slug]);
                }

                if (isset($menu[$duplicate['menu_key']])) {
                    unset($menu[$duplicate['menu_key']]);
                }
            }
        }

        // If another JMDL plugin already created the shared parent, join it even
        // when Xtend Suite is the only remaining standalone JMDL top-level item.
        // Otherwise create a shared parent only when at least two JMDL plugins
        // are present, preserving the standalone-menu behavior for one plugin.
        if (!$parent_exists && count($items) < 2) {
            $this->jmdl_grouped_menu_items = array();
            $this->jmdl_hidden_top_level_slugs = array();
            return;
        }

        uasort($items, static function ($a, $b) {
            return strnatcasecmp($a['title'], $b['title']);
        });

        $can_access_any = false;
        foreach ($items as $item) {
            if (current_user_can($item['capability'])) {
                $can_access_any = true;
                break;
            }
        }

        if (!$can_access_any && !$parent_exists) {
            return;
        }

        if (!$parent_exists) {
            $this->jmdl_parent_slug = 'jmdl';
            add_menu_page(
                __('JMDL', 'jmdl-xtend-suite-for-amelia'),
                __('JMDL', 'jmdl-xtend-suite-for-amelia'),
                'read',
                $this->jmdl_parent_slug,
                array($this, 'render_jmdl_hub'),
                $this->jmdl_brand_icon_url(),
                66
            );
        }

        if (!isset($submenu[$this->jmdl_parent_slug]) || !is_array($submenu[$this->jmdl_parent_slug])) {
            $submenu[$this->jmdl_parent_slug] = array();
        }

        // Preserve the existing parent's submenu entries and add only missing
        // JMDL plugin pages. Never overwrite another plugin's submenu array.
        foreach ($items as $item) {
            if (!current_user_can($item['capability'])) {
                continue;
            }

            $already_present = false;
            foreach ($submenu[$this->jmdl_parent_slug] as $existing_child) {
                if (is_array($existing_child) && isset($existing_child[2]) && (string) $existing_child[2] === $item['slug']) {
                    $already_present = true;
                    break;
                }
            }

            if (!$already_present) {
                $submenu[$this->jmdl_parent_slug][] = array(
                    $item['title'],
                    $item['capability'],
                    $item['slug'],
                );
            }
        }

        $this->jmdl_grouped_menu_items = array_values($items);
        $this->jmdl_hidden_top_level_slugs = array_keys($items);
    }

    /**
     * Keep the original top-level JMDL pages registered so their callbacks use
     * the same WordPress hook names, but hide those duplicate sidebar entries
     * whenever the shared JMDL parent is active.
     */
    public function hide_grouped_jmdl_top_level_menus() {
        if (empty($this->jmdl_hidden_top_level_slugs)) {
            return;
        }

        $selectors = array();
        foreach ($this->jmdl_hidden_top_level_slugs as $slug) {
            $selectors[] = '#' . sanitize_html_class('toplevel_page_' . $slug);
        }
        if (empty($selectors)) {
            return;
        }
        echo '<style id="jmdl-shared-admin-menu">' . esc_html(implode(',', $selectors)) . '{display:none!important;}</style>';
    }

    /**
     * Highlight the shared JMDL parent when a grouped plugin page is open.
     *
     * @param string $parent_file Current WordPress parent file.
     * @return string
     */
    public function jmdl_parent_file($parent_file) {
        if ($this->is_current_grouped_jmdl_page()) {
            return $this->jmdl_parent_slug;
        }
        return $parent_file;
    }

    /**
     * Highlight the matching JMDL child inside the shared parent.
     *
     * @param string|null $submenu_file Current submenu file.
     * @return string|null
     */
    public function jmdl_submenu_file($submenu_file) {
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only navigation or display filter; no state change.
        $page = (isset($_GET['page']) && is_string($_GET['page'])) ? sanitize_key(wp_unslash($_GET['page'])) : '';
        if ($page !== '' && in_array($page, $this->jmdl_hidden_top_level_slugs, true)) {
            return $page;
        }
        if ($page !== '' && strpos($page, 'aacps-settings-') === 0 && in_array('aacps-settings', $this->jmdl_hidden_top_level_slugs, true)) {
            return 'aacps-settings';
        }
        return $submenu_file;
    }

    /**
     * @return bool
     */
    private function is_current_grouped_jmdl_page() {
        if (empty($this->jmdl_hidden_top_level_slugs)) {
            return false;
        }
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only navigation or display filter; no state change.
        $page = (isset($_GET['page']) && is_string($_GET['page'])) ? sanitize_key(wp_unslash($_GET['page'])) : '';
        if ($page !== '' && in_array($page, $this->jmdl_hidden_top_level_slugs, true)) {
            return true;
        }
        return $page !== '' && strpos($page, 'aacps-settings-') === 0 && in_array('aacps-settings', $this->jmdl_hidden_top_level_slugs, true);
    }

    /**
     * Simple landing page shown only when multiple active JMDL plugins are
     * grouped together and the user clicks the parent JMDL menu itself.
     */
    public function render_jmdl_hub() {
        if (!current_user_can('read')) {
            wp_die(esc_html__('You do not have permission to access this page.', 'jmdl-xtend-suite-for-amelia'));
        }
        ?>
        <div class="wrap aacps-wrap">
            <div class="aacps-brand-header">
                <div class="aacps-brand-title-row">
                    <img class="aacps-brand-title-logo" src="<?php echo esc_url($this->jmdl_title_logo_url()); ?>" alt="<?php esc_attr_e('JMDL Plugins', 'jmdl-xtend-suite-for-amelia'); ?>">
                    <h1 class="aacps-brand-title"><?php esc_html_e('Installed JMDL Plugins', 'jmdl-xtend-suite-for-amelia'); ?></h1>
                </div>
                <p class="aacps-brand-subtitle"><?php esc_html_e('Open an installed JMDL plugin from the shared WordPress admin menu.', 'jmdl-xtend-suite-for-amelia'); ?></p>
            </div>
            <div class="aacps-jmdl-hub-grid">
                <?php foreach ($this->jmdl_grouped_menu_items as $item) : ?>
                    <?php if (!current_user_can($item['capability'])) { continue; } ?>
                    <a class="aacps-jmdl-hub-card" href="<?php echo esc_url(admin_url('admin.php?page=' . rawurlencode($item['slug']))); ?>">
                        <strong><?php echo esc_html($item['title']); ?></strong>
                        <span><?php esc_html_e('Open plugin settings', 'jmdl-xtend-suite-for-amelia'); ?></span>
                    </a>
                <?php endforeach; ?>
            </div>
        </div>
        <?php
    }

    public function plugin_action_links($links) {
        $url = admin_url('admin.php?page=aacps-settings');
        array_unshift($links, '<a href="' . esc_url($url) . '">' . esc_html__('Settings', 'jmdl-xtend-suite-for-amelia') . '</a>');
        return $links;
    }

    /**
     * Mark Amelia's Bookings screen before its Vue table is painted.
     *
     * CSS uses this server-rendered body class to keep the native Created On
     * value hidden until the display-only timezone correction has been
     * resolved. This prevents Amelia's one-day-ahead date from flashing during
     * a hard refresh while the AJAX timestamp lookup is still in flight.
     *
     * @param string $classes Existing WordPress admin body classes.
     * @return string
     */
    public function admin_body_class($classes) {
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only navigation or display filter; no state change.
        $page = (isset($_GET['page']) && is_string($_GET['page'])) ? sanitize_key(wp_unslash($_GET['page'])) : '';

        if ($page === 'aacps-settings' || $page === 'aacps-settings-fallback' || strpos($page, 'aacps-settings-') === 0) {
            $classes = trim($classes . ' aacps-jmdl-active-plugin');
        }

        if ($page !== 'wpamelia-bookings') {
            return $classes;
        }

        $settings = AACPS_Plugin::get_settings();
        if (empty($settings['booking_created_time_enabled']) || !AACPS_Plugin::current_user_can_access_amelia()) {
            return $classes;
        }

        return trim($classes . ' aacps-booking-created-time-enabled');
    }

    public function enqueue_assets($hook_suffix) {
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only navigation or display filter; no state change.
        $page = (isset($_GET['page']) && is_string($_GET['page'])) ? sanitize_key(wp_unslash($_GET['page'])) : '';
        $is_settings = $page === 'aacps-settings' || $page === 'aacps-settings-fallback' || strpos($page, 'aacps-settings-') === 0;
        $settings_tab = $this->tab_from_page_slug($page);
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only navigation or display filter; no state change.
        if ((isset($_GET['tab']) && is_string($_GET['tab']))) {
            // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only tab selection; scalar checked by enclosing condition.
            $requested_tab = sanitize_key(wp_unslash($_GET['tab']));
            if (array_key_exists($requested_tab, $this->admin_navigation_tabs())) {
                $settings_tab = $requested_tab;
            }
        }
        $is_amelia = AACPS_Plugin::is_amelia_admin_request();
        $settings = AACPS_Plugin::get_settings();

        if ($is_settings || $is_amelia) {
            wp_enqueue_style('aacps-admin', AACPS_URL . 'assets/admin.css', array(), AACPS_VERSION);
        }

        if ($is_settings) {
            // Safety enhancement: destructive/apply buttons remain disabled until
            // their exact confirmation phrase is present. Server-side validation
            // remains authoritative if JavaScript is bypassed.
            wp_enqueue_script('aacps-confirm-phrase', AACPS_URL . 'assets/confirm-phrase.js', array(), AACPS_VERSION, true);
        }

        if ($is_settings && $settings_tab === 'shared-extras') {
            wp_enqueue_script('aacps-shared-extras-admin', AACPS_URL . 'assets/shared-extras-admin.js', array(), AACPS_VERSION, true);
        }

        if ($is_settings && $settings_tab === 'maintenance') {
            wp_enqueue_style('aacps-maintenance', AACPS_URL . 'assets/maintenance.css', array(), AACPS_VERSION);
            wp_enqueue_script('aacps-maintenance', AACPS_URL . 'assets/maintenance.js', array(), AACPS_VERSION, true);
        }

        if ($is_amelia && !$is_settings) {
            if ($page === 'wpamelia-bookings' && !empty($settings['booking_created_time_enabled']) && AACPS_Plugin::current_user_can_access_amelia()) {
                wp_enqueue_script('aacps-booking-created-time', AACPS_URL . 'assets/booking-created-time.js', array(), AACPS_VERSION, true);
                wp_localize_script('aacps-booking-created-time', 'AACPS_BOOKING_CREATED_TIME', array(
                    'enabled' => true,
                    'version' => AACPS_VERSION,
                    'ajaxUrl' => admin_url('admin-ajax.php'),
                    'nonce' => wp_create_nonce('aacps_booking_created_time'),
                    'filterNonce' => wp_create_nonce('aacps_booking_created_filter'),
                    'filterLabel' => __('Created On', 'jmdl-xtend-suite-for-amelia'),
                    'filterDisplayLabel' => __('Created on:', 'jmdl-xtend-suite-for-amelia'),
                    'filterFrom' => __('Start date', 'jmdl-xtend-suite-for-amelia'),
                    'filterTo' => __('End date', 'jmdl-xtend-suite-for-amelia'),
                    'filterApply' => __('Apply', 'jmdl-xtend-suite-for-amelia'),
                    'filterClear' => __('Clear', 'jmdl-xtend-suite-for-amelia'),
                    'filterLoading' => __('Filtering…', 'jmdl-xtend-suite-for-amelia'),
                    'filterMatches' => __('matches', 'jmdl-xtend-suite-for-amelia'),
                    'filterOnPage' => __('shown on this page', 'jmdl-xtend-suite-for-amelia'),
                    'filterLocating' => __('locating matching page…', 'jmdl-xtend-suite-for-amelia'),
                    'filterError' => __('Created On filter could not be loaded.', 'jmdl-xtend-suite-for-amelia'),
                ));
            }

            // Display-only enhancement: load for every authenticated WordPress
            // admin user who can reach an Amelia page. It does not depend on
            // Amelia write capabilities, Production Safety Lock, or Test mode.
            if (!empty($settings['admin_modal_html_enabled'])) {
                wp_enqueue_script('aacps-appointment-modal-html', AACPS_URL . 'assets/appointment-modal-html.js', array(), AACPS_VERSION, true);
                wp_localize_script('aacps-appointment-modal-html', 'AACPS_MODAL_HTML', array(
                    'enabled' => true,
                    'version' => AACPS_VERSION,
                ));
            }

            if (!empty($settings['resend_pending_enabled']) && $this->can_manage_amelia_status() && $this->amelia_resend_supported()) {
                wp_enqueue_script('aacps-resend-pending', AACPS_URL . 'assets/resend-pending.js', array(), AACPS_VERSION, true);
                wp_localize_script('aacps-resend-pending', 'AACPS_RESEND_PENDING', array(
                    'enabled' => true,
                    'version' => AACPS_VERSION,
                    'ajaxUrl' => admin_url('admin-ajax.php'),
                    'workflowNonce' => wp_create_nonce('aacps_pending_resend'),
                    'ameliaNonce' => wp_create_nonce('ajax-nonce'),
                    'label' => __('Resend Pending Email', 'jmdl-xtend-suite-for-amelia'),
                    'sendingLabel' => __('Sending…', 'jmdl-xtend-suite-for-amelia'),
                    'confirm' => __('Resend Amelia\'s enabled Customer Appointment Pending email for this booking? This sends through Amelia\'s own email service and does not change booking or payment status.', 'jmdl-xtend-suite-for-amelia'),
                    'success' => __('Pending email resent through Amelia and recorded in Email Logs.', 'jmdl-xtend-suite-for-amelia'),
                    'notLogged' => __('Amelia did not generate a new Pending email. Check that the Customer Appointment Pending notification is enabled and applicable to this booking.', 'jmdl-xtend-suite-for-amelia'),
                    'loggingDisabled' => __('Pending email was submitted through Amelia. Email Logs are disabled, so Xtend Suite could not confirm the new log entry here.', 'jmdl-xtend-suite-for-amelia'),
                    'notPending' => __('This appointment is no longer Pending, so no email was resent.', 'jmdl-xtend-suite-for-amelia'),
                    'failed' => __('The Pending email resend request failed.', 'jmdl-xtend-suite-for-amelia'),
                ));
            }

            $writes_allowed = !empty($settings['enabled']) && empty($settings['production_lock']) && empty($settings['test_mode']);
            $warning_enabled = $writes_allowed && !empty($settings['approved_to_paid_enabled']) && !empty($settings['show_approval_warning']);
            $refresh_enabled = $writes_allowed && (!empty($settings['approved_to_paid_enabled']) || !empty($settings['paid_to_approved_enabled']));

            if ($warning_enabled || $refresh_enabled) {
                wp_enqueue_script('aacps-admin-warning', AACPS_URL . 'assets/admin-warning.js', array(), AACPS_VERSION, true);
                wp_localize_script('aacps-admin-warning', 'AACPS_ADMIN', array(
                    'warningEnabled' => $warning_enabled,
                    'autoRefresh' => $refresh_enabled,
                    'useOfficialApprovalWorkflow' => !empty($settings['paid_to_approved_enabled']),
                    'ajaxUrl' => admin_url('admin-ajax.php'),
                    'workflowNonce' => wp_create_nonce('aacps_admin_workflow'),
                    'ameliaNonce' => wp_create_nonce('ajax-nonce'),
                    'message' => __('Approving this booking will also mark its Amelia Finance payment as Paid and synchronize the paid amount to the full booking total. Continue?', 'jmdl-xtend-suite-for-amelia'),
                ));
            }
        }
    }

    /**
     * Return display-only Created On times for appointment rows currently shown
     * in Amelia Bookings. Only appointment IDs and timestamps are returned.
     */
    /**
     * Return appointment IDs for the Created On date-range filter shown on
     * Amelia's Bookings screen. Input dates are site-local calendar dates while
     * Amelia stores customer_bookings.created in UTC, so the boundaries are
     * converted before querying. This endpoint is read-only.
     */
    public function get_booking_created_filter_ids() {
        check_ajax_referer('aacps_booking_created_filter', 'nonce');

        $settings = AACPS_Plugin::get_settings();
        if (empty($settings['booking_created_time_enabled'])) {
            wp_send_json_error(array('message' => __('Booking Created On enhancement is disabled.', 'jmdl-xtend-suite-for-amelia')), 403);
        }

        if (!AACPS_Plugin::current_user_can_access_amelia()) {
            wp_send_json_error(array('message' => __('You are not allowed to filter Amelia bookings.', 'jmdl-xtend-suite-for-amelia')), 403);
        }

        $from = isset($_POST['from']) ? sanitize_text_field(wp_unslash($_POST['from'])) : '';
        $to = isset($_POST['to']) ? sanitize_text_field(wp_unslash($_POST['to'])) : '';

        $date_pattern = '/^\d{4}-\d{2}-\d{2}$/';
        if ($from !== '' && !preg_match($date_pattern, $from)) {
            wp_send_json_error(array('message' => __('Invalid Created On start date.', 'jmdl-xtend-suite-for-amelia')), 400);
        }
        if ($to !== '' && !preg_match($date_pattern, $to)) {
            wp_send_json_error(array('message' => __('Invalid Created On end date.', 'jmdl-xtend-suite-for-amelia')), 400);
        }
        if ($from === '' && $to === '') {
            wp_send_json_success(array(
                'ids' => array(),
                'total' => 0,
                'truncated' => false,
            ));
        }

        try {
            $site_tz = wp_timezone();
            $utc = new \DateTimeZone('UTC');
            $from_utc = '';
            $to_utc = '';

            if ($from !== '') {
                $start = \DateTimeImmutable::createFromFormat('!Y-m-d H:i:s', $from . ' 00:00:00', $site_tz);
                if (!$start) {
                    throw new \RuntimeException('Invalid from date');
                }
                $from_utc = $start->setTimezone($utc)->format('Y-m-d H:i:s');
            }

            if ($to !== '') {
                $end = \DateTimeImmutable::createFromFormat('!Y-m-d H:i:s', $to . ' 23:59:59', $site_tz);
                if (!$end) {
                    throw new \RuntimeException('Invalid to date');
                }
                $to_utc = $end->setTimezone($utc)->format('Y-m-d H:i:s');
            }

            if ($from_utc !== '' && $to_utc !== '' && strcmp($from_utc, $to_utc) > 0) {
                wp_send_json_error(array('message' => __('Created On start date must be before or equal to the end date.', 'jmdl-xtend-suite-for-amelia')), 400);
            }

            $result = $this->db->get_appointment_ids_by_created_range($from_utc, $to_utc, 20000);
            wp_send_json_success(array(
                'ids' => array_map('absint', $result['ids']),
                'total' => absint($result['total']),
                'truncated' => !empty($result['truncated']),
            ));
        } catch (\Throwable $e) {
            wp_send_json_error(array('message' => __('Created On filter could not be prepared.', 'jmdl-xtend-suite-for-amelia')), 500);
        }
    }

    public function get_booking_created_times() {
        check_ajax_referer('aacps_booking_created_time', 'nonce');

        $settings = AACPS_Plugin::get_settings();
        if (empty($settings['booking_created_time_enabled'])) {
            wp_send_json_error(array('message' => __('Booking timestamp display is disabled.', 'jmdl-xtend-suite-for-amelia')), 403);
        }

        if (!AACPS_Plugin::current_user_can_access_amelia()) {
            wp_send_json_error(array('message' => __('You are not allowed to view Amelia booking timestamps.', 'jmdl-xtend-suite-for-amelia')), 403);
        }

        $ids = isset($_POST['appointment_ids']) && is_array($_POST['appointment_ids'])
            ? array_values(array_unique(array_filter(array_map('absint', wp_unslash($_POST['appointment_ids'])))))
            : array();

        if (empty($ids)) {
            wp_send_json_success(array('times' => array()));
        }

        $ids = array_slice($ids, 0, 200);
        $created = $this->db->get_booking_created_times($ids);
        $times = array();

        foreach ($created as $appointment_id => $created_at) {
            // Amelia 9.7 stores customer_bookings.created in UTC. Its own
            // CustomerBookingRepository converts the local booking timestamp to
            // UTC before INSERT and converts it back when hydrating bookings.
            // Mirror that behavior here, then format in the WordPress site
            // timezone so a Philippines site (UTC+8) does not show an 8-hour
            // earlier booking-created time.
            $utc = new \DateTimeZone('UTC');
            $date_time = \DateTimeImmutable::createFromFormat('!Y-m-d H:i:s', $created_at, $utc);
            if (!$date_time) {
                continue;
            }

            $date_time = $date_time->setTimezone(wp_timezone());
            $timestamp = $date_time->getTimestamp();
            $times[(string) absint($appointment_id)] = array(
                // Return the local date as well as the time. Amelia's Bookings
                // table can display the UTC-derived Created On date one day
                // ahead on positive-offset sites. The Xtend display replaces
                // that visual date with the same UTC->site-timezone value used
                // for the appended time, without changing Amelia data.
                'date' => wp_date('F j, Y', $timestamp, wp_timezone()),
                'time' => wp_date('g:i A', $timestamp, wp_timezone()),
                'full' => wp_date('F j, Y | g:i A', $timestamp, wp_timezone()),
            );
        }

        wp_send_json_success(array('times' => $times));
    }

    /**
     * Return Finance-paid appointments waiting to be approved through Amelia's
     * own status endpoint. Calling the native endpoint is what triggers Amelia's
     * Appointment Approved notification and other post-booking actions.
     */
    public function get_pending_approvals() {
        check_ajax_referer('aacps_admin_workflow', 'nonce');

        if (!is_user_logged_in() || (!current_user_can('manage_options') && !current_user_can('amelia_write_status_appointments'))) {
            wp_send_json_error(array('message' => __('You are not allowed to approve Amelia appointments.', 'jmdl-xtend-suite-for-amelia')), 403);
        }

        $approvals = $this->sync->pop_official_approvals(get_current_user_id());
        wp_send_json_success(array('approvals' => $approvals));
    }


    /**
     * Re-read a Finance payment after Amelia's save request has completed, then
     * prepare its pending appointment for approval through Amelia's native status
     * endpoint. This avoids the Amelia 9.7 timing gap where the payment hook can
     * receive stale data and WP-Cron approves the row later without notifications.
     */
    public function prepare_payment_approval() {
        check_ajax_referer('aacps_admin_workflow', 'nonce');

        if (!$this->can_manage_amelia_status()) {
            wp_send_json_error(array('message' => __('You are not allowed to approve Amelia appointments.', 'jmdl-xtend-suite-for-amelia')), 403);
        }

        $payment_id = isset($_POST['payment_id']) ? absint(wp_unslash($_POST['payment_id'])) : 0;
        if (!$payment_id) {
            wp_send_json_error(array('message' => __('Missing Finance payment ID.', 'jmdl-xtend-suite-for-amelia')), 400);
        }

        $payment = $this->db->get_payment($payment_id);
        if (!$payment) {
            wp_send_json_error(array('message' => __('Finance payment was not found.', 'jmdl-xtend-suite-for-amelia')), 404);
        }

        $status = '';
        foreach ($payment as $key => $value) {
            if (strtolower((string) $key) === 'status') {
                $status = strtolower(trim((string) $value));
                break;
            }
        }

        if ($status !== 'paid') {
            wp_send_json_success(array(
                'approvals' => array(),
                'paymentStatus' => $status,
                'retry' => true,
            ));
        }

        $this->sync->sync_payment_to_approved($payment, 'payment_confirmed_ajax');
        $approvals = $this->sync->pop_official_approvals(get_current_user_id());

        wp_send_json_success(array(
            'approvals' => $approvals,
            'paymentStatus' => $status,
            'retry' => false,
        ));
    }


    /**
     * Validate and resolve a manual Pending-email resend before Xtend Suite
     * calls Amelia 9.7–9.9's email notification service directly. No appointment
     * or payment status is changed by this workflow.
     */
    public function prepare_pending_resend() {
        check_ajax_referer('aacps_pending_resend', 'nonce');

        $settings = AACPS_Plugin::get_settings();
        if (empty($settings['resend_pending_enabled'])) {
            wp_send_json_error(array('message' => __('Pending email resend is disabled in Xtend Suite settings.', 'jmdl-xtend-suite-for-amelia')), 403);
        }
        if (!$this->amelia_resend_supported()) {
            wp_send_json_error(array('message' => __('Resend Pending Email is validated for Amelia 9.7.x, 9.8.x, and 9.9.x because it uses Amelia internal notification services. Revalidate Xtend Suite before using this action after a later Amelia upgrade.', 'jmdl-xtend-suite-for-amelia')), 409);
        }
        if (!$this->can_manage_amelia_status()) {
            wp_send_json_error(array('message' => __('You are not allowed to resend Amelia appointment notifications.', 'jmdl-xtend-suite-for-amelia')), 403);
        }

        $requested_id = isset($_POST['appointment_id']) ? absint(wp_unslash($_POST['appointment_id'])) : 0;
        if (!$requested_id) {
            wp_send_json_error(array('message' => __('Missing appointment ID.', 'jmdl-xtend-suite-for-amelia')), 400);
        }

        // Amelia's Appointment Details drawer can be customized by other
        // extensions, so the visible "ID" is not always amelia_appointments.id.
        // Build several read-only candidate paths, then require one unique
        // Pending appointment before any native Amelia request is allowed.
        $candidates = array();
        $context_candidate_ids = array();
        $attempts = array();

        $date_text = isset($_POST['date_text']) ? sanitize_text_field(wp_unslash($_POST['date_text'])) : '';
        $start_time = isset($_POST['start_time']) ? sanitize_text_field(wp_unslash($_POST['start_time'])) : '';
        $customer_email = isset($_POST['customer_email']) ? sanitize_email(wp_unslash($_POST['customer_email'])) : '';
        $service_name = isset($_POST['service_name']) ? sanitize_text_field(wp_unslash($_POST['service_name'])) : '';
        $native_resolved_id = isset($_POST['resolved_appointment_id']) ? absint(wp_unslash($_POST['resolved_appointment_id'])) : 0;

        // Prefer the exact appointment ID returned by Amelia's own logged-in
        // appointment-list endpoint when the browser could resolve one unique
        // Pending appointment from the open drawer. The server still validates
        // the record against Amelia's tables and Pending state before allowing
        // any notification request.
        if ($native_resolved_id) {
            $attempts[] = 'amelia_native_list';
            $this->add_resend_candidate($candidates, $native_resolved_id, 'amelia_native_list');
        }

        $booking_start = $this->parse_resend_booking_start($date_text, $start_time);
        if ($booking_start !== '') {
            $attempts[] = 'drawer_context';
            $context_rows = $this->db->find_appointments_by_context($booking_start, $customer_email, $service_name, 20);

            // If a theme/Amelia markup variation causes the service-title parser
            // to pick a non-service heading, retry with the stronger date/time +
            // customer-email pair before broadening any further.
            if (empty($context_rows) && $customer_email !== '' && $service_name !== '') {
                $context_rows = $this->db->find_appointments_by_context($booking_start, $customer_email, '', 20);
                $attempts[] = 'drawer_context_without_service';
            }
            if (empty($context_rows) && $service_name !== '') {
                $context_rows = $this->db->find_appointments_by_context($booking_start, '', $service_name, 20);
                $attempts[] = 'drawer_context_without_email';
            }
            if (empty($context_rows)) {
                $context_rows = $this->db->find_appointments_by_context($booking_start, '', '', 20);
                $attempts[] = 'drawer_context_time_only';
            }

            foreach ($context_rows as $row) {
                $candidate_id = absint($this->row_value($row, array('id'), 0));
                if ($candidate_id) {
                    $this->add_resend_candidate($candidates, $candidate_id, 'drawer_context');
                    $context_candidate_ids[] = $candidate_id;
                }
            }
        }

        // If the exact local datetime did not resolve, retry inside a narrow
        // timezone-tolerant window. We only use this fallback when customer or
        // service context is available, and the final resolver still requires
        // one unique Pending appointment before proceeding.
        if ($booking_start !== '' && empty($context_candidate_ids) && ($customer_email !== '' || $service_name !== '')) {
            $attempts[] = 'drawer_context_timezone_window';
            $near_rows = $this->db->find_appointments_near_context($booking_start, $customer_email, $service_name, 18, 50);

            if (empty($near_rows) && $customer_email !== '' && $service_name !== '') {
                $near_rows = $this->db->find_appointments_near_context($booking_start, $customer_email, '', 18, 50);
                $attempts[] = 'drawer_context_timezone_window_without_service';
            }

            foreach ($near_rows as $row) {
                $candidate_id = absint($this->row_value($row, array('id'), 0));
                if ($candidate_id) {
                    $this->add_resend_candidate($candidates, $candidate_id, 'drawer_context_timezone_window');
                    $context_candidate_ids[] = $candidate_id;
                }
            }
        }

        // Email Logs preserve both the human-facing Reference # and Amelia's
        // internal IDs. This is the safest bridge when a custom reference plugin
        // has replaced the ID displayed in Amelia admin.
        $attempts[] = 'email_log_reference';
        foreach ($this->db->get_email_log_context_by_reference((string) $requested_id, 25) as $log_row) {
            $candidate_id = absint($this->row_value($log_row, array('appointment_id'), 0));
            if (!$candidate_id) {
                $booking_id = absint($this->row_value($log_row, array('customer_booking_id'), 0));
                $candidate_id = $booking_id ? $this->appointment_id_from_booking($booking_id) : 0;
            }
            if ($candidate_id) {
                $this->add_resend_candidate($candidates, $candidate_id, 'email_log_reference');
            }
        }

        $attempts[] = 'appointment_id';
        if ($this->db->get_appointment($requested_id)) {
            $this->add_resend_candidate($candidates, $requested_id, 'appointment_id');
        }

        $attempts[] = 'customer_booking_id';
        $booking_candidate = $this->appointment_id_from_booking($requested_id);
        if ($booking_candidate) {
            $this->add_resend_candidate($candidates, $booking_candidate, 'customer_booking_id');
        }

        $attempts[] = 'payment_id';
        $payment = $this->db->get_payment($requested_id);
        if (is_array($payment)) {
            $payment_booking_id = absint($this->row_value($payment, array('customerBookingId', 'customer_booking_id'), 0));
            $payment_appointment_id = $payment_booking_id ? $this->appointment_id_from_booking($payment_booking_id) : 0;
            if ($payment_appointment_id) {
                $this->add_resend_candidate($candidates, $payment_appointment_id, 'payment_id');
            }
        }

        // Activity Logs may also contain the custom Reference # together with
        // internal IDs after an administrator has touched the booking.
        $attempts[] = 'activity_log_reference';
        foreach ($this->db->get_audit_logs(50, '', '', (string) $requested_id, '') as $audit_row) {
            $stored_reference = trim((string) $this->row_value($audit_row, array('reference_number'), ''));
            if ($stored_reference !== (string) $requested_id) {
                continue;
            }
            $candidate_id = absint($this->row_value($audit_row, array('appointment_id'), 0));
            if (!$candidate_id) {
                $audit_booking_id = absint($this->row_value($audit_row, array('customer_booking_id'), 0));
                $candidate_id = $audit_booking_id ? $this->appointment_id_from_booking($audit_booking_id) : 0;
            }
            if ($candidate_id) {
                $this->add_resend_candidate($candidates, $candidate_id, 'activity_log_reference');
            }
        }

        // Keep only candidates that still exist and are actually Pending. A
        // resend is blocked rather than guessed when multiple Pending records
        // remain possible.
        $pending_candidates = array();
        foreach ($candidates as $candidate_id => $sources) {
            $state = $this->pending_resend_state(absint($candidate_id));
            if ($state !== null) {
                $pending_candidates[absint($candidate_id)] = array(
                    'sources' => $sources,
                    'state' => $state,
                );
            }
        }

        $appointment_id = 0;
        $resolved_from = '';

        $context_pending = array_values(array_unique(array_filter(array_map('absint', $context_candidate_ids), function ($id) use ($pending_candidates) {
            return isset($pending_candidates[$id]);
        })));
        if (count($context_pending) === 1) {
            $appointment_id = absint($context_pending[0]);
            $resolved_from = 'drawer_context';
        }

        if (!$appointment_id && count($pending_candidates) === 1) {
            $appointment_id = absint(array_key_first($pending_candidates));
            $sources = $pending_candidates[$appointment_id]['sources'];
            $resolved_from = !empty($sources) ? implode('+', array_values(array_unique($sources))) : 'resolved';
        }

        if (!$appointment_id) {
            $message = empty($pending_candidates)
                ? __('The Amelia record shown in the panel could not be resolved to a Pending appointment. The resend was blocked without changing any booking data.', 'jmdl-xtend-suite-for-amelia')
                : __('More than one Pending Amelia appointment matched this displayed record. The resend was blocked for safety.', 'jmdl-xtend-suite-for-amelia');
            wp_send_json_error(array(
                'message' => $message,
                'requestedId' => $requested_id,
                'nativeResolvedId' => $native_resolved_id,
                'candidateCount' => count($pending_candidates),
                'resolutionAttempts' => array_values(array_unique($attempts)),
                'contextDetected' => array(
                    'date' => $date_text !== '',
                    'time' => $start_time !== '',
                    'email' => $customer_email !== '',
                    'service' => $service_name !== '',
                ),
            ), empty($pending_candidates) ? 404 : 409);
        }

        $state = $pending_candidates[$appointment_id]['state'];
        $pending = $state['pending'];
        $bookings = $state['bookings'];
        if (empty($pending)) {
            wp_send_json_error(array('message' => __('No Pending customer booking was found for this appointment. The resend was blocked to avoid emailing an Approved or Canceled booking.', 'jmdl-xtend-suite-for-amelia')), 409);
        }

        $booking_ids = array();
        $references = array();
        foreach ($pending as $booking) {
            $booking_id = absint($this->row_value($booking, array('id'), 0));
            if ($booking_id) {
                $booking_ids[] = $booking_id;
                $references[] = (string) $booking_id;
            }
        }

        // Record the latest Email Log ID before asking Amelia to process the
        // resend. Verification must only accept rows inserted after this point.
        // This avoids false positives on sites where WordPress and PHP/server
        // timezones differ.
        $baseline_email_log_id = $this->db->get_max_email_log_id();
        AACPS_Plugin::mark_manual_pending_resend($appointment_id, $booking_ids, $references, $baseline_email_log_id);

        wp_send_json_success(array(
            'appointmentId' => $appointment_id,
            'requestedId' => $requested_id,
            'resolvedFrom' => $resolved_from,
            'bookingIds' => array_values(array_unique($booking_ids)),
            'references' => array_values(array_unique($references)),
            'pendingCount' => count($pending),
            'startedAt' => time(),
            'baselineEmailLogId' => $baseline_email_log_id,
        ));
    }

    /**
     * Send the Customer Appointment Pending email through Amelia 9.7–9.9's own
     * notification engine without changing appointment, booking, or payment
     * status. This intentionally calls only the email notification service; it
     * does not invoke Amelia's booking-success integrations, webhooks, calendar
     * sync, Zoom/Teams, or status-update workflow.
     */
    public function execute_pending_resend() {
        check_ajax_referer('aacps_pending_resend', 'nonce');

        $settings = AACPS_Plugin::get_settings();
        if (empty($settings['resend_pending_enabled'])) {
            AACPS_Plugin::clear_manual_pending_resend();
            wp_send_json_error(array('message' => __('Pending email resend is disabled in Xtend Suite settings.', 'jmdl-xtend-suite-for-amelia')), 403);
        }
        if (!$this->amelia_resend_supported()) {
            AACPS_Plugin::clear_manual_pending_resend();
            wp_send_json_error(array('message' => __('Resend Pending Email is validated for Amelia 9.7.x, 9.8.x, and 9.9.x. Revalidate Xtend Suite before using this action after a later Amelia upgrade.', 'jmdl-xtend-suite-for-amelia')), 409);
        }
        if (!$this->can_manage_amelia_status()) {
            AACPS_Plugin::clear_manual_pending_resend();
            wp_send_json_error(array('message' => __('You are not allowed to resend Amelia appointment notifications.', 'jmdl-xtend-suite-for-amelia')), 403);
        }

        $appointment_id = isset($_POST['appointment_id']) ? absint(wp_unslash($_POST['appointment_id'])) : 0;
        $customer_email = isset($_POST['customer_email']) ? strtolower(sanitize_email(wp_unslash($_POST['customer_email']))) : '';
        $active = AACPS_Plugin::get_manual_pending_resend();

        if (!$appointment_id || empty($active['appointment_id']) || absint($active['appointment_id']) !== $appointment_id) {
            AACPS_Plugin::clear_manual_pending_resend();
            wp_send_json_error(array('message' => __('The Pending email resend session expired. Please try again.', 'jmdl-xtend-suite-for-amelia')), 409);
        }

        $state = $this->pending_resend_state($appointment_id);
        if ($state === null) {
            AACPS_Plugin::clear_manual_pending_resend();
            wp_send_json_error(array('message' => __('This appointment is no longer Pending, so no email was resent.', 'jmdl-xtend-suite-for-amelia')), 409);
        }

        if (!defined('AMELIA_PATH')) {
            AACPS_Plugin::clear_manual_pending_resend();
            wp_send_json_error(array('message' => __('Amelia is not loaded. The Pending email could not be resent.', 'jmdl-xtend-suite-for-amelia')), 500);
        }

        $container_file = rtrim((string) AMELIA_PATH, '/\\') . '/src/Infrastructure/ContainerConfig/container.php';
        if (!is_readable($container_file)) {
            AACPS_Plugin::clear_manual_pending_resend();
            wp_send_json_error(array('message' => __('Amelia notification services could not be loaded.', 'jmdl-xtend-suite-for-amelia')), 500);
        }

        try {
            /** @var \AmeliaBooking\Infrastructure\Common\Container $container */
            $container = require $container_file;

            $appointment_repo = $container->get('domain.booking.appointment.repository');
            $booking_service = $container->get('application.booking.booking.service');
            $appointment_notification_service = $container->get('application.notification.appointment.service');
            $email_notification_service = $container->get('application.emailNotification.service');

            if (!is_object($appointment_repo) || !method_exists($appointment_repo, 'getById')
                || !is_object($booking_service) || !method_exists($booking_service, 'setReservationEntities')
                || !is_object($appointment_notification_service) || !method_exists($appointment_notification_service, 'sendCustomersStatusNotifications')
                || !is_object($email_notification_service) || !method_exists($email_notification_service, 'getByNameAndType')) {
                AACPS_Plugin::clear_manual_pending_resend();
                wp_send_json_error(array('message' => __('Amelia notification services do not match the validated 9.7–9.9 interface. No email was sent.', 'jmdl-xtend-suite-for-amelia')), 500);
            }

            // Amelia 9.9's reviewed signature has seven arguments, including
            // notifyCustomers. Fail closed if a later patch changes that path.
            if (version_compare((string) AMELIA_VERSION, '9.9', '>=')
                && version_compare((string) AMELIA_VERSION, '9.10', '<')) {
                $send_method = new \ReflectionMethod($appointment_notification_service, 'sendCustomersStatusNotifications');
                if ($send_method->getNumberOfParameters() !== 7 || $send_method->getNumberOfRequiredParameters() > 7) {
                    AACPS_Plugin::clear_manual_pending_resend();
                    wp_send_json_error(array('message' => __('Amelia changed its Pending notification method. No email was sent; please revalidate this Amelia version.', 'jmdl-xtend-suite-for-amelia')), 409);
                }
            }

            $appointment = $appointment_repo->getById($appointment_id);
            $booking_service->setReservationEntities($appointment);

            // AppointmentRepository::getById preserves customer-booking IDs as
            // Collection keys, while Amelia's notification service expects the
            // booking collection to use the same sequential indexes returned by
            // Appointment::toArray(). Recreate the entity from its hydrated array
            // so booking keys are 0..n exactly like Amelia's normal command/event
            // notification workflow.
            $appointment_factory = '\\AmeliaBooking\\Domain\\Factory\\Booking\\Appointment\\AppointmentFactory';
            if (!class_exists($appointment_factory)) {
                wp_send_json_error(array('message' => __('Amelia appointment factory is unavailable.', 'jmdl-xtend-suite-for-amelia')), 500);
            }
            $appointment = $appointment_factory::create($appointment->toArray());
            $booking_service->setReservationEntities($appointment);

            $active_booking_ids = array_values(array_unique(array_filter(array_map(
                'absint',
                (array) (isset($active['booking_ids']) ? $active['booking_ids'] : array())
            ))));

            $target = $this->find_resend_booking($appointment, $customer_email, $active_booking_ids);
            if (empty($target['booking']) || empty($target['booking_id'])) {
                $message = !empty($target['message'])
                    ? (string) $target['message']
                    : __('The customer booking for this Pending email could not be identified safely.', 'jmdl-xtend-suite-for-amelia');
                wp_send_json_error(array('message' => $message), 409);
            }

            $target_booking = $target['booking'];
            $target_booking_id = absint($target['booking_id']);

            // Amelia's status-notification service sends only bookings whose
            // in-memory isChangedStatus flag is true. Toggle those entity flags
            // only in this request; nothing is written back to Amelia's tables.
            $boolean_class = '\\AmeliaBooking\\Domain\\ValueObjects\\BooleanValueObject';
            if (!class_exists($boolean_class)) {
                wp_send_json_error(array('message' => __('Amelia booking value objects are unavailable.', 'jmdl-xtend-suite-for-amelia')), 500);
            }

            foreach ($appointment->getBookings()->getItems() as $booking) {
                $booking_id = ($booking->getId() && $booking->getId()->getValue()) ? absint($booking->getId()->getValue()) : 0;
                $booking->setChangedStatus(new $boolean_class($booking_id === $target_booking_id));
            }

            // Reproduce Amelia's normal Pending-status ICS preparation without
            // firing any integration or status event. Failure to prepare an ICS
            // attachment must not block the email itself.
            $appointment_status = $appointment->getStatus() ? strtolower((string) $appointment->getStatus()->getValue()) : '';
            $target_status = $target_booking->getStatus() ? strtolower((string) $target_booking->getStatus()->getValue()) : '';
            if (in_array($appointment_status, array('pending', 'approved'), true) || in_array($target_status, array('pending', 'approved'), true)) {
                try {
                    $ics_service = $container->get('application.ics.service');
                    $ics_files = $ics_service->getIcsData('appointment', $target_booking_id, array(), true);
                    if (is_array($ics_files)) {
                        $target_booking->setIcsFiles($ics_files);
                    }
                } catch (\Throwable $ics_error) {
                    // Email-only resend remains available even when optional ICS
                    // generation fails on a particular hosting environment.
                }
            }

            // Confirm that Amelia has at least one enabled Pending customer email
            // template before invoking the service. Custom-notification filters
            // are still evaluated by Amelia below.
            $pending_notifications = $email_notification_service->getByNameAndType(
                'customer_appointment_pending',
                $email_notification_service->getType()
            );
            $has_enabled_template = false;
            foreach ($pending_notifications->getItems() as $notification) {
                if ($notification && $notification->getStatus() && strtolower((string) $notification->getStatus()->getValue()) === 'enabled') {
                    $has_enabled_template = true;
                    break;
                }
            }
            if (!$has_enabled_template) {
                wp_send_json_error(array(
                    'message' => __('Amelia\'s Customer Appointment Pending email notification is disabled. Enable it in Amelia Notifications before resending.', 'jmdl-xtend-suite-for-amelia'),
                ), 409);
            }

            // Capture Amelia's own notification-log baseline so we can tell
            // whether its mailer actually completed the send path. This is more
            // meaningful than the Xtend Suite pre-send Email Log alone when
            // Amelia uses its internal SMTP service instead of wp_mail().
            global $wpdb;
            $amelia_notification_log_table = '';
            $amelia_notification_log_baseline = 0;
            $target_customer_id = ($target_booking->getCustomerId() && $target_booking->getCustomerId()->getValue())
                ? absint($target_booking->getCustomerId()->getValue())
                : 0;
            if (isset($wpdb) && is_object($wpdb)) {
                $notification_log_table_class = '\\AmeliaBooking\\Infrastructure\\WP\\InstallActions\\DB\\Notification\\NotificationsLogTable';
                if (class_exists($notification_log_table_class)) {
                    $amelia_notification_log_table = (string) $notification_log_table_class::getTableName();
                } elseif (!empty($wpdb->prefix)) {
                    $amelia_notification_log_table = $wpdb->prefix . 'amelia_notifications_log';
                }
                if ($amelia_notification_log_table !== '') {
                    $amelia_notification_log_baseline = absint($wpdb->get_var(
                        $wpdb->prepare('SELECT COALESCE(MAX(id), 0) FROM %i', $amelia_notification_log_table)
                    ));
                }
            }

            // This is Amelia 9.7–9.9's customer status-notification path. The
            // target booking is marked changed only in memory, so Amelia selects
            // the Pending template and replaces its native placeholders while no
            // live booking/payment status is modified.
            $appointment_notification_service->sendCustomersStatusNotifications(
                $email_notification_service,
                $appointment,
                $appointment->getBookings(),
                true,
                true,
                false,
                true
            );

            $amelia_log_count = 0;
            $amelia_sent_count = 0;
            if ($amelia_notification_log_table !== '' && $target_customer_id) {
                $new_notification_logs = (array) $wpdb->get_results(
                    $wpdb->prepare(
                        'SELECT id, sent FROM %i WHERE id > %d AND appointmentId = %d AND userId = %d ORDER BY id ASC',
                        $amelia_notification_log_table,
                        $amelia_notification_log_baseline,
                        $appointment_id,
                        $target_customer_id
                    ),
                    ARRAY_A
                );
                $amelia_log_count = count($new_notification_logs);
                foreach ($new_notification_logs as $notification_log) {
                    if (isset($notification_log['sent']) && (int) $notification_log['sent'] === 1) {
                        $amelia_sent_count++;
                    }
                }

                // Amelia's internal SMTP/mail service does not emit WordPress
                // wp_mail_succeeded/wp_mail_failed hooks. Reconcile the fresh
                // Xtend Suite Email Log rows with Amelia's own sent flag so the
                // manual resend shows Sent/Failed instead of remaining Submitted.
                $xtend_log_updates = 0;
                $xtend_baseline = !empty($active['baseline_email_log_id']) ? absint($active['baseline_email_log_id']) : 0;
                foreach ($this->db->get_email_logs_after_id($xtend_baseline, 100) as $email_log_row) {
                    $log_id = !empty($email_log_row['id']) ? absint($email_log_row['id']) : 0;
                    $log_appointment_id = !empty($email_log_row['appointment_id']) ? absint($email_log_row['appointment_id']) : 0;
                    $log_booking_id = !empty($email_log_row['customer_booking_id']) ? absint($email_log_row['customer_booking_id']) : 0;
                    $log_subject = !empty($email_log_row['subject']) ? strtolower((string) $email_log_row['subject']) : '';
                    if (
                        !$log_id
                        || strpos($log_subject, 'pending') === false
                        || !(($log_appointment_id && $log_appointment_id === $appointment_id) || ($log_booking_id && $log_booking_id === $target_booking_id))
                    ) {
                        continue;
                    }
                    if ($amelia_sent_count > 0) {
                        $this->db->update_email_log_status($log_id, 'sent', '');
                    } else {
                        $this->db->update_email_log_status(
                            $log_id,
                            'failed',
                            __('Amelia SMTP/mailer did not mark this manual Pending resend as sent.', 'jmdl-xtend-suite-for-amelia')
                        );
                    }
                    $xtend_log_updates++;
                }

                if ($amelia_log_count === 0) {
                    wp_send_json_error(array(
                        'message' => __('Amelia did not create a Pending notification record. The enabled notification may not apply to this booking or service.', 'jmdl-xtend-suite-for-amelia'),
                    ), 409);
                }
                if ($amelia_sent_count === 0) {
                    wp_send_json_error(array(
                        'message' => __('Amelia created the Pending notification but its mail service did not mark it as sent. Check Amelia SMTP credentials and mail-server logs.', 'jmdl-xtend-suite-for-amelia'),
                    ), 502);
                }
            } else {
                $xtend_log_updates = 0;
            }

            wp_send_json_success(array(
                'appointmentId' => $appointment_id,
                'bookingId' => $target_booking_id,
                'recipient' => !empty($target['email']) ? sanitize_email($target['email']) : '',
                'engine' => 'amelia_9_7_through_9_9_email_notification_service',
                'ameliaNotificationLogs' => $amelia_log_count,
                'ameliaNotificationLogsSent' => $amelia_sent_count,
                'xtendEmailLogsUpdated' => $xtend_log_updates,
            ));
        } catch (\Throwable $error) {
            wp_send_json_error(array(
                'message' => sprintf(
                    /* translators: %s is a short Amelia error message. */
                    __('Amelia could not resend the Pending email: %s', 'jmdl-xtend-suite-for-amelia'),
                    sanitize_text_field($error->getMessage())
                ),
            ), 500);
        }
    }

    /**
     * Resolve exactly one customer booking from the hydrated Amelia appointment.
     * Prefer the email visible in the Appointment Details drawer, then the
     * booking IDs validated during the prepare step, and only then a single
     * eligible booking. This method is read-only.
     */
    private function find_resend_booking($appointment, $customer_email, array $active_booking_ids) {
        $customer_email = strtolower(trim((string) $customer_email));
        $eligible = array();
        $email_matches = array();
        $active_matches = array();

        foreach ($appointment->getBookings()->getItems() as $booking) {
            $booking_id = ($booking->getId() && $booking->getId()->getValue()) ? absint($booking->getId()->getValue()) : 0;
            if (!$booking_id) {
                continue;
            }

            $status = $booking->getStatus() ? strtolower((string) $booking->getStatus()->getValue()) : '';
            if ($status !== 'pending') {
                continue;
            }

            $email = '';
            $customer = $booking->getCustomer();
            if ($customer && $customer->getEmail()) {
                $email = strtolower(sanitize_email($customer->getEmail()->getValue()));
            }

            $entry = array(
                'booking' => $booking,
                'booking_id' => $booking_id,
                'email' => $email,
            );
            $eligible[$booking_id] = $entry;

            if ($customer_email !== '' && $email !== '' && $email === $customer_email) {
                $email_matches[$booking_id] = $entry;
            }
            if (!empty($active_booking_ids) && in_array($booking_id, $active_booking_ids, true)) {
                $active_matches[$booking_id] = $entry;
            }
        }

        if ($customer_email !== '' && count($email_matches) === 1) {
            return reset($email_matches);
        }

        if ($customer_email !== '' && count($email_matches) > 1) {
            $intersection = array_intersect_key($email_matches, $active_matches);
            if (count($intersection) === 1) {
                return reset($intersection);
            }
            return array('message' => __('More than one Pending booking uses this customer email. The resend was blocked to avoid emailing the wrong booking.', 'jmdl-xtend-suite-for-amelia'));
        }

        if (count($active_matches) === 1) {
            return reset($active_matches);
        }

        if (count($eligible) === 1) {
            return reset($eligible);
        }

        if ($customer_email !== '' && empty($email_matches)) {
            return array('message' => __('The customer email shown in Amelia did not match a Pending booking for this appointment.', 'jmdl-xtend-suite-for-amelia'));
        }

        return array('message' => __('More than one Pending customer booking is attached to this appointment. Open the specific customer booking before resending.', 'jmdl-xtend-suite-for-amelia'));
    }

    private function add_resend_candidate(array &$candidates, $appointment_id, $source) {
        $appointment_id = absint($appointment_id);
        if (!$appointment_id) {
            return;
        }
        if (!isset($candidates[$appointment_id])) {
            $candidates[$appointment_id] = array();
        }
        $source = sanitize_key((string) $source);
        if ($source !== '' && !in_array($source, $candidates[$appointment_id], true)) {
            $candidates[$appointment_id][] = $source;
        }
    }

    private function appointment_id_from_booking($booking_id) {
        $booking = $this->db->get_booking(absint($booking_id));
        if (!is_array($booking)) {
            return 0;
        }
        return absint($this->row_value($booking, array('appointmentId', 'appointment_id'), 0));
    }

    /**
     * Return the current Pending state for an appointment, or null when the
     * appointment is missing/not Pending. This is read-only.
     */
    private function pending_resend_state($appointment_id) {
        $appointment = $this->db->get_appointment(absint($appointment_id));
        if (!is_array($appointment)) {
            return null;
        }

        $appointment_status = strtolower((string) $this->row_value($appointment, array('status'), ''));
        $bookings = $this->db->get_bookings_for_appointment(absint($appointment_id));
        $pending = array();
        foreach ($bookings as $booking) {
            if (strtolower((string) $this->row_value($booking, array('status'), '')) === 'pending') {
                $pending[] = $booking;
            }
        }

        if ($appointment_status !== 'pending' && empty($pending)) {
            return null;
        }

        return array(
            'appointment' => $appointment,
            'appointment_status' => $appointment_status,
            'bookings' => $bookings,
            'pending' => $pending,
        );
    }

    /**
     * Convert the human-readable date/start-time shown in Amelia's drawer to
     * the local MySQL datetime stored in amelia_appointments.bookingStart.
     */
    private function parse_resend_booking_start($date_text, $start_time) {
        $date_text = trim((string) $date_text);
        $start_time = trim((string) $start_time);
        if ($date_text === '' || $start_time === '') {
            return '';
        }

        $value = $date_text . ' ' . $start_time;
        $timezone = function_exists('wp_timezone') ? wp_timezone() : new DateTimeZone('UTC');
        foreach (array('!F j, Y g:i A', '!F j, Y h:i A', '!M j, Y g:i A', '!Y-m-d H:i') as $format) {
            $date = DateTimeImmutable::createFromFormat($format, $value, $timezone);
            if ($date instanceof DateTimeImmutable) {
                return $date->format('Y-m-d H:i:s');
            }
        }
        return '';
    }

    /**
     * Verify that the email-only resend left the appointment Pending and, when
     * Email Logs are enabled, that Amelia submitted a fresh Pending email.
     */
    public function verify_pending_resend() {
        check_ajax_referer('aacps_pending_resend', 'nonce');

        if (!$this->can_manage_amelia_status()) {
            AACPS_Plugin::clear_manual_pending_resend();
            wp_send_json_error(array('message' => __('You are not allowed to verify Amelia appointment notifications.', 'jmdl-xtend-suite-for-amelia')), 403);
        }

        $appointment_id = isset($_POST['appointment_id']) ? absint(wp_unslash($_POST['appointment_id'])) : 0;
        $active = AACPS_Plugin::get_manual_pending_resend();

        if (!$appointment_id || empty($active['appointment_id']) || absint($active['appointment_id']) !== $appointment_id) {
            AACPS_Plugin::clear_manual_pending_resend();
            wp_send_json_error(array('message' => __('The Pending email resend session expired. Please try again.', 'jmdl-xtend-suite-for-amelia')), 409);
        }

        $appointment = $this->db->get_appointment($appointment_id);
        $appointment_status = $appointment ? strtolower((string) $this->row_value($appointment, array('status'), '')) : '';
        $bookings = $this->db->get_bookings_for_appointment($appointment_id);
        $all_pending = true;
        foreach ($bookings as $booking) {
            $status = strtolower((string) $this->row_value($booking, array('status'), ''));
            if ($status !== '' && $status !== 'pending') {
                $all_pending = false;
                break;
            }
        }
        $still_pending = $appointment_status === 'pending' || ($appointment_status === '' && $all_pending);

        $settings = AACPS_Plugin::get_settings();
        $email_logging_enabled = !empty($settings['email_logging_enabled']);
        $logged = false;
        $matched_count = 0;
        $baseline_email_log_id = !empty($active['baseline_email_log_id']) ? absint($active['baseline_email_log_id']) : 0;
        $newest_matched_log_id = 0;

        if ($email_logging_enabled) {
            // Only rows with an ID greater than the baseline can prove that this
            // click generated a fresh Amelia email. Do not compare timestamps: on
            // many Bedrock/hosting stacks WordPress uses the site timezone while
            // PHP runs in UTC, which can make an older row look newer.
            $rows = $this->db->get_email_logs_after_id($baseline_email_log_id, 100);
            $active_booking_ids = array_map('absint', (array) (isset($active['booking_ids']) ? $active['booking_ids'] : array()));
            foreach ($rows as $row) {
                $subject = !empty($row['subject']) ? strtolower((string) $row['subject']) : '';
                $row_appointment = !empty($row['appointment_id']) ? absint($row['appointment_id']) : 0;
                $row_booking = !empty($row['customer_booking_id']) ? absint($row['customer_booking_id']) : 0;
                $matches_context = ($row_appointment && $row_appointment === $appointment_id)
                    || ($row_booking && in_array($row_booking, $active_booking_ids, true));
                if ($matches_context && strpos($subject, 'pending') !== false) {
                    $logged = true;
                    $matched_count++;
                    $newest_matched_log_id = max($newest_matched_log_id, !empty($row['id']) ? absint($row['id']) : 0);
                }
            }
        }

        AACPS_Plugin::clear_manual_pending_resend();

        wp_send_json_success(array(
            'stillPending' => $still_pending,
            'appointmentStatus' => $appointment_status,
            'emailLoggingEnabled' => $email_logging_enabled,
            'emailLogged' => $logged,
            'matchedLogs' => $matched_count,
            'baselineEmailLogId' => $baseline_email_log_id,
            'newestMatchedLogId' => $newest_matched_log_id,
        ));
    }

    private function row_value(array $row, array $keys, $default = '') {
        foreach ($keys as $wanted) {
            foreach ($row as $key => $value) {
                if (strtolower((string) $key) === strtolower((string) $wanted)) {
                    return $value;
                }
            }
        }
        return $default;
    }

    public function report_native_approval() {
        check_ajax_referer('aacps_admin_workflow', 'nonce');

        if (!$this->can_manage_amelia_status()) {
            wp_send_json_error(array('message' => __('You are not allowed to approve Amelia appointments.', 'jmdl-xtend-suite-for-amelia')), 403);
        }

        $appointment_id = isset($_POST['appointment_id']) ? absint(wp_unslash($_POST['appointment_id'])) : 0;
        $booking_id = isset($_POST['booking_id']) ? absint(wp_unslash($_POST['booking_id'])) : 0;
        $payment_id = isset($_POST['payment_id']) ? absint(wp_unslash($_POST['payment_id'])) : 0;
        $ok = !empty($_POST['ok']);
        $endpoint = isset($_POST['endpoint']) ? sanitize_text_field(wp_unslash($_POST['endpoint'])) : '';
        $http_status = isset($_POST['http_status']) ? absint(wp_unslash($_POST['http_status'])) : 0;
        // Preserve JSON structure for the existing response summarizer while rejecting non-scalar input.
        $response = isset($_POST['response']) && is_string($_POST['response'])
            ? sanitize_textarea_field(wp_unslash($_POST['response']))
            : '';
        $error = isset($_POST['error']) ? sanitize_text_field(wp_unslash($_POST['error'])) : '';

        $booking = $booking_id ? $this->db->get_booking($booking_id) : null;
        $actual_status = '';
        if (is_array($booking) && isset($booking['status'])) {
            $actual_status = strtolower((string) $booking['status']);
        }

        $confirmed_success = $ok && $actual_status === 'approved';
        $this->sync->mark_official_approval_result($appointment_id, $booking_id, $confirmed_success);

        // The browser can report the same successful native request more than once
        // because Amelia's Finance page has several fallbacks. Keep one concise log
        // entry per result and never store the full Amelia JSON response, which can
        // contain customer email, phone, tokens, and other personal data.
        $dedupe_key = 'aacps_native_log_' . md5(implode('|', array(
            $ok ? 'success' : 'error',
            $appointment_id,
            $booking_id,
            $payment_id,
            $endpoint,
            $http_status,
            $actual_status,
        )));

        if (false === get_transient($dedupe_key)) {
            set_transient($dedupe_key, 1, 2 * MINUTE_IN_SECONDS);

            $response_summary = $ok ? '' : $this->summarize_native_response($response);
            $logger = new AACPS_Logger($this->db);
            $logger->log($ok ? 'native_approval_success' : 'native_approval_error', array(
                'appointment_id' => $appointment_id,
                'customer_booking_id' => $booking_id,
                'payment_id' => $payment_id,
                'old_status' => 'pending',
                'new_status' => $actual_status ?: ($ok ? 'approved' : 'pending'),
                'message' => sprintf(
                    '%s Endpoint: %s. HTTP: %d. Booking status: %s.%s%s',
                    $ok ? 'Amelia native approval completed.' : 'Amelia native approval failed.',
                    $endpoint ?: '(unknown)',
                    $http_status,
                    $actual_status ?: '(not available)',
                    $error ? ' Error: ' . $error . '.' : '',
                    $response_summary ? ' Amelia message: ' . $response_summary . '.' : ''
                ),
            ));
        }

        wp_send_json_success(array(
            'bookingStatus' => $actual_status,
        ));
    }

    /**
     * Extract only a short, non-sensitive message from an Amelia error response.
     * Full native responses are intentionally not persisted in the activity log.
     */
    private function summarize_native_response($response) {
        if (!is_string($response) || trim($response) === '') {
            return '';
        }

        $summary = '';
        $decoded = json_decode($response, true);
        if (is_array($decoded)) {
            foreach (array('message', 'error', 'code') as $key) {
                if (isset($decoded[$key]) && is_scalar($decoded[$key])) {
                    $summary = (string) $decoded[$key];
                    break;
                }
            }

            if ($summary === '' && isset($decoded['data']) && is_array($decoded['data'])) {
                foreach (array('message', 'error', 'code') as $key) {
                    if (isset($decoded['data'][$key]) && is_scalar($decoded['data'][$key])) {
                        $summary = (string) $decoded['data'][$key];
                        break;
                    }
                }
            }
        }

        if ($summary === '') {
            $summary = $response;
        }

        $summary = wp_strip_all_tags($summary, true);
        $summary = preg_replace('/[\r\n\t]+/', ' ', $summary);
        $summary = preg_replace('/\s{2,}/', ' ', $summary);
        $summary = preg_replace('/[A-Z0-9._%+-]+@[A-Z0-9.-]+\.[A-Z]{2,}/i', '[redacted email]', $summary);
        $summary = preg_replace('/\+?\d[\d\s().-]{7,}\d/', '[redacted phone]', $summary);
        $summary = preg_replace('/("?(?:token|nonce|password|secret)"?\s*[:=]\s*)[^,}\s]+/i', '$1[redacted]', $summary);

        return sanitize_text_field(wp_html_excerpt(trim($summary), 240, '…'));
    }

    private function can_manage_amelia_status() {
        if (!is_user_logged_in()) {
            return false;
        }

        if (current_user_can('manage_options')
            || current_user_can('amelia_write_status_appointments')
            || current_user_can('amelia_write_appointments')) {
            return true;
        }

        // Amelia/custom role plugins do not always use the exact same write
        // capability names. A notification/status action must still be tied to
        // appointment write authority. Delete-only/create-only capabilities are
        // intentionally insufficient.
        $user = wp_get_current_user();
        if (!$user || !$user->exists()) {
            return false;
        }

        foreach ((array) $user->allcaps as $capability => $granted) {
            if (!$granted) {
                continue;
            }

            $capability = strtolower((string) $capability);
            if (strpos($capability, 'amelia_') !== 0 || strpos($capability, 'appointment') === false) {
                continue;
            }

            if (preg_match('/(?:write|manage|edit|update)/', $capability)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Resend Pending Email uses Amelia's internal notification services.
     * The 9.9 source package was inspected: container keys, method signatures,
     * Pending template, notification-log schema, appointment factory and ICS
     * contract still match the existing 9.7/9.8 email-only workflow.
     *
     * Restrict access to explicitly reviewed 9.7.x, 9.8.x and 9.9.x releases;
     * pre-releases, other major versions and 9.10+ fail closed. The runtime
     * method-existence and Pending-booking checks still run before any email.
     * This source-level compatibility check is not a live SMTP/browser test.
     */
    private function amelia_resend_supported() {
        if (!defined('AMELIA_VERSION')) {
            return false;
        }

        $version = trim((string) AMELIA_VERSION);
        if (!preg_match('/^9\.(?:7|8|9)(?:\.\d+)*$/D', $version)) {
            return false;
        }
        return version_compare($version, '9.7', '>=') && version_compare($version, '9.10', '<');
    }

    public function save_settings() {
        $this->require_admin_capability();
        check_admin_referer('aacps_save_settings');

        $input = isset($_POST['aacps']) && is_array($_POST['aacps'])
            ? map_deep(wp_unslash($_POST['aacps']), 'sanitize_text_field')
            : array();
        $defaults = AACPS_Plugin::defaults();
        $settings = AACPS_Plugin::get_settings();

        // Only update options displayed on the Settings tab. Auto-Cancel and
        // Employee Notification settings are saved by their own tabs so one
        // form can never reset another module's switches.
        $checkboxes = array(
            'enabled',
            'approved_to_paid_enabled',
            'paid_to_approved_enabled',
            'amount_sync_enabled',
            'use_total_when_zero',
            'allow_partial_to_full',
            'show_approval_warning',
            'test_mode',
            'email_logging_enabled',
            'admin_modal_html_enabled',
            'booking_created_time_enabled',
            'resend_pending_enabled',
            'activity_logging_enabled',
            'allow_paid_amount_correction',
            'preserve_payment_datetime',
        );
        foreach ($checkboxes as $key) {
            $settings[$key] = isset($input[$key]) && is_string($input[$key]) && !empty($input[$key]) ? 1 : 0;
        }

        $settings['max_reconcile_per_run'] = AACPS_Plugin::normalize_reconcile_limit(isset($input['max_reconcile_per_run']) && is_string($input['max_reconcile_per_run']) ? $input['max_reconcile_per_run'] : $defaults['max_reconcile_per_run']);

        $cron = isset($input['cron_interval']) && is_string($input['cron_interval']) ? sanitize_key($input['cron_interval']) : $defaults['cron_interval'];
        $settings['cron_interval'] = in_array($cron, array('aacps_five_minutes', 'aacps_fifteen_minutes', 'hourly'), true) ? $cron : 'aacps_five_minutes';

        $gateway = isset($input['default_gateway']) && is_string($input['default_gateway']) ? sanitize_text_field($input['default_gateway']) : $defaults['default_gateway'];
        $settings['default_gateway'] = in_array($gateway, array('onSite', 'payPal', 'stripe', 'wc', 'mollie', 'razorpay'), true) ? $gateway : 'onSite';

        $settings['service_ids'] = array();
        if (!empty($input['service_ids']) && is_array($input['service_ids'])) {
            $settings['service_ids'] = array_values(array_unique(array_filter(array_map('absint', array_filter($input['service_ids'], 'is_string')))));
        }

        // Stable 1.8.40 safety behavior: Xtend Suite never creates missing
        // Amelia Finance rows directly. Missing Finance is review-only.
        $settings['allow_create_missing_payment'] = 0;

        update_option('aacps_settings', $settings, false);
        AACPS_Cron::reschedule();

        $this->redirect('settings_saved');
    }

    public function save_auto_cancel_settings() {
        $this->require_admin_capability();
        check_admin_referer('aacps_save_auto_cancel_settings');

        $input = isset($_POST['aacps']) && is_array($_POST['aacps'])
            ? map_deep(wp_unslash($_POST['aacps']), 'sanitize_text_field')
            : array();
        $defaults = AACPS_Plugin::defaults();
        $settings = AACPS_Plugin::get_settings();

        foreach (array('auto_cancel_enabled', 'cancel_only_unpaid', 'protect_paid', 'protect_partially_paid') as $key) {
            $settings[$key] = isset($input[$key]) && is_string($input[$key]) && !empty($input[$key]) ? 1 : 0;
        }

        $settings['auto_cancel_after_value'] = max(1, absint(isset($input['auto_cancel_after_value']) && is_string($input['auto_cancel_after_value']) ? $input['auto_cancel_after_value'] : $defaults['auto_cancel_after_value']));
        $unit = isset($input['auto_cancel_after_unit']) && is_string($input['auto_cancel_after_unit']) ? sanitize_key($input['auto_cancel_after_unit']) : $defaults['auto_cancel_after_unit'];
        $settings['auto_cancel_after_unit'] = in_array($unit, array('minutes', 'hours', 'days'), true) ? $unit : 'hours';
        $settings['max_auto_cancel_per_run'] = max(1, min(100, absint(isset($input['max_auto_cancel_per_run']) && is_string($input['max_auto_cancel_per_run']) ? $input['max_auto_cancel_per_run'] : $defaults['max_auto_cancel_per_run'])));

        update_option('aacps_settings', $settings, false);
        AACPS_Cron::reschedule();

        $this->redirect_to_tab('auto_cancel_settings_saved', 'auto-cancel');
    }

    public function save_notification_settings() {
        $this->require_admin_capability();
        check_admin_referer('aacps_save_notification_settings');

        // Email lists are sanitized address by address below, preserving valid email punctuation and separators.
        $input = isset($_POST['aacps']) && is_array($_POST['aacps']) ? wp_unslash($_POST['aacps']) : array(); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Each consumed field is validated or sanitized before storage.
        $settings = AACPS_Plugin::get_settings();

        // The master copy switch is intentionally unchecked by default on new
        // installations. Existing sites retain their saved value on upgrade.
        foreach (array('employee_bcc_enabled', 'employee_bcc_only_employee_notifications', 'duplicate_email_guard_enabled') as $key) {
            $settings[$key] = isset($input[$key]) && is_string($input[$key]) && !empty($input[$key]) ? 1 : 0;
        }

        $settings['global_bcc_emails'] = $this->sanitize_email_list(isset($input['global_bcc_emails']) && is_string($input['global_bcc_emails']) ? $input['global_bcc_emails'] : '');
        $global_bcc = $settings['global_bcc_emails'] !== ''
            ? preg_split('/\s*,\s*/', $settings['global_bcc_emails'], -1, PREG_SPLIT_NO_EMPTY)
            : array();

        $settings['employee_bcc_map'] = array();
        if (!empty($input['employee_bcc_map']) && is_array($input['employee_bcc_map'])) {
            foreach ($input['employee_bcc_map'] as $employee_id => $emails) {
                if (!is_string($emails)) {
                    continue;
                }
                $employee_id = absint($employee_id);
                $emails = $this->sanitize_email_list($emails);
                $mapped_bcc = $emails !== ''
                    ? preg_split('/\s*,\s*/', $emails, -1, PREG_SPLIT_NO_EMPTY)
                    : array();

                $mapped_bcc = array_values(array_diff($mapped_bcc, $global_bcc));
                if ($employee_id && !empty($mapped_bcc)) {
                    $settings['employee_bcc_map'][$employee_id] = implode(', ', $mapped_bcc);
                }
            }
        }

        update_option('aacps_settings', $settings, false);
        $this->redirect_to_tab('notification_settings_saved', 'employee-notifications');
    }

    public function save_maintenance_settings() {
        $this->require_admin_capability();
        check_admin_referer('aacps_save_maintenance_settings');
        $input = isset($_POST['aacps_maintenance']) && is_array($_POST['aacps_maintenance'])
            ? wp_unslash($_POST['aacps_maintenance']) // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Scalar fields are filtered below and sanitized by AACPS_Maintenance::sanitize_settings, including allowed message HTML.
            : array();
        $input = array_filter($input, 'is_string');
        $settings = AACPS_Maintenance::sanitize_settings($input);
        update_option(AACPS_Maintenance::OPTION, $settings, false);
        $this->redirect_to_tab('maintenance_settings_saved', 'maintenance');
    }

    public function save_calendar_settings() {
        $this->require_admin_capability();
        check_admin_referer('aacps_save_calendar_settings');
        $input = isset($_POST['aacps_calendar']) && is_array($_POST['aacps_calendar'])
            ? map_deep(wp_unslash($_POST['aacps_calendar']), 'sanitize_text_field')
            : array();
        $input = array_filter($input, 'is_string');
        $this->calendar->save_settings($input);
        $this->redirect_to_tab('calendar_settings_saved', 'calendar');
    }

    public function run_reconcile() {
        $this->require_admin_capability();
        check_admin_referer('aacps_run_reconcile');
        $preview = $this->sync->preview_reconcile(100);
        $token = wp_generate_password(24, false, false);
        $preview['token'] = $token;
        set_transient($this->reconcile_preview_key(), $preview, 15 * MINUTE_IN_SECONDS);
        $this->redirect('reconcile_preview', isset($preview['counts']) ? $preview['counts'] : array());
    }

    public function apply_reconcile() {
        $this->require_admin_capability();
        check_admin_referer('aacps_apply_reconcile');
        $settings = AACPS_Plugin::get_settings();
        if (!empty($settings['production_lock']) || !empty($settings['test_mode'])) {
            wp_die(esc_html__('Unlock automation and disable Test mode before applying repairs.', 'jmdl-xtend-suite-for-amelia'));
        }
        $preview = get_transient($this->reconcile_preview_key());
        $token = isset($_POST['preview_token']) && is_string($_POST['preview_token']) ? sanitize_text_field(wp_unslash($_POST['preview_token'])) : '';
        $phrase = isset($_POST['confirmation_phrase']) && is_string($_POST['confirmation_phrase']) ? strtoupper(trim(sanitize_text_field(wp_unslash($_POST['confirmation_phrase'])))) : '';
        if (!is_array($preview) || empty($preview['token']) || !hash_equals((string) $preview['token'], $token)) {
            wp_die(esc_html__('The repair preview expired. Generate a new preview before applying changes.', 'jmdl-xtend-suite-for-amelia'));
        }
        if ($phrase !== 'APPLY REPAIRS') {
            wp_die(esc_html__('Confirmation phrase did not match. No records were changed.', 'jmdl-xtend-suite-for-amelia'));
        }
        if (!defined('AACPS_MANUAL_REPAIR')) {
            define('AACPS_MANUAL_REPAIR', true);
        }
        $counts = $this->sync->apply_reconcile_preview(isset($preview['items']) && is_array($preview['items']) ? $preview['items'] : array());
        delete_transient($this->reconcile_preview_key());
        $this->redirect('reconcile_done', $counts);
    }

    public function run_auto_cancel() {
        $this->require_admin_capability();
        check_admin_referer('aacps_run_auto_cancel');
        $preview = $this->sync->preview_auto_cancel(500);
        $token = wp_generate_password(24, false, false);
        $preview['token'] = $token;
        set_transient($this->cancel_preview_key(), $preview, 15 * MINUTE_IN_SECONDS);
        $this->redirect_to_tab_with_counts('auto_cancel_preview', 'auto-cancel', isset($preview['counts']) ? $preview['counts'] : array());
    }

    public function apply_auto_cancel() {
        $this->require_admin_capability();
        check_admin_referer('aacps_apply_auto_cancel');
        $settings = AACPS_Plugin::get_settings();
        if (!empty($settings['production_lock']) || !empty($settings['test_mode'])) {
            wp_die(esc_html__('Unlock automation and disable Test mode before applying auto-cancel.', 'jmdl-xtend-suite-for-amelia'));
        }
        $preview = get_transient($this->cancel_preview_key());
        $token = isset($_POST['preview_token']) && is_string($_POST['preview_token']) ? sanitize_text_field(wp_unslash($_POST['preview_token'])) : '';
        $phrase = isset($_POST['confirmation_phrase']) && is_string($_POST['confirmation_phrase']) ? strtoupper(trim(sanitize_text_field(wp_unslash($_POST['confirmation_phrase'])))) : '';
        if (!is_array($preview) || empty($preview['token']) || !hash_equals((string) $preview['token'], $token)) {
            wp_die(esc_html__('The auto-cancel preview expired. Generate a new preview before applying changes.', 'jmdl-xtend-suite-for-amelia'));
        }
        if ($phrase !== 'CANCEL PREVIEWED BOOKINGS') {
            wp_die(esc_html__('Confirmation phrase did not match. No bookings were canceled.', 'jmdl-xtend-suite-for-amelia'));
        }
        $counts = $this->sync->apply_auto_cancel_preview(isset($preview['items']) && is_array($preview['items']) ? $preview['items'] : array());
        delete_transient($this->cancel_preview_key());
        $this->redirect_to_tab_with_counts('auto_cancel_done', 'auto-cancel', $counts);
    }

    public function unlock_automation() {
        $this->require_admin_capability();
        check_admin_referer('aacps_unlock_automation');
        $phrase = isset($_POST['confirmation_phrase']) && is_string($_POST['confirmation_phrase']) ? strtoupper(trim(sanitize_text_field(wp_unslash($_POST['confirmation_phrase'])))) : '';
        $acks = (!empty($_POST['backup_ack']) && is_string($_POST['backup_ack'])) && (!empty($_POST['preview_ack']) && is_string($_POST['preview_ack'])) && (!empty($_POST['live_ack']) && is_string($_POST['live_ack']));
        if ($phrase !== 'ENABLE LIVE AUTOMATION' || !$acks) {
            wp_die(esc_html__('Safety confirmation was incomplete. Automation remains locked.', 'jmdl-xtend-suite-for-amelia'));
        }
        if (!$this->db->amelia_detected() || !$this->db->amelia_tables_transactional()) {
            wp_die(esc_html__('Automation cannot be unlocked because Amelia tables are missing or do not support database transactions.', 'jmdl-xtend-suite-for-amelia'));
        }
        $settings = AACPS_Plugin::get_settings();
        $settings['production_lock'] = 0;
        update_option('aacps_settings', $settings, false);
        AACPS_Cron::reschedule();
        $this->redirect('automation_unlocked');
    }

    public function lock_automation() {
        $this->require_admin_capability();
        check_admin_referer('aacps_lock_automation');
        $settings = AACPS_Plugin::get_settings();
        $settings['production_lock'] = 1;
        update_option('aacps_settings', $settings, false);
        AACPS_Cron::unschedule();
        $this->redirect('automation_locked');
    }

    private function reconcile_preview_key() {
        return 'aacps_reconcile_preview_' . get_current_user_id();
    }

    private function cancel_preview_key() {
        return 'aacps_cancel_preview_' . get_current_user_id();
    }

    public function clear_logs() {
        $this->require_admin_capability();
        check_admin_referer('aacps_clear_logs');
        $this->db->clear_audit_logs();
        // Operational sync diagnostics are kept in a separate internal table.
        // Clear them together so the suite does not retain stale diagnostic data.
        $this->db->clear_logs();
        $this->redirect_to_tab('logs_cleared', 'activity');
    }

    public function clear_email_logs() {
        $this->require_admin_capability();
        check_admin_referer('aacps_clear_email_logs');
        $this->db->clear_email_logs();
        $this->redirect_to_tab('email_logs_cleared', 'email-logs');
    }

    private function sanitize_email_list($value) {
        $parts = preg_split('/[;,\s]+/', (string) $value, -1, PREG_SPLIT_NO_EMPTY);
        $emails = array();
        foreach ((array) $parts as $email) {
            $email = sanitize_email($email);
            if ($email && is_email($email)) {
                $emails[] = strtolower($email);
            }
        }
        return implode(', ', array_values(array_unique($emails)));
    }

    private function require_admin_capability() {
        if (!current_user_can('manage_options')) {
            wp_die(esc_html__('You are not allowed to perform this action.', 'jmdl-xtend-suite-for-amelia'));
        }
    }

    private function redirect($notice, array $counts = array()) {
        $args = array('page' => 'aacps-settings', 'aacps_notice' => sanitize_key($notice));
        foreach ($counts as $key => $value) {
            $args['aacps_' . sanitize_key($key)] = absint($value);
        }
        wp_safe_redirect(add_query_arg($args, admin_url('admin.php')));
        exit;
    }

    private function redirect_to_tab($notice, $tab) {
        $args = array(
            'page' => $this->tab_page_slug($tab),
            'aacps_notice' => sanitize_key($notice),
        );
        wp_safe_redirect(add_query_arg($args, admin_url('admin.php')));
        exit;
    }

    private function redirect_to_tab_with_counts($notice, $tab, array $counts = array()) {
        $args = array(
            'page' => $this->tab_page_slug($tab),
            'aacps_notice' => sanitize_key($notice),
        );
        foreach ($counts as $key => $value) {
            $args['aacps_' . sanitize_key($key)] = absint($value);
        }
        wp_safe_redirect(add_query_arg($args, admin_url('admin.php')));
        exit;
    }

    public function render_page() {
        if (!current_user_can('manage_options')) {
            return;
        }

        $settings = AACPS_Plugin::get_settings();
        $services = $this->db->get_services();
        $detected = $this->db->amelia_detected();
        $transactional = $this->db->amelia_tables_transactional();
        $wp_cron_disabled = defined('DISABLE_WP_CRON') && DISABLE_WP_CRON;
        $last_reconcile = get_option('aacps_last_reconciliation', array());
        $last_cancel = get_option('aacps_last_auto_cancel', array());
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only navigation or display filter; no state change.
        $page = (isset($_GET['page']) && is_string($_GET['page'])) ? sanitize_key(wp_unslash($_GET['page'])) : 'aacps-settings';
        $page_tab = $this->tab_from_page_slug($page);
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only navigation or display filter; no state change.
        $active_tab = (isset($_GET['tab']) && is_string($_GET['tab'])) ? sanitize_key(wp_unslash($_GET['tab'])) : ($page_tab !== '' ? $page_tab : 'settings');
        if (!array_key_exists($active_tab, $this->admin_navigation_tabs())) {
            $active_tab = 'settings';
        }
        ?>
        <div class="wrap aacps-wrap">
            <section class="aacps-brand-header" aria-labelledby="aacps-brand-title">
                <div class="aacps-brand-title-row">
                    <img class="aacps-brand-title-logo" src="<?php echo esc_url($this->jmdl_title_logo_url()); ?>" alt="<?php esc_attr_e('JMDL Plugins', 'jmdl-xtend-suite-for-amelia'); ?>">
                    <h1 id="aacps-brand-title" class="aacps-brand-product"><?php esc_html_e('Xtend Suite for Amelia', 'jmdl-xtend-suite-for-amelia'); ?></h1>
                    <span class="aacps-brand-version">v<?php echo esc_html(AACPS_VERSION); ?></span>
                </div>
                <p class="aacps-brand-subtitle"><?php esc_html_e('Booking controls · Automation · Visibility · Amelia extensions', 'jmdl-xtend-suite-for-amelia'); ?></p>
                <span class="aacps-brand-badge"><?php esc_html_e('Active Extension', 'jmdl-xtend-suite-for-amelia'); ?></span>
            </section>

            <?php $this->render_tabs($active_tab); ?>
            <?php $this->render_notice(); ?>

            <?php if ($active_tab === 'maintenance') : ?>
                <?php $this->render_maintenance_page(); ?>
            </div>
                <?php return; ?>
            <?php elseif ($active_tab === 'calendar') : ?>
                <?php $this->render_calendar_page(); ?>
            </div>
                <?php return; ?>
            <?php elseif ($active_tab === 'shared-extras') : ?>
                <?php $this->shared_extras->render_page(); ?>
            </div>
                <?php return; ?>
            <?php elseif ($active_tab === 'auto-cancel') : ?>
                <?php $this->render_auto_cancel_page(); ?>
            </div>
                <?php return; ?>
            <?php elseif ($active_tab === 'employee-notifications') : ?>
                <?php $this->render_employee_notifications_page(); ?>
            </div>
                <?php return; ?>
            <?php elseif ($active_tab === 'email-logs') : ?>
                <?php $this->render_email_logs_page(); ?>
            </div>
                <?php return; ?>
            <?php elseif ($active_tab === 'activity') : ?>
                <?php $this->render_activity_log_page(); ?>
            </div>
                <?php return; ?>
            <?php endif; ?>

            <?php if (!empty($settings['production_lock'])) : ?>
                <div class="notice notice-error inline"><p><strong><?php esc_html_e('Production Safety Lock is active.', 'jmdl-xtend-suite-for-amelia'); ?></strong> <?php esc_html_e('All booking, payment, reconciliation, and auto-cancel writes are paused. Calendar colors, email logs, user activity auditing, and notification-copy settings can still operate.', 'jmdl-xtend-suite-for-amelia'); ?></p></div>
            <?php endif; ?>

            <?php if (!empty($settings['test_mode'])) : ?>
                <div class="notice notice-warning inline"><p><strong><?php esc_html_e('Test mode is active.', 'jmdl-xtend-suite-for-amelia'); ?></strong> <?php esc_html_e('No Amelia booking or Finance record will be changed until Test mode is disabled and the settings are saved.', 'jmdl-xtend-suite-for-amelia'); ?></p></div>
            <?php endif; ?>

            <?php if (empty($settings['approved_to_paid_enabled'])) : ?>
                <div class="notice notice-info inline"><p><?php esc_html_e('Approved → Paid synchronization is currently disabled.', 'jmdl-xtend-suite-for-amelia'); ?></p></div>
            <?php endif; ?>

            <?php $maintenance_state = $this->maintenance->get_state(); ?>
            <div class="aacps-status-grid">
                <div class="aacps-status-card">
                    <strong><?php esc_html_e('Amelia database', 'jmdl-xtend-suite-for-amelia'); ?></strong>
                    <span class="aacps-badge <?php echo $detected ? 'is-ok' : 'is-error'; ?>">
                        <?php echo $detected ? esc_html__('Detected', 'jmdl-xtend-suite-for-amelia') : esc_html__('Not detected', 'jmdl-xtend-suite-for-amelia'); ?>
                    </span>
                </div>
                <div class="aacps-status-card">
                    <strong><?php esc_html_e('Database transactions', 'jmdl-xtend-suite-for-amelia'); ?></strong>
                    <span class="aacps-badge <?php echo $transactional ? 'is-ok' : 'is-error'; ?>"><?php echo $transactional ? esc_html__('Supported', 'jmdl-xtend-suite-for-amelia') : esc_html__('Not supported', 'jmdl-xtend-suite-for-amelia'); ?></span>
                </div>
                <div class="aacps-status-card">
                    <strong><?php esc_html_e('Environment', 'jmdl-xtend-suite-for-amelia'); ?></strong>
                    <span><?php echo esc_html(AACPS_Plugin::environment_type()); ?></span>
                </div>
                <div class="aacps-status-card">
                    <strong><?php esc_html_e('WP-Cron', 'jmdl-xtend-suite-for-amelia'); ?></strong>
                    <span class="aacps-badge <?php echo $wp_cron_disabled ? 'is-error' : 'is-ok'; ?>"><?php echo $wp_cron_disabled ? esc_html__('External cron required', 'jmdl-xtend-suite-for-amelia') : esc_html__('Enabled', 'jmdl-xtend-suite-for-amelia'); ?></span>
                </div>
                <div class="aacps-status-card">
                    <strong><?php esc_html_e('Production Safety', 'jmdl-xtend-suite-for-amelia'); ?></strong>
                    <span class="aacps-badge <?php echo !empty($settings['production_lock']) ? 'is-error' : 'is-ok'; ?>"><?php echo !empty($settings['production_lock']) ? esc_html__('Locked', 'jmdl-xtend-suite-for-amelia') : esc_html__('Unlocked', 'jmdl-xtend-suite-for-amelia'); ?></span>
                </div>
                <div class="aacps-status-card">
                    <strong><?php esc_html_e('Booking maintenance', 'jmdl-xtend-suite-for-amelia'); ?></strong>
                    <span class="aacps-badge <?php echo $maintenance_state['key'] === 'active' ? 'is-error' : 'is-ok'; ?>"><?php echo esc_html($maintenance_state['label']); ?></span>
                </div>
                <div class="aacps-status-card">
                    <strong><?php esc_html_e('Next scheduled run', 'jmdl-xtend-suite-for-amelia'); ?></strong>
                    <span><?php echo esc_html($this->next_run_text()); ?></span>
                </div>
                <div class="aacps-status-card">
                    <strong><?php esc_html_e('Last reconciliation', 'jmdl-xtend-suite-for-amelia'); ?></strong>
                    <span><?php echo esc_html(!empty($last_reconcile['time']) ? $last_reconcile['time'] : __('Not run yet', 'jmdl-xtend-suite-for-amelia')); ?></span>
                </div>
                <div class="aacps-status-card">
                    <strong><?php esc_html_e('Last auto-cancel', 'jmdl-xtend-suite-for-amelia'); ?></strong>
                    <span><?php echo esc_html(!empty($last_cancel['time']) ? $last_cancel['time'] : __('Not run yet', 'jmdl-xtend-suite-for-amelia')); ?></span>
                </div>
            </div>

            <?php if (!$detected) : ?>
                <div class="notice notice-error inline"><p><?php esc_html_e('Required Amelia database tables were not found. Activate Amelia before enabling synchronization.', 'jmdl-xtend-suite-for-amelia'); ?></p></div>
            <?php endif; ?>
            <?php if ($detected && !$transactional) : ?>
                <div class="notice notice-error inline"><p><?php esc_html_e('Amelia tables are not using a transactional database engine. Live writes are blocked because rollback protection is unavailable.', 'jmdl-xtend-suite-for-amelia'); ?></p></div>
            <?php endif; ?>
            <?php if ($wp_cron_disabled) : ?>
                <div class="notice notice-warning inline"><p><?php esc_html_e('DISABLE_WP_CRON is enabled. Immediate status hooks can still work, but scheduled reconciliation and auto-cancel require a working server cron that calls WordPress cron.', 'jmdl-xtend-suite-for-amelia'); ?></p></div>
            <?php endif; ?>

            <div class="aacps-card aacps-safety-card">
                <h2><?php esc_html_e('Production Safety Gate', 'jmdl-xtend-suite-for-amelia'); ?></h2>
                <?php if (!empty($settings['production_lock'])) : ?>
                    <p><?php esc_html_e('Review previews and take a current database backup before unlocking. Unlocking does not disable Test mode; that remains a separate setting.', 'jmdl-xtend-suite-for-amelia'); ?></p>
                    <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>" class="aacps-safety-form">
                        <input type="hidden" name="action" value="aacps_unlock_automation">
                        <?php wp_nonce_field('aacps_unlock_automation'); ?>
                        <label><input type="checkbox" name="backup_ack" value="1"> <?php esc_html_e('I have a current database backup or snapshot.', 'jmdl-xtend-suite-for-amelia'); ?></label>
                        <label><input type="checkbox" name="preview_ack" value="1"> <?php esc_html_e('I reviewed the repair and auto-cancel preview workflow on staging.', 'jmdl-xtend-suite-for-amelia'); ?></label>
                        <label><input type="checkbox" name="live_ack" value="1"> <?php esc_html_e('I understand enabled rules can change live Amelia booking and Finance records.', 'jmdl-xtend-suite-for-amelia'); ?></label>
                        <label class="aacps-field"><span><?php esc_html_e('Type ENABLE LIVE AUTOMATION', 'jmdl-xtend-suite-for-amelia'); ?></span><input type="text" name="confirmation_phrase" autocomplete="off"></label>
                        <button type="submit" class="button button-primary"><?php esc_html_e('Unlock Automation', 'jmdl-xtend-suite-for-amelia'); ?></button>
                    </form>
                <?php else : ?>
                    <p><strong><?php esc_html_e('Automation is unlocked.', 'jmdl-xtend-suite-for-amelia'); ?></strong> <?php esc_html_e('Use the lock button before maintenance, migrations, bulk imports, or restoring a backup.', 'jmdl-xtend-suite-for-amelia'); ?></p>
                    <?php $this->action_form('aacps_lock_automation', 'aacps_lock_automation', __('Lock Automation Now', 'jmdl-xtend-suite-for-amelia'), 'button button-secondary'); ?>
                <?php endif; ?>
            </div>

            <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>">
                <input type="hidden" name="action" value="aacps_save_settings">
                <?php wp_nonce_field('aacps_save_settings'); ?>

                <div class="aacps-card">
                    <h2><?php esc_html_e('General', 'jmdl-xtend-suite-for-amelia'); ?></h2>
                    <?php $this->checkbox('enabled', __('Enable plugin automation', 'jmdl-xtend-suite-for-amelia'), $settings, __('Master switch for synchronization and auto-cancel. Notification copies and email logs have separate switches.', 'jmdl-xtend-suite-for-amelia')); ?>
                    <?php $this->checkbox('test_mode', __('Test mode', 'jmdl-xtend-suite-for-amelia'), $settings, __('Log intended changes without changing Amelia records. Disable this before expecting Finance or Booking values to change.', 'jmdl-xtend-suite-for-amelia')); ?>
                    <?php $this->checkbox('email_logging_enabled', __('Enable Amelia email delivery logs', 'jmdl-xtend-suite-for-amelia'), $settings, __("Records Amelia notification attempts, audience, recipient, subject, Reference # and timestamp. Final result is resolved as Sent or Failed using WordPress mail hooks and Amelia's native notification log when available. Email bodies are never stored.", 'jmdl-xtend-suite-for-amelia')); ?>
                    <?php $this->checkbox('activity_logging_enabled', __('Enable Amelia user activity logging', 'jmdl-xtend-suite-for-amelia'), $settings, __('Records booking additions, edits, deletions, reschedules, and status changes performed by logged-in WordPress users with Amelia access. Public customer booking-form activity and background cron tasks are not recorded as user actions.', 'jmdl-xtend-suite-for-amelia')); ?>
                    <?php $this->checkbox('admin_modal_html_enabled', __('Render safe HTML links in Amelia appointment details', 'jmdl-xtend-suite-for-amelia'), $settings, __('Converts escaped links and basic inline formatting in the Amelia admin appointment modal into clickable, sanitized HTML for every logged-in user role that can access Amelia admin. Scripts, styles, images, forms, event handlers, and unsafe URLs are always removed.', 'jmdl-xtend-suite-for-amelia')); ?>
                    <?php $this->checkbox('booking_created_time_enabled', __('Show booking creation time in Amelia Bookings list', 'jmdl-xtend-suite-for-amelia'), $settings, __('Appends the booking creation time after Amelia\'s Created On date, for example: August 12, 2026 | 2:41 PM. Display-only; no Amelia records are changed. Introduced in 1.8.16 and disabled on a completely fresh install.', 'jmdl-xtend-suite-for-amelia')); ?>
                    <?php $this->checkbox('resend_pending_enabled', __('Enable Resend Pending Email action', 'jmdl-xtend-suite-for-amelia'), $settings, __('Adds a manual Resend Pending Email button to Pending appointment details for Amelia users who can change appointment status. Disabled by default. Resends the enabled Customer Appointment Pending template through Amelia 9.7–9.9\'s own email notification service without changing booking or payment status.', 'jmdl-xtend-suite-for-amelia')); ?>

                    <label class="aacps-field">
                        <span><?php esc_html_e('Scheduled check interval', 'jmdl-xtend-suite-for-amelia'); ?></span>
                        <select name="aacps[cron_interval]">
                            <option value="aacps_five_minutes" <?php selected($settings['cron_interval'], 'aacps_five_minutes'); ?>><?php esc_html_e('Every 5 minutes', 'jmdl-xtend-suite-for-amelia'); ?></option>
                            <option value="aacps_fifteen_minutes" <?php selected($settings['cron_interval'], 'aacps_fifteen_minutes'); ?>><?php esc_html_e('Every 15 minutes', 'jmdl-xtend-suite-for-amelia'); ?></option>
                            <option value="hourly" <?php selected($settings['cron_interval'], 'hourly'); ?>><?php esc_html_e('Hourly', 'jmdl-xtend-suite-for-amelia'); ?></option>
                        </select>
                    </label>
                    <label class="aacps-field"><span><?php esc_html_e('Maximum reconciliation changes per scheduled run', 'jmdl-xtend-suite-for-amelia'); ?></span><input type="number" min="1" max="100" inputmode="numeric" name="aacps[max_reconcile_per_run]" value="<?php echo esc_attr($settings['max_reconcile_per_run']); ?>" oninput="if (this.value !== '' && Number(this.value) > 100) { this.value = '100'; }"><small><?php esc_html_e('Hard safety cap: at most 100 reconciliation changes can be written in one scheduled or manual apply run. Values above 100 are blocked and clamped to 100.', 'jmdl-xtend-suite-for-amelia'); ?></small></label>
                </div>

                <div class="aacps-card">
                    <h2><?php esc_html_e('Status and Amount Synchronization', 'jmdl-xtend-suite-for-amelia'); ?></h2>
                    <?php $this->checkbox('approved_to_paid_enabled', __('Approved booking → Finance Paid', 'jmdl-xtend-suite-for-amelia'), $settings, __('When an Amelia booking is approved, mark its Finance transaction Paid.', 'jmdl-xtend-suite-for-amelia')); ?>
                    <?php $this->checkbox('paid_to_approved_enabled', __('Finance Paid → Approved booking', 'jmdl-xtend-suite-for-amelia'), $settings, __('When a Finance transaction becomes Paid, approve its pending booking.', 'jmdl-xtend-suite-for-amelia')); ?>
                    <?php $this->checkbox('amount_sync_enabled', __('Synchronize payment amount', 'jmdl-xtend-suite-for-amelia'), $settings, __('Make Finance Amount and the Bookings Paid column reflect the booking total.', 'jmdl-xtend-suite-for-amelia')); ?>
                    <?php $this->checkbox('use_total_when_zero', __('Use booking total when paid amount is zero', 'jmdl-xtend-suite-for-amelia'), $settings, __('If Finance is changed to Paid while its amount is ₱0.00, replace it with the booking total.', 'jmdl-xtend-suite-for-amelia')); ?>
                    <?php $this->checkbox('allow_partial_to_full', __('Allow Partially Paid → fully Paid', 'jmdl-xtend-suite-for-amelia'), $settings, __('Approved → Paid may convert a partially paid transaction to the full booking amount.', 'jmdl-xtend-suite-for-amelia')); ?>
                    <?php $this->checkbox('allow_paid_amount_correction', __('Allow correction of an existing Paid amount', 'jmdl-xtend-suite-for-amelia'), $settings, __('Disabled by default. Existing Paid transactions are otherwise never rewritten by Approved → Paid.', 'jmdl-xtend-suite-for-amelia')); ?>
                    <?php $this->checkbox('preserve_payment_datetime', __('Preserve payment date when correcting a Paid record', 'jmdl-xtend-suite-for-amelia'), $settings, __('Keeps the original payment timestamp when only the amount is corrected.', 'jmdl-xtend-suite-for-amelia')); ?>
                    <?php $this->checkbox('show_approval_warning', __('Show approval warning', 'jmdl-xtend-suite-for-amelia'), $settings, __('Show a confirmation before selecting Approved in Amelia admin.', 'jmdl-xtend-suite-for-amelia')); ?>

                    <div class="notice notice-info inline"><p><?php esc_html_e('ID integrity: Xtend Suite 1.8.32 and newer never creates missing Amelia Finance rows directly. Approved → Paid updates only an existing Finance transaction already linked by Amelia. This prevents Xtend Suite from advancing the Finance payment ID sequence independently. Historical Finance rows keep their native Amelia database IDs; Xtend Suite changes only eligible status/amount fields on existing linked Finance records.', 'jmdl-xtend-suite-for-amelia'); ?></p></div>
                    <div class="notice notice-warning inline"><p><?php esc_html_e('Warning: when Approved → Paid is enabled, approving a booking records the full booking total as paid in Amelia Finance.', 'jmdl-xtend-suite-for-amelia'); ?></p></div>
                </div>

                <div class="aacps-card">
                    <h2><?php esc_html_e('Applicable Services', 'jmdl-xtend-suite-for-amelia'); ?></h2>
                    <p class="description"><?php esc_html_e('Leave all services unchecked to apply the rules to every Amelia appointment service.', 'jmdl-xtend-suite-for-amelia'); ?></p>
                    <div class="aacps-services">
                        <?php if (empty($services)) : ?>
                            <em><?php esc_html_e('No Amelia services were found.', 'jmdl-xtend-suite-for-amelia'); ?></em>
                        <?php else : ?>
                            <?php foreach ($services as $service) : ?>
                                <label>
                                    <input type="checkbox" name="aacps[service_ids][]" value="<?php echo esc_attr($service['id']); ?>" <?php checked(in_array(absint($service['id']), array_map('absint', $settings['service_ids']), true)); ?>>
                                    <?php echo esc_html($service['name']); ?> <small>#<?php echo esc_html($service['id']); ?></small>
                                </label>
                            <?php endforeach; ?>
                        <?php endif; ?>
                    </div>
                </div>

                <?php submit_button(__('Save Settings', 'jmdl-xtend-suite-for-amelia')); ?>
            </form>

            <div class="aacps-card">
                <h2><?php esc_html_e('Safe Preview Tools', 'jmdl-xtend-suite-for-amelia'); ?></h2>
                <p><?php esc_html_e('Preview is read-only. Applying a preview requires the Production Safety Lock to be off, Test mode to be off, an unexpired preview token, and an exact confirmation phrase.', 'jmdl-xtend-suite-for-amelia'); ?></p>
                <p><strong><?php esc_html_e('Repair safety:', 'jmdl-xtend-suite-for-amelia'); ?></strong> <?php esc_html_e('Manual repair never deletes an Amelia booking or payment. Amelia email notifications are explicitly suppressed during the repair request.', 'jmdl-xtend-suite-for-amelia'); ?></p>
                <div class="aacps-tools">
                    <?php $this->action_form('aacps_run_reconcile', 'aacps_run_reconcile', __('Preview Existing Record Repairs', 'jmdl-xtend-suite-for-amelia'), 'button button-primary'); ?>
                </div>
                <?php $this->render_reconcile_preview(); ?>
            </div>

        </div>
        <?php
    }

    private function render_auto_cancel_page() {
        $settings = AACPS_Plugin::get_settings();
        ?>
        <?php if (!empty($settings['production_lock'])) : ?>
            <div class="notice notice-error inline"><p><strong><?php esc_html_e('Production Safety Lock is active.', 'jmdl-xtend-suite-for-amelia'); ?></strong> <?php esc_html_e('Scheduled and manual auto-cancel writes are paused until automation is unlocked.', 'jmdl-xtend-suite-for-amelia'); ?></p></div>
        <?php endif; ?>
        <?php if (!empty($settings['test_mode'])) : ?>
            <div class="notice notice-warning inline"><p><strong><?php esc_html_e('Test mode is active.', 'jmdl-xtend-suite-for-amelia'); ?></strong> <?php esc_html_e('Auto-cancel will only log or preview intended changes.', 'jmdl-xtend-suite-for-amelia'); ?></p></div>
        <?php endif; ?>

        <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>">
            <input type="hidden" name="action" value="aacps_save_auto_cancel_settings">
            <?php wp_nonce_field('aacps_save_auto_cancel_settings'); ?>

            <div class="aacps-card">
                <h2><?php esc_html_e('Auto-Cancel', 'jmdl-xtend-suite-for-amelia'); ?></h2>
                <p class="description"><?php esc_html_e('Automatically cancel only qualifying Pending bookings after the configured waiting period. Payment protections are checked again immediately before every change.', 'jmdl-xtend-suite-for-amelia'); ?></p>
                <?php $this->checkbox('auto_cancel_enabled', __('Enable auto-cancel', 'jmdl-xtend-suite-for-amelia'), $settings, __('Disabled by default. Cancel pending bookings after the configured waiting period.', 'jmdl-xtend-suite-for-amelia')); ?>

                <div class="aacps-inline-fields">
                    <label class="aacps-field">
                        <span><?php esc_html_e('Cancel after', 'jmdl-xtend-suite-for-amelia'); ?></span>
                        <input type="number" min="1" step="1" name="aacps[auto_cancel_after_value]" value="<?php echo esc_attr($settings['auto_cancel_after_value']); ?>">
                    </label>
                    <label class="aacps-field">
                        <span><?php esc_html_e('Unit', 'jmdl-xtend-suite-for-amelia'); ?></span>
                        <select name="aacps[auto_cancel_after_unit]">
                            <option value="minutes" <?php selected($settings['auto_cancel_after_unit'], 'minutes'); ?>><?php esc_html_e('Minutes', 'jmdl-xtend-suite-for-amelia'); ?></option>
                            <option value="hours" <?php selected($settings['auto_cancel_after_unit'], 'hours'); ?>><?php esc_html_e('Hours', 'jmdl-xtend-suite-for-amelia'); ?></option>
                            <option value="days" <?php selected($settings['auto_cancel_after_unit'], 'days'); ?>><?php esc_html_e('Days', 'jmdl-xtend-suite-for-amelia'); ?></option>
                        </select>
                    </label>
                </div>

                <?php $this->checkbox('cancel_only_unpaid', __('Cancel only completely unpaid bookings', 'jmdl-xtend-suite-for-amelia'), $settings, __('Any recorded payment amount protects the booking.', 'jmdl-xtend-suite-for-amelia')); ?>
                <?php $this->checkbox('protect_paid', __('Protect Paid bookings', 'jmdl-xtend-suite-for-amelia'), $settings, __('Never auto-cancel a booking with a Paid Finance transaction.', 'jmdl-xtend-suite-for-amelia')); ?>
                <?php $this->checkbox('protect_partially_paid', __('Protect Partially Paid bookings', 'jmdl-xtend-suite-for-amelia'), $settings, __('Never auto-cancel a booking with a Partially Paid transaction.', 'jmdl-xtend-suite-for-amelia')); ?>
                <label class="aacps-field"><span><?php esc_html_e('Maximum auto-cancellations per scheduled run', 'jmdl-xtend-suite-for-amelia'); ?></span><input type="number" min="1" max="100" name="aacps[max_auto_cancel_per_run]" value="<?php echo esc_attr($settings['max_auto_cancel_per_run']); ?>"><small><?php esc_html_e('Hard batch limit for live auto-cancel. Recommended live value: 25 or less.', 'jmdl-xtend-suite-for-amelia'); ?></small></label>
            </div>

            <?php submit_button(__('Save Auto-Cancel Settings', 'jmdl-xtend-suite-for-amelia')); ?>
        </form>

        <div class="aacps-card">
            <h2><?php esc_html_e('Auto-Cancel Preview', 'jmdl-xtend-suite-for-amelia'); ?></h2>
            <p><?php esc_html_e('Preview is read-only. Applying a preview requires the Production Safety Lock to be off, Test mode to be off, an unexpired preview token, and the exact confirmation phrase.', 'jmdl-xtend-suite-for-amelia'); ?></p>
            <div class="aacps-tools">
                <?php $this->action_form('aacps_run_auto_cancel', 'aacps_run_auto_cancel', __('Preview Auto-Cancel', 'jmdl-xtend-suite-for-amelia'), 'button button-primary'); ?>
            </div>
            <?php $this->render_cancel_preview(); ?>
        </div>
        <?php
    }

    private function render_employee_notifications_page() {
        $settings = AACPS_Plugin::get_settings();
        $employees = $this->db->get_employees();
        ?>
        <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>">
            <input type="hidden" name="action" value="aacps_save_notification_settings">
            <?php wp_nonce_field('aacps_save_notification_settings'); ?>

            <div class="aacps-card">
                <h2><?php esc_html_e('Employee Notification Copies (BCC)', 'jmdl-xtend-suite-for-amelia'); ?></h2>
                <p class="description"><?php esc_html_e('Amelia requires a unique primary email for every employee. This optional module sends a hidden copy of employee notifications to approved shared or secondary addresses.', 'jmdl-xtend-suite-for-amelia'); ?></p>
                <?php $this->checkbox('employee_bcc_enabled', __('Enable employee notification copies', 'jmdl-xtend-suite-for-amelia'), $settings, __('Unchecked by default. No additional BCC copy is added unless this master switch is enabled.', 'jmdl-xtend-suite-for-amelia')); ?>
                <?php $this->checkbox('employee_bcc_only_employee_notifications', __('Apply only to employee notifications', 'jmdl-xtend-suite-for-amelia'), $settings, __('Recommended. Prevents customer emails from being copied to these addresses.', 'jmdl-xtend-suite-for-amelia')); ?>
                <?php $this->checkbox('duplicate_email_guard_enabled', __('Prevent duplicate Amelia emails', 'jmdl-xtend-suite-for-amelia'), $settings, __('Suppresses an identical Amelia email sent to the same recipients more than once within 90 seconds. Customer and employee messages sent to different addresses remain separate.', 'jmdl-xtend-suite-for-amelia')); ?>

                <label class="aacps-field">
                    <span><?php esc_html_e('Global BCC email(s)', 'jmdl-xtend-suite-for-amelia'); ?></span>
                    <input type="text" name="aacps[global_bcc_emails]" value="<?php echo esc_attr(isset($settings['global_bcc_emails']) ? $settings['global_bcc_emails'] : ''); ?>" placeholder="bookings@example.com, manager@example.com">
                    <small><?php esc_html_e('These addresses receive one copy of every detected employee notification only when the master switch is enabled. Use this global field OR the employee-specific fields below; do not repeat the same address in both places.', 'jmdl-xtend-suite-for-amelia'); ?></small>
                </label>

                <div class="aacps-employee-copy-table-wrap">
                    <table class="widefat striped aacps-employee-copy-table">
                        <thead><tr>
                            <th><?php esc_html_e('Employee', 'jmdl-xtend-suite-for-amelia'); ?></th>
                            <th><?php esc_html_e('Unique Amelia email', 'jmdl-xtend-suite-for-amelia'); ?></th>
                            <th><?php esc_html_e('Additional BCC email(s)', 'jmdl-xtend-suite-for-amelia'); ?></th>
                        </tr></thead>
                        <tbody>
                        <?php if (empty($employees)) : ?>
                            <tr><td colspan="3"><?php esc_html_e('No Amelia employees were found.', 'jmdl-xtend-suite-for-amelia'); ?></td></tr>
                        <?php else : ?>
                            <?php foreach ($employees as $employee) :
                                $employee_id = absint($employee['id']);
                                $employee_name = trim((string) $employee['first_name'] . ' ' . (string) $employee['last_name']);
                                $mapped = isset($settings['employee_bcc_map'][$employee_id]) ? $settings['employee_bcc_map'][$employee_id] : '';
                            ?>
                                <tr>
                                    <td><strong><?php echo esc_html($employee_name ?: ('#' . $employee_id)); ?></strong><br><small>#<?php echo esc_html($employee_id); ?></small></td>
                                    <td><?php echo esc_html($employee['email']); ?></td>
                                    <td><input type="text" name="aacps[employee_bcc_map][<?php echo esc_attr($employee_id); ?>]" value="<?php echo esc_attr($mapped); ?>" placeholder="secondary@example.com"></td>
                                </tr>
                            <?php endforeach; ?>
                        <?php endif; ?>
                        </tbody>
                    </table>
                </div>
                <p class="description"><?php esc_html_e('Employee-only mode verifies the actual outgoing recipient, so customer notifications are not copied merely because the booking contains an assigned employee. BCC recipients receive the same booking details as the employee. Use only authorized addresses.', 'jmdl-xtend-suite-for-amelia'); ?></p>
            </div>

            <?php submit_button(__('Save Employee Notification Settings', 'jmdl-xtend-suite-for-amelia')); ?>
        </form>
        <?php
    }

    private function render_reconcile_preview() {
        $preview = get_transient($this->reconcile_preview_key());
        if (!is_array($preview)) {
            return;
        }
        $items = isset($preview['items']) && is_array($preview['items']) ? $preview['items'] : array();
        $diagnostics = isset($preview['diagnostics']) && is_array($preview['diagnostics']) ? $preview['diagnostics'] : array();
        $preview_counts = isset($preview['preview_counts']) && is_array($preview['preview_counts']) ? $preview['preview_counts'] : array();
        $settings = AACPS_Plugin::get_settings();
        ?>
        <div class="aacps-preview-block">
            <h3><?php /* translators: %s: preview generation timestamp. */ echo esc_html(sprintf(__('Repair preview generated %s', 'jmdl-xtend-suite-for-amelia'), isset($preview['generated_at']) ? $preview['generated_at'] : '')); ?></h3>
            <p class="description"><?php /* translators: %d: configured maximum records processed per repair run. */ echo esc_html(sprintf(__('One apply operation processes at most %d previewed records. The hard maximum is 100. Remaining records require a new preview.', 'jmdl-xtend-suite-for-amelia'), absint($settings['max_reconcile_per_run']))); ?></p>
            <div class="aacps-reconcile-summary">
                <div><strong><?php esc_html_e('Finance total', 'jmdl-xtend-suite-for-amelia'); ?></strong><span><?php echo esc_html(number_format_i18n(absint(isset($diagnostics['finance_total']) ? $diagnostics['finance_total'] : 0))); ?></span></div>
                <div><strong><?php esc_html_e('Finance Pending', 'jmdl-xtend-suite-for-amelia'); ?></strong><span><?php echo esc_html(number_format_i18n(absint(isset($diagnostics['finance_pending']) ? $diagnostics['finance_pending'] : 0))); ?></span></div>
                <div><strong><?php esc_html_e('Finance Paid', 'jmdl-xtend-suite-for-amelia'); ?></strong><span><?php echo esc_html(number_format_i18n(absint(isset($diagnostics['finance_paid']) ? $diagnostics['finance_paid'] : 0))); ?></span></div>
                <div><strong><?php esc_html_e('Approved → Paid candidates', 'jmdl-xtend-suite-for-amelia'); ?></strong><span><?php echo esc_html(number_format_i18n(absint(isset($diagnostics['approved_to_paid']) ? $diagnostics['approved_to_paid'] : 0))); ?></span></div>
                <div><strong><?php esc_html_e('Paid → Approved candidates', 'jmdl-xtend-suite-for-amelia'); ?></strong><span><?php echo esc_html(number_format_i18n(absint(isset($diagnostics['paid_to_approved']) ? $diagnostics['paid_to_approved'] : 0))); ?></span></div>
                <div><strong><?php esc_html_e('Cancelled + Paid (review)', 'jmdl-xtend-suite-for-amelia'); ?></strong><span><?php echo esc_html(number_format_i18n(absint(isset($diagnostics['cancelled_paid_review']) ? $diagnostics['cancelled_paid_review'] : 0))); ?></span></div>
                <div><strong><?php esc_html_e('Approved + Partially Paid (review)', 'jmdl-xtend-suite-for-amelia'); ?></strong><span><?php echo esc_html(number_format_i18n(absint(isset($diagnostics['approved_partially_paid_review']) ? $diagnostics['approved_partially_paid_review'] : 0))); ?></span></div>
                <div><strong><?php esc_html_e('Cancelled + Pending (review)', 'jmdl-xtend-suite-for-amelia'); ?></strong><span><?php echo esc_html(number_format_i18n(absint(isset($diagnostics['cancelled_pending_review']) ? $diagnostics['cancelled_pending_review'] : 0))); ?></span></div>
                <div><strong><?php esc_html_e('Approved missing Finance (review)', 'jmdl-xtend-suite-for-amelia'); ?></strong><span><?php echo esc_html(number_format_i18n(absint(isset($diagnostics['approved_missing_finance']) ? $diagnostics['approved_missing_finance'] : 0))); ?></span></div>
                <div><strong><?php esc_html_e('Preview rows shown', 'jmdl-xtend-suite-for-amelia'); ?></strong><span><?php echo esc_html(number_format_i18n(count($items))); ?></span></div>
            </div>
            <div class="notice notice-info inline"><p><?php esc_html_e('The read-only diagnostic scan counts historical status-linked candidates even when an automatic sync direction is disabled. Approved + Partially Paid and Cancelled + Pending are review-only counts and are not changed by Apply. Applying a repair still revalidates the booking/payment pair and respects the enabled sync directions, Production Safety Lock, Test mode, service filters, amount rules, and the 100-change hard cap. Missing Finance payments are never created directly by Xtend Suite.', 'jmdl-xtend-suite-for-amelia'); ?></p></div>
            <?php if (empty($settings['approved_to_paid_enabled']) || empty($settings['paid_to_approved_enabled'])) : ?>
                <div class="notice notice-warning inline"><p><?php esc_html_e('One or more synchronization directions are disabled. Their candidates are still counted in this read-only preview, but Apply will skip a disabled direction until you enable it in General settings.', 'jmdl-xtend-suite-for-amelia'); ?></p></div>
            <?php endif; ?>
            <?php if (!empty($items)) : ?>
            <div class="aacps-table-wrap"><table class="widefat striped"><thead><tr><th><?php esc_html_e('Action', 'jmdl-xtend-suite-for-amelia'); ?></th><th><?php esc_html_e('Appointment', 'jmdl-xtend-suite-for-amelia'); ?></th><th><?php esc_html_e('Booking', 'jmdl-xtend-suite-for-amelia'); ?></th><th><?php esc_html_e('Payment', 'jmdl-xtend-suite-for-amelia'); ?></th><th><?php esc_html_e('Change', 'jmdl-xtend-suite-for-amelia'); ?></th><th><?php esc_html_e('Amount', 'jmdl-xtend-suite-for-amelia'); ?></th><th><?php esc_html_e('Reason', 'jmdl-xtend-suite-for-amelia'); ?></th></tr></thead><tbody>
            <?php foreach (array_slice($items, 0, 100) as $item) : ?>
                <tr><td><code><?php echo esc_html($item['type']); ?></code></td><td><?php echo esc_html($item['appointment_id']); ?></td><td><?php echo esc_html($item['booking_id']); ?></td><td><?php echo esc_html($item['payment_id']); ?></td><td><?php echo esc_html($item['old_status'] . ' → ' . $item['new_status']); ?></td><td><?php echo esc_html(number_format_i18n((float) $item['amount'], 2)); ?></td><td><?php echo esc_html($item['note']); ?></td></tr>
            <?php endforeach; ?>
            </tbody></table></div>
            <?php $repair_blocked = $this->writes_are_blocked(); ?>
            <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>" class="aacps-confirm-form" data-required-phrase="APPLY REPAIRS" data-server-blocked="<?php echo $repair_blocked ? '1' : '0'; ?>">
                <input type="hidden" name="action" value="aacps_apply_reconcile"><input type="hidden" name="preview_token" value="<?php echo esc_attr($preview['token']); ?>"><?php wp_nonce_field('aacps_apply_reconcile'); ?>
                <label class="aacps-field"><span><?php esc_html_e('Type APPLY REPAIRS', 'jmdl-xtend-suite-for-amelia'); ?></span><input type="text" name="confirmation_phrase" autocomplete="off" aria-describedby="aacps-repair-confirm-help"></label>
                <button class="button button-primary" type="submit" disabled><?php esc_html_e('Apply Previewed Repairs', 'jmdl-xtend-suite-for-amelia'); ?></button>
                <small id="aacps-repair-confirm-help" class="aacps-confirm-help"><?php echo $repair_blocked ? esc_html__('Unlock automation and disable Test mode to enable this button.', 'jmdl-xtend-suite-for-amelia') : esc_html__('The Apply button unlocks only after the confirmation phrase matches exactly.', 'jmdl-xtend-suite-for-amelia'); ?></small>
            </form>
            <?php else : ?>
                <p><em><?php esc_html_e('No actionable preview rows matched the current service/amount safety rules.', 'jmdl-xtend-suite-for-amelia'); ?></em></p>
            <?php endif; ?>
        </div>
        <?php
    }

    private function render_cancel_preview() {
        $preview = get_transient($this->cancel_preview_key());
        if (!is_array($preview) || empty($preview['items'])) {
            return;
        }
        ?>
        <div class="aacps-preview-block">
            <h3><?php /* translators: %s: auto-cancel preview generation timestamp. */ echo esc_html(sprintf(__('Auto-cancel preview generated %s', 'jmdl-xtend-suite-for-amelia'), isset($preview['generated_at']) ? $preview['generated_at'] : '')); ?></h3>
            <p class="description"><?php /* translators: %d: configured maximum bookings canceled per run. */ echo esc_html(sprintf(__('One apply operation cancels at most %d previewed bookings. Remaining bookings require a new preview.', 'jmdl-xtend-suite-for-amelia'), absint(AACPS_Plugin::get_settings()['max_auto_cancel_per_run']))); ?></p>
            <div class="aacps-table-wrap"><table class="widefat striped"><thead><tr><th><?php esc_html_e('Appointment', 'jmdl-xtend-suite-for-amelia'); ?></th><th><?php esc_html_e('Booking', 'jmdl-xtend-suite-for-amelia'); ?></th><th><?php esc_html_e('Created', 'jmdl-xtend-suite-for-amelia'); ?></th><th><?php esc_html_e('Paid amount', 'jmdl-xtend-suite-for-amelia'); ?></th><th><?php esc_html_e('Decision', 'jmdl-xtend-suite-for-amelia'); ?></th><th><?php esc_html_e('Reason', 'jmdl-xtend-suite-for-amelia'); ?></th></tr></thead><tbody>
            <?php foreach (array_slice($preview['items'], 0, 500) as $item) : ?>
                <tr><td><?php echo esc_html($item['appointment_id']); ?></td><td><?php echo esc_html($item['booking_id']); ?></td><td><?php echo esc_html($item['created_at']); ?></td><td><?php echo esc_html(number_format_i18n((float) $item['paid_amount'], 2)); ?></td><td><?php echo !empty($item['protected']) ? esc_html__('Protected', 'jmdl-xtend-suite-for-amelia') : esc_html__('Cancel', 'jmdl-xtend-suite-for-amelia'); ?></td><td><?php echo esc_html($item['note']); ?></td></tr>
            <?php endforeach; ?>
            </tbody></table></div>
            <?php $cancel_blocked = $this->writes_are_blocked(); ?>
            <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>" class="aacps-confirm-form" data-required-phrase="CANCEL PREVIEWED BOOKINGS" data-server-blocked="<?php echo $cancel_blocked ? '1' : '0'; ?>">
                <input type="hidden" name="action" value="aacps_apply_auto_cancel"><input type="hidden" name="preview_token" value="<?php echo esc_attr($preview['token']); ?>"><?php wp_nonce_field('aacps_apply_auto_cancel'); ?>
                <label class="aacps-field"><span><?php esc_html_e('Type CANCEL PREVIEWED BOOKINGS', 'jmdl-xtend-suite-for-amelia'); ?></span><input type="text" name="confirmation_phrase" autocomplete="off" aria-describedby="aacps-cancel-confirm-help"></label>
                <button class="button button-secondary" type="submit" disabled><?php esc_html_e('Cancel Previewed Bookings', 'jmdl-xtend-suite-for-amelia'); ?></button>
                <small id="aacps-cancel-confirm-help" class="aacps-confirm-help"><?php echo $cancel_blocked ? esc_html__('Unlock automation and disable Test mode to enable this button.', 'jmdl-xtend-suite-for-amelia') : esc_html__('The Cancel button unlocks only after the confirmation phrase matches exactly.', 'jmdl-xtend-suite-for-amelia'); ?></small>
            </form>
        </div>
        <?php
    }

    private function writes_are_blocked() {
        $settings = AACPS_Plugin::get_settings();
        return !empty($settings['production_lock']) || !empty($settings['test_mode']) || empty($settings['enabled']);
    }

    private function render_tabs($active_tab) {
        echo '<nav class="nav-tab-wrapper aacps-main-tabs">';
        foreach ($this->admin_navigation_tabs() as $slug => $label) {
            $url = add_query_arg(array('page' => $this->tab_page_slug($slug)), admin_url('admin.php'));
            $class = 'nav-tab' . ($active_tab === $slug ? ' nav-tab-active' : '');
            echo '<a class="' . esc_attr($class) . '" href="' . esc_url($url) . '">' . esc_html($label) . '</a>';
        }
        echo '</nav>';
    }

    private function render_maintenance_page() {
        $settings = AACPS_Maintenance::get_settings();
        $state = $this->maintenance->get_state($settings);
        $timezone = wp_timezone_string();
        ?>
        <div class="aacps-card aacps-maintenance-settings-card">
            <div class="aacps-card-heading">
                <div>
                    <h2><?php esc_html_e('Amelia Shortcode Maintenance', 'jmdl-xtend-suite-for-amelia'); ?></h2>
                    <p class="description"><?php esc_html_e('Temporarily replace every front-end shortcode whose tag begins with “amelia” with a system-upgrade notice. Existing Amelia bookings and Finance records are not modified.', 'jmdl-xtend-suite-for-amelia'); ?></p>
                </div>
                <span class="aacps-badge <?php echo $state['key'] === 'active' ? 'is-error' : 'is-ok'; ?>"><?php echo esc_html($state['label']); ?></span>
            </div>

            <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>">
                <input type="hidden" name="action" value="aacps_save_maintenance_settings">
                <?php wp_nonce_field('aacps_save_maintenance_settings'); ?>

                <label class="aacps-check">
                    <input type="checkbox" name="aacps_maintenance[enabled]" value="1" <?php checked(!empty($settings['enabled'])); ?>>
                    <span><strong><?php esc_html_e('Enable Amelia shortcode maintenance mode', 'jmdl-xtend-suite-for-amelia'); ?></strong><small><?php esc_html_e('All Amelia shortcodes on the public website are replaced while the maintenance window is active.', 'jmdl-xtend-suite-for-amelia'); ?></small></span>
                </label>

                <label class="aacps-field"><span><?php esc_html_e('Notice title', 'jmdl-xtend-suite-for-amelia'); ?></span><input class="regular-text" type="text" name="aacps_maintenance[title]" value="<?php echo esc_attr($settings['title']); ?>" maxlength="160"></label>
                <label class="aacps-field aacps-field-wide"><span><?php esc_html_e('Notice message', 'jmdl-xtend-suite-for-amelia'); ?></span><textarea class="large-text" rows="5" name="aacps_maintenance[message]"><?php echo esc_textarea($settings['message']); ?></textarea><small><?php esc_html_e('Basic formatting is allowed. Do not include private operational details.', 'jmdl-xtend-suite-for-amelia'); ?></small></label>

                <div class="aacps-inline-fields">
                    <label class="aacps-field"><span><?php esc_html_e('Start date and time', 'jmdl-xtend-suite-for-amelia'); ?></span><input type="datetime-local" name="aacps_maintenance[start_at]" value="<?php echo esc_attr($settings['start_at']); ?>"><small><?php esc_html_e('Leave empty to start immediately when enabled.', 'jmdl-xtend-suite-for-amelia'); ?></small></label>
                            <label class="aacps-field"><span><?php esc_html_e('Expected availability / end time', 'jmdl-xtend-suite-for-amelia'); ?></span><input type="datetime-local" name="aacps_maintenance[end_at]" value="<?php echo esc_attr($settings['end_at']); ?>"><small><?php /* translators: %s: WordPress site timezone name. */ echo esc_html(sprintf(__('Site timezone: %s', 'jmdl-xtend-suite-for-amelia'), $timezone)); ?></small></label>
                </div>

                <label class="aacps-check"><input type="checkbox" name="aacps_maintenance[show_schedule]" value="1" <?php checked(!empty($settings['show_schedule'])); ?>><span><strong><?php esc_html_e('Show expected availability date and time', 'jmdl-xtend-suite-for-amelia'); ?></strong></span></label>
                <label class="aacps-check"><input type="checkbox" name="aacps_maintenance[show_countdown]" value="1" <?php checked(!empty($settings['show_countdown'])); ?>><span><strong><?php esc_html_e('Show live countdown timer', 'jmdl-xtend-suite-for-amelia'); ?></strong><small><?php esc_html_e('The timer is displayed only when a future end time is configured.', 'jmdl-xtend-suite-for-amelia'); ?></small></span></label>
                <label class="aacps-check"><input type="checkbox" name="aacps_maintenance[auto_restore]" value="1" <?php checked(!empty($settings['auto_restore'])); ?>><span><strong><?php esc_html_e('Automatically restore Amelia shortcodes at the end time', 'jmdl-xtend-suite-for-amelia'); ?></strong><small><?php esc_html_e('Restoration is based on the server clock and does not depend on WP-Cron.', 'jmdl-xtend-suite-for-amelia'); ?></small></span></label>
                <label class="aacps-check"><input type="checkbox" name="aacps_maintenance[admin_bypass]" value="1" <?php checked(!empty($settings['admin_bypass'])); ?>><span><strong><?php esc_html_e('Allow administrators to see the original Amelia shortcodes', 'jmdl-xtend-suite-for-amelia'); ?></strong><small><?php esc_html_e('Useful for private testing while visitors see the maintenance notice.', 'jmdl-xtend-suite-for-amelia'); ?></small></span></label>

                <p class="submit"><button type="submit" class="button button-primary"><?php esc_html_e('Save Maintenance Settings', 'jmdl-xtend-suite-for-amelia'); ?></button></p>
            </form>

            <div class="notice notice-warning inline"><p><strong><?php esc_html_e('Caching:', 'jmdl-xtend-suite-for-amelia'); ?></strong> <?php esc_html_e('Purge page, server, and CDN caches after enabling or disabling maintenance mode. Cached Amelia forms can otherwise remain visible until the cache expires.', 'jmdl-xtend-suite-for-amelia'); ?></p></div>
            <div class="notice notice-info inline"><p><?php esc_html_e('This switch covers Amelia shortcodes, including booking forms, event forms, and customer/employee panels. Amelia Gutenberg blocks, Elementor widgets, Divi widgets, or externally embedded forms are separate integrations and are not shortcode output.', 'jmdl-xtend-suite-for-amelia'); ?></p></div>

            <h3><?php esc_html_e('Notice preview', 'jmdl-xtend-suite-for-amelia'); ?></h3>
            <div class="aacps-maintenance-admin-preview">
                <?php echo $this->maintenance->render_notice($settings, true); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?>
            </div>
        </div>
        <?php
    }

    private function render_calendar_page() {
        $settings = AACPS_Calendar::get_settings();
        $statuses = array(
            'cancelled' => __('Cancelled / Rejected', 'jmdl-xtend-suite-for-amelia'),
            'pending' => __('Pending', 'jmdl-xtend-suite-for-amelia'),
            'paid' => __('Paid', 'jmdl-xtend-suite-for-amelia'),
            'approved' => __('Approved', 'jmdl-xtend-suite-for-amelia'),
        );
        ?>
        <div class="aacps-card aacps-calendar-settings-card">
            <div class="aacps-card-heading">
                <div>
                    <h2><?php esc_html_e('Calendar Status Colors', 'jmdl-xtend-suite-for-amelia'); ?></h2>
                    <p class="description"><?php esc_html_e('Display-only colors for appointments in Amelia’s WordPress admin calendar. This feature does not change booking, appointment, or payment data and remains available while Production Safety Lock or Test mode is active.', 'jmdl-xtend-suite-for-amelia'); ?></p>
                </div>
            </div>

            <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>">
                <input type="hidden" name="action" value="aacps_save_calendar_settings">
                <?php wp_nonce_field('aacps_save_calendar_settings'); ?>

                <label class="aacps-check aacps-calendar-enable">
                    <input type="checkbox" name="aacps_calendar[enabled]" value="1" <?php checked(!empty($settings['enabled'])); ?>>
                    <span><strong><?php esc_html_e('Enable calendar status colors', 'jmdl-xtend-suite-for-amelia'); ?></strong><small><?php esc_html_e('Applies only inside Amelia admin calendar views.', 'jmdl-xtend-suite-for-amelia'); ?></small></span>
                </label>

                <label class="aacps-check aacps-calendar-enable" style="margin-top:16px;">
                    <input type="checkbox" name="aacps_calendar[compact_layout]" value="1" <?php checked(!empty($settings['compact_layout'])); ?>>
                    <span><strong><?php esc_html_e('Compact Calendar Layout', 'jmdl-xtend-suite-for-amelia'); ?></strong><small><?php esc_html_e('Optional compact styling for timed bookings. Off by default; disable to preserve Amelia’s original calendar layout.', 'jmdl-xtend-suite-for-amelia'); ?></small></span>
                </label>

                <table class="form-table aacps-calendar-color-table" role="presentation"><tbody>
                <?php foreach ($statuses as $key => $label) : ?>
                    <tr>
                        <th scope="row"><label for="aacps_calendar_hex_<?php echo esc_attr($key); ?>"><?php echo esc_html($label); ?></label></th>
                        <td>
                            <input class="aacpsc-color-picker" id="aacps_calendar_picker_<?php echo esc_attr($key); ?>" data-hex-input="aacps_calendar_hex_<?php echo esc_attr($key); ?>" type="color" value="<?php echo esc_attr($settings[$key]); ?>">
                            <input class="regular-text aacpsc-hex-input" id="aacps_calendar_hex_<?php echo esc_attr($key); ?>" name="aacps_calendar[<?php echo esc_attr($key); ?>]" type="text" value="<?php echo esc_attr($settings[$key]); ?>" maxlength="7" pattern="#[A-Fa-f0-9]{6}">
                            <span class="description"><?php esc_html_e('Hex color, for example #16a34a', 'jmdl-xtend-suite-for-amelia'); ?></span>
                        </td>
                    </tr>
                <?php endforeach; ?>
                </tbody></table>

                <p class="submit"><button type="submit" class="button button-primary"><?php esc_html_e('Save Calendar Colors', 'jmdl-xtend-suite-for-amelia'); ?></button></p>
            </form>

            <div class="notice notice-info inline"><p><strong><?php esc_html_e('Diagnostics:', 'jmdl-xtend-suite-for-amelia'); ?></strong> <?php esc_html_e('Open Amelia → Calendar, open the browser console, and run', 'jmdl-xtend-suite-for-amelia'); ?> <code>window.AACPSC.debug()</code>.</p></div>
        </div>
        <?php
    }

    private function render_activity_log_page() {
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only navigation or display filter; no state change.
        $username_search = (isset($_GET['activity_username']) && is_string($_GET['activity_username'])) ? sanitize_text_field(wp_unslash($_GET['activity_username'])) : '';
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only navigation or display filter; no state change.
        $role_search = (isset($_GET['activity_role']) && is_string($_GET['activity_role'])) ? sanitize_text_field(wp_unslash($_GET['activity_role'])) : '';
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only navigation or display filter; no state change.
        $reference_search = (isset($_GET['activity_reference']) && is_string($_GET['activity_reference'])) ? sanitize_text_field(wp_unslash($_GET['activity_reference'])) : '';
        $reference_search = preg_replace('/^\s*(?:reference\s*(?:number|no\.?)?\s*)?#?\s*/i', '', $reference_search);
        $reference_search = trim((string) $reference_search);
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only navigation or display filter; no state change.
        $action_search = (isset($_GET['activity_action']) && is_string($_GET['activity_action'])) ? sanitize_key(wp_unslash($_GET['activity_action'])) : '';
        $allowed_actions = array('booking_added', 'booking_edited', 'booking_deleted', 'status_changed');
        if (!in_array($action_search, $allowed_actions, true)) {
            $action_search = '';
        }

        $logs = $this->db->get_audit_logs(500, $username_search, $role_search, $reference_search, $action_search);
        $has_search = $username_search !== '' || $role_search !== '' || $reference_search !== '' || $action_search !== '';
        $action_labels = array(
            'booking_added' => __('Booking added', 'jmdl-xtend-suite-for-amelia'),
            'booking_edited' => __('Booking edited', 'jmdl-xtend-suite-for-amelia'),
            'booking_deleted' => __('Booking deleted', 'jmdl-xtend-suite-for-amelia'),
            'status_changed' => __('Status changed', 'jmdl-xtend-suite-for-amelia'),
        );
        ?>
        <div class="aacps-card">
            <div class="aacps-card-heading">
                <div>
                    <h2><?php esc_html_e('Amelia User Activity Log', 'jmdl-xtend-suite-for-amelia'); ?></h2>
                    <p class="description"><?php esc_html_e('Records booking actions performed by every logged-in WordPress user who has Amelia capabilities. Customer form submissions and background automation are excluded from this user audit trail.', 'jmdl-xtend-suite-for-amelia'); ?></p>
                </div>
                <?php $this->action_form('aacps_clear_logs', 'aacps_clear_logs', __('Clear Activity Logs', 'jmdl-xtend-suite-for-amelia'), 'button button-link-delete'); ?>
            </div>

            <form method="get" action="<?php echo esc_url(admin_url('admin.php')); ?>" class="aacps-activity-search-form">
                <input type="hidden" name="page" value="aacps-settings">
                <input type="hidden" name="tab" value="activity">
                <label>
                    <span><?php esc_html_e('Username', 'jmdl-xtend-suite-for-amelia'); ?></span>
                    <input type="search" name="activity_username" value="<?php echo esc_attr($username_search); ?>" placeholder="<?php esc_attr_e('Login or display name', 'jmdl-xtend-suite-for-amelia'); ?>">
                </label>
                <label>
                    <span><?php esc_html_e('User role', 'jmdl-xtend-suite-for-amelia'); ?></span>
                    <input type="search" name="activity_role" value="<?php echo esc_attr($role_search); ?>" placeholder="<?php esc_attr_e('Example: manager', 'jmdl-xtend-suite-for-amelia'); ?>">
                </label>
                <label>
                    <span><?php esc_html_e('Reference #', 'jmdl-xtend-suite-for-amelia'); ?></span>
                    <input type="search" name="activity_reference" value="<?php echo esc_attr($reference_search); ?>" placeholder="<?php esc_attr_e('Example: 341', 'jmdl-xtend-suite-for-amelia'); ?>">
                </label>
                <label>
                    <span><?php esc_html_e('Action', 'jmdl-xtend-suite-for-amelia'); ?></span>
                    <select name="activity_action">
                        <option value=""><?php esc_html_e('All actions', 'jmdl-xtend-suite-for-amelia'); ?></option>
                        <?php foreach ($action_labels as $key => $label) : ?>
                            <option value="<?php echo esc_attr($key); ?>" <?php selected($action_search, $key); ?>><?php echo esc_html($label); ?></option>
                        <?php endforeach; ?>
                    </select>
                </label>
                <div class="aacps-activity-search-actions">
                    <button type="submit" class="button button-primary"><?php esc_html_e('Search Activity', 'jmdl-xtend-suite-for-amelia'); ?></button>
                    <?php if ($has_search) : ?>
                        <a class="button" href="<?php echo esc_url(add_query_arg(array('page' => 'aacps-settings', 'tab' => 'activity'), admin_url('admin.php'))); ?>"><?php esc_html_e('Clear Search', 'jmdl-xtend-suite-for-amelia'); ?></a>
                    <?php endif; ?>
                </div>
            </form>

            <p class="aacps-activity-search-count">
                    <?php /* translators: %d: number of activity-log records shown. */ echo esc_html(sprintf(_n('%d activity record shown.', '%d activity records shown.', count($logs), 'jmdl-xtend-suite-for-amelia'), count($logs))); ?>
                <?php if (!$has_search) : ?>
                    <span><?php esc_html_e('Showing the latest 500 records.', 'jmdl-xtend-suite-for-amelia'); ?></span>
                <?php endif; ?>
            </p>

            <div class="aacps-table-wrap aacps-user-activity-table-wrap">
                <table class="widefat striped">
                    <thead><tr>
                        <th><?php esc_html_e('Date', 'jmdl-xtend-suite-for-amelia'); ?></th>
                        <th><?php esc_html_e('Reference #', 'jmdl-xtend-suite-for-amelia'); ?></th>
                        <th><?php esc_html_e('Action', 'jmdl-xtend-suite-for-amelia'); ?></th>
                        <th><?php esc_html_e('Username', 'jmdl-xtend-suite-for-amelia'); ?></th>
                        <th><?php esc_html_e('User role', 'jmdl-xtend-suite-for-amelia'); ?></th>
                        <th><?php esc_html_e('Details', 'jmdl-xtend-suite-for-amelia'); ?></th>
                    </tr></thead>
                    <tbody>
                    <?php if (empty($logs)) : ?>
                        <tr><td colspan="6"><?php esc_html_e('No matching Amelia user activity records were found. Only actions performed after installing this version can include username and role information.', 'jmdl-xtend-suite-for-amelia'); ?></td></tr>
                    <?php else : ?>
                        <?php foreach ($logs as $log) : ?>
                            <?php
                            $action = isset($action_labels[$log['action']]) ? $action_labels[$log['action']] : ucwords(str_replace('_', ' ', $log['action']));
                            $user_text = trim((string) $log['display_name']);
                            if ($user_text === '') {
                                $user_text = (string) $log['username'];
                            }
                            if ($log['username'] !== '' && $user_text !== $log['username']) {
                                $user_text .= ' (' . $log['username'] . ')';
                            }
                            $role_text = trim((string) $log['role_labels']);
                            if ($role_text === '') {
                                $role_text = trim((string) $log['user_roles']);
                            }
                            ?>
                            <tr>
                                <td><?php echo esc_html($log['created_at']); ?></td>
                                <td><?php echo esc_html($log['reference_number'] !== '' ? $log['reference_number'] : '—'); ?></td>
                                <td><span class="aacps-audit-action is-<?php echo esc_attr($log['action']); ?>"><?php echo esc_html($action); ?></span></td>
                                <td><?php echo esc_html($user_text !== '' ? $user_text : '—'); ?></td>
                                <td><?php echo esc_html($role_text !== '' ? $role_text : '—'); ?></td>
                                <td>
                                    <?php echo esc_html($log['details']); ?>
                                    <?php if (!empty($log['old_status']) || !empty($log['new_status'])) : ?>
                                        <div class="aacps-audit-status-change"><?php echo esc_html(trim($log['old_status'] . ' → ' . $log['new_status'], ' →')); ?></div>
                                    <?php endif; ?>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                    <?php endif; ?>
                    </tbody>
                </table>
            </div>
        </div>
        <?php
    }

    private function render_email_logs_page() {
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only navigation or display filter; no state change.
        $audience = (isset($_GET['audience']) && is_string($_GET['audience'])) ? sanitize_key(wp_unslash($_GET['audience'])) : 'admin';
        if (!in_array($audience, array('admin', 'customer'), true)) {
            $audience = 'admin';
        }

        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only navigation or display filter; no state change.
        $reference_search = (isset($_GET['reference']) && is_string($_GET['reference'])) ? sanitize_text_field(wp_unslash($_GET['reference'])) : '';
        $reference_search = preg_replace('/^\s*(?:reference\s*(?:number|no\.?)?\s*)?#?\s*/i', '', $reference_search);
        $reference_search = trim((string) $reference_search);
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only navigation or display filter; no state change.
        $email_search = (isset($_GET['email']) && is_string($_GET['email'])) ? sanitize_text_field(wp_unslash($_GET['email'])) : '';
        $email_search = trim((string) $email_search);

        // Any Submitted row older than the short grace period is an unresolved
        // attempt from an interrupted request or an older plugin release. Treat
        // it conservatively as Failed before rendering so the UI does not imply
        // a successful send without a final mailer result.
        $this->db->finalize_stale_submitted_email_logs(2);
        $email_logs = $this->db->get_email_logs($audience, 300, $reference_search, $email_search);
        ?>
        <div class="aacps-card">
            <div class="aacps-card-heading">
                <div>
                    <h2><?php esc_html_e('Email Logs', 'jmdl-xtend-suite-for-amelia'); ?></h2>
                    <p class="description"><?php esc_html_e('Sent means a send-success result was reported and the selected Amelia mailer passed its configuration preflight. Failed means the mailer reported a failure, the selected Outlook/SMTP/Mailgun configuration is incomplete, Amelia did not mark the notification as sent, or no final success confirmation was available. Sent does not prove inbox delivery because normal SMTP/Outlook sending does not provide per-recipient inbox-read confirmation. The Admin / Employee tab also includes recipients configured in Amelia Email Settings under Send all notifications to additional addresses. Email bodies are not stored.', 'jmdl-xtend-suite-for-amelia'); ?></p>
                </div>
                <?php $this->action_form('aacps_clear_email_logs', 'aacps_clear_email_logs', __('Clear Email Logs', 'jmdl-xtend-suite-for-amelia'), 'button button-link-delete'); ?>
            </div>

            <nav class="nav-tab-wrapper aacps-email-tabs">
                <?php
                foreach (array('admin' => __('Admin / Employee', 'jmdl-xtend-suite-for-amelia'), 'customer' => __('Customer', 'jmdl-xtend-suite-for-amelia')) as $slug => $label) {
                    $tab_args = array('page' => 'aacps-settings', 'tab' => 'email-logs', 'audience' => $slug);
                    if ($reference_search !== '') {
                        $tab_args['reference'] = $reference_search;
                    }
                    if ($email_search !== '') {
                        $tab_args['email'] = $email_search;
                    }
                    $url = add_query_arg($tab_args, admin_url('admin.php'));
                    $class = 'nav-tab' . ($audience === $slug ? ' nav-tab-active' : '');
                    echo '<a class="' . esc_attr($class) . '" href="' . esc_url($url) . '">' . esc_html($label) . '</a>';
                }
                ?>
            </nav>

            <form method="get" action="<?php echo esc_url(admin_url('admin.php')); ?>" class="aacps-email-search-form">
                <input type="hidden" name="page" value="aacps-settings">
                <input type="hidden" name="tab" value="email-logs">
                <input type="hidden" name="audience" value="<?php echo esc_attr($audience); ?>">
                <label>
                    <span><?php esc_html_e('Reference #', 'jmdl-xtend-suite-for-amelia'); ?></span>
                    <input type="search" name="reference" value="<?php echo esc_attr($reference_search); ?>" placeholder="<?php esc_attr_e('Example: 341', 'jmdl-xtend-suite-for-amelia'); ?>">
                </label>
                <label>
                    <span><?php esc_html_e('Email', 'jmdl-xtend-suite-for-amelia'); ?></span>
                    <input type="search" name="email" value="<?php echo esc_attr($email_search); ?>" placeholder="<?php esc_attr_e('Recipient, CC, or BCC', 'jmdl-xtend-suite-for-amelia'); ?>">
                </label>
                <button type="submit" class="button button-primary"><?php esc_html_e('Search Email Logs', 'jmdl-xtend-suite-for-amelia'); ?></button>
                <?php if ($reference_search !== '' || $email_search !== '') : ?>
                    <?php $clear_url = add_query_arg(array('page' => 'aacps-settings', 'tab' => 'email-logs', 'audience' => $audience), admin_url('admin.php')); ?>
                    <a class="button" href="<?php echo esc_url($clear_url); ?>"><?php esc_html_e('Clear Search', 'jmdl-xtend-suite-for-amelia'); ?></a>
                            <span class="aacps-email-search-count"><?php /* translators: %d: number of matching email-log records. */ echo esc_html(sprintf(_n('%d matching record', '%d matching records', count($email_logs), 'jmdl-xtend-suite-for-amelia'), count($email_logs))); ?></span>
                <?php endif; ?>
            </form>

            <div class="aacps-table-wrap aacps-email-log-wrap">
                <table class="widefat striped aacps-email-log-table">
                    <thead><tr>
                        <th><?php esc_html_e('Timestamp', 'jmdl-xtend-suite-for-amelia'); ?></th>
                        <th><?php esc_html_e('Result', 'jmdl-xtend-suite-for-amelia'); ?></th>
                        <th><?php esc_html_e('Reference #', 'jmdl-xtend-suite-for-amelia'); ?></th>
                        <th><?php esc_html_e('Recipient', 'jmdl-xtend-suite-for-amelia'); ?></th>
                        <th><?php esc_html_e('Subject', 'jmdl-xtend-suite-for-amelia'); ?></th>
                    </tr></thead>
                    <tbody>
                    <?php if (empty($email_logs)) : ?>
                        <tr><td colspan="5"><?php esc_html_e('No email records yet for this tab.', 'jmdl-xtend-suite-for-amelia'); ?></td></tr>
                    <?php else : ?>
                        <?php foreach ($email_logs as $mail) : ?>
                            <?php
                            $mail_status = isset($mail['delivery_status']) ? sanitize_key((string) $mail['delivery_status']) : 'failed';
                            $mail_error = isset($mail['error_message']) ? (string) $mail['error_message'] : '';
                            if ($mail_status === 'submitted') {
                                // Submitted is only an internal pre-send state. If it is ever
                                // visible on a later admin request, no final success result was
                                // captured, so present it conservatively as Failed.
                                $mail_status = 'failed';
                                if (trim($mail_error) === '') {
                                    $mail_error = __('No final send-success confirmation was captured for this email attempt.', 'jmdl-xtend-suite-for-amelia');
                                }
                            }
                            ?>
                            <tr>
                                <td><?php echo esc_html($mail['created_at']); ?></td>
                                <td><span class="aacps-mail-status is-<?php echo esc_attr($mail_status); ?>"<?php if ($mail_status === 'failed' && trim($mail_error) !== '') : ?> title="<?php echo esc_attr($mail_error); ?>"<?php endif; ?>><?php echo esc_html(ucfirst($mail_status)); ?></span></td>
                                <?php
                                $mail_reference = isset($mail['reference_number']) ? trim((string) $mail['reference_number']) : '';
                                if (in_array(strtolower($mail_reference), array('', 'no', 'no.', 'number', 'number.', 'n/a', 'na'), true) && !empty($mail['customer_booking_id'])) {
                                    $mail_reference = (string) absint($mail['customer_booking_id']);
                                }
                                ?>
                                <td><strong><?php echo esc_html($mail_reference !== '' ? $mail_reference : '—'); ?></strong></td>
                                                    <td><?php echo esc_html($mail['recipient']); ?><?php if (!empty($mail['bcc'])) : ?><br><small><?php /* translators: %s: BCC recipient addresses. */ echo esc_html(sprintf(__('BCC: %s', 'jmdl-xtend-suite-for-amelia'), $mail['bcc'])); ?></small><?php endif; ?></td>
                                <td><?php echo esc_html($mail['subject']); ?></td>
                            </tr>
                        <?php endforeach; ?>
                    <?php endif; ?>
                    </tbody>
                </table>
            </div>
        </div>
        <?php
    }

    private function checkbox($key, $label, array $settings, $description = '') {
        ?>
        <label class="aacps-check">
            <input type="checkbox" name="aacps[<?php echo esc_attr($key); ?>]" value="1" <?php checked(!empty($settings[$key])); ?>>
            <span><strong><?php echo esc_html($label); ?></strong><?php if ($description) : ?><small><?php echo esc_html($description); ?></small><?php endif; ?></span>
        </label>
        <?php
    }

    private function action_form($action, $nonce, $label, $class) {
        ?>
        <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>" class="aacps-action-form">
            <input type="hidden" name="action" value="<?php echo esc_attr($action); ?>">
            <?php wp_nonce_field($nonce); ?>
            <button type="submit" class="<?php echo esc_attr($class); ?>"><?php echo esc_html($label); ?></button>
        </form>
        <?php
    }

    private function next_run_text() {
        $timestamp = wp_next_scheduled(AACPS_Cron::HOOK);
        if (!$timestamp) {
            return __('Not scheduled', 'jmdl-xtend-suite-for-amelia');
        }
        return wp_date('Y-m-d H:i:s', $timestamp, wp_timezone());
    }

    private function render_notice() {
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Display-only redirect notice; does not perform the reported action.
        $notice = (isset($_GET['aacps_notice']) && is_string($_GET['aacps_notice'])) ? sanitize_key(wp_unslash($_GET['aacps_notice'])) : '';
        if (!$notice) {
            return;
        }

        $message = '';
        if ($notice === 'settings_saved') {
            $message = __('Settings saved.', 'jmdl-xtend-suite-for-amelia');
        } elseif ($notice === 'auto_cancel_settings_saved') {
            $message = __('Auto-Cancel settings saved.', 'jmdl-xtend-suite-for-amelia');
        } elseif ($notice === 'notification_settings_saved') {
            $message = __('Employee notification settings saved.', 'jmdl-xtend-suite-for-amelia');
        } elseif ($notice === 'maintenance_settings_saved') {
            $message = __('Booking maintenance settings saved.', 'jmdl-xtend-suite-for-amelia');
        } elseif ($notice === 'calendar_settings_saved') {
            $message = __('Calendar color settings saved.', 'jmdl-xtend-suite-for-amelia');
        } elseif ($notice === 'shared_extras_saved') {
            $message = __('Shared Extra Inventory settings saved and linked Amelia Extra prices/maximum quantities synchronized.', 'jmdl-xtend-suite-for-amelia');
        } elseif ($notice === 'shared_extras_saved_with_warning') {
            $message = __('Shared Extra Inventory settings saved. Review the synchronization warning shown on the Shared Extras tab.', 'jmdl-xtend-suite-for-amelia');
        } elseif ($notice === 'logs_cleared') {
            $message = __('Activity logs cleared.', 'jmdl-xtend-suite-for-amelia');
        } elseif ($notice === 'email_logs_cleared') {
            $message = __('Email logs cleared.', 'jmdl-xtend-suite-for-amelia');
        } elseif ($notice === 'automation_unlocked') {
            $message = __('Production Safety Lock removed. Test mode remains unchanged; review it before enabling live writes.', 'jmdl-xtend-suite-for-amelia');
        } elseif ($notice === 'automation_locked') {
            $message = __('Production Safety Lock enabled. All Amelia booking/payment writes are paused.', 'jmdl-xtend-suite-for-amelia');
        } elseif ($notice === 'reconcile_preview') {
            // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Display-only redirect notice; does not perform the reported action.
            $paid = (isset($_GET['aacps_approved_to_paid']) && is_string($_GET['aacps_approved_to_paid'])) ? absint($_GET['aacps_approved_to_paid']) : 0;
            // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Display-only redirect notice; does not perform the reported action.
            $approved = (isset($_GET['aacps_paid_to_approved']) && is_string($_GET['aacps_paid_to_approved'])) ? absint($_GET['aacps_paid_to_approved']) : 0;
            /* translators: 1: Approved-to-Paid candidate count, 2: Paid-to-Approved candidate count. */
            $message = sprintf(__('Read-only repair preview created. Approved→Paid: %1$d; Paid→Approved: %2$d. No records were changed.', 'jmdl-xtend-suite-for-amelia'), $paid, $approved);
        } elseif ($notice === 'auto_cancel_preview') {
            // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Display-only redirect notice; does not perform the reported action.
            $cancel = (isset($_GET['aacps_cancel']) && is_string($_GET['aacps_cancel'])) ? absint($_GET['aacps_cancel']) : 0;
            // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Display-only redirect notice; does not perform the reported action.
            $protected = (isset($_GET['aacps_protected']) && is_string($_GET['aacps_protected'])) ? absint($_GET['aacps_protected']) : 0;
            /* translators: 1: bookings that would be canceled, 2: protected bookings. */
            $message = sprintf(__('Read-only auto-cancel preview created. Would cancel: %1$d; protected: %2$d. No bookings were changed.', 'jmdl-xtend-suite-for-amelia'), $cancel, $protected);
        } elseif ($notice === 'reconcile_done') {
            // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Display-only redirect notice; does not perform the reported action.
            $paid = (isset($_GET['aacps_approved_to_paid']) && is_string($_GET['aacps_approved_to_paid'])) ? absint($_GET['aacps_approved_to_paid']) : 0;
            // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Display-only redirect notice; does not perform the reported action.
            $approved = (isset($_GET['aacps_paid_to_approved']) && is_string($_GET['aacps_paid_to_approved'])) ? absint($_GET['aacps_paid_to_approved']) : 0;
            // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Display-only redirect notice; does not perform the reported action.
            $skipped = (isset($_GET['aacps_skipped']) && is_string($_GET['aacps_skipped'])) ? absint($_GET['aacps_skipped']) : 0;
            // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Display-only redirect notice; does not perform the reported action.
            $deferred = (isset($_GET['aacps_deferred']) && is_string($_GET['aacps_deferred'])) ? absint($_GET['aacps_deferred']) : 0;
            /* translators: 1: Approved-to-Paid changes, 2: Paid-to-Approved changes, 3: deferred count, 4: skipped count. */
            $message = sprintf(__('Previewed reconciliation finished. Approved→Paid: %1$d; Paid→Approved: %2$d; deferred by the per-run safety cap: %3$d; skipped after revalidation: %4$d.', 'jmdl-xtend-suite-for-amelia'), $paid, $approved, $deferred, $skipped);
        } elseif ($notice === 'auto_cancel_done') {
            // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Display-only redirect notice; does not perform the reported action.
            $canceled = (isset($_GET['aacps_canceled']) && is_string($_GET['aacps_canceled'])) ? absint($_GET['aacps_canceled']) : 0;
            // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Display-only redirect notice; does not perform the reported action.
            $protected = (isset($_GET['aacps_protected']) && is_string($_GET['aacps_protected'])) ? absint($_GET['aacps_protected']) : 0;
            // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Display-only redirect notice; does not perform the reported action.
            $skipped = (isset($_GET['aacps_skipped']) && is_string($_GET['aacps_skipped'])) ? absint($_GET['aacps_skipped']) : 0;
            /* translators: 1: canceled bookings, 2: protected bookings, 3: skipped bookings. */
            $message = sprintf(__('Previewed auto-cancel finished. Canceled: %1$d; protected: %2$d; skipped after revalidation: %3$d.', 'jmdl-xtend-suite-for-amelia'), $canceled, $protected, $skipped);
        }

        if ($message) {
            echo '<div class="notice notice-success is-dismissible"><p>' . esc_html($message) . '</p></div>';
        }
    }
}
