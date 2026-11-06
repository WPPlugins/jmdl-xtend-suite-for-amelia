<?php

if (!defined('ABSPATH')) {
    exit;
}

/**
 * User-facing Amelia audit logger.
 *
 * This class records booking changes performed by authenticated WordPress users
 * who have Amelia capabilities. It intentionally does not record public booking
 * form submissions or background cron/system reconciliation as user activity.
 */
class AACPS_Audit_Logger {
    /** @var AACPS_DB */
    private $db;

    /** @var array<int,array<string,mixed>> */
    private $appointment_update_snapshots = array();

    /** @var array<int,array<string,mixed>> */
    private $appointment_status_snapshots = array();

    /** @var array<int,array<string,mixed>> */
    private $appointment_delete_snapshots = array();

    /** @var array<string,array<string,mixed>|null> */
    private $booking_save_snapshots = array();

    /** @var array<string,bool> */
    private static $request_dedupe = array();

    public function __construct(AACPS_DB $db) {
        $this->db = $db;
    }

    public function register_hooks() {
        // Appointment lifecycle hooks documented by Amelia.
        add_action('amelia_after_appointment_added', array($this, 'after_appointment_added'), 10, 3);
        add_action('amelia_before_appointment_updated', array($this, 'before_appointment_updated'), 10, 3);
        add_action('amelia_after_appointment_updated', array($this, 'after_appointment_updated'), 10, 5);
        add_action('amelia_before_appointment_status_updated', array($this, 'before_appointment_status_updated'), 10, 2);
        add_action('amelia_after_appointment_status_updated', array($this, 'after_appointment_status_updated'), 10, 2);
        add_action('amelia_before_appointment_deleted', array($this, 'before_appointment_deleted'), 10, 1);
        add_action('amelia_after_appointment_deleted', array($this, 'after_appointment_deleted'), 10, 1);

        // Booking lifecycle hooks provide better coverage for customer rows added
        // or edited inside an existing appointment.
        add_action('amelia_before_appointment_booking_saved', array($this, 'before_booking_saved'), 10, 3);
        add_action('amelia_after_appointment_booking_saved', array($this, 'after_booking_saved'), 10, 3);
        add_action('amelia_after_booking_rescheduled', array($this, 'after_booking_rescheduled'), 10, 3);
        add_action('amelia_after_booking_added', array($this, 'after_booking_added'), 10, 1);
        add_action('AmeliaAppointmentBookingStatusUpdated', array($this, 'after_booking_status_action'), 10, 3);
    }

    public function after_appointment_added($appointment, $service = null, $payment_data = null) {
        if (!$this->should_log_current_user()) {
            return;
        }

        $appointment_id = $this->appointment_id($appointment);
        if (!$appointment_id) {
            return;
        }

        $appointment_row = $this->db->get_appointment($appointment_id);
        $bookings = $this->db->get_bookings_for_appointment($appointment_id);
        if (empty($bookings)) {
            $bookings = $this->extract_booking_rows($appointment);
        }

        if (empty($bookings)) {
            return;
        }

        foreach ($bookings as $booking) {
            $booking_id = $this->booking_id($booking);
            $reference = $this->reference_number($booking, $booking_id ?: $appointment_id);
            $this->write_log('booking_added', $appointment_id, $booking_id, $reference, $this->build_context_details($appointment_row ?: $appointment, $booking));
        }
    }

    public function before_appointment_updated($appointment, $removed_bookings = array(), $service = null) {
        if (!$this->should_log_current_user()) {
            return;
        }

        $appointment_id = $this->appointment_id($appointment);
        if (!$appointment_id) {
            return;
        }

        $this->appointment_update_snapshots[$appointment_id] = array(
            'appointment' => $this->db->get_appointment($appointment_id),
            'bookings' => $this->db->get_bookings_for_appointment($appointment_id),
        );
    }

