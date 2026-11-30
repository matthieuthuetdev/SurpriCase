<?php

namespace App\Service;

use PHPMailer\PHPMailer\Exception as PHPMailerException;
use PHPMailer\PHPMailer\PHPMailer;

final class Mailer
{
    public function sendLoginCode(string $recipient, string $code): void
    {
        $subject = 'Votre code de connexion SurpriCase';
        $text = "Bonjour,\n\nVoici votre code de connexion SurpriCase :\n\n$code\n\nCe code expire dans 10 minutes.\n\nNe partagez jamais ce code. L’équipe SurpriCase ne vous demandera jamais de le communiquer. Si vous n’êtes pas à l’origine de cette demande, vous pouvez ignorer ce message.\n\nÀ bientôt,\nL’équipe SurpriCase";
        $safeCode = htmlspecialchars($code, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        $html = '<!doctype html><html lang="fr"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"></head>'
            .'<body style="margin:0;padding:32px 12px;background:#f7f2ef;font-family:Arial,Helvetica,sans-serif;color:#30282a">'
            .'<table role="presentation" width="100%" cellspacing="0" cellpadding="0" style="max-width:560px;margin:0 auto;background:#fff;border:1px solid #eadfda;border-radius:16px;overflow:hidden">'
            .'<tr><td style="padding:24px 32px;background:#9e3447;color:#fff;font-size:22px;font-weight:700;letter-spacing:.2px">SurpriCase</td></tr>'
            .'<tr><td style="padding:32px"><p style="margin:0 0 12px;color:#9e3447;font-size:12px;font-weight:700;letter-spacing:1.5px;text-transform:uppercase">Connexion sécurisée</p>'
            .'<h1 style="margin:0 0 16px;font-size:25px;line-height:1.3;color:#30282a">Votre code de vérification</h1>'
            .'<p style="margin:0 0 24px;font-size:16px;line-height:1.6;color:#61575a">Saisissez ce code pour vous connecter à votre compte SurpriCase.</p>'
            .'<div style="padding:18px 12px;border:1px solid #f0dce0;border-radius:12px;background:#fff8f8;text-align:center;color:#9e3447;font-size:34px;font-weight:700;letter-spacing:9px">'.$safeCode.'</div>'
            .'<p style="margin:12px 0 24px;text-align:center;font-size:13px;color:#766b6e">Ce code expire dans <strong>10 minutes</strong>.</p>'
            .'<div style="padding:16px;border-radius:10px;background:#f7f2ef;font-size:14px;line-height:1.6;color:#51484b"><strong>Gardez ce code secret.</strong> Ne le partagez avec personne. L’équipe SurpriCase ne vous demandera jamais de le communiquer. Si vous n’avez pas demandé ce code, ignorez ce message.</div>'
            .'<p style="margin:24px 0 0;font-size:14px;line-height:1.6;color:#61575a">À bientôt,<br><strong>L’équipe SurpriCase</strong></p></td></tr>'
            .'</table><p style="margin:18px auto 0;max-width:560px;text-align:center;font-size:12px;color:#8a7d80">Cet e-mail a été envoyé automatiquement. Merci de ne pas y répondre.</p></body></html>';

        $this->send($recipient, $subject, $text, $html);
    }

    public function sendNewsletter(string $recipient, string $subject, string $message, string $unsubscribeUrl): void
    {
        if (!mb_check_encoding($subject, 'UTF-8') || !mb_check_encoding($message, 'UTF-8') || str_contains($subject, "\u{FFFD}") || str_contains($message, "\u{FFFD}")) {
            throw new MailerException('Le texte de la newsletter contient un problème d’encodage. Corrigez-le avant de l’envoyer.');
        }
        $escape = static fn (string $value): string => htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        $isHtml = preg_match('~</?(?:p|br|h[1-6]|ul|ol|li|strong|b|em|i|u|blockquote|hr)\b~i', $message) === 1;
        $messageHtml = $isHtml ? $this->sanitizeNewsletterHtml($message) : nl2br($escape($message), false);
        ob_start();
        require dirname(__DIR__, 2).'/templates/emails/newsletter.php';
        $html = (string) ob_get_clean();
        if ($isHtml) {
            $plainMessage = str_ireplace(['</p>', '</h1>', '</h2>', '</h3>', '</h4>', '</li>', '<br>', '<br/>', '<br />'], "\n", $messageHtml);
            $message = html_entity_decode(strip_tags($plainMessage), ENT_QUOTES | ENT_HTML5, 'UTF-8');
        }
        $text = $message."\n\nVous recevez cet e-mail car vous êtes inscrit(e) à la newsletter SurpriCase.\nPour vous désabonner : $unsubscribeUrl";

        $this->send($recipient, $subject, $text, $html);
    }

    private function sanitizeNewsletterHtml(string $html): string
    {
        $allowedTags = '<p><br><h1><h2><h3><h4><h5><h6><ul><ol><li><strong><b><em><i><u><blockquote><hr>';
        $clean = strip_tags($html, $allowedTags);
        $clean = preg_replace('~<(\/?)\s*(p|br|h[1-6]|ul|ol|li|strong|b|em|i|u|blockquote|hr)\b[^>]*>~i', '<$1$2>', $clean) ?? '';
        foreach ([
            'h2' => ' style="margin:26px 0 8px;font-size:20px;line-height:1.4;color:#30282a"',
            'h3' => ' style="margin:22px 0 8px;font-size:18px;line-height:1.4;color:#30282a"',
            'p' => ' style="margin:0 0 14px"',
        ] as $tag => $style) {
            $clean = str_ireplace('<'.$tag.'>', '<'.$tag.$style.'>', $clean);
        }

        return $clean;
    }

    public function sendCalendarInvitation(string $recipient, string $firstName, string $ownerName, string $calendarUrl, string $personalMessage = '', bool $isPaid = true): void
    {
        foreach ([$firstName, $ownerName, $calendarUrl, $personalMessage] as $value) {
            if (!mb_check_encoding($value, 'UTF-8') || str_contains($value, "\u{FFFD}")) {
                throw new MailerException('Le message contient un problème d’encodage. Corrigez-le avant de l’envoyer.');
            }
        }

        $escape = static fn (string $value): string => htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        $safeFirst = $escape($firstName);
        $safeOwner = $escape($ownerName);
        $safeUrl = $escape($calendarUrl);
        $messageHtml = trim($personalMessage) === '' ? '' : '<div style="margin:20px 0;padding:16px;border-radius:10px;background:#fff8f8;border:1px solid #f0dce0;white-space:pre-line">'.$escape(trim($personalMessage)).'</div>';
        $html = '<!doctype html><html lang="fr"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"></head>'
            .'<body style="margin:0;padding:32px 12px;background:#f7f2ef;font-family:Arial,Helvetica,sans-serif;color:#30282a"><table role="presentation" width="100%" cellspacing="0" cellpadding="0" style="max-width:600px;margin:0 auto;background:#fff;border:1px solid #eadfda;border-radius:16px;overflow:hidden">'
            .'<tr><td style="padding:22px 30px;background:#9e3447;color:#fff;font-size:22px;font-weight:700">SurpriCase</td></tr><tr><td style="padding:30px"><h1 style="margin:0 0 18px;font-size:25px;color:#30282a">Un calendrier vous attend !</h1>'
            .'<p style="font-size:16px;line-height:1.65">Bonjour '.$safeFirst.',</p><p style="font-size:16px;line-height:1.65">'.$safeOwner.' vous a préparé un calendrier de l’Avent SurpriCase, avec une surprise à découvrir au fil des jours.</p>'
            .(!$isPaid ? '<p style="padding:12px 14px;border-radius:8px;background:#fff5dd;color:#624b16;font-size:14px;line-height:1.6">Les 15 premières cases sont accessibles au fil des jours sans paiement. Les suivantes seront disponibles après l’activation du paiement et le règlement de la commande.</p>' : '').$messageHtml
            .'<p style="text-align:center;margin:28px 0"><a href="'.$safeUrl.'" style="display:inline-block;padding:14px 24px;border-radius:9px;background:#9e3447;color:#fff;text-decoration:none;font-weight:700">Ouvrir mon calendrier</a></p>'
            .'<p style="font-size:14px;line-height:1.6;color:#61575a"><strong>Quelques astuces :</strong><br>• Ajoutez cette page à vos favoris pour la retrouver facilement.<br>• Sur iPhone, ouvrez le lien dans Safari, touchez <strong>Partager</strong>, puis <strong>Sur l’écran d’accueil</strong>.<br>• Sur Android, ouvrez le lien dans Chrome, touchez le menu <strong>⋮</strong>, puis <strong>Ajouter à l’écran d’accueil</strong> (ou <strong>Installer l’application</strong> si l’option apparaît).</p>'
            .'<p style="font-size:13px;line-height:1.6;color:#766b6e">Gardez ce lien privé : il permet d’accéder à votre calendrier.</p><p style="margin:24px 0 0;font-size:14px;color:#61575a">À bientôt,<br><strong>L’équipe SurpriCase</strong></p></td></tr></table></body></html>';
        $text = "Bonjour $firstName,\n\n$ownerName vous a préparé un calendrier de l’Avent SurpriCase, avec une surprise à découvrir au fil des jours.\n\n"
            .(trim($personalMessage) !== '' ? trim($personalMessage)."\n\n" : '')
            .(!$isPaid ? "Les 15 premières cases sont accessibles au fil des jours sans paiement. Les suivantes seront disponibles après l’activation du paiement et le règlement de la commande.\n\n" : '')
            ."Ouvrir mon calendrier : $calendarUrl\n\nQuelques astuces :\n- Ajoutez cette page à vos favoris pour la retrouver facilement.\n- Sur iPhone : ouvrez le lien dans Safari, touchez Partager, puis Sur l’écran d’accueil.\n- Sur Android : ouvrez le lien dans Chrome, touchez le menu ⋮, puis Ajouter à l’écran d’accueil (ou Installer l’application si l’option apparaît).\n\nGardez ce lien privé : il permet d’accéder à votre calendrier.\n\nÀ bientôt,\nL’équipe SurpriCase";

        try {
            $this->send($recipient, 'Un calendrier SurpriCase vous attend !', $text, $html);
        } catch (PHPMailerException $exception) {
            error_log('PHPMailer invitation failure: '.$exception->getMessage());
            throw new MailerException('Le courriel n’a pas pu être envoyé. Vérifiez les paramètres SMTP et l’adresse du destinataire.');
        }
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
        $fromName = 'SurpriCase';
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
