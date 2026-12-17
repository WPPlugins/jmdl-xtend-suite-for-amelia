<?php

if (!defined('ABSPATH')) {
    exit;
}

class AACPS_DB {
    /** @var array<string,array<string,string>> */
    private $columns_cache = array();

    /** @var array<string,bool> */
    private $table_exists_cache = array();

    /** @var bool|null */
    private $amelia_transactional_cache = null;


    public function table($suffix) {
        global $wpdb;
        return $wpdb->prefix . 'amelia_' . $suffix;
    }

    public function log_table() {
        global $wpdb;
        return $wpdb->prefix . 'aacps_logs';
    }

    public function email_log_table() {
        global $wpdb;
        return $wpdb->prefix . 'aacps_email_logs';
    }

    public function audit_log_table() {
        global $wpdb;
        return $wpdb->prefix . 'aacps_audit_logs';
    }

    public function table_exists($table) {
        global $wpdb;
        $table = (string) $table;
        if (array_key_exists($table, $this->table_exists_cache)) {
            return $this->table_exists_cache[$table];
        }

        $like = $wpdb->esc_like($table);
        $exists = $wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', $like)) === $table;
        $this->table_exists_cache[$table] = $exists;
        return $exists;
    }

    public function amelia_detected() {
        global $wpdb;
        return $this->table_exists($this->table('appointments'))
            && $this->table_exists($this->table('customer_bookings'))
            && $this->table_exists($this->table('payments'));
    }


    public function amelia_tables_transactional() {
        global $wpdb;
        if ($this->amelia_transactional_cache !== null) {
            return $this->amelia_transactional_cache;
        }

        if (!$this->amelia_detected()) {
            $this->amelia_transactional_cache = false;
            return false;
        }

        foreach (array('appointments', 'customer_bookings', 'payments') as $suffix) {
            $table = $this->table($suffix);
            $row = $wpdb->get_row(
                $wpdb->prepare('SHOW TABLE STATUS LIKE %s', $wpdb->esc_like($table)),
                ARRAY_A
            );
            $engine = is_array($row) && isset($row['Engine']) ? strtolower((string) $row['Engine']) : '';
            if ($engine !== 'innodb' && $engine !== 'xtradb') {
                $this->amelia_transactional_cache = false;
                return false;
            }
        }

        $this->amelia_transactional_cache = true;
        return true;
    }

    public function columns($table) {
        global $wpdb;
        if (isset($this->columns_cache[$table])) {
            return $this->columns_cache[$table];
        }

        $map = array();
        if ($this->table_exists($table)) {
            $rows = $wpdb->get_results(
                $wpdb->prepare('DESCRIBE %i', $table),
                ARRAY_A
            );
            foreach ((array) $rows as $row) {
                if (!empty($row['Field'])) {
                    $map[strtolower($row['Field'])] = $row['Field'];
                }
            }
        }

        $this->columns_cache[$table] = $map;
        return $map;
    }

    public function actual_column($table, $column) {
        global $wpdb;
        $columns = $this->columns($table);
        $key = strtolower($column);
        return isset($columns[$key]) ? $columns[$key] : null;
    }

    public function filter_data($table, array $data) {
        global $wpdb;
        $filtered = array();
        foreach ($data as $column => $value) {
            $actual = $this->actual_column($table, $column);
            if ($actual !== null) {
                $filtered[$actual] = $value;
            }
        }
        return $filtered;
    }

    public function last_error() {
        global $wpdb;
        return isset($wpdb->last_error) ? (string) $wpdb->last_error : '';
    }


    public function begin_transaction() {
        global $wpdb;
        return false !== $wpdb->query('START TRANSACTION');
    }

    public function commit() {
        global $wpdb;
        return false !== $wpdb->query('COMMIT');
    }

    public function rollback() {
        global $wpdb;
        return false !== $wpdb->query('ROLLBACK');
    }

    /**
     * Return the earliest Amelia customer-booking creation timestamp for each
     * appointment. Amelia's Bookings list displays bookings[0].created as the
     * Created On date; using the earliest non-null creation value gives the
     * stable booking-origin timestamp for grouped appointments as well.
     *
     * @param array<int,int|string> $appointment_ids
     * @return array<int,string>
     */
    public function get_booking_created_times(array $appointment_ids) {
        global $wpdb;
        $table = $this->table('customer_bookings');
        if (!$this->table_exists($table)) {
            return array();
        }

        $appointment_col = $this->actual_column($table, 'appointmentId');
        $created_col = $this->actual_column($table, 'created');
        if (!$appointment_col || !$created_col) {
            return array();
        }

        $ids = array_values(array_unique(array_filter(array_map('absint', $appointment_ids))));
        if (empty($ids)) {
            return array();
        }

        $ids = array_slice($ids, 0, 200);
        $ids_csv = implode(',', array_map('absint', $ids));
        $rows = $wpdb->get_results(
            $wpdb->prepare(
                "SELECT %i AS appointment_id, MIN(%i) AS created_at
                 FROM %i
                 WHERE FIND_IN_SET(%i, %s) > 0
                   AND %i IS NOT NULL
                   AND %i <> '0000-00-00 00:00:00'
                 GROUP BY %i",
                $appointment_col,
                $created_col,
                $table,
                $appointment_col,
                $ids_csv,
                $created_col,
                $created_col,
                $appointment_col
            ),
            ARRAY_A
        );
        $result = array();
        foreach ((array) $rows as $row) {
            $appointment_id = !empty($row['appointment_id']) ? absint($row['appointment_id']) : 0;
            $created_at = isset($row['created_at']) ? trim((string) $row['created_at']) : '';
            if ($appointment_id && $created_at !== '') {
                $result[$appointment_id] = $created_at;
            }
        }

        return $result;
    }

    /**
     * Read-only, lazy CSV-export lookup: load at most 50,000 appointment creation
     * times with one indexed/grouped query instead of issuing one query per CSV
     * row. Only called if an Amelia appointment export contains Created on.
     * The per-appointment lookup above handles IDs beyond this safety bound.
     *
     * @return array<int,string> Raw UTC datetime keyed by appointment ID.
     */
    public function get_booking_created_times_for_export() {
        global $wpdb;
        $table = $this->table('customer_bookings');
        if (!$this->table_exists($table)) {
            return array();
        }
        $appointment_col = $this->actual_column($table, 'appointmentId');
        $created_col = $this->actual_column($table, 'created');
        if (!$appointment_col || !$created_col) {
            return array();
        }

        $rows = (array) $wpdb->get_results(
            $wpdb->prepare(
                "SELECT %i AS appointment_id, MIN(%i) AS created_at
                 FROM %i
                 WHERE %i IS NOT NULL
                   AND %i > 0
                   AND %i IS NOT NULL
                   AND %i <> '0000-00-00 00:00:00'
                 GROUP BY %i
                 ORDER BY %i DESC
                 LIMIT 50000",
                $appointment_col,
                $created_col,
                $table,
                $appointment_col,
                $appointment_col,
                $created_col,
                $created_col,
                $appointment_col,
                $appointment_col
            ),
            ARRAY_A
        );
        $map = array();
        foreach ($rows as $row) {
            $id = isset($row['appointment_id']) ? absint($row['appointment_id']) : 0;
            $created_at = isset($row['created_at']) ? trim((string) $row['created_at']) : '';
            if ($id && $created_at !== '') {
                $map[$id] = $created_at;
            }
        }
        return $map;
    }

