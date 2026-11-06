<?php

if (!defined('ABSPATH')) {
    exit;
}

/**
 * Records the result of Amelia notification emails without storing the body.
 * A "sent" row means WordPress or Amelia reported a successful mailer send path.
 * It does not prove that a recipient opened or received the message in their inbox.
 */
class AACPS_Email_Logger {
    /** @var AACPS_DB */
    private $db;

    /** @var array<string,array<int,array<string,mixed>>> */
    private static $pending = array();

    /** @var array<int,array<string,mixed>> */
    private static $pending_order = array();

    /** @var array<int,string>|null */
    private static $amelia_additional_recipients = null;


    /** @var int|null */
    private $amelia_log_baseline = null;

    /** @var array<string,mixed>|null */
    private $mailer_preflight = null;

    public function __construct(AACPS_DB $db) {
        $this->db = $db;
    }

    public function register_hooks() {
        // Run after BCC and duplicate-suppression filters have finished.
        add_filter('amelia_manipulate_email_data', array($this, 'capture_amelia_email'), 1000, 1);
        add_action('wp_mail_succeeded', array($this, 'mail_succeeded'), 10, 1);
        add_action('wp_mail_failed', array($this, 'mail_failed'), 10, 1);
        // Amelia's Outlook/SMTP mailers can bypass wp_mail(). Reconcile any
        // still-unresolved attempt against Amelia's native notification log at
        // the end of the same request, then fail closed if no success result was
        // exposed by either mail path.
        add_action('shutdown', array($this, 'reconcile_unresolved'), 9999);
    }

    public function capture_amelia_email($data) {
        if (!is_array($data) || !empty($data['skipSending'])) {
            return $data;
        }

        $settings = AACPS_Plugin::get_settings();
        if (empty($settings['email_logging_enabled'])) {
            return $data;
        }

        $contexts = $this->build_contexts($data);
        if (empty($contexts)) {
            return $data;
        }

        $mail_recipients = $this->extract_recipient_emails($data);
        $subject = isset($contexts[0]['subject']) ? (string) $contexts[0]['subject'] : '';
        if (empty($mail_recipients) && $subject === '') {
            return $data;
        }

        $this->ensure_native_log_baseline();

        $log_ids = array();
        foreach ($contexts as $context) {
            $log_id = $this->db->insert_email_log(array_merge($context, array(
                'delivery_status' => 'submitted',
                'error_message' => '',
            )));
            if ($log_id) {
                $log_ids[] = absint($log_id);
            }
        }

        if (empty($log_ids)) {
            return $data;
        }

        $fingerprint = $this->fingerprint($mail_recipients, $subject);
        if (!isset(self::$pending[$fingerprint])) {
            self::$pending[$fingerprint] = array();
        }

        // One Amelia mail operation can include the primary recipient and one or
        // more global additional addresses. Keep all related log rows together so
        // a WordPress mail success/failure result updates the entire delivery.
        $pending_context = $contexts[0];
        $pending_context['recipient'] = implode(', ', $mail_recipients);
        $pending_context['recipient_emails'] = $mail_recipients;
        $pending_context['amelia_user_ids'] = $this->db->get_amelia_user_ids_by_emails($mail_recipients);
        $pending_context['log_ids'] = array_values(array_unique($log_ids));
        $pending_context['log_id'] = reset($pending_context['log_ids']);

        self::$pending[$fingerprint][] = $pending_context;
        self::$pending_order[] = array(
            'fingerprint' => $fingerprint,
            'context' => $pending_context,
        );

        return $data;
    }

    public function mail_succeeded($mail_data) {
        if (!is_array($mail_data)) {
            return;
        }

        $context = $this->claim_context($mail_data);
        if (!$context) {
            return;
        }

        // wp_mail_succeeded is an explicit positive transport result from
        // WordPress. Once that signal is received, it is authoritative for the
        // Xtend Suite transport-level log and must not be overridden by a
        // best-effort Amelia settings preflight. Preflight is only useful when
        // no positive send result exists.
        foreach ($this->context_log_ids($context) as $log_id) {
            $this->db->update_email_log_status($log_id, 'sent', '');
        }
    }

