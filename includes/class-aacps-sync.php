<?php

if (!defined('ABSPATH')) {
    exit;
}

class AACPS_Sync {
    /** @var AACPS_DB */
    private $db;

    /** @var AACPS_Logger */
    private $logger;

    /** @var bool */
    private $busy = false;

    /** @var array<int,bool> */
    private $queued_appointments = array();

    /** @var array<int,bool> */
    private $queued_bookings = array();

    /** @var array<int,bool> */
    private $queued_payments = array();

    public function __construct(AACPS_DB $db, AACPS_Logger $logger) {
        $this->db = $db;
        $this->logger = $logger;
    }

    public function register_hooks() {
        // Official Amelia appointment/payment hooks.
        add_action('amelia_before_appointment_status_updated', array($this, 'on_appointment_status_updating'), 20, 2);
        add_action('amelia_after_appointment_status_updated', array($this, 'on_appointment_status_updated'), 20, 2);
        add_action('amelia_after_appointment_updated', array($this, 'on_appointment_updated'), 20, 5);
        add_action('amelia_after_appointment_added', array($this, 'on_appointment_added'), 20, 3);
        add_action('amelia_after_booking_added', array($this, 'on_booking_added'), 20, 1);
        add_action('amelia_after_appointment_booking_saved', array($this, 'on_appointment_booking_saved'), 20, 3);
        add_action('amelia_after_payment_updated', array($this, 'on_payment_updated'), 20, 1);

        // Fired after Amelia's booking-status workflow and before its webhook is sent.
        add_action('AmeliaAppointmentBookingStatusUpdated', array($this, 'on_booking_status_updated_action'), 20, 3);

        // Deferred fallbacks handle Amelia versions that finish saving customer bookings
        // after the appointment-status action has already fired.
        add_action('shutdown', array($this, 'flush_queued_sync'), 99);
        add_action('aacps_deferred_approved_sync', array($this, 'run_deferred_appointment_sync'), 10, 1);
        add_action('aacps_deferred_booking_sync', array($this, 'run_deferred_booking_sync'), 10, 1);
    }

    public function on_appointment_status_updating($appointment, $requested_status) {
        if (!$this->approved_to_paid_hooks_active() || $this->normalize_status($requested_status) !== 'approved') {
            return;
        }

        $this->queue_from_payload($appointment, true);
    }

    public function on_appointment_status_updated($appointment, $requested_status) {
        if (!$this->approved_to_paid_hooks_active() || $this->normalize_status($requested_status) !== 'approved') {
            return;
        }

        $appointment_id = $this->extract_id($appointment);
        $this->queue_from_payload($appointment, true);

        if ($appointment_id) {
            // Force is safe here because Amelia explicitly requested Approved for this appointment.
            $this->sync_appointment_to_paid($appointment_id, 'appointment_status_hook', true);
            $this->schedule_deferred_appointment($appointment_id);
        }
    }

    public function on_appointment_updated($appointment, $old_appointment = null, $removed_bookings = null, $service = null, $payment_data = null) {
        if (!$this->approved_to_paid_hooks_active()) {
            return;
        }
        $appointment_id = $this->extract_id($appointment);
        $status = $this->status_from_payload($appointment);
        $force = $status === 'approved';

        if ($force) {
            $this->queue_from_payload($appointment, true);
        }

        if ($appointment_id) {
            $this->sync_appointment_to_paid($appointment_id, 'appointment_updated_hook', $force);
            if ($force) {
                $this->schedule_deferred_appointment($appointment_id);
            }
        }
    }

    public function on_appointment_added($appointment, $service = null, $payment_data = null) {
        if (!$this->approved_to_paid_hooks_active()) {
            return;
        }
        $appointment_id = $this->extract_id($appointment);
        $force = $this->status_from_payload($appointment) === 'approved';
        if ($force) {
            $this->queue_from_payload($appointment, true);
        }
        if ($appointment_id) {
            $this->sync_appointment_to_paid($appointment_id, 'appointment_added_hook', $force);
        }
    }

    public function on_booking_added($appointment) {
        if (!$this->approved_to_paid_hooks_active()) {
            return;
        }
        $appointment_id = $this->extract_id($appointment);
        $force = $this->status_from_payload($appointment) === 'approved';
        if ($force) {
            $this->queue_from_payload($appointment, true);
        }
        if ($appointment_id) {
            $this->sync_appointment_to_paid($appointment_id, 'booking_added_hook', $force);
        }
    }

    public function on_appointment_booking_saved($booking, $service = null, $appointment = null) {
        if (!$this->approved_to_paid_hooks_active()) {
            return;
        }
        $booking_array = $this->to_array($booking);
        $booking_id = absint($this->value($booking_array, array('id', 'customerBookingId', 'customer_booking_id'), 0));
        $approved = $this->status_from_payload($booking_array) === 'approved';

        if ($booking_id && $approved) {
            $this->queued_bookings[$booking_id] = true;
            $this->sync_booking_to_paid($booking_id, 'appointment_booking_saved_hook', true);
            $this->schedule_deferred_booking($booking_id);
        }

        if ($appointment && $approved) {
            $appointment_id = $this->extract_id($appointment);
            if ($appointment_id) {
                $this->queued_appointments[$appointment_id] = true;
            }
        }
    }

    public function on_booking_status_updated_action($reservation, $bookings = null, $container = null) {
        if (!$this->approved_to_paid_hooks_active()) {
            return;
        }
        $this->queue_from_payload($reservation, true);
        $this->queue_from_payload($bookings, true);

        foreach ($this->extract_booking_ids($bookings) as $booking_id) {
            $this->sync_booking_to_paid($booking_id, 'booking_status_action', true);
            $this->schedule_deferred_booking($booking_id);
        }

        $appointment_id = $this->extract_id($reservation);
        if ($appointment_id) {
            $this->sync_appointment_to_paid($appointment_id, 'booking_status_action', true);
            $this->schedule_deferred_appointment($appointment_id);
        }
    }

    public function on_payment_updated($payment) {
        if (!$this->paid_to_approved_hooks_active()) {
            return;
        }
        $payment_array = $this->to_array($payment);
        $payment_id = absint($this->value($payment_array, array('id', 'paymentId', 'payment_id'), 0));

        if ($payment_id) {
            // Amelia 9.7 can fire this hook with the request payload before the updated
            // database row is available to a second query. Re-read it at shutdown as
            // a fallback, while the browser performs an immediate post-save check.
            $this->queued_payments[$payment_id] = true;
        }

        $this->sync_payment_to_approved($payment, 'payment_updated_hook');
    }

    public function sync_appointment_to_paid($appointment_id, $source = 'manual', $force_approved = false) {
        $settings = AACPS_Plugin::get_settings();
        if (!$this->can_run($settings) || empty($settings['approved_to_paid_enabled']) || $this->busy) {
            return 0;
        }

        $appointment = $this->db->get_appointment($appointment_id);
        if (!$appointment || !$this->is_service_allowed($appointment, $settings)) {
            return 0;
        }

        $this->busy = true;
        $changed = 0;

        try {
            foreach ($this->db->get_bookings_for_appointment($appointment_id) as $booking) {
                $booking_status = strtolower((string) $this->value($booking, array('status'), ''));
                if (!$force_approved && $booking_status !== 'approved') {
                    continue;
                }

                if ($this->mark_booking_paid($booking, $appointment, $settings, $source)) {
                    $changed++;
                }
            }
        } finally {
            $this->busy = false;
        }

        return $changed;
    }