    /**
     * Return Amelia appointment IDs whose customer-booking Created On timestamp
     * falls inside the supplied UTC range. The Created On admin enhancement uses
     * customer_bookings.created as its authoritative source, so this filter uses
     * the exact same field.
     *
     * @param string $from_utc MySQL UTC datetime or empty string.
     * @param string $to_utc   MySQL UTC datetime or empty string.
     * @param int    $limit    Safety cap for returned IDs.
     * @return array{ids:array<int,int>,total:int,truncated:bool}
     */
    public function get_appointment_ids_by_created_range($from_utc = '', $to_utc = '', $limit = 20000) {
        global $wpdb;
        $table = $this->table('customer_bookings');
        if (!$this->table_exists($table)) {
            return array('ids' => array(), 'total' => 0, 'truncated' => false);
        }

        $appointment_col = $this->actual_column($table, 'appointmentId');
        $created_col = $this->actual_column($table, 'created');
        if (!$appointment_col || !$created_col) {
            return array('ids' => array(), 'total' => 0, 'truncated' => false);
        }

        $from_utc = trim((string) $from_utc);
        $to_utc = trim((string) $to_utc);
        if ($from_utc === '' && $to_utc === '') {
            return array('ids' => array(), 'total' => 0, 'truncated' => false);
        }

        $limit = max(1, min(20000, absint($limit)));
        if ($from_utc !== '' && $to_utc !== '') {
            $total = absint($wpdb->get_var($wpdb->prepare(
                "SELECT COUNT(DISTINCT %i) FROM %i
                 WHERE %i IS NOT NULL AND %i <> '0000-00-00 00:00:00'
                   AND %i IS NOT NULL AND %i > 0
                   AND %i >= %s AND %i <= %s",
                $appointment_col, $table,
                $created_col, $created_col,
                $appointment_col, $appointment_col,
                $created_col, $from_utc, $created_col, $to_utc
            )));
            $rows = (array) $wpdb->get_results($wpdb->prepare(
                "SELECT %i AS appointment_id, MIN(%i) AS created_at FROM %i
                 WHERE %i IS NOT NULL AND %i <> '0000-00-00 00:00:00'
                   AND %i IS NOT NULL AND %i > 0
                   AND %i >= %s AND %i <= %s
                 GROUP BY %i ORDER BY created_at DESC, appointment_id DESC LIMIT %d",
                $appointment_col, $created_col, $table,
                $created_col, $created_col,
                $appointment_col, $appointment_col,
                $created_col, $from_utc, $created_col, $to_utc,
                $appointment_col, $limit
            ), ARRAY_A);
        } elseif ($from_utc !== '') {
            $total = absint($wpdb->get_var($wpdb->prepare(
                "SELECT COUNT(DISTINCT %i) FROM %i
                 WHERE %i IS NOT NULL AND %i <> '0000-00-00 00:00:00'
                   AND %i IS NOT NULL AND %i > 0 AND %i >= %s",
                $appointment_col, $table,
                $created_col, $created_col,
                $appointment_col, $appointment_col,
                $created_col, $from_utc
            )));
            $rows = (array) $wpdb->get_results($wpdb->prepare(
                "SELECT %i AS appointment_id, MIN(%i) AS created_at FROM %i
                 WHERE %i IS NOT NULL AND %i <> '0000-00-00 00:00:00'
                   AND %i IS NOT NULL AND %i > 0 AND %i >= %s
                 GROUP BY %i ORDER BY created_at DESC, appointment_id DESC LIMIT %d",
                $appointment_col, $created_col, $table,
                $created_col, $created_col,
                $appointment_col, $appointment_col,
                $created_col, $from_utc,
                $appointment_col, $limit
            ), ARRAY_A);
        } else {
            $total = absint($wpdb->get_var($wpdb->prepare(
                "SELECT COUNT(DISTINCT %i) FROM %i
                 WHERE %i IS NOT NULL AND %i <> '0000-00-00 00:00:00'
                   AND %i IS NOT NULL AND %i > 0 AND %i <= %s",
                $appointment_col, $table,
                $created_col, $created_col,
                $appointment_col, $appointment_col,
                $created_col, $to_utc
            )));
            $rows = (array) $wpdb->get_results($wpdb->prepare(
                "SELECT %i AS appointment_id, MIN(%i) AS created_at FROM %i
                 WHERE %i IS NOT NULL AND %i <> '0000-00-00 00:00:00'
                   AND %i IS NOT NULL AND %i > 0 AND %i <= %s
                 GROUP BY %i ORDER BY created_at DESC, appointment_id DESC LIMIT %d",
                $appointment_col, $created_col, $table,
                $created_col, $created_col,
                $appointment_col, $appointment_col,
                $created_col, $to_utc,
                $appointment_col, $limit
            ), ARRAY_A);
        }

        $ids = array();
        foreach ($rows as $row) {
            $appointment_id = !empty($row['appointment_id']) ? absint($row['appointment_id']) : 0;
            if ($appointment_id) {
                $ids[] = $appointment_id;
            }
        }

        return array(
            'ids' => array_values(array_unique($ids)),
            'total' => $total,
            'truncated' => $total > count($ids),
        );
    }

    public function get_appointment($appointment_id) {
        global $wpdb;
        $table = $this->table('appointments');
        if (!$this->table_exists($table)) {
            return null;
        }
        return $wpdb->get_row(
            $wpdb->prepare('SELECT * FROM %i WHERE id = %d LIMIT 1', $table, absint($appointment_id)),
            ARRAY_A
        );
    }

    public function get_booking($booking_id) {
        global $wpdb;
        $table = $this->table('customer_bookings');
        if (!$this->table_exists($table)) {
            return null;
        }
        return $wpdb->get_row(
            $wpdb->prepare('SELECT * FROM %i WHERE id = %d LIMIT 1', $table, absint($booking_id)),
            ARRAY_A
        );
    }

    /**
     * Return the extras selected for a customer booking.
     *
     * Amelia stores the selection in customer_bookings_to_extras and the
     * price/per-person rule in extras. Column detection keeps this compatible
     * with Amelia schema variations without hard-coding a WordPress prefix.
     *
     * @param int $booking_id
     * @return array<int,array<string,mixed>>
     */
    public function get_booking_extras($booking_id) {
        global $wpdb;
        $relations = $this->table('customer_bookings_to_extras');
        $extras = $this->table('extras');

        if (!$this->table_exists($relations)) {
            return array();
        }

        $booking_col = null;
        foreach (array('customerBookingId', 'customer_booking_id', 'bookingId', 'booking_id') as $candidate) {
            $booking_col = $this->actual_column($relations, $candidate);
            if ($booking_col) {
                break;
            }
        }
        $extra_col = null;
        foreach (array('extraId', 'extra_id') as $candidate) {
            $extra_col = $this->actual_column($relations, $candidate);
            if ($extra_col) {
                break;
            }
        }
        if (!$booking_col) {
            return array();
        }

        $order_col = $this->actual_column($relations, 'id');
        if ($order_col) {
            $rows = (array) $wpdb->get_results(
                $wpdb->prepare(
                    'SELECT * FROM %i WHERE %i = %d ORDER BY %i ASC',
                    $relations,
                    $booking_col,
                    absint($booking_id),
                    $order_col
                ),
                ARRAY_A
            );
        } else {
            $rows = (array) $wpdb->get_results(
                $wpdb->prepare('SELECT * FROM %i WHERE %i = %d', $relations, $booking_col, absint($booking_id)),
                ARRAY_A
            );
        }

        if (empty($rows) || !$extra_col || !$this->table_exists($extras)) {
            return $rows;
        }

        $extra_id_col = $this->actual_column($extras, 'id');
        if (!$extra_id_col) {
            return $rows;
        }
        $extra_ids = array_values(array_unique(array_filter(array_map('absint', wp_list_pluck($rows, $extra_col)))));
        if (empty($extra_ids)) {
            return $rows;
        }

        // The SQL fragment contains only literal %d tokens; IDs and identifiers are bound.
        $placeholders = implode(',', array_fill(0, count($extra_ids), '%d'));
        $args = array_merge(array($extras, $extra_id_col), $extra_ids);
        $extra_rows = (array) $wpdb->get_results(
            $wpdb->prepare("SELECT * FROM %i WHERE %i IN ({$placeholders})", $args),
            ARRAY_A
        );
        $meta = array();
        foreach ($extra_rows as $extra_row) {
            $id = !empty($extra_row[$extra_id_col]) ? absint($extra_row[$extra_id_col]) : 0;
            if ($id) {
                $meta[$id] = $extra_row;
            }
        }

        $price_col = $this->actual_column($extras, 'price');
        $aggregated_col = $this->actual_column($extras, 'aggregatedPrice');
        $name_col = $this->actual_column($extras, 'name');
        foreach ($rows as &$row) {
            $extra_id = !empty($row[$extra_col]) ? absint($row[$extra_col]) : 0;
            if (!$extra_id || empty($meta[$extra_id])) {
                continue;
            }
            if ($price_col && array_key_exists($price_col, $meta[$extra_id])) {
                $row['_aacps_extra_price'] = $meta[$extra_id][$price_col];
            }
            if ($aggregated_col && array_key_exists($aggregated_col, $meta[$extra_id])) {
                $row['_aacps_extra_aggregated_price'] = $meta[$extra_id][$aggregated_col];
            }
            if ($name_col && array_key_exists($name_col, $meta[$extra_id])) {
                $row['_aacps_extra_name'] = $meta[$extra_id][$name_col];
            }
        }
        unset($row);
        return $rows;
    }

    public function get_bookings_for_appointment($appointment_id) {
        global $wpdb;
        $table = $this->table('customer_bookings');
        if (!$this->table_exists($table)) {
            return array();
        }
        $appointment_col = $this->actual_column($table, 'appointmentId');
        if (!$appointment_col) {
            return array();
        }
        return (array) $wpdb->get_results(
            $wpdb->prepare(
                'SELECT * FROM %i WHERE %i = %d ORDER BY id ASC',
                $table,
                $appointment_col,
                absint($appointment_id)
            ),
            ARRAY_A
        );
    }