    public function mail_failed($error) {
        if (!is_wp_error($error)) {
            return;
        }

        $mail_data = $error->get_error_data();
        if (!is_array($mail_data)) {
            $mail_data = array();
        }

        $context = $this->claim_context($mail_data);
        if (!$context) {
            return;
        }

        $message = $error->get_error_message();
        $message = sanitize_text_field(wp_html_excerpt((string) $message, 500, '…'));

        foreach ($this->context_log_ids($context) as $log_id) {
            $this->db->update_email_log_status($log_id, 'failed', $message);
        }
    }


    /**
     * Resolve every Amelia email attempt that did not receive a WordPress
     * wp_mail_succeeded/wp_mail_failed callback during this request.
     *
     * Amelia's built-in Outlook/SMTP mailers can write their own notification-log
     * row with a sent flag. Xtend Suite accepts that native flag only after the
     * selected Amelia transport passes a configuration preflight. If neither
     * WordPress nor Amelia exposes a usable success result, the attempt is marked
     * Failed rather than leaving a misleading Submitted row.
     */
    public function reconcile_unresolved() {
        if (empty(self::$pending_order)) {
            return;
        }

        $native_rows = array();
        if ($this->amelia_log_baseline !== null) {
            $native_rows = $this->db->get_amelia_notification_logs_after_id($this->amelia_log_baseline, 500);
        }

        $used_native_ids = array();
        foreach (self::$pending_order as $entry) {
            if (empty($entry['context']) || !is_array($entry['context'])) {
                continue;
            }

            $context = $entry['context'];

            $native = $this->find_native_result($context, $native_rows, $used_native_ids);

            if (is_array($native)) {
                $native_id = !empty($native['id']) ? absint($native['id']) : 0;
                if ($native_id) {
                    $used_native_ids[$native_id] = true;
                }

                // Amelia's own sent=1 flag is a positive transport result. Treat
                // it as authoritative for the Xtend Suite log. A settings
                // preflight must never turn a confirmed positive result into a
                // false Failed row.
                if (isset($native['sent']) && (int) $native['sent'] === 1) {
                    $status = 'sent';
                    $error_message = '';
                } else {
                    $status = 'failed';
                    $error_message = __("Amelia's configured mailer did not mark this notification as sent. Check the Amelia Mail Service / Outlook / SMTP configuration and provider logs.", 'jmdl-xtend-suite-for-amelia');
                }
            } else {
                // With no positive result from WordPress or Amelia, use the
                // conservative mailer preflight only as a diagnostic/fail-safe.
                $preflight = $this->get_mailer_preflight();
                $status = 'failed';
                if (!empty($preflight['failed']) && !empty($preflight['message'])) {
                    $error_message = (string) $preflight['message'];
                } else {
                    $error_message = __('No successful send result was reported by WordPress or Amelia for this notification. Check the configured Amelia mail service and mail-provider connection.', 'jmdl-xtend-suite-for-amelia');
                }
            }

            foreach ($this->context_log_ids($context) as $log_id) {
                $this->db->update_email_log_status($log_id, $status, $error_message);
            }
        }

        // Nothing remains claimable after shutdown. Clearing request-local state
        // also prevents a late hook from updating the wrong attempt in unusual
        // shutdown sequences.
        self::$pending = array();
        self::$pending_order = array();
    }

