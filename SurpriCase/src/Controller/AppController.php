<?php

namespace App\Controller;

use App\Service\Database;
use App\Service\Mailer;
use App\Service\MailerException;
use PDO;
use Symfony\Component\HttpFoundation\File\Exception\FileException;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

final class AppController
{
    private PDO $pdo;

    private const PLANS = [
        'leger' => ['name' => 'Léger', 'price' => 3.99, 'price_cents' => 399, 'text' => true, 'image' => false, 'ai' => false],
        'standard' => ['name' => 'Standard', 'price' => 4.99, 'price_cents' => 499, 'text' => true, 'image' => true, 'ai' => false],
        'pro' => ['name' => 'Pro', 'price' => 5.99, 'price_cents' => 599, 'text' => true, 'image' => true, 'ai' => false],
    ];

    public function __construct(Database $database, private Mailer $mailer, private string $projectDir)
    {
        $this->pdo = $database->pdo();
    }

    #[Route('/', name: 'home')]
    public function home(Request $request): Response
    {
        return $this->page($request, 'home');
    }

    #[Route('/comment-ca-marche', name: 'how_it_works', methods: ['GET'])]
    public function howItWorks(Request $request): Response
    {
        return $this->page($request, 'how_it_works', ['title' => 'Comment ça marche ?']);
    }

    #[Route('/inscription', name: 'register', methods: ['GET', 'POST'])]
    public function register(Request $request): Response
    {
        if (!$request->isMethod('POST')) {
            return $this->page($request, 'auth', ['mode' => 'register']);
        }

        $this->checkCsrf($request);
        $email = mb_strtolower(trim((string) $request->request->get('email')));
        $first = trim((string) $request->request->get('first_name'));
        $last = trim((string) $request->request->get('last_name'));
        if (!filter_var($email, FILTER_VALIDATE_EMAIL) || mb_strlen($email) > 254 || $first === '' || $last === '' || mb_strlen($first) > 120 || mb_strlen($last) > 120) {
            return $this->page($request, 'auth', ['mode' => 'register', 'error' => 'Indiquez un prénom et un nom de 120 caractères maximum, ainsi qu’une adresse e-mail valide.']);
        }
        if ($this->findUser($email)) {
            return $this->page($request, 'auth', ['mode' => 'login', 'error' => 'Un compte existe déjà avec cette adresse. Connectez-vous.']);
        }

        try {
            $this->issueCode($email, $first, $last, $request->request->getBoolean('newsletter_opt_in'), $request->getClientIp() ?? '');
        } catch (MailerException $exception) {
            return $this->page($request, 'auth', ['mode' => 'register', 'email' => $email, 'error' => $exception->getMessage()]);
        }

        return $this->page($request, 'auth', ['mode' => 'register', 'email' => $email, 'sent' => true, 'notice' => 'Code envoyé.']);
    }

    #[Route('/connexion', name: 'login', methods: ['GET', 'POST'])]
    public function login(Request $request): Response
    {
        if (!$request->isMethod('POST')) {
            return $this->page($request, 'auth', ['mode' => 'login']);
        }

        $this->checkCsrf($request);
        $email = mb_strtolower(trim((string) $request->request->get('email')));
        $code = trim((string) $request->request->get('code'));
        if ($code !== '') {
            $statement = $this->pdo->prepare('SELECT * FROM login_codes WHERE email = ?');
            $statement->execute([$email]);
            $pending = $statement->fetch();
            if (!$pending || (int) $pending['expires_at'] < time()) {
                return $this->page($request, 'auth', ['mode' => 'login', 'email' => $email, 'sent' => true, 'error' => 'Code invalide ou expiré. Demandez-en un nouveau.']);
            }
            if (!preg_match('/^\d{6}$/', $code) || !password_verify($code, $pending['code_hash'])) {
                $this->pdo->prepare('UPDATE login_codes SET failed_attempts = failed_attempts + 1 WHERE email = ? AND failed_attempts < 5')->execute([$email]);
                $attempts = $this->pdo->prepare('SELECT failed_attempts FROM login_codes WHERE email = ?');
                $attempts->execute([$email]);
                if ((int) $attempts->fetchColumn() >= 5) {
                    $this->pdo->prepare('DELETE FROM login_codes WHERE email = ?')->execute([$email]);
                }
                return $this->page($request, 'auth', ['mode' => 'login', 'email' => $email, 'sent' => true, 'error' => 'Code invalide ou expiré. Demandez-en un nouveau.']);
            }

            $user = $this->findUser($email);
            if (!$user) {
                $this->pdo->prepare('INSERT INTO users (first_name, last_name, email) VALUES (?, ?, ?)')->execute([$pending['first_name'], $pending['last_name'], $email]);
                $user = ['id' => (int) $this->pdo->lastInsertId()];
            }

            $this->pdo->prepare('UPDATE newsletter_subscribers SET user_id = ? WHERE email = ?')->execute([$user['id'], $email]);
            if (!empty($pending['newsletter_opt_in'])) {
                $this->subscribeNewsletter($email, (int) $user['id'], 'registration');
            }

            $this->pdo->prepare('DELETE FROM login_codes WHERE email = ?')->execute([$email]);
            $request->getSession()->migrate(true);
            $request->getSession()->set('user_id', (int) $user['id']);

            return $this->redirect('/tableau-de-bord', $request);
        }

        if (filter_var($email, FILTER_VALIDATE_EMAIL) && $this->findUser($email)) {
            try {
                $this->issueCode($email, '', '', false, $request->getClientIp() ?? '');
            } catch (MailerException $exception) {
                return $this->page($request, 'auth', ['mode' => 'login', 'email' => $email, 'error' => $exception->getMessage()]);
            }
        }

        return $this->page($request, 'auth', ['mode' => 'login', 'email' => $email, 'sent' => true, 'notice' => 'Si un compte existe, un code a été envoyé.']);
    }

    #[Route('/deconnexion', name: 'logout', methods: ['POST'])]
    public function logout(Request $request): Response
    {
        $this->checkCsrf($request);
        $request->getSession()->invalidate();

        return $this->redirect('/', $request);
    }

