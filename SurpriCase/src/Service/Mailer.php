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

    public function sendCalendarInvitation(string $recipient, string $firstName, string $ownerName, string $calendarUrl, string $personalMessage = ''): void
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
            .$messageHtml
            .'<p style="text-align:center;margin:28px 0"><a href="'.$safeUrl.'" style="display:inline-block;padding:14px 24px;border-radius:9px;background:#9e3447;color:#fff;text-decoration:none;font-weight:700">Ouvrir mon calendrier</a></p>'
            .'<p style="font-size:14px;line-height:1.6;color:#61575a"><strong>Quelques astuces :</strong><br>• Ajoutez cette page à vos favoris pour la retrouver facilement.<br>• Sur iPhone, ouvrez le lien dans Safari, touchez <strong>Partager</strong>, puis <strong>Sur l’écran d’accueil</strong>.<br>• Sur Android, ouvrez le lien dans Chrome, touchez le menu <strong>⋮</strong>, puis <strong>Ajouter à l’écran d’accueil</strong> (ou <strong>Installer l’application</strong> si l’option apparaît).</p>'
            .'<p style="font-size:13px;line-height:1.6;color:#766b6e">Gardez ce lien privé : il permet d’accéder à votre calendrier.</p><p style="margin:24px 0 0;font-size:14px;color:#61575a">À bientôt,<br><strong>L’équipe SurpriCase</strong></p></td></tr></table></body></html>';
        $text = "Bonjour $firstName,\n\n$ownerName vous a préparé un calendrier de l’Avent SurpriCase, avec une surprise à découvrir au fil des jours.\n\n"
            .(trim($personalMessage) !== '' ? trim($personalMessage)."\n\n" : '')
            ."Ouvrir mon calendrier : $calendarUrl\n\nQuelques astuces :\n- Ajoutez cette page à vos favoris pour la retrouver facilement.\n- Sur iPhone : ouvrez le lien dans Safari, touchez Partager, puis Sur l’écran d’accueil.\n- Sur Android : ouvrez le lien dans Chrome, touchez le menu ⋮, puis Ajouter à l’écran d’accueil (ou Installer l’application si l’option apparaît).\n\nGardez ce lien privé : il permet d’accéder à votre calendrier.\n\nÀ bientôt,\nL’équipe SurpriCase";

        try {
            $this->send($recipient, 'Un calendrier SurpriCase vous attend !', $text, $html);
        } catch (PHPMailerException $exception) {
            error_log('PHPMailer invitation failure: '.$exception->getMessage());
            throw new MailerException('Le courriel n’a pas pu être envoyé. Vérifiez les paramètres SMTP et l’adresse du destinataire.');
        }
    }

    public function sendPaymentBetaInvitation(string $recipient, string $firstName, string $accountUrl): void
    {
        foreach ([$firstName, $accountUrl] as $value) {
            if (!mb_check_encoding($value, 'UTF-8') || str_contains($value, "\u{FFFD}")) {
                throw new MailerException('Le message d’invitation contient un problème d’encodage.');
            }
        }

        $escape = static fn (string $value): string => htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        $safeFirstName = $escape($firstName);
        $safeAccountUrl = $escape($accountUrl);
        $html = '<!doctype html><html lang="fr"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"></head>'
            .'<body style="margin:0;padding:32px 12px;background:#f7f2ef;font-family:Arial,Helvetica,sans-serif;color:#30282a"><table role="presentation" width="100%" cellspacing="0" cellpadding="0" style="max-width:620px;margin:0 auto;background:#fff;border:1px solid #eadfda;border-radius:16px;overflow:hidden">'
            .'<tr><td style="padding:22px 30px;background:#9e3447;color:#fff;font-size:22px;font-weight:700">SurpriCase · Programme bêta</td></tr><tr><td style="padding:30px">'
            .'<h1 style="margin:0 0 18px;font-size:25px;line-height:1.3;color:#30282a">Invitation au test des paiements</h1>'
            .'<p style="font-size:16px;line-height:1.65">Bonjour '.$safeFirstName.',</p>'
            .'<p style="font-size:16px;line-height:1.65">Vous avez été ajouté(e) au programme bêta de SurpriCase. Vous pouvez essayer le parcours de paiement avant son ouverture à tous les utilisateurs.</p>'
            .'<div style="margin:22px 0;padding:18px;border:1px solid #eadfda;border-radius:12px;background:#fbf8f6"><strong>Important : les paiements sont fictifs.</strong><br>Le site utilise Stripe en mode test. Aucun argent réel ne sera prélevé. N’utilisez pas les coordonnées d’une vraie carte bancaire.</div>'
            .'<h2 style="margin:24px 0 10px;font-size:18px;color:#30282a">Carte de test Stripe</h2>'
            .'<table role="presentation" cellspacing="0" cellpadding="7" style="font-size:15px"><tr><td><strong>Numéro</strong></td><td><code>4242 4242 4242 4242</code></td></tr><tr><td><strong>Expiration</strong></td><td>Une date future, par exemple <code>12/34</code></td></tr><tr><td><strong>CVC</strong></td><td>N’importe quels 3 chiffres</td></tr></table>'
            .'<p style="font-size:14px;line-height:1.6;color:#61575a">À la fin du programme bêta, les commandes de test et les calendriers associés seront remis en statut « paiement à régler ». Il n’y aura aucun prélèvement automatique. Vous pourrez régler une commande lorsque le paiement réel sera ouvert.</p>'
            .'<p style="text-align:center;margin:28px 0"><a href="'.$safeAccountUrl.'" style="display:inline-block;padding:14px 24px;border-radius:9px;background:#9e3447;color:#fff;text-decoration:none;font-weight:700">Accéder à mon compte</a></p>'
            .'<p style="margin:24px 0 0;font-size:14px;line-height:1.6;color:#61575a">Merci pour votre aide,<br><strong>L’équipe SurpriCase</strong></p></td></tr></table>'
            .'<p style="margin:18px auto 0;max-width:620px;text-align:center;font-size:12px;color:#8a7d80">E-mail automatique envoyé dans le cadre du programme bêta SurpriCase.</p></body></html>';
        $text = "Bonjour $firstName,\n\nVous avez été ajouté(e) au programme bêta de SurpriCase afin de tester le parcours de paiement avant son ouverture à tous.\n\nIMPORTANT : les paiements sont fictifs. Stripe est en mode test et aucun argent réel ne sera prélevé. N’utilisez pas les coordonnées d’une vraie carte bancaire.\n\nCarte de test Stripe :\nNuméro : 4242 4242 4242 4242\nExpiration : une date future, par exemple 12/34\nCVC : n’importe quels 3 chiffres\n\nÀ la fin du programme bêta, les commandes de test et les calendriers associés seront remis en statut « paiement à régler ». Aucun prélèvement automatique ne sera effectué. Vous pourrez régler une commande lorsque le paiement réel sera ouvert.\n\nAccéder à mon compte : $accountUrl\n\nMerci pour votre aide,\nL’équipe SurpriCase";

        $this->send($recipient, 'Invitation au programme bêta des paiements SurpriCase', $text, $html);
    }

    public function sendPaymentBetaDecision(string $recipient, string $firstName, string $acceptUrl, string $declineUrl): void
    {
        $escape = static fn (string $value): string => htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        $name = $escape($firstName !== '' ? $firstName : 'bonjour');
        $accept = $escape($acceptUrl);
        $decline = $escape($declineUrl);
        $html = '<!doctype html><html lang="fr"><meta charset="utf-8"><body style="margin:0;padding:28px 12px;background:#f7f2ef;font-family:Arial,sans-serif;color:#30282a"><table role="presentation" style="max-width:620px;margin:auto;background:#fff;border:1px solid #eadfda;border-radius:16px"><tr><td style="padding:22px 30px;background:#9e3447;color:white;font-size:22px;font-weight:bold">SurpriCase · Programme bêta</td></tr><tr><td style="padding:30px"><h1>Invitation à tester les paiements</h1><p>Bonjour '.$name.',</p><p>Nous vous proposons de participer au programme bêta des paiements SurpriCase. Votre participation ne commence que si vous acceptez ci-dessous.</p><div style="padding:16px;background:#fbf8f6;border:1px solid #eadfda;border-radius:10px"><strong>Les paiements sont entièrement fictifs.</strong> Stripe est en mode test : aucun argent réel ne sera prélevé. N’utilisez pas les coordonnées d’une vraie carte bancaire.</div><p style="margin:26px 0;text-align:center"><a href="'.$accept.'" style="display:inline-block;padding:14px 22px;background:#9e3447;border-radius:8px;color:#fff;text-decoration:none;font-weight:bold">Accepter l’invitation</a></p><p>Si vous refusez, cliquez sur le bouton ci-dessous. Vous ne devrez alors pas donner suite à ce courriel et aucun autre message de participation ne vous sera envoyé.</p><p style="text-align:center"><a href="'.$decline.'" style="color:#6b6264">Refuser l’invitation</a></p><p>Merci,<br><strong>L’équipe SurpriCase</strong></p></td></tr></table></body></html>';
        $text = "Bonjour $firstName,\n\nNous vous invitons à tester les paiements SurpriCase. Votre participation commence uniquement si vous acceptez.\n\nLes paiements sont fictifs : Stripe est en mode test et aucun argent réel ne sera prélevé. N’utilisez pas de vraie carte bancaire.\n\nAccepter : $acceptUrl\nRefuser : $declineUrl\n\nSi vous refusez, ne donnez pas suite à ce courriel et aucun autre message de participation ne vous sera envoyé.\n\nL’équipe SurpriCase";
        $this->send($recipient, 'Invitation au programme bêta SurpriCase', $text, $html);
    }

    public function sendPaymentBetaAccepted(string $recipient, string $firstName, string $questionnaireUrl, bool $proAccount): void
    {
        $escape = static fn (string $value): string => htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        $name = $escape($firstName !== '' ? $firstName : 'bonjour');
        $url = $escape($questionnaireUrl);
        $proTaskHtml = $proAccount ? '<li><strong>Compte Pro :</strong> testez une recharge de crédits IA depuis les outils IA d’une case Pro. Les crédits de test seront retirés à la fin de la bêta.</li>' : '';
        $proTaskText = $proAccount ? "3. Compte Pro : testez une recharge de crédits IA depuis les outils IA d’une case Pro. Les crédits de test seront retirés à la fin de la bêta.\n" : '';
        $cardHtml = '<div style="margin:20px 0;padding:16px 18px;background:#fff7f5;border:2px solid #9e3447;border-radius:12px"><strong style="color:#9e3447">Carte Stripe de test</strong><br>4242 4242 4242 4242<br>Expiration : n’importe quelle date future (ex. 12/34)<br>CVC : 3 chiffres quelconques<br><small>N’utilisez pas une vraie carte bancaire.</small></div>';
        $cardText = "\nCarte Stripe de test : 4242 4242 4242 4242\nExpiration : n’importe quelle date future (ex. 12/34)\nCVC : 3 chiffres quelconques\nN’utilisez pas une vraie carte bancaire.\n";
        $html = '<!doctype html><html lang="fr"><meta charset="utf-8"><body style="margin:0;padding:28px 12px;background:#f7f2ef;font-family:Arial,sans-serif;color:#30282a"><table role="presentation" style="max-width:620px;margin:auto;background:#fff;border:1px solid #eadfda;border-radius:16px"><tr><td style="padding:22px 30px;background:#9e3447;color:white;font-size:22px;font-weight:bold">SurpriCase · Tests bêta</td></tr><tr><td style="padding:30px"><h1 style="margin-top:0">Vos tests à effectuer</h1><p>Bonjour '.$name.', merci d’avoir accepté l’invitation. Les paiements sont fictifs : aucun argent réel ne sera prélevé.</p>'.$cardHtml.'<ol><li>Depuis votre compte, payez un calendrier déjà créé.</li><li>Créez un nouveau calendrier, puis payez-le immédiatement.</li>'.$proTaskHtml.'</ol><p>Merci de partager votre retour dans le <a href="'.$url.'" style="color:#9e3447;font-weight:bold">questionnaire bêta</a>.</p><p>Merci,<br><strong>L’équipe SurpriCase</strong></p></td></tr></table></body></html>';
        $text = "Bonjour $firstName, merci d’avoir accepté l’invitation. Les paiements sont fictifs : aucun argent réel ne sera prélevé.\n".$cardText."\n1. Depuis votre compte, payez un calendrier déjà créé.\n2. Créez un nouveau calendrier, puis payez-le immédiatement.\n".$proTaskText."\nQuestionnaire bêta : $questionnaireUrl\n\nL’équipe SurpriCase";

        $this->send($recipient, 'Vos tests bêta SurpriCase', $text, $html);
    }

    public function sendPaymentBetaThankYou(string $recipient, string $firstName, int $calendarCount, int $orderCount, int $creditPurchaseCount): void
    {
        $escape = static fn (string $value): string => htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        $name = $escape($firstName !== '' ? $firstName : 'bonjour');
        $creditLineHtml = $creditPurchaseCount > 0
            ? '<li>'.$creditPurchaseCount.' recharge(s) IA de test ont été annulées et les crédits achetés pendant la bêta ont été retirés.</li>'
            : '';
        $creditLineText = $creditPurchaseCount > 0
            ? "- $creditPurchaseCount recharge(s) IA de test ont été annulées et les crédits achetés pendant la bêta ont été retirés.\n"
            : '';
        $html = '<!doctype html><html lang="fr"><meta charset="utf-8"><body style="margin:0;padding:28px 12px;background:#f7f2ef;font-family:Arial,Helvetica,sans-serif;color:#30282a"><table role="presentation" width="100%" cellspacing="0" cellpadding="0" style="max-width:620px;margin:0 auto;background:#fff;border:1px solid #eadfda;border-radius:16px;overflow:hidden"><tr><td style="padding:22px 30px;background:#9e3447;color:#fff;font-size:22px;font-weight:700">SurpriCase</td></tr><tr><td style="padding:30px"><p style="margin:0 0 10px;color:#9e3447;font-size:12px;font-weight:700;letter-spacing:1.2px;text-transform:uppercase">Merci pour votre aide</p><h1 style="margin:0 0 18px;font-size:25px;line-height:1.3">Merci d’avoir participé à la bêta !</h1><p>Bonjour '.$name.',</p><p style="font-size:15px;line-height:1.65">Un grand merci d’avoir participé au programme bêta de SurpriCase et d’avoir pris le temps de tester les paiements. Vos retours nous aident à améliorer le site.</p><div style="margin:22px 0;padding:18px;background:#fff7f5;border:1px solid #eadfda;border-radius:12px"><p style="margin:0 0 8px">Pour vous remercier, voici votre code promotionnel :</p><p style="margin:0;color:#9e3447;font-size:28px;font-weight:700;letter-spacing:2px">MERCI25</p><p style="margin:8px 0 0">Il offre 20 % de réduction sur le montant total d’une commande, une seule fois par compte.</p></div><h2 style="font-size:18px">Actions effectuées sur votre compte</h2><ul style="padding-left:22px;line-height:1.7"><li>'.$orderCount.' commande(s) de test et les '.$calendarCount.' calendrier(s) associé(s) ont été remis en attente de paiement.</li>'.$creditLineHtml.'<li>Votre compte a été retiré du programme bêta. Aucun paiement test ne correspond à un prélèvement réel.</li></ul><p style="margin:24px 0 0;font-size:14px;line-height:1.6;color:#61575a">Encore merci pour votre aide !<br><strong>L’équipe SurpriCase</strong></p></td></tr></table><p style="margin:16px auto 0;max-width:620px;text-align:center;font-size:12px;color:#8a7d80">E-mail automatique de SurpriCase.</p></body></html>';
        $text = "Bonjour $firstName,\n\nUn grand merci d’avoir participé au programme bêta de SurpriCase et d’avoir pris le temps de tester les paiements. Vos retours nous aident à améliorer le site.\n\nPour vous remercier, voici votre code promotionnel : MERCI25. Il offre 20 % de réduction sur le montant total d’une commande, une seule fois par compte.\n\nActions effectuées sur votre compte :\n- $orderCount commande(s) de test et les $calendarCount calendrier(s) associé(s) ont été remis en attente de paiement.\n$creditLineText- Votre compte a été retiré du programme bêta. Aucun paiement test ne correspond à un prélèvement réel.\n\nEncore merci pour votre aide !\nL’équipe SurpriCase";
        $this->send($recipient, 'Merci pour votre participation à la bêta SurpriCase', $text, $html);
    }

    public function sendBetaReport(string $recipient, string $report, int $respondentCount): void
    {
        $safe = nl2br(htmlspecialchars($report, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'));
        $html = '<!doctype html><html lang="fr"><meta charset="utf-8"><body style="font-family:Arial,sans-serif;color:#30282a"><main style="max-width:720px;margin:24px auto;padding:28px;background:#fff;border:1px solid #eadfda;border-radius:14px"><h1 style="color:#9e3447">Rapport bêta SurpriCase</h1><p>Réponses reçues : '.$respondentCount.'</p><div style="line-height:1.65">'.$safe.'</div></main></body></html>';
        $this->send($recipient, 'Rapport des retours bêta SurpriCase', "Rapport des retours bêta ($respondentCount réponses)\n\n$report", $html);
    }

    public function sendAdminSupportRequest(string $recipient, string $firstName, string $adminName, string $reason, string $acceptUrl, string $declineUrl, string $requestedAt): void
    {
        $escape = fn (string $value): string => $this->escapeMail($value);
        $text = "Bonjour $firstName,\n\n$adminName vous demande l’autorisation d’accéder temporairement à votre compte SurpriCase.\n\nMotif : $reason\nDemandée le : $requestedAt\n\nPendant la session, l’administrateur pourra consulter les pages et données de votre compte et effectuer des actions comme vous. Les pages consultées et actions seront journalisées, sans enregistrer le contenu des champs saisis, les mots de passe, codes de connexion ni données de paiement.\n\nVous pourrez interrompre la session à tout moment. Si vous acceptez, l’autorisation expirera après 5 heures si vous acceptez entre 5 h et 22 h, ou après 12 heures si vous acceptez entre 22 h et 5 h. L’administrateur devra démarrer le contrôle avant cette échéance.\n\nAccepter : $acceptUrl\nRefuser : $declineUrl\n\nSi vous n’êtes pas à l’origine de cette demande, ignorez ce message.";
        $html = '<!doctype html><html lang="fr"><meta charset="utf-8"><body style="font-family:Arial,sans-serif;background:#f7f2ef;padding:24px;color:#30282a"><main style="max-width:620px;margin:auto;background:#fff;padding:28px;border-radius:14px"><h1 style="color:#9e3447">Demande d’accès temporaire à votre compte</h1><p>Bonjour '.$escape($firstName).',</p><p><strong>'.$escape($adminName).'</strong> vous demande l’autorisation d’accéder temporairement à votre compte SurpriCase.</p><div style="padding:16px;background:#fff8f8;border-radius:10px"><strong>Motif de la demande</strong><p style="white-space:pre-wrap">'.$escape($reason).'</p><small>Demandée le '.$escape($requestedAt).'</small></div><h2 style="font-size:18px">Ce que permet cet accès</h2><p>L’administrateur pourra consulter les pages et données de votre compte et effectuer des actions comme vous. Les pages consultées et actions seront journalisées. Le contenu des champs saisis, les mots de passe, codes de connexion et données de paiement ne seront pas enregistrés.</p><p>Vous pourrez interrompre le contrôle à tout moment. Après votre acceptation, l’autorisation expirera au bout de <strong>5 heures</strong> si vous acceptez entre 5 h et 22 h, ou de <strong>12 heures</strong> si vous acceptez entre 22 h et 5 h. L’administrateur devra démarrer le contrôle avant cette échéance.</p><p><a href="'.$escape($acceptUrl).'" style="display:inline-block;background:#9e3447;color:#fff;text-decoration:none;padding:12px 20px;border-radius:8px">Examiner la demande</a></p><p style="font-size:13px;color:#766b6e">Sur la page suivante, vous pourrez accepter ou refuser explicitement. Si vous n’êtes pas à l’origine de cette demande, ignorez ce message.</p></main></body></html>';
        $this->send($recipient, 'Demande de contrôle temporaire de votre compte SurpriCase', $text, $html);
    }

    public function sendAdminSupportAccepted(string $recipient, string $userName, string $userEmail, string $reason, string $expiresAt): void
    {
        $text = "$userName ($userEmail) a accepté votre demande de contrôle du compte.\n\nMotif : $reason\nL’autorisation expire le $expiresAt. Démarrez le contrôle depuis l’administration avant cette échéance.";
        $html = '<!doctype html><html lang="fr"><meta charset="utf-8"><body style="font-family:Arial,sans-serif;color:#30282a"><h1>Demande acceptée</h1><p>'.$this->escapeMail($userName).' ('.$this->escapeMail($userEmail).') a accepté votre demande.</p><p><strong>Motif :</strong> '.$this->escapeMail($reason).'</p><p>L’autorisation expire le <strong>'.$this->escapeMail($expiresAt).'</strong>. Démarrez le contrôle depuis l’administration avant cette échéance.</p></body></html>';
        $this->send($recipient, 'Demande de contrôle acceptée — SurpriCase', $text, $html);
    }

    public function sendAdminSupportDeclined(string $recipient, string $userName, string $userEmail, string $reason): void
    {
        $text = "$userName ($userEmail) a refusé la demande de contrôle de son compte. Aucun accès ne sera accordé.\nMotif initial : $reason";
        $html = '<!doctype html><html lang="fr"><meta charset="utf-8"><body style="font-family:Arial,sans-serif;color:#30282a"><h1>Demande refusée</h1><p>'.$this->escapeMail($userName).' ('.$this->escapeMail($userEmail).') a refusé la demande de contrôle. Aucun accès ne sera accordé.</p><p><strong>Motif initial :</strong> '.$this->escapeMail($reason).'</p></body></html>';
        $this->send($recipient, 'Demande de contrôle refusée — SurpriCase', $text, $html);
    }

    public function sendAdminSupportFinished(string $recipient, string $firstName, string $adminName, string $reason, string $startedAt, string $endedAt, string $duration, string $summary, bool $interrupted = false): void
    {
        $status = $interrupted ? 'Vous avez interrompu le contrôle' : 'Le contrôle est terminé';
        $text = "Bonjour $firstName,\n\n$status par $adminName.\nMotif : $reason\nDébut : $startedAt\nFin : $endedAt\nDurée : $duration\n\nRésumé des pages et actions (sans contenu des champs saisis) :\n$summary\n\nL’historique est disponible dans la rubrique « Mon compte ».";
        $html = '<!doctype html><html lang="fr"><meta charset="utf-8"><body style="font-family:Arial,sans-serif;background:#f7f2ef;padding:24px;color:#30282a"><main style="max-width:620px;margin:auto;background:#fff;padding:28px;border-radius:14px"><h1 style="color:#9e3447">'.$this->escapeMail($status).'</h1><p>Bonjour '.$this->escapeMail($firstName).',</p><p>Le contrôle demandé par '.$this->escapeMail($adminName).' est terminé.</p><p><strong>Motif :</strong> '.$this->escapeMail($reason).'<br><strong>Début :</strong> '.$this->escapeMail($startedAt).'<br><strong>Fin :</strong> '.$this->escapeMail($endedAt).'<br><strong>Durée :</strong> '.$this->escapeMail($duration).'</p><h2 style="font-size:18px">Résumé des pages et actions</h2><p style="white-space:pre-wrap">'.$this->escapeMail($summary).'</p><p style="font-size:13px;color:#766b6e">Le journal ne contient pas le contenu des champs saisis. Retrouvez l’historique dans « Mon compte ».</p></main></body></html>';
        $this->send($recipient, 'Fin du contrôle temporaire de votre compte SurpriCase', $text, $html);
    }

    public function sendAdminSupportInterrupted(string $recipient, string $userName, string $userEmail, string $interruptedAt): void
    {
        $text = "$userName ($userEmail) a interrompu le contrôle de son compte le $interruptedAt. L’accès administrateur a été révoqué.";
        $html = '<!doctype html><html lang="fr"><meta charset="utf-8"><body style="font-family:Arial,sans-serif;color:#30282a"><h1>Contrôle interrompu</h1><p>'.$this->escapeMail($userName).' ('.$this->escapeMail($userEmail).') a interrompu le contrôle le '.$this->escapeMail($interruptedAt).'.</p><p>L’accès administrateur a été révoqué.</p></body></html>';
        $this->send($recipient, 'Contrôle SurpriCase interrompu par l’utilisateur', $text, $html);
    }

    public function sendAdminSupportConsentWithdrawn(string $recipient, string $userName, string $userEmail, string $reason): void
    {
        $text = "$userName ($userEmail) a retiré son consentement avant le démarrage du contrôle. La demande n’est plus valable.\nMotif initial : $reason";
        $html = '<!doctype html><html lang="fr"><meta charset="utf-8"><body style="font-family:Arial,sans-serif;color:#30282a"><h1>Consentement retiré</h1><p>'.$this->escapeMail($userName).' ('.$this->escapeMail($userEmail).') a retiré son consentement avant le démarrage du contrôle. La demande n’est plus valable.</p><p><strong>Motif initial :</strong> '.$this->escapeMail($reason).'</p></body></html>';
        $this->send($recipient, 'Consentement au contrôle retiré — SurpriCase', $text, $html);
    }

    private function escapeMail(string $value): string
    {
        return htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }

    public function sendPaymentStatus(string $recipient, array $order, array $items, bool $succeeded, bool $testMode, string $paymentUrl, bool $complimentary = false): void
    {
        $escape = static fn (string $value): string => htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        $firstName = trim((string) ($order['buyer_first_name'] ?? ''));
        $safeFirstName = $escape($firstName !== '' ? $firstName : 'bonjour');
        $safeReference = $escape((string) ($order['order_reference'] ?? ''));
        $safePaymentUrl = $escape($paymentUrl);
        $amount = number_format(((int) ($order['total_cents'] ?? 0)) / 100, 2, ',', ' ');
        $title = $succeeded ? ($complimentary ? 'Commande validée' : 'Paiement confirmé') : 'Paiement non abouti';
        $subject = $succeeded ? ($complimentary ? 'Votre commande SurpriCase est validée' : 'Paiement confirmé · SurpriCase') : 'Votre paiement SurpriCase n’a pas abouti';
        $rows = '';
        $textRows = [];
        foreach ($items as $item) {
            $description = (string) ($item['description'] ?? 'Calendrier SurpriCase');
            $quantity = (int) ($item['quantity'] ?? 1);
            $lineTotal = number_format(((int) ($item['total_cents'] ?? 0)) / 100, 2, ',', ' ');
            $rows .= '<tr><td style="padding:8px 0;border-bottom:1px solid #eee">'.$escape($description).' × '.$quantity.'</td><td style="padding:8px 0;border-bottom:1px solid #eee;text-align:right">'.$lineTotal.'&nbsp;€</td></tr>';
            $textRows[] = '- '.$description.' × '.$quantity.' : '.$lineTotal.' €';
        }

        $discountCents = (int) ($order['discount_cents'] ?? 0);
        $promotionCode = trim((string) ($order['promotion_code'] ?? ''));
        $isOwnerComplimentary = $promotionCode === 'OWNER-COMPLIMENTARY';
        if ($discountCents > 0) {
            $discount = number_format($discountCents / 100, 2, ',', ' ');
            $label = $isOwnerComplimentary ? 'Commande prise en charge par SurpriCase' : ($promotionCode !== '' ? 'Code promotionnel '.$promotionCode : 'Réduction promotionnelle');
            $rows .= '<tr><td style="padding:8px 0;border-bottom:1px solid #eee">'.$escape($label).'</td><td style="padding:8px 0;border-bottom:1px solid #eee;text-align:right">−'.$discount.'&nbsp;€</td></tr>';
            $textRows[] = '- '.$label.' : −'.$discount.' €';
        }

        if ($succeeded) {
            $message = $complimentary
                ? 'Votre code promotionnel couvre le montant total de la commande. Aucun paiement Stripe n’a été nécessaire.'
                : ($testMode
                    ? 'Le paiement de test a été confirmé par Stripe. Aucun argent réel ne sera prélevé. En mode de paiement réel, votre facture sera envoyée par e-mail dans les 24 à 48 heures suivant la confirmation.'
                    : 'Votre paiement a été confirmé par Stripe. Votre facture sera envoyée par e-mail dans les 24 à 48 heures.');
            if ($complimentary && $isOwnerComplimentary) $message = "Cette commande a \u{00E9}t\u{00E9} prise en charge par SurpriCase. Aucun d\u{00E9}bit Stripe n'a \u{00E9}t\u{00E9} effectu\u{00E9}.";
            $confirmation = $complimentary ? 'Votre commande SurpriCase est validée.' : 'Votre paiement pour la commande '.$safeReference.' est confirmé.';
            $bodyText = "Bonjour $firstName,\n\n$confirmation\n\n".implode("\n", $textRows)."\nTotal : $amount €\n\n$message\n\nVous pouvez retrouver vos calendriers dans votre compte SurpriCase.\n\nÀ bientôt,\nL’équipe SurpriCase";
            $action = '<p style="text-align:center;margin:26px 0"><a href="'.$safePaymentUrl.'" style="display:inline-block;padding:13px 22px;border-radius:9px;background:#9e3447;color:#fff;text-decoration:none;font-weight:700">Accéder à mes calendriers</a></p>';
        } else {
            $message = 'Stripe n’a pas confirmé le paiement de cette tentative. Vous pouvez vérifier votre moyen de paiement puis réessayer depuis votre compte.';
            $bodyText = "Bonjour $firstName,\n\nLe paiement de la commande $safeReference n’a pas abouti. Aucun calendrier n’a été activé par cette tentative.\n\n$message\n\nRéessayer : $paymentUrl\n\nÀ bientôt,\nL’équipe SurpriCase";
            $action = '<p style="text-align:center;margin:26px 0"><a href="'.$safePaymentUrl.'" style="display:inline-block;padding:13px 22px;border-radius:9px;background:#9e3447;color:#fff;text-decoration:none;font-weight:700">Réessayer le paiement</a></p>';
        }

        $html = '<!doctype html><html lang="fr"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"></head><body style="margin:0;padding:28px 12px;background:#f7f2ef;font-family:Arial,Helvetica,sans-serif;color:#30282a"><table role="presentation" width="100%" cellspacing="0" cellpadding="0" style="max-width:620px;margin:0 auto;background:#fff;border:1px solid #eadfda;border-radius:16px;overflow:hidden"><tr><td style="padding:22px 30px;background:#9e3447;color:#fff;font-size:22px;font-weight:700">SurpriCase</td></tr><tr><td style="padding:30px"><p style="margin:0 0 10px;color:#9e3447;font-size:12px;font-weight:700;letter-spacing:1.2px;text-transform:uppercase">Commande '.$safeReference.'</p><h1 style="margin:0 0 18px;font-size:25px;line-height:1.3">'.$escape($title).'</h1><p>Bonjour '.$safeFirstName.',</p><p style="font-size:15px;line-height:1.65">'.$escape($message).'</p><table role="presentation" width="100%" cellspacing="0" cellpadding="0" style="margin-top:20px;font-size:14px">'.$rows.'<tr><td style="padding-top:12px"><strong>Total</strong></td><td style="padding-top:12px;text-align:right"><strong>'.$amount.'&nbsp;€</strong></td></tr></table>'.$action.'<p style="margin:24px 0 0;font-size:14px;line-height:1.6;color:#61575a">À bientôt,<br><strong>L’équipe SurpriCase</strong></p></td></tr></table><p style="margin:16px auto 0;max-width:620px;text-align:center;font-size:12px;color:#8a7d80">E-mail automatique de SurpriCase. Ne répondez pas à ce message.</p></body></html>';
        $this->send($recipient, $subject, $bodyText, $html);
    }

    public function sendRefundInitiated(string $recipient, string $firstName, string $orderReference, int $amountCents): void
    {
        $escape = static fn (string $value): string => htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        $amount = number_format($amountCents / 100, 2, ',', ' ');
        $displayDate = (new \DateTimeImmutable('now', new \DateTimeZone('Europe/Paris')))->format('d/m/Y');
        $safeName = $escape(trim($firstName) !== '' ? $firstName : 'bonjour');
        $safeReference = $escape($orderReference);
        $text = "Bonjour $safeName,\n\nVotre demande de remboursement concernant la commande $orderReference a été approuvée. Le remboursement de $amount € a été déclenché auprès de notre prestataire de paiement le $displayDate. Le délai d’apparition sur votre compte dépend ensuite de votre banque.\n\nÀ bientôt,\nL’équipe SurpriCase";
        $html = '<!doctype html><html lang="fr"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"></head><body style="margin:0;padding:32px 12px;background:#f7f2ef;font-family:Arial,Helvetica,sans-serif;color:#30282a"><main style="max-width:600px;margin:0 auto;background:#fff;border:1px solid #eadfda;border-radius:16px;overflow:hidden"><header style="padding:22px 30px;background:#9e3447;color:#fff;font-size:22px;font-weight:700">SurpriCase</header><section style="padding:30px"><h1 style="margin:0 0 18px;font-size:24px">Votre remboursement a été déclenché</h1><p>Bonjour '.$safeName.',</p><p>Votre demande concernant la commande <strong>'.$safeReference.'</strong> a été approuvée.</p><p>Le remboursement de <strong>'.$amount.'&nbsp;€</strong> a été transmis à notre prestataire de paiement le <strong>'.$escape($displayDate).'</strong>. Le délai d’apparition sur votre compte dépend de votre banque.</p><p style="margin:24px 0 0">À bientôt,<br><strong>L’équipe SurpriCase</strong></p></section></main></body></html>';
        $this->send($recipient, 'Votre remboursement SurpriCase a été déclenché', $text, $html);
    }

    public function sendLotteryDrawResult(string $recipient, string $firstName, int $ticketCount, bool $isWinner): void
    {
        $name = trim($firstName);
        $safeName = htmlspecialchars($name, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        $greetingText = $name !== '' ? 'Bonjour '.$name.',' : 'Bonjour,';
        $greetingHtml = $name !== '' ? '<p style="font-size:16px;line-height:1.6">Bonjour '.$safeName.',</p>' : '<p style="font-size:16px;line-height:1.6">Bonjour,</p>';
        $tickets = max(0, $ticketCount);
        if ($isWinner) {
            $contactPhone = trim($this->setting('LOTTERY_CONTACT_PHONE'));
            if ($contactPhone === '') {
                throw new \RuntimeException('LOTTERY_CONTACT_PHONE doit être configuré avant l’envoi du résultat gagnant.');
            }
            $contactInstruction = 'Appelez Matthieu au '.$contactPhone.' pour vous manifester. S’il ne répond pas, laissez un message vocal en indiquant l’adresse e-mail de votre compte.';
            $safeContactInstruction = htmlspecialchars($contactInstruction, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
            $subject = 'Vous avez gagné le tirage SurpriCase !';
            $text = $greetingText."\n\nLe tirage au sort de SurpriCase a eu lieu : vous avez gagné le remboursement d’un calendrier ! $contactInstruction Le remboursement sera organisé après échange avec vous ; il n’est pas déclenché automatiquement par cet e-mail.\n\nMerci d’avoir participé et bravo !\n\nL’équipe SurpriCase";
            $headline = 'Bravo, vous avez gagné !';
            $message = 'Le tirage au sort de SurpriCase vous a désigné(e) gagnant(e). Vous avez remporté le remboursement d’un calendrier.';
            $detail = $safeContactInstruction.' Le remboursement sera organisé après échange avec vous ; il n’est pas déclenché automatiquement par cet e-mail.';
        } else {
            $subject = 'Résultat du tirage au sort SurpriCase';
            $text = $greetingText."\n\nLe tirage au sort SurpriCase a eu lieu. Malgré vos $tickets ticket(s), vous n’avez malheureusement pas gagné cette fois-ci. Merci d’avoir participé — peut-être une prochaine fois !\n\nL’équipe SurpriCase";
            $headline = 'Le tirage a eu lieu';
            $message = 'Malgré vos <strong>'.$tickets.' ticket'.($tickets === 1 ? '' : 's').'</strong>, vous n’avez malheureusement pas gagné cette fois-ci.';
            $detail = 'Merci d’avoir participé. Peut-être une prochaine fois !';
        }

        $html = '<!doctype html><html lang="fr"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"></head>'
            .'<body style="margin:0;padding:32px 12px;background:#f7f2ef;font-family:Arial,Helvetica,sans-serif;color:#30282a">'
            .'<table role="presentation" width="100%" cellspacing="0" cellpadding="0" style="max-width:600px;margin:0 auto;background:#fff;border:1px solid #eadfda;border-radius:16px;overflow:hidden">'
            .'<tr><td style="padding:22px 30px;background:#9e3447;color:#fff;font-size:22px;font-weight:700">SurpriCase</td></tr>'
            .'<tr><td style="padding:30px"><h1 style="margin:0 0 18px;font-size:25px;line-height:1.3;color:#30282a">'.$headline.'</h1>'
            .$greetingHtml.'<p style="font-size:16px;line-height:1.6">'.$message.'</p>'
            .'<p style="padding:16px;border-radius:10px;background:#fff8f8;color:#61575a;line-height:1.6">'.$detail.'</p>'
            .'<p style="margin:24px 0 0;line-height:1.6">Merci d’avoir participé,<br><strong>L’équipe SurpriCase</strong></p></td></tr></table></body></html>';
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