    public function get_payment($payment_id) {
        global $wpdb;
        $table = $this->table('payments');
        if (!$this->table_exists($table)) {
            return null;
        }
        return $wpdb->get_row(
            $wpdb->prepare('SELECT * FROM %i WHERE id = %d LIMIT 1', $table, absint($payment_id)),
            ARRAY_A
        );
    }

    public function get_payments_for_booking($booking_id) {
        global $wpdb;
        $table = $this->table('payments');
        if (!$this->table_exists($table)) {
            return array();
        }
        $booking_col = $this->actual_column($table, 'customerBookingId');
        if (!$booking_col) {
            return array();
        }
        return (array) $wpdb->get_results(
            $wpdb->prepare(
                'SELECT * FROM %i WHERE %i = %d ORDER BY id DESC',
                $table,
                $booking_col,
                absint($booking_id)
            ),
            ARRAY_A
        );
    }


    public function update_appointment($appointment_id, array $data) {
        global $wpdb;
        $table = $this->table('appointments');
        $data = $this->filter_data($table, $data);
        if (empty($data)) {
            return false;
        }
        return false !== $wpdb->update($table, $data, array('id' => absint($appointment_id)));
    }

    public function update_booking($booking_id, array $data) {
        global $wpdb;
        $table = $this->table('customer_bookings');
        $data = $this->filter_data($table, $data);
        if (empty($data)) {
            return false;
        }
        return false !== $wpdb->update($table, $data, array('id' => absint($booking_id)));
    }

    public function update_payment($payment_id, array $data) {
        global $wpdb;
        $table = $this->table('payments');
        $data = $this->filter_data($table, $data);
        if (empty($data)) {
            return false;
        }
        return false !== $wpdb->update($table, $data, array('id' => absint($payment_id)));
    }

    public function insert_payment(array $data) {
        global $wpdb;
        $table = $this->table('payments');
        $data = $this->filter_data($table, $data);
        if (empty($data)) {
            return 0;
        }
        $result = $wpdb->insert($table, $data);
        return false === $result ? 0 : absint($wpdb->insert_id);
    }

    public function get_services() {
        global $wpdb;
        $table = $this->table('services');
        if (!$this->table_exists($table)) {
            return array();
        }

        $name_col = $this->actual_column($table, 'name');
        if (!$name_col) {
            return array();
        }

        return (array) $wpdb->get_results(
            $wpdb->prepare(
                'SELECT id, %i AS name FROM %i ORDER BY %i ASC',
                $name_col,
                $table,
                $name_col
            ),
            ARRAY_A
        );
    }

    public function get_service($service_id) {
        global $wpdb;
        $table = $this->table('services');
        if (!$this->table_exists($table)) {
            return null;
        }

        $name_col = $this->actual_column($table, 'name');
        if (!$name_col) {
            return null;
        }

        return $wpdb->get_row(
            $wpdb->prepare(
                'SELECT id, %i AS name FROM %i WHERE id = %d LIMIT 1',
                $name_col,
                $table,
                absint($service_id)
            ),
            ARRAY_A
        );
    }

    public function get_service_price($service_id) {
        global $wpdb;
        $table = $this->table('services');
        $price_col = $this->actual_column($table, 'price');
        if (!$price_col) {
            return 0.0;
        }
        return (float) $wpdb->get_var(
            $wpdb->prepare(
                'SELECT %i FROM %i WHERE id = %d LIMIT 1',
                $price_col,
                $table,
                absint($service_id)
            )
        );
    }

    /**
     * Return the coupon snapshot referenced by an Amelia customer booking.
     *
     * Only read the canonical Amelia coupons table; Xtend Suite never edits
     * coupon definitions. Column detection keeps this safe across schema
     * revisions where optional coupon fields may differ.
     *
     * @param int $coupon_id
     * @return array<string,mixed>|null
     */
    public function get_coupon($coupon_id) {
        global $wpdb;
        $coupon_id = absint($coupon_id);
        if (!$coupon_id) {
            return null;
        }

        $table = $this->table('coupons');
        if (!$this->table_exists($table)) {
            return null;
        }

        $id_col = $this->actual_column($table, 'id');
        if (!$id_col) {
            return null;
        }

        return $wpdb->get_row(
            $wpdb->prepare('SELECT * FROM %i WHERE %i = %d LIMIT 1', $table, $id_col, $coupon_id),
            ARRAY_A
        );
    }

    public function get_stale_pending_bookings($cutoff_mysql, $limit = 500) {
        global $wpdb;
        $bookings = $this->table('customer_bookings');
        $appointments = $this->table('appointments');
        if (!$this->table_exists($bookings) || !$this->table_exists($appointments)) {
            return array();
        }

        $cb_created = $this->actual_column($bookings, 'created');
        $a_created = $this->actual_column($appointments, 'created');
        $status_col = $this->actual_column($bookings, 'status');
        $appointment_id_col = $this->actual_column($bookings, 'appointmentId');
        $service_id_col = $this->actual_column($appointments, 'serviceId');
        if ((!$cb_created && !$a_created) || !$status_col || !$appointment_id_col || !$service_id_col) {
            return array();
        }

        $limit = max(1, min(5000, absint($limit)));
        if ($cb_created && $a_created) {
            return (array) $wpdb->get_results(
                $wpdb->prepare(
                    "SELECT cb.*, a.%i AS _aacps_service_id, COALESCE(cb.%i, a.%i) AS _aacps_created
                     FROM %i cb INNER JOIN %i a ON a.id = cb.%i
                     WHERE cb.%i = %s AND COALESCE(cb.%i, a.%i) IS NOT NULL
                       AND COALESCE(cb.%i, a.%i) <= %s
                     ORDER BY COALESCE(cb.%i, a.%i) ASC LIMIT %d",
                    $service_id_col, $cb_created, $a_created,
                    $bookings, $appointments, $appointment_id_col,
                    $status_col, 'pending',
                    $cb_created, $a_created,
                    $cb_created, $a_created, $cutoff_mysql,
                    $cb_created, $a_created, $limit
                ),
                ARRAY_A
            );
        }

        $date_col = $cb_created ? $cb_created : $a_created;
        $date_alias = $cb_created ? 'cb' : 'a';
        if ($date_alias === 'cb') {
            return (array) $wpdb->get_results(
                $wpdb->prepare(
                    "SELECT cb.*, a.%i AS _aacps_service_id, cb.%i AS _aacps_created
                     FROM %i cb INNER JOIN %i a ON a.id = cb.%i
                     WHERE cb.%i = %s AND cb.%i IS NOT NULL AND cb.%i <= %s
                     ORDER BY cb.%i ASC LIMIT %d",
                    $service_id_col, $date_col,
                    $bookings, $appointments, $appointment_id_col,
                    $status_col, 'pending', $date_col, $date_col, $cutoff_mysql, $date_col, $limit
                ),
                ARRAY_A
            );
        }

        return (array) $wpdb->get_results(
            $wpdb->prepare(
                "SELECT cb.*, a.%i AS _aacps_service_id, a.%i AS _aacps_created
                 FROM %i cb INNER JOIN %i a ON a.id = cb.%i
                 WHERE cb.%i = %s AND a.%i IS NOT NULL AND a.%i <= %s
                 ORDER BY a.%i ASC LIMIT %d",
                $service_id_col, $date_col,
                $bookings, $appointments, $appointment_id_col,
                $status_col, 'pending', $date_col, $date_col, $cutoff_mysql, $date_col, $limit
            ),
            ARRAY_A
        );
    }

    public function get_paid_pending_candidates($limit = 500) {
        global $wpdb;
        $payments = $this->table('payments');
        $bookings = $this->table('customer_bookings');
        if (!$this->table_exists($payments) || !$this->table_exists($bookings)) {
            return array();
        }

        $p_status = $this->actual_column($payments, 'status');
        $p_booking = $this->actual_column($payments, 'customerBookingId');
        $b_status = $this->actual_column($bookings, 'status');
        if (!$p_status || !$p_booking || !$b_status) {
            return array();
        }

        return (array) $wpdb->get_results(
            $wpdb->prepare(
                'SELECT p.* FROM %i p INNER JOIN %i cb ON cb.id = p.%i WHERE p.%i = %s AND cb.%i = %s ORDER BY p.id DESC LIMIT %d',
                $payments, $bookings, $p_booking, $p_status, 'paid', $b_status, 'pending', absint($limit)
            ),
            ARRAY_A
        );
    }