    public function sync_booking_to_paid($booking_id, $source = 'manual', $force_approved = false) {
        $settings = AACPS_Plugin::get_settings();
        if (!$this->can_run($settings) || empty($settings['approved_to_paid_enabled']) || $this->busy) {
            return false;
        }

        $booking = $this->db->get_booking(absint($booking_id));
        if (!$booking) {
            return false;
        }

        $status = $this->normalize_status($this->value($booking, array('status'), ''));

        $appointment_id = absint($this->value($booking, array('appointmentId', 'appointment_id'), 0));
        $appointment = $appointment_id ? $this->db->get_appointment($appointment_id) : null;
        if (!$appointment || !$this->is_service_allowed($appointment, $settings)) {
            return false;
        }

        $appointment_status = $this->normalize_status($this->value((array) $appointment, array('status'), ''));
        $booking_is_protected = $this->is_protected_booking_status($status);
        $effective_approved = ($status === 'approved' || $appointment_status === 'approved');

        // Amelia 9.8 may show an old/imported appointment as Approved while the
        // related customer-booking row remains stale Pending. Status & Amount
        // Synchronization should repair that Finance row, but never override a
        // canceled/rejected/no-show customer booking.
        if ($booking_is_protected || (!$force_approved && !$effective_approved)) {
            return false;
        }

        $this->busy = true;
        try {
            return $this->mark_booking_paid($booking, $appointment, $settings, $source);
        } finally {
            $this->busy = false;
        }
    }

    public function sync_payment_to_approved($payment, $source = 'manual') {
        $settings = AACPS_Plugin::get_settings();
        if (!$this->can_run($settings) || empty($settings['paid_to_approved_enabled']) || $this->busy) {
            return false;
        }

        $payment = $this->to_array($payment);
        $payment_id = absint($this->value($payment, array('id'), 0));
        if ($payment_id && (!$this->value($payment, array('customerBookingId'), null) || !$this->value($payment, array('status'), null))) {
            $db_payment = $this->db->get_payment($payment_id);
            if ($db_payment) {
                $payment = $db_payment;
            }
        }

        $status = strtolower((string) $this->value($payment, array('status'), ''));
        if ($status !== 'paid') {
            return false;
        }

        $booking_id = absint($this->value($payment, array('customerBookingId', 'customer_booking_id'), 0));
        if (!$booking_id) {
            return false;
        }

        $booking = $this->db->get_booking($booking_id);
        if (!$booking) {
            return false;
        }

        $appointment_id = absint($this->value($booking, array('appointmentId', 'appointment_id'), 0));
        $appointment = $appointment_id ? $this->db->get_appointment($appointment_id) : null;
        if (!$appointment || !$this->is_service_allowed($appointment, $settings)) {
            return false;
        }

        $this->busy = true;
        try {
            $amount = (float) $this->value($payment, array('amount'), 0);
            $total = $this->get_booking_total($booking, $appointment);

            if (!empty($settings['amount_sync_enabled']) && !empty($settings['use_total_when_zero']) && $amount <= 0 && $total > 0) {
                if (!empty($settings['test_mode'])) {
                    $this->logger->log('test_paid_amount_sync', array(
                        'appointment_id' => $appointment_id,
                        'customer_booking_id' => $booking_id,
                        'payment_id' => $payment_id,
                        'amount' => $total,
                        'message' => 'TEST MODE: Finance payment amount would be changed from zero to the booking total. Source: ' . $source,
                    ));
                } else {
                    if (!$payment_id) {
                        $this->logger->log('paid_amount_sync_error', array(
                            'appointment_id' => $appointment_id,
                            'customer_booking_id' => $booking_id,
                            'payment_id' => 0,
                            'amount' => $total,
                            'message' => 'Finance payment amount was not changed because the triggering Paid transaction had no reliable payment ID. Booking approval was skipped. Source: ' . $source,
                        ));
                        return false;
                    }
                    $this->db->begin_transaction();
                    $amount_updated = $this->db->update_payment($payment_id, array('amount' => $total));
                    $verified_payment = $amount_updated ? $this->db->get_payment($payment_id) : null;
                    $verified_amount = is_array($verified_payment) ? (float) $this->value($verified_payment, array('amount'), 0) : -1;
                    $verified_status = is_array($verified_payment) ? strtolower((string) $this->value($verified_payment, array('status'), '')) : '';
                    if ($amount_updated && $verified_status === 'paid' && abs($verified_amount - $total) < 0.0001) {
                        $this->db->commit();
                        $amount = $total;
                    } else {
                        $this->db->rollback();
                        $this->logger->log('paid_amount_sync_error', array(
                            'appointment_id' => $appointment_id,
                            'customer_booking_id' => $booking_id,
                            'payment_id' => $payment_id,
                            'amount' => $total,
                            'message' => 'Finance payment amount could not be verified; the database transaction was rolled back and booking approval was skipped. Source: ' . $source,
                        ));
                        return false;
                    }
                }
            }

            $old_status = strtolower((string) $this->value($booking, array('status'), ''));
            if ($old_status === 'approved') {
                return true;
            }
            if ($old_status !== 'pending') {
                return false;
            }

            if (!empty($settings['test_mode'])) {
                $this->logger->log('test_paid_to_approved', array(
                    'appointment_id' => $appointment_id,
                    'customer_booking_id' => $booking_id,
                    'payment_id' => $payment_id,
                    'old_status' => $old_status,
                    'new_status' => 'approved',
                    'amount' => $amount,
                    'message' => 'TEST MODE: Booking would be approved because Finance is Paid. Source: ' . $source,
                ));
                return true;
            }

            // When Finance is changed from Amelia admin, let Amelia's own status endpoint
            // perform the approval. That preserves its native post-booking workflow,
            // including the Appointment Approved notification. A direct SQL status update
            // changes the row but bypasses those notification actions.
            if ($this->should_use_browser_approval_workflow($source)) {
                $queued = $this->queue_official_approval($appointment_id, $booking_id, $payment_id, $booking);
                if ($queued) {
                    $this->logger->log('paid_to_approved_queued', array(
                        'appointment_id' => $appointment_id,
                        'customer_booking_id' => $booking_id,
                        'payment_id' => $payment_id,
                        'old_status' => $old_status,
                        'new_status' => 'approved',
                        'amount' => $amount,
                        'message' => 'Finance is Paid. Approval was queued for Amelia native status workflow so the Approved notification can be sent. Source: ' . $source,
                    ));
                }
                return true;
            }

            $this->db->begin_transaction();
            $updated = $this->db->update_booking($booking_id, array('status' => 'approved'));
            $recalculated = $updated ? $this->db->recalculate_appointment_status($appointment_id) : false;
            $verified_booking = ($updated && $recalculated) ? $this->db->get_booking($booking_id) : null;
            $verified_booking_status = is_array($verified_booking) ? strtolower((string) $this->value($verified_booking, array('status'), '')) : '';
            if ($updated && $recalculated && $verified_booking_status === 'approved') {
                $this->db->commit();
                $this->logger->log('paid_to_approved', array(
                    'appointment_id' => $appointment_id,
                    'customer_booking_id' => $booking_id,
                    'payment_id' => $payment_id,
                    'old_status' => $old_status,
                    'new_status' => 'approved',
                    'amount' => $amount,
                    'message' => 'Booking approved because Finance payment is Paid. Source: ' . $source,
                ));
                if ($source !== 'manual_preview_apply') {
                    do_action('aacps_booking_approved_from_payment', $booking_id, $payment_id, $appointment_id);
                }
            } else {
                $this->db->rollback();
                $updated = false;
                $this->logger->log('paid_to_approved_error', array(
                    'appointment_id' => $appointment_id,
                    'customer_booking_id' => $booking_id,
                    'payment_id' => $payment_id,
                    'old_status' => $old_status,
                    'new_status' => 'approved',
                    'amount' => $amount,
                    'message' => 'Booking approval could not be completed atomically; the database transaction was rolled back. Source: ' . $source,
                ));
            }

            return $updated;
        } finally {
            $this->busy = false;
        }
    }