    /**
     * Conservative preflight for Amelia's selected email service.
     *
     * This does not attempt to prove inbox delivery. Its purpose is to block a
     * false-positive Sent result when Amelia's own UI/settings already show that
     * the selected transport cannot send (for example Outlook Mailer selected
     * without an authenticated Outlook account).
     *
     * @return array{failed:bool,service:string,message:string}
     */
    private function get_mailer_preflight() {
        if (is_array($this->mailer_preflight)) {
            return $this->mailer_preflight;
        }

        $settings = $this->read_amelia_settings();
        if (empty($settings) || !is_array($settings)) {
            $this->mailer_preflight = array(
                'failed' => false,
                'service' => '',
                'message' => '',
            );
            return $this->mailer_preflight;
        }

        $notifications = isset($settings['notifications']) && is_array($settings['notifications'])
            ? $settings['notifications']
            : array();
        $raw_service = isset($notifications['mailService']) ? (string) $notifications['mailService'] : '';
        if ($raw_service === '') {
            $raw_service = isset($notifications['mail_service']) ? (string) $notifications['mail_service'] : '';
        }
        $service = strtolower(preg_replace('/[^a-z0-9]/', '', $raw_service));

        $result = array(
            'failed' => false,
            'service' => $service,
            'message' => '',
        );

        if (strpos($service, 'outlook') !== false || strpos($service, 'microsoft') !== false) {
            $outlook = isset($settings['outlookCalendar']) && is_array($settings['outlookCalendar'])
                ? $settings['outlookCalendar']
                : array();

            $has_token = $this->tree_has_nonempty_key($outlook, array(
                'accesstoken', 'refreshtoken', 'outlookaccesstoken', 'outlookrefreshtoken',
            ));
            $has_account = $this->tree_has_nonempty_key($outlook, array(
                'outlookaccountdata', 'accountdata', 'account', 'accountemail', 'userprincipalname',
            ));
            $explicit_connected = $this->tree_has_truthy_key($outlook, array(
                'connected', 'authenticated', 'signedin', 'isconnected', 'isauthenticated',
            ));

            $features = isset($settings['featuresIntegrations']) && is_array($settings['featuresIntegrations'])
                ? $settings['featuresIntegrations']
                : array();
            $integration_explicitly_disabled = false;
            foreach (array('outlookCalendar', 'outlook', 'microsoftOutlook') as $key) {
                if (array_key_exists($key, $features)) {
                    $value = $features[$key];
                    if ($value === false || $value === 0 || $value === '0') {
                        $integration_explicitly_disabled = true;
                    }
                    break;
                }
            }

            if ($integration_explicitly_disabled || (!$has_token && !$has_account && !$explicit_connected)) {
                $result['failed'] = true;
                $result['message'] = __('Outlook Mailer is selected, but Amelia does not have a completed Outlook account connection. The notification was not verified as sent. Complete the Outlook Integration / Sign in with Outlook setup and test again.', 'jmdl-xtend-suite-for-amelia');
            }
        } elseif (strpos($service, 'smtp') !== false) {
            $host = isset($notifications['smtpHost']) ? trim((string) $notifications['smtpHost']) : '';
            $port = isset($notifications['smtpPort']) ? trim((string) $notifications['smtpPort']) : '';
            if ($host === '' || $port === '') {
                $result['failed'] = true;
                $result['message'] = __('SMTP is selected in Amelia, but the SMTP host or port is missing. The notification was not verified as sent.', 'jmdl-xtend-suite-for-amelia');
            }
        } elseif (strpos($service, 'mailgun') !== false) {
            $api_key = isset($notifications['mailgunApiKey']) ? trim((string) $notifications['mailgunApiKey']) : '';
            $domain = isset($notifications['mailgunDomain']) ? trim((string) $notifications['mailgunDomain']) : '';
            if ($api_key === '' || $domain === '') {
                $result['failed'] = true;
                $result['message'] = __('Mailgun is selected in Amelia, but the API key or domain is missing. The notification was not verified as sent.', 'jmdl-xtend-suite-for-amelia');
            }
        }

        $this->mailer_preflight = $result;
        return $this->mailer_preflight;
    }

    /**
     * Read Amelia's settings option in either current JSON-string form or an
     * already-decoded array. No settings are modified.
     */
    private function read_amelia_settings() {
        foreach (array('amelia_settings', 'wpamelia_settings') as $option_name) {
            $value = get_option($option_name, null);
            if ($value === null || $value === false || $value === '') {
                continue;
            }

            if (is_string($value)) {
                $decoded = json_decode($value, true);
                if (is_array($decoded)) {
                    return $decoded;
                }

                if (function_exists('maybe_unserialize')) {
                    $unserialized = maybe_unserialize($value);
                    if (is_array($unserialized)) {
                        return $unserialized;
                    }
                }
            }

            if (is_object($value)) {
                $value = get_object_vars($value);
            }
            if (is_array($value)) {
                return $value;
            }
        }

        return array();
    }

    private function tree_has_nonempty_key($node, array $wanted, $depth = 0) {
        if ($depth > 8) {
            return false;
        }
        if (is_object($node)) {
            $node = get_object_vars($node);
        }
        if (!is_array($node)) {
            return false;
        }

        foreach ($node as $key => $value) {
            $normalized = preg_replace('/[^a-z0-9]/', '', strtolower((string) $key));
            if (in_array($normalized, $wanted, true) && $this->value_is_meaningful($value)) {
                return true;
            }
            if ((is_array($value) || is_object($value)) && $this->tree_has_nonempty_key($value, $wanted, $depth + 1)) {
                return true;
            }
        }
        return false;
    }

