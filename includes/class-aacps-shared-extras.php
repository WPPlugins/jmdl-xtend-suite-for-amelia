<?php

if (!defined('ABSPATH')) {
    exit;
}

/**
 * Shared inventory pools for Amelia Extras.
 *
 * Amelia Extras remain the customer-facing pricing/quantity entity. Xtend Suite
 * groups multiple service-specific Amelia extras into one time-based stock pool,
 * synchronizes the configured unit price / max quantity to those linked extras,
 * and validates overlapping bookings before Amelia writes them.
 */
class AACPS_Shared_Extras {
    const OPTION = 'aacps_shared_extras';

    /** @var AACPS_DB */
    private $db;

    /** @var array<string,bool> */
    private $held_locks = array();

    public function __construct(AACPS_DB $db) {
        $this->db = $db;
    }

    public static function defaults() {
        return array(
            'enabled' => 0,
            'date_first' => 1,
            // Keep the enhanced Duration flow opt-in so existing
            // live sites remain on Amelia's native Date & Time layout until
            // the administrator explicitly enables the new experience.
            'enhanced_duration_flow' => 0,
            'pools' => array(),
        );
    }

    public static function get_settings() {
        $saved = get_option(self::OPTION, array());
        if (!is_array($saved)) {
            $saved = array();
        }
        $settings = wp_parse_args($saved, self::defaults());
        if (!isset($settings['pools']) || !is_array($settings['pools'])) {
            $settings['pools'] = array();
        }

        // Compatibility guard for pools saved by older Xtend Suite builds.
        // Shared Extras originally treated both Pending and Approved bookings as
        // inventory-consuming. Some legacy option rows pre-date the per-pool
        // status flags; treating a missing key as false can therefore make a
        // Pending booking disappear from stock calculations after an upgrade.
        // Only fill genuinely missing keys. Explicit administrator choices (0)
        // remain untouched.
        foreach ($settings['pools'] as &$pool) {
            if (!is_array($pool)) {
                continue;
            }
            if (!array_key_exists('count_pending', $pool)) {
                $pool['count_pending'] = 1;
            }
            if (!array_key_exists('count_approved', $pool)) {
                $pool['count_approved'] = 1;
            }
        }
        unset($pool);

        return $settings;
    }

    public function register_hooks() {
        add_action('admin_post_aacps_save_shared_extras', array($this, 'save_settings'));
        add_action('init', array($this, 'maybe_resync_linked_extras'), 20);

        // Official Amelia booking filters. Server-side validation is the source
        // of truth, including payment flows where Amelia's JS beforeBooking hook
        // is not available (notably WooCommerce and Mollie).
        add_filter('amelia_before_booking_added_filter', array($this, 'validate_new_booking'), 5, 1);
        add_filter('amelia_before_appointment_added_filter', array($this, 'validate_appointment_added'), 5, 3);
        add_filter('amelia_before_appointment_booking_saved_filter', array($this, 'validate_booking_saved'), 5, 3);
        add_filter('amelia_before_appointment_updated_filter', array($this, 'validate_appointment_updated'), 5, 3);
        add_action('amelia_before_appointment_status_updated', array($this, 'validate_status_change'), 5, 2);

        add_action('amelia_after_booking_added', array($this, 'release_locks'), 999, 1);
        add_action('amelia_after_appointment_added', array($this, 'release_locks'), 999, 3);
        add_action('amelia_after_appointment_status_updated', array($this, 'release_locks'), 999, 2);
        add_action('amelia_after_appointment_booking_saved', array($this, 'release_locks'), 999, 3);
        add_action('amelia_after_appointment_updated', array($this, 'release_locks'), 999, 5);
        add_action('shutdown', array($this, 'release_locks'), 999);

        add_action('wp_enqueue_scripts', array($this, 'enqueue_frontend'));
        add_action('wp_ajax_aacps_shared_extra_check', array($this, 'ajax_check'));
        add_action('wp_ajax_nopriv_aacps_shared_extra_check', array($this, 'ajax_check'));
    }

    /**
     * Return Amelia service IDs that actually have at least one Extra.
     *
     * Date-first navigation is useful anywhere an Extras step exists, not only
     * for services linked to a shared inventory pool. This preserves the configurable
     * flow used on the demo site (Date & Time -> Extras) for services such as
     * preselected services, while services with no Extras (for example a
     * service without Extras) stay on Amelia's native step order.
     */
    private function date_first_service_ids() {
        $service_ids = array();
        foreach ($this->get_amelia_extras() as $extra) {
            $service_id = isset($extra['service_id']) ? absint($extra['service_id']) : 0;
            if ($service_id) {
                $service_ids[$service_id] = true;
            }
        }

        return array_values(array_map('absint', array_keys($service_ids)));
    }

    public function enqueue_frontend() {
        $settings = self::get_settings();
        if (empty($settings['enabled']) || empty($settings['pools'])) {
            return;
        }

        wp_enqueue_style(
            'aacps-shared-extras',
            AACPS_URL . 'assets/shared-extras.css',
            array(),
            AACPS_VERSION
        );

        wp_enqueue_script(
            'aacps-shared-extras',
            AACPS_URL . 'assets/shared-extras.js',
            array(),
            AACPS_VERSION,
            true
        );
        wp_localize_script('aacps-shared-extras', 'AACPS_SHARED_EXTRAS', array(
            'ajaxUrl' => admin_url('admin-ajax.php'),
            'nonce' => wp_create_nonce('aacps_shared_extra_check'),
            'dateFirst' => !empty($settings['date_first']),
            'dateFirstServiceIds' => $this->date_first_service_ids(),
            'enhancedDurationFlow' => !empty($settings['enhanced_duration_flow']),
            'genericError' => __('The selected extra quantity is no longer available for this appointment time. Please adjust your extras and try again.', 'jmdl-xtend-suite-for-amelia'),
            'availabilityLabel' => __('Available :', 'jmdl-xtend-suite-for-amelia'),
            'durationSelectLabel' => __('Select Duration', 'jmdl-xtend-suite-for-amelia'),
            // Amelia stores appointment times in UTC, while the customer-facing
            // booking form shows wall-clock time. The frontend sends the site
            // timezone with stock-only checks so those wall-clock values can be
            // normalized before comparing them with Amelia appointment rows.
            'siteTimeZone' => wp_timezone_string(),
            'pools' => array_values(array_map(function ($pool) {
                return array(
                    'id' => isset($pool['id']) ? (string) $pool['id'] : '',
                    'name' => isset($pool['name']) ? (string) $pool['name'] : '',
                    'total' => isset($pool['quantity']) ? absint($pool['quantity']) : 0,
                    'extraIds' => isset($pool['extra_ids']) && is_array($pool['extra_ids'])
                        ? array_values(array_map('absint', $pool['extra_ids']))
                        : array(),
                );
            }, (array) $settings['pools'])),
        ));


        if (!empty($settings['date_first']) && !empty($settings['enhanced_duration_flow'])) {
            wp_enqueue_script(
                'aacps-enhanced-duration-flow',
                AACPS_URL . 'assets/enhanced-duration-flow.js',
                array('aacps-shared-extras'),
                AACPS_VERSION,
                true
            );
        }
    }