    /**
     * Queue an appointment for approval through Amelia's own admin status endpoint.
     * The queue is scoped to the current WordPress user and consumed by admin JS
     * after the Finance payment request completes.
     */
    private function queue_official_approval($appointment_id, $booking_id, $payment_id, array $booking) {
        $user_id = get_current_user_id();
        if (!$user_id) {
            return false;
        }

        $key = 'aacps_approval_queue_' . $user_id;
        $stored_queue = get_transient($key);
        $queue = array();
        if (is_array($stored_queue)) {
            foreach ($stored_queue as $stored_item) {
                if (!is_array($stored_item)) {
                    continue;
                }
                $stored_appointment_id = absint(isset($stored_item['appointmentId']) ? $stored_item['appointmentId'] : 0);
                if ($stored_appointment_id) {
                    $queue[$stored_appointment_id] = $stored_item;
                }
            }
        }

        $appointment_id = absint($appointment_id);
        $booking_id = absint($booking_id);
        $payment_id = absint($payment_id);
        $package_customer_id = absint($this->value($booking, array('packageCustomerId', 'package_customer_id'), 0));

        // Do not enqueue another native approval after a successful request or
        // while the first request is still in flight.
        if (get_transient($this->native_approval_done_key($appointment_id, $booking_id))
            || get_transient($this->native_approval_lock_key($appointment_id, $booking_id))) {
            return false;
        }

        $queue[$appointment_id] = array(
            'appointmentId' => $appointment_id,
            'bookingId' => $booking_id,
            'paymentId' => $payment_id,
            'packageCustomerId' => $package_customer_id ?: null,
        );

        set_transient($key, $queue, 5 * MINUTE_IN_SECONDS);
        return true;
    }

    /**
     * Return and clear queued native Amelia approvals for the current admin user.
     */
    public function pop_official_approvals($user_id) {
        $user_id = absint($user_id);
        if (!$user_id) {
            return array();
        }

        $key = 'aacps_approval_queue_' . $user_id;
        $queue = get_transient($key);
        delete_transient($key);

        if (!is_array($queue)) {
            return array();
        }

        $clean = array();
        foreach ($queue as $item) {
            if (!is_array($item)) {
                continue;
            }
            $appointment_id = absint(isset($item['appointmentId']) ? $item['appointmentId'] : 0);
            $booking_id = absint(isset($item['bookingId']) ? $item['bookingId'] : 0);
            if (!$appointment_id || !$booking_id) {
                continue;
            }

            $booking = $this->db->get_booking($booking_id);
            $booking_status = is_array($booking) && isset($booking['status'])
                ? strtolower((string) $booking['status'])
                : '';
            if ($booking_status === 'approved') {
                set_transient($this->native_approval_done_key($appointment_id, $booking_id), 1, 5 * MINUTE_IN_SECONDS);
                continue;
            }

            $lock_key = $this->native_approval_lock_key($appointment_id, $booking_id);
            if (get_transient($lock_key) || get_transient($this->native_approval_done_key($appointment_id, $booking_id))) {
                continue;
            }
            set_transient($lock_key, 1, 2 * MINUTE_IN_SECONDS);

            $clean[] = array(
                'appointmentId' => $appointment_id,
                'bookingId' => $booking_id,
                'paymentId' => absint(isset($item['paymentId']) ? $item['paymentId'] : 0),
                'packageCustomerId' => !empty($item['packageCustomerId']) ? absint($item['packageCustomerId']) : null,
            );
        }

        return $clean;
    }

    /**
     * Complete or release the server-side native approval lock. A successful
     * request is remembered briefly so Amelia's multiple payment callbacks
     * cannot trigger the Approved workflow twice.
     */
    public function mark_official_approval_result($appointment_id, $booking_id, $success) {
        $appointment_id = absint($appointment_id);
        $booking_id = absint($booking_id);
        if (!$appointment_id || !$booking_id) {
            return;
        }

        delete_transient($this->native_approval_lock_key($appointment_id, $booking_id));
        if ($success) {
            set_transient($this->native_approval_done_key($appointment_id, $booking_id), 1, 5 * MINUTE_IN_SECONDS);
        } else {
            delete_transient($this->native_approval_done_key($appointment_id, $booking_id));
        }
    }

    private function native_approval_lock_key($appointment_id, $booking_id) {
        return 'aacps_native_lock_' . absint($appointment_id) . '_' . absint($booking_id);
    }

    private function native_approval_done_key($appointment_id, $booking_id) {
        return 'aacps_native_done_' . absint($appointment_id) . '_' . absint($booking_id);
    }

    private function should_use_browser_approval_workflow($source) {
        $browser_sources = array(
            'payment_updated_hook',
            'payment_confirmed_ajax',
            'payment_shutdown_hook',
        );

        if (!in_array($source, $browser_sources, true) || !wp_doing_ajax() || !is_user_logged_in()) {
            return false;
        }

        return current_user_can('manage_options')
            || current_user_can('amelia_write_status_appointments')
            || current_user_can('amelia_write_appointments');
    }

    private function is_protected_booking_status($status) {
        $status = $this->normalize_status($status);
        return in_array($status, array('canceled', 'cancelled', 'rejected', 'no-show', 'noshow'), true);
    }

    private function approved_to_paid_candidate_statuses(array $settings) {
        $statuses = array('pending');
        if (!empty($settings['allow_partial_to_full'])) {
            $statuses[] = 'partiallypaid';
        }
        if (!empty($settings['allow_paid_amount_correction'])) {
            $statuses[] = 'paid';
        }
        return array_values(array_unique($statuses));
    }

    public function reconcile($limit = 100) {
        $settings = AACPS_Plugin::get_settings();
        if (!$this->can_run($settings) || $this->busy) {
            return array('approved_to_paid' => 0, 'paid_to_approved' => 0);
        }

        $configured_limit = AACPS_Plugin::normalize_reconcile_limit(isset($settings['max_reconcile_per_run']) ? $settings['max_reconcile_per_run'] : AACPS_Plugin::MAX_RECONCILE_PER_RUN);
        $limit = max(1, min(absint($limit), $configured_limit));
        $counts = array('approved_to_paid' => 0, 'paid_to_approved' => 0);
        $processed_bookings = array();
        $remaining = $limit;

        if (!empty($settings['paid_to_approved_enabled']) && $remaining > 0) {
            foreach ($this->db->get_paid_pending_candidates($limit) as $payment) {
                $booking_id = absint($this->value($payment, array('customerBookingId', 'customer_booking_id'), 0));
                if (!$booking_id || isset($processed_bookings[$booking_id])) {
                    continue;
                }
                $processed_bookings[$booking_id] = true;
                if ($this->sync_payment_to_approved($payment, 'reconciliation')) {
                    $counts['paid_to_approved']++;
                    $remaining--;
                }
                if ($remaining <= 0) {
                    break;
                }
            }
        }

        if (!empty($settings['approved_to_paid_enabled']) && $remaining > 0) {
            foreach ($this->db->get_approved_unpaid_candidates($limit, $this->approved_to_paid_candidate_statuses($settings), !empty($settings['allow_create_missing_payment'])) as $booking) {
                $booking_id = absint($this->value($booking, array('id'), 0));
                if (!$booking_id || isset($processed_bookings[$booking_id])) {
                    continue;
                }
                $processed_bookings[$booking_id] = true;
                if ($this->sync_booking_to_paid($booking_id, 'reconciliation')) {
                    $counts['approved_to_paid']++;
                    $remaining--;
                }
                if ($remaining <= 0) {
                    break;
                }
            }
        }

        update_option('aacps_last_reconciliation', array(
            'time' => current_time('mysql'),
            'counts' => $counts,
        ), false);

        return $counts;
    }