    public function get_approved_unpaid_candidates($limit = 500, array $eligible_payment_statuses = array('pending'), $include_missing_payment = false, $before_booking_id = 0) {
        global $wpdb;
        $bookings = $this->table('customer_bookings');
        $appointments = $this->table('appointments');
        $payments = $this->table('payments');
        if (!$this->table_exists($bookings)) {
            return array();
        }

        $booking_status_col = $this->actual_column($bookings, 'status');
        $booking_appointment_col = $this->actual_column($bookings, 'appointmentId');
        if (!$booking_status_col) {
            return array();
        }

        $limit = max(1, min(5000, absint($limit)));
        $before_booking_id = absint($before_booking_id);
        $allowed_payment_statuses = array('pending', 'partiallypaid', 'paid');
        $eligible_payment_statuses = array_values(array_unique(array_intersect(
            $allowed_payment_statuses,
            array_map('strtolower', array_map('strval', $eligible_payment_statuses))
        )));

        $allow_pending = in_array('pending', $eligible_payment_statuses, true) ? 1 : 0;
        $allow_partial = in_array('partiallypaid', $eligible_payment_statuses, true) ? 1 : 0;
        $allow_paid = in_array('paid', $eligible_payment_statuses, true) ? 1 : 0;
        $allow_missing = $include_missing_payment ? 1 : 0;

        $payments_ready = $this->table_exists($payments);
        $payment_status_col = $payments_ready ? $this->actual_column($payments, 'status') : null;
        $payment_booking_col = $payments_ready ? $this->actual_column($payments, 'customerBookingId') : null;
        $payments_ready = (bool) ($payments_ready && $payment_status_col && $payment_booking_col);
        if (!$payments_ready && !$allow_missing) {
            return array();
        }
        if ($payments_ready && !$allow_pending && !$allow_partial && !$allow_paid && !$allow_missing) {
            return array();
        }

        $appointment_status_col = null;
        if ($booking_appointment_col && $this->table_exists($appointments)) {
            $appointment_status_col = $this->actual_column($appointments, 'status');
        }

        if ($payments_ready && $appointment_status_col) {
            return (array) $wpdb->get_results(
                $wpdb->prepare(
                    "SELECT cb.*, a.%i AS _aacps_appointment_status, cb.%i AS _aacps_booking_status
                     FROM %i cb LEFT JOIN %i a ON a.id = cb.%i
                     WHERE (LOWER(cb.%i) = 'approved' OR LOWER(a.%i) = 'approved')
                       AND (%d = 0 OR cb.id < %d)
                       AND (
                            EXISTS (
                                SELECT 1 FROM %i p WHERE p.%i = cb.id AND (
                                    (%d = 1 AND LOWER(p.%i) = 'pending') OR
                                    (%d = 1 AND LOWER(p.%i) = 'partiallypaid') OR
                                    (%d = 1 AND LOWER(p.%i) = 'paid')
                                )
                            )
                            OR (%d = 1 AND NOT EXISTS (SELECT 1 FROM %i pm WHERE pm.%i = cb.id))
                       )
                     ORDER BY cb.id DESC LIMIT %d",
                    $appointment_status_col, $booking_status_col,
                    $bookings, $appointments, $booking_appointment_col,
                    $booking_status_col, $appointment_status_col,
                    $before_booking_id, $before_booking_id,
                    $payments, $payment_booking_col,
                    $allow_pending, $payment_status_col,
                    $allow_partial, $payment_status_col,
                    $allow_paid, $payment_status_col,
                    $allow_missing, $payments, $payment_booking_col,
                    $limit
                ),
                ARRAY_A
            );
        }

        if ($payments_ready) {
            return (array) $wpdb->get_results(
                $wpdb->prepare(
                    "SELECT cb.*, cb.%i AS _aacps_booking_status
                     FROM %i cb
                     WHERE LOWER(cb.%i) = 'approved'
                       AND (%d = 0 OR cb.id < %d)
                       AND (
                            EXISTS (
                                SELECT 1 FROM %i p WHERE p.%i = cb.id AND (
                                    (%d = 1 AND LOWER(p.%i) = 'pending') OR
                                    (%d = 1 AND LOWER(p.%i) = 'partiallypaid') OR
                                    (%d = 1 AND LOWER(p.%i) = 'paid')
                                )
                            )
                            OR (%d = 1 AND NOT EXISTS (SELECT 1 FROM %i pm WHERE pm.%i = cb.id))
                       )
                     ORDER BY cb.id DESC LIMIT %d",
                    $booking_status_col, $bookings, $booking_status_col,
                    $before_booking_id, $before_booking_id,
                    $payments, $payment_booking_col,
                    $allow_pending, $payment_status_col,
                    $allow_partial, $payment_status_col,
                    $allow_paid, $payment_status_col,
                    $allow_missing, $payments, $payment_booking_col,
                    $limit
                ),
                ARRAY_A
            );
        }

        // Finance table/columns are unavailable and missing Finance rows are
        // explicitly allowed. Return Approved candidates without a Finance join.
        if ($appointment_status_col) {
            return (array) $wpdb->get_results(
                $wpdb->prepare(
                    "SELECT cb.*, a.%i AS _aacps_appointment_status, cb.%i AS _aacps_booking_status
                     FROM %i cb LEFT JOIN %i a ON a.id = cb.%i
                     WHERE (LOWER(cb.%i) = 'approved' OR LOWER(a.%i) = 'approved')
                       AND (%d = 0 OR cb.id < %d)
                     ORDER BY cb.id DESC LIMIT %d",
                    $appointment_status_col, $booking_status_col,
                    $bookings, $appointments, $booking_appointment_col,
                    $booking_status_col, $appointment_status_col,
                    $before_booking_id, $before_booking_id, $limit
                ),
                ARRAY_A
            );
        }

        return (array) $wpdb->get_results(
            $wpdb->prepare(
                "SELECT cb.*, cb.%i AS _aacps_booking_status FROM %i cb
                 WHERE LOWER(cb.%i) = 'approved' AND (%d = 0 OR cb.id < %d)
                 ORDER BY cb.id DESC LIMIT %d",
                $booking_status_col, $bookings, $booking_status_col,
                $before_booking_id, $before_booking_id, $limit
            ),
            ARRAY_A
        );
    }

