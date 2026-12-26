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
        return $ways ? '<p class="account-help">Need help? ' . implode(' or ', $ways) . '</p>' : '';
    }
}

/**
 * The loading screen of the two login pages: a plane flies around the PSU logo while the page's own
 * globe stays behind it. Shown by adding "is-loading" to <body> (admin_login.js and user_login.js);
 * "is-in" closes the yellow ring. Look: end of asset/css/public/account_globe.css.
 */
if (!function_exists('account_loading_html')) {
    function account_loading_html(): string
    {
        return '<div class="trip-load" id="loadingOverlay" role="status" aria-live="polite">'
            . '<div class="tl-ring" aria-hidden="true"><i class="tl-trail"></i>'
            . '<span class="tl-orbit"><svg viewBox="0 0 24 24" fill="currentColor"><path d="M21 16v-2l-8-5V3.5C13 2.67 12.33 2 11.5 2S10 2.67 10 3.5V9l-8 5v2l8-2.5V19l-2 1.5V22l3.5-1 3.5 1v-1.5L13 19v-5.5l8 2.5z"/></svg></span>'
            . '<img src="../asset/img/psu_logo.png" alt=""></div>'
            . '<p class="tl-text"><span id="loadingText"></span><span class="tl-dots" aria-hidden="true"><b></b><b></b><b></b></span></p></div>';
    }
}
