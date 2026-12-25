<?php
/**
 * config/mailer.php: every email of the system goes out from here.
 *
 * The account comes from General Settings > Email (SMTP) when the host, email and password are filled in there.
 * If not, from config/mail_credentials.php (Gmail).
 *
 *   mailOpen($why)                      logs in to the mail server; null when it fails, $why says the reason
 *   sendPasswordResetOTP($email, $otp)  the code of "Forgot password"
 */
require_once __DIR__ . '/../vendor/autoload.php';
require_once __DIR__ . '/db.php';

use PHPMailer\PHPMailer\PHPMailer;

if (!function_exists('mailOpen')) {

    /** ['host','port','email','password','name','from'] or null when nothing is set up */
    function mailConfig(): ?array
    {
        $s = [];
        try {
            $s = db()->query("SELECT setting_key, setting_value FROM settings WHERE setting_key IN ('smtp_host', 'smtp_port', 'smtp_email', 'smtp_sender', 'smtp_password')")
                     ->fetchAll(PDO::FETCH_KEY_PAIR);
        } catch (Throwable $e) {
            error_log('[mailer] settings: ' . $e->getMessage());
        }
        $s = array_map(static fn($v) => trim((string)$v), $s);
        $name = ($s['smtp_sender'] ?? '') ?: 'PSU Internationalization';
        if (!empty($s['smtp_host']) && !empty($s['smtp_email']) && !empty($s['smtp_password'])) {
            return ['host' => $s['smtp_host'], 'port' => (int)($s['smtp_port'] ?? 0) ?: 587, 'email' => $s['smtp_email'],
                    'password' => $s['smtp_password'], 'name' => $name, 'from' => 'General Settings'];
        }
        $file = __DIR__ . '/mail_credentials.php';
        if (is_file($file)) {
            ob_start();                              // empty lines before <?php in that file must not reach the page
            $c = require $file;
            ob_end_clean();
            if (is_array($c) && !empty($c['email']) && !empty($c['app_password'])) {
                return ['host' => 'smtp.gmail.com', 'port' => 587, 'email' => $c['email'], 'password' => $c['app_password'],
                        'name' => $name, 'from' => 'config/mail_credentials.php'];
            }
        }
        return null;
    }

    /** Connects and logs in to the mail server. Returns a mail that is ready to fill in and send, or null. */
    function mailOpen(?string &$why = null): ?PHPMailer
    {
        $why = null;
        $c = mailConfig();
        if (!$c) {
            $why = 'No email account is set up. Fill in General Settings > Email (SMTP).';
            error_log('[mailer] ' . $why);
            return null;
        }
        $mail = new PHPMailer(true);
        try {
            $mail->isSMTP();
            $mail->CharSet  = 'UTF-8';
            $mail->Timeout  = 15;
            $mail->Host     = $c['host'];
            $mail->Port     = $c['port'];
            $mail->SMTPAuth = true;
            $mail->Username = $c['email'];
            // Google shows an app password in groups of four; the spaces are not part of it
            $mail->Password = stripos($c['host'], 'gmail') !== false ? str_replace(' ', '', $c['password']) : $c['password'];
            if ($c['port'] === 465)                                                   $mail->SMTPSecure = PHPMailer::ENCRYPTION_SMTPS;
            elseif (!in_array($c['host'], ['localhost', '127.0.0.1', '::1'], true)) $mail->SMTPSecure = PHPMailer::ENCRYPTION_STARTTLS;
            $mail->SMTPKeepAlive = true;             // send() uses this same connection
            $mail->setFrom($c['email'], $c['name']);
            $mail->isHTML(true);
            if ($mail->smtpConnect()) return $mail;
            $error = $mail->ErrorInfo;
        } catch (Throwable $e) {
            $error = $mail->ErrorInfo ?: $e->getMessage();
        }
        error_log('[mailer] ' . $c['host'] . ' (' . $c['from'] . '): ' . $error);
        $why = stripos($error, 'authenticate') !== false
            ? 'The mail server did not accept the email or password from ' . $c['from'] . '. For Gmail, make a new app password.'
            : (!extension_loaded('openssl') ? 'The openssl extension of PHP is off (php.ini).'
            : 'Could not connect to ' . $c['host'] . ':' . $c['port'] . '. Check the internet connection, the firewall or the antivirus.');
        return null;
    }

    /** $mail: a connection from mailOpen(), when there is one already */
    function sendPasswordResetOTP(string $email, string $otp, ?PHPMailer $mail = null): bool
    {
        $mail = $mail ?: mailOpen();
        if (!$mail) return false;
        try {
            $mail->addAddress($email);
            $mail->Subject = 'Your PSU Internationalization password code';
            $mail->Body = "
            <div style='font-family:Arial,sans-serif;max-width:500px;margin:auto;color:#33415f'>
                <h2 style='color:#14254f'>Reset your password</h2>
                <p>Type this code on the Forgot password page:</p>
                <p style='font-size:32px;font-weight:bold;letter-spacing:8px;color:#2f529f;margin:18px 0'>{$otp}</p>
                <p>The code works for 10 minutes.</p>
                <p>If you did not ask for this, you can ignore this email.</p>
            </div>";
            $mail->AltBody = "Your PSU Internationalization password code is {$otp}. It works for 10 minutes. If you did not ask for this, ignore this email.";
            $mail->send();
            $mail->smtpClose();
            return true;
        } catch (Throwable $e) {
            error_log('[mailer] code not sent: ' . ($mail->ErrorInfo ?: $e->getMessage()));
            return false;
        }
    }
}