    public function save_settings() {
        if (!current_user_can('manage_options')) {
            wp_die(esc_html__('You are not allowed to manage Shared Extras.', 'jmdl-xtend-suite-for-amelia'));
        }
        check_admin_referer('aacps_save_shared_extras');

        $raw = isset($_POST['aacps_shared_extras']) && is_array($_POST['aacps_shared_extras'])
            ? map_deep(wp_unslash($_POST['aacps_shared_extras']), 'sanitize_text_field')
            : array();

        $settings = array(
            'enabled' => !empty($raw['enabled']) ? 1 : 0,
            'date_first' => !empty($raw['date_first']) ? 1 : 0,
            'enhanced_duration_flow' => !empty($raw['enhanced_duration_flow']) ? 1 : 0,
            'pools' => array(),
        );

        $seen_extra_ids = array();
        $sync_errors = array();
        $rows = isset($raw['pools']) && is_array($raw['pools']) ? $raw['pools'] : array();

        foreach ($rows as $row) {
            if (!is_array($row)) {
                continue;
            }

            $name = isset($row['name']) && is_string($row['name']) ? sanitize_text_field($row['name']) : '';
            $quantity = isset($row['quantity']) && is_numeric($row['quantity']) ? max(1, min(9999, absint($row['quantity']))) : 1;
            $price = isset($row['price']) && is_numeric($row['price']) ? max(0, round((float) $row['price'], 2)) : 0.0;
            $extra_ids = isset($row['extra_ids']) && is_array($row['extra_ids'])
                ? array_values(array_unique(array_filter(array_map('absint', array_filter($row['extra_ids'], 'is_numeric')))))
                : array();

            if ($name === '' && empty($extra_ids)) {
                continue;
            }
            if ($name === '') {
                $name = __('Shared Extra', 'jmdl-xtend-suite-for-amelia');
            }
            if (empty($extra_ids)) {
                continue;
            }

            // One Amelia Extra can belong to only one shared pool. This keeps
            // availability calculations deterministic and prevents double count.
            $deduped = array();
            foreach ($extra_ids as $extra_id) {
                if (isset($seen_extra_ids[$extra_id])) {
                    continue;
                }
                $seen_extra_ids[$extra_id] = true;
                $deduped[] = $extra_id;
            }
            if (empty($deduped)) {
                continue;
            }

            $pool = array(
                'id' => !empty($row['id']) && is_string($row['id']) ? sanitize_key($row['id']) : $this->new_pool_id(),
                'name' => $name,
                'quantity' => $quantity,
                'price' => $price,
                'extra_ids' => $deduped,
                'count_pending' => !empty($row['count_pending']) ? 1 : 0,
                'count_approved' => !empty($row['count_approved']) ? 1 : 0,
            );

            if (empty($pool['count_pending']) && empty($pool['count_approved'])) {
                // Safe default: if both are accidentally unchecked, Approved
                // still consumes inventory rather than allowing overbooking.
                $pool['count_approved'] = 1;
            }

            $settings['pools'][] = $pool;
            if (!empty($settings['enabled'])) {
                $result = $this->sync_pool_to_amelia($pool);
                if (is_wp_error($result)) {
                    $sync_errors[] = $name . ': ' . $result->get_error_message();
                }
            }
        }

        update_option(self::OPTION, $settings, false);
        if (empty($sync_errors)) {
            update_option('aacps_shared_extras_synced_version', AACPS_VERSION, false);
            update_option('aacps_shared_extras_sync_attempt_version', AACPS_VERSION, false);
        } else {
            delete_option('aacps_shared_extras_synced_version');
            delete_option('aacps_shared_extras_sync_attempt_version');
        }

        $args = array(
            'page' => 'aacps-settings',
            'tab' => 'shared-extras',
            'aacps_notice' => empty($sync_errors) ? 'shared_extras_saved' : 'shared_extras_saved_with_warning',
        );
        if (!empty($sync_errors)) {
            set_transient('aacps_shared_extras_save_warning_' . get_current_user_id(), $sync_errors, 2 * MINUTE_IN_SECONDS);
        }

        wp_safe_redirect(add_query_arg($args, admin_url('admin.php')));
        exit;
    }

    /**
     * Re-sync linked Amelia Extras once after an Xtend Suite upgrade.
     *
     * This is intentionally version-gated so live sites do not run UPDATE
     * statements on every request. It also repairs cases where one linked service
     * still has an older Amelia maxQuantity (for example 4) while the shared pool
     * is configured as 8.
     */
    public function maybe_resync_linked_extras() {
        if ((string) get_option('aacps_shared_extras_synced_version', '') === (string) AACPS_VERSION) {
            return;
        }
        if ((string) get_option('aacps_shared_extras_sync_attempt_version', '') === (string) AACPS_VERSION) {
            return;
        }

        // Mark the attempt before touching Amelia tables so a schema or database
        // error cannot cause repeated UPDATE attempts on every public request.
        update_option('aacps_shared_extras_sync_attempt_version', AACPS_VERSION, false);

        $settings = self::get_settings();
        if (empty($settings['enabled']) || empty($settings['pools'])) {
            update_option('aacps_shared_extras_synced_version', AACPS_VERSION, false);
            return;
        }

        $ok = true;
        foreach ((array) $settings['pools'] as $pool) {
            $result = $this->sync_pool_to_amelia((array) $pool);
            if (is_wp_error($result)) {
                $ok = false;
                break;
            }
        }

        if ($ok) {
            update_option('aacps_shared_extras_synced_version', AACPS_VERSION, false);
        }
    }

    private function new_pool_id() {
        return 'pool_' . strtolower(wp_generate_password(10, false, false));
    }

    /**
     * Keep Amelia as the native checkout/price engine. The pool's unit price and
     * total stock are mirrored to every linked service-specific Amelia Extra.
     */
    private function sync_pool_to_amelia(array $pool) {
        global $wpdb;

        $table = $this->db->table('extras');
        if (!$this->db->table_exists($table)) {
            return new WP_Error('missing_extras_table', __('Amelia extras table was not found.', 'jmdl-xtend-suite-for-amelia'));
        }

        $id_col = $this->db->actual_column($table, 'id');
        $price_col = $this->db->actual_column($table, 'price');
        $max_col = $this->db->actual_column($table, 'maxQuantity');
        if (!$id_col || !$price_col || !$max_col) {
            return new WP_Error('extras_schema', __('Amelia Extra price/max-quantity columns were not detected.', 'jmdl-xtend-suite-for-amelia'));
        }

        foreach ((array) $pool['extra_ids'] as $extra_id) {
            $updated = $wpdb->update(
                $table,
                array(
                    $price_col => (float) $pool['price'],
                    $max_col => absint($pool['quantity']),
                ),
                array($id_col => absint($extra_id)),
                array('%f', '%d'),
                array('%d')
            );
            if ($updated === false) {
                return new WP_Error('extras_update', $wpdb->last_error ? $wpdb->last_error : __('Could not synchronize a linked Amelia Extra.', 'jmdl-xtend-suite-for-amelia'));
            }
        }

        return true;
    }

    public function get_amelia_extras() {
        global $wpdb;

        $extras = $this->db->table('extras');
        $services = $this->db->table('services');
        if (!$this->db->table_exists($extras)) {
            return array();
        }

        $id_col = $this->db->actual_column($extras, 'id');
        $name_col = $this->db->actual_column($extras, 'name');
        $price_col = $this->db->actual_column($extras, 'price');
        $max_col = $this->db->actual_column($extras, 'maxQuantity');
        $service_col = $this->db->actual_column($extras, 'serviceId');
        if (!$id_col || !$name_col || !$service_col) {
            return array();
        }

        $rows = (array) $wpdb->get_results(
            $wpdb->prepare('SELECT * FROM %i ORDER BY %i ASC', $extras, $name_col),
            ARRAY_A
        );
        if (empty($rows)) {
            return array();
        }

        $service_names = array();
        if ($this->db->table_exists($services)) {
            $service_id_col = $this->db->actual_column($services, 'id');
            $service_name_col = $this->db->actual_column($services, 'name');
            if ($service_id_col && $service_name_col) {
                foreach ((array) $wpdb->get_results(
                    $wpdb->prepare('SELECT %i AS id, %i AS name FROM %i', $service_id_col, $service_name_col, $services),
                    ARRAY_A
                ) as $service) {
                    $service_id = !empty($service['id']) ? absint($service['id']) : 0;
                    if ($service_id) {
                        $service_names[$service_id] = isset($service['name']) ? (string) $service['name'] : '';
                    }
                }
            }
        }

        $result = array();
        foreach ($rows as $row) {
            $id = !empty($row[$id_col]) ? absint($row[$id_col]) : 0;
            $service_id = !empty($row[$service_col]) ? absint($row[$service_col]) : 0;
            if (!$id) {
                continue;
            }
            $result[] = array(
                'id' => $id,
                'name' => isset($row[$name_col]) ? (string) $row[$name_col] : '',
                'service_id' => $service_id,
                'price' => ($price_col && isset($row[$price_col])) ? (float) $row[$price_col] : 0.0,
                'max_quantity' => ($max_col && isset($row[$max_col])) ? absint($row[$max_col]) : 1,
                'service_name' => isset($service_names[$service_id]) ? $service_names[$service_id] : '',
            );
        }

        usort($result, static function ($left, $right) {
            $left_key = strtolower((string) $left['service_name'] . "\0" . (string) $left['name']);
            $right_key = strtolower((string) $right['service_name'] . "\0" . (string) $right['name']);
            return strcmp($left_key, $right_key);
        });
        return $result;
    }

