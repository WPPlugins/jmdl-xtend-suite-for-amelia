<?php

if (!defined('ABSPATH')) {
    exit;
}

class AACPS_Logger {
    /** @var AACPS_DB */
    private $db;

    public function __construct(AACPS_DB $db) {
        $this->db = $db;
    }

    public function log($action, array $data = array()) {
        global $wpdb;

        $table = $this->db->log_table();
        if (!$this->db->table_exists($table)) {
            return false;
        }

        $row = array(
            'action'              => sanitize_key($action),
            'appointment_id'      => isset($data['appointment_id']) ? absint($data['appointment_id']) : null,
            'customer_booking_id' => isset($data['customer_booking_id']) ? absint($data['customer_booking_id']) : null,
            'payment_id'          => isset($data['payment_id']) ? absint($data['payment_id']) : null,
            'old_status'          => isset($data['old_status']) ? sanitize_text_field((string) $data['old_status']) : '',
            'new_status'          => isset($data['new_status']) ? sanitize_text_field((string) $data['new_status']) : '',
            'amount'              => isset($data['amount']) ? (float) $data['amount'] : null,
            'message'             => isset($data['message']) ? sanitize_textarea_field((string) $data['message']) : '',
            'created_at'          => current_time('mysql'),
        );

        return false !== $wpdb->insert($table, $row);
    }
}