    public function get_reconciliation_diagnostics(array $service_ids = array()) {
        global $wpdb;
        $result = array(
            'finance_total' => 0,
            'finance_pending' => 0,
            'finance_paid' => 0,
            'approved_to_paid' => 0,
            'paid_to_approved' => 0,
            'cancelled_paid_review' => 0,
            'approved_partially_paid_review' => 0,
            'cancelled_pending_review' => 0,
            'approved_missing_finance' => 0,
        );

        $bookings = $this->table('customer_bookings');
        $payments = $this->table('payments');
        $appointments = $this->table('appointments');
        if (!$this->table_exists($bookings) || !$this->table_exists($payments)) {
            return $result;
        }

        $b_status = $this->actual_column($bookings, 'status');
        $b_appointment = $this->actual_column($bookings, 'appointmentId');
        $p_status = $this->actual_column($payments, 'status');
        $p_booking = $this->actual_column($payments, 'customerBookingId');
        if (!$b_status || !$p_status || !$p_booking) {
            return $result;
        }

        $result['finance_total'] = absint($wpdb->get_var($wpdb->prepare('SELECT COUNT(*) FROM %i', $payments)));
        $result['finance_pending'] = absint($wpdb->get_var(
            $wpdb->prepare('SELECT COUNT(*) FROM %i WHERE LOWER(%i) = %s', $payments, $p_status, 'pending')
        ));
        $result['finance_paid'] = absint($wpdb->get_var(
            $wpdb->prepare('SELECT COUNT(*) FROM %i WHERE LOWER(%i) = %s', $payments, $p_status, 'paid')
        ));

        $a_status = null;
        $a_service = null;
        if ($b_appointment && $this->table_exists($appointments)) {
            $a_status = $this->actual_column($appointments, 'status');
            $a_service = $this->actual_column($appointments, 'serviceId');
        }
        $service_ids = array_values(array_unique(array_filter(array_map('absint', $service_ids))));
        $service_csv = ($a_service && !empty($service_ids)) ? implode(',', $service_ids) : '';

        $count_pair = static function ($mode, $payment_status) use (
            $wpdb, $bookings, $payments, $appointments, $b_status, $b_appointment,
            $p_status, $p_booking, $a_status, $a_service, $service_csv
        ) {
            $mode_approved = $mode === 'approved' ? 1 : 0;
            $mode_pending = $mode === 'pending' ? 1 : 0;
            $mode_cancelled = $mode === 'cancelled' ? 1 : 0;

            if ($a_status && $b_appointment && $a_service) {
                return absint($wpdb->get_var($wpdb->prepare(
                    "SELECT COUNT(DISTINCT cb.id)
                     FROM %i cb INNER JOIN %i p ON p.%i = cb.id
                     LEFT JOIN %i a ON a.id = cb.%i
                     WHERE (
                       (%d = 1 AND LOWER(cb.%i) NOT IN ('canceled','cancelled','rejected','no-show','noshow') AND (LOWER(cb.%i) = 'approved' OR LOWER(a.%i) = 'approved'))
                       OR (%d = 1 AND LOWER(cb.%i) = 'pending')
                       OR (%d = 1 AND LOWER(cb.%i) IN ('canceled','cancelled'))
                     )
                     AND LOWER(p.%i) = %s
                     AND (%s = '' OR FIND_IN_SET(CAST(a.%i AS CHAR), %s) > 0)",
                    $bookings, $payments, $p_booking, $appointments, $b_appointment,
                    $mode_approved, $b_status, $b_status, $a_status,
                    $mode_pending, $b_status,
                    $mode_cancelled, $b_status,
                    $p_status, $payment_status,
                    $service_csv, $a_service, $service_csv
                )));
            }

            if ($a_status && $b_appointment) {
                return absint($wpdb->get_var($wpdb->prepare(
                    "SELECT COUNT(DISTINCT cb.id)
                     FROM %i cb INNER JOIN %i p ON p.%i = cb.id
                     LEFT JOIN %i a ON a.id = cb.%i
                     WHERE (
                       (%d = 1 AND LOWER(cb.%i) NOT IN ('canceled','cancelled','rejected','no-show','noshow') AND (LOWER(cb.%i) = 'approved' OR LOWER(a.%i) = 'approved'))
                       OR (%d = 1 AND LOWER(cb.%i) = 'pending')
                       OR (%d = 1 AND LOWER(cb.%i) IN ('canceled','cancelled'))
                     ) AND LOWER(p.%i) = %s",
                    $bookings, $payments, $p_booking, $appointments, $b_appointment,
                    $mode_approved, $b_status, $b_status, $a_status,
                    $mode_pending, $b_status,
                    $mode_cancelled, $b_status,
                    $p_status, $payment_status
                )));
            }

            return absint($wpdb->get_var($wpdb->prepare(
                "SELECT COUNT(DISTINCT cb.id)
                 FROM %i cb INNER JOIN %i p ON p.%i = cb.id
                 WHERE (
                   (%d = 1 AND LOWER(cb.%i) NOT IN ('canceled','cancelled','rejected','no-show','noshow') AND LOWER(cb.%i) = 'approved')
                   OR (%d = 1 AND LOWER(cb.%i) = 'pending')
                   OR (%d = 1 AND LOWER(cb.%i) IN ('canceled','cancelled'))
                 ) AND LOWER(p.%i) = %s",
                $bookings, $payments, $p_booking,
                $mode_approved, $b_status, $b_status,
                $mode_pending, $b_status,
                $mode_cancelled, $b_status,
                $p_status, $payment_status
            )));
        };

        $result['approved_to_paid'] = $count_pair('approved', 'pending');
        $result['paid_to_approved'] = $count_pair('pending', 'paid');
        $result['cancelled_paid_review'] = $count_pair('cancelled', 'paid');
        $result['approved_partially_paid_review'] = $count_pair('approved', 'partiallypaid');
        $result['cancelled_pending_review'] = $count_pair('cancelled', 'pending');

        if ($a_status && $b_appointment && $a_service) {
            $result['approved_missing_finance'] = absint($wpdb->get_var($wpdb->prepare(
                "SELECT COUNT(DISTINCT cb.id)
                 FROM %i cb LEFT JOIN %i a ON a.id = cb.%i
                 LEFT JOIN %i p ON p.%i = cb.id
                 WHERE LOWER(cb.%i) NOT IN ('canceled','cancelled','rejected','no-show','noshow')
                   AND (LOWER(cb.%i) = 'approved' OR LOWER(a.%i) = 'approved')
                   AND p.id IS NULL
                   AND (%s = '' OR FIND_IN_SET(CAST(a.%i AS CHAR), %s) > 0)",
                $bookings, $appointments, $b_appointment, $payments, $p_booking,
                $b_status, $b_status, $a_status,
                $service_csv, $a_service, $service_csv
            )));
        } elseif ($a_status && $b_appointment) {
            $result['approved_missing_finance'] = absint($wpdb->get_var($wpdb->prepare(
                "SELECT COUNT(DISTINCT cb.id)
                 FROM %i cb LEFT JOIN %i a ON a.id = cb.%i
                 LEFT JOIN %i p ON p.%i = cb.id
                 WHERE LOWER(cb.%i) NOT IN ('canceled','cancelled','rejected','no-show','noshow')
                   AND (LOWER(cb.%i) = 'approved' OR LOWER(a.%i) = 'approved') AND p.id IS NULL",
                $bookings, $appointments, $b_appointment, $payments, $p_booking,
                $b_status, $b_status, $a_status
            )));
        } else {
            $result['approved_missing_finance'] = absint($wpdb->get_var($wpdb->prepare(
                "SELECT COUNT(DISTINCT cb.id)
                 FROM %i cb LEFT JOIN %i p ON p.%i = cb.id
                 WHERE LOWER(cb.%i) NOT IN ('canceled','cancelled','rejected','no-show','noshow')
                   AND LOWER(cb.%i) = 'approved' AND p.id IS NULL",
                $bookings, $payments, $p_booking, $b_status, $b_status
            )));
        }

        return $result;
    }

    public function recalculate_appointment_status($appointment_id) {
        global $wpdb;
        $bookings = $this->get_bookings_for_appointment($appointment_id);
        if (empty($bookings)) {
            return false;
        }

        $statuses = array();
        foreach ($bookings as $booking) {
            $statuses[] = isset($booking['status']) ? strtolower((string) $booking['status']) : '';
        }

        $new_status = 'pending';
        $active = array_values(array_diff($statuses, array('canceled', 'cancelled', 'rejected', 'no-show', 'noshow')));

        if (empty($active)) {
            $new_status = 'canceled';
        } elseif (count(array_unique($active)) === 1 && $active[0] === 'approved') {
            $new_status = 'approved';
        } elseif (in_array('pending', $active, true)) {
            $new_status = 'pending';
        } elseif (in_array('approved', $active, true)) {
            $new_status = 'approved';
        }

        return $this->update_appointment($appointment_id, array('status' => $new_status));
    }


    public function get_employees() {
        global $wpdb;
        $table = $this->table('users');
        if (!$this->table_exists($table)) {
            return array();
        }

        $type_col = $this->actual_column($table, 'type');
        $first_col = $this->actual_column($table, 'firstName');
        $last_col = $this->actual_column($table, 'lastName');
        $email_col = $this->actual_column($table, 'email');
        if (!$first_col || !$last_col || !$email_col) {
            return array();
        }

        if ($type_col) {
            return (array) $wpdb->get_results(
                $wpdb->prepare(
                    "SELECT id, %i AS first_name, %i AS last_name, %i AS email FROM %i
                     WHERE LOWER(%i) IN ('provider', 'employee') ORDER BY %i ASC, %i ASC",
                    $first_col, $last_col, $email_col, $table, $type_col, $first_col, $last_col
                ),
                ARRAY_A
            );
        }

        return (array) $wpdb->get_results(
            $wpdb->prepare(
                'SELECT id, %i AS first_name, %i AS last_name, %i AS email FROM %i ORDER BY %i ASC, %i ASC',
                $first_col, $last_col, $email_col, $table, $first_col, $last_col
            ),
            ARRAY_A
        );
    }

    public function get_employee($employee_id) {
        global $wpdb;
        $table = $this->table('users');
        if (!$this->table_exists($table)) {
            return null;
        }

        $first_col = $this->actual_column($table, 'firstName');
        $last_col = $this->actual_column($table, 'lastName');
        $email_col = $this->actual_column($table, 'email');
        if (!$first_col || !$last_col || !$email_col) {
            return null;
        }

        return $wpdb->get_row(
            $wpdb->prepare(
                'SELECT id, %i AS first_name, %i AS last_name, %i AS email FROM %i WHERE id = %d LIMIT 1',
                $first_col,
                $last_col,
                $email_col,
                $table,
                absint($employee_id)
            ),
            ARRAY_A
        );
    }