    public function preview_reconcile($limit = 100) {
        $settings = AACPS_Plugin::get_settings();
        $limit = max(1, min(100, absint($limit)));
        $items = array();
        $previewed_bookings = array();

        $diagnostics = $this->db->get_reconciliation_diagnostics(
            isset($settings['service_ids']) && is_array($settings['service_ids']) ? $settings['service_ids'] : array()
        );

        // Stable 1.8.40 preview behavior: diagnostics are read-only and remain
        // visible even when a live sync direction is disabled. Apply/scheduled
        // execution still honors all safety gates and enabled directions.
        foreach ($this->db->get_paid_pending_candidates($limit) as $payment) {
            $payment_id = absint($this->value($payment, array('id'), 0));
            $booking_id = absint($this->value($payment, array('customerBookingId', 'customer_booking_id'), 0));
            if (!$booking_id || isset($previewed_bookings[$booking_id])) {
                continue;
            }
            $previewed_bookings[$booking_id] = true;
            $booking = $this->db->get_booking($booking_id);
            $appointment_id = is_array($booking) ? absint($this->value($booking, array('appointmentId', 'appointment_id'), 0)) : 0;
            $appointment = $appointment_id ? $this->db->get_appointment($appointment_id) : null;
            if (!$booking || !$appointment || !$this->is_service_allowed($appointment, $settings)) {
                continue;
            }
            $items[] = array(
                'type' => 'paid_to_approved',
                'appointment_id' => $appointment_id,
                'booking_id' => $booking_id,
                'payment_id' => $payment_id,
                'old_status' => strtolower((string) $this->value($booking, array('status'), '')),
                'new_status' => 'approved',
                'amount' => (float) $this->value($payment, array('amount'), 0),
                'note' => 'Paid Finance transaction with a Pending booking.',
            );
            if (count($items) >= $limit) {
                break;
            }
        }

        if (count($items) < $limit) {
            foreach ($this->db->get_approved_unpaid_candidates($limit) as $booking) {
                $booking_id = absint($this->value($booking, array('id'), 0));
                if (!$booking_id || isset($previewed_bookings[$booking_id])) {
                    continue;
                }
                $previewed_bookings[$booking_id] = true;

                $booking_status = $this->normalize_status($this->value($booking, array('status'), ''));
                if ($this->is_protected_booking_status($booking_status)) {
                    continue;
                }

                $appointment_id = absint($this->value($booking, array('appointmentId', 'appointment_id'), 0));
                $appointment = $appointment_id ? $this->db->get_appointment($appointment_id) : null;
                if (!$appointment || !$this->is_service_allowed($appointment, $settings)) {
                    continue;
                }

                $appointment_status = $this->normalize_status($this->value((array) $appointment, array('status'), ''));
                if ($booking_status !== 'approved' && $appointment_status !== 'approved') {
                    continue;
                }

                $analysis = $this->analyze_booking_payment_target($booking, $appointment, $settings);
                if (empty($analysis['actionable']) || (string) $analysis['old_status'] !== 'pending') {
                    continue;
                }

                $note = (string) $analysis['note'];
                if ($booking_status !== 'approved' && $appointment_status === 'approved') {
                    $note .= ' Appointment is Approved while the customer-booking row is stale Pending; appointment status is used as the repair authority.';
                }

                $items[] = array(
                    'type' => 'approved_to_paid',
                    'appointment_id' => $appointment_id,
                    'booking_id' => $booking_id,
                    'payment_id' => absint($analysis['payment_id']),
                    'old_status' => (string) $analysis['old_status'],
                    'new_status' => 'paid',
                    'amount' => (float) $analysis['amount'],
                    'note' => $note,
                );
                if (count($items) >= $limit) {
                    break;
                }
            }
        }

        $preview_counts = array(
            'paid_to_approved' => count(array_filter($items, function($item) { return $item['type'] === 'paid_to_approved'; })),
            'approved_to_paid' => count(array_filter($items, function($item) { return $item['type'] === 'approved_to_paid'; })),
        );

        return array(
            'items' => $items,
            'counts' => array(
                'paid_to_approved' => isset($diagnostics['paid_to_approved']) ? absint($diagnostics['paid_to_approved']) : $preview_counts['paid_to_approved'],
                'approved_to_paid' => isset($diagnostics['approved_to_paid']) ? absint($diagnostics['approved_to_paid']) : $preview_counts['approved_to_paid'],
            ),
            'preview_counts' => $preview_counts,
            'diagnostics' => $diagnostics,
            'generated_at' => current_time('mysql'),
        );
    }

    public function apply_reconcile_preview(array $items) {
        $settings = AACPS_Plugin::get_settings();
        $max = AACPS_Plugin::normalize_reconcile_limit(isset($settings['max_reconcile_per_run']) ? $settings['max_reconcile_per_run'] : AACPS_Plugin::MAX_RECONCILE_PER_RUN);
        $counts = array('approved_to_paid' => 0, 'paid_to_approved' => 0, 'skipped' => 0, 'deferred' => max(0, count($items) - $max));
        foreach (array_slice($items, 0, $max) as $item) {
            if (!is_array($item) || empty($item['type'])) {
                $counts['skipped']++;
                continue;
            }
            if ($item['type'] === 'paid_to_approved') {
                $payment = $this->db->get_payment(absint(isset($item['payment_id']) ? $item['payment_id'] : 0));
                if ($payment && $this->sync_payment_to_approved($payment, 'manual_preview_apply')) {
                    $counts['paid_to_approved']++;
                } else {
                    $counts['skipped']++;
                }
            } elseif ($item['type'] === 'approved_to_paid') {
                if ($this->sync_booking_to_paid(absint(isset($item['booking_id']) ? $item['booking_id'] : 0), 'manual_preview_apply')) {
                    $counts['approved_to_paid']++;
                } else {
                    $counts['skipped']++;
                }
            }
        }
        update_option('aacps_last_reconciliation', array('time' => current_time('mysql'), 'counts' => $counts), false);
        return $counts;
    }

    public function preview_auto_cancel($limit = 100) {
        $settings = AACPS_Plugin::get_settings();
        $seconds = $this->timeout_seconds($settings);
        $limit = max(1, min(500, absint($limit)));
        if ($seconds <= 0) {
            return array('items' => array(), 'counts' => array('cancel' => 0, 'protected' => 0), 'generated_at' => current_time('mysql'));
        }
        $cutoff = gmdate('Y-m-d H:i:s', time() - $seconds);
        $items = array();
        $protected = 0;
        foreach ($this->db->get_stale_pending_bookings($cutoff, $limit) as $booking) {
            $booking_id = absint($this->value($booking, array('id'), 0));
            $appointment_id = absint($this->value($booking, array('appointmentId', 'appointment_id'), 0));
            $service_id = absint($this->value($booking, array('_aacps_service_id'), 0));
            if (!$booking_id || !$appointment_id || !$this->service_id_allowed($service_id, $settings)) {
                continue;
            }
            $payment_state = $this->payment_state($booking_id);
            $is_protected = $this->is_protected_from_cancel($payment_state, $settings);
            if ($is_protected) {
                $protected++;
            }
            $items[] = array(
                'appointment_id' => $appointment_id,
                'booking_id' => $booking_id,
                'service_id' => $service_id,
                'created_at' => isset($booking['_aacps_created']) ? (string) $booking['_aacps_created'] : '',
                'paid_amount' => (float) $payment_state['paid_amount'],
                'protected' => $is_protected ? 1 : 0,
                'note' => $is_protected ? 'Protected by the current paid/partial-payment rules.' : 'Pending and older than the configured timeout.',
            );
        }
        return array(
            'items' => $items,
            'counts' => array('cancel' => count(array_filter($items, function($item) { return empty($item['protected']); })), 'protected' => $protected),
            'generated_at' => current_time('mysql'),
        );
    }

    public function apply_auto_cancel_preview(array $items) {
        $settings = AACPS_Plugin::get_settings();
        if (!$this->can_run($settings) || empty($settings['auto_cancel_enabled'])) {
            return array('canceled' => 0, 'protected' => 0, 'skipped' => count($items));
        }
        $max = max(1, min(100, absint(isset($settings['max_auto_cancel_per_run']) ? $settings['max_auto_cancel_per_run'] : 25)));
        $counts = array('canceled' => 0, 'protected' => 0, 'skipped' => max(0, count($items) - $max));
        foreach (array_slice($items, 0, $max) as $item) {
            if (!is_array($item) || !empty($item['protected'])) {
                $counts['protected']++;
                continue;
            }
            $booking_id = absint(isset($item['booking_id']) ? $item['booking_id'] : 0);
            $appointment_id = absint(isset($item['appointment_id']) ? $item['appointment_id'] : 0);
            $booking = $booking_id ? $this->db->get_booking($booking_id) : null;
            if (!$booking || strtolower((string) $this->value($booking, array('status'), '')) !== 'pending') {
                $counts['skipped']++;
                continue;
            }
            $payment_state = $this->payment_state($booking_id);
            if ($this->is_protected_from_cancel($payment_state, $settings)) {
                $counts['protected']++;
                continue;
            }
            if ($this->cancel_booking_atomically($booking_id, $appointment_id, $payment_state['paid_amount'], 'manual_preview_apply')) {
                $counts['canceled']++;
            } else {
                $counts['skipped']++;
            }
        }
        update_option('aacps_last_auto_cancel', array('time' => current_time('mysql'), 'counts' => $counts), false);
        return $counts;
    }

