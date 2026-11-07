<?php
/**
 * Plugin Name: JMDL Xtend Suite for Amelia
 * Description: Extends Amelia with shared Extra inventory, booking workflow controls, automation, Created On tools, email logs, and activity auditing.
 * Version: 2.0.1
 * Author: Jmarck Lascano
 * License: GPLv2 or later
 * License URI: https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain: jmdl-xtend-suite-for-amelia
 * Requires at least: 6.2
 * Requires PHP: 7.4
 */

if (!defined('ABSPATH')) {
    exit;
}

/*
 * Migration safeguard for earlier custom builds.
 *
 * Older Amelia Xtend Suite packages use the same internal AACPS classes and
 * database storage. If an older build is still active, stop here to avoid
 * duplicate-class errors and show an administrator-facing migration notice.
 */
if (defined('AACPS_VERSION') || class_exists('AACPS_Plugin', false)) {
    add_action('admin_notices', static function () {
        if (!current_user_can('activate_plugins')) {
            return;
        }
        $screen = function_exists('get_current_screen') ? get_current_screen() : null;
        if (!$screen || !in_array($screen->id, array('plugins', 'plugins-network'), true)) {
            return;
        }
        echo '<div class="notice notice-warning"><p><strong>'
            . esc_html__('JMDL Xtend Suite for Amelia migration:', 'jmdl-xtend-suite-for-amelia')
            . '</strong> '
            . esc_html__('Deactivate the previous Amelia Xtend Suite / Amelia Auto Cancel & Payment Sync plugin entry before activating JMDL Xtend Suite for Amelia. Existing settings and logs use the same internal storage and are preserved.', 'jmdl-xtend-suite-for-amelia')
            . '</p></div>';
    });
    return;
}

define('AACPS_VERSION', '2.0.1');
define('AACPS_FILE', __FILE__);
define('AACPS_DIR', plugin_dir_path(__FILE__));
define('AACPS_URL', plugin_dir_url(__FILE__));

require_once AACPS_DIR . 'includes/class-aacps-db.php';
require_once AACPS_DIR . 'includes/class-aacps-logger.php';
require_once AACPS_DIR . 'includes/class-aacps-audit-logger.php';
require_once AACPS_DIR . 'includes/class-aacps-sync.php';
require_once AACPS_DIR . 'includes/class-aacps-cron.php';
require_once AACPS_DIR . 'includes/class-aacps-calendar.php';
require_once AACPS_DIR . 'includes/class-aacps-maintenance.php';
require_once AACPS_DIR . 'includes/class-aacps-shared-extras.php';
require_once AACPS_DIR . 'includes/class-aacps-admin.php';
require_once AACPS_DIR . 'includes/class-aacps-export-created-on.php';
require_once AACPS_DIR . 'includes/class-aacps-notifications.php';
require_once AACPS_DIR . 'includes/class-aacps-email-logger.php';
require_once AACPS_DIR . 'includes/class-aacps-plugin.php';

register_activation_hook(__FILE__, array('AACPS_Plugin', 'activate'));
register_deactivation_hook(__FILE__, array('AACPS_Plugin', 'deactivate'));

AACPS_Plugin::instance();