    public function clear_logs() {
        global $wpdb;
        $table = $this->log_table();
        if ($this->table_exists($table)) {
            return false !== $wpdb->query($wpdb->prepare('TRUNCATE TABLE %i', $table));
        }
        return false;
    }
    public function insert_audit_log(array $data) {
        global $wpdb;
        $table = $this->audit_log_table();
        if (!$this->table_exists($table)) {
            return false;
        }

        $allowed_actions = array('booking_added', 'booking_edited', 'booking_deleted', 'status_changed');
        $action = isset($data['action']) ? sanitize_key($data['action']) : '';
        if (!in_array($action, $allowed_actions, true)) {
            return false;
        }

        $row = array(
            'reference_number' => sanitize_text_field(isset($data['reference_number']) ? (string) $data['reference_number'] : ''),
            'appointment_id' => !empty($data['appointment_id']) ? absint($data['appointment_id']) : null,
            'customer_booking_id' => !empty($data['customer_booking_id']) ? absint($data['customer_booking_id']) : null,
            'action' => $action,
            'user_id' => !empty($data['user_id']) ? absint($data['user_id']) : null,
            'username' => sanitize_user(isset($data['username']) ? (string) $data['username'] : '', true),
            'display_name' => sanitize_text_field(isset($data['display_name']) ? (string) $data['display_name'] : ''),
            'user_roles' => sanitize_text_field(isset($data['user_roles']) ? (string) $data['user_roles'] : ''),
            'role_labels' => sanitize_text_field(isset($data['role_labels']) ? (string) $data['role_labels'] : ''),
            'old_status' => sanitize_text_field(isset($data['old_status']) ? (string) $data['old_status'] : ''),
            'new_status' => sanitize_text_field(isset($data['new_status']) ? (string) $data['new_status'] : ''),
            'details' => sanitize_textarea_field(isset($data['details']) ? (string) $data['details'] : ''),
            'created_at' => current_time('mysql'),
        );

        $inserted = $wpdb->insert($table, $row);
        return false === $inserted ? 0 : absint($wpdb->insert_id);
    }

    public function get_audit_logs($limit = 300, $username = '', $role = '', $reference = '', $action = '') {
        global $wpdb;
        $table = $this->audit_log_table();
        if (!$this->table_exists($table)) {
            return array();
        }

        $limit = max(1, min(1000, absint($limit)));
        $username = trim((string) $username);
        $role = trim((string) $role);
        $reference = trim((string) $reference);
        $allowed_actions = array('booking_added', 'booking_edited', 'booking_deleted', 'status_changed');
        $action = sanitize_key((string) $action);
        if (!in_array($action, $allowed_actions, true)) {
            $action = '';
        }

        $username_like = $username !== '' ? '%' . $wpdb->esc_like($username) . '%' : '';
        $role_like = $role !== '' ? '%' . $wpdb->esc_like($role) . '%' : '';
        $reference_like = $reference !== '' ? '%' . $wpdb->esc_like($reference) . '%' : '';

        return (array) $wpdb->get_results(
            $wpdb->prepare(
                "SELECT * FROM %i
                 WHERE (%s = '' OR username LIKE %s OR display_name LIKE %s)
                   AND (%s = '' OR user_roles LIKE %s OR role_labels LIKE %s)
                   AND (%s = '' OR reference_number LIKE %s)
                   AND (%s = '' OR action = %s)
                 ORDER BY id DESC LIMIT %d",
                $table,
                $username, $username_like, $username_like,
                $role, $role_like, $role_like,
                $reference, $reference_like,
                $action, $action,
                $limit
            ),
            ARRAY_A
        );
    }

    public function clear_audit_logs() {
        global $wpdb;
        $table = $this->audit_log_table();
        if ($this->table_exists($table)) {
            return false !== $wpdb->query($wpdb->prepare('TRUNCATE TABLE %i', $table));
        }
        return false;
    }

    public function insert_email_log(array $data) {
        global $wpdb;
        $table = $this->email_log_table();
        if (!$this->table_exists($table)) {
            return false;
        }

        $row = array(
            'audience' => in_array(isset($data['audience']) ? $data['audience'] : '', array('admin', 'customer'), true) ? $data['audience'] : 'customer',
            'delivery_status' => in_array(isset($data['delivery_status']) ? $data['delivery_status'] : '', array('submitted', 'sent', 'failed'), true) ? $data['delivery_status'] : 'submitted',
            'reference_number' => sanitize_text_field(isset($data['reference_number']) ? (string) $data['reference_number'] : ''),
            'appointment_id' => !empty($data['appointment_id']) ? absint($data['appointment_id']) : null,
            'customer_booking_id' => !empty($data['customer_booking_id']) ? absint($data['customer_booking_id']) : null,
            'payment_id' => !empty($data['payment_id']) ? absint($data['payment_id']) : null,
            'recipient' => sanitize_textarea_field(isset($data['recipient']) ? (string) $data['recipient'] : ''),
            'cc' => sanitize_textarea_field(isset($data['cc']) ? (string) $data['cc'] : ''),
            'bcc' => sanitize_textarea_field(isset($data['bcc']) ? (string) $data['bcc'] : ''),
            'subject' => sanitize_text_field(isset($data['subject']) ? (string) $data['subject'] : ''),
            'error_message' => sanitize_textarea_field(isset($data['error_message']) ? (string) $data['error_message'] : ''),
            'created_at' => current_time('mysql'),
        );

        $inserted = $wpdb->insert($table, $row);
        return false === $inserted ? 0 : absint($wpdb->insert_id);
    }

    /**
     * Highest current Email Log ID. A monotonically increasing ID is used for
     * resend verification instead of timestamps because WordPress local time
     * and the PHP/server timezone can differ on production hosts.
     */
    public function get_max_email_log_id() {
        global $wpdb;
        $table = $this->email_log_table();
        if (!$this->table_exists($table)) {
            return 0;
        }
        return absint($wpdb->get_var($wpdb->prepare('SELECT MAX(id) FROM %i', $table)));
    }

    /**
     * Return only Email Log rows created after a known baseline ID.
     */
    public function get_email_logs_after_id($after_id, $limit = 100) {
        global $wpdb;
        $table = $this->email_log_table();
        if (!$this->table_exists($table)) {
            return array();
        }
        $after_id = max(0, absint($after_id));
        $limit = max(1, min(1000, absint($limit)));
        return (array) $wpdb->get_results(
            $wpdb->prepare(
                'SELECT * FROM %i WHERE id > %d ORDER BY id ASC LIMIT %d',
                $table,
                $after_id,
                $limit
            ),
            ARRAY_A
        );
    }


    /**
     * Highest Amelia native notification-log ID currently stored.
     *
     * Amelia's internal Outlook/SMTP mailers can bypass wp_mail(), so Xtend
     * Suite uses Amelia's own notification log as a second source of truth for
     * the final send result. This method is read-only.
     */
    public function get_amelia_notification_log_baseline() {
        global $wpdb;
        $table = $this->table('notifications_log');
        if (!$this->table_exists($table)) {
            return 0;
        }

        $id_col = $this->actual_column($table, 'id');
        if (!$id_col) {
            return 0;
        }

        return absint(
            $wpdb->get_var(
                $wpdb->prepare('SELECT COALESCE(MAX(%i), 0) FROM %i', $id_col, $table)
            )
        );
    }

    /**
     * Return Amelia native notification-log rows created after a baseline ID.
     *
     * The aliases deliberately normalize Amelia's camelCase column names so
     * the email logger can reconcile WordPress and Amelia mailers through the
     * same small data shape.
     *
     * @param int $after_id
     * @param int $limit
     * @return array<int,array<string,mixed>>
     */
    public function get_amelia_notification_logs_after_id($after_id, $limit = 250) {
        global $wpdb;
        $table = $this->table('notifications_log');
        if (!$this->table_exists($table)) {
            return array();
        }

        $id_col = $this->actual_column($table, 'id');
        $appointment_col = $this->actual_column($table, 'appointmentId');
        $user_col = $this->actual_column($table, 'userId');
        $sent_col = $this->actual_column($table, 'sent');
        if (!$id_col || !$sent_col) {
            return array();
        }

        $after_id = max(0, absint($after_id));
        $limit = max(1, min(1000, absint($limit)));
        if ($appointment_col && $user_col) {
            return (array) $wpdb->get_results(
                $wpdb->prepare(
                    'SELECT %i AS id, %i AS appointment_id, %i AS user_id, %i AS sent FROM %i WHERE %i > %d ORDER BY %i ASC LIMIT %d',
                    $id_col, $appointment_col, $user_col, $sent_col, $table, $id_col, $after_id, $id_col, $limit
                ),
                ARRAY_A
            );
        }
        if ($appointment_col) {
            return (array) $wpdb->get_results(
                $wpdb->prepare(
                    'SELECT %i AS id, %i AS appointment_id, 0 AS user_id, %i AS sent FROM %i WHERE %i > %d ORDER BY %i ASC LIMIT %d',
                    $id_col, $appointment_col, $sent_col, $table, $id_col, $after_id, $id_col, $limit
                ),
                ARRAY_A
            );
        }
        if ($user_col) {
            return (array) $wpdb->get_results(
                $wpdb->prepare(
                    'SELECT %i AS id, 0 AS appointment_id, %i AS user_id, %i AS sent FROM %i WHERE %i > %d ORDER BY %i ASC LIMIT %d',
                    $id_col, $user_col, $sent_col, $table, $id_col, $after_id, $id_col, $limit
                ),
                ARRAY_A
            );
        }
        return (array) $wpdb->get_results(
            $wpdb->prepare(
                'SELECT %i AS id, 0 AS appointment_id, 0 AS user_id, %i AS sent FROM %i WHERE %i > %d ORDER BY %i ASC LIMIT %d',
                $id_col, $sent_col, $table, $id_col, $after_id, $id_col, $limit
            ),
            ARRAY_A
        );
    }

