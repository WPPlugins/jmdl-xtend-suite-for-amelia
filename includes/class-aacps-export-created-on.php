<?php
/**
 * Keep Amelia's native appointment CSV export Created on column consistent with
 * Xtend's corrected Bookings > Created On display. Export-only; never write to
 * Amelia tables or change any other CSV columns.
 */

if (!defined('ABSPATH')) {
    exit;
}

class AACPS_Export_Created_On {
    /** @var AACPS_DB */
    private $db;

    /** @var array<int,string>|null */
    private $created_map = null;

    public function __construct(AACPS_DB $db) {
        $this->db = $db;
    }

    public function register_hooks() {
        // Official Amelia CSV export hook. The fourth argument is present when
        // Amelia exports a separate row per customer booking.
        add_filter('amelia_before_csv_export_appointments', array($this, 'filter_row'), 15, 4);
    }

    /**
     * @param mixed $row         Native export row (Amelia typically uses an associative array).
     * @param mixed $appointment Native appointment data; use its ID only.
     * @param mixed $separate    Whether Amelia exports separate customer-booking rows.
     * @param mixed $booking     Current booking, if applicable.
     * @return mixed Original row with only the recognized Created on cell replaced.
     */
    public function filter_row($row, $appointment = null, $separate = false, $booking = null) {
        if (!is_array($row) || !is_user_logged_in()) {
            return $row;
        }

        $settings = AACPS_Plugin::get_settings();
        if (empty($settings['booking_created_time_enabled']) || !AACPS_Plugin::current_user_can_access_amelia()) {
            return $row;
        }

        $column = $this->created_column($row);
        if ($column === null) {
            return $row; // No recognizable Created on column; preserve the native export.
        }

        $appointment_id = $this->entity_id($appointment, array('id', 'appointmentId', 'appointment_id'));
        if (!$appointment_id) {
            $appointment_id = $this->entity_id($booking, array('appointmentId', 'appointment_id'));
        }
        if (!$appointment_id) {
            return $row;
        }

        // The Bookings list uses MIN(customer_bookings.created) per appointment.
        // Use exactly that same *raw UTC* timestamp, not Amelia's hydrated
        // booking object (which may already have been converted to local time).
        if ($this->created_map === null) {
            $this->created_map = $this->db->get_booking_created_times_for_export();
        }
        $created_at = isset($this->created_map[$appointment_id]) ? $this->created_map[$appointment_id] : '';
        if (!$created_at) {
            // Only needed for very large sites beyond the bounded prefetch.
            $single = $this->db->get_booking_created_times(array($appointment_id));
            $created_at = isset($single[$appointment_id]) ? $single[$appointment_id] : '';
            if ($created_at) {
                $this->created_map[$appointment_id] = $created_at;
            }
        }
        if (!$created_at) {
            return $row;
        }

        $utc_date = \DateTimeImmutable::createFromFormat('!Y-m-d H:i:s', $created_at, new \DateTimeZone('UTC'));
        if (!$utc_date) {
            return $row;
        }
        $parse_errors = \DateTimeImmutable::getLastErrors();
        if ($parse_errors && ($parse_errors['warning_count'] || $parse_errors['error_count'])) {
            return $row;
        }

        // Same timestamp + site timezone as get_booking_created_times(), which
        // supplies the corrected Created On date/time in Amelia's admin table.
        $row[$column] = wp_date('F j, Y g:i A', $utc_date->getTimestamp(), wp_timezone());
        return $row;
    }

    /**
     * Only touch a labeled Created On column. Never assume a numerical index;
     * users can reorder/customize Amelia export fields.
     *
     * @param array $row
     * @return int|string|null
     */
    private function created_column(array $row) {
        foreach ($row as $key => $value) {
            if (!is_string($key)) {
                continue;
            }
            $normalized = preg_replace('/[^a-z0-9]/', '', strtolower($key));
            if (in_array($normalized, array('createdon', 'createdat', 'datecreated', 'bookingcreatedon'), true)) {
                return $key;
            }
        }
        return null;
    }

    /**
     * @param mixed $entity
     * @param array<string> $keys
     */
    private function entity_id($entity, array $keys) {
        if (is_array($entity)) {
            foreach ($keys as $key) {
                if (!empty($entity[$key])) {
                    return absint($entity[$key]);
                }
            }
        } elseif (is_object($entity)) {
            foreach ($keys as $key) {
                if (isset($entity->{$key}) && $entity->{$key}) {
                    return absint($entity->{$key});
                }
            }
            if (method_exists($entity, 'getId')) {
                return absint($entity->getId());
            }
        }
        return 0;
    }
}