    public function auto_cancel($limit = 500) {
        $settings = AACPS_Plugin::get_settings();
        if (!$this->can_run($settings) || empty($settings['auto_cancel_enabled']) || $this->busy) {
            return array('canceled' => 0, 'protected' => 0, 'tested' => 0);
        }

        $configured_limit = max(1, min(100, absint(isset($settings['max_auto_cancel_per_run']) ? $settings['max_auto_cancel_per_run'] : 25)));
        $limit = max(1, min(absint($limit), $configured_limit));
        $seconds = $this->timeout_seconds($settings);
        if ($seconds <= 0) {
            return array('canceled' => 0, 'protected' => 0, 'tested' => 0);
        }

        $cutoff = gmdate('Y-m-d H:i:s', time() - $seconds);
        $counts = array('canceled' => 0, 'protected' => 0, 'tested' => 0);

        $this->busy = true;
        try {
            foreach ($this->db->get_stale_pending_bookings($cutoff, $limit) as $booking) {
                $booking_id = absint($this->value($booking, array('id'), 0));
                $appointment_id = absint($this->value($booking, array('appointmentId', 'appointment_id'), 0));
                $service_id = absint($this->value($booking, array('_aacps_service_id'), 0));

                if (!$booking_id || !$appointment_id || !$this->service_id_allowed($service_id, $settings)) {
                    continue;
                }

                $payment_state = $this->payment_state($booking_id);
                if ($this->is_protected_from_cancel($payment_state, $settings)) {
                    $counts['protected']++;
                    continue;
                }

                if (!empty($settings['test_mode'])) {
                    $counts['tested']++;
                    $this->logger->log('test_auto_cancel', array(
                        'appointment_id' => $appointment_id,
                        'customer_booking_id' => $booking_id,
                        'old_status' => 'pending',
                        'new_status' => 'canceled',
                        'amount' => $payment_state['paid_amount'],
                        'message' => 'TEST MODE: Pending booking would be canceled after the configured timeout.',
                    ));
                    continue;
                }

                if ($this->cancel_booking_atomically($booking_id, $appointment_id, $payment_state['paid_amount'], 'scheduled')) {
                    $counts['canceled']++;
                }
            }
        } finally {
            $this->busy = false;
        }

        update_option('aacps_last_auto_cancel', array(
            'time' => current_time('mysql'),
            'counts' => $counts,
        ), false);

        return $counts;
    }

    private function mark_booking_paid(array $booking, array $appointment, array $settings, $source) {
        $booking_id = absint($this->value($booking, array('id'), 0));
        $appointment_id = absint($this->value($booking, array('appointmentId', 'appointment_id'), 0));
        if (!$booking_id || !$appointment_id) {
            return false;
        }

        $booking_status = $this->normalize_status($this->value($booking, array('status', '_aacps_booking_status'), ''));
        if ($this->is_protected_booking_status($booking_status)) {
            $this->logger->log('safety_skipped_payment', array(
                'appointment_id' => $appointment_id,
                'customer_booking_id' => $booking_id,
                'payment_id' => 0,
                'old_status' => $booking_status,
                'new_status' => '',
                'amount' => 0,
                'message' => 'Finance synchronization was skipped because the customer-booking status is terminal/protected (' . $booking_status . '). Source: ' . $source,
            ));
            return false;
        }

        $analysis = $this->analyze_booking_payment_target($booking, $appointment, $settings);
        if (empty($analysis['actionable'])) {
            if (!empty($analysis['note'])) {
                $dedupe = 'aacps_safety_skip_' . md5($booking_id . '|' . $analysis['note']);
                if (false === get_transient($dedupe)) {
                    set_transient($dedupe, 1, 12 * HOUR_IN_SECONDS);
                    $this->logger->log('safety_skipped_payment', array(
                        'appointment_id' => $appointment_id,
                        'customer_booking_id' => $booking_id,
                        'payment_id' => absint($analysis['payment_id']),
                        'old_status' => (string) $analysis['old_status'],
                        'new_status' => '',
                        'amount' => (float) $analysis['amount'],
                        'message' => (string) $analysis['note'] . ' Source: ' . $source,
                    ));
                }
            }
            return false;
        }

        $target_id = absint($analysis['payment_id']);
        $old_status = (string) $analysis['old_status'];
        $old_amount = (float) $analysis['old_amount'];
        $synced_amount = (float) $analysis['amount'];
        $create = !empty($analysis['create']);

        if (!empty($settings['test_mode'])) {
            $this->logger->log('test_approved_to_paid', array(
                'appointment_id' => $appointment_id,
                'customer_booking_id' => $booking_id,
                'payment_id' => $target_id,
                'old_status' => $old_status,
                'new_status' => 'paid',
                'amount' => $synced_amount,
                'message' => 'TEST MODE: Finance would be marked Paid. Old amount: ' . number_format($old_amount, 2, '.', '') . '; proposed amount: ' . number_format($synced_amount, 2, '.', '') . '. Source: ' . $source,
            ));
            return true;
        }

        $payment_data = array('status' => 'paid');
        if (empty($settings['preserve_payment_datetime']) || strtolower($old_status) !== 'paid') {
            $payment_data['dateTime'] = current_time('mysql');
        }
        if (!empty($settings['amount_sync_enabled'])) {
            $payment_data['amount'] = $synced_amount;
        }

        $this->db->begin_transaction();
        $success = false;
        if ($target_id) {
            $success = $this->db->update_payment($target_id, $payment_data);
        } elseif ($create) {
            $insert = array_merge($payment_data, array(
                'customerBookingId' => $booking_id,
                'amount' => !empty($settings['amount_sync_enabled']) ? $synced_amount : 0,
                'gateway' => !empty($settings['default_gateway']) ? $settings['default_gateway'] : 'onSite',
                'gatewayTitle' => '',
                'entity' => 'appointment',
                'created' => current_time('mysql'),
                'data' => '[]',
            ));
            $target_id = $this->db->insert_payment($insert);
            $success = $target_id > 0;
        }

        if ($success && $target_id) {
            $verified = $this->db->get_payment($target_id);
            $verified_status = strtolower((string) $this->value((array) $verified, array('status'), ''));
            $verified_amount = (float) $this->value((array) $verified, array('amount'), 0);
            if ($verified_status !== 'paid' || (!empty($settings['amount_sync_enabled']) && abs($verified_amount - $synced_amount) >= 0.0001)) {
                $success = false;
            }
        }

        if ($success) {
            $this->db->commit();
            $this->logger->log('approved_to_paid', array(
                'appointment_id' => $appointment_id,
                'customer_booking_id' => $booking_id,
                'payment_id' => $target_id,
                'old_status' => $old_status,
                'new_status' => 'paid',
                'amount' => $synced_amount,
                'message' => 'Finance payment synchronized atomically. Old amount: ' . number_format($old_amount, 2, '.', '') . '; new amount: ' . number_format($synced_amount, 2, '.', '') . '. Source: ' . $source,
            ));
            do_action('aacps_payment_paid_from_approval', $target_id, $booking_id, $appointment_id, $synced_amount);
        } else {
            $this->db->rollback();
            $error = method_exists($this->db, 'last_error') ? $this->db->last_error() : '';
            $this->logger->log('approved_to_paid_error', array(
                'appointment_id' => $appointment_id,
                'customer_booking_id' => $booking_id,
                'payment_id' => $target_id,
                'old_status' => $old_status,
                'new_status' => 'paid',
                'amount' => $synced_amount,
                'message' => 'Finance synchronization failed verification and was rolled back. Source: ' . $source . ($error ? ' Database error: ' . $error : ''),
            ));
        }
        return $success;
    }