    #[Route('/tableau-de-bord', name: 'dashboard')]
    public function dashboard(Request $request): Response
    {
        $user = $this->requireUser($request);
        if ($user instanceof Response) {
            return $user;
        }

        $statement = $this->pdo->prepare('SELECT * FROM calendars WHERE user_id = ? ORDER BY id DESC');
        $statement->execute([$user['id']]);
        $calendars = $statement->fetchAll();
        foreach ($calendars as &$calendar) {
            $calendar['share_link'] = $request->getSchemeAndHttpHost().rtrim($request->getBasePath(), '/').'/cadeau/'.$calendar['token'];
        }
        unset($calendar);

        $statement = $this->pdo->prepare("SELECT o.*, (SELECT COUNT(*) FROM order_items oi WHERE oi.order_id = o.id) AS item_count FROM orders o WHERE o.user_id = ? AND o.payment_status <> 'paid' AND o.status NOT IN ('cancelled', 'refunded') ORDER BY o.created_at DESC");
        $statement->execute([$user['id']]);
        $unpaidOrders = $statement->fetchAll();

        return $this->page($request, 'dashboard', ['user' => $user, 'calendars' => $calendars, 'unpaidOrders' => $unpaidOrders]);
    }

    #[Route('/mon-compte', name: 'account', methods: ['GET'])]
    public function account(Request $request): Response
    {
        $user = $this->requireUser($request);
        if ($user instanceof Response) return $user;

        $statement = $this->pdo->prepare("SELECT o.*, (SELECT COUNT(*) FROM order_items oi WHERE oi.order_id = o.id) AS item_count FROM orders o WHERE o.user_id = ? AND o.status NOT IN ('cancelled', 'refunded') ORDER BY o.created_at DESC");
        $statement->execute([$user['id']]);
        $orders = $statement->fetchAll();
        $statement = $this->pdo->prepare('SELECT COUNT(*) FROM calendars WHERE user_id = ?');
        $statement->execute([$user['id']]);
        $calendarCount = (int) $statement->fetchColumn();
        $statement = $this->pdo->prepare('SELECT is_active FROM newsletter_subscribers WHERE email = ?');
        $statement->execute([$user['email']]);
        $newsletterSubscribed = (bool) $statement->fetchColumn();

        return $this->page($request, 'account', [
            'user' => $user,
            'orders' => $orders,
            'calendarCount' => $calendarCount,
            'newsletterSubscribed' => $newsletterSubscribed,
            'isNewsletterAdmin' => $this->isNewsletterAdmin($user),
        ]);
    }

    #[Route('/mon-compte/newsletter', name: 'account_newsletter', methods: ['POST'])]
    public function accountNewsletter(Request $request): Response
    {
        $user = $this->requireUser($request);
        if ($user instanceof Response) return $user;
        $this->checkCsrf($request);

        if ($request->request->getBoolean('subscribe')) {
            $this->subscribeNewsletter((string) $user['email'], (int) $user['id'], 'account');
            return $this->redirect('/mon-compte?newsletter=subscribe', $request);
        }

        $this->pdo->prepare('UPDATE newsletter_subscribers SET is_active = 0, unsubscribed_at = CURRENT_TIMESTAMP WHERE email = ? AND user_id = ?')
            ->execute([$user['email'], $user['id']]);

        return $this->redirect('/mon-compte?newsletter=unsubscribe', $request);
    }