    private function tree_has_truthy_key($node, array $wanted, $depth = 0) {
        if ($depth > 8) {
            return false;
        }
        if (is_object($node)) {
            $node = get_object_vars($node);
        }
        if (!is_array($node)) {
            return false;
        }

        foreach ($node as $key => $value) {
            $normalized = preg_replace('/[^a-z0-9]/', '', strtolower((string) $key));
            if (in_array($normalized, $wanted, true)) {
                if ($value === true || $value === 1 || $value === '1') {
                    return true;
                }
                if (is_string($value) && in_array(strtolower(trim($value)), array('yes', 'true', 'connected', 'authenticated'), true)) {
                    return true;
                }
            }
            if ((is_array($value) || is_object($value)) && $this->tree_has_truthy_key($value, $wanted, $depth + 1)) {
                return true;
            }
        }
        return false;
    }

    private function value_is_meaningful($value) {
        if (is_object($value)) {
            $value = get_object_vars($value);
        }
        if (is_array($value)) {
            foreach ($value as $child) {
                if ($this->value_is_meaningful($child)) {
                    return true;
                }
            }
            return false;
        }
        if (is_bool($value)) {
            return $value;
        }
        if (is_numeric($value)) {
            return (float) $value !== 0.0;
        }
        return trim((string) $value) !== '';
    }

    private function ensure_native_log_baseline() {
        if ($this->amelia_log_baseline === null) {
            $this->amelia_log_baseline = $this->db->get_amelia_notification_log_baseline();
        }
    }

    /**
     * Pick the best Amelia native notification-log row for one captured email
     * operation. Appointment ID is the strongest key; Amelia user ID provides
     * a tie-breaker when both customer and employee notifications are produced
     * for the same appointment in one request.
     */
    private function find_native_result(array $context, array $rows, array $used_native_ids) {
        if (empty($rows)) {
            return null;
        }

        $appointment_id = !empty($context['appointment_id']) ? absint($context['appointment_id']) : 0;
        $user_ids = !empty($context['amelia_user_ids']) && is_array($context['amelia_user_ids'])
            ? array_values(array_unique(array_filter(array_map('absint', $context['amelia_user_ids']))))
            : array();

        $best = null;
        $best_score = -1;
        foreach ($rows as $row) {
            if (!is_array($row)) {
                continue;
            }

            $row_id = !empty($row['id']) ? absint($row['id']) : 0;
            if (!$row_id || isset($used_native_ids[$row_id])) {
                continue;
            }

            $row_appointment = !empty($row['appointment_id']) ? absint($row['appointment_id']) : 0;
            $row_user = !empty($row['user_id']) ? absint($row['user_id']) : 0;
            $score = 0;

            if ($appointment_id) {
                if ($row_appointment !== $appointment_id) {
                    continue;
                }
                $score += 100;
            } elseif ($row_appointment) {
                // Without an appointment identifier, do not claim an unrelated
                // appointment merely because it was logged concurrently.
                $score += 0;
            }

            if (!empty($user_ids)) {
                if ($row_user && in_array($row_user, $user_ids, true)) {
                    $score += 50;
                } elseif (!$appointment_id) {
                    // When appointment ID is unavailable, require a user match.
                    continue;
                }
            }

            if (!$appointment_id && empty($user_ids)) {
                continue;
            }

            if ($score > $best_score) {
                $best = $row;
                $best_score = $score;
            }
        }

        return $best;
    }

    private function context_log_ids(array $context) {
        $ids = array();
        if (!empty($context['log_ids']) && is_array($context['log_ids'])) {
            $ids = array_map('absint', $context['log_ids']);
        } elseif (!empty($context['log_id'])) {
            $ids[] = absint($context['log_id']);
        }
        return array_values(array_unique(array_filter($ids)));
    }

