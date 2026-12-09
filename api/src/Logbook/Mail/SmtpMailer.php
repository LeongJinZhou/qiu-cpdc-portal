<?php

declare(strict_types=1);

namespace Cpdc\Logbook\Mail;

use PHPMailer\PHPMailer\Exception as MailerException;
use PHPMailer\PHPMailer\PHPMailer;

/**
 * Sends through an SMTP server (PHPMailer). Host, user and password come from the environment only (SMTP_HOST,
 * SMTP_USERNAME, SMTP_PASSWORD); they are never logged. Encryption is required: "tls" (STARTTLS, port 587) or
 * "ssl" (port 465). PHPMailer checks addresses and encodes headers, so no header can be injected.
 */
final class SmtpMailer implements Mailer
{
    private const TIMEOUT_SECONDS = 15;

    public function __construct(
        private readonly string $host,
        private readonly int $port,
        private readonly string $encryption,
        private readonly string $username,
        #[\SensitiveParameter] private readonly string $password,
        private readonly string $from,
        private readonly string $fromName
    ) {
        if ($host === '' || $port < 1 || $port > 65535) {
            throw new \RuntimeException('SMTP_HOST and SMTP_PORT must be set');
        }
        if (!in_array($encryption, ['tls', 'ssl'], true)) {
            throw new \RuntimeException('SMTP_ENCRYPTION must be tls or ssl');
        }
        if (filter_var($from, FILTER_VALIDATE_EMAIL) === false) {
            throw new \RuntimeException('MAIL_FROM is not a valid address');
        }
    }

    public static function fromEnv(): self
    {
        $env = static fn (string $name): string => trim((string) getenv($name));

        return new self(
            $env('SMTP_HOST'),
            (int) ($env('SMTP_PORT') === '' ? '587' : $env('SMTP_PORT')),
            $env('SMTP_ENCRYPTION') === '' ? 'tls' : strtolower($env('SMTP_ENCRYPTION')),
            $env('SMTP_USERNAME'),
            (string) getenv('SMTP_PASSWORD'),
            $env('MAIL_FROM'),
            $env('MAIL_FROM_NAME') === '' ? 'QIU Career Centre' : $env('MAIL_FROM_NAME')
        );
    }

    public function send(string $to, string $subject, string $text): void
    {
        if (filter_var($to, FILTER_VALIDATE_EMAIL) === false) {
            throw new \RuntimeException('recipient is not a valid address');
        }
        $mail = new PHPMailer(true);
        try {
            $mail->isSMTP();
            $mail->Host = $this->host;
            $mail->Port = $this->port;
            $mail->SMTPSecure = $this->encryption === 'ssl'
                ? PHPMailer::ENCRYPTION_SMTPS
                : PHPMailer::ENCRYPTION_STARTTLS;
            $mail->SMTPAutoTLS = false; // the encryption above is the only one used: never a plain-text fallback
            $mail->SMTPAuth = $this->username !== '';
            $mail->Username = $this->username;
            $mail->Password = $this->password;
            $mail->Timeout = self::TIMEOUT_SECONDS;
            $mail->CharSet = PHPMailer::CHARSET_UTF8;
            $mail->setFrom($this->from, $this->fromName);
            $mail->addAddress($to);
            $mail->Subject = PhpMailMailer::oneLine($subject);
            $mail->Body = str_replace("\r\n", "\n", $text);
            $mail->isHTML(false);
            $mail->send();
        } catch (MailerException $e) {
            // PHPMailer's message names the server reply only, never the password.
            throw new \RuntimeException('SMTP refused the message: ' . $e->getMessage(), 0, $e);
        }
    }
}