    #[Route('/administration/newsletter', name: 'newsletter_admin', methods: ['GET', 'POST'])]
    public function newsletterAdmin(Request $request): Response
    {
        $user = $this->requireUser($request);
        if ($user instanceof Response) return $user;
        if (!$this->isNewsletterAdmin($user)) return new Response('Page introuvable.', 404);

        $notice = null;
        $error = null;
        $draftSubject = '';
        $draftMessage = '';
        if ($request->query->get('result') === 'draft') $notice = 'Brouillon enregistré dans la base de données.';
        if ($request->query->get('result') === 'empty') $notice = 'Newsletter enregistrée. Aucun abonné actif ne la recevra pour le moment.';
        if ($request->query->has('sent')) $notice = sprintf('Envoi terminé : %d courriel(s) envoyé(s), %d échec(s).', (int) $request->query->get('sent'), (int) $request->query->get('failed', 0));
        if ($request->isMethod('POST')) {
            $this->checkCsrf($request);
            $subject = trim((string) $request->request->get('subject'));
            $message = trim((string) $request->request->get('message'));
            $draftSubject = $subject;
            $draftMessage = $message;
            $action = (string) $request->request->get('action', 'draft');
            if ($subject === '' || mb_strlen($subject) > 200 || $message === '') {
                $error = 'Saisissez un objet (200 caractères maximum) et le contenu de la newsletter.';
            } elseif (!in_array($action, ['draft', 'send'], true)) {
                $error = 'Action inconnue.';
            } else {
                $recipients = $action === 'send'
                    ? $this->pdo->query('SELECT email, unsubscribe_token FROM newsletter_subscribers WHERE is_active = 1 ORDER BY id')->fetchAll()
                    : [];
                $status = $action === 'send' ? ($recipients ? 'sending' : 'sent') : 'draft';
                $campaignId = 0;
                if ($action === 'send') {
                    $draftLookup = $this->pdo->prepare("SELECT id FROM newsletter_campaigns WHERE status = 'draft' AND subject = ? AND body = ? ORDER BY id DESC LIMIT 1");
                    $draftLookup->execute([$subject, $message]);
                    $campaignId = (int) ($draftLookup->fetchColumn() ?: 0);
                }
                if ($campaignId > 0) {
                    $this->pdo->prepare('UPDATE newsletter_campaigns SET status = ?, recipient_count = ?, created_by = ?, sent_at = ? WHERE id = ?')
                        ->execute([$status, count($recipients), $user['id'], $action === 'send' && !$recipients ? date('Y-m-d H:i:s') : null, $campaignId]);
                } else {
                    $this->pdo->prepare('INSERT INTO newsletter_campaigns (subject, body, status, recipient_count, created_by, sent_at) VALUES (?, ?, ?, ?, ?, ?)')
                        ->execute([$subject, $message, $status, count($recipients), $user['id'], $action === 'send' && !$recipients ? date('Y-m-d H:i:s') : null]);
                    $campaignId = (int) $this->pdo->lastInsertId();
                }

                if ($action === 'draft') {
                    return $this->redirect('/administration/newsletter?result=draft', $request);
                    $notice = 'Brouillon enregistré. Il est conservé dans l’historique des newsletters.';
                } elseif (!$recipients) {
                    return $this->redirect('/administration/newsletter?result=empty', $request);
                    $notice = 'Newsletter enregistrée. Aucun abonné actif ne la recevra pour le moment.';
                } else {
                    $sentCount = 0;
                    $failedCount = 0;
                    $baseUrl = $request->getSchemeAndHttpHost().rtrim($request->getBasePath(), '/');
                    $insertDelivery = $this->pdo->prepare('INSERT INTO newsletter_campaign_deliveries (campaign_id, recipient_email, status) VALUES (?, ?, \'queued\')');
                    $updateDelivery = $this->pdo->prepare('UPDATE newsletter_campaign_deliveries SET status = ?, error_message = ?, sent_at = ? WHERE campaign_id = ? AND recipient_email = ?');
                    foreach ($recipients as $recipient) {
                        $insertDelivery->execute([$campaignId, $recipient['email']]);
                        $unsubscribeUrl = $baseUrl.'/newsletter/desabonnement/'.$recipient['unsubscribe_token'];
                        try {
                            $this->mailer->sendNewsletter($recipient['email'], $subject, $message, $unsubscribeUrl);
                            ++$sentCount;
                            $updateDelivery->execute(['sent', null, date('Y-m-d H:i:s'), $campaignId, $recipient['email']]);
                        } catch (MailerException $exception) {
                            ++$failedCount;
                            $updateDelivery->execute(['failed', mb_substr($exception->getMessage(), 0, 500), null, $campaignId, $recipient['email']]);
                        }
                    }
                    $finalStatus = $failedCount === 0 ? 'sent' : ($sentCount === 0 ? 'failed' : 'partial');
                    $this->pdo->prepare('UPDATE newsletter_campaigns SET status = ?, sent_count = ?, failed_count = ?, sent_at = CURRENT_TIMESTAMP WHERE id = ?')
                        ->execute([$finalStatus, $sentCount, $failedCount, $campaignId]);
                    return $this->redirect('/administration/newsletter?sent='.$sentCount.'&failed='.$failedCount, $request);
                    $notice = sprintf('Envoi terminé : %d courriel(s) envoyé(s), %d échec(s).', $sentCount, $failedCount);
                }
            }
        }

        $stats = [
            'calendar_count' => (int) $this->pdo->query('SELECT COUNT(*) FROM calendars')->fetchColumn(),
            'paid_calendar_count' => (int) $this->pdo->query("SELECT COUNT(*) FROM calendars c JOIN order_items oi ON oi.id = c.order_item_id JOIN orders o ON o.id = oi.order_id WHERE o.payment_status = 'paid'")->fetchColumn(),
            'paid_order_count' => (int) $this->pdo->query("SELECT COUNT(*) FROM orders WHERE payment_status = 'paid'")->fetchColumn(),
            'pending_order_count' => (int) $this->pdo->query("SELECT COUNT(*) FROM orders WHERE payment_status <> 'paid' AND status NOT IN ('cancelled','refunded')")->fetchColumn(),
            'paid_revenue_cents' => (int) $this->pdo->query("SELECT COALESCE(SUM(total_cents),0) FROM orders WHERE payment_status = 'paid'")->fetchColumn(),
            'active_subscriber_count' => (int) $this->pdo->query('SELECT COUNT(*) FROM newsletter_subscribers WHERE is_active = 1')->fetchColumn(),
        ];
        $planStats = $this->pdo->query("SELECT c.plan, COUNT(*) AS calendar_count FROM calendars c JOIN order_items oi ON oi.id = c.order_item_id JOIN orders o ON o.id = oi.order_id WHERE o.payment_status = 'paid' GROUP BY c.plan ORDER BY c.plan")->fetchAll();
        $campaigns = $this->pdo->query('SELECT id, subject, status, recipient_count, sent_count, failed_count, created_at, sent_at FROM newsletter_campaigns ORDER BY id DESC LIMIT 30')->fetchAll();
        if (!$request->isMethod('POST') && $draftSubject === '') {
            $latestDraft = $this->pdo->query("SELECT subject, body FROM newsletter_campaigns WHERE status = 'draft' ORDER BY id DESC LIMIT 1")->fetch();
            if ($latestDraft) {
                $draftSubject = $latestDraft['subject'];
                $draftMessage = $latestDraft['body'];
            }
        }

        return $this->page($request, 'newsletter_admin', [
            'user' => $user,
            'notice' => $notice,
            'error' => $error,
            'stats' => $stats,
            'planStats' => $planStats,
            'campaigns' => $campaigns,
            'draftSubject' => $draftSubject,
            'draftMessage' => $draftMessage,
        ]);
    }

    #[Route('/commandes/{orderId}/paiement', name: 'order_payment', requirements: ['orderId' => '\\d+'], methods: ['GET'])]
    public function orderPayment(int $orderId, Request $request): Response
    {
        $user = $this->requireUser($request);
        if ($user instanceof Response) {
            return $user;
        }

        $statement = $this->pdo->prepare("SELECT * FROM orders WHERE id = ? AND user_id = ? AND payment_status <> 'paid' AND status NOT IN ('cancelled', 'refunded')");
        $statement->execute([$orderId, $user['id']]);
        $order = $statement->fetch();
        if (!$order) {
            return new Response('Commande introuvable.', 404);
        }
        $statement = $this->pdo->prepare('SELECT product_code, description, quantity, unit_price_cents, total_cents FROM order_items WHERE order_id = ? ORDER BY id');
        $statement->execute([$orderId]);

        return $this->page($request, 'payment_unavailable', ['user' => $user, 'order' => $order, 'items' => $statement->fetchAll()]);
    }

    #[Route('/tableau-de-bord/calendrier/{calendarId}', name: 'calendar_dashboard', requirements: ['calendarId' => '\\d+'])]
    public function calendarDashboard(int $calendarId, Request $request): Response
    {
        $user = $this->requireUser($request);
        if ($user instanceof Response) {
            return $user;
        }

        $calendar = $this->ownedCalendar($calendarId, (int) $user['id']);
        if (!$calendar) {
            return new Response('Calendrier introuvable.', 404);
        }
        $statement = $this->pdo->prepare('SELECT * FROM days WHERE calendar_id = ? ORDER BY day_number');
        $statement->execute([$calendarId]);
        $days = $statement->fetchAll();
        $calendar['share_link'] = $request->getSchemeAndHttpHost().rtrim($request->getBasePath(), '/').'/cadeau/'.$calendar['token'];

        return $this->page($request, 'calendar_dashboard', ['user' => $user, 'calendar' => $calendar, 'days' => $days]);
    }