    private function claim_context(array $mail_data) {
        $to = $this->parse_email_list(isset($mail_data['to']) ? $mail_data['to'] : array());
        $subject = isset($mail_data['subject']) ? (string) $mail_data['subject'] : '';
        $fingerprint = $this->fingerprint($to, $subject);

        if (!empty(self::$pending[$fingerprint])) {
            $context = array_shift(self::$pending[$fingerprint]);
            if (empty(self::$pending[$fingerprint])) {
                unset(self::$pending[$fingerprint]);
            }
            $this->remove_from_order($fingerprint, $context);
            return $context;
        }

        // Some mailers normalize display names or recipient arrays. Fall back to
        // a subject match, but only against messages captured from Amelia.
        $normalized_subject = $this->normalize_text($subject);
        foreach (self::$pending_order as $index => $entry) {
            if ($normalized_subject !== '' && $normalized_subject === $this->normalize_text($entry['context']['subject'])) {
                $context = $entry['context'];
                unset(self::$pending_order[$index]);
                self::$pending_order = array_values(self::$pending_order);
                $this->remove_pending_context($entry['fingerprint'], $context);
                return $context;
            }
        }

        return null;
    }

    private function remove_from_order($fingerprint, array $context) {
        foreach (self::$pending_order as $index => $entry) {
            if ($entry['fingerprint'] === $fingerprint && $entry['context'] === $context) {
                unset(self::$pending_order[$index]);
                self::$pending_order = array_values(self::$pending_order);
                return;
            }
        }
    }

    private function remove_pending_context($fingerprint, array $context) {
        if (empty(self::$pending[$fingerprint])) {
            return;
        }
        foreach (self::$pending[$fingerprint] as $index => $candidate) {
            if ($candidate === $context) {
                unset(self::$pending[$fingerprint][$index]);
                self::$pending[$fingerprint] = array_values(self::$pending[$fingerprint]);
                if (empty(self::$pending[$fingerprint])) {
                    unset(self::$pending[$fingerprint]);
                }
                return;
            }
        }
    }

    /**
     * Build one or more log rows for a single Amelia email operation.
     *
     * Amelia can deliver a message to a customer/employee and also copy it to
     * addresses configured under "Send all notifications to additional
     * addresses". Those copied recipients belong in the Admin / Employee tab,
     * while the original customer recipient remains in the Customer tab.
     */
    private function build_contexts(array $data) {
        $to = $this->extract_recipient_emails($data);
        $cc = $this->parse_email_list(isset($data['cc']) ? $data['cc'] : array());
        $bcc = $this->parse_email_list(isset($data['bcc']) ? $data['bcc'] : array());
        $subject = $this->first_scalar($data, array('subject', 'title'));

        $ids = array(
            'appointment_id' => 0,
            'customer_booking_id' => 0,
            'payment_id' => 0,
        );
        $this->collect_ids($data, $ids, 0);
        $this->complete_ids_from_amelia_records($ids);

        $reference = $this->extract_reference($subject);
        if (!$this->is_valid_reference($reference)) {
            $reference = $this->extract_reference_recursive($data, 0);
        }
        // Amelia's Bookings list exposes the appointment ID as its visible ID,
        // while Finance exposes a separate payment-transaction ID and customer
        // bookings have their own internal ID. When a notification template does
        // not contain an explicit custom Reference #, keep Xtend Suite's numeric
        // fallback aligned with the visible Bookings/Appointment ID.
        if (!$this->is_valid_reference($reference) && !empty($ids['appointment_id'])) {
            $reference = (string) $ids['appointment_id'];
        }
        if (!$this->is_valid_reference($reference) && !empty($ids['customer_booking_id'])) {
            $reference = (string) $ids['customer_booking_id'];
        }
        if (!$this->is_valid_reference($reference)) {
            $reference = '';
        }

        $base = array(
            'reference_number' => $reference,
            'appointment_id' => absint($ids['appointment_id']),
            'customer_booking_id' => absint($ids['customer_booking_id']),
            'payment_id' => absint($ids['payment_id']),
            'cc' => implode(', ', $cc),
            'bcc' => implode(', ', $bcc),
            'subject' => sanitize_text_field(wp_html_excerpt(wp_strip_all_tags((string) $subject), 500, '…')),
        );

        $additional = $this->get_amelia_additional_recipients($data);
        $employee_emails = $this->get_employee_emails();
        $admin_known = array_values(array_unique(array_merge($employee_emails, $additional)));

        $admin_to = array_values(array_intersect($to, $admin_known));
        $customer_to = array_values(array_diff($to, $admin_known));
        $contexts = array();

        if (!empty($customer_to)) {
            $contexts[] = array_merge($base, array(
                'audience' => 'customer',
                'recipient' => implode(', ', $customer_to),
            ));
        }

        if (!empty($admin_to)) {
            $contexts[] = array_merge($base, array(
                'audience' => 'admin',
                'recipient' => implode(', ', $admin_to),
            ));
        }

        // Some Amelia mailers place global additional addresses in CC/BCC rather
        // than invoking the email-data filter once per copied recipient. Add a
        // dedicated Admin / Employee row for those addresses without moving the
        // original customer notification out of the Customer tab.
        $copy_addresses = array_values(array_unique(array_intersect(
            $additional,
            array_merge($cc, $bcc)
        )));
        $copy_addresses = array_values(array_diff($copy_addresses, $admin_to));
        if (!empty($copy_addresses)) {
            $contexts[] = array_merge($base, array(
                'audience' => 'admin',
                'recipient' => implode(', ', $copy_addresses),
                'cc' => '',
                'bcc' => '',
            ));
        }

        if (empty($contexts)) {
            $contexts[] = array_merge($base, array(
                'audience' => $this->detect_audience($to, $additional),
                'recipient' => implode(', ', $to),
            ));
        }

        // Prevent duplicate rows when the same address appears in more than one
        // Amelia field for the same outgoing message.
        $unique = array();
        foreach ($contexts as $context) {
            $key = md5(wp_json_encode(array(
                'audience' => $context['audience'],
                'recipient' => strtolower((string) $context['recipient']),
                'subject' => strtolower((string) $context['subject']),
                'appointment' => $context['appointment_id'],
                'booking' => $context['customer_booking_id'],
            )));
            $unique[$key] = $context;
        }

        return array_values($unique);
    }