    public function after_appointment_updated($appointment, $old_appointment = null, $removed_bookings = array(), $service = null, $payment_data = null) {
        if (!$this->should_log_current_user()) {
            return;
        }

        $appointment_id = $this->appointment_id($appointment);
        if (!$appointment_id) {
            return;
        }

        $snapshot = isset($this->appointment_update_snapshots[$appointment_id]) ? $this->appointment_update_snapshots[$appointment_id] : array();
        unset($this->appointment_update_snapshots[$appointment_id]);

        $old_row = !empty($snapshot['appointment']) ? $snapshot['appointment'] : $this->normalize($old_appointment);
        $new_row = $this->db->get_appointment($appointment_id);
        if (!$new_row) {
            $new_row = $this->normalize($appointment);
        }

        $removed = $this->normalize_removed_bookings($removed_bookings, isset($snapshot['bookings']) ? $snapshot['bookings'] : array());
        foreach ($removed as $booking) {
            $booking_id = $this->booking_id($booking);
            $reference = $this->reference_number($booking, $booking_id ?: $appointment_id);
            $this->write_log(
                'booking_deleted',
                $appointment_id,
                $booking_id,
                $reference,
                $this->build_context_details($old_row ?: $appointment, $booking)
            );
        }

        $changes = $this->appointment_changes($old_row, $new_row);
        $old_status = $this->value($old_row, array('status'));
        $new_status = $this->value($new_row, array('status'));
        if ($old_status !== '' && $new_status !== '' && strtolower($old_status) !== strtolower($new_status)) {
            $this->log_status_for_appointment($appointment_id, $old_status, $new_status, $new_row ?: $appointment);
        }
        unset($changes['status']);

        if (empty($changes)) {
            return;
        }

        $bookings = $this->db->get_bookings_for_appointment($appointment_id);
        if (empty($bookings)) {
            $bookings = isset($snapshot['bookings']) ? (array) $snapshot['bookings'] : array();
        }

        $change_text = 'Changed: ' . implode('; ', array_values($changes)) . '. ';
        if (empty($bookings)) {
            $this->write_log('booking_edited', $appointment_id, 0, (string) $appointment_id, $change_text . $this->build_context_details($new_row ?: $appointment, null));
            return;
        }

        foreach ($bookings as $booking) {
            $booking_id = $this->booking_id($booking);
            $reference = $this->reference_number($booking, $booking_id ?: $appointment_id);
            $this->write_log('booking_edited', $appointment_id, $booking_id, $reference, $change_text . $this->build_context_details($new_row ?: $appointment, $booking));
        }
    }

    public function before_appointment_status_updated($appointment, $requested_status) {
        if (!$this->should_log_current_user()) {
            return;
        }

        $appointment_id = $this->appointment_id($appointment);
        if (!$appointment_id) {
            return;
        }

        $this->appointment_status_snapshots[$appointment_id] = array(
            'appointment' => $this->db->get_appointment($appointment_id),
            'bookings' => $this->db->get_bookings_for_appointment($appointment_id),
        );
    }

    public function after_appointment_status_updated($appointment, $requested_status) {
        if (!$this->should_log_current_user()) {
            return;
        }

        $appointment_id = $this->appointment_id($appointment);
        if (!$appointment_id) {
            return;
        }

        $snapshot = isset($this->appointment_status_snapshots[$appointment_id]) ? $this->appointment_status_snapshots[$appointment_id] : array();
        unset($this->appointment_status_snapshots[$appointment_id]);

        $old_status = $this->value(isset($snapshot['appointment']) ? $snapshot['appointment'] : array(), array('status'));
        if ($old_status === '') {
            $old_status = $this->value($appointment, array('status'));
        }
        $new_status = sanitize_key((string) $requested_status);
        if ($new_status === '') {
            $current = $this->db->get_appointment($appointment_id);
            $new_status = sanitize_key($this->value($current, array('status')));
        }

        if ($old_status === '' || $new_status === '' || strtolower($old_status) === strtolower($new_status)) {
            return;
        }

        $appointment_row = $this->db->get_appointment($appointment_id);
        $bookings = !empty($snapshot['bookings']) ? (array) $snapshot['bookings'] : $this->db->get_bookings_for_appointment($appointment_id);
        $this->log_status_for_appointment($appointment_id, $old_status, $new_status, $appointment_row ?: $appointment, $bookings);
    }

