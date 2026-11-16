<?php

namespace App\Service;

use PHPMailer\PHPMailer\Exception as PHPMailerException;
use PHPMailer\PHPMailer\PHPMailer;

final class Mailer
{
    public function sendLoginCode(string $recipient, string $code): void
    {
        $subject = 'Votre code de connexion SuurpriCase';
        $text = "Bonjour,\n\nVoici votre code de connexion SuurpriCase :\n\n$code\n\nCe code expire dans 10 minutes.\n\nNe partagez jamais ce code. L’équipe SuurpriCase ne vous demandera jamais de le communiquer. Si vous n’êtes pas à l’origine de cette demande, vous pouvez ignorer ce message.\n\nÀ bientôt,\nL’équipe SuurpriCase";
        $safeCode = htmlspecialchars($code, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        $html = '<!doctype html><html lang="fr"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"></head>'
            .'<body style="margin:0;padding:32px 12px;background:#f7f2ef;font-family:Arial,Helvetica,sans-serif;color:#30282a">'
            .'<table role="presentation" width="100%" cellspacing="0" cellpadding="0" style="max-width:560px;margin:0 auto;background:#fff;border:1px solid #eadfda;border-radius:16px;overflow:hidden">'
            .'<tr><td style="padding:24px 32px;background:#9e3447;color:#fff;font-size:22px;font-weight:700;letter-spacing:.2px">SuurpriCase</td></tr>'
            .'<tr><td style="padding:32px"><p style="margin:0 0 12px;color:#9e3447;font-size:12px;font-weight:700;letter-spacing:1.5px;text-transform:uppercase">Connexion sécurisée</p>'
            .'<h1 style="margin:0 0 16px;font-size:25px;line-height:1.3;color:#30282a">Votre code de vérification</h1>'
            .'<p style="margin:0 0 24px;font-size:16px;line-height:1.6;color:#61575a">Saisissez ce code pour vous connecter à votre compte SuurpriCase.</p>'
            .'<div style="padding:18px 12px;border:1px solid #f0dce0;border-radius:12px;background:#fff8f8;text-align:center;color:#9e3447;font-size:34px;font-weight:700;letter-spacing:9px">'.$safeCode.'</div>'
            .'<p style="margin:12px 0 24px;text-align:center;font-size:13px;color:#766b6e">Ce code expire dans <strong>10 minutes</strong>.</p>'
            .'<div style="padding:16px;border-radius:10px;background:#f7f2ef;font-size:14px;line-height:1.6;color:#51484b"><strong>Gardez ce code secret.</strong> Ne le partagez avec personne. L’équipe SuurpriCase ne vous demandera jamais de le communiquer. Si vous n’avez pas demandé ce code, ignorez ce message.</div>'
            .'<p style="margin:24px 0 0;font-size:14px;line-height:1.6;color:#61575a">À bientôt,<br><strong>L’équipe SuurpriCase</strong></p></td></tr>'
            .'</table><p style="margin:18px auto 0;max-width:560px;text-align:center;font-size:12px;color:#8a7d80">Cet e-mail a été envoyé automatiquement. Merci de ne pas y répondre.</p></body></html>';

        $this->send($recipient, $subject, $text, $html);
    }

    public function sendNewsletter(string $recipient, string $subject, string $message, string $unsubscribeUrl): void
    {
        if (!mb_check_encoding($subject, 'UTF-8') || !mb_check_encoding($message, 'UTF-8') || str_contains($subject, "\u{FFFD}") || str_contains($message, "\u{FFFD}")) {
            throw new MailerException('Le texte de la newsletter contient un problème d’encodage. Corrigez-le avant de l’envoyer.');
        }
        $escape = static fn (string $value): string => htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        $messageHtml = nl2br($escape($message), false);
        ob_start();
        require dirname(__DIR__, 2).'/templates/emails/newsletter.php';
        $html = (string) ob_get_clean();
        $text = $message."\n\nVous recevez cet e-mail car vous êtes inscrit(e) à la newsletter SuurpriCase.\nPour vous désabonner : $unsubscribeUrl";

        $this->send($recipient, $subject, $text, $html);
    }

    public function send(string $recipient, string $subject, string $body, ?string $htmlBody = null): void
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
            throw new MailerException('Le serveur de messagerie n’est pas encore configuré. Vérifiez les paramètres MAILER dans .env.local.');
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
        $mail->isHTML($htmlBody !== null);
        $fromName = 'SuurpriCase';
        if (preg_match('/[A-Z0-9._%+-]+@[A-Z0-9.-]+\.[A-Z]{2,}/i', $from, $matches, PREG_OFFSET_CAPTURE)) {
            $from = $matches[0][0];
        }
        $mail->setFrom($from, $fromName);
        $mail->addAddress($recipient);
        $mail->Subject = $subject;
        $mail->Body = $htmlBody ?? $body;
        if ($htmlBody !== null) {
            $mail->AltBody = $body;
        }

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