    private function detect_audience(array $recipients, array $additional_recipients = array()) {
        if (empty($recipients)) {
            return 'customer';
        }

        $admin_emails = array_values(array_unique(array_merge(
            $this->get_employee_emails(),
            array_map('strtolower', $additional_recipients)
        )));

        foreach ($recipients as $recipient) {
            if (in_array(strtolower($recipient), $admin_emails, true)) {
                return 'admin';
            }
        }

        return 'customer';
    }

    private function get_employee_emails() {
        $emails = array();
        foreach ($this->db->get_employees() as $employee) {
            $email = !empty($employee['email']) ? strtolower(sanitize_email($employee['email'])) : '';
            if ($email) {
                $emails[] = $email;
            }
        }
        return array_values(array_unique($emails));
    }

    /**
     * Read Amelia's global additional-notification recipients without changing
     * Amelia settings. The exact nested setting key has changed between Amelia
     * releases, so the extractor accepts both documented labels and common
     * serialized/JSON key variants while ignoring sender and SMTP addresses.
     */
    private function get_amelia_additional_recipients(array $email_data = array()) {
        $emails = array();

        // Current mail payloads sometimes expose the copied addresses directly.
        $this->collect_additional_recipient_values($email_data, $emails, 0, '');

        if (self::$amelia_additional_recipients === null) {
            $saved = array();
            $option_names = array(
                'amelia_settings',
                'wpamelia_settings',
                'amelia_notification_settings',
                'amelia_notifications_settings',
            );

            foreach ($option_names as $option_name) {
                $value = get_option($option_name, null);
                if ($value !== null && $value !== false) {
                    $this->collect_additional_recipient_values($value, $saved, 0, $option_name);
                }
            }

            // Bedrock and Amelia upgrades can retain a differently named settings
            // option. Search only Amelia setting/notification options, with a
            // small limit, and inspect only values under additional-recipient keys.
            if (empty($saved)) {
                global $wpdb;
                if (isset($wpdb) && is_object($wpdb) && !empty($wpdb->options)) {
                    $like_amelia = '%' . $wpdb->esc_like('amelia') . '%';
                    $like_settings = '%' . $wpdb->esc_like('setting') . '%';
                    $like_notifications = '%' . $wpdb->esc_like('notification') . '%';
                    $dynamic_names = (array) $wpdb->get_col(
                        $wpdb->prepare(
                            "SELECT option_name FROM %i
                             WHERE option_name LIKE %s
                               AND (option_name LIKE %s OR option_name LIKE %s)
                               AND option_name NOT LIKE %s
                             ORDER BY option_id ASC
                             LIMIT 30",
                            $wpdb->options,
                            $like_amelia,
                            $like_settings,
                            $like_notifications,
                            '\\_transient\\_%'
                        )
                    );
                    foreach ($dynamic_names as $option_name) {
                        if (strpos((string) $option_name, 'aacps_') === 0) {
                            continue;
                        }
                        $value = get_option((string) $option_name, null);
                        if ($value !== null && $value !== false) {
                            $this->collect_additional_recipient_values($value, $saved, 0, (string) $option_name);
                        }
                    }
                }
            }

            self::$amelia_additional_recipients = array_values(array_unique(array_filter(array_map('strtolower', $saved))));
        }

        $emails = array_merge($emails, (array) self::$amelia_additional_recipients);
        return array_values(array_unique(array_filter(array_map('strtolower', $emails))));
    }