    #[Route('/tableau-de-bord/calendrier/{calendarId}/jour/{day}', name: 'edit_day', requirements: ['calendarId' => '\\d+', 'day' => '\\d+'], methods: ['GET', 'POST'])]
    public function editDay(int $calendarId, int $day, Request $request): Response
    {
        $user = $this->requireUser($request);
        if ($user instanceof Response) {
            return $user;
        }
        if ($day < 1 || $day > 25) {
            return new Response('Case introuvable.', 404);
        }

        $calendar = $this->ownedCalendar($calendarId, (int) $user['id']);
        if (!$calendar) {
            return new Response('Calendrier introuvable.', 404);
        }
        $statement = $this->pdo->prepare('SELECT * FROM days WHERE calendar_id = ? AND day_number = ?');
        $statement->execute([$calendarId, $day]);
        $entry = $statement->fetch();
        if (!$entry) {
            return new Response('Case introuvable.', 404);
        }

        if ($request->isMethod('POST')) {
            $this->checkCsrf($request);
            $message = trim((string) $request->request->get('message'));
            if (mb_strlen($message) > 1500) {
                $entry['message'] = $message;
                return $this->page($request, 'edit_day', ['calendar' => $calendar, 'day' => $day, 'entry' => $entry, 'error' => 'Le message ne peut pas dépasser 1 500 caractères.']);
            }
            $path = $entry['image_path'];
            /** @var UploadedFile|null $image */
            $image = $request->files->get('image');
            if ($image !== null && $image->getError() !== UPLOAD_ERR_NO_FILE) {
                $entry['message'] = $message;
                if (!$image->isValid()) {
                    $uploadError = match ($image->getError()) {
                        UPLOAD_ERR_INI_SIZE, UPLOAD_ERR_FORM_SIZE => 'Le fichier dépasse la limite autorisée par le serveur. Choisissez une image plus petite.',
                        UPLOAD_ERR_PARTIAL => 'Le transfert de l’image a été interrompu. Réessayez.',
                        UPLOAD_ERR_NO_TMP_DIR => 'Le serveur ne dispose pas de dossier temporaire pour recevoir l’image.',
                        UPLOAD_ERR_CANT_WRITE => 'Le serveur n’a pas pu enregistrer l’image reçue.',
                        UPLOAD_ERR_EXTENSION => 'Le serveur a bloqué le transfert de cette image.',
                        default => 'Le transfert de l’image a échoué. Réessayez avec un autre fichier.',
                    };

                    return $this->page($request, 'edit_day', ['calendar' => $calendar, 'day' => $day, 'entry' => $entry, 'error' => $uploadError]);
                }
                if ($calendar['plan'] === 'leger') {
                    return $this->page($request, 'edit_day', ['calendar' => $calendar, 'day' => $day, 'entry' => $entry, 'error' => 'La formule Léger ne comprend pas les images. Choisissez Standard ou Pro.']);
                }
                $mimeType = $this->detectImageMimeType($image->getPathname());
                if ($image->getSize() > 5 * 1024 * 1024 || !in_array($mimeType, ['image/jpeg', 'image/png', 'image/webp'], true)) {
                    return $this->page($request, 'edit_day', ['calendar' => $calendar, 'day' => $day, 'entry' => $entry, 'error' => 'Image JPEG, PNG ou WebP de 5 Mo maximum.']);
                }
                $uploadDirectory = $this->projectDir.'/public/uploads';
                if (!is_dir($uploadDirectory) && !@mkdir($uploadDirectory, 0775, true) && !is_dir($uploadDirectory)) {
                    return $this->page($request, 'edit_day', ['calendar' => $calendar, 'day' => $day, 'entry' => $entry, 'error' => 'Le dossier de stockage des images ne peut pas être créé. Vérifiez les droits du dossier public.']);
                }
                if (!is_writable($uploadDirectory)) {
                    return $this->page($request, 'edit_day', ['calendar' => $calendar, 'day' => $day, 'entry' => $entry, 'error' => 'Le dossier public/uploads n’est pas accessible en écriture.']);
                }
                $extension = match ($mimeType) {
                    'image/jpeg' => 'jpg',
                    'image/png' => 'png',
                    'image/webp' => 'webp',
                };
                $name = bin2hex(random_bytes(16)).'.'.$extension;
                try {
                    $image->move($uploadDirectory, $name);
                } catch (FileException) {
                    return $this->page($request, 'edit_day', ['calendar' => $calendar, 'day' => $day, 'entry' => $entry, 'error' => 'Le serveur n’a pas pu enregistrer l’image. Vérifiez les droits de public/uploads puis réessayez.']);
                }
                $path = '/uploads/'.$name;
            }

            $this->pdo->prepare('UPDATE days SET message = ?, image_path = ? WHERE calendar_id = ? AND day_number = ?')->execute([$message, $path, $calendarId, $day]);

            return $this->redirect('/tableau-de-bord/calendrier/'.$calendarId, $request);
        }

        return $this->page($request, 'edit_day', ['calendar' => $calendar, 'day' => $day, 'entry' => $entry]);
    }

    #[Route('/tableau-de-bord/jour/{day}', name: 'legacy_edit_day', requirements: ['day' => '\\d+'], methods: ['GET'])]
    public function legacyEditDay(int $day, Request $request): Response
    {
        $user = $this->requireUser($request);
        if ($user instanceof Response) {
            return $user;
        }
        if ($day < 1 || $day > 25) {
            return new Response('Case introuvable.', 404);
        }

        $statement = $this->pdo->prepare('SELECT id FROM calendars WHERE user_id = ? ORDER BY id DESC LIMIT 1');
        $statement->execute([$user['id']]);
        $calendarId = $statement->fetchColumn();
        if (!$calendarId) {
            return $this->redirect('/tableau-de-bord', $request);
        }

        return $this->redirect('/tableau-de-bord/calendrier/'.(int) $calendarId.'/jour/'.$day, $request);
    }

