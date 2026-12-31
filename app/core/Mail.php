<?php

namespace App\Core;

class MailPending
{
    protected array $recipients = [];

    public function __construct(array $recipients)
    {
        $this->recipients = $recipients;
    }

    public function send(Mailable $mailable): bool
    {
        return Mail::sendMailable($this->recipients, $mailable);
    }
}

/**
 * Zen PHP Mailer with Zero-Dependency Native SMTP Driver (STARTTLS/SSL/Auth + Mailpit Ready)
 */
class Mail
{
    protected static bool $faking = false;
    protected static array $sentMails = [];

    public static function to(mixed $users): MailPending
    {
        $recipients = [];
        if (is_array($users)) {
            foreach ($users as $u) {
                $recipients[] = is_object($u) ? (string)($u->email ?? '') : (string)$u;
            }
        } elseif (is_object($users)) {
            $recipients[] = (string)($users->email ?? '');
        } else {
            $recipients[] = (string)$users;
        }

        $clean = [];
        foreach ($recipients as $addr) {
            $addr = trim(str_replace(["\r", "\n"], '', $addr));
            if ($addr !== '' && filter_var($addr, FILTER_VALIDATE_EMAIL)) {
                $clean[] = $addr;
            }
        }

        return new MailPending($clean);
    }

    public static function fake(): void
    {
        static::$faking = true;
        static::$sentMails = [];
    }

    public static function resetFakes(): void
    {
        static::$faking = false;
        static::$sentMails = [];
    }

    public static function getSentMails(): array
    {
        return static::$sentMails;
    }

    public static function assertSent(string $mailableClass, ?callable $callback = null): bool
    {
        foreach (static::$sentMails as $mailData) {
            if ($mailData['mailable'] instanceof $mailableClass) {
                if ($callback === null || $callback($mailData['mailable'], $mailData['recipients'])) {
                    return true;
                }
            }
        }
        return false;
    }

    public static function sendMailable(array $recipients, Mailable $mailable): bool
    {
        if (empty($recipients)) {
            return false;
        }

        $content = $mailable->render();
        $subject = str_replace(["\r", "\n"], '', $mailable->subject ?: 'Zen PHP Mail');
        $fromAddress = str_replace(["\r", "\n"], '', (string)(getenv('MAIL_FROM_ADDRESS') ?: 'noreply@zenphp.local'));
        $fromName = str_replace(["\r", "\n"], '', (string)(getenv('MAIL_FROM_NAME') ?: (getenv('APP_NAME') ?: 'Zen PHP')));

        static::$sentMails[] = [
            'recipients' => $recipients,
            'subject'    => $subject,
            'content'    => $content,
            'mailable'   => $mailable,
        ];

        if (static::$faking) {
            return true;
        }

        $mailer = strtolower((string)(getenv('MAIL_MAILER') ?: 'log'));

        if ($mailer === 'log') {
            Log::info('Mail logged (MAIL_MAILER=log)', [
                'to'      => $recipients,
                'from'    => "{$fromName} <{$fromAddress}>",
                'subject' => $subject,
            ]);
            return true;
        }

        if ($mailer === 'smtp') {
            return static::sendViaSmtp($recipients, $fromAddress, $fromName, $subject, $content);
        }

        $to = implode(', ', $recipients);
        $headers = "MIME-Version: 1.0\r\n";
        $headers .= "Content-type: text/html; charset=UTF-8\r\n";
        $headers .= "From: {$fromName} <{$fromAddress}>\r\n";

        return @mail($to, $subject, $content, $headers);
    }

    /**
     * Lightweight native RFC-5321 SMTP client (supports Mailpit, Gmail, Resend, Mailgun, SES).
     */
    protected static function sendViaSmtp(
        array $recipients,
        string $fromAddress,
        string $fromName,
        string $subject,
        string $htmlBody
    ): bool {
        $host = getenv('MAIL_HOST') ?: '127.0.0.1';
        $port = (int)(getenv('MAIL_PORT') ?: 1025);
        $user = (string)(getenv('MAIL_USERNAME') ?: '');
        $pass = (string)(getenv('MAIL_PASSWORD') ?: '');
        $enc = strtolower((string)(getenv('MAIL_ENCRYPTION') ?: 'none'));

        $endpoint = ($enc === 'ssl' ? 'ssl://' : 'tcp://') . $host . ':' . $port;
        $socket = @stream_socket_client($endpoint, $errno, $errstr, 10);
        if (!is_resource($socket)) {
            Log::error('SMTP connection failed', ['host' => $host, 'port' => $port, 'error' => $errstr]);
            return false;
        }

        stream_set_timeout($socket, 10);

        $read = function () use ($socket): string {
            $resp = '';
            while (($line = fgets($socket, 512)) !== false) {
                $resp .= $line;
                if (isset($line[3]) && $line[3] === ' ') {
                    break;
                }
            }
            return $resp;
        };

        $cmd = function (string $command, array $expectCodes = [250]) use ($socket, $read): bool {
            fwrite($socket, $command . "\r\n");
            $resp = $read();
            $code = (int) substr($resp, 0, 3);
            return in_array($code, $expectCodes, true);
        };

        try {
            if ((int)substr($read(), 0, 3) !== 220) {
                return false;
            }
            $ehloHost = gethostname() ?: 'localhost';
            if (!$cmd("EHLO {$ehloHost}", [250])) {
                return false;
            }

            if ($enc === 'tls') {
                if (!$cmd('STARTTLS', [220])) {
                    return false;
                }
                if (!@stream_socket_enable_crypto($socket, true, STREAM_CRYPTO_METHOD_TLS_CLIENT)) {
                    return false;
                }
                $cmd("EHLO {$ehloHost}", [250]);
            }

            if ($user !== '' && $pass !== '') {
                if (!$cmd('AUTH LOGIN', [334]) || !$cmd(base64_encode($user), [334]) || !$cmd(base64_encode($pass), [235])) {
                    return false;
                }
            }

            if (!$cmd("MAIL FROM:<{$fromAddress}>", [250])) {
                return false;
            }
            foreach ($recipients as $rcpt) {
                if (!$cmd("RCPT TO:<{$rcpt}>", [250, 251])) {
                    return false;
                }
            }
            if (!$cmd('DATA', [354])) {
                return false;
            }

            $encodedSubject = '=?UTF-8?B?' . base64_encode($subject) . '?=';
            $message = "From: {$fromName} <{$fromAddress}>\r\n"
                . 'To: ' . implode(', ', $recipients) . "\r\n"
                . "Subject: {$encodedSubject}\r\n"
                . "Date: " . date('r') . "\r\n"
                . "MIME-Version: 1.0\r\n"
                . "Content-Type: text/html; charset=UTF-8\r\n"
                . "Content-Transfer-Encoding: base64\r\n\r\n"
                . chunk_split(base64_encode($htmlBody)) . "\r\n.";

            $sent = $cmd($message, [250]);
            $cmd('QUIT', [221]);
            return $sent;
        } finally {
            fclose($socket);
        }
    }
}