    public function before_appointment_deleted($appointment) {
        if (!$this->should_log_current_user()) {
            return;
        }

        $appointment_id = $this->appointment_id($appointment);
        if (!$appointment_id) {
            return;
        }

        $this->appointment_delete_snapshots[$appointment_id] = array(
            'appointment' => $this->db->get_appointment($appointment_id) ?: $this->normalize($appointment),
            'bookings' => $this->db->get_bookings_for_appointment($appointment_id),
        );
    }

    public function after_appointment_deleted($appointment) {
        if (!$this->should_log_current_user()) {
            return;
        }

        $appointment_id = $this->appointment_id($appointment);
        if (!$appointment_id) {
            return;
        }

        $snapshot = isset($this->appointment_delete_snapshots[$appointment_id]) ? $this->appointment_delete_snapshots[$appointment_id] : array();
        unset($this->appointment_delete_snapshots[$appointment_id]);

        $appointment_row = !empty($snapshot['appointment']) ? $snapshot['appointment'] : $this->normalize($appointment);
        $bookings = !empty($snapshot['bookings']) ? (array) $snapshot['bookings'] : $this->extract_booking_rows($appointment);

        if (empty($bookings)) {
            return;
        }

        foreach ($bookings as $booking) {
            $booking_id = $this->booking_id($booking);
            $reference = $this->reference_number($booking, $booking_id ?: $appointment_id);
            $this->write_log('booking_deleted', $appointment_id, $booking_id, $reference, $this->build_context_details($appointment_row, $booking));
        }
    }

    public function before_booking_saved($booking, $service = null, $appointment = null) {
        if (!$this->should_log_current_user()) {
            return;
        }

        $booking_id = $this->booking_id($booking);
        $key = $booking_id ? 'id:' . $booking_id : $this->booking_temp_key($booking, $appointment);
        $this->booking_save_snapshots[$key] = $booking_id ? $this->db->get_booking($booking_id) : null;
    }

    public function after_booking_saved($booking, $service = null, $appointment = null) {
        if (!$this->should_log_current_user()) {
            return;
        }

        $booking_id = $this->booking_id($booking);
        $appointment_id = $this->appointment_id($booking);
        if (!$appointment_id) {
            $appointment_id = $this->appointment_id($appointment);
        }

        $key = $booking_id ? 'id:' . $booking_id : $this->booking_temp_key($booking, $appointment);
        $old_booking = array_key_exists($key, $this->booking_save_snapshots) ? $this->booking_save_snapshots[$key] : null;
        unset($this->booking_save_snapshots[$key]);

        $new_booking = $booking_id ? $this->db->get_booking($booking_id) : null;
        if (!$new_booking) {
            $new_booking = $this->normalize($booking);
        }

        if (!$booking_id) {
            $booking_id = $this->booking_id($new_booking);
        }
        if (!$appointment_id) {
            $appointment_id = absint($this->value($new_booking, array('appointmentId', 'appointment_id')));
        }

        $appointment_row = $appointment_id ? $this->db->get_appointment($appointment_id) : $this->normalize($appointment);
        $reference = $this->reference_number($new_booking ?: $booking, $booking_id ?: $appointment_id);

        if (empty($old_booking)) {
            $this->write_log('booking_added', $appointment_id, $booking_id, $reference, $this->build_context_details($appointment_row ?: $appointment, $new_booking));
            return;
        }

        $status_old = $this->value($old_booking, array('status'));
        $status_new = $this->value($new_booking, array('status'));
        if ($status_old !== '' && $status_new !== '' && strtolower($status_old) !== strtolower($status_new)) {
            $this->write_log(
                'status_changed',
                $appointment_id,
                $booking_id,
                $reference,
                sprintf('Status changed from %s to %s. %s', $this->status_label($status_old), $this->status_label($status_new), $this->build_context_details($appointment_row ?: $appointment, $new_booking)),
                $status_old,
                $status_new
            );
        }

        $changes = $this->booking_changes($old_booking, $new_booking);
        if (!empty($changes)) {
            $this->write_log(
                'booking_edited',
                $appointment_id,
                $booking_id,
                $reference,
                'Changed: ' . implode('; ', $changes) . '. ' . $this->build_context_details($appointment_row ?: $appointment, $new_booking)
            );
        }
    }