    private function analyze_booking_payment_target(array $booking, array $appointment, array $settings) {
        $booking_id = absint($this->value($booking, array('id'), 0));
        $total = $this->get_booking_total($booking, $appointment);
        $payments = $this->db->get_payments_for_booking($booking_id);
        $target = $this->choose_payment_target($payments, $settings);
        $target_id = $target ? absint($this->value($target, array('id'), 0)) : 0;
        $old_status = $target ? strtolower((string) $this->value($target, array('status'), '')) : 'missing';
        $old_amount = $target ? (float) $this->value($target, array('amount'), 0) : 0.0;

        $other_settled = 0.0;
        $settled_count = 0;
        foreach ($payments as $payment) {
            $payment_id = absint($this->value($payment, array('id'), 0));
            if ($target_id && $payment_id === $target_id) {
                continue;
            }
            $payment_status = strtolower((string) $this->value($payment, array('status'), ''));
            if (in_array($payment_status, array('paid', 'partiallypaid'), true)) {
                $settled_count++;
                $other_settled += max(0, (float) $this->value($payment, array('amount'), 0));
            }
        }
        $synced_amount = max(0, round($total - $other_settled, 2));

        if (!empty($settings['amount_sync_enabled']) && $total <= 0) {
            return array('actionable' => false, 'payment_id' => $target_id, 'old_status' => $old_status, 'old_amount' => $old_amount, 'amount' => 0, 'create' => false, 'note' => 'Payment synchronization was skipped because a positive booking total could not be verified.');
        }
        if ($target && $old_status === 'pending' && !empty($settings['amount_sync_enabled']) && $synced_amount <= 0 && $other_settled > 0) {
            return array('actionable' => false, 'payment_id' => $target_id, 'old_status' => $old_status, 'old_amount' => $old_amount, 'amount' => 0, 'create' => false, 'note' => 'Pending payment was left unchanged because other settled payments already cover the verified booking total.');
        }

        if ($target && $old_status === 'paid') {
            if ($settled_count > 0) {
                return array('actionable' => false, 'payment_id' => $target_id, 'old_status' => $old_status, 'old_amount' => $old_amount, 'amount' => $synced_amount, 'create' => false, 'note' => 'Paid amount correction was skipped because multiple settled payment rows exist for this booking.');
            }
            if (empty($settings['allow_paid_amount_correction'])) {
                return array('actionable' => false, 'payment_id' => $target_id, 'old_status' => $old_status, 'old_amount' => $old_amount, 'amount' => $synced_amount, 'create' => false, 'note' => 'Existing Paid payment was left unchanged because paid-amount correction is disabled.');
            }
            if (empty($settings['amount_sync_enabled']) || abs($old_amount - $synced_amount) < 0.0001) {
                return array('actionable' => false, 'payment_id' => $target_id, 'old_status' => $old_status, 'old_amount' => $old_amount, 'amount' => $synced_amount, 'create' => false, 'note' => 'Existing Paid payment already matches the permitted synchronization rule.');
            }
        }

        if (!$target) {
            if (!empty($payments)) {
                $statuses = array_map(function($payment) {
                    return strtolower((string) $this->value($payment, array('status'), ''));
                }, $payments);
                if (in_array('paid', $statuses, true)) {
                    return array('actionable' => false, 'payment_id' => 0, 'old_status' => 'paid', 'old_amount' => 0, 'amount' => $synced_amount, 'create' => false, 'note' => '');
                }
                if (in_array('partiallypaid', $statuses, true) && empty($settings['allow_partial_to_full'])) {
                    return array('actionable' => false, 'payment_id' => 0, 'old_status' => 'partiallyPaid', 'old_amount' => 0, 'amount' => $synced_amount, 'create' => false, 'note' => 'Partially Paid payment was protected because partial-to-full conversion is disabled.');
                }
                return array('actionable' => false, 'payment_id' => 0, 'old_status' => 'ineligible', 'old_amount' => 0, 'amount' => $synced_amount, 'create' => false, 'note' => 'No eligible payment was changed. Only Pending payments are eligible unless a specific override is explicitly enabled.');
            }
            if (empty($settings['allow_create_missing_payment'])) {
                return array('actionable' => false, 'payment_id' => 0, 'old_status' => 'missing', 'old_amount' => 0, 'amount' => $synced_amount, 'create' => false, 'note' => 'No Finance payment exists and automatic payment creation is disabled.');
            }
        }

        return array(
            'actionable' => true,
            'payment_id' => $target_id,
            'old_status' => $old_status,
            'old_amount' => $old_amount,
            'amount' => $synced_amount,
            'create' => !$target,
            'note' => !$target ? 'A missing On-site Finance payment will be created because the explicit setting is enabled.' : 'Eligible Finance payment will be updated.',
        );
    }

    private function choose_payment_target(array $payments, array $settings) {
        foreach ($payments as $payment) {
            if (strtolower((string) $this->value($payment, array('status'), '')) === 'pending') {
                return $payment;
            }
        }
        if (!empty($settings['allow_partial_to_full'])) {
            foreach ($payments as $payment) {
                if (strtolower((string) $this->value($payment, array('status'), '')) === 'partiallypaid') {
                    return $payment;
                }
            }
        }
        if (!empty($settings['allow_paid_amount_correction'])) {
            foreach ($payments as $payment) {
                if (strtolower((string) $this->value($payment, array('status'), '')) === 'paid') {
                    return $payment;
                }
            }
        }
        return null;
    }

    private function cancel_booking_atomically($booking_id, $appointment_id, $paid_amount, $source) {
        $this->db->begin_transaction();
        $updated = $this->db->update_booking($booking_id, array('status' => 'canceled'));
        $recalculated = $updated ? $this->db->recalculate_appointment_status($appointment_id) : false;
        $verified_booking = ($updated && $recalculated) ? $this->db->get_booking($booking_id) : null;
        $verified_status = is_array($verified_booking) ? strtolower((string) $this->value($verified_booking, array('status'), '')) : '';
        if (!$updated || !$recalculated || !in_array($verified_status, array('canceled', 'cancelled'), true)) {
            $this->db->rollback();
            $this->logger->log('auto_cancel_error', array(
                'appointment_id' => $appointment_id,
                'customer_booking_id' => $booking_id,
                'old_status' => 'pending',
                'new_status' => 'canceled',
                'amount' => $paid_amount,
                'message' => 'Auto-cancel could not be completed atomically; the database transaction was rolled back. Source: ' . $source,
            ));
            return false;
        }
        $this->db->commit();
        $this->logger->log('auto_cancel', array(
            'appointment_id' => $appointment_id,
            'customer_booking_id' => $booking_id,
            'old_status' => 'pending',
            'new_status' => 'canceled',
            'amount' => $paid_amount,
            'message' => 'Pending booking canceled after the configured timeout. Source: ' . $source,
        ));
        do_action('aacps_booking_auto_canceled', $booking_id, $appointment_id);
        return true;
    }