    /**
     * Resolve Amelia user IDs for one or more recipient email addresses.
     * Used only to disambiguate multiple notification rows for the same
     * appointment during end-of-request email-result reconciliation.
     *
     * @param array<int,string> $emails
     * @return array<int,int>
     */
    public function get_amelia_user_ids_by_emails(array $emails) {
        global $wpdb;
        $table = $this->table('users');
        if (!$this->table_exists($table)) {
            return array();
        }

        $id_col = $this->actual_column($table, 'id');
        $email_col = $this->actual_column($table, 'email');
        if (!$id_col || !$email_col) {
            return array();
        }

        $emails = array_values(array_unique(array_filter(array_map(static function ($email) {
            $email = strtolower(trim(sanitize_email((string) $email)));
            return $email !== '' ? $email : null;
        }, $emails))));
        if (empty($emails)) {
            return array();
        }

        $emails = array_slice($emails, 0, 50);
        // The SQL fragment contains only literal %s tokens; emails and identifiers are bound.
        $placeholders = implode(',', array_fill(0, count($emails), '%s'));
        $args = array_merge(array($id_col, $table, $email_col), $emails);
        $ids = (array) $wpdb->get_col(
            $wpdb->prepare("SELECT %i AS id FROM %i WHERE LOWER(%i) IN ({$placeholders})", $args)
        );
        return array_values(array_unique(array_filter(array_map('absint', $ids))));
    }

    public function update_email_log_status($log_id, $status, $error_message = '') {
        global $wpdb;
        $table = $this->email_log_table();
        if (!$this->table_exists($table) || !absint($log_id)) {
            return false;
        }

        $status = in_array($status, array('submitted', 'sent', 'failed'), true) ? $status : 'submitted';
        return false !== $wpdb->update(
            $table,
            array(
                'delivery_status' => $status,
                'error_message' => sanitize_textarea_field((string) $error_message),
            ),
            array('id' => absint($log_id)),
            array('%s', '%s'),
            array('%d')
        );
    }


    /**
     * Convert stale pre-send rows into a conservative Failed result.
     *
     * Under normal operation every captured Amelia email is finalized in the
     * same PHP request by wp_mail_succeeded/wp_mail_failed or by Amelia's native
     * notification log. A Submitted row older than this grace period therefore
     * means no success confirmation was captured (for example an older Xtend
     * Suite release, an interrupted request, or an opaque mailer failure).
     *
     * This updates only Xtend Suite's own email-log table.
     */
    public function finalize_stale_submitted_email_logs($minutes = 2) {
        global $wpdb;
        $table = $this->email_log_table();
        if (!$this->table_exists($table)) {
            return 0;
        }

        $minutes = max(1, min(60, absint($minutes)));
        $now = function_exists('current_datetime') ? current_datetime() : null;
        if ($now instanceof DateTimeInterface) {
            $cutoff = $now->modify('-' . $minutes . ' minutes')->format('Y-m-d H:i:s');
        } else {
            $timestamp = current_time('timestamp') - ($minutes * MINUTE_IN_SECONDS);
            $cutoff = wp_date('Y-m-d H:i:s', $timestamp, wp_timezone());
        }

        $message = __('No final send-success confirmation was captured for this email attempt. It is treated as Failed; check the Amelia mail service and provider logs.', 'jmdl-xtend-suite-for-amelia');
        $updated = $wpdb->query(
            $wpdb->prepare(
                "UPDATE %i SET delivery_status = 'failed',
                 error_message = CASE WHEN error_message IS NULL OR TRIM(error_message) = '' THEN %s ELSE error_message END
                 WHERE delivery_status = 'submitted' AND created_at <= %s",
                $table,
                $message,
                $cutoff
            )
        );
        return false === $updated ? 0 : absint($updated);
    }

    public function get_email_logs($audience = '', $limit = 200, $reference_search = '', $email_search = '') {
        global $wpdb;
        $table = $this->email_log_table();
        if (!$this->table_exists($table)) {
            return array();
        }

        $limit = max(1, min(1000, absint($limit)));
        $audience = in_array($audience, array('admin', 'customer'), true) ? $audience : '';
        $reference_search = trim((string) $reference_search);
        $email_search = trim((string) $email_search);
        $reference_like = $reference_search !== '' ? '%' . $wpdb->esc_like($reference_search) . '%' : '';
        $email_like = $email_search !== '' ? '%' . $wpdb->esc_like($email_search) . '%' : '';

        return (array) $wpdb->get_results(
            $wpdb->prepare(
                "SELECT * FROM %i
                 WHERE (%s = '' OR audience = %s)
                   AND (%s = '' OR reference_number LIKE %s)
                   AND (%s = '' OR recipient LIKE %s OR cc LIKE %s OR bcc LIKE %s)
                 ORDER BY id DESC LIMIT %d",
                $table,
                $audience, $audience,
                $reference_search, $reference_like,
                $email_search, $email_like, $email_like, $email_like,
                $limit
            ),
            ARRAY_A
        );
    }

    /**
     * Return recent Email Log rows whose stored Reference # exactly matches the
     * supplied value. These rows are useful for translating a displayed/custom
     * reference back to Amelia's internal appointment/customer-booking IDs.
     *
     * @param string $reference
     * @param int    $limit
     * @return array<int,array<string,mixed>>
     */
    public function get_email_log_context_by_reference($reference, $limit = 25) {
        global $wpdb;
        $table = $this->email_log_table();
        if (!$this->table_exists($table)) {
            return array();
        }

        $reference = trim(sanitize_text_field((string) $reference));
        if ($reference === '') {
            return array();
        }

        $limit = max(1, min(100, absint($limit)));
        return (array) $wpdb->get_results(
            $wpdb->prepare(
                'SELECT * FROM %i WHERE TRIM(reference_number) = %s ORDER BY id DESC LIMIT %d',
                $table,
                $reference,
                $limit
            ),
            ARRAY_A
        );
    }

    /**
     * Locate Amelia appointments by the date/time and customer/service context
     * visible in the Appointment Details drawer. This is read-only and is used
     * only as a conservative fallback when Amelia's displayed ID is not a raw
     * appointments.id value (for example, when another extension replaces it
     * with a custom reference number).
     *
     * @param string $booking_start MySQL local datetime (Y-m-d H:i:s).
     * @param string $customer_email
     * @param string $service_name
     * @param int    $limit
     * @return array<int,array<string,mixed>>
     */
    public function find_appointments_by_context($booking_start, $customer_email = '', $service_name = '', $limit = 20) {
        global $wpdb;
        $appointments = $this->table('appointments');
        $bookings = $this->table('customer_bookings');
        if (!$this->table_exists($appointments) || !$this->table_exists($bookings)) {
            return array();
        }

        $start_col = $this->actual_column($appointments, 'bookingStart');
        $booking_appointment_col = $this->actual_column($bookings, 'appointmentId');
        $booking_start = trim((string) $booking_start);
        if (!$start_col || !$booking_appointment_col || $booking_start === '') {
            return array();
        }

        $customer_email = sanitize_email((string) $customer_email);
        $service_name = trim(sanitize_text_field((string) $service_name));
        $limit = max(1, min(50, absint($limit)));

        $users = $this->table('users');
        $customer_col = $customer_email !== '' ? $this->actual_column($bookings, 'customerId') : null;
        $email_col = ($customer_email !== '' && $this->table_exists($users)) ? $this->actual_column($users, 'email') : null;
        $use_customer = (bool) ($customer_email !== '' && $customer_col && $email_col);

        $services = $this->table('services');
        $service_col = $service_name !== '' ? $this->actual_column($appointments, 'serviceId') : null;
        $service_name_col = ($service_name !== '' && $this->table_exists($services)) ? $this->actual_column($services, 'name') : null;
        $use_service = (bool) ($service_name !== '' && $service_col && $service_name_col);

        if ($use_customer && $use_service) {
            return (array) $wpdb->get_results(
                $wpdb->prepare(
                    "SELECT DISTINCT a.* FROM %i a
                     INNER JOIN %i cb ON cb.%i = a.id
                     INNER JOIN %i cu ON cu.id = cb.%i
                     INNER JOIN %i svc ON svc.id = a.%i
                     WHERE a.%i = %s AND LOWER(cu.%i) = LOWER(%s)
                       AND LOWER(TRIM(svc.%i)) = LOWER(TRIM(%s))
                     ORDER BY a.id DESC LIMIT %d",
                    $appointments, $bookings, $booking_appointment_col,
                    $users, $customer_col,
                    $services, $service_col,
                    $start_col, $booking_start, $email_col, $customer_email,
                    $service_name_col, $service_name, $limit
                ),
                ARRAY_A
            );
        }

        if ($use_customer) {
            return (array) $wpdb->get_results(
                $wpdb->prepare(
                    "SELECT DISTINCT a.* FROM %i a
                     INNER JOIN %i cb ON cb.%i = a.id
                     INNER JOIN %i cu ON cu.id = cb.%i
                     WHERE a.%i = %s AND LOWER(cu.%i) = LOWER(%s)
                     ORDER BY a.id DESC LIMIT %d",
                    $appointments, $bookings, $booking_appointment_col,
                    $users, $customer_col,
                    $start_col, $booking_start, $email_col, $customer_email, $limit
                ),
                ARRAY_A
            );
        }

        if ($use_service) {
            return (array) $wpdb->get_results(
                $wpdb->prepare(
                    "SELECT DISTINCT a.* FROM %i a
                     INNER JOIN %i cb ON cb.%i = a.id
                     INNER JOIN %i svc ON svc.id = a.%i
                     WHERE a.%i = %s AND LOWER(TRIM(svc.%i)) = LOWER(TRIM(%s))
                     ORDER BY a.id DESC LIMIT %d",
                    $appointments, $bookings, $booking_appointment_col,
                    $services, $service_col,
                    $start_col, $booking_start, $service_name_col, $service_name, $limit
                ),
                ARRAY_A
            );
        }

        return (array) $wpdb->get_results(
            $wpdb->prepare(
                'SELECT DISTINCT a.* FROM %i a INNER JOIN %i cb ON cb.%i = a.id WHERE a.%i = %s ORDER BY a.id DESC LIMIT %d',
                $appointments, $bookings, $booking_appointment_col, $start_col, $booking_start, $limit
            ),
            ARRAY_A
        );
    }