    public function render_page() {
        $settings = self::get_settings();
        $extras = $this->get_amelia_extras();
        $warning_key = 'aacps_shared_extras_save_warning_' . get_current_user_id();
        $warnings = get_transient($warning_key);
        if ($warnings) {
            delete_transient($warning_key);
        }
        ?>
        <div class="aacps-card aacps-shared-extras-card">
            <h2><?php esc_html_e('Shared Extra Inventory', 'jmdl-xtend-suite-for-amelia'); ?></h2>
            <p class="description">
                <?php esc_html_e('Group service-specific Amelia Extras into one time-based inventory pool. A booking that uses one linked Extra reduces the quantity available to every other linked Extra during overlapping appointment times.', 'jmdl-xtend-suite-for-amelia'); ?>
            </p>
            <p class="description">
                <strong><?php esc_html_e('Pricing:', 'jmdl-xtend-suite-for-amelia'); ?></strong>
                <?php esc_html_e('The price entered here is synchronized to each linked Amelia Extra, so Amelia continues to display and calculate the extra price natively. The shared quantity is also synchronized as Amelia\'s per-booking maximum. Shared quantity is the total physical stock and is not divided by the number of linked services.', 'jmdl-xtend-suite-for-amelia'); ?>
            </p>

            <?php if (!empty($warnings) && is_array($warnings)) : ?>
                <div class="notice notice-warning inline"><p><strong><?php esc_html_e('Saved with synchronization warning:', 'jmdl-xtend-suite-for-amelia'); ?></strong><br><?php echo esc_html(implode(' | ', $warnings)); ?></p></div>
            <?php endif; ?>

            <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>" id="aacps-shared-extras-form">
                <input type="hidden" name="action" value="aacps_save_shared_extras">
                <?php wp_nonce_field('aacps_save_shared_extras'); ?>

                <label class="aacps-check">
                    <input type="checkbox" name="aacps_shared_extras[enabled]" value="1" <?php checked(!empty($settings['enabled'])); ?>>
                    <span>
                        <strong><?php esc_html_e('Enable Shared Extra Inventory', 'jmdl-xtend-suite-for-amelia'); ?></strong>
                        <small><?php esc_html_e('Disabled by default. Existing Amelia bookings are not changed when this feature is enabled.', 'jmdl-xtend-suite-for-amelia'); ?></small>
                    </span>
                </label>

                <label class="aacps-check">
                    <input type="checkbox" name="aacps_shared_extras[date_first]" value="1" <?php checked(!empty($settings['date_first'])); ?>>
                    <span>
                        <strong><?php esc_html_e('Choose Date & Time before Extras', 'jmdl-xtend-suite-for-amelia'); ?></strong>
                        <small><?php esc_html_e('Recommended for shared inventory. Xtend Suite lets the customer choose the appointment slot first, then returns to Extras and shows the quantity available for that selected time.', 'jmdl-xtend-suite-for-amelia'); ?></small>
                    </span>
                </label>

                <label class="aacps-check">
                    <input type="checkbox" name="aacps_shared_extras[enhanced_duration_flow]" value="1" <?php checked(!empty($settings['enhanced_duration_flow'])); ?>>
                    <span>
                        <strong><?php esc_html_e('Enhanced Duration Flow', 'jmdl-xtend-suite-for-amelia'); ?></strong>
                        <small><?php esc_html_e('Opt-in preview. On Amelia 9.8, Duration is placed directly below the calendar. After a date is selected, Xtend Suite keeps Duration in view during Amelia\'s native transition so customers see it before choosing a time. Duration selection, time-slot refresh, pricing, Back navigation, and Continue validation remain native to Amelia.', 'jmdl-xtend-suite-for-amelia'); ?></small>
                    </span>
                </label>

                <?php if (empty($extras)) : ?>
                    <div class="notice notice-info inline"><p><?php esc_html_e('No Amelia Extras were detected. Create the service Extras in Amelia first, then return here to link them into shared pools.', 'jmdl-xtend-suite-for-amelia'); ?></p></div>
                <?php endif; ?>

                <div id="aacps-shared-extra-pools">
                    <?php
                    $index = 0;
                    foreach ($settings['pools'] as $pool) {
                        $this->render_pool($index++, $pool, $extras);
                    }
                    ?>
                </div>

                <p>
                    <button type="button" class="button" id="aacps-add-shared-extra" <?php disabled(empty($extras)); ?>><?php esc_html_e('+ Add Shared Extra', 'jmdl-xtend-suite-for-amelia'); ?></button>
                </p>

                <script type="text/template" id="aacps-shared-extra-template">
                    <?php $this->render_pool('__INDEX__', array(), $extras); ?>
                </script>

                <p class="submit">
                    <button type="submit" class="button button-primary"><?php esc_html_e('Save Shared Extras', 'jmdl-xtend-suite-for-amelia'); ?></button>
                </p>
            </form>
        </div>
        <?php
    }

    private function render_pool($index, array $pool, array $extras) {
        $pool = wp_parse_args($pool, array(
            'id' => '',
            'name' => '',
            'quantity' => 1,
            'price' => 0,
            'extra_ids' => array(),
            'count_pending' => 1,
            'count_approved' => 1,
        ));
        $selected = array_map('absint', (array) $pool['extra_ids']);
        $name_prefix = 'aacps_shared_extras[pools][' . $index . ']';
        ?>
        <div class="aacps-shared-extra-pool">
            <input type="hidden" name="<?php echo esc_attr($name_prefix); ?>[id]" value="<?php echo esc_attr($pool['id']); ?>">
            <div class="aacps-shared-extra-pool-head">
                <strong class="aacps-shared-extra-title"><?php echo esc_html($pool['name'] !== '' ? $pool['name'] : __('New Shared Extra', 'jmdl-xtend-suite-for-amelia')); ?></strong>
                <button type="button" class="button-link-delete aacps-remove-shared-extra"><?php esc_html_e('Remove', 'jmdl-xtend-suite-for-amelia'); ?></button>
            </div>

            <div class="aacps-inline-fields">
                <label class="aacps-field">
                    <span><?php esc_html_e('Name', 'jmdl-xtend-suite-for-amelia'); ?></span>
                    <input type="text" name="<?php echo esc_attr($name_prefix); ?>[name]" value="<?php echo esc_attr($pool['name']); ?>" placeholder="<?php echo esc_attr__('Equipment item', 'jmdl-xtend-suite-for-amelia'); ?>" maxlength="120" required>
                </label>
                <label class="aacps-field">
                    <span><?php esc_html_e('Shared quantity', 'jmdl-xtend-suite-for-amelia'); ?></span>
                    <input type="number" min="1" max="9999" step="1" name="<?php echo esc_attr($name_prefix); ?>[quantity]" value="<?php echo esc_attr(absint($pool['quantity'])); ?>" required>
                    <small><?php esc_html_e('Total physical units shared by all linked services for the same overlapping time. The quantity is not divided per service: when nothing overlaps, one linked service may use up to the full configured stock.', 'jmdl-xtend-suite-for-amelia'); ?></small>
                </label>
                <label class="aacps-field">
                    <span><?php esc_html_e('Price per unit', 'jmdl-xtend-suite-for-amelia'); ?></span>
                    <input type="number" min="0" step="0.01" name="<?php echo esc_attr($name_prefix); ?>[price]" value="<?php echo esc_attr(number_format((float) $pool['price'], 2, '.', '')); ?>" required>
                    <small><?php esc_html_e('Synchronized to every linked Amelia Extra.', 'jmdl-xtend-suite-for-amelia'); ?></small>
                </label>
            </div>

            <div class="aacps-shared-extra-statuses">
                <strong><?php esc_html_e('Statuses that consume inventory', 'jmdl-xtend-suite-for-amelia'); ?></strong>
                <label><input type="checkbox" name="<?php echo esc_attr($name_prefix); ?>[count_pending]" value="1" <?php checked(!empty($pool['count_pending'])); ?>> <?php esc_html_e('Pending', 'jmdl-xtend-suite-for-amelia'); ?></label>
                <label><input type="checkbox" name="<?php echo esc_attr($name_prefix); ?>[count_approved]" value="1" <?php checked(!empty($pool['count_approved'])); ?>> <?php esc_html_e('Approved', 'jmdl-xtend-suite-for-amelia'); ?></label>
                <small><?php esc_html_e('Cancelled and rejected bookings never consume shared inventory.', 'jmdl-xtend-suite-for-amelia'); ?></small>
            </div>

            <label class="aacps-field aacps-field-wide">
                <span><?php esc_html_e('Linked Amelia Extras / Services', 'jmdl-xtend-suite-for-amelia'); ?></span>
                <select multiple size="<?php echo esc_attr(min(10, max(4, count($extras)))); ?>" name="<?php echo esc_attr($name_prefix); ?>[extra_ids][]" class="aacps-shared-extra-select" required>
                    <?php foreach ($extras as $extra) :
                        $extra_id = absint($extra['id']);
                        /* translators: %d: Amelia service ID. */
                        $service_name = isset($extra['service_name']) && $extra['service_name'] !== '' ? $extra['service_name'] : sprintf(__('Service #%d', 'jmdl-xtend-suite-for-amelia'), absint($extra['service_id']));
                        $label = sprintf('%s — %s (#%d)', $service_name, $extra['name'], $extra_id);
                        ?>
                        <option value="<?php echo esc_attr($extra_id); ?>" <?php selected(in_array($extra_id, $selected, true)); ?>><?php echo esc_html($label); ?></option>
                    <?php endforeach; ?>
                </select>
                <small><?php esc_html_e('Select the service-specific Amelia Extras that represent the same physical item. Use Ctrl/Cmd-click to select multiple extras.', 'jmdl-xtend-suite-for-amelia'); ?></small>
            </label>
        </div>
        <?php
    }