    private function get_booking_total(array $booking, array $appointment) {
        $persons = max(1, absint($this->value($booking, array('persons'), 1)));

        /*
         * Prefer an explicit booking-level FINAL total whenever Amelia provides
         * one in a hook/API payload. These fields already represent the value
         * shown in Amelia's Total Price column and may include coupon/tax rules.
         *
         * Do not compare this against the pre-coupon base price with max().
         * Doing so would overwrite a legitimate discounted total (for example
         * 1,840) with the original service/extras subtotal (for example 2,300).
         */
        foreach (array('totalPrice', 'bookingTotal', 'calculatedPrice', 'fullPrice', 'total') as $key) {
            $value = $this->value($booking, array($key), null);
            if ($value !== null && $value !== '' && is_numeric($value) && (float) $value > 0) {
                return round(max(0, (float) $value), 2);
            }
        }

        // Amelia's customer-booking price fields represent the service portion.
        // Build the subtotal, add selected extras, then apply the booking coupon
        // when no explicit final total was available in the payload.
        $base_candidates = array();
        foreach (array('bookedPrice', 'price', 'amount') as $key) {
            $value = $this->value($booking, array($key), null);
            if ($value === null || $value === '' || !is_numeric($value)) {
                continue;
            }

            $price = max(0, (float) $value);
            $aggregated = $this->value($booking, array('aggregatedPrice'), null);
            if ($aggregated !== null && !$this->truthy($aggregated) && $persons > 1) {
                $price *= $persons;
            }
            if ($price > 0) {
                $base_candidates[] = $price;
            }
        }

        $booking_id = absint($this->value($booking, array('id', 'customerBookingId', 'customer_booking_id'), 0));
        $extras_total = $this->get_booking_extras_total($booking, $booking_id, $persons);

        // Some Amelia list/payment payloads already expose this calculated sum.
        foreach (array('bookingExtrasSum', 'extrasSum', 'extraTotal', 'extrasTotal') as $key) {
            $value = $this->value($booking, array($key), null);
            if ($value !== null && $value !== '' && is_numeric($value) && (float) $value > $extras_total) {
                $extras_total = (float) $value;
            }
        }

        if (!empty($base_candidates)) {
            $subtotal = round(max($base_candidates) + $extras_total, 2);
            return $this->apply_booking_coupon($subtotal, $booking);
        }

        // Some Amelia versions expose a useful price only on the appointment.
        // This is a fallback only; booking-level price snapshots are preferred.
        foreach (array('totalPrice', 'bookingTotal', 'calculatedPrice', 'total', 'price', 'amount') as $key) {
            $value = $this->value($appointment, array($key), null);
            if ($value !== null && $value !== '' && is_numeric($value) && (float) $value > 0) {
                $subtotal = round(max(0, (float) $value + $extras_total), 2);
                return $this->apply_booking_coupon($subtotal, $booking);
            }
        }

        // Do not let an existing zero-value payment hide the actual service price.
        $service_id = absint($this->value($appointment, array('serviceId', 'service_id'), 0));
        $price = $service_id ? $this->db->get_service_price($service_id) : 0.0;
        $subtotal = round(max(0, ($price * $persons) + $extras_total), 2);
        return $this->apply_booking_coupon($subtotal, $booking);
    }

    /**
     * Apply the coupon attached to this Amelia customer booking.
     *
     * Amelia stores the booked service snapshot in customer_bookings.price and
     * the coupon separately via couponId. The Bookings screen's Total Price is
     * the post-coupon amount, so Approved -> Paid synchronization must use the
     * discounted value rather than the original service/extras subtotal.
     *
     * If a complete coupon object is present in the hook payload it is preferred;
     * otherwise the canonical Amelia coupons row is read by couponId. No coupon
     * definition, booking, appointment, or Total Price value is modified here.
     */
    private function apply_booking_coupon($subtotal, array $booking) {
        $subtotal = round(max(0, (float) $subtotal), 2);
        if ($subtotal <= 0) {
            return 0.0;
        }

        $coupon = $this->to_array($this->value($booking, array('coupon'), array()));
        $coupon_id = absint($this->value($booking, array('couponId', 'coupon_id'), 0));

        if (empty($coupon) && $coupon_id) {
            $db_coupon = $this->db->get_coupon($coupon_id);
            $coupon = is_array($db_coupon) ? $db_coupon : array();
        }

        if (empty($coupon)) {
            return $subtotal;
        }

        $discount = $this->first_numeric_value($coupon, array('discount', 'discountPercent', 'percentage'));
        $deduction = $this->first_numeric_value($coupon, array('deduction', 'fixedDeduction', 'fixedAmount'));
        $discount = $discount === null ? 0.0 : max(0, min(100, (float) $discount));
        $deduction = $deduction === null ? 0.0 : max(0, (float) $deduction);

        // Amelia coupons are configured as either percentage OR fixed deduction.
        // A positive percentage takes precedence; fixed deduction is the fallback.
        if ($discount > 0) {
            return round(max(0, $subtotal * (1 - ($discount / 100))), 2);
        }
        if ($deduction > 0) {
            return round(max(0, $subtotal - $deduction), 2);
        }

        return $subtotal;
    }

    /**
     * Calculate the price of extras selected for one customer booking.
     *
     * Payload data is preferred because it can contain a booking-time price
     * snapshot. When hooks provide only the raw booking row, the relation and
     * extras tables are read through AACPS_DB. An extra marked aggregatedPrice
     * is multiplied by the number of people, matching Amelia's extras rule.
     */
    private function get_booking_extras_total(array $booking, $booking_id, $persons) {
        $payload_rows = $this->normalize_extras_rows($this->value($booking, array('extras'), array()));
        $payload_total = $this->calculate_extras_rows_total($payload_rows, $persons);

        // Raw database booking rows do not contain their selected extras. Also,
        // some Amelia payloads contain only extraId + quantity, so compare the
        // payload calculation with the canonical booking-to-extras relation.
        $database_total = 0.0;
        if ($booking_id) {
            $database_total = $this->calculate_extras_rows_total(
                $this->db->get_booking_extras($booking_id),
                $persons
            );
        }

        return round(max(0, $payload_total, $database_total), 2);
    }

    private function calculate_extras_rows_total(array $rows, $persons) {
        $total = 0.0;
        foreach ($rows as $row) {
            $row = $this->to_array($row);
            if (empty($row)) {
                continue;
            }

            $nested = $this->to_array($this->value($row, array('extra', 'bookable'), array()));

            $price = $this->first_numeric_value($row, array(
                'price', 'extraPrice', 'bookedPrice', '_aacps_extra_price',
            ));
            if ($price === null && !empty($nested)) {
                $price = $this->first_numeric_value($nested, array('price', 'extraPrice', 'bookedPrice'));
            }
            if ($price === null || $price <= 0) {
                continue;
            }

            $quantity = $this->first_numeric_value($row, array('quantity', 'qty'));
            if ($quantity === null && !empty($nested)) {
                $quantity = $this->first_numeric_value($nested, array('quantity', 'qty'));
            }
            $quantity = max(1, (int) round($quantity === null ? 1 : $quantity));

            $aggregated = $this->first_present_value($row, array(
                'aggregatedPrice', 'aggregated_price', '_aacps_extra_aggregated_price',
            ));
            if ($aggregated === null && !empty($nested)) {
                $aggregated = $this->first_present_value($nested, array('aggregatedPrice', 'aggregated_price'));
            }

            $line_total = max(0, (float) $price) * $quantity;
            if ($aggregated !== null && $this->truthy($aggregated) && $persons > 1) {
                $line_total *= $persons;
            }
            $total += $line_total;
        }

        return round(max(0, $total), 2);
    }

    private function normalize_extras_rows($raw) {
        if (is_string($raw)) {
            $decoded = json_decode($raw, true);
            $raw = is_array($decoded) ? $decoded : array();
        } elseif (is_object($raw)) {
            $raw = $this->to_array($raw);
        }

        if (!is_array($raw) || empty($raw)) {
            return array();
        }

        // Accept both a list and a single extra object.
        $is_list = array_keys($raw) === range(0, count($raw) - 1);
        return $is_list ? $raw : array($raw);
    }

    private function first_numeric_value(array $source, array $keys) {
        foreach ($keys as $key) {
            $value = $this->value($source, array($key), null);
            if ($value !== null && $value !== '' && is_numeric($value)) {
                return (float) $value;
            }
        }
        return null;
    }

    private function first_present_value(array $source, array $keys) {
        foreach ($keys as $key) {
            $value = $this->value($source, array($key), null);
            if ($value !== null && $value !== '') {
                return $value;
            }
        }
        return null;
    }

