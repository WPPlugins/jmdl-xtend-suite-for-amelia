<?php

if (!defined('ABSPATH')) {
    exit;
}

/**
 * Adds optional BCC recipients to Amelia employee email notifications and
 * protects against identical notification sends being executed twice.
 */
class AACPS_Notifications {
    /** @var AACPS_DB */
    private $db;

    /** @var array<string,bool> */
    private static $request_fingerprints = array();

    public function __construct(AACPS_DB $db) {
        $this->db = $db;
    }

    public function register_hooks() {
        // Manual repair must never send Amelia notifications.
        add_filter('amelia_manipulate_email_data', array($this, 'suppress_manual_repair_email'), 1, 1);
        // BCC must be prepared before the duplicate fingerprint is calculated.
        add_filter('amelia_manipulate_email_data', array($this, 'add_employee_bcc'), 20, 1);
        add_filter('amelia_manipulate_email_data', array($this, 'suppress_duplicate_email'), 999, 1);
    }

    public function suppress_manual_repair_email($data) {
        if (defined('AACPS_MANUAL_REPAIR') && AACPS_MANUAL_REPAIR && is_array($data)) {
            $data['skipSending'] = true;
        }
        return $data;
    }

    public function add_employee_bcc($data) {
        if (!is_array($data)) {
            return $data;
        }

        $settings = AACPS_Plugin::get_settings();
        if (empty($settings['employee_bcc_enabled'])) {
            return $data;
        }

        $primary_recipients = $this->extract_recipient_emails($data);
        $recipient_employee = $this->find_employee_from_recipients($primary_recipients);

        /*
         * Appointment payloads for customer notifications can contain an
         * employee/provider object. Require the actual outgoing recipient to
         * match an Amelia employee when employee-only mode is enabled.
         */
        if (!empty($settings['employee_bcc_only_employee_notifications']) && empty($recipient_employee['id'])) {
            return $data;
        }

        $provider = $this->find_provider_context($data);
        $provider_id = !empty($recipient_employee['id'])
            ? absint($recipient_employee['id'])
            : (!empty($provider['id']) ? absint($provider['id']) : 0);

        $copies = $this->parse_email_list(isset($settings['global_bcc_emails']) ? $settings['global_bcc_emails'] : '');

        if ($provider_id && !empty($settings['employee_bcc_map']) && is_array($settings['employee_bcc_map'])) {
            $mapped = isset($settings['employee_bcc_map'][$provider_id])
                ? $settings['employee_bcc_map'][$provider_id]
                : (isset($settings['employee_bcc_map'][(string) $provider_id]) ? $settings['employee_bcc_map'][(string) $provider_id] : '');
            $copies = array_merge($copies, $this->parse_email_list($mapped));
        }

        if (empty($copies)) {
            return $data;
        }

        $existing = $this->parse_email_list(isset($data['bcc']) ? $data['bcc'] : array());
        $all = array_values(array_unique(array_map('strtolower', array_merge($existing, $copies))));

        // Never BCC a primary recipient to itself.
        if (!empty($primary_recipients)) {
            $all = array_values(array_filter($all, function ($email) use ($primary_recipients) {
                return !in_array(strtolower($email), $primary_recipients, true);
            }));
        }

        if (!empty($all)) {
            $data['bcc'] = $all;
        }

        return $data;
    }

    /**
     * Amelia documents skipSending on amelia_manipulate_email_data. Use it only
     * for an exact duplicate payload to the same To/CC/BCC recipients within a
     * short window. Different customer and employee recipients are not merged.
     */
    public function suppress_duplicate_email($data) {
        if (!is_array($data) || !empty($data['skipSending'])) {
            return $data;
        }

        $settings = AACPS_Plugin::get_settings();
        if (empty($settings['duplicate_email_guard_enabled'])) {
            return $data;
        }

        // A manual resend is intentional, so the normal 90-second duplicate
        // guard must not suppress the freshly requested Pending notification.
        if ($this->matches_manual_pending_resend($data)) {
            $data['aacpsManualPendingResend'] = true;
            return $data;
        }

        $fingerprint = $this->email_fingerprint($data);
        if (!$fingerprint) {
            return $data;
        }

        $transient_key = 'aacps_mail_' . $fingerprint;
        if (isset(self::$request_fingerprints[$fingerprint]) || get_transient($transient_key)) {
            $data['skipSending'] = true;
            $data['aacpsDuplicateSuppressed'] = true;
            return $data;
        }

        self::$request_fingerprints[$fingerprint] = true;
        set_transient($transient_key, 1, 90);

        return $data;
    }


    private function matches_manual_pending_resend(array $data) {
        $active = AACPS_Plugin::get_manual_pending_resend();
        if (empty($active['appointment_id'])) {
            return false;
        }

        $context = array();
        $this->collect_context_ids($data, $context, 0);
        if (!empty($context['appointment']) && absint($context['appointment']) === absint($active['appointment_id'])) {
            return true;
        }

        if (!empty($context['booking']) && !empty($active['booking_ids']) && in_array(absint($context['booking']), array_map('absint', (array) $active['booking_ids']), true)) {
            return true;
        }

        $subject = $this->normalize_mail_text($this->first_scalar($data, array('subject', 'title')));
        if ($subject !== '' && strpos($subject, 'pending') !== false) {
            foreach ((array) (isset($active['references']) ? $active['references'] : array()) as $reference) {
                $reference = strtolower(trim((string) $reference));
                if ($reference !== '' && strpos($subject, $reference) !== false) {
                    return true;
                }
            }
        }

        return false;
    }