    public function validate_new_booking($appointment) {
        // Amelia normally performs its own final slot check. Enhanced Duration
        // bookings carry a customer-selected booking duration, though, so keep a
        // small server-side safety net for the frontend path as well. This guard
        // only runs for custom-duration bookings and prevents an appointment from
        // being saved when its full selected window overlaps another Pending or
        // Approved appointment assigned to the same provider/resource.
        $this->validate_frontend_custom_duration_overlap($appointment);

        return $this->validate_payload_filter($appointment, array());
    }

    public function validate_appointment_added($appointment, $service = null, $payment_data = null) {
        $this->validate_payload_or_throw(array(
            'appointment' => $this->to_array($appointment),
            'service' => $this->to_array($service),
        ));
        return $appointment;
    }

    public function validate_status_change($appointment, $requested_status) {
        if (strtolower(trim((string) $requested_status)) !== 'approved') {
            return;
        }
        $appointment_array = $this->to_array($appointment);
        $appointment_id = $this->first_int($appointment_array, array('id', 'appointmentId', 'appointment_id'));
        if (!$appointment_id) {
            return;
        }
        $contexts = $this->contexts_for_existing_appointment($appointment_id, $appointment_array);
        $this->validate_contexts_or_throw($contexts, array(), array($appointment_id));
    }

    public function validate_booking_saved($booking, $service = null, $appointment = null) {
        $payload = array(
            'appointment' => $this->to_array($appointment),
            'booking' => $this->to_array($booking),
            'service' => $this->to_array($service),
        );
        $booking_array = $this->to_array($booking);
        $exclude_booking_ids = array();
        $booking_id = $this->first_int($booking_array, array('id', 'customerBookingId', 'customer_booking_id'));
        if ($booking_id) {
            $exclude_booking_ids[] = $booking_id;
        }
        $this->validate_payload_or_throw($payload, $exclude_booking_ids, array());
        return $booking;
    }

    public function validate_appointment_updated($appointment, $removed_bookings = null, $service = null) {
        $appointment_array = $this->to_array($appointment);
        $appointment_id = $this->first_int($appointment_array, array('id', 'appointmentId', 'appointment_id'));

        // If Amelia includes bookings/extras in the update payload, validate them
        // directly. Otherwise reconstruct the existing selections from the DB and
        // apply them to the appointment's new time window.
        $contexts = $this->extract_contexts($appointment_array);
        if (empty($contexts) && $appointment_id) {
            $contexts = $this->contexts_for_existing_appointment($appointment_id, $appointment_array);
        }
        $this->validate_contexts_or_throw($contexts, array(), $appointment_id ? array($appointment_id) : array());
        return $appointment;
    }

    /**
     * Extra safety check for the public Enhanced Duration flow.
     *
     * Amelia 9.x re-validates slots before a normal frontend save, but custom
     * duration bookings are important enough to protect independently. The
     * guard is deliberately scoped to frontend bookings whose selected booking
     * duration is longer than the service's base duration. Normal Amelia
     * bookings and intentional backend/admin overbooking remain untouched.
     */
    private function validate_frontend_custom_duration_overlap($payload) {
        $settings = self::get_settings();
        if (empty($settings['enhanced_duration_flow'])) {
            return;
        }

        $data = $this->to_array($payload);
        if (empty($data)) {
            return;
        }

        // Backend/cabinet payloads can intentionally use Amelia's own admin
        // overbooking permissions. This guard is for the public booking flow.
        if (!empty($data['isBackendOrCabinet']) || !empty($data['packageBookingFromBackend'])) {
            return;
        }
        if (!empty($data['payment']) && is_array($data['payment']) && !empty($data['payment']['isBackendBooking'])) {
            return;
        }

        $provider_id = $this->first_int($data, array('providerId', 'provider_id', 'employeeId', 'employee_id'));
        $service_id = $this->first_int($data, array('serviceId', 'service_id'));
        $appointment_id = $this->first_int($data, array('id', 'appointmentId', 'appointment_id'));
        $start = $this->normalize_datetime($this->first_string($data, array('bookingStart', 'booking_start')));

        if (!$provider_id || !$service_id || $start === '') {
            return;
        }

        $selected_duration = $this->selected_booking_duration_seconds($data);
        $base_duration = $this->get_service_duration($service_id);

        // Only protect the custom-duration path. This keeps ordinary Amelia
        // group/capacity behavior exactly as configured by the administrator.
        if ($selected_duration <= 0 || $base_duration <= 0 || $selected_duration <= $base_duration) {
            return;
        }

        try {
            $start_dt = new DateTimeImmutable($start, wp_timezone());
            $end = $start_dt->modify('+' . $selected_duration . ' seconds')->format('Y-m-d H:i:s');
        } catch (Exception $e) {
            return;
        }

        if ($this->provider_has_overlapping_active_appointment($provider_id, $start, $end, $appointment_id)) {
            $this->throw_amelia_error(
                __('This time overlaps an existing booking. Please choose another time.', 'jmdl-xtend-suite-for-amelia')
            );
        }
    }

    /**
     * Read the longest customer-booking duration from Amelia's booking payload.
     * Durations are stored in seconds by Amelia.
     */
    private function selected_booking_duration_seconds(array $data) {
        $maximum = 0;

        if (!empty($data['bookings']) && is_array($data['bookings'])) {
            foreach ($data['bookings'] as $booking) {
                $booking = $this->to_array($booking);
                $duration = $this->first_int($booking, array('duration', 'bookingDuration', 'booking_duration'));
                if ($duration > $maximum) {
                    $maximum = $duration;
                }
            }
        }

        if (!empty($data['booking'])) {
            $booking = $this->to_array($data['booking']);
            $duration = $this->first_int($booking, array('duration', 'bookingDuration', 'booking_duration'));
            if ($duration > $maximum) {
                $maximum = $duration;
            }
        }

        return max(0, (int) $maximum);
    }

