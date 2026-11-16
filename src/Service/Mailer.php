<?php

namespace App\Service;

use PHPMailer\PHPMailer\Exception as PHPMailerException;
use PHPMailer\PHPMailer\PHPMailer;

final class Mailer
{
    public function send(string $recipient, string $subject, string $body): void
    {
        $dsn = $this->setting('MAILER_DSN');
        $dsnParts = $dsn !== '' ? parse_url($dsn) : false;
        $dsnOptions = [];
        if (is_array($dsnParts) && isset($dsnParts['query'])) {
            parse_str($dsnParts['query'], $dsnOptions);
        }

        $host = $this->setting('MAILER_HOST') ?: (is_array($dsnParts) ? (string) ($dsnParts['host'] ?? '') : '');
        $username = $this->setting('MAILER_USER') ?: $this->setting('MAILER_USERNAME') ?: (is_array($dsnParts) ? rawurldecode((string) ($dsnParts['user'] ?? '')) : '');
        $password = $this->setting('MAILER_PASSWORD') ?: (is_array($dsnParts) ? rawurldecode((string) ($dsnParts['pass'] ?? '')) : '');
        $from = $this->setting('MAILER_FROM') ?: $username;

        if ($host === '' || $username === '' || $password === '' || $from === '') {
            throw new MailerException('Gmail n’est pas encore configuré pour l’envoi. Renseignez MAILER_USERNAME avec votre adresse Gmail et MAILER_PASSWORD avec un mot de passe d’application dans .env.local.');
        }

        $mail = new PHPMailer(true);
        $mail->isSMTP();
        $mail->Host = $host;
        $mail->SMTPAuth = true;
        $authMode = strtoupper((string) ($dsnOptions['auth_mode'] ?? ''));
        if (in_array($authMode, ['LOGIN', 'PLAIN', 'CRAM-MD5', 'XOAUTH2'], true)) {
            $mail->AuthType = $authMode;
        }
        $mail->Username = $username;
        $mail->Password = $password;
        $mail->Port = (int) ($this->setting('MAILER_PORT') ?: (is_array($dsnParts) ? (string) ($dsnParts['port'] ?? '587') : '587'));
        $mail->Timeout = 15;
        $mail->SMTPDebug = 0;
        $mail->CharSet = PHPMailer::CHARSET_UTF8;
        $mail->isHTML(false);
        $fromName = $this->setting('MAILER_FROM_NAME') ?: 'Mon calendrier de l’Avent';
        if (preg_match('/[A-Z0-9._%+-]+@[A-Z0-9.-]+\.[A-Z]{2,}/i', $from, $matches, PREG_OFFSET_CAPTURE)) {
            $address = $matches[0][0];
            $label = trim(substr($from, 0, $matches[0][1]).substr($from, $matches[0][1] + strlen($address)), " \t\n\r\0\x0B\"<>[]()");
            if ($label !== '') {
                $fromName = $label;
            }
            $from = $address;
        }
        $mail->setFrom($from, $fromName);
        $mail->addAddress($recipient);
        $mail->Subject = $subject;
        $mail->Body = $body;

        $encryption = strtolower($this->setting('MAILER_ENCRYPTION') ?: (string) ($dsnOptions['encryption'] ?? 'tls'));
        if ($encryption === 'ssl') {
            $mail->SMTPSecure = PHPMailer::ENCRYPTION_SMTPS;
        } elseif ($encryption === 'tls') {
            $mail->SMTPSecure = PHPMailer::ENCRYPTION_STARTTLS;
        } elseif ($encryption !== 'none') {
            throw new MailerException('MAILER_ENCRYPTION doit valoir tls, ssl ou none.');
        }

        try {
            $mail->send();
        } catch (PHPMailerException $exception) {
            error_log('PHPMailer SMTP failure: '.$exception->getMessage());
            throw new MailerException('Le serveur SMTP a refusé l’envoi. Vérifiez les paramètres de messagerie de .env.local.');
        }
    }

    private function setting(string $name): string
    {
        $value = $_SERVER[$name] ?? $_ENV[$name] ?? getenv($name);
        return is_string($value) ? trim($value) : '';
    }
}
