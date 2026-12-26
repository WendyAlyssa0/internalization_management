<?php
/**
 * config/registration.php: is applicant self-registration open?
 *
 * Controlled by Admin > System & Settings > General Settings >
 * "Allow Applicant Registration" (settings.allow_registration, '1' or '0').
 * No saved value means open, matching the toggle's default.
 *
 * When closed, public/user_register.php shows the closed message instead of the form
 * and refuses submissions, and the "Create Account" links on the website, the
 * login page and the forgot-password page are replaced by that message.
 * Inbound participants and accounts created by staff are not affected.
 */

require_once __DIR__ . '/db.php';
require_once __DIR__ . '/site_content_data.php';

if (!function_exists('registration_open')) {

    function registration_open(): bool
    {
        static $open = null;
        if ($open === null) {
            $open = true;
            try {
                $st = db()->prepare("SELECT setting_value FROM settings WHERE setting_key = 'allow_registration' LIMIT 1");
                $st->execute();
                $value = $st->fetchColumn();
                if ($value !== false) $open = (string)$value !== '0';
            } catch (Throwable $e) {
                error_log('registration_open: ' . $e->getMessage());
            }
        }
        return $open;
    }

    /** The message shown while registration is closed (Admin > Website & Portal Content). */
    function registration_closed_message(): string
    {
        return site_text('web_registration_closed');
    }
}