    /**
     * Return true when another Pending/Approved Amelia appointment assigned to
     * the same provider overlaps [start,end). Appointments that merely touch at
     * the boundary are allowed (for example 5-6 followed by 6-7).
     */
    private function provider_has_overlapping_active_appointment($provider_id, $start, $end, $exclude_appointment_id = 0) {
        global $wpdb;

        $appointments = $this->db->table('appointments');
        $bookings = $this->db->table('customer_bookings');
        if (!$this->db->table_exists($appointments) || !$this->db->table_exists($bookings)) {
            return false;
        }

        $a_id = $this->db->actual_column($appointments, 'id');
        $a_provider = $this->first_existing_column($appointments, array('providerId', 'provider_id', 'employeeId', 'employee_id'));
        $a_start = $this->db->actual_column($appointments, 'bookingStart');
        $a_end = $this->db->actual_column($appointments, 'bookingEnd');
        $b_appointment = $this->db->actual_column($bookings, 'appointmentId');
        $b_status = $this->db->actual_column($bookings, 'status');

        if (!$a_id || !$a_provider || !$a_start || !$a_end || !$b_appointment || !$b_status) {
            return false;
        }

        $exclude_appointment_id = absint($exclude_appointment_id);
        if ($exclude_appointment_id) {
            return (bool) $wpdb->get_var($wpdb->prepare(
                "SELECT ap.%i FROM %i ap
                 WHERE ap.%i = %d AND ap.%i < %s AND ap.%i > %s AND ap.%i <> %d
                   AND EXISTS (SELECT 1 FROM %i cb WHERE cb.%i = ap.%i AND LOWER(TRIM(cb.%i)) IN ('pending','approved'))
                 LIMIT 1",
                $a_id, $appointments,
                $a_provider, absint($provider_id), $a_start, (string) $end, $a_end, (string) $start,
                $a_id, $exclude_appointment_id,
                $bookings, $b_appointment, $a_id, $b_status
            ));
        }

        return (bool) $wpdb->get_var($wpdb->prepare(
            "SELECT ap.%i FROM %i ap
             WHERE ap.%i = %d AND ap.%i < %s AND ap.%i > %s
               AND EXISTS (SELECT 1 FROM %i cb WHERE cb.%i = ap.%i AND LOWER(TRIM(cb.%i)) IN ('pending','approved'))
             LIMIT 1",
            $a_id, $appointments,
            $a_provider, absint($provider_id), $a_start, (string) $end, $a_end, (string) $start,
            $bookings, $b_appointment, $a_id, $b_status
        ));
    }

    private function validate_payload_filter($payload, array $exclude_booking_ids) {
        $this->validate_payload_or_throw($payload, $exclude_booking_ids, array());
        return $payload;
    }

    private function validate_payload_or_throw($payload, array $exclude_booking_ids = array(), array $exclude_appointment_ids = array()) {
        $settings = self::get_settings();
        if (empty($settings['enabled']) || empty($settings['pools'])) {
            return;
        }

        $contexts = $this->extract_contexts($this->to_array($payload));
        if (empty($contexts)) {
            return;
        }
        $this->validate_contexts_or_throw($contexts, $exclude_booking_ids, $exclude_appointment_ids);
    }

    private function validate_contexts_or_throw(array $contexts, array $exclude_booking_ids = array(), array $exclude_appointment_ids = array()) {
        $settings = self::get_settings();
        if (empty($settings['enabled']) || empty($settings['pools'])) {
            return;
        }

        foreach ($contexts as $context) {
            if (empty($context['extras']) || empty($context['start'])) {
                continue;
            }

            $end = !empty($context['end']) ? $context['end'] : $this->derive_end($context['start'], !empty($context['service_id']) ? $context['service_id'] : 0);
            if ($end === '') {
                continue;
            }

            foreach ($settings['pools'] as $pool) {
                $requested = 0;
                foreach ((array) $pool['extra_ids'] as $extra_id) {
                    if (isset($context['extras'][$extra_id])) {
                        $requested += max(0, absint($context['extras'][$extra_id]));
                    }
                }
                if ($requested <= 0) {
                    continue;
                }

                $this->acquire_pool_lock((string) $pool['id']);
                $used = $this->get_used_quantity($pool, $context['start'], $end, $exclude_booking_ids, $exclude_appointment_ids);
                $remaining = max(0, absint($pool['quantity']) - $used);
                if ($requested > $remaining) {
                    $message = sprintf(
                        /* translators: 1: available quantity, 2: shared extra name, 3: selected quantity */
                        __('Only %1$d %2$s available for this appointment time. You selected %3$d. Please reduce the quantity or choose another time.', 'jmdl-xtend-suite-for-amelia'),
                        $remaining,
                        (string) $pool['name'],
                        $requested
                    );
                    $this->throw_amelia_error($message);
                }
            }
        }
    }

    private function acquire_pool_lock($pool_id) {
        global $wpdb;
        $pool_id = preg_replace('/[^a-zA-Z0-9_-]/', '', (string) $pool_id);
        if ($pool_id === '') {
            return;
        }
        $name = 'aacps_shared_' . get_current_blog_id() . '_' . $pool_id;
        if (isset($this->held_locks[$name])) {
            return;
        }

        // Advisory lock serializes customers competing for the final unit. It is
        // released immediately after Amelia completes the save, and at shutdown
        // as a fail-safe if Amelia aborts the request.
        $got = $wpdb->get_var($wpdb->prepare('SELECT GET_LOCK(%s, 5)', $name));
        if ((string) $got !== '1') {
            $this->throw_amelia_error(__('Another customer is currently reserving this shared extra. Please try again in a few seconds.', 'jmdl-xtend-suite-for-amelia'));
        }
        $this->held_locks[$name] = true;
    }

    public function release_locks() {
        global $wpdb;
        if (empty($this->held_locks)) {
            return;
        }
        foreach (array_keys($this->held_locks) as $name) {
            $wpdb->get_var($wpdb->prepare('SELECT RELEASE_LOCK(%s)', $name));
        }
        $this->held_locks = array();
    }

    /**
     * Return the Amelia customer-booking statuses that consume this pool.
     *
     * Missing keys are legacy data, not an explicit opt-out. Historically the
     * Shared Extras feature reserved stock for both Pending and Approved
     * bookings, so preserve that behavior while respecting saved 0 values.
     */
    private function inventory_statuses(array $pool) {
        $count_pending = array_key_exists('count_pending', $pool) ? !empty($pool['count_pending']) : true;
        $count_approved = array_key_exists('count_approved', $pool) ? !empty($pool['count_approved']) : true;

        $statuses = array();
        if ($count_pending) {
            $statuses[] = 'pending';
        }
        if ($count_approved) {
            $statuses[] = 'approved';
        }

        // Keep the existing safety behavior if both boxes are intentionally
        // cleared: Approved still reserves physical inventory.
        if (empty($statuses)) {
            $statuses[] = 'approved';
        }
        return $statuses;
    }