    #[Route('/tableau-de-bord/calendrier/{calendarId}/destinataire', name: 'recipient_settings', requirements: ['calendarId' => '\\d+'], methods: ['POST'])]
    public function recipientSettings(int $calendarId, Request $request): Response
    {
        $user = $this->requireUser($request);
        if ($user instanceof Response) {
            return $user;
        }
        $this->checkCsrf($request);
        $calendar = $this->ownedCalendar($calendarId, (int) $user['id']);
        if (!$calendar) {
            return new Response('Calendrier introuvable.', 404);
        }

        $first = trim((string) $request->request->get('recipient_first_name'));
        $last = trim((string) $request->request->get('recipient_last_name'));
        $email = mb_strtolower(trim((string) $request->request->get('recipient_email')));
        if ($first === '' || $last === '' || !filter_var($email, FILTER_VALIDATE_EMAIL)) {
            return $this->redirect('/tableau-de-bord/calendrier/'.$calendarId.'?message='.rawurlencode('Vérifiez le nom, le prénom et l’adresse e-mail.'), $request);
        }

        $this->pdo->prepare('UPDATE calendars SET recipient_first_name = ?, recipient_last_name = ?, recipient_email = ?, daily_reminder = ? WHERE id = ? AND user_id = ?')
            ->execute([$first, $last, $email, $request->request->getBoolean('daily_reminder') ? 1 : 0, $calendarId, $user['id']]);

        return $this->redirect('/tableau-de-bord/calendrier/'.$calendarId, $request);
    }

    #[Route('/tableau-de-bord/calendrier/{calendarId}/cadeau-25', name: 'calendar_gift_25', requirements: ['calendarId' => '\\d+'], methods: ['POST'])]
    public function calendarGift25(int $calendarId, Request $request): Response
    {
        $user = $this->requireUser($request);
        if ($user instanceof Response) return $user;
        $this->checkCsrf($request);
        if (!$this->ownedCalendar($calendarId, (int) $user['id'])) return new Response('Calendrier introuvable.', 404);
        $enabled = $request->request->getBoolean('include_day25') ? 1 : 0;
        $this->pdo->prepare('UPDATE calendars SET include_day25 = ? WHERE id = ? AND user_id = ?')->execute([$enabled, $calendarId, $user['id']]);
        return $this->redirect('/tableau-de-bord/calendrier/'.$calendarId, $request);
    }

    #[Route('/cadeau/{token}', name: 'recipient', requirements: ['token' => '[a-f0-9]{48}'], methods: ['GET', 'POST'])]
    public function recipient(string $token, Request $request): Response
    {
        $statement = $this->pdo->prepare('SELECT c.*, u.first_name AS owner_first, o.payment_status AS order_payment_status FROM calendars c JOIN users u ON u.id = c.user_id LEFT JOIN order_items oi ON oi.id = c.order_item_id LEFT JOIN orders o ON o.id = oi.order_id WHERE c.token = ?');
        $statement->execute([$token]);
        $calendar = $statement->fetch();
        if (!$calendar) {
            return new Response('Ce calendrier est introuvable.', 404);
        }

        $sessionUserId = $request->getSession()->get('user_id');
        $isCreator = $sessionUserId && (int) $sessionUserId === (int) $calendar['user_id'];
        $paymentPending = $calendar['order_item_id'] !== null && $calendar['order_payment_status'] !== 'paid';
        if ($paymentPending && !$isCreator) {
            $response = $this->page($request, 'calendar_unpaid_preview');
            $response->setStatusCode(403);
            return $response;
        }

        $actualDay = $this->currentAdventDay();
        $displayDay = $actualDay;
        $countOpens = $actualDay !== null;
        $daysUntilAvailable = [];
        for ($targetDay = 1; $targetDay <= 25; ++$targetDay) {
            $daysUntilAvailable[$targetDay] = $this->daysUntilAdventDay($targetDay, $displayDay);
        }
        if ($request->isMethod('POST')) {
            $this->checkCsrf($request);
            $day = filter_var($request->request->get('day'), FILTER_VALIDATE_INT);
            $statement = $this->pdo->prepare('SELECT * FROM days WHERE calendar_id = ? AND day_number = ?');
            $statement->execute([$calendar['id'], $day]);
            $entry = $statement->fetch();
            if (!$day || !$entry || ($entry['message'] === '' && $entry['image_path'] === '')) {
                return new Response('Cette case est vide.', 400);
            }
            if ($day === 25 && empty($calendar['include_day25'])) {
                return new Response('Le cadeau du 25 décembre n’est pas activé.', 403);
            }
            if ($displayDay !== null && (int) $day > $displayDay) {
                return new Response('Cette case n’est pas encore disponible.', 403);
            }
            if ($countOpens) {
                $opened = $this->pdo->prepare('INSERT IGNORE INTO opened_days (calendar_id, day_number) VALUES (?, ?)');
                $opened->execute([$calendar['id'], $day]);
                if (!$opened->rowCount()) {
                    return new Response('Cette case a déjà été ouverte.', 409);
                }
            }

            return $this->page($request, 'recipient', [
                'calendar' => $calendar,
                'days' => $this->recipientDays((int) $calendar['id'], $countOpens),
                'countOpens' => $countOpens,
                'displayDay' => $displayDay,
                'daysUntilAvailable' => $daysUntilAvailable,
                'opened' => $day,
                'openedEntry' => $entry,
            ]);
        }

        return $this->page($request, 'recipient', [
            'calendar' => $calendar,
            'days' => $this->recipientDays((int) $calendar['id'], $countOpens),
            'countOpens' => $countOpens,
            'displayDay' => $displayDay,
            'daysUntilAvailable' => $daysUntilAvailable,
        ]);
    }

    #[Route('/offres', name: 'plans', methods: ['GET'])]
    public function plans(Request $request): Response
    {
        $user = $this->requireUser($request);
        if ($user instanceof Response) {
            return $user;
        }

        return $this->page($request, 'plans', ['user' => $user, 'plans' => self::PLANS, 'quantities' => ['leger' => 0, 'standard' => 0, 'pro' => 0]]);
    }