    public function after_booking_rescheduled($old_appointment, $booking, $booking_start) {
        if (!$this->should_log_current_user()) {
            return;
        }

        $booking_id = $this->booking_id($booking);
        $appointment_id = $this->appointment_id($booking);
        if (!$appointment_id) {
            $appointment_id = $this->appointment_id($old_appointment);
        }
        $booking_row = $booking_id ? $this->db->get_booking($booking_id) : $this->normalize($booking);
        $appointment_row = $appointment_id ? $this->db->get_appointment($appointment_id) : null;
        $reference = $this->reference_number($booking_row ?: $booking, $booking_id ?: $appointment_id);

        $old_start = $this->value($old_appointment, array('bookingStart', 'booking_start', 'start'));
        $new_start = is_scalar($booking_start) ? (string) $booking_start : $this->value($appointment_row, array('bookingStart', 'booking_start', 'start'));
        $details = 'Schedule changed';
        if ($old_start !== '' || $new_start !== '') {
            $details .= ' from ' . ($old_start !== '' ? $this->format_datetime($old_start) : 'unknown') . ' to ' . ($new_start !== '' ? $this->format_datetime($new_start) : 'unknown');
        }
        $details .= '. ' . $this->build_context_details($appointment_row ?: $old_appointment, $booking_row);

        $this->write_log('booking_edited', $appointment_id, $booking_id, $reference, $details);
    }

    public function after_booking_added($appointment) {
        if (!$this->should_log_current_user()) {
            return;
        }

        $appointment_id = $this->appointment_id($appointment);
        if (!$appointment_id) {
            return;
        }

        $appointment_row = $this->db->get_appointment($appointment_id);
        $bookings = $this->db->get_bookings_for_appointment($appointment_id);
        foreach ($bookings as $booking) {
            $booking_id = $this->booking_id($booking);
            $reference = $this->reference_number($booking, $booking_id ?: $appointment_id);
            $this->write_log('booking_added', $appointment_id, $booking_id, $reference, $this->build_context_details($appointment_row ?: $appointment, $booking));
        }
    }

    public function after_booking_status_action($reservation, $bookings = array(), $container = null) {
        if (!$this->should_log_current_user()) {
            return;
        }

        $appointment_id = $this->appointment_id($reservation);
        if (!$appointment_id) {
            $appointment_id = absint($this->value_recursive($bookings, array('appointmentId', 'appointment_id')));
        }
        if (!$appointment_id) {
            return;
        }

        // Re-applying Pending through Amelia's native status endpoint is used
        // only to request a manual Pending-email resend. It is not a user status
        // change and should not create a misleading Activity Log row.
        if (AACPS_Plugin::is_manual_pending_resend($appointment_id)) {
            return;
        }

        $appointment = $this->db->get_appointment($appointment_id) ?: $this->normalize($reservation);
        $booking_rows = $this->extract_booking_rows($bookings);
        if (empty($booking_rows)) {
            $booking_rows = $this->db->get_bookings_for_appointment($appointment_id);
        }

        $new_status = $this->value($reservation, array('status'));
        if ($new_status === '') {
            $new_status = $this->value_recursive($booking_rows, array('status'));
        }
        if ($new_status === '') {
            return;
        }

        foreach ($booking_rows as $booking) {
            $booking_id = $this->booking_id($booking);
            $reference = $this->reference_number($booking, $booking_id ?: $appointment_id);
            $details = sprintf('Status changed to %s. %s', $this->status_label($new_status), $this->build_context_details($appointment, $booking));
            $this->write_log('status_changed', $appointment_id, $booking_id, $reference, $details, '', $new_status);
        }
    }