    private function get_used_quantity(array $pool, $start, $end, array $exclude_booking_ids = array(), array $exclude_appointment_ids = array()) {
        global $wpdb;

        $appointments = $this->db->table('appointments');
        $bookings = $this->db->table('customer_bookings');
        $relations = $this->db->table('customer_bookings_to_extras');
        if (!$this->db->table_exists($appointments) || !$this->db->table_exists($bookings) || !$this->db->table_exists($relations)) {
            return 0;
        }

        $a_id = $this->db->actual_column($appointments, 'id');
        $a_start = $this->db->actual_column($appointments, 'bookingStart');
        $a_end = $this->db->actual_column($appointments, 'bookingEnd');
        $b_id = $this->db->actual_column($bookings, 'id');
        $b_appointment = $this->db->actual_column($bookings, 'appointmentId');
        $b_status = $this->db->actual_column($bookings, 'status');
        $r_booking = $this->first_existing_column($relations, array('customerBookingId', 'customer_booking_id', 'bookingId', 'booking_id'));
        $r_extra = $this->first_existing_column($relations, array('extraId', 'extra_id'));
        $r_qty = $this->first_existing_column($relations, array('quantity', 'qty', 'amount', 'count'));
        if (!$a_id || !$a_start || !$a_end || !$b_id || !$b_appointment || !$b_status || !$r_booking || !$r_extra) {
            return 0;
        }

        $extra_ids = array_values(array_unique(array_filter(array_map('absint', (array) $pool['extra_ids']))));
        if (empty($extra_ids)) {
            return 0;
        }
        $statuses = array_values(array_filter(array_map(static function ($status) {
            return strtolower(trim((string) $status));
        }, $this->inventory_statuses($pool))));
        if (empty($statuses)) {
            return 0;
        }

        $exclude_booking_ids = array_values(array_unique(array_filter(array_map('absint', $exclude_booking_ids))));
        $exclude_appointment_ids = array_values(array_unique(array_filter(array_map('absint', $exclude_appointment_ids))));
        $extra_csv = implode(',', $extra_ids);
        $status_csv = implode(',', $statuses);
        $exclude_booking_csv = implode(',', $exclude_booking_ids);
        $exclude_appointment_csv = implode(',', $exclude_appointment_ids);

        $direct_intervals = array();
        if ($r_qty) {
            $rows = (array) $wpdb->get_results($wpdb->prepare(
                "SELECT ap.%i AS interval_start, ap.%i AS interval_end, rel.%i AS qty
                 FROM %i rel
                 INNER JOIN %i cb ON cb.%i = rel.%i
                 INNER JOIN %i ap ON ap.%i = cb.%i
                 WHERE FIND_IN_SET(CAST(rel.%i AS CHAR), %s) > 0
                   AND FIND_IN_SET(LOWER(TRIM(cb.%i)), %s) > 0
                   AND ap.%i < %s AND ap.%i > %s
                   AND (%s = '' OR FIND_IN_SET(CAST(cb.%i AS CHAR), %s) = 0)
                   AND (%s = '' OR FIND_IN_SET(CAST(ap.%i AS CHAR), %s) = 0)
                 LIMIT 1000",
                $a_start, $a_end, $r_qty,
                $relations,
                $bookings, $b_id, $r_booking,
                $appointments, $a_id, $b_appointment,
                $r_extra, $extra_csv,
                $b_status, $status_csv,
                $a_start, (string) $end, $a_end, (string) $start,
                $exclude_booking_csv, $b_id, $exclude_booking_csv,
                $exclude_appointment_csv, $a_id, $exclude_appointment_csv
            ), ARRAY_A);
            foreach ($rows as $row) {
                $direct_intervals[] = array(
                    'start' => isset($row['interval_start']) ? (string) $row['interval_start'] : '',
                    'end' => isset($row['interval_end']) ? (string) $row['interval_end'] : '',
                    'qty' => max(1, isset($row['qty']) ? absint($row['qty']) : 1),
                );
            }
        }
        $direct_used = $this->sum_used_quantity($direct_intervals, $start, $end);

        $fallback_used = $this->get_used_quantity_fallback(
            $pool,
            $start,
            $end,
            $exclude_booking_ids,
            $exclude_appointment_ids,
            $statuses
        );

        return max($direct_used, $fallback_used);
    }

    private function sum_used_quantity(array $intervals, $request_start, $request_end) {
        $request_start = (string) $request_start;
        $request_end = (string) $request_end;
        if ($request_start === '' || $request_end === '' || $request_start >= $request_end || empty($intervals)) {
            return 0;
        }

        $used = 0;
        foreach ($intervals as $interval) {
            $interval = (array) $interval;
            $start = isset($interval['start']) ? (string) $interval['start'] : '';
            $end = isset($interval['end']) ? (string) $interval['end'] : '';
            $qty = max(0, isset($interval['qty']) ? absint($interval['qty']) : 0);
            if ($qty <= 0 || $start === '' || $end === '') {
                continue;
            }
            // Half-open overlap test [start,end): bookings touching only at a
            // boundary do not reserve stock from one another.
            if ($start < $request_end && $end > $request_start) {
                $used += $qty;
            }
        }
        return max(0, (int) $used);
    }

    private function get_used_quantity_fallback(array $pool, $start, $end, array $exclude_booking_ids, array $exclude_appointment_ids, array $statuses) {
        global $wpdb;

        $appointments = $this->db->table('appointments');
        $bookings = $this->db->table('customer_bookings');
        if (!$this->db->table_exists($appointments) || !$this->db->table_exists($bookings)) {
            return 0;
        }

        $a_id = $this->db->actual_column($appointments, 'id');
        $a_start = $this->db->actual_column($appointments, 'bookingStart');
        $a_end = $this->db->actual_column($appointments, 'bookingEnd');
        $b_id = $this->db->actual_column($bookings, 'id');
        $b_appointment = $this->db->actual_column($bookings, 'appointmentId');
        $b_status = $this->db->actual_column($bookings, 'status');
        if (!$a_id || !$a_start || !$a_end || !$b_id || !$b_appointment || !$b_status) {
            return 0;
        }

        $status_csv = implode(',', array_values(array_filter(array_map(static function ($status) {
            return strtolower(trim((string) $status));
        }, $statuses))));
        if ($status_csv === '') {
            return 0;
        }
        $exclude_booking_csv = implode(',', array_values(array_unique(array_filter(array_map('absint', $exclude_booking_ids)))));
        $exclude_appointment_csv = implode(',', array_values(array_unique(array_filter(array_map('absint', $exclude_appointment_ids)))));

        $rows = (array) $wpdb->get_results($wpdb->prepare(
            "SELECT cb.%i AS booking_id, ap.%i AS appointment_id, ap.%i AS interval_start, ap.%i AS interval_end
             FROM %i cb INNER JOIN %i ap ON ap.%i = cb.%i
             WHERE FIND_IN_SET(LOWER(TRIM(cb.%i)), %s) > 0
               AND ap.%i < %s AND ap.%i > %s
               AND (%s = '' OR FIND_IN_SET(CAST(cb.%i AS CHAR), %s) = 0)
               AND (%s = '' OR FIND_IN_SET(CAST(ap.%i AS CHAR), %s) = 0)
             ORDER BY cb.%i ASC LIMIT 500",
            $b_id, $a_id, $a_start, $a_end,
            $bookings, $appointments, $a_id, $b_appointment,
            $b_status, $status_csv,
            $a_start, (string) $end, $a_end, (string) $start,
            $exclude_booking_csv, $b_id, $exclude_booking_csv,
            $exclude_appointment_csv, $a_id, $exclude_appointment_csv,
            $b_id
        ), ARRAY_A);
        if (empty($rows)) {
            return 0;
        }

        $wanted_ids = array_values(array_unique(array_filter(array_map('absint', (array) $pool['extra_ids']))));
        if (empty($wanted_ids)) {
            return 0;
        }
        $wanted = array_fill_keys($wanted_ids, true);

        $qty_by_booking = array();
        $relations = $this->db->table('customer_bookings_to_extras');
        $booking_ids = array_values(array_unique(array_filter(array_map('absint', wp_list_pluck($rows, 'booking_id')))));
        if (!empty($booking_ids) && $this->db->table_exists($relations)) {
            $r_booking = $this->first_existing_column($relations, array('customerBookingId', 'customer_booking_id', 'bookingId', 'booking_id'));
            $r_extra = $this->first_existing_column($relations, array('extraId', 'extra_id'));
            $r_qty = $this->first_existing_column($relations, array('quantity', 'qty', 'amount', 'count'));
            if ($r_booking && $r_extra) {
                $booking_csv = implode(',', $booking_ids);
                $wanted_csv = implode(',', $wanted_ids);
                if ($r_qty) {
                    $extra_rows = (array) $wpdb->get_results($wpdb->prepare(
                        "SELECT rel.%i AS booking_id, rel.%i AS extra_id, rel.%i AS qty FROM %i rel
                         WHERE FIND_IN_SET(CAST(rel.%i AS CHAR), %s) > 0
                           AND FIND_IN_SET(CAST(rel.%i AS CHAR), %s) > 0",
                        $r_booking, $r_extra, $r_qty, $relations,
                        $r_booking, $booking_csv, $r_extra, $wanted_csv
                    ), ARRAY_A);
                } else {
                    $extra_rows = (array) $wpdb->get_results($wpdb->prepare(
                        "SELECT rel.%i AS booking_id, rel.%i AS extra_id, 1 AS qty FROM %i rel
                         WHERE FIND_IN_SET(CAST(rel.%i AS CHAR), %s) > 0
                           AND FIND_IN_SET(CAST(rel.%i AS CHAR), %s) > 0",
                        $r_booking, $r_extra, $relations,
                        $r_booking, $booking_csv, $r_extra, $wanted_csv
                    ), ARRAY_A);
                }
                foreach ($extra_rows as $extra_row) {
                    $booking_id = !empty($extra_row['booking_id']) ? absint($extra_row['booking_id']) : 0;
                    $extra_id = !empty($extra_row['extra_id']) ? absint($extra_row['extra_id']) : 0;
                    if (!$booking_id || !$extra_id || !isset($wanted[$extra_id])) {
                        continue;
                    }
                    $qty = isset($extra_row['qty']) ? absint($extra_row['qty']) : 1;
                    $qty_by_booking[$booking_id] = isset($qty_by_booking[$booking_id])
                        ? $qty_by_booking[$booking_id] + max(1, $qty)
                        : max(1, $qty);
                }
            }
        }

        $intervals = array();
        if (!empty($qty_by_booking)) {
            foreach ($rows as $row) {
                $booking_id = !empty($row['booking_id']) ? absint($row['booking_id']) : 0;
                $booking_qty = $booking_id && isset($qty_by_booking[$booking_id]) ? (int) $qty_by_booking[$booking_id] : 0;
                if ($booking_qty <= 0) {
                    continue;
                }
                $intervals[] = array(
                    'start' => isset($row['interval_start']) ? (string) $row['interval_start'] : '',
                    'end' => isset($row['interval_end']) ? (string) $row['interval_end'] : '',
                    'qty' => $booking_qty,
                );
            }
            return $this->sum_used_quantity($intervals, $start, $end);
        }

        foreach ($rows as $row) {
            $booking_id = !empty($row['booking_id']) ? absint($row['booking_id']) : 0;
            if (!$booking_id) {
                continue;
            }
            $booking_qty = 0;
            foreach ($this->db->get_booking_extras($booking_id) as $extra) {
                $extra = (array) $extra;
                $extra_id = $this->first_int($extra, array('extraId', 'extra_id'));
                if (!$extra_id || !isset($wanted[$extra_id])) {
                    continue;
                }
                $booking_qty += max(1, $this->first_int($extra, array('quantity', 'qty')));
            }
            if ($booking_qty <= 0) {
                continue;
            }
            $intervals[] = array(
                'start' => isset($row['interval_start']) ? (string) $row['interval_start'] : '',
                'end' => isset($row['interval_end']) ? (string) $row['interval_end'] : '',
                'qty' => $booking_qty,
            );
        }

        return $this->sum_used_quantity($intervals, $start, $end);
    }