    private function payment_state($booking_id) {
        $state = array(
            'has_paid' => false,
            'has_partial' => false,
            'has_any_amount' => false,
            'paid_amount' => 0.0,
        );

        foreach ($this->db->get_payments_for_booking($booking_id) as $payment) {
            $status = strtolower((string) $this->value($payment, array('status'), ''));
            $amount = max(0, (float) $this->value($payment, array('amount'), 0));
            if ($amount > 0) {
                $state['has_any_amount'] = true;
            }
            if ($status === 'paid') {
                $state['has_paid'] = true;
                $state['paid_amount'] += $amount;
            } elseif ($status === 'partiallypaid') {
                $state['has_partial'] = true;
                $state['paid_amount'] += $amount;
            }
        }

        return $state;
    }

    private function is_protected_from_cancel(array $state, array $settings) {
        if (!empty($settings['protect_paid']) && $state['has_paid']) {
            return true;
        }
        if (!empty($settings['protect_partially_paid']) && $state['has_partial']) {
            return true;
        }
        if (!empty($settings['cancel_only_unpaid']) && $state['has_any_amount']) {
            return true;
        }
        return false;
    }

    private function timeout_seconds(array $settings) {
        $value = max(1, absint($settings['auto_cancel_after_value']));
        $unit = isset($settings['auto_cancel_after_unit']) ? $settings['auto_cancel_after_unit'] : 'hours';
        if ($unit === 'minutes') {
            return $value * MINUTE_IN_SECONDS;
        }
        if ($unit === 'days') {
            return $value * DAY_IN_SECONDS;
        }
        return $value * HOUR_IN_SECONDS;
    }

    public function flush_queued_sync() {
        if ($this->busy) {
            return;
        }

        $payments = array_keys($this->queued_payments);
        $bookings = array_keys($this->queued_bookings);
        $appointments = array_keys($this->queued_appointments);
        $this->queued_payments = array();
        $this->queued_bookings = array();
        $this->queued_appointments = array();

        foreach ($payments as $payment_id) {
            $payment = $this->db->get_payment($payment_id);
            if ($payment) {
                $this->sync_payment_to_approved($payment, 'payment_shutdown_hook');
            }
        }
        foreach ($bookings as $booking_id) {
            $this->sync_booking_to_paid($booking_id, 'shutdown_deferred', true);
        }
        foreach ($appointments as $appointment_id) {
            $this->sync_appointment_to_paid($appointment_id, 'shutdown_deferred', true);
        }
    }

    public function run_deferred_appointment_sync($appointment_id) {
        $this->sync_appointment_to_paid(absint($appointment_id), 'scheduled_deferred', true);
    }

    public function run_deferred_booking_sync($booking_id) {
        $this->sync_booking_to_paid(absint($booking_id), 'scheduled_deferred', true);
    }

    private function schedule_deferred_appointment($appointment_id) {
        $appointment_id = absint($appointment_id);
        if (!$appointment_id) {
            return;
        }
        $args = array($appointment_id);
        if (!wp_next_scheduled('aacps_deferred_approved_sync', $args)) {
            wp_schedule_single_event(time() + 5, 'aacps_deferred_approved_sync', $args);
        }
    }

    private function schedule_deferred_booking($booking_id) {
        $booking_id = absint($booking_id);
        if (!$booking_id) {
            return;
        }
        $args = array($booking_id);
        if (!wp_next_scheduled('aacps_deferred_booking_sync', $args)) {
            wp_schedule_single_event(time() + 5, 'aacps_deferred_booking_sync', $args);
        }
    }

    private function queue_from_payload($payload, $only_approved = false) {
        $array = $this->to_array($payload);
        if (empty($array)) {
            return;
        }

        if (!$only_approved || $this->payload_contains_approved($array)) {
            $appointment_id = $this->extract_id($array);
            if ($appointment_id) {
                $this->queued_appointments[$appointment_id] = true;
            }
        }

        foreach ($this->extract_booking_ids($array, $only_approved) as $booking_id) {
            $this->queued_bookings[$booking_id] = true;
        }
    }

    private function extract_booking_ids($payload, $only_approved = false) {
        $array = $this->to_array($payload);
        $ids = array();
        $this->collect_booking_ids($array, $ids, $only_approved);
        return array_values(array_unique(array_filter(array_map('absint', $ids))));
    }

    private function collect_booking_ids($value, array &$ids, $only_approved) {
        if (!is_array($value)) {
            return;
        }

        $has_appointment_id = $this->value($value, array('appointmentId', 'appointment_id'), null) !== null;
        $id = absint($this->value($value, array('customerBookingId', 'customer_booking_id'), 0));
        if (!$id && $has_appointment_id) {
            $id = absint($this->value($value, array('id'), 0));
        }

        if ($id) {
            $status = $this->status_from_payload($value);
            if (!$only_approved || $status === 'approved' || $status === '') {
                $ids[] = $id;
            }
        }

        foreach ($value as $child) {
            if (is_array($child) || is_object($child)) {
                $this->collect_booking_ids($this->to_array($child), $ids, $only_approved);
            }
        }
    }

    private function payload_contains_approved(array $payload) {
        if ($this->status_from_payload($payload) === 'approved') {
            return true;
        }
        foreach ($payload as $child) {
            if ((is_array($child) || is_object($child)) && $this->payload_contains_approved($this->to_array($child))) {
                return true;
            }
        }
        return false;
    }

    private function status_from_payload($payload) {
        $array = is_array($payload) ? $payload : $this->to_array($payload);
        return $this->normalize_status($this->value($array, array('status', 'bookingStatus', 'appointmentStatus'), ''));
    }

    private function normalize_status($status) {
        if (is_array($status) || is_object($status)) {
            $status = $this->value($this->to_array($status), array('status', 'value', 'name'), '');
        }
        return strtolower(trim((string) $status));
    }


    private function approved_to_paid_hooks_active() {
        $settings = AACPS_Plugin::get_settings();
        return !empty($settings['enabled'])
            && empty($settings['production_lock'])
            && !empty($settings['approved_to_paid_enabled']);
    }

    private function paid_to_approved_hooks_active() {
        $settings = AACPS_Plugin::get_settings();
        return !empty($settings['enabled'])
            && empty($settings['production_lock'])
            && !empty($settings['paid_to_approved_enabled']);
    }

    private function can_run(array $settings) {
        return !empty($settings['enabled'])
            && empty($settings['production_lock'])
            && $this->db->amelia_detected()
            && $this->db->amelia_tables_transactional();
    }

    private function is_service_allowed(array $appointment, array $settings) {
        $service_id = absint($this->value($appointment, array('serviceId', 'service_id'), 0));
        return $this->service_id_allowed($service_id, $settings);
    }

    private function service_id_allowed($service_id, array $settings) {
        $allowed = isset($settings['service_ids']) && is_array($settings['service_ids'])
            ? array_map('absint', $settings['service_ids'])
            : array();
        return empty($allowed) || in_array(absint($service_id), $allowed, true);
    }

    private function extract_id($value) {
        $array = $this->to_array($value);
        $id = absint($this->value($array, array('appointmentId', 'appointment_id', 'id'), 0));
        if ($id) {
            return $id;
        }
        if (is_object($value) && method_exists($value, 'getId')) {
            return absint($value->getId());
        }
        return 0;
    }

    private function to_array($value) {
        if (is_array($value)) {
            return $value;
        }
        if (is_object($value)) {
            return json_decode(wp_json_encode($value), true) ?: array();
        }
        return array();
    }

    private function value(array $row, array $candidates, $default = null) {
        foreach ($candidates as $candidate) {
            if (array_key_exists($candidate, $row)) {
                return $row[$candidate];
            }
            $needle = strtolower($candidate);
            foreach ($row as $key => $value) {
                if (strtolower((string) $key) === $needle) {
                    return $value;
                }
            }
        }
        return $default;
    }

    private function truthy($value) {
        if (is_bool($value)) {
            return $value;
        }
        return in_array(strtolower((string) $value), array('1', 'true', 'yes', 'on'), true);
    }
}