    private function log_status_for_appointment($appointment_id, $old_status, $new_status, $appointment, $bookings = null) {
        if ($bookings === null) {
            $bookings = $this->db->get_bookings_for_appointment($appointment_id);
        }

        $status_text = sprintf(
            'Status changed from %s to %s. ',
            $this->status_label($old_status),
            $this->status_label($new_status)
        );

        if (empty($bookings)) {
            $this->write_log('status_changed', $appointment_id, 0, (string) $appointment_id, $status_text . $this->build_context_details($appointment, null), $old_status, $new_status);
            return;
        }

        foreach ($bookings as $booking) {
            $booking_id = $this->booking_id($booking);
            $reference = $this->reference_number($booking, $booking_id ?: $appointment_id);
            $this->write_log('status_changed', $appointment_id, $booking_id, $reference, $status_text . $this->build_context_details($appointment, $booking), $old_status, $new_status);
        }
    }

    private function write_log($action, $appointment_id, $booking_id, $reference, $details, $old_status = '', $new_status = '') {
        $settings = AACPS_Plugin::get_settings();
        if (empty($settings['activity_logging_enabled']) || !$this->should_log_current_user()) {
            return false;
        }

        $actor = $this->current_actor();
        if (!$actor) {
            return false;
        }

        $action = sanitize_key($action);
        $reference = sanitize_text_field((string) $reference);
        $details = sanitize_textarea_field((string) $details);

        // Amelia can invoke several related hooks for one save request. Keep a
        // short cross-request lock so the audit trail contains one human action,
        // not one row for every internal Amelia callback.
        $dedupe_key = md5(implode('|', array(
            $action,
            absint($appointment_id),
            absint($booking_id),
            $actor['user_id'],
            strtolower((string) $new_status),
        )));
        if (isset(self::$request_dedupe[$dedupe_key])) {
            return false;
        }
        self::$request_dedupe[$dedupe_key] = true;

        $transient_key = 'aacps_audit_' . $dedupe_key;
        if (false !== get_transient($transient_key)) {
            return false;
        }
        set_transient($transient_key, 1, 12);

        return $this->db->insert_audit_log(array(
            'reference_number' => $reference,
            'appointment_id' => absint($appointment_id) ?: null,
            'customer_booking_id' => absint($booking_id) ?: null,
            'action' => $action,
            'user_id' => $actor['user_id'],
            'username' => $actor['username'],
            'display_name' => $actor['display_name'],
            'user_roles' => $actor['user_roles'],
            'role_labels' => $actor['role_labels'],
            'old_status' => sanitize_text_field((string) $old_status),
            'new_status' => sanitize_text_field((string) $new_status),
            'details' => $details,
        ));
    }

    private function should_log_current_user() {
        return AACPS_Plugin::current_user_can_access_amelia();
    }

    private function current_actor() {
        $user = wp_get_current_user();
        if (!$user || !$user->exists()) {
            return null;
        }

        $roles = array_values(array_filter(array_map('sanitize_key', (array) $user->roles)));
        $role_labels = array();
        $wp_roles = wp_roles();
        foreach ($roles as $role) {
            if ($wp_roles && isset($wp_roles->roles[$role]['name'])) {
                $role_labels[] = translate_user_role($wp_roles->roles[$role]['name']);
            } else {
                $role_labels[] = ucwords(str_replace(array('-', '_'), ' ', $role));
            }
        }

        return array(
            'user_id' => absint($user->ID),
            'username' => sanitize_user($user->user_login, true),
            'display_name' => sanitize_text_field($user->display_name),
            'user_roles' => implode(', ', $roles),
            'role_labels' => implode(', ', array_values(array_unique($role_labels))),
        );
    }