    private function collect_additional_recipient_values($node, array &$emails, $depth, $path) {
        if ($depth > 12) {
            return;
        }

        if (is_object($node)) {
            $node = get_object_vars($node);
        }

        if (is_string($node)) {
            $trimmed = trim($node);
            if (($trimmed !== '') && (($trimmed[0] === '{' && substr($trimmed, -1) === '}') || ($trimmed[0] === '[' && substr($trimmed, -1) === ']'))) {
                $decoded = json_decode($trimmed, true);
                if (is_array($decoded)) {
                    $this->collect_additional_recipient_values($decoded, $emails, $depth + 1, $path);
                    return;
                }
            }
        }

        if (!is_array($node)) {
            return;
        }

        foreach ($node as $key => $value) {
            $normalized_key = preg_replace('/[^a-z0-9]/', '', strtolower((string) $key));
            $next_path = strtolower($path . '/' . $normalized_key);

            $mentions_additional = strpos($normalized_key, 'additional') !== false;
            $mentions_destination = strpos($normalized_key, 'email') !== false
                || strpos($normalized_key, 'address') !== false
                || strpos($normalized_key, 'recipient') !== false
                || strpos($normalized_key, 'notification') !== false;

            $known_key = in_array($normalized_key, array(
                'sendallnotificationsto',
                'sendallnotificationstoadditionaladdresses',
                'sendallnotificationstoadditionalemails',
                'sendnotificationscopyto',
                'sendtoadditionalemails',
                'sendtoadditionaladdresses',
                'additionalsendto',
                'additionalemails',
                'additionalemailaddresses',
                'additionaladdresses',
                'additionalrecipients',
                'notificationadditionalemails',
            ), true);

            $notification_bcc_key = strpos($normalized_key, 'bcc') !== false
                && (strpos($next_path, 'notification') !== false || strpos($next_path, 'email') !== false);

            if (($known_key || ($mentions_additional && $mentions_destination) || $notification_bcc_key)) {
                $emails = array_merge($emails, $this->parse_email_list($value));
            }

            if (is_array($value) || is_object($value) || is_string($value)) {
                $this->collect_additional_recipient_values($value, $emails, $depth + 1, $next_path);
            }
        }
    }

    private function collect_ids($node, array &$ids, $depth, $context = '') {
        if (!is_array($node) || $depth > 10) {
            return;
        }

        foreach ($node as $key => $value) {
            $normalized = preg_replace('/[^a-z0-9_]/', '', strtolower((string) $key));
            $compact = str_replace('_', '', $normalized);

            if (is_scalar($value)) {
                if (in_array($compact, array('appointmentid'), true) && absint($value)) {
                    $ids['appointment_id'] = absint($value);
                } elseif (in_array($compact, array('customerbookingid', 'bookingid'), true) && absint($value)) {
                    $ids['customer_booking_id'] = absint($value);
                } elseif ($compact === 'paymentid' && absint($value)) {
                    $ids['payment_id'] = absint($value);
                } elseif ($compact === 'id' && absint($value)) {
                    if (strpos($context, 'appointment') !== false) {
                        $ids['appointment_id'] = absint($value);
                    } elseif (strpos($context, 'customerbooking') !== false || $context === 'booking') {
                        $ids['customer_booking_id'] = absint($value);
                    } elseif (strpos($context, 'payment') !== false) {
                        $ids['payment_id'] = absint($value);
                    }
                }
            }

            if (is_array($value)) {
                $child_context = $compact;
                if ($compact === 'data' || $compact === 'entity' || $compact === 'entities') {
                    $child_context = $context;
                }
                $this->collect_ids($value, $ids, $depth + 1, $child_context);
            }
        }
    }