    private function email_fingerprint(array $data) {
        $to = $this->extract_recipient_emails($data);
        $cc = $this->parse_email_list(isset($data['cc']) ? $data['cc'] : array());
        $bcc = $this->parse_email_list(isset($data['bcc']) ? $data['bcc'] : array());

        sort($to);
        sort($cc);
        sort($bcc);

        if (empty($to) && empty($cc) && empty($bcc)) {
            return '';
        }

        $subject = $this->first_scalar($data, array('subject', 'title'));
        $body = $this->first_scalar($data, array('body', 'content', 'message', 'html', 'emailBody'));

        // Include stable booking context when Amelia exposes it outside the body.
        $context = array();
        $this->collect_context_ids($data, $context, 0);
        ksort($context);

        $payload = array(
            'to' => $to,
            'cc' => $cc,
            'bcc' => $bcc,
            'subject' => $this->normalize_mail_text($subject),
            'body' => $this->normalize_mail_text($body),
            'context' => $context,
        );

        return md5(wp_json_encode($payload));
    }

    private function collect_context_ids($node, array &$context, $depth) {
        if (!is_array($node) || $depth > 8) {
            return;
        }

        $wanted = array(
            'appointmentid' => 'appointment',
            'appointment_id' => 'appointment',
            'customerbookingid' => 'booking',
            'customer_booking_id' => 'booking',
            'bookingid' => 'booking',
            'paymentid' => 'payment',
            'payment_id' => 'payment',
            'notificationid' => 'notification',
            'notification_id' => 'notification',
        );

        foreach ($node as $key => $value) {
            $normalized = strtolower((string) $key);
            if (isset($wanted[$normalized]) && is_scalar($value) && absint($value)) {
                $context[$wanted[$normalized]] = absint($value);
            }
            if (is_array($value)) {
                $this->collect_context_ids($value, $context, $depth + 1);
            }
        }
    }

    private function normalize_mail_text($value) {
        $value = html_entity_decode(wp_strip_all_tags((string) $value), ENT_QUOTES, 'UTF-8');
        return strtolower(trim(preg_replace('/\s+/', ' ', $value)));
    }

    private function first_scalar(array $data, array $keys) {
        foreach ($keys as $key) {
            if (isset($data[$key]) && is_scalar($data[$key])) {
                return (string) $data[$key];
            }
        }
        return '';
    }

    private function find_employee_from_recipients(array $recipients) {
        if (empty($recipients)) {
            return array('id' => 0, 'email' => '');
        }

        foreach ($this->db->get_employees() as $employee) {
            $employee_email = !empty($employee['email']) ? strtolower(sanitize_email($employee['email'])) : '';
            if ($employee_email && in_array($employee_email, $recipients, true)) {
                return array(
                    'id' => absint($employee['id']),
                    'email' => $employee_email,
                );
            }
        }

        return array('id' => 0, 'email' => '');
    }

    private function extract_recipient_emails(array $data) {
        $values = array();
        foreach (array('email', 'to', 'recipient', 'recipients') as $key) {
            if (array_key_exists($key, $data)) {
                $values = array_merge($values, $this->parse_email_list($data[$key]));
            }
        }

        return array_values(array_unique(array_map('strtolower', $values)));
    }

    private function parse_email_list($value) {
        $raw = array();
        if (is_array($value)) {
            foreach ($value as $item) {
                if (is_array($item)) {
                    foreach (array('email', 'address') as $key) {
                        if (!empty($item[$key])) {
                            $raw[] = $item[$key];
                        }
                    }
                } elseif (is_scalar($item)) {
                    $raw[] = (string) $item;
                }
            }
        } elseif (is_scalar($value)) {
            $text = (string) $value;
            if (preg_match_all('/[A-Z0-9._%+\-]+@[A-Z0-9.\-]+\.[A-Z]{2,}/i', $text, $matches)) {
                $raw = $matches[0];
            } else {
                $raw = preg_split('/[;,\s]+/', $text, -1, PREG_SPLIT_NO_EMPTY);
            }
        }

        $emails = array();
        foreach ($raw as $candidate) {
            if (is_scalar($candidate) && preg_match('/[A-Z0-9._%+\-]+@[A-Z0-9.\-]+\.[A-Z]{2,}/i', (string) $candidate, $match)) {
                $candidate = $match[0];
            }
            $candidate = sanitize_email(trim((string) $candidate));
            if ($candidate && is_email($candidate)) {
                $emails[] = strtolower($candidate);
            }
        }

        return array_values(array_unique($emails));
    }

    private function find_provider_context(array $data) {
        $context = array('id' => 0, 'email' => '');
        $this->walk_provider_context($data, $context, 0);
        return $context;
    }

    private function walk_provider_context($node, array &$context, $depth) {
        if (!is_array($node) || $depth > 10 || (!empty($context['id']) && !empty($context['email']))) {
            return;
        }

        foreach ($node as $key => $value) {
            $normalized = strtolower((string) $key);

            if (($normalized === 'provider' || $normalized === 'employee') && is_array($value)) {
                if (empty($context['id']) && isset($value['id'])) {
                    $context['id'] = absint($value['id']);
                }
                if (empty($context['email']) && !empty($value['email'])) {
                    $context['email'] = sanitize_email($value['email']);
                }
            }

            if (empty($context['id']) && in_array($normalized, array('providerid', 'provider_id', 'employeeid', 'employee_id'), true) && is_scalar($value)) {
                $context['id'] = absint($value);
            }

            if (is_array($value)) {
                $this->walk_provider_context($value, $context, $depth + 1);
            }
        }
    }
}