    private function appointment_changes($old, $new) {
        $changes = array();
        if (empty($old) || empty($new)) {
            return $changes;
        }

        $map = array(
            'bookingStart' => 'Start time',
            'bookingEnd' => 'End time',
            'serviceId' => 'Service',
            'providerId' => 'Employee',
            'locationId' => 'Location',
            'status' => 'Status',
        );

        foreach ($map as $key => $label) {
            $old_value = $this->value($old, array($key));
            $new_value = $this->value($new, array($key));
            if ((string) $old_value === (string) $new_value) {
                continue;
            }

            if ($key === 'bookingStart' || $key === 'bookingEnd') {
                $old_value = $this->format_datetime($old_value);
                $new_value = $this->format_datetime($new_value);
            } elseif ($key === 'serviceId') {
                $old_value = $this->service_label($old_value);
                $new_value = $this->service_label($new_value);
            } elseif ($key === 'providerId') {
                $old_value = $this->employee_label($old_value);
                $new_value = $this->employee_label($new_value);
            } elseif ($key === 'status') {
                $old_value = $this->status_label($old_value);
                $new_value = $this->status_label($new_value);
            }

            $changes[$key] = sprintf('%s: %s → %s', $label, $old_value !== '' ? $old_value : '—', $new_value !== '' ? $new_value : '—');
        }

        return $changes;
    }

    private function booking_changes($old, $new) {
        $changes = array();
        if (empty($old) || empty($new)) {
            return $changes;
        }

        $map = array(
            'persons' => 'Number of people',
            'price' => 'Price',
            'couponId' => 'Coupon',
            'customFields' => 'Custom fields',
            'info' => 'Booking information',
        );

        foreach ($map as $key => $label) {
            $old_value = $this->value($old, array($key));
            $new_value = $this->value($new, array($key));
            if ($this->comparable($old_value) === $this->comparable($new_value)) {
                continue;
            }

            if (in_array($key, array('customFields', 'info'), true)) {
                $changes[] = $label . ' updated';
            } elseif ($key === 'price') {
                $changes[] = sprintf('%s: %s → %s', $label, $this->format_amount($old_value), $this->format_amount($new_value));
            } else {
                $changes[] = sprintf('%s: %s → %s', $label, $this->safe_scalar($old_value), $this->safe_scalar($new_value));
            }
        }

        return $changes;
    }

    private function build_context_details($appointment, $booking = null) {
        $appointment = $this->normalize($appointment);
        $booking = $this->normalize($booking);
        $parts = array();

        $service_id = absint($this->value($appointment, array('serviceId', 'service_id')));
        if ($service_id) {
            $parts[] = 'Service: ' . $this->service_label($service_id);
        }

        $start = $this->value($appointment, array('bookingStart', 'booking_start', 'start'));
        $end = $this->value($appointment, array('bookingEnd', 'booking_end', 'end'));
        if ($start !== '' || $end !== '') {
            $schedule = $start !== '' ? $this->format_datetime($start) : 'unknown';
            if ($end !== '') {
                $schedule .= ' – ' . $this->format_datetime($end);
            }
            $parts[] = 'Schedule: ' . $schedule;
        }

        $provider_id = absint($this->value($appointment, array('providerId', 'provider_id', 'employeeId', 'employee_id')));
        if ($provider_id) {
            $parts[] = 'Employee: ' . $this->employee_label($provider_id);
        }

        $appointment_id = $this->appointment_id($appointment);
        $booking_id = $this->booking_id($booking);
        if ($appointment_id) {
            $parts[] = 'Appointment #' . $appointment_id;
        }
        if ($booking_id) {
            $parts[] = 'Booking #' . $booking_id;
        }

        return implode('; ', $parts) . (!empty($parts) ? '.' : '');
    }