    #[Route('/offres/coordonnees', name: 'purchase_recipients', methods: ['POST'])]
    public function purchaseRecipients(Request $request): Response
    {
        $user = $this->requireUser($request);
        if ($user instanceof Response) {
            return $user;
        }
        $this->checkCsrf($request);

        [$quantities, $error] = $this->readQuantities($request);
        if ($error !== null) {
            return $this->page($request, 'plans', ['user' => $user, 'plans' => self::PLANS, 'quantities' => $quantities, 'error' => $error]);
        }
        if (array_sum($quantities) < 1) {
            return $this->page($request, 'plans', ['user' => $user, 'plans' => self::PLANS, 'quantities' => $quantities, 'error' => 'Choisissez au moins un calendrier.']);
        }

        $request->getSession()->set('purchase_cart', $quantities);

        return $this->page($request, 'purchase_recipients', [
            'plans' => self::PLANS,
            'items' => $this->purchaseItems($quantities),
            'total' => $this->purchaseTotal($quantities),
        ]);
    }

    #[Route('/offres/acheter', name: 'purchase_calendars', methods: ['POST'])]
    public function purchaseCalendars(Request $request): Response
    {
        $user = $this->requireUser($request);
        if ($user instanceof Response) {
            return $user;
        }
        $this->checkCsrf($request);

        $quantities = $request->getSession()->get('purchase_cart', []);
        if (!is_array($quantities) || array_sum($quantities) < 1) {
            return $this->redirect('/offres', $request);
        }
        $items = $this->purchaseItems($quantities);
        $recipients = $request->request->all('recipients');
        $errors = [];
        foreach ($items as $index => $item) {
            $recipient = $recipients[$index] ?? [];
            $first = trim((string) ($recipient['first_name'] ?? ''));
            $last = trim((string) ($recipient['last_name'] ?? ''));
            $email = mb_strtolower(trim((string) ($recipient['email'] ?? '')));
            if ($first === '' || $last === '' || mb_strlen($first) > 120 || mb_strlen($last) > 120 || mb_strlen($email) > 254 || !filter_var($email, FILTER_VALIDATE_EMAIL)) {
                $errors[$index] = true;
            }
            $items[$index]['recipient_first_name'] = $first;
            $items[$index]['recipient_last_name'] = $last;
            $items[$index]['recipient_email'] = $email;
        }
        if ($errors) {
            return $this->page($request, 'purchase_recipients', [
                'plans' => self::PLANS,
                'items' => $items,
                'total' => $this->purchaseTotal($quantities),
                'errors' => $errors,
                'error' => 'Complétez les coordonnées signalées avant de continuer.',
            ]);
        }

        $this->pdo->beginTransaction();
        try {
            $totalCents = array_sum(array_map(static fn (array $item): int => (int) $item['price_cents'], $items));
            $buyer = [
                (string) ($user['billing_type'] ?? 'individual'),
                (string) $user['first_name'],
                (string) $user['last_name'],
                (string) $user['email'],
                $user['billing_phone'] ?? null,
                $user['billing_company_name'] ?? null,
                $user['billing_siren'] ?? null,
                $user['billing_vat_number'] ?? null,
                $user['billing_address_line1'] ?? null,
                $user['billing_address_line2'] ?? null,
                $user['billing_postal_code'] ?? null,
                $user['billing_city'] ?? null,
                $user['billing_region'] ?? null,
                $user['billing_country_code'] ?? null,
            ];
            $this->pdo->prepare("INSERT INTO orders (order_reference, user_id, status, payment_status, currency, total_cents, tax_calculation_status, buyer_type, buyer_first_name, buyer_last_name, buyer_email, buyer_phone, buyer_company_name, buyer_siren, buyer_vat_number, buyer_address_line1, buyer_address_line2, buyer_postal_code, buyer_city, buyer_region, buyer_country_code) VALUES (?, ?, 'awaiting_payment', 'not_started', 'EUR', ?, 'unconfigured', ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)")
                ->execute([bin2hex(random_bytes(12)), $user['id'], $totalCents, ...$buyer]);
            $orderId = (int) $this->pdo->lastInsertId();
            foreach ($items as $item) {
                $this->pdo->prepare('INSERT INTO order_items (order_id, item_type, product_code, description, quantity, currency, unit_price_cents, total_cents, recipient_first_name, recipient_last_name, recipient_email) VALUES (?, \'calendar\', ?, ?, 1, \'EUR\', ?, ?, ?, ?, ?)')
                    ->execute([$orderId, $item['plan'], 'Calendrier de l’Avent '.$item['name'], $item['price_cents'], $item['price_cents'], $item['recipient_first_name'], $item['recipient_last_name'], $item['recipient_email']]);
                $this->createCalendar((int) $user['id'], $item, (int) $this->pdo->lastInsertId());
            }
            $this->pdo->commit();
        } catch (\Throwable $exception) {
            $this->pdo->rollBack();
            throw $exception;
        }

        $request->getSession()->remove('purchase_cart');

        return $this->redirect('/tableau-de-bord?created='.count($items), $request);
    }

    #[Route('/newsletter', name: 'newsletter', methods: ['GET', 'POST'])]
    public function newsletter(Request $request): Response
    {
        if (!$request->isMethod('POST')) return $this->redirect('/', $request);
        $this->checkCsrf($request);
        $userId = $request->getSession()->get('user_id');
        if ($userId) {
            $statement = $this->pdo->prepare('SELECT email FROM users WHERE id = ?');
            $statement->execute([$userId]);
            $email = (string) $statement->fetchColumn();
        } else {
            $email = mb_strtolower(trim((string) $request->request->get('email')));
        }
        if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
            return $this->page($request, 'home', ['newsletterError' => 'Saisissez une adresse e-mail valide.']);
        }
        $statement = $this->pdo->prepare('SELECT is_active FROM newsletter_subscribers WHERE email = ?');
        $statement->execute([$email]);
        if ($statement->fetchColumn()) {
            return $this->page($request, 'home', ['newsletterNotice' => 'Cette adresse est déjà inscrite à la newsletter.']);
        }
        $this->subscribeNewsletter($email, $userId ? (int) $userId : null, 'footer');

