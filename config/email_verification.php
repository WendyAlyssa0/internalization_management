<?php
/**
 * config/email_verification.php: confirm the email address of self-registered applicants.
 *
 * Controlled by Admin > General Settings > Registration > "Require Email Verification"
 * (settings.email_verification, '1' or '0'; no saved value = on, matching the toggle).
 *
 *   ON   public/register.php creates the account with a pending token and emails a link
 *        (public/verify_email.php?token=...). public/user_login.php refuses the account
 *        until the link is opened, and offers to send a new link.
 *   OFF  New accounts are confirmed at once. Accounts still waiting for confirmation
 *        can log in too.
 *
 * Only accounts with a pending token are blocked, so existing accounts, accounts created
 * by staff and inbound participants are never affected.
 * Columns: database/migrations/migration_add_email_verification.sql. Without them verification is off.
 */

require_once __DIR__ . '/db.php';

if (!function_exists('ev_ready')) {

    define('EV_LINK_HOURS', 24);
    define('EV_RESEND_SECONDS', 60);

    /** True when the users table has the verification columns. */
    function ev_ready(PDO $pdo): bool
    {
        static $ready = null;
        if ($ready === null) {
            try {
                $ready = (bool)$pdo->query("SHOW COLUMNS FROM users LIKE 'email_verify_token'")->fetchColumn();
            } catch (Throwable $e) {
                $ready = false;
            }
        }
        return $ready;
    }

    /** The admin setting (default on). */
    function ev_setting_on(PDO $pdo): bool
    {
        try {
            $st = $pdo->prepare("SELECT setting_value FROM settings WHERE setting_key = 'email_verification' LIMIT 1");
            $st->execute();
            $value = $st->fetchColumn();
            return $value === false || (string)$value !== '0';
        } catch (Throwable $e) {
            error_log('ev_setting_on: ' . $e->getMessage());
            return true;
        }
    }

    /** Verification applies: the setting is on and the columns exist. */
    function ev_required(PDO $pdo): bool
    {
        return ev_ready($pdo) && ev_setting_on($pdo);
    }

    /** Creates a new link token for the user (replacing any older one) and returns it. */
    function ev_issue_token(PDO $pdo, int $userId): string
    {
        $token = bin2hex(random_bytes(32));
        $pdo->prepare('UPDATE users SET email_verify_token = ?, email_verify_expires = DATE_ADD(NOW(), INTERVAL ' . EV_LINK_HOURS . ' HOUR), email_verified_at = NULL WHERE id = ?')
            ->execute([hash('sha256', $token), $userId]);
        return $token;
    }

    /** Marks the account confirmed (used when verification is off at sign-up). */
    function ev_mark_verified(PDO $pdo, int $userId): void
    {
        if (!ev_ready($pdo)) return;
        $pdo->prepare('UPDATE users SET email_verified_at = NOW(), email_verify_token = NULL, email_verify_expires = NULL WHERE id = ?')
            ->execute([$userId]);
    }

    /** True when this account must confirm its email before logging in. $user needs id. */
    function ev_login_blocked(PDO $pdo, array $user): bool
    {
        if (!ev_required($pdo)) return false;
        $st = $pdo->prepare('SELECT email_verify_token IS NOT NULL AND email_verified_at IS NULL FROM users WHERE id = ?');
        $st->execute([(int)$user['id']]);
        return (bool)$st->fetchColumn();
    }

    /**
     * Opens a link. Returns ['status' => 'verified'|'already'|'expired'|'invalid', 'email' => ...].
     * An expired link is reported with its email so a new one can be requested.
     */
    function ev_verify(PDO $pdo, string $token): array
    {
        if (!ev_ready($pdo) || !preg_match('/^[0-9a-f]{64}$/', $token)) {
            return ['status' => 'invalid', 'email' => ''];
        }
        $st = $pdo->prepare('SELECT id, email, email_verify_expires < NOW() AS expired FROM users WHERE email_verify_token = ? LIMIT 1');
        $st->execute([hash('sha256', $token)]);
        $row = $st->fetch(PDO::FETCH_ASSOC);
        if (!$row) return ['status' => 'invalid', 'email' => ''];
        if ((int)$row['expired'] === 1) return ['status' => 'expired', 'email' => (string)$row['email']];

        $pdo->prepare('UPDATE users SET email_verified_at = NOW(), email_verify_token = NULL, email_verify_expires = NULL WHERE id = ?')
            ->execute([(int)$row['id']]);
        return ['status' => 'verified', 'email' => (string)$row['email']];
    }

    /** Absolute URL of public/verify_email.php for this request's host and folder. */
    function ev_link(string $token): string
    {
        $https  = !empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off';
        $host   = $_SERVER['HTTP_HOST'] ?? 'localhost';
        $folder = rtrim(str_replace('\\', '/', dirname($_SERVER['SCRIPT_NAME'] ?? '/public/x.php')), '/');
        return ($https ? 'https' : 'http') . '://' . $host . $folder . '/verify_email.php?token=' . $token;
    }

    /** Sends the confirmation email. Returns false when it could not be sent. */
    function ev_send_email(string $toEmail, string $firstName, string $token): bool
    {
        require_once __DIR__ . '/../vendor/autoload.php';
        $credentials = require __DIR__ . '/mail_credentials.php';
        $link = ev_link($token);
        $name = htmlspecialchars($firstName !== '' ? $firstName : 'there', ENT_QUOTES, 'UTF-8');
        $href = htmlspecialchars($link, ENT_QUOTES, 'UTF-8');

        $mail = new PHPMailer\PHPMailer\PHPMailer(true);
        try {
            $mail->isSMTP();
            $mail->Host       = 'smtp.gmail.com';
            $mail->SMTPAuth   = true;
            $mail->Username   = $credentials['email'];
            $mail->Password   = $credentials['app_password'];
            $mail->SMTPSecure = PHPMailer\PHPMailer\PHPMailer::ENCRYPTION_STARTTLS;
            $mail->Port       = 587;
            $mail->setFrom($credentials['email'], 'PSUxIZN');
            $mail->addAddress($toEmail);
            $mail->isHTML(true);
            $mail->Subject = 'Confirm your PSU Internationalization account';
            $mail->Body = "
                <div style='font-family:Arial,sans-serif;max-width:520px;margin:auto;color:#1e293b'>
                    <h2 style='color:#0E1C36;'>Confirm your email address</h2>
                    <p>Hi {$name},</p>
                    <p>Thank you for registering with PSU Internationalization. Please confirm your email address to activate your account:</p>
                    <p style='margin:28px 0'><a href='{$href}' style='background:#0E1C36;color:#fff;padding:12px 24px;border-radius:8px;text-decoration:none;font-weight:bold'>Confirm my email</a></p>
                    <p style='font-size:13px;color:#64748b'>Or open this link: <br><a href='{$href}'>{$href}</a></p>
                    <p style='font-size:13px;color:#64748b'>The link works for " . EV_LINK_HOURS . " hours. If you did not create this account, you can ignore this email.</p>
                </div>";
            $mail->AltBody = "Confirm your PSU Internationalization account: {$link}\nThe link works for " . EV_LINK_HOURS . ' hours.';
            $mail->send();
            return true;
        } catch (Throwable $e) {
            error_log('[email verification] ' . ($mail->ErrorInfo ?: $e->getMessage()));
            return false;
        }
    }

    /**
     * Sends a new link to a pending account found by login or personal email.
     * Returns true when a link was sent. Says nothing about whether the account exists;
     * callers show the same message either way. Limited to one email per minute per account.
     */
    function ev_resend(PDO $pdo, string $email): bool
    {
        if (!ev_required($pdo) || $email === '') return false;
        $st = $pdo->prepare('SELECT id, email, first_name,
                   TIMESTAMPDIFF(SECOND, DATE_SUB(email_verify_expires, INTERVAL ' . EV_LINK_HOURS . ' HOUR), NOW()) AS age
            FROM users
            WHERE (email = ? OR alternate_email = ?) AND email_verify_token IS NOT NULL AND email_verified_at IS NULL
            LIMIT 1');
        $st->execute([$email, $email]);
        $row = $st->fetch(PDO::FETCH_ASSOC);
        if (!$row || ($row['age'] !== null && (int)$row['age'] < EV_RESEND_SECONDS)) return false;
        $token = ev_issue_token($pdo, (int)$row['id']);
        return ev_send_email((string)$row['email'], (string)$row['first_name'], $token);
    }
}