    private function normalize_removed_bookings($removed, array $snapshot_bookings) {
        $removed = $this->normalize($removed);
        if (empty($removed)) {
            return array();
        }
        if ($this->looks_like_booking($removed)) {
            $removed = array($removed);
        }

        $snapshot_by_id = array();
        foreach ($snapshot_bookings as $booking) {
            $id = $this->booking_id($booking);
            if ($id) {
                $snapshot_by_id[$id] = $booking;
            }
        }

        $result = array();
        foreach ((array) $removed as $item) {
            if (is_scalar($item) && absint($item)) {
                $id = absint($item);
                $result[] = isset($snapshot_by_id[$id]) ? $snapshot_by_id[$id] : array('id' => $id);
                continue;
            }

            $item = $this->normalize($item);
            $id = $this->booking_id($item);
            if ($id && isset($snapshot_by_id[$id])) {
                $result[] = $snapshot_by_id[$id];
            } elseif (!empty($item)) {
                $result[] = $item;
            }
        }

        return $result;
    }

    private function extract_booking_rows($value) {
        $value = $this->normalize($value);
        $rows = array();
        $this->walk_booking_rows($value, $rows);

        $unique = array();
        foreach ($rows as $row) {
            $id = $this->booking_id($row);
            $key = $id ? 'id:' . $id : md5(wp_json_encode($row));
            $unique[$key] = $row;
        }
        return array_values($unique);
    }

    private function walk_booking_rows($value, array &$rows) {
        if (!is_array($value)) {
            return;
        }

        if ($this->looks_like_booking($value)) {
            $rows[] = $value;
        }

        foreach ($value as $child) {
            if (is_array($child) || is_object($child)) {
                $this->walk_booking_rows($this->normalize($child), $rows);
            }
        }
    }

    private function looks_like_booking(array $row) {
        $keys = array_map('strtolower', array_keys($row));
        $has_booking_id = in_array('customerbookingid', $keys, true) || in_array('bookingid', $keys, true);
        $has_booking_shape = in_array('appointmentid', $keys, true) && (in_array('customerid', $keys, true) || in_array('persons', $keys, true) || in_array('status', $keys, true));
        return $has_booking_id || $has_booking_shape;
    }

    private function booking_temp_key($booking, $appointment) {
        $booking = $this->normalize($booking);
        $appointment = $this->normalize($appointment);
        return 'tmp:' . md5(wp_json_encode(array(
            $this->appointment_id($booking) ?: $this->appointment_id($appointment),
            $this->value($booking, array('customerId', 'customer_id')),
            $this->value($booking, array('status')),
            $this->value($appointment, array('bookingStart', 'booking_start')),
        )));
    }

    private function appointment_id($value) {
        $array = $this->normalize($value);
        if (empty($array)) {
            return 0;
        }

        $id = absint($this->value($array, array('appointmentId', 'appointment_id')));
        if ($id) {
            return $id;
        }

        // Appointment hook payloads use the root id as appointment id.
        if (!$this->looks_like_booking($array)) {
            return absint($this->value($array, array('id')));
        }

        return 0;
    }

    private function booking_id($value) {
        $array = $this->normalize($value);
        if (empty($array)) {
            return 0;
        }

        $id = absint($this->value($array, array('customerBookingId', 'customer_booking_id', 'bookingId', 'booking_id')));
        if ($id) {
            return $id;
        }

        if ($this->looks_like_booking($array)) {
            return absint($this->value($array, array('id')));
        }

        return 0;
    }