        return $this->page($request, 'home', ['newsletterNotice' => 'Merci, votre adresse est inscrite à la newsletter.']);
    }

    #[Route('/newsletter/desabonnement/{token}', name: 'newsletter_unsubscribe', requirements: ['token' => '[a-f0-9]{48}'], methods: ['GET', 'POST'])]
    public function newsletterUnsubscribe(string $token, Request $request): Response
    {
        $statement = $this->pdo->prepare('SELECT email, is_active FROM newsletter_subscribers WHERE unsubscribe_token = ?');
        $statement->execute([$token]);
        $subscriber = $statement->fetch();
        if (!$subscriber) return new Response('Lien de désabonnement invalide.', 404);
        if ($request->isMethod('POST')) {
            $this->checkCsrf($request);
            $this->pdo->prepare('UPDATE newsletter_subscribers SET is_active = 0, unsubscribed_at = CURRENT_TIMESTAMP WHERE unsubscribe_token = ?')
                ->execute([$token]);
            $subscriber['is_active'] = 0;
        }

        return $this->page($request, 'newsletter_unsubscribe', ['subscriber' => $subscriber, 'unsubscribeToken' => $token]);
    }

    private function issueCode(string $email, string $first = '', string $last = '', bool $newsletterOptIn = false, string $clientIp = ''): void
    {
        if (!$this->reserveLoginCodeRateLimit($email, $clientIp)) {
            throw new MailerException('Limite de demandes atteinte. Attendez un peu avant de demander un nouveau code.');
        }
        $code = str_pad((string) random_int(0, 999999), 6, '0', STR_PAD_LEFT);
        $this->pdo->prepare('INSERT INTO login_codes (email, code_hash, expires_at, failed_attempts, first_name, last_name, newsletter_opt_in) VALUES (?, ?, ?, 0, ?, ?, ?) ON DUPLICATE KEY UPDATE code_hash = VALUES(code_hash), expires_at = VALUES(expires_at), failed_attempts = 0, first_name = VALUES(first_name), last_name = VALUES(last_name), newsletter_opt_in = VALUES(newsletter_opt_in)')
            ->execute([$email, password_hash($code, PASSWORD_DEFAULT), time() + 600, $first, $last, $newsletterOptIn ? 1 : 0]);
        try {
            $this->mailer->sendLoginCode($email, $code);
        } catch (MailerException $exception) {
            $this->pdo->prepare('DELETE FROM login_codes WHERE email = ?')->execute([$email]);
            throw $exception;
        }
    }

    private function reserveLoginCodeRateLimit(string $email, string $clientIp): bool
    {
        $now = time();
        $secret = trim((string) ($_SERVER['APP_SECRET'] ?? $_ENV['APP_SECRET'] ?? '')) ?: 'surpricase-local-rate-limit';
        $buckets = [[hash_hmac('sha256', 'email:'.mb_strtolower($email), $secret), 1, 60]];
        if ($clientIp !== '') {
            $buckets[] = [hash_hmac('sha256', 'ip:'.$clientIp, $secret), 10, 3600];
        }
        usort($buckets, static fn (array $a, array $b): int => strcmp($a[0], $b[0]));

        $this->pdo->prepare('DELETE FROM login_code_rate_limits WHERE window_started_at < ?')->execute([$now - 86400]);
        $this->pdo->beginTransaction();
        try {
            foreach ($buckets as [$hash, $limit, $window]) {
                $this->pdo->prepare('INSERT IGNORE INTO login_code_rate_limits (bucket_hash, window_started_at, attempt_count) VALUES (?, ?, 0)')->execute([$hash, $now]);
                $statement = $this->pdo->prepare('SELECT window_started_at, attempt_count FROM login_code_rate_limits WHERE bucket_hash = ? FOR UPDATE');
                $statement->execute([$hash]);
                $bucket = $statement->fetch();
                $startedAt = (int) $bucket['window_started_at'];
                $attemptCount = (int) $bucket['attempt_count'];
                if ($now - $startedAt >= $window) {
                    $startedAt = $now;
                    $attemptCount = 0;
                }
                if ($attemptCount >= $limit) {
                    $this->pdo->rollBack();
                    return false;
                }
                $this->pdo->prepare('UPDATE login_code_rate_limits SET window_started_at = ?, attempt_count = ? WHERE bucket_hash = ?')->execute([$startedAt, $attemptCount + 1, $hash]);
            }
            $this->pdo->commit();

            return true;
        } catch (\Throwable $exception) {
            if ($this->pdo->inTransaction()) $this->pdo->rollBack();
            throw $exception;
        }
    }

    private function createCalendar(int $userId, array $item, int $orderItemId): void
    {
        $this->pdo->prepare('INSERT INTO calendars (user_id, token, recipient_first_name, recipient_last_name, recipient_email, plan, order_item_id) VALUES (?, ?, ?, ?, ?, ?, ?)')
            ->execute([$userId, bin2hex(random_bytes(24)), $item['recipient_first_name'], $item['recipient_last_name'], $item['recipient_email'], $item['plan'], $orderItemId]);
        $calendarId = (int) $this->pdo->lastInsertId();
        $insertDay = $this->pdo->prepare("INSERT INTO days (calendar_id, day_number, message) VALUES (?, ?, '')");
        for ($day = 1; $day <= 25; ++$day) {
            $insertDay->execute([$calendarId, $day]);
        }
    }

    private function findUser(string $email): array|false
    {
        $statement = $this->pdo->prepare('SELECT * FROM users WHERE email = ?');
        $statement->execute([$email]);

        return $statement->fetch();
    }

    private function ownedCalendar(int $calendarId, int $userId): array|false
    {
        $statement = $this->pdo->prepare('SELECT * FROM calendars WHERE id = ? AND user_id = ?');
        $statement->execute([$calendarId, $userId]);

        return $statement->fetch();
    }

    private function recipientDays(int $calendarId, bool $countOpens): array
    {
        $openedColumn = $countOpens ? '(o.day_number IS NOT NULL)' : '0';
        $join = $countOpens ? 'LEFT JOIN opened_days o ON o.calendar_id = d.calendar_id AND o.day_number = d.day_number' : '';
        $statement = $this->pdo->prepare("SELECT d.*, $openedColumn AS is_open FROM days d $join WHERE d.calendar_id = ?");
        $statement->execute([$calendarId]);
        $days = $statement->fetchAll();
        shuffle($days);

        return $days;
    }

    private function requireUser(Request $request): array|Response
    {
        $id = $request->getSession()->get('user_id');
        if (!$id) {
            return $this->redirect('/connexion', $request);
        }
        $statement = $this->pdo->prepare('SELECT * FROM users WHERE id = ?');
        $statement->execute([$id]);

        return $statement->fetch() ?: $this->redirect('/connexion', $request);
    }

    private function readQuantities(Request $request): array
    {
        $raw = $request->request->all('quantities');
        $quantities = [];
        foreach (self::PLANS as $key => $_plan) {
            $value = filter_var($raw[$key] ?? 0, FILTER_VALIDATE_INT);
            if ($value === false || $value < 0 || $value > 20) {
                return [['leger' => 0, 'standard' => 0, 'pro' => 0], 'Choisissez une quantité comprise entre 0 et 20 par formule.'];
            }
            $quantities[$key] = $value;
        }
        if (array_sum($quantities) > 20) {
            return [$quantities, 'La commande de démonstration est limitée à 20 calendriers.'];
        }

        return [$quantities, null];
    }

    private function purchaseItems(array $quantities): array
    {
        $items = [];
        foreach (self::PLANS as $plan => $details) {
            for ($i = 0; $i < (int) ($quantities[$plan] ?? 0); ++$i) {
                $items[] = ['plan' => $plan, 'name' => $details['name'], 'price' => $details['price'], 'price_cents' => $details['price_cents']];
            }
        }

        return $items;
    }

    private function purchaseTotal(array $quantities): float
    {
        $total = 0.0;
        foreach (self::PLANS as $plan => $details) {
            $total += (int) ($quantities[$plan] ?? 0) * $details['price'];
        }

        return $total;
    }

    private function currentAdventDay(): ?int
    {
        $timezone = new \DateTimeZone('Europe/Paris');
        $now = new \DateTimeImmutable('now', $timezone);

        if ($now->format('n') !== '12') {
            return null;
        }

        return min((int) $now->format('j'), 25);
    }

    private function daysUntilAdventDay(int $targetDay, ?int $displayDay): int
    {
        if ($displayDay !== null) {
            return max(0, $targetDay - $displayDay);
        }

        $timezone = new \DateTimeZone('Europe/Paris');
        $today = new \DateTimeImmutable('today', $timezone);
        $target = new \DateTimeImmutable($today->format('Y').'-12-'.str_pad((string) $targetDay, 2, '0', STR_PAD_LEFT), $timezone);
        if ($target < $today) {
            $target = $target->modify('+1 year');
        }

        return (int) $today->diff($target)->days;
    }

    private function checkCsrf(Request $request): void
    {
        $token = $request->getSession()->get('csrf_token');
        if (!$token || !hash_equals($token, (string) $request->request->get('_token'))) {
            throw new \Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException('Jeton invalide. Rechargez la page.');
        }
    }

    private function subscribeNewsletter(string $email, ?int $userId, string $source): void
    {
        $token = bin2hex(random_bytes(24));
        $statement = $this->pdo->prepare('INSERT INTO newsletter_subscribers (email, unsubscribe_token, is_active, user_id, consent_source, subscribed_at, unsubscribed_at) VALUES (?, ?, 1, ?, ?, CURRENT_TIMESTAMP, NULL) ON DUPLICATE KEY UPDATE unsubscribe_token = COALESCE(unsubscribe_token, VALUES(unsubscribe_token)), is_active = 1, user_id = COALESCE(VALUES(user_id), user_id), consent_source = VALUES(consent_source), subscribed_at = CURRENT_TIMESTAMP, unsubscribed_at = NULL');
        $statement->execute([$email, $token, $userId, $source]);
    }

    private function isNewsletterAdmin(array $user): bool
    {
        $adminEmail = strtolower(trim((string) ($_SERVER['NEWSLETTER_ADMIN_EMAIL'] ?? $_ENV['NEWSLETTER_ADMIN_EMAIL'] ?? 'mthuet.pro@gmail.com')));

        return strtolower((string) $user['email']) === $adminEmail;
    }

    private function page(Request $request, string $template, array $data = []): Response
    {
        $token = $request->getSession()->get('csrf_token');
        if (!$token) {
            $token = bin2hex(random_bytes(32));
            $request->getSession()->set('csrf_token', $token);
        }
        $loggedIn = (bool) $request->getSession()->get('user_id');
        $layoutEmail = '';
        $layoutNewsletterSubscribed = false;
        $layoutIsNewsletterAdmin = false;
        if ($loggedIn) {
            $statement = $this->pdo->prepare('SELECT email FROM users WHERE id = ?');
            $statement->execute([$request->getSession()->get('user_id')]);
            $layoutEmail = (string) $statement->fetchColumn();
            if ($layoutEmail !== '') {
                $layoutIsNewsletterAdmin = $this->isNewsletterAdmin(['email' => $layoutEmail]);
                $statement = $this->pdo->prepare('SELECT is_active FROM newsletter_subscribers WHERE email = ?');
                $statement->execute([$layoutEmail]);
                $layoutNewsletterSubscribed = (bool) $statement->fetchColumn();
            }
        }
        $basePath = rtrim($request->getBasePath(), '/');
        $url = static fn (string $path): string => $basePath.'/'.ltrim($path, '/');
        $e = static fn ($value): string => htmlspecialchars((string) $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        extract($data, EXTR_SKIP);
        ob_start();
        require $this->projectDir.'/templates/'.$template.'.php';
        $body = (string) ob_get_clean();
        ob_start();
        require $this->projectDir.'/templates/layout.php';

        return new Response((string) ob_get_clean());
    }

    private function detectImageMimeType(string $path): ?string
    {
        if (function_exists('finfo_open')) {
            $fileInfo = finfo_open(FILEINFO_MIME_TYPE);
            if ($fileInfo !== false) {
                $mimeType = finfo_file($fileInfo, $path);
                finfo_close($fileInfo);

                if (is_string($mimeType)) {
                    return $mimeType;
                }
            }
        }

        $imageInfo = @getimagesize($path);

        return is_array($imageInfo) && isset($imageInfo['mime']) ? $imageInfo['mime'] : null;
    }

    private function redirect(string $path, Request $request): Response
    {
        $basePath = rtrim($request->getBasePath(), '/');

        return new Response('', 303, ['Location' => $basePath.'/'.ltrim($path, '/')]);
    }
}