    /**
     * Cancelled notification payloads can omit customerBookingId while still
     * carrying an appointment entity. Resolve a single connected booking so the
     * Email Log can display the same Reference # used by Pending/Approved mail.
     * This is read-only and never changes Amelia data.
     */
    private function complete_ids_from_amelia_records(array &$ids) {
        if (empty($ids['customer_booking_id']) && !empty($ids['appointment_id'])) {
            $bookings = $this->db->get_bookings_for_appointment(absint($ids['appointment_id']));
            if (count($bookings) === 1 && !empty($bookings[0]['id'])) {
                $ids['customer_booking_id'] = absint($bookings[0]['id']);
            }
        }

        if (empty($ids['appointment_id']) && !empty($ids['customer_booking_id'])) {
            $booking = $this->db->get_booking(absint($ids['customer_booking_id']));
            if (is_array($booking)) {
                foreach ($booking as $key => $value) {
                    if (strtolower(str_replace('_', '', (string) $key)) === 'appointmentid' && absint($value)) {
                        $ids['appointment_id'] = absint($value);
                        break;
                    }
                }
            }
        }
    }

    private function extract_reference_recursive($node, $depth) {
        if ($depth > 10) {
            return '';
        }
        if (is_scalar($node)) {
            return $this->extract_reference((string) $node);
        }
        if (!is_array($node)) {
            return '';
        }
        foreach ($node as $value) {
            $reference = $this->extract_reference_recursive($value, $depth + 1);
            if ($reference !== '') {
                return $reference;
            }
        }
        return '';
    }

    private function extract_reference($value) {
        $text = html_entity_decode(wp_strip_all_tags((string) $value), ENT_QUOTES, 'UTF-8');
        $patterns = array(
            // Reference No. 336 / Reference Number: 336.
            '/\breference\s*(?:number|no\.?)\s*(?:#|:|\-)?\s*([A-Z0-9][A-Z0-9._\-]*)/i',
            // Reference #336 / Reference: #336.
            '/\breference\s*(?:[:\-]\s*)?#\s*([A-Z0-9][A-Z0-9._\-]*)/i',
            // Reference: 336.
            '/\breference\s*[:\-]\s*([A-Z0-9][A-Z0-9._\-]*)/i',
            // Reference 336 or Reference FBRI-2026-00001, but never the word No./Number itself.
            '/\breference\s+(?!(?:no|number)\b)([A-Z0-9][A-Z0-9._\-]*)/i',
        );

        foreach ($patterns as $pattern) {
            if (preg_match($pattern, $text, $match)) {
                $candidate = sanitize_text_field($match[1]);
                if ($this->is_valid_reference($candidate)) {
                    return $candidate;
                }
            }
        }

        return '';
    }

    private function is_valid_reference($value) {
        $value = trim((string) $value);
        $normalized = strtolower(trim($value, " \t\n\r\0\x0B#:-"));
        if (in_array($normalized, array('', 'no', 'no.', 'number', 'number.', 'n/a', 'na', 'none', 'null'), true)) {
            return false;
        }

        // Amelia reference values are expected to contain at least one digit,
        // including custom formats such as FBRI-2026-0000001.
        return (bool) preg_match('/[0-9]/', $value);
    }

    private function fingerprint($recipients, $subject) {
        if (!is_array($recipients)) {
            $recipients = $this->parse_email_list($recipients);
        }
        $recipients = array_values(array_unique(array_map('strtolower', $recipients)));
        sort($recipients);
        return md5(wp_json_encode(array(
            'to' => $recipients,
            'subject' => $this->normalize_text($subject),
        )));
    }

    private function normalize_text($value) {
        return strtolower(trim(preg_replace('/\s+/', ' ', html_entity_decode(wp_strip_all_tags((string) $value), ENT_QUOTES, 'UTF-8'))));
    }

    private function first_scalar(array $data, array $keys) {
        foreach ($keys as $key) {
            if (isset($data[$key]) && is_scalar($data[$key])) {
                return (string) $data[$key];
            }
        }
        return '';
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
            }
        }

        $emails = array();
        foreach ($raw as $candidate) {
            if (preg_match('/[A-Z0-9._%+\-]+@[A-Z0-9.\-]+\.[A-Z]{2,}/i', (string) $candidate, $match)) {
                $candidate = $match[0];
            }
            $candidate = sanitize_email(trim((string) $candidate));
            if ($candidate && is_email($candidate)) {
                $emails[] = strtolower($candidate);
            }
        }

        return array_values(array_unique($emails));
    }
}
