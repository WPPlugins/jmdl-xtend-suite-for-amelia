<?php

if (!defined('ABSPATH')) {
    exit;
}

class AACPS_Cron {
    const HOOK = 'aacps_scheduled_run';
    const LOCK_OPTION = 'aacps_cron_run_lock';
    const LOCK_TTL = 10 * MINUTE_IN_SECONDS;

    /** @var AACPS_Sync */
    private $sync;

    public function __construct(AACPS_Sync $sync) {
        $this->sync = $sync;
    }

    public function register_hooks() {
        add_filter('cron_schedules', array($this, 'add_schedules'));
        add_action(self::HOOK, array($this, 'run'));
    }

    public function add_schedules($schedules) {
        $schedules['aacps_five_minutes'] = array(
            'interval' => 5 * MINUTE_IN_SECONDS,
            'display' => __('Every 5 minutes', 'jmdl-xtend-suite-for-amelia'),
        );
        $schedules['aacps_fifteen_minutes'] = array(
            'interval' => 15 * MINUTE_IN_SECONDS,
            'display' => __('Every 15 minutes', 'jmdl-xtend-suite-for-amelia'),
        );
        return $schedules;
    }

    public function run() {
        if (!self::acquire_run_lock()) {
            return;
        }

        try {
            $this->sync->reconcile();
            $this->sync->auto_cancel();
        } finally {
            self::release_run_lock();
        }
    }

    /**
     * Prevent overlapping WP-Cron requests from running the same Amelia write
     * automation concurrently on busy sites. add_option() is used as the lock
     * primitive because option_name is unique in WordPress and the write is
     * atomic at the database level. A stale lock self-heals after ten minutes.
     */
    private static function acquire_run_lock() {
        $now = time();
        if (add_option(self::LOCK_OPTION, $now, '', false)) {
            return true;
        }

        $started = absint(get_option(self::LOCK_OPTION, 0));
        if ($started && ($now - $started) < self::LOCK_TTL) {
            return false;
        }

        delete_option(self::LOCK_OPTION);
        return add_option(self::LOCK_OPTION, $now, '', false);
    }

    private static function release_run_lock() {
        delete_option(self::LOCK_OPTION);
    }

    public static function schedule() {
        $settings = AACPS_Plugin::get_settings();
        if (!self::should_schedule($settings)) {
            return;
        }

        $recurrence = isset($settings['cron_interval']) ? $settings['cron_interval'] : 'aacps_five_minutes';
        if (!in_array($recurrence, array('aacps_five_minutes', 'aacps_fifteen_minutes', 'hourly'), true)) {
            $recurrence = 'aacps_five_minutes';
        }

        if (!wp_next_scheduled(self::HOOK)) {
            wp_schedule_event(time() + 60, $recurrence, self::HOOK);
        }
    }

    private static function should_schedule(array $settings) {
        if (empty($settings['enabled']) || !empty($settings['production_lock'])) {
            return false;
        }

        return !empty($settings['approved_to_paid_enabled'])
            || !empty($settings['paid_to_approved_enabled'])
            || !empty($settings['auto_cancel_enabled']);
    }

    public static function reschedule() {
        self::unschedule();
        self::schedule();
    }

    public static function unschedule() {
        $timestamp = wp_next_scheduled(self::HOOK);
        while ($timestamp) {
            wp_unschedule_event($timestamp, self::HOOK);
            $timestamp = wp_next_scheduled(self::HOOK);
        }
    }
}