    /**
     * Locate Amelia appointments near a displayed booking date/time while using
     * customer/service context as a safety constraint. This handles sites where
     * Amelia stores appointment datetimes with a timezone offset that differs
     * from the admin drawer's displayed local time.
     *
     * @param string $booking_start MySQL datetime from the visible drawer.
     * @param string $customer_email
     * @param string $service_name
     * @param int    $hours_window Hours before/after the displayed time.
     * @param int    $limit
     * @return array<int,array<string,mixed>>
     */
    public function find_appointments_near_context($booking_start, $customer_email = '', $service_name = '', $hours_window = 18, $limit = 50) {
        global $wpdb;
        $appointments = $this->table('appointments');
        $bookings = $this->table('customer_bookings');
        if (!$this->table_exists($appointments) || !$this->table_exists($bookings)) {
            return array();
        }

        $start_col = $this->actual_column($appointments, 'bookingStart');
        $booking_appointment_col = $this->actual_column($bookings, 'appointmentId');
        $booking_start = trim((string) $booking_start);
        if (!$start_col || !$booking_appointment_col || $booking_start === '') {
            return array();
        }

        try {
            $target = new DateTimeImmutable($booking_start, new DateTimeZone('UTC'));
        } catch (Exception $e) {
            return array();
        }

        $hours_window = max(1, min(36, absint($hours_window)));
        $from = $target->modify('-' . $hours_window . ' hours')->format('Y-m-d H:i:s');
        $to = $target->modify('+' . $hours_window . ' hours')->format('Y-m-d H:i:s');
        $customer_email = sanitize_email((string) $customer_email);
        $service_name = trim(sanitize_text_field((string) $service_name));
        $limit = max(1, min(100, absint($limit)));

        $users = $this->table('users');
        $customer_col = $customer_email !== '' ? $this->actual_column($bookings, 'customerId') : null;
        $email_col = ($customer_email !== '' && $this->table_exists($users)) ? $this->actual_column($users, 'email') : null;
        $use_customer = (bool) ($customer_email !== '' && $customer_col && $email_col);

        $services = $this->table('services');
        $service_col = $service_name !== '' ? $this->actual_column($appointments, 'serviceId') : null;
        $service_name_col = ($service_name !== '' && $this->table_exists($services)) ? $this->actual_column($services, 'name') : null;
        $use_service = (bool) ($service_name !== '' && $service_col && $service_name_col);

        if ($use_customer && $use_service) {
            return (array) $wpdb->get_results(
                $wpdb->prepare(
                    "SELECT DISTINCT a.* FROM %i a
                     INNER JOIN %i cb ON cb.%i = a.id
                     INNER JOIN %i cu ON cu.id = cb.%i
                     INNER JOIN %i svc ON svc.id = a.%i
                     WHERE a.%i BETWEEN %s AND %s
                       AND LOWER(cu.%i) = LOWER(%s)
                       AND LOWER(TRIM(svc.%i)) = LOWER(TRIM(%s))
                     ORDER BY ABS(TIMESTAMPDIFF(SECOND, a.%i, %s)) ASC, a.id DESC LIMIT %d",
                    $appointments, $bookings, $booking_appointment_col,
                    $users, $customer_col,
                    $services, $service_col,
                    $start_col, $from, $to,
                    $email_col, $customer_email,
                    $service_name_col, $service_name,
                    $start_col, $booking_start, $limit
                ),
                ARRAY_A
            );
        }

        if ($use_customer) {
            return (array) $wpdb->get_results(
                $wpdb->prepare(
                    "SELECT DISTINCT a.* FROM %i a
                     INNER JOIN %i cb ON cb.%i = a.id
                     INNER JOIN %i cu ON cu.id = cb.%i
                     WHERE a.%i BETWEEN %s AND %s AND LOWER(cu.%i) = LOWER(%s)
                     ORDER BY ABS(TIMESTAMPDIFF(SECOND, a.%i, %s)) ASC, a.id DESC LIMIT %d",
                    $appointments, $bookings, $booking_appointment_col,
                    $users, $customer_col,
                    $start_col, $from, $to, $email_col, $customer_email,
                    $start_col, $booking_start, $limit
                ),
                ARRAY_A
            );
        }

        if ($use_service) {
            return (array) $wpdb->get_results(
                $wpdb->prepare(
                    "SELECT DISTINCT a.* FROM %i a
                     INNER JOIN %i cb ON cb.%i = a.id
                     INNER JOIN %i svc ON svc.id = a.%i
                     WHERE a.%i BETWEEN %s AND %s AND LOWER(TRIM(svc.%i)) = LOWER(TRIM(%s))
                     ORDER BY ABS(TIMESTAMPDIFF(SECOND, a.%i, %s)) ASC, a.id DESC LIMIT %d",
                    $appointments, $bookings, $booking_appointment_col,
                    $services, $service_col,
                    $start_col, $from, $to, $service_name_col, $service_name,
                    $start_col, $booking_start, $limit
                ),
                ARRAY_A
            );
        }

        return (array) $wpdb->get_results(
            $wpdb->prepare(
                'SELECT DISTINCT a.* FROM %i a INNER JOIN %i cb ON cb.%i = a.id WHERE a.%i BETWEEN %s AND %s ORDER BY ABS(TIMESTAMPDIFF(SECOND, a.%i, %s)) ASC, a.id DESC LIMIT %d',
                $appointments, $bookings, $booking_appointment_col,
                $start_col, $from, $to, $start_col, $booking_start, $limit
            ),
            ARRAY_A
        );
    }

    /**
     * Repair legacy log rows where "Reference No." was parsed as the literal
     * value "No.". This only changes the suite's email-log table and never
     * touches Amelia appointments, bookings, payments, or notifications.
     */
    public function repair_email_log_references() {
        global $wpdb;
        $table = $this->email_log_table();
        if (!$this->table_exists($table)) {
            return false;
        }

        return false !== $wpdb->query(
            $wpdb->prepare(
                "UPDATE %i SET reference_number = CAST(customer_booking_id AS CHAR)
                 WHERE customer_booking_id IS NOT NULL AND customer_booking_id > 0
                   AND (TRIM(reference_number) = '' OR LOWER(TRIM(reference_number)) IN ('no', 'no.', 'number', 'number.', 'n/a', 'na'))",
                $table
            )
        );
    }

    public function clear_email_logs() {
        global $wpdb;
        $table = $this->email_log_table();
        if ($this->table_exists($table)) {
            return false !== $wpdb->query($wpdb->prepare('TRUNCATE TABLE %i', $table));
        }
        return false;
    }

}