    private function first_existing_column($table, array $candidates) {
        foreach ($candidates as $candidate) {
            $column = $this->db->actual_column($table, $candidate);
            if ($column) {
                return $column;
            }
        }
        return null;
    }

    private function derive_end($start, $service_id) {
        $duration = $this->get_service_duration($service_id);
        if ($duration <= 0) {
            return '';
        }
        try {
            $date = new DateTimeImmutable($start, wp_timezone());
            return $date->modify('+' . $duration . ' seconds')->format('Y-m-d H:i:s');
        } catch (Exception $e) {
            return '';
        }
    }

    private function get_service_duration($service_id) {
        global $wpdb;
        $service_id = absint($service_id);
        if (!$service_id) {
            return 0;
        }
        $table = $this->db->table('services');
        $duration_col = $this->db->actual_column($table, 'duration');
        $id_col = $this->db->actual_column($table, 'id');
        if (!$duration_col || !$id_col) {
            return 0;
        }
        return max(0, (int) $wpdb->get_var(
            $wpdb->prepare('SELECT %i FROM %i WHERE %i = %d LIMIT 1', $duration_col, $table, $id_col, $service_id)
        ));
    }

    private function contexts_for_existing_appointment($appointment_id, array $updated_appointment) {
        $start = $this->first_string($updated_appointment, array('bookingStart', 'booking_start'));
        $end = $this->first_string($updated_appointment, array('bookingEnd', 'booking_end'));
        $service_id = $this->first_int($updated_appointment, array('serviceId', 'service_id'));
        if ($start === '') {
            return array();
        }

        $bookings = $this->db->get_bookings_for_appointment($appointment_id);
        $extras = array();
        foreach ((array) $bookings as $booking) {
            $booking_id = $this->first_int((array) $booking, array('id'));
            if (!$booking_id) {
                continue;
            }
            foreach ($this->db->get_booking_extras($booking_id) as $extra) {
                $extra_id = $this->first_int((array) $extra, array('extraId', 'extra_id'));
                if (!$extra_id) {
                    continue;
                }
                $qty = $this->first_int((array) $extra, array('quantity', 'qty'));
                $extras[$extra_id] = isset($extras[$extra_id]) ? $extras[$extra_id] + max(1, $qty) : max(1, $qty);
            }
        }

        if (empty($extras)) {
            return array();
        }
        return array(array(
            'start' => $this->normalize_datetime($start),
            'end' => $this->normalize_datetime($end),
            'service_id' => $service_id,
            'extras' => $extras,
        ));
    }

    /**
     * Extract one or more appointment contexts from Amelia's changing payload
     * shapes. Each context contains start/end/service and selected extra qty.
     */
    private function extract_contexts(array $payload) {
        $contexts = array();
        $this->walk_contexts($payload, $contexts, 0);

        if (empty($contexts)) {
            $fallback = $this->context_from_node($payload);
            if (!empty($fallback['start']) && !empty($fallback['extras'])) {
                $contexts[] = $fallback;
            }
        }

        $unique = array();
        $result = array();
        foreach ($contexts as $context) {
            ksort($context['extras']);
            $key = md5(wp_json_encode($context));
            if (isset($unique[$key])) {
                continue;
            }
            $unique[$key] = true;
            $result[] = $context;
        }
        return $result;
    }

    private function walk_contexts($node, array &$contexts, $depth) {
        if ($depth > 8) {
            return;
        }
        $node = $this->to_array($node);
        if (empty($node)) {
            return;
        }

        $context = $this->context_from_node($node);
        if (!empty($context['start']) && !empty($context['extras'])) {
            $contexts[] = $context;
            // Continue walking because recurring payloads can contain child
            // appointments with different time windows.
        }

        foreach ($node as $value) {
            if (is_array($value) || is_object($value)) {
                $this->walk_contexts($value, $contexts, $depth + 1);
            }
        }
    }

    private function context_from_node(array $node) {
        $start = $this->first_string($node, array('bookingStart', 'booking_start'));
        $end = $this->first_string($node, array('bookingEnd', 'booking_end'));
        $service_id = $this->first_int($node, array('serviceId', 'service_id'));
        $extras = $this->extract_extras_recursive($node, 0);

        return array(
            'start' => $this->normalize_datetime($start),
            'end' => $this->normalize_datetime($end),
            'service_id' => $service_id,
            'extras' => $extras,
        );
    }

    private function extract_extras_recursive($node, $depth) {
        if ($depth > 9) {
            return array();
        }
        $node = $this->to_array($node);
        if (empty($node)) {
            return array();
        }

        $found = array();
        $extra_id = $this->first_int($node, array('extraId', 'extra_id'));
        if (!$extra_id && isset($node['extra'])) {
            $extra_id = $this->first_int($this->to_array($node['extra']), array('id', 'extraId', 'extra_id'));
        }
        if (!$extra_id && isset($node['bookable'])) {
            $extra_id = $this->first_int($this->to_array($node['bookable']), array('id', 'extraId', 'extra_id'));
        }

        if ($extra_id) {
            $quantity = $this->first_int($node, array('quantity', 'qty'));
            if ($quantity <= 0 && isset($node['extra'])) {
                $quantity = $this->first_int($this->to_array($node['extra']), array('quantity', 'qty'));
            }
            $found[$extra_id] = max(1, $quantity);
        }

        foreach ($node as $value) {
            if (!is_array($value) && !is_object($value)) {
                continue;
            }
            foreach ($this->extract_extras_recursive($value, $depth + 1) as $id => $qty) {
                // The same extra object can be represented in nested mirrors of
                // Amelia's form state. Use the maximum occurrence rather than
                // summing duplicates from the same booking payload.
                $found[$id] = isset($found[$id]) ? max($found[$id], $qty) : $qty;
            }
        }
        return $found;
    }