    private function reference_number($booking, $fallback = 0) {
        $array = $this->normalize($booking);
        $keys = array('referenceNumber', 'reference_number', 'bookingReference', 'booking_reference', 'reference');
        $reference = $this->value_recursive($array, $keys);
        if (is_scalar($reference)) {
            $reference = trim(wp_strip_all_tags((string) $reference));
            if ($reference !== '' && !in_array(strtolower($reference), array('no', 'no.', 'number', 'number.'), true)) {
                if (preg_match('/(?:reference\s*(?:number|no\.?|#)?\s*[:#-]?\s*)([A-Z0-9][A-Z0-9._\/-]*)/i', $reference, $matches)) {
                    return sanitize_text_field($matches[1]);
                }
                return sanitize_text_field($reference);
            }
        }
        return $fallback ? (string) absint($fallback) : '';
    }

    private function value($data, array $keys) {
        $data = $this->normalize($data);
        if (!is_array($data)) {
            return '';
        }

        $lower = array();
        foreach ($data as $key => $value) {
            if (is_string($key)) {
                $lower[strtolower($key)] = $value;
            }
        }

        foreach ($keys as $key) {
            $lookup = strtolower($key);
            if (array_key_exists($lookup, $lower)) {
                return $lower[$lookup];
            }
        }

        return '';
    }

    private function value_recursive($data, array $keys) {
        $data = $this->normalize($data);
        if (!is_array($data)) {
            return '';
        }

        $value = $this->value($data, $keys);
        if ($value !== '') {
            return $value;
        }

        foreach ($data as $child) {
            if (is_array($child) || is_object($child)) {
                $found = $this->value_recursive($child, $keys);
                if ($found !== '') {
                    return $found;
                }
            }
        }

        return '';
    }

    private function normalize($value) {
        if (is_array($value)) {
            return $value;
        }
        if (is_object($value)) {
            if (method_exists($value, 'toArray')) {
                try {
                    $array = $value->toArray();
                    if (is_array($array)) {
                        return $array;
                    }
                } catch (Throwable $e) {
                    // Fall through to JSON conversion.
                }
            }
            $decoded = json_decode(wp_json_encode($value), true);
            return is_array($decoded) ? $decoded : array();
        }
        return array();
    }

    private function service_label($service_id) {
        $service_id = absint($service_id);
        if (!$service_id) {
            return '—';
        }
        $service = $this->db->get_service($service_id);
        if ($service && !empty($service['name'])) {
            return sanitize_text_field($service['name']) . ' (#' . $service_id . ')';
        }
        return '#' . $service_id;
    }

    private function employee_label($employee_id) {
        $employee_id = absint($employee_id);
        if (!$employee_id) {
            return '—';
        }
        $employee = $this->db->get_employee($employee_id);
        if ($employee) {
            $name = trim((string) $employee['first_name'] . ' ' . (string) $employee['last_name']);
            if ($name !== '') {
                return sanitize_text_field($name) . ' (#' . $employee_id . ')';
            }
        }
        return '#' . $employee_id;
    }

    private function status_label($status) {
        $status = trim((string) $status);
        if ($status === '') {
            return '—';
        }
        return ucwords(str_replace(array('-', '_'), ' ', $status));
    }

    private function format_datetime($value) {
        $value = trim((string) $value);
        if ($value === '') {
            return '—';
        }
        try {
            $date = new DateTimeImmutable($value, wp_timezone());
            return wp_date(get_option('date_format') . ' ' . get_option('time_format'), $date->getTimestamp(), wp_timezone());
        } catch (Exception $e) {
            return sanitize_text_field($value);
        }
    }

    private function format_amount($value) {
        return number_format_i18n((float) $value, 2);
    }

    private function comparable($value) {
        if (is_array($value) || is_object($value)) {
            return wp_json_encode($this->normalize($value));
        }
        return (string) $value;
    }

    private function safe_scalar($value) {
        if (is_bool($value)) {
            return $value ? 'Yes' : 'No';
        }
        if (is_scalar($value)) {
            $value = sanitize_text_field((string) $value);
            return $value !== '' ? $value : '—';
        }
        return 'Updated';
    }
}
