<?php
/**
 * "Need help?" line under the login, create account and forgot password forms.
 * The email and phone come from Admin > Office & Roles > Contact Information.
 */
if (!function_exists('account_help_html')) {
    function account_help_html(): string
    {
        $c = [];
        try {
            $st = db()->query("SELECT setting_key, setting_value FROM settings WHERE setting_key IN ('about_contact_email', 'about_contact_phone')");
            foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $row) $c[$row['setting_key']] = trim((string)$row['setting_value']);
        } catch (Throwable $e) {
            return '';
        }
        $h = static fn(string $v): string => htmlspecialchars($v, ENT_QUOTES, 'UTF-8');
        $email = preg_split('/[\s,;]+/', $c['about_contact_email'] ?? '', -1, PREG_SPLIT_NO_EMPTY)[0] ?? '';
        $ways = [];
        if (filter_var($email, FILTER_VALIDATE_EMAIL)) $ways[] = '<a href="mailto:' . $h($email) . '">' . $h($email) . '</a>';
        if (($c['about_contact_phone'] ?? '') !== '') $ways[] = '<span style="white-space:nowrap">' . $h($c['about_contact_phone']) . '</span>';
        return $ways ? '<p class="account-help"><strong>Need help?</strong> Contact the office: ' . implode(' or ', $ways) . '</p>' : '';
    }
}