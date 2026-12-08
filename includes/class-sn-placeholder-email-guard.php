<?php
/** Delivery-only guard for synthetic mobile-account email addresses. */
if (!defined('ABSPATH')) { exit; }

final class SN_Placeholder_Email_Guard
{
    public static function register(): void
    {
        // Inspect parsed envelope recipients after normal mail configuration.
        add_action('phpmailer_init', [self::class, 'filter_recipients'], PHP_INT_MAX);
    }

    public static function filter_recipients(\PHPMailer\PHPMailer\PHPMailer $mailer): void
    {
        foreach ([
            ['getToAddresses', 'clearAddresses', 'addAddress'],
            ['getCcAddresses', 'clearCCs', 'addCC'],
            ['getBccAddresses', 'clearBCCs', 'addBCC'],
        ] as [$read, $clear, $add]) {
            $recipients = $mailer->$read();
            $retained = [];
            foreach ($recipients as $recipient) {
                $at = strrpos($recipient[0], '@');
                if ($at === false || strcasecmp(substr($recipient[0], $at + 1), 'sn-customer.local') !== 0) {
                    $retained[] = $recipient;
                }
            }
            // Do not touch ordinary recipient lists, names, headers or routing.
            if (count($retained) === count($recipients)) { continue; }
            $mailer->$clear();
            foreach ($retained as [$address, $name]) { $mailer->$add($address, $name); }
        }
        // With no To/Cc/Bcc left, PHPMailer preSend() rejects before postSend()
        // or SMTP transport. WordPress returns false through wp_mail_failed.
    }
}