    /**
     * Extract appointment time windows even when no extras have been selected yet.
     * This is used by the date-first frontend flow to show remaining shared stock
     * immediately after the customer chooses a slot.
     */
    private function extract_time_contexts(array $payload) {
        $contexts = array();
        $this->walk_time_contexts($payload, $contexts, 0);

        $unique = array();
        $result = array();
        foreach ($contexts as $context) {
            $key = md5(wp_json_encode(array(
                'start' => $context['start'],
                'end' => $context['end'],
                'service_id' => $context['service_id'],
            )));
            if (isset($unique[$key])) {
                continue;
            }
            $unique[$key] = true;
            $result[] = $context;
        }
        return $result;
    }

    private function walk_time_contexts($node, array &$contexts, $depth) {
        if ($depth > 8) {
            return;
        }
        $node = $this->to_array($node);
        if (empty($node)) {
            return;
        }

        $context = $this->context_from_node($node);
        if (!empty($context['start'])) {
            $contexts[] = $context;
        }

        foreach ($node as $value) {
            if (is_array($value) || is_object($value)) {
                $this->walk_time_contexts($value, $contexts, $depth + 1);
            }
        }
    }

    private function normalize_datetime($value) {
        $value = trim((string) $value);
        if ($value === '') {
            return '';
        }
        $value = str_replace('T', ' ', $value);
        $value = preg_replace('/([+-]\d{2}:?\d{2}|Z)$/', '', $value);
        $value = trim($value);
        if (preg_match('/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}$/', $value)) {
            $value .= ':00';
        }
        if (!preg_match('/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/', $value)) {
            return '';
        }
        return $value;
    }

    private function first_string(array $array, array $keys) {
        foreach ($keys as $key) {
            if (isset($array[$key]) && is_scalar($array[$key])) {
                $value = trim((string) $array[$key]);
                if ($value !== '') {
                    return $value;
                }
            }
        }
        return '';
    }

    private function first_int(array $array, array $keys) {
        foreach ($keys as $key) {
            if (isset($array[$key]) && is_numeric($array[$key])) {
                return absint($array[$key]);
            }
        }
        return 0;
    }

    private function to_array($value) {
        if (is_array($value)) {
            return $value;
        }
        if (is_object($value)) {
            if (method_exists($value, 'toArray')) {
                $converted = $value->toArray();
                return is_array($converted) ? $converted : array();
            }
            return json_decode(wp_json_encode($value), true) ?: array();
        }
        return array();
    }

    private function throw_amelia_error($message) {
        $class = '\\AmeliaBooking\\Domain\\Entity\\Entities';
        if (class_exists($class)) {
            throw new $class(esc_html((string) $message));
        }
        throw new RuntimeException(esc_html((string) $message));
    }

    /**
     * Convert a customer-visible wall-clock datetime to the UTC value Amelia
     * stores in wp_amelia_appointments. This is deliberately used only for the
     * stock-preview AJAX request, whose payload is built from the visible
     * Date & Time sidebar text. Amelia's server-side booking hooks are left
     * untouched because those payloads are already normalized by Amelia.
     */
    private function wall_time_to_amelia_utc($value, $timezone = '') {
        $value = $this->normalize_datetime($value);
        if ($value === '') {
            return '';
        }

        try {
            $tz = null;
            $timezone = trim((string) $timezone);
            if ($timezone !== '') {
                try {
                    $tz = new DateTimeZone($timezone);
                } catch (Exception $e) {
                    $tz = null;
                }
            }
            if (!$tz) {
                $tz = wp_timezone();
            }
            $date = new DateTimeImmutable($value, $tz);
            return $date->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s');
        } catch (Exception $e) {
            return '';
        }
    }

    private function normalize_stock_contexts_to_utc(array $contexts, array $payload) {
        if (empty($payload['aacpsWallTime'])) {
            return $contexts;
        }

        $timezone = '';
        if (!empty($payload['aacpsTimeZone']) && is_scalar($payload['aacpsTimeZone'])) {
            $timezone = sanitize_text_field((string) $payload['aacpsTimeZone']);
        }

        foreach ($contexts as &$context) {
            if (!empty($context['start'])) {
                $utc_start = $this->wall_time_to_amelia_utc($context['start'], $timezone);
                if ($utc_start !== '') {
                    $context['start'] = $utc_start;
                }
            }
            if (!empty($context['end'])) {
                $utc_end = $this->wall_time_to_amelia_utc($context['end'], $timezone);
                if ($utc_end !== '') {
                    $context['end'] = $utc_end;
                }
            }
        }
        unset($context);

        return $contexts;
    }

    public function ajax_check() {
        check_ajax_referer('aacps_shared_extra_check', 'nonce');

        $settings = self::get_settings();
        if (empty($settings['enabled'])) {
            wp_send_json_success(array('available' => true, 'pools' => array()));
        }

        $raw = isset($_POST['payload']) && is_string($_POST['payload']) ? wp_unslash($_POST['payload']) : ''; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Decode JSON before validating consumed dates, IDs, quantities and timezone; text sanitization would corrupt JSON.
        $payload = json_decode($raw, true);
        if (!is_array($payload)) {
            wp_send_json_error(array('message' => __('Could not read Amelia booking data.', 'jmdl-xtend-suite-for-amelia')), 400);
        }

        $mode = isset($_POST['mode']) && is_string($_POST['mode']) ? sanitize_key(wp_unslash($_POST['mode'])) : 'validate';
        $contexts = $mode === 'stock' ? $this->extract_time_contexts($payload) : $this->extract_contexts($payload);
        if ($mode === 'stock') {
            $contexts = $this->normalize_stock_contexts_to_utc($contexts, $payload);
        }
        $results = array();
        $available = true;
        $message = '';

        foreach ($contexts as $context) {
            if (empty($context['start'])) {
                continue;
            }
            if ($mode !== 'stock' && empty($context['extras'])) {
                continue;
            }
            $end = !empty($context['end']) ? $context['end'] : $this->derive_end($context['start'], !empty($context['service_id']) ? $context['service_id'] : 0);
            if ($end === '') {
                continue;
            }
            foreach ($settings['pools'] as $pool) {
                $requested = 0;
                if ($mode !== 'stock') {
                    foreach ((array) $pool['extra_ids'] as $extra_id) {
                        if (isset($context['extras'][$extra_id])) {
                            $requested += max(0, absint($context['extras'][$extra_id]));
                        }
                    }
                    if ($requested <= 0) {
                        continue;
                    }
                }
                $used = $this->get_used_quantity($pool, $context['start'], $end);
                $remaining = max(0, absint($pool['quantity']) - $used);
                $ok = $mode === 'stock' ? $remaining > 0 : $requested <= $remaining;
                $results[] = array(
                    'id' => (string) $pool['id'],
                    'name' => (string) $pool['name'],
                    'total' => absint($pool['quantity']),
                    'used' => $used,
                    'remaining' => $remaining,
                    'requested' => $requested,
                    'available' => $ok,
                );
                if ($mode !== 'stock' && !$ok && $available) {
                    $available = false;
                    $message = sprintf(
                        /* translators: 1: available quantity, 2: shared extra name, 3: selected quantity. */
                        __('Only %1$d %2$s available for this appointment time. You selected %3$d.', 'jmdl-xtend-suite-for-amelia'),
                        $remaining,
                        (string) $pool['name'],
                        $requested
                    );
                }
            }
            if ($mode === 'stock') {
                // One appointment context is enough for the single-slot booking
                // flow. Avoid duplicate pool rows from mirrored Amelia state.
                break;
            }
        }

        wp_send_json_success(array(
            'available' => $available,
            'message' => $message,
            'pools' => $results,
        ));
    }
}
