<?php

namespace App\Controller;

use App\Service\Database;
use App\Service\CalendarDeletionException;
use App\Service\ErrorReporter;
use App\Service\AiCreditService;
use App\Service\Mailer;
use App\Service\MailerException;
use App\Service\PaymentInProgressException;
use App\Service\OpenAiService;
use App\Service\PromoCodeService;
use App\Service\ScheduledInvitationService;
use App\Service\StripePaymentService;
use App\Service\SiteMaintenanceService;
use App\Service\ChestGameService;
use App\Service\LotteryDrawService;
use PDO;
use Symfony\Component\HttpFoundation\File\Exception\FileException;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\HttpFoundation\Cookie;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

final class AppController
{
    private PDO $pdo;
    private const REMEMBER_COOKIE = 'surpricase_remember';
    private const REMEMBER_DURATION = 432000;

    private const PLANS = [
        'leger' => ['name' => 'Léger', 'price' => 3.99, 'price_cents' => 399, 'text' => true, 'image' => false, 'ai' => false],
        'standard' => ['name' => 'Standard', 'price' => 4.99, 'price_cents' => 499, 'text' => true, 'image' => true, 'ai' => false],
        'pro' => ['name' => 'Pro', 'price' => 5.99, 'price_cents' => 599, 'text' => true, 'image' => true, 'ai' => true],
    ];

    public function __construct(Database $database, private Mailer $mailer, private AiCreditService $aiCredits, private OpenAiService $openAi, private ScheduledInvitationService $scheduledInvitations, private StripePaymentService $stripePayments, private PromoCodeService $promoCodes, private ErrorReporter $errorReporter, private SiteMaintenanceService $siteMaintenance, private ChestGameService $chestGame, private LotteryDrawService $lotteryDraw, private string $projectDir)
    {
        $this->pdo = $database->pdo();
    }

    #[Route('/', name: 'home')]
    public function home(Request $request): Response
    {
        $user = null;
        if ($userId = $this->currentUserId($request)) {
            $query = $this->pdo->prepare('SELECT id, email FROM users WHERE id = ?');
            $query->execute([$userId]);
            $user = $query->fetch() ?: null;
        }

        return $this->page($request, 'home', [
            'chestState' => $this->chestGame->state($user),
            'lotteryDrawState' => $this->lotteryDraw->state(),
        ]);
    }

    #[Route('/loterie/tirage', name: 'lottery_draw_state', methods: ['GET'])]
    public function lotteryDrawState(): Response
    {
        // This lets a homepage kept open before 23:00 start the persisted draw
        // at the scheduled time without requiring a background cron job.
        $this->lotteryDraw->drawIfDue();
        $response = $this->json($this->lotteryDraw->state());
        $response->headers->set('Cache-Control', 'no-store, private');
        return $response;
    }

    #[Route('/coffre/tenter', name: 'chest_begin', methods: ['POST'])]
    public function chestBegin(Request $request): Response
    {
        $user = $this->requireUser($request);
        if ($user instanceof Response) return $user;
        $this->checkCsrf($request);
        return $this->json($this->chestGame->begin((int) $user['id'], (string) $user['email']));
    }

    #[Route('/coffre/verifier', name: 'chest_submit', methods: ['POST'])]
    public function chestSubmit(Request $request): Response
    {
        $user = $this->requireUser($request);
        if ($user instanceof Response) return $user;
        $this->checkCsrf($request);
        $code = trim((string) $request->request->get('code', ''));
        return $this->json($this->chestGame->submit((int) $user['id'], (string) $user['email'], $code));
    }

    #[Route('/coffre/fragment', name: 'chest_fragment', methods: ['POST'])]
    public function chestFragment(Request $request): Response
    {
        $user = $this->requireUser($request);
        if ($user instanceof Response) return $user;
        $this->checkCsrf($request);
        if ($this->chestGame->isDrawn()) {
            return $this->json(['error' => 'Le tirage est terminé.'], 410);
        }
        $clueToken = (string) $request->request->get('clue_token', '');
        $storedClueToken = (string) $request->getSession()->get('chest_clue_nonce', '');
        $request->getSession()->remove('chest_clue_nonce');
        if ($clueToken === '' || $storedClueToken === '' || !hash_equals($storedClueToken, hash('sha256', $clueToken))) {
            return $this->json(['error' => 'Ce papier n’est plus disponible.'], 403);
        }
        $fragment = $this->chestGame->clue((int) $user['id']);
        return $this->json(['fragment' => $fragment]);
    }

    #[Route('/loterie/boite', name: 'lottery_box_status', methods: ['GET'])]
    public function lotteryBoxStatus(Request $request): Response
    {
        if (!(bool) $this->pdo->query('SELECT is_active FROM lottery_settings WHERE id = 1')->fetchColumn()) {
            return $this->json(['authenticated' => false, 'tickets' => 0, 'pending' => null, 'nextAt' => null, 'closed' => true]);
        }
        $userId = $this->currentUserId($request);
        if (!$userId) {
            return $this->json(['authenticated' => false, 'tickets' => 0, 'pending' => null, 'nextAt' => null]);
        }
        $emailQuery = $this->pdo->prepare('SELECT email FROM users WHERE id = ?');
        $emailQuery->execute([$userId]);
        if ($this->chestGame->isExcluded((string) $emailQuery->fetchColumn())) {
            return $this->json(['authenticated' => true, 'tickets' => 0, 'pending' => null, 'nextAt' => null, 'closed' => true]);
        }

        $visitToken = strtolower(trim((string) $request->query->get('visit', '')));
        $validVisitToken = preg_match('/^[a-f0-9]{32}$/', $visitToken) === 1;
        $now = new \DateTimeImmutable('now', new \DateTimeZone('Europe/Paris'));
        $this->pdo->beginTransaction();
        try {
            $this->pdo->prepare('SELECT id FROM users WHERE id = ? FOR UPDATE')->execute([$userId]);

            $ticketQuery = $this->pdo->prepare("SELECT COUNT(*) FROM lottery_tickets WHERE user_id = ? AND source = 'lottery'");
            $ticketQuery->execute([$userId]);
            $ticketCount = (int) $ticketQuery->fetchColumn();
            $chanceByTicketCount = [25, 20, 15, 10, 1, 0];
            $chancePercent = $chanceByTicketCount[min(5, $ticketCount)];

            $pendingQuery = $this->pdo->prepare("SELECT id, scheduled_at, requires_hold FROM lottery_drops WHERE user_id = ? AND status = 'pending' ORDER BY scheduled_at LIMIT 1");
            $pendingQuery->execute([$userId]);
            $pending = $pendingQuery->fetch() ?: null;

            $scheduleQuery = $this->pdo->prepare('SELECT visit_token, next_drop_at FROM lottery_user_schedules WHERE user_id = ?');
            $scheduleQuery->execute([$userId]);
            $schedule = $scheduleQuery->fetch() ?: null;
            if (!$pending && $ticketCount < 5 && $validVisitToken && (!$schedule || !hash_equals((string) $schedule['visit_token'], $visitToken))) {
                $this->pdo->prepare('INSERT INTO lottery_user_schedules (user_id, visit_token, next_drop_at) VALUES (?, ?, ?) ON DUPLICATE KEY UPDATE visit_token = VALUES(visit_token), next_drop_at = VALUES(next_drop_at)')
                    ->execute([$userId, $visitToken, $now->format('Y-m-d H:i:s')]);
                if ($chancePercent > 0 && random_int(1, 100) <= $chancePercent) {
                    $scheduledAt = $now;
                    $existingDrop = $this->pdo->prepare('SELECT 1 FROM lottery_drops WHERE user_id = ? AND scheduled_at = ?');
                    do {
                        $existingDrop->execute([$userId, $scheduledAt->format('Y-m-d H:i:s')]);
                        $alreadyExists = (bool) $existingDrop->fetchColumn();
                        if ($alreadyExists) $scheduledAt = $scheduledAt->modify('+1 second');
                    } while ($alreadyExists);
                    $this->pdo->prepare("INSERT INTO lottery_drops (user_id, scheduled_at, requires_hold) VALUES (?, ?, ?)")
                        ->execute([$userId, $scheduledAt->format('Y-m-d H:i:s'), random_int(0, 1)]);
                    $pendingQuery->execute([$userId]);
                    $pending = $pendingQuery->fetch() ?: null;
                }
            }
            $this->pdo->commit();

            return $this->json([
                'authenticated' => true,
                'tickets' => $ticketCount,
                'maximum' => 5,
                'chancePercent' => $chancePercent,
                'pending' => $pending ? ['id' => (int) $pending['id'], 'scheduledAt' => (new \DateTimeImmutable($pending['scheduled_at'], new \DateTimeZone('Europe/Paris')))->getTimestamp(), 'requiresHold' => (bool) $pending['requires_hold']] : null,
                'nextAt' => null,
            ]);
        } catch (\Throwable $exception) {
            if ($this->pdo->inTransaction()) $this->pdo->rollBack();
            throw $exception;
        }
    }

    #[Route('/loterie/boite/{id}/recuperer', name: 'lottery_box_claim', requirements: ['id' => '\\d+'], methods: ['POST'])]
    public function claimLotteryBox(Request $request, int $id): Response
    {
        if (!(bool) $this->pdo->query('SELECT is_active FROM lottery_settings WHERE id = 1')->fetchColumn()) {
            return $this->json(['success' => false, 'message' => 'La collecte des tickets de loterie est terminée.'], 410);
        }
        $user = $this->requireUser($request);
        if ($user instanceof Response) return $user;
        if ($this->chestGame->isExcluded((string) $user['email'])) return $this->json(['success' => false, 'message' => 'Ce compte ne participe pas au jeu.'], 403);
        $this->checkCsrf($request);

        try {
            $this->pdo->beginTransaction();
            $this->pdo->prepare('SELECT id FROM users WHERE id = ? FOR UPDATE')->execute([(int) $user['id']]);
            $dropQuery = $this->pdo->prepare("SELECT id FROM lottery_drops WHERE id = ? AND user_id = ? AND status = 'pending' FOR UPDATE");
            $dropQuery->execute([$id, (int) $user['id']]);
            if (!$dropQuery->fetchColumn()) {
                $this->pdo->rollBack();
                return $this->json(['success' => false, 'message' => 'Cette boite nest plus disponible.'], 404);
            }
            $countQuery = $this->pdo->prepare("SELECT COUNT(*) FROM lottery_tickets WHERE user_id = ? AND source = 'lottery'");
            $countQuery->execute([(int) $user['id']]);
            $ticketCount = (int) $countQuery->fetchColumn();
            if ($ticketCount >= 5) {
                $this->pdo->prepare("UPDATE lottery_drops SET status = 'claimed', claimed_at = NOW() WHERE id = ?")->execute([$id]);
                $this->pdo->commit();
                return $this->json(['success' => false, 'message' => 'Vous avez deja cinq tickets.','tickets' => 5]);
            }

            $this->pdo->prepare("INSERT INTO lottery_tickets (user_id, drop_id, ticket_code) VALUES (?, ?, ?)")->execute([(int) $user['id'], $id, bin2hex(random_bytes(16))]);
            $this->pdo->prepare("UPDATE lottery_drops SET status = 'claimed', claimed_at = NOW() WHERE id = ?")->execute([$id]);
            $nextDropAt = (new \DateTimeImmutable('now', new \DateTimeZone('Europe/Paris')))->modify('+1 hour')->format('Y-m-d H:i:s');
            $visitToken = strtolower(trim((string) $request->request->get('visit', '')));
            if (preg_match('/^[a-f0-9]{32}$/', $visitToken)) {
                $this->pdo->prepare('INSERT INTO lottery_user_schedules (user_id, visit_token, next_drop_at) VALUES (?, ?, ?) ON DUPLICATE KEY UPDATE visit_token = VALUES(visit_token), next_drop_at = VALUES(next_drop_at)')
                    ->execute([(int) $user['id'], $visitToken, $nextDropAt]);
            } else {
                $this->pdo->prepare('UPDATE lottery_user_schedules SET next_drop_at = ? WHERE user_id = ?')->execute([$nextDropAt, (int) $user['id']]);
            }
            $this->pdo->commit();

            return $this->json(['success' => true, 'tickets' => $ticketCount + 1, 'maximum' => 5]);
        } catch (\Throwable $exception) {
            if ($this->pdo->inTransaction()) $this->pdo->rollBack();
            throw $exception;
        }
    }

    #[Route('/comment-ca-marche', name: 'how_it_works', methods: ['GET'])]
    public function howItWorks(Request $request): Response
    {
        return $this->page($request, 'how_it_works', ['title' => 'Comment ça marche ?']);
    }

    #[Route('/changelog', name: 'changelog', methods: ['GET'])]
    public function changelog(Request $request): Response
    {
        $releaseInfo = require $this->projectDir.'/config/releases.php';

        return $this->page($request, 'changelog', [
            'title' => 'Journal des modifications',
            'appVersion' => $releaseInfo['current'],
            'releases' => $releaseInfo['releases'],
        ]);
    }

    #[Route('/inscription', name: 'register', methods: ['GET', 'POST'])]
    public function register(Request $request): Response
    {
        if ($request->getSession()->has('admin_support_request_id')) return $this->redirect('/tableau-de-bord', $request);
        if (!$request->isMethod('POST')) {
            $this->rememberReceivedCalendarClaim($request);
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
        if ($request->getSession()->has('admin_support_request_id')) return $this->redirect('/tableau-de-bord', $request);
        if (!$request->isMethod('POST')) {
            $this->rememberReceivedCalendarClaim($request);
            return $this->page($request, 'auth', ['mode' => 'login']);
        }

        $this->checkCsrf($request);
        $email = mb_strtolower(trim((string) $request->request->get('email')));
        $code = trim((string) $request->request->get('code'));
        if ($code !== '') {
            $pendingRemember = $request->getSession()->get('pending_login_remember');
            $rememberMe = is_array($pendingRemember)
                && ($pendingRemember['email'] ?? null) === $email
                && !empty($pendingRemember['remember']);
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
            $session = $request->getSession();
            $pendingCalendarToken = (string) $session->get('pending_received_calendar_token', '');
            $session->remove('pending_login_remember');
            $session->remove('pending_received_calendar_token');
            $session->migrate(true);
            $session->set('user_id', (int) $user['id']);
            $destination = '/tableau-de-bord';
            if ($pendingCalendarToken !== '') {
                $destination = $this->acceptReceivedCalendarForUser($pendingCalendarToken, (int) $user['id'], $email)
                    ? '/calendriers-recus?ajoute=1'
                    : '/calendriers-recus?claim_error=1';
            }
            if ($this->activeAdminSupportForUser((int) $user['id'], $request) || $this->acceptedAdminSupportForUser((int) $user['id'])) {
                $destination = '/mon-compte/controle';
            }
            $response = $this->redirect($destination, $request);
            $this->setRememberLogin($request, $response, (int) $user['id'], $rememberMe);

            return $response;
        }

        $rememberMe = $request->request->getBoolean('remember_me');
        $request->getSession()->remove('pending_login_remember');
        if (filter_var($email, FILTER_VALIDATE_EMAIL) && $this->findUser($email)) {
            $request->getSession()->set('pending_login_remember', ['email' => $email, 'remember' => $rememberMe]);
            try {
                $this->issueCode($email, '', '', false, $request->getClientIp() ?? '');
            } catch (MailerException $exception) {
                $request->getSession()->remove('pending_login_remember');
                return $this->page($request, 'auth', ['mode' => 'login', 'email' => $email, 'rememberMe' => $rememberMe, 'error' => $exception->getMessage()]);
            }
        }

        return $this->page($request, 'auth', ['mode' => 'login', 'email' => $email, 'sent' => true, 'rememberMe' => $rememberMe, 'notice' => 'Si un compte existe, un code a été envoyé.']);
    }

    #[Route('/deconnexion', name: 'logout', methods: ['POST'])]
    public function logout(Request $request): Response
    {
        $this->checkCsrf($request);
        $supportRequestId = (int) $request->getSession()->get('admin_support_request_id', 0);
        $adminId = (int) $request->getSession()->get('user_id', 0);
        if ($supportRequestId > 0 && $this->isAdminSupportOwner($supportRequestId, $adminId)) {
            $this->finishAdminSupport($supportRequestId, 'completed', false, $request);
        }
        $this->revokeRememberToken((string) $request->cookies->get(self::REMEMBER_COOKIE, ''));
        $request->getSession()->invalidate();
        $response = $this->redirect('/', $request);
        $this->expireRememberCookie($request, $response);

        return $response;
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
            $calendar['recipients'] = $this->recipientLinks((int) $calendar['id'], $request);
            $calendar['share_link'] = $calendar['recipients'][0]['share_link'] ?? $request->getSchemeAndHttpHost().rtrim($request->getBasePath(), '/').'/cadeau/'.$calendar['token'];
        }
        unset($calendar);

        $statement = $this->pdo->prepare("SELECT o.*, (SELECT COALESCE(SUM(oi.quantity),0) FROM order_items oi WHERE oi.order_id = o.id) AS item_count FROM orders o WHERE o.user_id = ? AND o.payment_status <> 'paid' AND o.status NOT IN ('cancelled', 'refunded') ORDER BY o.created_at DESC");
        $statement->execute([$user['id']]);
        $unpaidOrders = $statement->fetchAll();
        $unpaidTotalCents = array_sum(array_map(static fn(array $order): int => (int) $order['total_cents'], $unpaidOrders));

        $paymentAccessAllowed = $this->stripePayments->mode() !== 'test' || $this->isPaymentBetaTester((int) $user['id']);

        $calendarDeleteSuccess = $request->getSession()->getFlashBag()->get('calendar_delete_success')[0] ?? null;
        $calendarDeleteError = $request->getSession()->getFlashBag()->get('calendar_delete_error')[0] ?? null;

        return $this->page($request, 'dashboard', [
            'user' => $user,
            'calendars' => $calendars,
            'unpaidOrders' => $unpaidOrders,
            'unpaidTotalCents' => $unpaidTotalCents,
            'paymentAccessAllowed' => $paymentAccessAllowed,
            'calendarDeleteSuccess' => $calendarDeleteSuccess,
            'calendarDeleteError' => $calendarDeleteError,
        ]);
    }

    #[Route('/tableau-de-bord/calendrier/{calendarId}/supprimer', name: 'calendar_delete', requirements: ['calendarId' => '\\d+'], methods: ['POST'])]
    public function deleteCalendar(int $calendarId, Request $request): Response
    {
        $user = $this->requireUser($request);
        if ($user instanceof Response) return $user;
        $this->checkCsrf($request);

        $calendarQuery = $this->pdo->prepare('SELECT c.id, c.order_item_id, oi.order_id, o.payment_status, o.status AS order_status FROM calendars c LEFT JOIN order_items oi ON oi.id = c.order_item_id LEFT JOIN orders o ON o.id = oi.order_id WHERE c.id = ? AND c.user_id = ?');
        $calendarQuery->execute([$calendarId, (int) $user['id']]);
        $calendar = $calendarQuery->fetch();
        if (!$calendar) return new Response('Calendrier introuvable.', 404);

        $imageQuery = $this->pdo->prepare('SELECT image_path FROM days WHERE calendar_id = ? AND image_path <> \'\' UNION SELECT di.image_path FROM day_images di JOIN days d ON d.id = di.day_id WHERE d.calendar_id = ?');
        $imageQuery->execute([$calendarId, $calendarId]);
        $imagePaths = array_values(array_unique(array_filter(array_map('strval', $imageQuery->fetchAll(PDO::FETCH_COLUMN)))));
        $orderId = (int) ($calendar['order_id'] ?? 0);
        $keepOrderItem = in_array((string) ($calendar['payment_status'] ?? ''), ['paid', 'refunded'], true)
            || in_array((string) ($calendar['order_status'] ?? ''), ['paid', 'refunded'], true);

        $this->pdo->beginTransaction();
        try {
            $lock = $this->pdo->prepare('SELECT id FROM calendars WHERE id = ? AND user_id = ? FOR UPDATE');
            $lock->execute([$calendarId, (int) $user['id']]);
            if (!$lock->fetchColumn()) throw new CalendarDeletionException('Calendrier introuvable. Actualisez la page puis réessayez.');

            if ($orderId > 0 && !$keepOrderItem) {
                $this->stripePayments->expireOpenCheckoutSessions($orderId, (int) $user['id']);
                $this->pdo->prepare('DELETE FROM order_items WHERE id = ? AND order_id = ?')
                    ->execute([(int) $calendar['order_item_id'], $orderId]);
                $remaining = $this->pdo->prepare('SELECT COALESCE(SUM(total_cents), 0) FROM order_items WHERE order_id = ?');
                $remaining->execute([$orderId]);
                $remainingTotal = (int) $remaining->fetchColumn();
                if ($remainingTotal === 0) {
                    $this->pdo->prepare("UPDATE orders SET total_cents = 0, status = 'cancelled', payment_status = 'cancelled' WHERE id = ? AND user_id = ? AND payment_status <> 'paid'")
                        ->execute([$orderId, (int) $user['id']]);
                } else {
                    $this->pdo->prepare("UPDATE orders SET total_cents = ?, status = 'awaiting_payment', payment_status = 'not_started' WHERE id = ? AND user_id = ? AND payment_status <> 'paid'")
                        ->execute([$remainingTotal, $orderId, (int) $user['id']]);
                }
            }

            $this->pdo->prepare('DELETE FROM calendars WHERE id = ? AND user_id = ?')->execute([$calendarId, (int) $user['id']]);
            $this->pdo->commit();
        } catch (CalendarDeletionException $exception) {
            if ($this->pdo->inTransaction()) $this->pdo->rollBack();
            $request->getSession()->getFlashBag()->add('calendar_delete_error', $exception->getMessage());
            return $this->redirect('/tableau-de-bord', $request);
        } catch (\Throwable $exception) {
            if ($this->pdo->inTransaction()) $this->pdo->rollBack();
            $this->errorReporter->report($exception, $request);
            $request->getSession()->getFlashBag()->add('calendar_delete_error', 'Le calendrier n’a pas pu être supprimé. Réessayez dans quelques instants.');
            return $this->redirect('/tableau-de-bord', $request);
        }

        $this->removeUnusedCalendarImages($imagePaths);
        $request->getSession()->getFlashBag()->add('calendar_delete_success', 'Le calendrier et son contenu ont été supprimés définitivement.');

        return $this->redirect('/tableau-de-bord', $request);
    }

    #[Route('/mon-compte', name: 'account', methods: ['GET'])]
    public function account(Request $request): Response
    {
        $user = $this->requireUser($request);
        if ($user instanceof Response) return $user;

        $statement = $this->pdo->prepare("SELECT o.*, (SELECT COALESCE(SUM(oi.quantity),0) FROM order_items oi WHERE oi.order_id = o.id) AS item_count FROM orders o WHERE o.user_id = ? AND o.status NOT IN ('cancelled', 'refunded') ORDER BY o.created_at DESC");
        $statement->execute([$user['id']]);
        $orders = $statement->fetchAll();
        $statement = $this->pdo->prepare('SELECT COUNT(*) FROM calendars WHERE user_id = ?');
        $statement->execute([$user['id']]);
        $calendarCount = (int) $statement->fetchColumn();
        $statement = $this->pdo->prepare('SELECT is_active FROM newsletter_subscribers WHERE email = ?');
        $statement->execute([$user['email']]);
        $newsletterSubscribed = (bool) $statement->fetchColumn();
        $supportHistoryQuery = $this->pdo->prepare("SELECT r.id, r.reason, r.status, CASE r.status WHEN 'completed' THEN 'Terminé' WHEN 'interrupted' THEN 'Interrompu' WHEN 'declined' THEN 'Refusé' WHEN 'expired' THEN 'Expiré' WHEN 'revoked' THEN 'Consentement retiré' ELSE r.status END AS status_label, r.requested_at, r.started_at, r.ended_at, r.summary, u.first_name AS admin_first_name, u.last_name AS admin_last_name FROM admin_support_requests r JOIN users u ON u.id = r.admin_user_id WHERE r.user_id = ? AND r.status IN ('completed', 'interrupted', 'declined', 'expired', 'revoked') ORDER BY r.requested_at DESC LIMIT 20");
        $supportHistoryQuery->execute([(int) $user['id']]);
        $supportHistory = $supportHistoryQuery->fetchAll();
        $activeSupportRequest = $this->activeAdminSupportForUser((int) $user['id'], $request) ?? $this->acceptedAdminSupportForUser((int) $user['id']);

        return $this->page($request, 'account', [
            'user' => $user,
            'orders' => $orders,
            'calendarCount' => $calendarCount,
            'newsletterSubscribed' => $newsletterSubscribed,
            'isNewsletterAdmin' => $this->isNewsletterAdmin($user),
            'paymentAccessAllowed' => $this->stripePayments->mode() !== 'test' || $this->isPaymentBetaTester((int) $user['id']),
            'supportHistory' => $supportHistory,
            'activeSupportRequest' => $activeSupportRequest,
        ]);
    }

    #[Route('/credits-ia', name: 'ai_credit_purchase', methods: ['GET', 'POST'])]
    public function aiCreditPurchase(Request $request): Response
    {
        $user = $this->requireUser($request);
        if ($user instanceof Response) return $user;
        $userId = (int) $user['id'];
        if (!$this->canBuyAiCredits($userId)) return new Response('La recharge de crédits IA est réservée aux bêta-testeurs acceptés qui possèdent un calendrier Pro.', 403);

        $balance = $this->aiCredits->syncProCalendarGrants($userId);
        $paymentError = null;
        if ($request->isMethod('POST')) {
            $this->checkCsrf($request);
            $creditCents = (int) $request->request->get('credit_cents', 0);
            if (!in_array($creditCents, [500, 1000, 2000], true)) {
                $paymentError = 'Choisissez une recharge proposée.';
            } elseif (!$this->stripePayments->configured()) {
                $paymentError = 'Le paiement Stripe n’est pas configuré pour le moment.';
            } else {
                try {
                    $baseUrl = $request->getSchemeAndHttpHost().rtrim($request->getBasePath(), '/');
                    $url = $this->stripePayments->checkoutAiCredits($userId, $creditCents, $baseUrl);
                    return new Response('', 303, ['Location' => $url]);
                } catch (\Throwable $exception) {
                    $this->errorReporter->report($exception->getPrevious() ?? $exception, $request);
                    $paymentError = 'La recharge n’a pas pu être préparée. Réessayez dans quelques instants.';
                }
            }
        }

        return $this->page($request, 'ai_credit_purchase', [
            'user' => $user,
            'balance' => $balance,
            'paymentError' => $paymentError,
            'paymentsConfigured' => $this->stripePayments->configured(),
            'paymentMode' => $this->stripePayments->mode(),
            'packages' => [500 => ['credit' => 500, 'fee' => 100, 'total' => 600], 1000 => ['credit' => 1000, 'fee' => 200, 'total' => 1200], 2000 => ['credit' => 2000, 'fee' => 400, 'total' => 2400]],
        ]);
    }

    #[Route('/credits-ia/retour', name: 'ai_credit_purchase_return', methods: ['GET'])]
    public function aiCreditPurchaseReturn(Request $request): Response
    {
        $user = $this->requireUser($request);
        if ($user instanceof Response) return $user;
        if (!$this->canBuyAiCredits((int) $user['id'])) return new Response('La recharge de crédits IA est disponible avec un calendrier Pro. En mode test, elle est réservée aux bêta-testeurs acceptés.', 403);

        $status = 'pending';
        $error = null;
        if ($request->query->getBoolean('annule')) {
            $status = 'cancelled';
        } else {
            $sessionId = trim((string) $request->query->get('session_id', ''));
            if ($sessionId !== '') {
                try {
                    $status = $this->stripePayments->confirmAiCreditCheckoutReturn((int) $user['id'], $sessionId) ?? 'not_found';
                } catch (\Throwable $exception) {
                    $this->errorReporter->report($exception, $request);
                    $status = 'error';
                    $error = 'Stripe n’a pas pu confirmer cette recharge. Si le paiement apparaît comme réussi, vérifiez votre solde dans quelques instants.';
                }
            }
        }
        $balance = $this->aiCredits->balance((int) $user['id']);
        return $this->page($request, 'ai_credit_return', ['user' => $user, 'status' => $status, 'balance' => $balance, 'error' => $error, 'paymentMode' => $this->stripePayments->mode()]);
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

    #[Route('/administration', name: 'admin_home', methods: ['GET'])]
    public function adminHome(Request $request): Response
    {
        $user = $this->requireUser($request);
        if ($user instanceof Response) return $user;
        if (!$this->isNewsletterAdmin($user)) return new Response('Page introuvable.', 404);
        $this->pdo->exec("UPDATE admin_support_requests SET status = 'expired' WHERE status = 'pending' AND requested_at < UTC_TIMESTAMP() - INTERVAL 7 DAY");
        $this->pdo->exec("UPDATE admin_support_requests SET status = 'expired' WHERE status = 'accepted' AND consent_expires_at <= UTC_TIMESTAMP()");
        $acceptedSupportRequests = $this->pdo->query("SELECT r.id, r.reason, r.requested_at, r.consent_expires_at, u.first_name, u.last_name, u.email FROM admin_support_requests r JOIN users u ON u.id = r.user_id WHERE r.admin_user_id = ".(int) $user['id']." AND r.status = 'accepted' AND r.consent_expires_at > UTC_TIMESTAMP() ORDER BY r.decision_at DESC")->fetchAll();
        $pendingSupportRequests = $this->pdo->query("SELECT r.id, r.reason, r.requested_at, u.first_name, u.last_name, u.email FROM admin_support_requests r JOIN users u ON u.id = r.user_id WHERE r.admin_user_id = ".(int) $user['id']." AND r.status = 'pending' ORDER BY r.requested_at DESC LIMIT 10")->fetchAll();
        $supportNotices = $request->getSession()->getFlashBag()->get('admin_support_notice');

        return $this->page($request, 'admin_home', ['user' => $user, 'acceptedSupportRequests' => $acceptedSupportRequests, 'pendingSupportRequests' => $pendingSupportRequests, 'supportNotices' => $supportNotices]);
    }

    #[Route('/administration/controle/demander/{userId}', name: 'admin_support_request', requirements: ['userId' => '\\d+'], methods: ['GET', 'POST'])]
    public function adminSupportRequest(int $userId, Request $request): Response
    {
        $admin = $this->requireUser($request);
        if ($admin instanceof Response) return $admin;
        if (!$this->isNewsletterAdmin($admin)) return new Response('Page introuvable.', 404);
        $statement = $this->pdo->prepare('SELECT id, first_name, last_name, email FROM users WHERE id = ?');
        $statement->execute([$userId]);
        $target = $statement->fetch();
        if (!$target || (int) $target['id'] === (int) $admin['id']) return new Response('Compte introuvable.', 404);

        $error = null;
        $reason = '';
        if ($request->isMethod('POST')) {
            $this->checkCsrf($request);
            $reason = trim((string) $request->request->get('reason', ''));
            if ($reason === '' || mb_strlen($reason) > 1000) {
                $error = 'Indiquez le motif du contrôle (1 000 caractères maximum).';
            } else {
                $this->pdo->prepare("UPDATE admin_support_requests SET status = 'expired' WHERE user_id = ? AND admin_user_id = ? AND status = 'pending' AND requested_at < UTC_TIMESTAMP() - INTERVAL 7 DAY")->execute([$userId, (int) $admin['id']]);
                $existing = $this->pdo->prepare("SELECT id FROM admin_support_requests WHERE user_id = ? AND admin_user_id = ? AND (status IN ('pending','active') OR (status = 'accepted' AND consent_expires_at > UTC_TIMESTAMP())) LIMIT 1");
                $existing->execute([$userId, (int) $admin['id']]);
                if ($existing->fetchColumn()) {
                    $error = 'Une demande de contrôle est déjà en attente ou active pour ce compte.';
                } else {
                    $rawToken = bin2hex(random_bytes(32));
                    $now = new \DateTimeImmutable('now', new \DateTimeZone('UTC'));
                    $this->pdo->prepare("INSERT INTO admin_support_requests (user_id, admin_user_id, reason, status, token_hash, requested_at) VALUES (?, ?, ?, 'pending', ?, ?)")
                        ->execute([$userId, (int) $admin['id'], $reason, hash('sha256', $rawToken), $now->format('Y-m-d H:i:s')]);
                    $tokenUrl = $request->getSchemeAndHttpHost().rtrim($request->getBasePath(), '/').'/controle-compte/demande/'.$rawToken;
                    $requestedAt = $now->setTimezone(new \DateTimeZone('Europe/Paris'))->format('d/m/Y à H\hi');
                    try {
                        $this->mailer->sendAdminSupportRequest((string) $target['email'], (string) $target['first_name'], trim((string) $admin['first_name'].' '.$admin['last_name']), $reason, $tokenUrl, $tokenUrl, $requestedAt);
                        $request->getSession()->getFlashBag()->add('admin_support_notice', 'La demande de contrôle a été envoyée par e-mail.');
                        return $this->redirect('/administration/statistiques', $request);
                    } catch (\Throwable $exception) {
                        $this->pdo->prepare("UPDATE admin_support_requests SET status = 'email_failed' WHERE token_hash = ?")->execute([hash('sha256', $rawToken)]);
                        $this->errorReporter->report($exception, $request);
                        $error = 'Le courriel n’a pas pu être envoyé. La demande n’est pas active.';
                    }
                }
            }
        }

        return $this->page($request, 'admin_support_request', ['user' => $admin, 'target' => $target, 'reason' => $reason, 'error' => $error]);
    }

    #[Route('/controle-compte/demande/{token}', name: 'admin_support_decision', requirements: ['token' => '[a-f0-9]{64}'], methods: ['GET', 'POST'])]
    public function adminSupportDecision(string $token, Request $request): Response
    {
        $statement = $this->pdo->prepare("SELECT r.*, u.first_name, u.last_name, u.email, a.first_name AS admin_first_name, a.last_name AS admin_last_name FROM admin_support_requests r JOIN users u ON u.id = r.user_id JOIN users a ON a.id = r.admin_user_id WHERE r.token_hash = ? AND r.status = 'pending' AND r.requested_at >= UTC_TIMESTAMP() - INTERVAL 7 DAY");
        $statement->execute([hash('sha256', $token)]);
        $supportRequest = $statement->fetch();
        if (!$supportRequest) return $this->page($request, 'admin_support_decision', ['supportRequest' => null, 'decisionToken' => $token]);
        $notice = null;
        if ($request->isMethod('POST')) {
            $this->checkCsrf($request);
            $decision = (string) $request->request->get('decision', '');
            if (!in_array($decision, ['accept', 'decline'], true)) {
                $notice = 'Choisissez accepter ou refuser la demande.';
            } else {
                $now = new \DateTimeImmutable('now', new \DateTimeZone('UTC'));
                $status = $decision === 'accept' ? 'accepted' : 'declined';
                $expiresAt = null;
                if ($decision === 'accept') {
                    $hour = (int) $now->setTimezone(new \DateTimeZone('Europe/Paris'))->format('G');
                    $expiresAt = $now->modify(($hour >= 5 && $hour < 22 ? '+5 hours' : '+12 hours'))->format('Y-m-d H:i:s');
                }
                $decisionUpdate = $this->pdo->prepare('UPDATE admin_support_requests SET status = ?, decision_at = ?, consent_expires_at = ? WHERE id = ? AND status = \'pending\'');
                $decisionUpdate->execute([$status, $now->format('Y-m-d H:i:s'), $expiresAt, (int) $supportRequest['id']]);
                if ($decisionUpdate->rowCount() !== 1) {
                    $supportRequest = null;
                    $notice = 'Cette demande a déjà reçu une réponse ou a expiré.';
                    return $this->page($request, 'admin_support_decision', ['supportRequest' => null, 'decisionToken' => $token, 'notice' => $notice]);
                }
                if ($decision === 'accept') {
                    $expiryParis = (new \DateTimeImmutable($expiresAt, new \DateTimeZone('UTC')))->setTimezone(new \DateTimeZone('Europe/Paris'))->format('d/m/Y à H\hi');
                    try {
                        $this->mailer->sendAdminSupportAccepted($this->administratorEmail(), trim($supportRequest['first_name'].' '.$supportRequest['last_name']), (string) $supportRequest['email'], (string) $supportRequest['reason'], $expiryParis);
                        $notice = 'Vous avez accepté la demande. L’administrateur a été informé et devra démarrer le contrôle avant son expiration.';
                    } catch (\Throwable $exception) {
                        $this->errorReporter->report($exception, $request);
                        $notice = 'Votre acceptation est enregistrée. L’administrateur n’a pas pu être averti par e-mail ; il verra votre réponse dans son administration.';
                    }
                } else {
                    $notice = 'Vous avez refusé la demande. Aucun accès ne sera accordé.';
                }
                if ($decision === 'decline') {
                    try {
                        $this->mailer->sendAdminSupportDeclined($this->administratorEmail(), trim($supportRequest['first_name'].' '.$supportRequest['last_name']), (string) $supportRequest['email'], (string) $supportRequest['reason']);
                    } catch (\Throwable $exception) {
                        $this->errorReporter->report($exception, $request);
                    }
                }
                $supportRequest['status'] = $status;
            }
        }

        return $this->page($request, 'admin_support_decision', ['supportRequest' => $supportRequest, 'notice' => $notice, 'decisionToken' => $token]);
    }

    #[Route('/administration/controle/demarrer/{requestId}', name: 'admin_support_start', requirements: ['requestId' => '\\d+'], methods: ['POST'])]
    public function adminSupportStart(int $requestId, Request $request): Response
    {
        $admin = $this->requireUser($request);
        if ($admin instanceof Response) return $admin;
        if (!$this->isNewsletterAdmin($admin)) return new Response('Page introuvable.', 404);
        $this->checkCsrf($request);
        $statement = $this->pdo->prepare("SELECT id FROM admin_support_requests WHERE id = ? AND admin_user_id = ? AND status = 'accepted' AND consent_expires_at > UTC_TIMESTAMP()");
        $statement->execute([$requestId, (int) $admin['id']]);
        if (!$statement->fetchColumn()) {
            $request->getSession()->getFlashBag()->add('admin_support_notice', 'L’autorisation a expiré ou n’est plus disponible.');
            return $this->redirect('/administration', $request);
        }
        $active = $this->pdo->prepare("SELECT id FROM admin_support_requests WHERE admin_user_id = ? AND status = 'active' LIMIT 1");
        $active->execute([(int) $admin['id']]);
        if ($active->fetchColumn()) {
            $request->getSession()->getFlashBag()->add('admin_support_notice', 'Un contrôle est déjà actif dans cette session.');
            return $this->redirect('/administration', $request);
        }
        $start = $this->pdo->prepare("UPDATE admin_support_requests SET status = 'active', started_at = UTC_TIMESTAMP() WHERE id = ? AND admin_user_id = ? AND status = 'accepted' AND consent_expires_at > UTC_TIMESTAMP()");
        $start->execute([$requestId, (int) $admin['id']]);
        if ($start->rowCount() !== 1) {
            $request->getSession()->getFlashBag()->add('admin_support_notice', 'L’autorisation a expiré avant le démarrage du contrôle.');
            return $this->redirect('/administration', $request);
        }
        $request->getSession()->set('admin_support_request_id', $requestId);
        return $this->redirect('/tableau-de-bord', $request);
    }

    #[Route('/administration/controle/arreter', name: 'admin_support_stop', methods: ['POST'])]
    public function adminSupportStop(Request $request): Response
    {
        $this->checkCsrf($request);
        $session = $request->getSession();
        $requestId = (int) $session->get('admin_support_request_id', 0);
        $adminId = (int) $session->get('user_id', 0);
        if ($requestId > 0 && $this->isAdminSupportOwner($requestId, $adminId)) {
            $this->finishAdminSupport($requestId, 'completed', false, $request);
        }
        $session->remove('admin_support_request_id');
        return $this->redirect('/administration', $request);
    }

    #[Route('/mon-compte/controle', name: 'account_support_control', methods: ['GET'])]
    public function accountSupportControl(Request $request): Response
    {
        $user = $this->requireUser($request);
        if ($user instanceof Response) return $user;
        $active = $this->activeAdminSupportForUser((int) $user['id'], $request) ?? $this->acceptedAdminSupportForUser((int) $user['id']);
        return $this->page($request, 'account_support_control', ['user' => $user, 'activeSupportRequest' => $active]);
    }

    #[Route('/mon-compte/controle/retirer-accord', name: 'account_support_withdraw', methods: ['POST'])]
    public function accountSupportWithdraw(Request $request): Response
    {
        $user = $this->requireUser($request);
        if ($user instanceof Response) return $user;
        $this->checkCsrf($request);
        $support = $this->acceptedAdminSupportForUser((int) $user['id']);
        if ($support) {
            $this->pdo->prepare("UPDATE admin_support_requests SET status = 'revoked' WHERE id = ? AND user_id = ? AND status = 'accepted'")
                ->execute([(int) $support['id'], (int) $user['id']]);
            try {
                $this->mailer->sendAdminSupportConsentWithdrawn($this->administratorEmail(), trim($user['first_name'].' '.$user['last_name']), (string) $user['email'], (string) $support['reason']);
            } catch (\Throwable $exception) {
                $this->errorReporter->report($exception, $request);
            }
        }
        return $this->redirect('/mon-compte', $request);
    }

    #[Route('/mon-compte/controle/etat', name: 'account_support_status', methods: ['GET'])]
    public function accountSupportStatus(Request $request): Response
    {
        $user = $this->requireUser($request);
        if ($user instanceof Response) return $user;
        $active = $this->activeAdminSupportForUser((int) $user['id'], $request);
        if (!$active) return $this->json(['active' => false, 'events' => []]);
        $events = $this->supportEvents((int) $active['id']);
        return $this->json(['active' => true, 'events' => $events, 'endsAt' => strtotime((string) $active['consent_expires_at'])]);
    }

    #[Route('/mon-compte/controle/interrompre', name: 'account_support_interrupt', methods: ['POST'])]
    public function accountSupportInterrupt(Request $request): Response
    {
        $user = $this->requireUser($request);
        if ($user instanceof Response) return $user;
        $this->checkCsrf($request);
        $active = $this->activeAdminSupportForUser((int) $user['id'], $request);
        if ($active) {
            $this->finishAdminSupport((int) $active['id'], 'interrupted', true, $request);
        }
        return $this->redirect('/mon-compte', $request);
    }

    #[Route('/administration/statistiques', name: 'admin_statistics', methods: ['GET'])]
    public function adminStatistics(Request $request): Response
    {
        $user = $this->requireUser($request);
        if ($user instanceof Response) return $user;
        if (!$this->isNewsletterAdmin($user)) return new Response('Page introuvable.', 404);

        $stats = [
            'calendar_count' => (int) $this->pdo->query('SELECT COUNT(*) FROM calendars')->fetchColumn(),
            'paid_order_count' => (int) $this->pdo->query("SELECT COUNT(*) FROM orders o WHERE o.payment_status = 'paid' AND o.status NOT IN ('cancelled','refunded') AND NOT EXISTS (SELECT 1 FROM payments p LEFT JOIN payment_order_allocations pa ON pa.payment_id = p.id WHERE (p.order_id = o.id OR pa.order_id = o.id) AND p.provider IN ('stripe_test','promo_free') AND p.status = 'succeeded')")->fetchColumn(),
            'test_order_count' => (int) $this->pdo->query("SELECT COUNT(DISTINCT p.order_id) FROM payments p JOIN orders o ON o.id = p.order_id WHERE p.provider = 'stripe_test' AND p.status = 'succeeded' AND o.status NOT IN ('cancelled','refunded')")->fetchColumn(),
            'pending_order_count' => (int) $this->pdo->query("SELECT COUNT(*) FROM orders WHERE payment_status <> 'paid' AND payment_status NOT IN ('cancelled','refunded') AND status NOT IN ('cancelled','refunded')")->fetchColumn(),
            'paid_revenue_cents' => (int) $this->pdo->query("SELECT COALESCE(SUM(o.total_cents),0) FROM orders o WHERE o.payment_status = 'paid' AND o.status NOT IN ('cancelled','refunded') AND NOT EXISTS (SELECT 1 FROM payments p LEFT JOIN payment_order_allocations pa ON pa.payment_id = p.id WHERE (p.order_id = o.id OR pa.order_id = o.id) AND p.provider IN ('stripe_test','promo_free') AND p.status = 'succeeded')")->fetchColumn(),
            'test_revenue_cents' => (int) $this->pdo->query("SELECT COALESCE(SUM(p.amount_cents),0) FROM payments p WHERE p.provider = 'stripe_test' AND p.status = 'succeeded'")->fetchColumn(),
            'forecast_revenue_cents' => (int) $this->pdo->query("SELECT COALESCE(SUM(o.total_cents),0) FROM orders o WHERE o.status NOT IN ('cancelled','refunded') AND o.payment_status NOT IN ('cancelled','refunded') AND NOT EXISTS (SELECT 1 FROM payments p LEFT JOIN payment_order_allocations pa ON pa.payment_id = p.id WHERE (p.order_id = o.id OR pa.order_id = o.id) AND p.provider IN ('stripe_test','promo_free') AND p.status = 'succeeded')")->fetchColumn(),
            'outstanding_revenue_cents' => (int) $this->pdo->query("SELECT COALESCE(SUM(o.total_cents),0) FROM orders o WHERE o.payment_status <> 'paid' AND o.payment_status NOT IN ('cancelled','refunded') AND o.status NOT IN ('cancelled','refunded') AND NOT EXISTS (SELECT 1 FROM payments p LEFT JOIN payment_order_allocations pa ON pa.payment_id = p.id WHERE (p.order_id = o.id OR pa.order_id = o.id) AND p.provider IN ('stripe_test','promo_free') AND p.status = 'succeeded')")->fetchColumn(),
            'active_subscriber_count' => (int) $this->pdo->query('SELECT COUNT(*) FROM newsletter_subscribers WHERE is_active = 1')->fetchColumn(),
        ];
        $planStats = $this->pdo->query("SELECT c.plan, COUNT(*) AS calendar_count FROM calendars c JOIN order_items oi ON oi.id = c.order_item_id JOIN orders o ON o.id = oi.order_id WHERE o.payment_status = 'paid' AND o.status NOT IN ('cancelled','refunded') AND NOT EXISTS (SELECT 1 FROM payments p LEFT JOIN payment_order_allocations pa ON pa.payment_id = p.id WHERE (p.order_id = o.id OR pa.order_id = o.id) AND p.provider IN ('stripe_test','promo_free') AND p.status = 'succeeded') GROUP BY c.plan ORDER BY c.plan")->fetchAll();
        $userCalendarStats = $this->pdo->query("SELECT u.id AS user_id, u.first_name, u.last_name, u.email, (SELECT COUNT(*) FROM lottery_tickets lt WHERE lt.user_id = u.id AND lt.source = 'lottery') AS lottery_ticket_count, (SELECT COUNT(*) FROM lottery_tickets cb WHERE cb.user_id = u.id AND cb.source = 'chest_bonus') AS lottery_bonus_count, COUNT(DISTINCT c.id) AS total_calendar_count, COUNT(DISTINCT CASE WHEN o.id IS NOT NULL AND o.payment_status NOT IN ('paid','cancelled','refunded') AND o.status NOT IN ('cancelled','refunded') THEN c.id END) AS pending_calendar_count, COUNT(DISTINCT CASE WHEN o.id IS NOT NULL AND o.payment_status = 'paid' AND o.status NOT IN ('cancelled','refunded') AND EXISTS (SELECT 1 FROM payments p LEFT JOIN payment_order_allocations pa ON pa.payment_id = p.id WHERE p.provider = 'stripe' AND p.status = 'succeeded' AND (p.order_id = o.id OR pa.order_id = o.id)) THEN c.id END) AS paid_calendar_count FROM users u LEFT JOIN calendars c ON c.user_id = u.id LEFT JOIN order_items oi ON oi.id = c.order_item_id LEFT JOIN orders o ON o.id = oi.order_id AND o.user_id = u.id GROUP BY u.id, u.first_name, u.last_name, u.email ORDER BY u.last_name, u.first_name, u.email")->fetchAll();
        $aiUsage = $this->pdo->query("SELECT t.created_at, t.calendar_id, t.feature, t.model, t.input_tokens, t.output_tokens, t.estimated_cost_usd_micros, u.email FROM ai_credit_transactions t JOIN users u ON u.id = t.user_id WHERE t.event_type = 'usage_detail' ORDER BY t.id DESC LIMIT 30")->fetchAll();
        $aiCostEstimateUsdMicros = (int) $this->pdo->query("SELECT COALESCE(SUM(estimated_cost_usd_micros),0) FROM ai_credit_transactions WHERE event_type = 'usage_detail'")->fetchColumn();

        return $this->page($request, 'admin_statistics', compact('user', 'stats', 'planStats', 'userCalendarStats', 'aiUsage', 'aiCostEstimateUsdMicros'));
    }

    #[Route('/administration/paiements', name: 'admin_payments', methods: ['GET'])]
    public function adminPayments(Request $request): Response
    {
        $user = $this->requireUser($request);
        if ($user instanceof Response) return $user;
        if (!$this->isNewsletterAdmin($user)) return new Response('Page introuvable.', 404);

        $paymentRows = $this->pdo->query("SELECT p.id AS payment_id, o.id AS order_id, p.provider, p.status AS payment_attempt_status, COALESCE(pa.amount_cents, p.amount_cents, o.total_cents) AS amount_cents, COALESCE(p.currency, o.currency) AS currency, p.failure_code, p.promotion_code, COALESCE(p.created_at, o.created_at) AS payment_created_at, p.paid_at, o.user_id, o.order_reference, o.payment_status, o.buyer_first_name, o.buyer_last_name, o.buyer_email, o.total_cents, u.first_name AS account_first_name, u.last_name AS account_last_name, u.email AS account_email, (SELECT pn.status FROM payment_notifications pn WHERE pn.payment_id = p.id AND pn.outcome = 'succeeded') AS success_email_status, (SELECT i.status FROM invoices i WHERE i.order_id = o.id ORDER BY i.id DESC LIMIT 1) AS invoice_status FROM orders o JOIN users u ON u.id = o.user_id LEFT JOIN payments p ON p.order_id = o.id OR p.id IN (SELECT payment_id FROM payment_order_allocations WHERE order_id = o.id) LEFT JOIN payment_order_allocations pa ON pa.payment_id = p.id AND pa.order_id = o.id ORDER BY u.last_name, u.first_name, u.email, o.created_at DESC, p.id DESC")->fetchAll();

        $paymentUsers = [];
        foreach ($paymentRows as $payment) {
            $userId = (int) $payment['user_id'];
            $orderId = (int) $payment['order_id'];
            $paymentUsers[$userId] ??= [
                'first_name' => $payment['account_first_name'],
                'last_name' => $payment['account_last_name'],
                'email' => $payment['account_email'],
                'orders' => [],
            ];
            $paymentUsers[$userId]['orders'][$orderId] ??= [];
            $paymentUsers[$userId]['orders'][$orderId][] = $payment;
        }

        foreach ($paymentUsers as &$paymentUser) {
            foreach ($paymentUser['orders'] as &$attempts) {
                $paidAttempts = array_values(array_filter($attempts, static fn(array $attempt): bool => $attempt['payment_status'] === 'paid' && $attempt['payment_attempt_status'] === 'succeeded' && $attempt['provider'] === 'stripe'));
                $promoPaidAttempts = array_values(array_filter($attempts, static fn(array $attempt): bool => $attempt['payment_status'] === 'paid' && $attempt['payment_attempt_status'] === 'succeeded' && $attempt['provider'] === 'promo_free'));
                $activeAttempts = array_values(array_filter($attempts, static fn(array $attempt): bool => in_array($attempt['payment_attempt_status'], ['creating', 'checkout_open'], true)));
                if ($paidAttempts !== []) {
                    $attempts = [$paidAttempts[0]];
                } elseif ($promoPaidAttempts !== []) {
                    $attempts = [$promoPaidAttempts[0]];
                } elseif ($activeAttempts !== []) {
                    $attempts = [$activeAttempts[0]];
                } else {
                    $attempts = [$attempts[0]];
                }
                $attempts = $attempts[0];
            }
            unset($attempts);
            uasort($paymentUser['orders'], static fn(array $left, array $right): int => strcmp((string) $right['payment_created_at'], (string) $left['payment_created_at']));
        }
        unset($paymentUser);

        return $this->page($request, 'admin_payments', ['user' => $user, 'paymentUsers' => $paymentUsers]);
    }

    #[Route('/administration/maintenance', name: 'admin_site_maintenance', methods: ['GET', 'POST'])]
    public function adminSiteMaintenance(Request $request): Response
    {
        $user = $this->requireUser($request);
        if ($user instanceof Response) return $user;
        if (!$this->isNewsletterAdmin($user)) return new Response('Page introuvable.', 404);

        $notice = null;
        $error = null;
        if ($request->isMethod('POST')) {
            $this->checkCsrf($request);
            try {
                $state = $this->siteMaintenance->state() ?? [];
                $action = (string) $request->request->get('action', '');
                if ($action === 'start') {
                    if (!empty($state['active'])) throw new \InvalidArgumentException('Une maintenance est déjà en cours.');
                    $reason = trim((string) $request->request->get('reason', ''));
                    $endInput = trim((string) $request->request->get('ends_at', ''));
                    $access = (string) $request->request->get('access', '');
                    $end = \DateTimeImmutable::createFromFormat('!Y-m-d\\TH:i', $endInput, new \DateTimeZone('Europe/Paris'));
                    if ($reason === '' || mb_strlen($reason) > 500) throw new \InvalidArgumentException('Indiquez une raison de 1 à 500 caractères.');
                    if (!$end || $end->format('Y-m-d\\TH:i') !== $endInput || $end->getTimestamp() <= time()) throw new \InvalidArgumentException('Choisissez une heure de fin située dans le futur.');
                    if (!in_array($access, ['block_recipients', 'allow_recipients'], true)) throw new \InvalidArgumentException('Choisissez si les destinataires peuvent consulter leur calendrier pendant la maintenance.');
                    $this->siteMaintenance->write(['active' => true, 'started_at' => time(), 'ends_at' => $end->getTimestamp(), 'reason' => $reason, 'access' => $access, 'updates' => []]);
                    $notice = 'La maintenance est lancée. Les visiteurs seront informés et redirigés automatiquement à la reprise.';
                } elseif ($action === 'add_update') {
                    if (empty($state['active'])) throw new \InvalidArgumentException('Aucune maintenance n’est en cours.');
                    $message = trim((string) $request->request->get('update', ''));
                    if ($message === '' || mb_strlen($message) > 500) throw new \InvalidArgumentException('Indiquez une mise à jour de 1 à 500 caractères.');
                    $state['updates'][] = ['message' => $message, 'at' => (new \DateTimeImmutable('now', new \DateTimeZone('Europe/Paris')))->format('d/m/Y H:i')];
                    $state['active'] = true;
                    $this->siteMaintenance->write($state);
                    $notice = 'La mise à jour a été ajoutée à la page de maintenance.';
                } elseif ($action === 'stop') {
                    if (empty($state['active'])) throw new \InvalidArgumentException('Aucune maintenance n’est en cours.');
                    $state['active'] = false;
                    $state['ended_at'] = time();
                    $this->siteMaintenance->write($state);
                    $notice = 'La maintenance est terminée. Les visiteurs seront redirigés automatiquement.';
                } else {
                    throw new \InvalidArgumentException('Action inconnue.');
                }
            } catch (\InvalidArgumentException $exception) {
                $error = $exception->getMessage();
            } catch (\Throwable $exception) {
                $error = 'Impossible d’enregistrer la maintenance. Réessayez.';
                $this->errorReporter->report($exception, $request, 500);
            }
        }

        $state = $this->siteMaintenance->state();
        $activeTab = (string) $request->query->get('onglet', !empty($state['active']) ? 'active' : 'create');
        if (!in_array($activeTab, ['active', 'create'], true)) $activeTab = 'create';
        return $this->page($request, 'admin_site_maintenance', compact('user', 'state', 'activeTab', 'notice', 'error'));
    }

    #[Route('/administration/remboursements', name: 'admin_refunds', methods: ['GET', 'POST'])]
    public function adminRefunds(Request $request): Response
    {
        $user = $this->requireUser($request);
        if ($user instanceof Response) return $user;
        if (!$this->isNewsletterAdmin($user)) return new Response('Page introuvable.', 404);

        $notice = null;
        $error = null;
        if ($request->isMethod('POST')) {
            $this->checkCsrf($request);
            $action = (string) $request->request->get('action', 'create');
            try {
                if ($action === 'notify_initiated') {
                    $refundId = filter_var($request->request->get('refund_id'), FILTER_VALIDATE_INT);
                    if (!$refundId || $refundId < 1) throw new InvalidArgumentException('Demande de remboursement introuvable.');
                    $statement = $this->pdo->prepare("SELECT r.*, o.order_reference, o.buyer_email, o.buyer_first_name FROM refund_requests r JOIN orders o ON o.id = r.order_id WHERE r.id = ? AND r.status = 'pending'");
                    $statement->execute([$refundId]);
                    $refund = $statement->fetch();
                    if (!$refund) throw new InvalidArgumentException('Ce remboursement a déjà été traité ou n’existe plus.');
                    $claim = $this->pdo->prepare("UPDATE refund_requests SET status = 'sending' WHERE id = ? AND status = 'pending'");
                    $claim->execute([$refundId]);
                    if ($claim->rowCount() !== 1) throw new InvalidArgumentException('Cette demande est déjà en cours de traitement.');
                    try {
                        $this->mailer->sendRefundInitiated((string) $refund['buyer_email'], (string) $refund['buyer_first_name'], (string) $refund['order_reference'], (int) $refund['amount_cents']);
                    } catch (\Throwable $mailException) {
                        $this->pdo->prepare("UPDATE refund_requests SET status = 'pending' WHERE id = ? AND status = 'sending'")->execute([$refundId]);
                        throw $mailException;
                    }
                    $this->pdo->prepare("UPDATE refund_requests SET status = 'initiated', approved_at = CURRENT_TIMESTAMP, initiated_at = CURRENT_TIMESTAMP, notification_sent_at = CURRENT_TIMESTAMP WHERE id = ? AND status = 'sending'")->execute([$refundId]);
                    $notice = 'Le remboursement est marqué comme déclenché et l’e-mail de confirmation a été envoyé.';
                } elseif ($action === 'create') {
                    $orderId = filter_var($request->request->get('order_id'), FILTER_VALIDATE_INT);
                    $paymentId = filter_var($request->request->get('payment_id'), FILTER_VALIDATE_INT);
                    $rawAmount = trim((string) $request->request->get('amount', ''));
                    $dueDate = trim((string) $request->request->get('scheduled_for', ''));
                    if (!$orderId || !$paymentId || !preg_match('/^\d{1,7}(?:[.,]\d{1,2})?$/', $rawAmount)) throw new \InvalidArgumentException('Choisissez une commande et indiquez un montant valide.');
                    $amountCents = (int) round((float) str_replace(',', '.', $rawAmount) * 100);
                    $parsedDate = \DateTimeImmutable::createFromFormat('!Y-m-d', $dueDate);
                    if (!$parsedDate || $parsedDate->format('Y-m-d') !== $dueDate) throw new \InvalidArgumentException('Indiquez une date de remboursement valide.');
                    if ($amountCents < 1) throw new \InvalidArgumentException('Le montant du remboursement doit être supérieur à 0 €.');

                    $this->pdo->beginTransaction();
                    try {
                        $paymentQuery = $this->pdo->prepare("SELECT p.id, p.amount_cents, p.refunded_cents, o.id AS order_id, o.user_id, COALESCE(a.amount_cents, p.amount_cents) AS order_paid_cents FROM payments p JOIN orders o ON o.id = ? LEFT JOIN payment_order_allocations a ON a.payment_id = p.id AND a.order_id = o.id WHERE p.id = ? AND p.status = 'succeeded' AND p.provider = 'stripe' AND o.payment_status = 'paid' AND o.status NOT IN ('cancelled','refunded') AND (a.order_id IS NOT NULL OR p.order_id = o.id) FOR UPDATE");
                        $paymentQuery->execute([$orderId, $paymentId]);
                        $payment = $paymentQuery->fetch();
                        if (!$payment) throw new \InvalidArgumentException('La commande ne possède pas de paiement Stripe réel confirmé.');
                        $reservedQuery = $this->pdo->prepare("SELECT COALESCE(SUM(amount_cents),0) FROM refund_requests WHERE payment_id = ? AND status IN ('pending','initiated')");
                        $reservedQuery->execute([$paymentId]);
                        $reservedForPayment = (int) $reservedQuery->fetchColumn();
                        $orderReservedQuery = $this->pdo->prepare("SELECT COALESCE(SUM(amount_cents),0) FROM refund_requests WHERE payment_id = ? AND order_id = ? AND status IN ('pending','initiated')");
                        $orderReservedQuery->execute([$paymentId, $orderId]);
                        $reservedForOrder = (int) $orderReservedQuery->fetchColumn();
                        $remaining = min((int) $payment['order_paid_cents'] - $reservedForOrder, (int) $payment['amount_cents'] - (int) $payment['refunded_cents'] - $reservedForPayment);
                        if ($amountCents > $remaining) throw new \InvalidArgumentException('Le montant dépasse le solde remboursable de cette commande ('.number_format(max(0, $remaining) / 100, 2, ',', ' ').' €).');
                        $this->pdo->prepare("INSERT INTO refund_requests (payment_id, order_id, requested_by_user_id, amount_cents, scheduled_for, created_by_user_id) VALUES (?, ?, ?, ?, ?, ?)")->execute([$paymentId, $orderId, (int) $payment['user_id'], $amountCents, $dueDate, (int) $user['id']]);
                        $this->pdo->commit();
                    } catch (\Throwable $exception) {
                        if ($this->pdo->inTransaction()) $this->pdo->rollBack();
                        throw $exception;
                    }
                    $notice = 'La demande de remboursement a été ajoutée à la liste.';
                } else {
                    throw new \InvalidArgumentException('Action inconnue.');
                }
            } catch (\InvalidArgumentException $exception) {
                $error = $exception->getMessage();
            } catch (\Throwable $exception) {
                $error = 'L’opération a échoué. Vérifiez le paiement et réessayez.';
                $this->errorReporter->report($exception, $request, 500);
            }
        }

        $orders = $this->pdo->query("SELECT o.id AS order_id, o.order_reference, o.buyer_first_name, o.buyer_last_name, o.buyer_email, p.id AS payment_id, p.amount_cents, p.refunded_cents, COALESCE(a.amount_cents, p.amount_cents) AS order_paid_cents, p.currency, (SELECT COALESCE(SUM(rr.amount_cents),0) FROM refund_requests rr WHERE rr.payment_id = p.id AND rr.status IN ('pending','initiated')) AS reserved_payment_cents, (SELECT COALESCE(SUM(rr.amount_cents),0) FROM refund_requests rr WHERE rr.payment_id = p.id AND rr.order_id = o.id AND rr.status IN ('pending','initiated')) AS reserved_order_cents FROM orders o JOIN payments p ON (p.order_id = o.id OR EXISTS (SELECT 1 FROM payment_order_allocations ax WHERE ax.payment_id = p.id AND ax.order_id = o.id)) LEFT JOIN payment_order_allocations a ON a.payment_id = p.id AND a.order_id = o.id WHERE o.payment_status = 'paid' AND o.status NOT IN ('cancelled','refunded') AND p.provider = 'stripe' AND p.status = 'succeeded' ORDER BY p.paid_at DESC, o.id DESC")->fetchAll();
        $orders = array_values(array_filter($orders, static fn (array $payment): bool => min((int) $payment['order_paid_cents'] - (int) $payment['reserved_order_cents'], (int) $payment['amount_cents'] - (int) $payment['refunded_cents'] - (int) $payment['reserved_payment_cents']) > 0));
        $refunds = $this->pdo->query('SELECT r.id, r.order_id, r.payment_id, r.amount_cents, r.requested_at, r.scheduled_for, r.status, r.approved_at, r.initiated_at, r.notification_sent_at, o.order_reference, o.buyer_first_name, o.buyer_last_name, o.buyer_email FROM refund_requests r JOIN orders o ON o.id = r.order_id ORDER BY FIELD(r.status, \'pending\', \'initiated\', \'cancelled\'), r.scheduled_for, r.id DESC')->fetchAll();

        return $this->page($request, 'admin_refunds', compact('user', 'orders', 'refunds', 'notice', 'error'));
    }

    #[Route('/administration/codes-promo', name: 'admin_promo_codes', methods: ['GET', 'POST'])]
    public function adminPromoCodes(Request $request): Response
    {
        $user = $this->requireUser($request);
        if ($user instanceof Response) return $user;
        if (!$this->isNewsletterAdmin($user)) return new Response('Page introuvable.', 404);

        $notice = null;
        $error = null;
        if ($request->isMethod('POST')) {
            $this->checkCsrf($request);
            try {
                if ($request->request->get('action') === 'toggle') {
                    $this->promoCodes->adminToggle((int) $request->request->get('promo_id'));
                    $notice = 'Le statut du code promotionnel a été mis à jour.';
                } else {
                    $this->promoCodes->adminCreate($request->request->all(), (int) $user['id']);
                    $notice = 'Le code promotionnel a été créé.';
                }
            } catch (\InvalidArgumentException $exception) {
                $error = $exception->getMessage();
            }
        }

        $codes = $this->promoCodes->adminList();
        return $this->page($request, 'admin_promo_codes', compact('user', 'codes', 'notice', 'error'));
    }

    #[Route('/administration/paiements/{orderId}/facture', name: 'admin_invoice_prepare', requirements: ['orderId' => '\\d+'], methods: ['GET'])]
    public function adminInvoicePrepare(int $orderId, Request $request): Response
    {
        $user = $this->requireUser($request);
        if ($user instanceof Response) return $user;
        if (!$this->isNewsletterAdmin($user)) return new Response('Page introuvable.', 404);

        $query = $this->pdo->prepare("SELECT o.* FROM orders o WHERE o.id = ? AND o.payment_status = 'paid' AND o.status NOT IN ('cancelled','refunded')");
        $query->execute([$orderId]);
        $order = $query->fetch();
        if (!$order) return new Response('Facture disponible uniquement pour une commande payée.', 404);
        $query = $this->pdo->prepare('SELECT description, quantity, unit_price_cents, total_cents FROM order_items WHERE order_id = ? ORDER BY id');
        $query->execute([$orderId]);
        $items = $query->fetchAll();
        $query = $this->pdo->prepare("SELECT p.provider, COALESCE(a.amount_cents, p.amount_cents) AS amount_cents, GREATEST(0, ? - COALESCE(a.amount_cents, p.amount_cents)) AS discount_cents, p.promotion_code FROM payments p LEFT JOIN payment_order_allocations a ON a.payment_id = p.id AND a.order_id = ? WHERE (p.order_id = ? OR a.order_id = ?) AND p.status = 'succeeded' ORDER BY p.id DESC LIMIT 1");
        $query->execute([(int) $order['total_cents'], $orderId, $orderId, $orderId]);
        $payment = $query->fetch() ?: ['provider' => '', 'amount_cents' => (int) $order['total_cents'], 'discount_cents' => 0, 'promotion_code' => ''];

        return $this->page($request, 'admin_invoice_prepare', [
            'user' => $user, 'order' => $order, 'items' => $items, 'isTestPayment' => $payment['provider'] === 'stripe_test',
            'amountDueCents' => (int) $payment['amount_cents'], 'discountCents' => (int) $payment['discount_cents'], 'promotionCode' => (string) $payment['promotion_code'],
        ]);
    }

    #[Route('/administration/outils', name: 'admin_tools', methods: ['GET'])]
    public function adminTools(Request $request): Response
    {
        $user = $this->requireUser($request);
        if ($user instanceof Response) return $user;
        if (!$this->isNewsletterAdmin($user)) return new Response('Page introuvable.', 404);
        $scheduledInvitations = $this->pdo->query("SELECT id, recipient_first_name, recipient_email, owner_name, scheduled_at, status, error_message FROM scheduled_calendar_invitations WHERE status IN ('queued','sending') ORDER BY scheduled_at, id")->fetchAll();
        $queuedInvitationCount = count(array_filter($scheduledInvitations, static fn (array $invitation): bool => $invitation['status'] === 'queued'));
        $paymentTestMode = $this->stripePayments->mode() === 'test';
        $betaTesters = $paymentTestMode ? $this->pdo->query('SELECT bt.user_id, bt.created_at, bt.invitation_sent_at, bt.status, bt.accepted_at, (SELECT submitted_at FROM payment_beta_feedback f WHERE f.user_id = bt.user_id) AS feedback_submitted_at, u.first_name, u.last_name, u.email, COUNT(DISTINCT c.id) AS calendar_count FROM payment_beta_testers bt JOIN users u ON u.id = bt.user_id LEFT JOIN calendars c ON c.user_id = u.id GROUP BY bt.user_id, bt.created_at, bt.invitation_sent_at, bt.status, bt.accepted_at, u.first_name, u.last_name, u.email ORDER BY bt.created_at DESC')->fetchAll() : [];
        $betaReport = $paymentTestMode ? $this->pdo->query('SELECT report, created_at, emailed_at, error_message FROM payment_beta_reports WHERE id = 1')->fetch() : false;
        $maintenanceResult = $request->getSession()->getFlashBag()->get('admin_maintenance');

        return $this->page($request, 'admin_tools', [
            'user' => $user, 'scheduledInvitations' => $scheduledInvitations, 'queuedInvitationCount' => $queuedInvitationCount,
            'paymentTestMode' => $paymentTestMode, 'betaTesters' => $betaTesters, 'betaReport' => $betaReport ?: null,
            'invitationsSent' => $request->query->has('invitations_sent') ? (int) $request->query->get('invitations_sent') : null,
            'invitationsFailed' => (int) $request->query->get('invitations_failed', 0),
            'betaFeedback' => $request->getSession()->getFlashBag()->get('payment_beta')[0] ?? null,
            'maintenanceResult' => $maintenanceResult ? $maintenanceResult[array_key_last($maintenanceResult)] : null,
        ]);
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
        $aiPrompt = '';
        $maintenanceResult = $request->getSession()->getFlashBag()->get('admin_maintenance');
        $aiBalance = $this->aiCredits->syncProCalendarGrants((int) $user['id']);
        if ($request->query->get('result') === 'draft') $notice = 'Brouillon enregistré dans la base de données.';
        if ($request->query->get('result') === 'empty') $notice = 'Newsletter enregistrée. Aucun abonné actif ne la recevra pour le moment.';
        if ($request->query->has('sent')) $notice = sprintf('Envoi terminé : %d courriel(s) envoyé(s), %d échec(s).', (int) $request->query->get('sent'), (int) $request->query->get('failed', 0));
        if ($request->query->has('invitations_sent')) $notice = sprintf("Envoi termin\u{00e9} : %d invitation(s) envoy\u{00e9}e(s), %d\u{00a0}\u{00e9}chec(s).", (int) $request->query->get('invitations_sent'), (int) $request->query->get('invitations_failed', 0));
        if ($request->isMethod('POST')) {
            $this->checkCsrf($request);
            $subject = trim((string) $request->request->get('subject'));
            $message = trim((string) $request->request->get('message'));
            $aiPrompt = trim((string) $request->request->get('ai_prompt'));
            $draftSubject = $subject;
            $draftMessage = $message;
            $action = (string) $request->request->get('action', 'draft');
            if ($action === 'ai_draft') {
                if ($aiPrompt === '' || mb_strlen($aiPrompt) > 2000) {
                    $error = 'Décrivez le sujet de la newsletter (2 000 caractères maximum).';
                } elseif (!$this->aiCredits->reserve((int) $user['id'], 1, 'newsletter_draft')) {
                    $error = 'Crédits IA insuffisants. La recharge sera disponible avec le paiement en ligne.';
                } else {
                    try {
                        $generated = $this->openAi->text('Rédige une newsletter en français pour SurpriCase. Retourne exactement deux parties, sur deux lignes : OBJET: ... puis le texte du message. Ton chaleureux, clair et concis. Ne prétends pas à des fonctionnalités ou offres qui ne sont pas décrites dans la demande.', $aiPrompt);
                        $parts = preg_split('/\R/', $generated['text'], 2) ?: [];
                        if (!empty($parts[0]) && preg_match('/^OBJET\s*:\s*(.+)$/iu', trim($parts[0]), $match)) {
                            $draftSubject = trim($match[1]);
                            $draftMessage = trim($parts[1] ?? '');
                        } else {
                            $draftMessage = $generated['text'];
                        }
                        $this->aiCredits->logUsage((int) $user['id'], 'newsletter_draft', $generated);
                        $aiBalance = $this->aiCredits->balance((int) $user['id']);
                        $notice = 'Brouillon généré. Relisez-le et enregistrez-le avant tout envoi.';
                    } catch (\Throwable $exception) {
                        $this->errorReporter->report($exception, $request, 502);
                        $this->aiCredits->refund((int) $user['id'], 1, 'newsletter_draft');
                        $aiBalance = $this->aiCredits->balance((int) $user['id']);
                        $error = 'La rédaction IA a échoué : '.$exception->getMessage();
                    }
                }
            } elseif ($subject === '' || mb_strlen($subject) > 200 || $message === '') {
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
            'paid_calendar_count' => (int) $this->pdo->query("SELECT COUNT(*) FROM calendars c JOIN order_items oi ON oi.id = c.order_item_id JOIN orders o ON o.id = oi.order_id WHERE o.payment_status = 'paid' AND o.status NOT IN ('cancelled','refunded') AND NOT EXISTS (SELECT 1 FROM payments p LEFT JOIN payment_order_allocations pa ON pa.payment_id = p.id WHERE (p.order_id = o.id OR pa.order_id = o.id) AND p.provider IN ('stripe_test','promo_free') AND p.status = 'succeeded')")->fetchColumn(),
            'paid_order_count' => (int) $this->pdo->query("SELECT COUNT(*) FROM orders o WHERE o.payment_status = 'paid' AND o.status NOT IN ('cancelled','refunded') AND NOT EXISTS (SELECT 1 FROM payments p LEFT JOIN payment_order_allocations pa ON pa.payment_id = p.id WHERE (p.order_id = o.id OR pa.order_id = o.id) AND p.provider IN ('stripe_test','promo_free') AND p.status = 'succeeded')")->fetchColumn(),
            'pending_order_count' => (int) $this->pdo->query("SELECT COUNT(*) FROM orders WHERE payment_status <> 'paid' AND payment_status NOT IN ('cancelled','refunded') AND status NOT IN ('cancelled','refunded')")->fetchColumn(),
            'paid_revenue_cents' => (int) $this->pdo->query("SELECT COALESCE(SUM(o.total_cents),0) FROM orders o WHERE o.payment_status = 'paid' AND o.status NOT IN ('cancelled','refunded') AND NOT EXISTS (SELECT 1 FROM payments p LEFT JOIN payment_order_allocations pa ON pa.payment_id = p.id WHERE (p.order_id = o.id OR pa.order_id = o.id) AND p.provider IN ('stripe_test','promo_free') AND p.status = 'succeeded')")->fetchColumn(),
            'forecast_revenue_cents' => (int) $this->pdo->query("SELECT COALESCE(SUM(o.total_cents),0) FROM orders o WHERE o.status NOT IN ('cancelled','refunded') AND o.payment_status NOT IN ('cancelled','refunded') AND NOT EXISTS (SELECT 1 FROM payments p LEFT JOIN payment_order_allocations pa ON pa.payment_id = p.id WHERE (p.order_id = o.id OR pa.order_id = o.id) AND p.provider IN ('stripe_test','promo_free') AND p.status = 'succeeded')")->fetchColumn(),
            'outstanding_revenue_cents' => (int) $this->pdo->query("SELECT COALESCE(SUM(o.total_cents),0) FROM orders o WHERE o.payment_status <> 'paid' AND o.payment_status NOT IN ('cancelled','refunded') AND o.status NOT IN ('cancelled','refunded') AND NOT EXISTS (SELECT 1 FROM payments p LEFT JOIN payment_order_allocations pa ON pa.payment_id = p.id WHERE (p.order_id = o.id OR pa.order_id = o.id) AND p.provider IN ('stripe_test','promo_free') AND p.status = 'succeeded')")->fetchColumn(),
            'active_subscriber_count' => (int) $this->pdo->query('SELECT COUNT(*) FROM newsletter_subscribers WHERE is_active = 1')->fetchColumn(),
        ];
        $planStats = $this->pdo->query("SELECT c.plan, COUNT(*) AS calendar_count FROM calendars c JOIN order_items oi ON oi.id = c.order_item_id JOIN orders o ON o.id = oi.order_id WHERE o.payment_status = 'paid' AND o.status NOT IN ('cancelled','refunded') AND NOT EXISTS (SELECT 1 FROM payments p LEFT JOIN payment_order_allocations pa ON pa.payment_id = p.id WHERE (p.order_id = o.id OR pa.order_id = o.id) AND p.provider IN ('stripe_test','promo_free') AND p.status = 'succeeded') GROUP BY c.plan ORDER BY c.plan")->fetchAll();
        $campaigns = $this->pdo->query('SELECT id, subject, status, recipient_count, sent_count, failed_count, created_at, sent_at FROM newsletter_campaigns ORDER BY id DESC LIMIT 30')->fetchAll();
        $scheduledInvitations = $this->pdo->query("SELECT id, recipient_first_name, recipient_email, owner_name, scheduled_at, status, error_message FROM scheduled_calendar_invitations WHERE status IN ('queued','sending') ORDER BY scheduled_at, id")->fetchAll();
        $queuedInvitationCount = count(array_filter($scheduledInvitations, static fn (array $invitation): bool => $invitation['status'] === 'queued'));
        $paymentTestMode = $this->stripePayments->mode() === 'test';
        $betaTesters = [];
        if ($paymentTestMode) {
            $betaTesters = $this->pdo->query('SELECT bt.user_id, bt.created_at, bt.invitation_sent_at, bt.status, bt.accepted_at, (SELECT submitted_at FROM payment_beta_feedback f WHERE f.user_id = bt.user_id) AS feedback_submitted_at, u.first_name, u.last_name, u.email, COUNT(DISTINCT c.id) AS calendar_count FROM payment_beta_testers bt JOIN users u ON u.id = bt.user_id LEFT JOIN calendars c ON c.user_id = u.id GROUP BY bt.user_id, bt.created_at, bt.invitation_sent_at, bt.status, bt.accepted_at, u.first_name, u.last_name, u.email ORDER BY bt.created_at DESC')->fetchAll();
        }
        $betaReport = $paymentTestMode ? $this->pdo->query('SELECT report, created_at, emailed_at, error_message FROM payment_beta_reports WHERE id = 1')->fetch() : false;
        $aiUsage = $this->pdo->query("SELECT t.created_at, t.calendar_id, t.feature, t.model, t.input_tokens, t.output_tokens, t.estimated_cost_usd_micros, u.email FROM ai_credit_transactions t JOIN users u ON u.id = t.user_id WHERE t.event_type = 'usage_detail' ORDER BY t.id DESC LIMIT 30")->fetchAll();
        $aiCostEstimateUsdMicros = (int) $this->pdo->query("SELECT COALESCE(SUM(estimated_cost_usd_micros),0) FROM ai_credit_transactions WHERE event_type = 'usage_detail'")->fetchColumn();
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
            'scheduledInvitations' => $scheduledInvitations,
            'queuedInvitationCount' => $queuedInvitationCount,
            'paymentTestMode' => $paymentTestMode,
            'betaTesters' => $betaTesters,
            'betaReport' => $betaReport ?: null,
            'betaFeedback' => $request->getSession()->getFlashBag()->get('payment_beta')[0] ?? null,
            'draftSubject' => $draftSubject,
            'draftMessage' => $draftMessage,
            'aiPrompt' => $aiPrompt,
            'aiBalance' => $aiBalance,
            'canBuyAiCredits' => $this->canBuyAiCredits((int) $user['id']),
            'aiUsage' => $aiUsage,
            'aiCostEstimateUsdMicros' => $aiCostEstimateUsdMicros,
            'maintenanceResult' => $maintenanceResult ? $maintenanceResult[array_key_last($maintenanceResult)] : null,
        ]);
    }

    #[Route('/administration/beta-testeurs/retirer/{userId}', name: 'admin_payment_beta_tester_remove', requirements: ['userId' => '\\d+'], methods: ['POST'])]
    public function removePaymentBetaTester(Request $request, int $userId): Response
    {
        $admin = $this->requireUser($request);
        if ($admin instanceof Response) return $admin;
        if (!$this->isNewsletterAdmin($admin)) return new Response('Page introuvable.', 404);
        $this->checkCsrf($request);
        if ($this->stripePayments->mode() !== 'test') return new Response('La gestion du programme bêta est réservée au mode test Stripe.', 409);

        $statement = $this->pdo->prepare('DELETE FROM payment_beta_testers WHERE user_id = ?');
        $statement->execute([$userId]);
        $message = $statement->rowCount() > 0
            ? 'Le compte a été retiré du programme bêta. Ses commandes et paiements de test restent dans l’historique.'
            : 'Ce compte ne figure déjà plus parmi les bêta-testeurs.';
        $request->getSession()->getFlashBag()->add('payment_beta', ['type' => $statement->rowCount() > 0 ? 'success' : 'info', 'message' => $message]);

        return $this->redirect('/administration/outils', $request);
    }

    #[Route('/administration/beta-testeurs', name: 'admin_payment_beta_testers', methods: ['POST'])]
    public function managePaymentBetaTester(Request $request): Response
    {
        $admin = $this->requireUser($request);
        if ($admin instanceof Response) return $admin;
        if (!$this->isNewsletterAdmin($admin)) return new Response('Page introuvable.', 404);
        $this->checkCsrf($request);
        if ($this->stripePayments->mode() !== 'test') return new Response('La gestion du programme bêta est réservée au mode test Stripe.', 409);

        $action = (string) $request->request->get('action', '');
        $userId = (int) $request->request->get('user_id', 0);
        $flashType = 'success';
        $message = '';

        if ($action === 'add') {
            $email = mb_strtolower(trim((string) $request->request->get('email')));
            if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
                $flashType = 'danger';
                $message = 'Saisissez une adresse e-mail valide.';
            } else {
                $statement = $this->pdo->prepare('SELECT id, first_name FROM users WHERE email = ?');
                $statement->execute([$email]);
                $betaUser = $statement->fetch();
                if (!$betaUser) {
                    $flashType = 'danger';
                    $message = 'Aucun compte ne correspond à cette adresse. La personne doit d’abord créer son compte SurpriCase.';
                } elseif ($this->hasPaymentBetaInvitation((int) $betaUser['id'])) {
                    $flashType = 'warning';
                    $message = 'Cette personne participe déjà au programme bêta.';
                } else {
                    $token = bin2hex(random_bytes(32));
                    $this->pdo->prepare("INSERT INTO payment_beta_testers (user_id, added_by_user_id, status, invitation_token_hash) VALUES (?, ?, 'invited', ?)")->execute([(int) $betaUser['id'], (int) $admin['id'], hash('sha256', $token)]);
                    try {
                        $baseUrl = $request->getSchemeAndHttpHost().rtrim($request->getBasePath(), '/');
                        $invitationUrl = $baseUrl.'/programme-beta/invitation/'.$token;
                        $this->mailer->sendPaymentBetaDecision($email, (string) $betaUser['first_name'], $invitationUrl.'?decision=accept', $invitationUrl.'?decision=decline');
                        $this->pdo->prepare('UPDATE payment_beta_testers SET invitation_sent_at = CURRENT_TIMESTAMP WHERE user_id = ?')->execute([(int) $betaUser['id']]);
                        $message = 'Le compte a été ajouté au programme bêta et l’e-mail d’invitation a été envoyé.';
                    } catch (MailerException $exception) {
                        $this->pdo->prepare('DELETE FROM payment_beta_testers WHERE user_id = ?')->execute([(int) $betaUser['id']]);
                        $flashType = 'warning';
                        $message = 'Le compte participe au programme bêta, mais l’e-mail n’a pas pu être envoyé : '.$exception->getMessage();
                    }
                }
            }
        } elseif ($action === 'remove' && $userId > 0) {
            $this->pdo->prepare('DELETE FROM payment_beta_testers WHERE user_id = ?')->execute([$userId]);
            $message = 'Le compte a été retiré du programme bêta. Ses commandes et paiements de test restent dans l’historique.';
        } elseif ($action === 'reset' && $userId > 0) {
            if (!$this->isPaymentBetaTester($userId)) {
                $flashType = 'danger';
                $message = 'Ce compte ne figure pas parmi les bêta-testeurs actifs.';
            } else {
                $realPaid = $this->pdo->prepare("SELECT COUNT(DISTINCT o.id) FROM orders o JOIN payments p ON p.order_id = o.id WHERE o.user_id = ? AND o.status NOT IN ('cancelled','refunded') AND p.provider = 'stripe' AND p.status = 'succeeded'");
                $realPaid->execute([$userId]);
                if ((int) $realPaid->fetchColumn() > 0) {
                    $flashType = 'danger';
                    $message = 'Réinitialisation refusée : ce compte possède un paiement réel confirmé.';
                } else {
                    $this->pdo->beginTransaction();
                    try {
                        $calendarCount = $this->pdo->prepare('SELECT COUNT(*) FROM calendars WHERE user_id = ?');
                        $calendarCount->execute([$userId]);
                        $calendarCount = (int) $calendarCount->fetchColumn();
                        $this->pdo->prepare("UPDATE payments p JOIN orders o ON o.id = p.order_id SET p.status = 'test_reset', p.failure_code = 'beta_program_reset', p.failure_message = 'Statut de test réinitialisé par l’administration' WHERE o.user_id = ? AND o.status NOT IN ('cancelled','refunded') AND p.provider = 'stripe_test' AND p.status IN ('creating','checkout_open','succeeded')")->execute([$userId]);
                        $this->pdo->prepare("UPDATE ai_credit_purchases SET status = 'test_reset', failure_code = 'beta_program_reset' WHERE user_id = ? AND provider = 'stripe_test' AND status IN ('creating','checkout_open','succeeded')")->execute([$userId]);
                        // Remove top-up value from the test balance. Remaining Pro grants and
                        // actual usage stay in the ledger, so no purchased test credits linger.
                        $this->pdo->prepare("UPDATE ai_credit_accounts a SET a.balance_cents = GREATEST((SELECT COALESCE(SUM(t.amount_cents), 0) FROM ai_credit_transactions t WHERE t.user_id = a.user_id AND t.event_type <> 'purchase'), 0) WHERE a.user_id = ?")->execute([$userId]);
                        $resetOrders = $this->pdo->prepare("UPDATE orders SET status = 'awaiting_payment', payment_status = 'not_started' WHERE user_id = ? AND status NOT IN ('cancelled','refunded') AND payment_status NOT IN ('cancelled','refunded')");
                        $resetOrders->execute([$userId]);
                        $orderCount = $resetOrders->rowCount();
                        $this->pdo->commit();
                        $message = sprintf('%d calendrier(s), %d commande(s) et les recharges IA de test de ce compte ont été réinitialisés. Les crédits achetés pendant la bêta ont été retirés.', $calendarCount, (int) $orderCount);
                    } catch (\Throwable $exception) {
                        if ($this->pdo->inTransaction()) $this->pdo->rollBack();
                        throw $exception;
                    }
                }
            }
        } elseif ($action === 'thank_and_remove' && $userId > 0) {
            $testerQuery = $this->pdo->prepare("SELECT u.id, u.first_name, u.email FROM payment_beta_testers bt JOIN users u ON u.id = bt.user_id WHERE bt.user_id = ? AND bt.status = 'accepted' LIMIT 1");
            $testerQuery->execute([$userId]);
            $tester = $testerQuery->fetch();
            if (!$tester) {
                $flashType = 'warning';
                $message = 'Ce compte ne figure pas parmi les bêta-testeurs ayant accepté l’invitation.';
            } else {
                $realPaid = $this->pdo->prepare("SELECT COUNT(DISTINCT o.id) FROM orders o JOIN payments p ON p.order_id = o.id WHERE o.user_id = ? AND o.status NOT IN ('cancelled','refunded') AND p.provider = 'stripe' AND p.status = 'succeeded'");
                $realPaid->execute([$userId]);
                if ((int) $realPaid->fetchColumn() > 0) {
                    $flashType = 'danger';
                    $message = 'Action refusée : ce compte possède un paiement réel confirmé. Ses commandes n’ont pas été modifiées et il reste dans le programme bêta.';
                } else {
                    $this->pdo->beginTransaction();
                    try {
                        $calendarQuery = $this->pdo->prepare("SELECT COUNT(DISTINCT c.id) FROM calendars c JOIN order_items oi ON oi.id = c.order_item_id JOIN orders o ON o.id = oi.order_id WHERE o.user_id = ? AND o.status NOT IN ('cancelled','refunded') AND o.payment_status NOT IN ('cancelled','refunded')");
                        $calendarQuery->execute([$userId]);
                        $calendarCount = (int) $calendarQuery->fetchColumn();
                        $orderQuery = $this->pdo->prepare("SELECT COUNT(*) FROM orders WHERE user_id = ? AND status NOT IN ('cancelled','refunded') AND payment_status NOT IN ('cancelled','refunded')");
                        $orderQuery->execute([$userId]);
                        $orderCount = (int) $orderQuery->fetchColumn();
                        $creditQuery = $this->pdo->prepare("SELECT COUNT(*) FROM ai_credit_purchases WHERE user_id = ? AND provider = 'stripe_test' AND status IN ('creating','checkout_open','succeeded')");
                        $creditQuery->execute([$userId]);
                        $creditPurchaseCount = (int) $creditQuery->fetchColumn();

                        $this->pdo->prepare("UPDATE payments p JOIN orders o ON o.id = p.order_id SET p.status = 'test_reset', p.failure_code = 'beta_program_reset', p.failure_message = 'Statut de test réinitialisé à la fin du programme bêta' WHERE o.user_id = ? AND o.status NOT IN ('cancelled','refunded') AND p.provider = 'stripe_test' AND p.status IN ('creating','checkout_open','succeeded')")->execute([$userId]);
                        $this->pdo->prepare("UPDATE ai_credit_purchases SET status = 'test_reset', failure_code = 'beta_program_reset' WHERE user_id = ? AND provider = 'stripe_test' AND status IN ('creating','checkout_open','succeeded')")->execute([$userId]);
                        $this->pdo->prepare("UPDATE ai_credit_accounts a SET a.balance_cents = GREATEST((SELECT COALESCE(SUM(t.amount_cents), 0) FROM ai_credit_transactions t WHERE t.user_id = a.user_id AND t.event_type <> 'purchase'), 0) WHERE a.user_id = ?")->execute([$userId]);
                        $resetOrders = $this->pdo->prepare("UPDATE orders SET status = 'awaiting_payment', payment_status = 'not_started' WHERE user_id = ? AND status NOT IN ('cancelled','refunded') AND payment_status NOT IN ('cancelled','refunded')");
                        $resetOrders->execute([$userId]);

                        $this->pdo->prepare("INSERT INTO promo_codes (code, discount_percent, applies_to, single_use, per_account, beta_only, is_active, created_by_user_id) VALUES ('MERCI25', 20, 'order_total', 0, 1, 0, 1, ?) ON DUPLICATE KEY UPDATE discount_percent = 20, applies_to = 'order_total', single_use = 0, per_account = 1, beta_only = 0, is_active = 1")->execute([(int) $admin['id']]);
                        $remove = $this->pdo->prepare("DELETE FROM payment_beta_testers WHERE user_id = ? AND status = 'accepted'");
                        $remove->execute([$userId]);
                        if ($remove->rowCount() !== 1) throw new \RuntimeException('Le statut bêta du compte a changé pendant le traitement.');

                        $this->mailer->sendPaymentBetaThankYou((string) $tester['email'], (string) $tester['first_name'], $calendarCount, $orderCount, $creditPurchaseCount);
                        $this->pdo->commit();
                        $message = sprintf('E-mail de remerciement envoyé à %s. %d commande(s) et %d calendrier(s) réinitialisés, le code MERCI25 (20 %% par compte) activé, et accès au programme bêta retiré.', (string) $tester['email'], $orderCount, $calendarCount);
                    } catch (MailerException $exception) {
                        if ($this->pdo->inTransaction()) $this->pdo->rollBack();
                        $flashType = 'warning';
                        $message = 'Aucune action n’a été appliquée, car le courriel n’a pas pu être envoyé : '.$exception->getMessage();
                    } catch (\Throwable $exception) {
                        if ($this->pdo->inTransaction()) $this->pdo->rollBack();
                        $this->errorReporter->report($exception, $request);
                        $flashType = 'danger';
                        $message = 'Le remerciement n’a pas abouti. Aucune action n’a été conservée ; consultez les erreurs du serveur.';
                    }
                }
            }
        } elseif ($action === 'report_retry') {
            $this->generatePaymentBetaReport();
            $report = $this->pdo->query('SELECT emailed_at, error_message FROM payment_beta_reports WHERE id = 1')->fetch();
            $message = $report && $report['emailed_at'] ? 'Le rapport bêta a été envoyé à l’administrateur.' : 'Le rapport n’a pas pu être envoyé : '.($report['error_message'] ?? 'aucune réponse complète n’est encore disponible.');
            if (!$report || !$report['emailed_at']) $flashType = 'warning';
        } else {
            $flashType = 'danger';
            $message = 'Action du programme bêta inconnue.';
        }

        $request->getSession()->getFlashBag()->add('payment_beta', ['type' => $flashType, 'message' => $message]);

        return $this->redirect('/administration/outils', $request);
    }

    #[Route('/programme-beta/invitation/{token}', name: 'payment_beta_invitation', methods: ['GET', 'POST'])]
    public function paymentBetaInvitation(Request $request, string $token): Response
    {
        if (!preg_match('/^[a-f0-9]{64}$/', $token)) return new Response('Cette invitation est invalide ou expirée.', 404);
        $lookup = $this->pdo->prepare('SELECT bt.user_id, bt.status, u.first_name, u.email FROM payment_beta_testers bt JOIN users u ON u.id = bt.user_id WHERE bt.invitation_token_hash = ? LIMIT 1');
        $lookup->execute([hash('sha256', $token)]);
        $invitation = $lookup->fetch();
        if (!$invitation) return new Response('Cette invitation est invalide ou expirée.', 404);
        if ($request->isMethod('POST')) {
            $this->checkCsrf($request);
            $decision = (string) $request->request->get('decision');
            if ($invitation['status'] === 'invited' && $decision === 'accept') {
                $this->pdo->prepare("UPDATE payment_beta_testers SET status = 'accepted', accepted_at = CURRENT_TIMESTAMP WHERE user_id = ? AND status = 'invited'")->execute([(int) $invitation['user_id']]);
                $baseUrl = $request->getSchemeAndHttpHost().rtrim($request->getBasePath(), '/');
                $questionnaireUrl = $baseUrl.'/programme-beta/questionnaire/'.$token;
                try { $this->mailer->sendPaymentBetaAccepted((string) $invitation['email'], (string) $invitation['first_name'], $questionnaireUrl, $this->hasProCalendar((int) $invitation['user_id'])); }
                catch (MailerException $exception) { $this->errorReporter->report($exception, $request, 502); }
                return $this->page($request, 'beta_invitation', ['invitation' => $invitation, 'decision' => 'accepted', 'notice' => null]);
            }
            if ($invitation['status'] === 'invited' && $decision === 'decline') {
                $this->pdo->prepare("UPDATE payment_beta_testers SET status = 'declined', declined_at = CURRENT_TIMESTAMP WHERE user_id = ? AND status = 'invited'")->execute([(int) $invitation['user_id']]);
                return $this->page($request, 'beta_invitation', ['invitation' => $invitation, 'decision' => 'declined', 'notice' => null]);
            }
        }
        return $this->page($request, 'beta_invitation', ['invitation' => $invitation, 'decision' => $request->query->get('decision'), 'notice' => null]);
    }

    #[Route('/programme-beta/questionnaire/{token}', name: 'payment_beta_questionnaire', methods: ['GET', 'POST'])]
    public function paymentBetaQuestionnaire(Request $request, string $token): Response
    {
        if (!preg_match('/^[a-f0-9]{64}$/', $token)) return new Response('Ce lien de questionnaire est invalide.', 404);
        $lookup = $this->pdo->prepare("SELECT bt.user_id, bt.status, u.first_name, u.email, (SELECT submitted_at FROM payment_beta_feedback WHERE user_id = bt.user_id) AS submitted_at FROM payment_beta_testers bt JOIN users u ON u.id = bt.user_id WHERE bt.invitation_token_hash = ? LIMIT 1");
        $lookup->execute([hash('sha256', $token)]);
        $tester = $lookup->fetch();
        if (!$tester || $tester['status'] !== 'accepted') return new Response('Le questionnaire est disponible uniquement après acceptation de l’invitation.', 403);
        $error = null;
        $answers = [];
        if ($request->isMethod('POST')) {
            $this->checkCsrf($request);
            if ($tester['submitted_at']) {
                $error = 'Votre réponse a déjà été enregistrée. Merci !';
            } else {
                $answers = $this->validateBetaAnswers($request);
                if ($answers instanceof Response) return $answers;
                $this->pdo->prepare('INSERT INTO payment_beta_feedback (user_id, answers_json) VALUES (?, ?) ON DUPLICATE KEY UPDATE answers_json = VALUES(answers_json), submitted_at = CURRENT_TIMESTAMP')->execute([(int) $tester['user_id'], json_encode($answers, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR)]);
                $this->generatePaymentBetaReport();
                return $this->page($request, 'beta_questionnaire', ['tester' => $tester, 'submitted' => true, 'error' => null, 'answers' => []]);
            }
        }
        return $this->page($request, 'beta_questionnaire', ['tester' => $tester, 'submitted' => (bool) $tester['submitted_at'], 'error' => $error, 'answers' => $answers]);
    }

    #[Route('/administration/invitations-programmees/envoyer', name: 'admin_send_scheduled_invitations', methods: ['POST'])]
    public function sendScheduledInvitations(Request $request): Response
    {
        $user = $this->requireUser($request);
        if ($user instanceof Response) return $user;
        if (!$this->isNewsletterAdmin($user)) return new Response('Page introuvable.', 404);
        $this->checkCsrf($request);

        $result = $this->scheduledInvitations->sendQueued(true);

        return $this->redirect('/administration/outils?invitations_sent='.$result['sent'].'&invitations_failed='.$result['failed'], $request);
    }

    #[Route('/administration/maintenance/mise-a-jour', name: 'admin_update_application', methods: ['POST'])]
    public function updateApplication(Request $request): Response
    {
        $user = $this->requireUser($request);
        if ($user instanceof Response) return $user;
        if (!$this->isNewsletterAdmin($user)) return new Response('Page introuvable.', 404);
        $this->checkCsrf($request);

        $repositoryRoot = dirname($this->projectDir);
        if (!file_exists($repositoryRoot.'/.git')) {
            $request->getSession()->getFlashBag()->add('admin_maintenance', [
                'success' => false,
                'output' => 'Le dépôt Git est introuvable dans le dossier parent de Symfony.',
            ]);
            return $this->redirect('/administration/outils', $request);
        }

        $lockPath = $this->projectDir.'/var/admin-update.lock';
        $lock = @fopen($lockPath, 'c');
        if ($lock === false || !flock($lock, LOCK_EX | LOCK_NB)) {
            if (is_resource($lock)) fclose($lock);
            $request->getSession()->getFlashBag()->add('admin_maintenance', [
                'success' => false,
                'output' => 'Une mise à jour est déjà en cours.',
            ]);
            return $this->redirect('/administration/outils', $request);
        }

        try {
            set_time_limit(300);
            $git = $this->runAdminCommand(['git', 'pull', 'origin'], $repositoryRoot);
            $output = "$ git pull origin\n".$git['output'];
            $success = $git['exit_code'] === 0;
            if ($success) {
                $composerCli = 'composer';
                foreach (['/usr/local/bin/composer', '/usr/bin/composer'] as $candidate) {
                    if (is_executable($candidate)) {
                        $composerCli = $candidate;
                        break;
                    }
                }
                $dependencies = $this->runAdminCommand([
                    $composerCli,
                    'install',
                    '--no-dev',
                    '--optimize-autoloader',
                    '--no-interaction',
                    '--prefer-dist',
                ], $this->projectDir);
                $output .= "\n\n$ composer install --no-dev --optimize-autoloader --no-interaction --prefer-dist\n".$dependencies['output'];
                $success = $dependencies['exit_code'] === 0;
            }
            if ($success) {
                $phpCli = PHP_BINDIR.DIRECTORY_SEPARATOR.(PHP_OS_FAMILY === 'Windows' ? 'php.exe' : 'php');
                if (!is_file($phpCli)) $phpCli = 'php';
                $appEnvironment = $_SERVER['APP_ENV'] ?? $_ENV['APP_ENV'] ?? 'prod';
                if (!preg_match('/^[A-Za-z0-9_-]+$/', $appEnvironment)) {
                    $appEnvironment = 'prod';
                }
                $cache = $this->runAdminCommand([$phpCli, 'bin/console', 'cache:clear', '--env='.$appEnvironment], $this->projectDir);
                $output .= "\n\n$ php bin/console cache:clear --env=".$appEnvironment."\n".$cache['output'];
                $success = $cache['exit_code'] === 0;
            } elseif ($git['exit_code'] !== 0) {
                $output .= "\nLe cache n’a pas été vidé, car la mise à jour Git a échoué.";
            } else {
                $output .= "\nLe cache n’a pas été vidé, car l’installation des dépendances Composer a échoué.";
            }
            $request->getSession()->getFlashBag()->add('admin_maintenance', [
                'success' => $success,
                'output' => mb_substr(trim($output), 0, 12000),
            ]);
        } catch (\Throwable $exception) {
            $this->errorReporter->report($exception, $request);
            $request->getSession()->getFlashBag()->add('admin_maintenance', [
                'success' => false,
                'output' => mb_substr($exception->getMessage(), 0, 2000),
            ]);
        } finally {
            flock($lock, LOCK_UN);
            fclose($lock);
        }

        return $this->redirect('/administration/outils', $request);
    }

    #[Route('/commandes/regler-solde', name: 'order_balance_payment', methods: ['GET', 'POST'])]
    public function orderBalancePayment(Request $request): Response
    {
        $user = $this->requireUser($request);
        if ($user instanceof Response) return $user;
        $query = $this->pdo->prepare("SELECT o.*, (SELECT COALESCE(SUM(oi.quantity),0) FROM order_items oi WHERE oi.order_id = o.id) AS item_count FROM orders o WHERE o.user_id = ? AND o.payment_status <> 'paid' AND o.status NOT IN ('cancelled','refunded') ORDER BY o.created_at");
        $query->execute([(int) $user['id']]);
        $orders = $query->fetchAll();
        if (!$orders) return $this->redirect('/tableau-de-bord', $request);
        $orderIds = array_map(static fn (array $order): int => (int) $order['id'], $orders);
        $totalCents = array_sum(array_map(static fn(array $order): int => (int) $order['total_cents'], $orders));
        $betaBlocked = $this->stripePayments->mode() === 'test' && !$this->isPaymentBetaTester((int) $user['id']);
        if ($this->isOwnerAccount($user)) $betaBlocked = false;
        $billing = [
            'buyer_type' => ($user['billing_type'] ?? 'individual') === 'business' ? 'company' : 'individual',
            'buyer_company_name' => (string) ($user['billing_company_name'] ?? ''), 'buyer_siren' => (string) ($user['billing_siren'] ?? ''),
            'buyer_vat_number' => (string) ($user['billing_vat_number'] ?? ''), 'buyer_phone' => (string) ($user['billing_phone'] ?? ''),
            'buyer_address_line1' => (string) ($user['billing_address_line1'] ?? ''), 'buyer_address_line2' => (string) ($user['billing_address_line2'] ?? ''),
            'buyer_postal_code' => (string) ($user['billing_postal_code'] ?? ''), 'buyer_city' => (string) ($user['billing_city'] ?? ''),
            'buyer_region' => (string) ($user['billing_region'] ?? ''), 'buyer_country_code' => (string) ($user['billing_country_code'] ?: 'FR'),
        ];
        $paymentError = $request->getSession()->getFlashBag()->get('payment_error')[0] ?? null;
        $session = $request->getSession();
        $promoSessionKey = 'balance_promo_'.hash('sha256', implode(',', $orderIds));
        $promoCode = (string) $session->get($promoSessionKey, '');
        $promoQuote = null;
        if ($request->isMethod('POST')) {
            $this->checkCsrf($request);
            if ($this->isOwnerAccount($user) && $request->request->get('action') === 'pay') {
                $baseUrl = $request->getSchemeAndHttpHost().rtrim($request->getBasePath(), '/');
                try {
                    $this->stripePayments->expireSessionsBeforeOwnerComp((int) $user['id'], $orderIds, $baseUrl);
                    $this->stripePayments->completeOwnerComplimentaryOrders((int) $user['id'], $orderIds, $billing, $baseUrl);
                    $session->remove($promoSessionKey);
                    return $this->redirect('/commandes/'.(int) $orders[0]['id'].'/retour?gratuit=1', $request);
                } catch (\Throwable $exception) {
                    if (!($exception instanceof PaymentInProgressException)) $this->errorReporter->report($exception, $request);
                    $request->getSession()->getFlashBag()->add('payment_error', $exception->getMessage());
                    return $this->redirect('/commandes/regler-solde', $request);
                }
            }
            foreach ($billing as $field => $default) $billing[$field] = trim((string) $request->request->get($field, $default));
            $billing['buyer_type'] = in_array($billing['buyer_type'], ['individual','company'], true) ? $billing['buyer_type'] : 'individual';
            $billing['buyer_country_code'] = strtoupper($billing['buyer_country_code']);
            if ($request->request->get('action') === 'apply_promo') {
                $promoCode = trim((string) $request->request->get('promotion_code', ''));
                $paymentError = null;
                try {
                    foreach ($orderIds as $orderId) $this->stripePayments->expireOpenCheckoutSessions($orderId, (int) $user['id']);
                    $this->promoCodes->releaseOrdersReservation((int) $user['id'], $orderIds);
                    $session->remove($promoSessionKey);
                    if ($promoCode !== '') {
                        $promoQuote = $this->promoCodes->quoteOrders((int) $user['id'], $orderIds, $promoCode);
                        $promoCode = $promoQuote['code'];
                        $session->set($promoSessionKey, $promoCode);
                    }
                } catch (\Throwable $exception) {
                    if ($exception instanceof \InvalidArgumentException) {
                        $paymentError = $exception->getMessage();
                        $promoCode = '';
                    } else {
                        $this->errorReporter->report($exception, $request);
                        $paymentError = 'Le code promotionnel n’a pas pu être appliqué. Réessayez dans quelques instants.';
                        $promoCode = (string) $session->get($promoSessionKey, '');
                        if ($promoCode !== '') {
                            try { $promoQuote = $this->promoCodes->quoteOrders((int) $user['id'], $orderIds, $promoCode); }
                            catch (\Throwable) { $promoCode = ''; $promoQuote = null; }
                        }
                    }
                }
            } else {
                if ($promoCode !== '') {
                    try {
                        $promoQuote = $this->promoCodes->quoteOrders((int) $user['id'], $orderIds, $promoCode);
                    } catch (\InvalidArgumentException $exception) {
                        $session->remove($promoSessionKey);
                        $promoCode = '';
                        $paymentError = $exception->getMessage();
                    }
                }
                $promoFree = $promoQuote !== null && $totalCents - (int) $promoQuote['discount_cents'] === 0;
                if ($betaBlocked && !$promoFree) return new Response('Le paiement de test est réservé aux bêta-testeurs.', 403);
                if ($paymentError === null && ($billing['buyer_address_line1'] === '' || $billing['buyer_postal_code'] === '' || $billing['buyer_city'] === '' || !preg_match('/^[A-Z]{2}$/', $billing['buyer_country_code']) || ($billing['buyer_type'] === 'company' && $billing['buyer_company_name'] === ''))) {
                    $paymentError = 'Complétez les informations de facturation obligatoires avant de poursuivre.';
                }
                if ($paymentError === null) {
                    $this->pdo->prepare('UPDATE users SET billing_type = ?, billing_company_name = ?, billing_siren = ?, billing_vat_number = ?, billing_phone = ?, billing_address_line1 = ?, billing_address_line2 = ?, billing_postal_code = ?, billing_city = ?, billing_region = ?, billing_country_code = ? WHERE id = ?')
                        ->execute([$billing['buyer_type'] === 'company' ? 'business' : 'individual', $billing['buyer_company_name'] ?: null, $billing['buyer_siren'] ?: null, $billing['buyer_vat_number'] ?: null, $billing['buyer_phone'] ?: null, $billing['buyer_address_line1'], $billing['buyer_address_line2'] ?: null, $billing['buyer_postal_code'], $billing['buyer_city'], $billing['buyer_region'] ?: null, $billing['buyer_country_code'], (int) $user['id']]);
                    try {
                        if ($promoFree) {
                            $this->stripePayments->completePromoFreeOrders((int) $user['id'], $orderIds, $billing, $promoQuote, $request->getSchemeAndHttpHost().rtrim($request->getBasePath(), '/'));
                            $session->remove($promoSessionKey);
                            return $this->redirect('/commandes/'.(int) $orders[0]['id'].'/retour?gratuit=1', $request);
                        }
                        $url = $this->stripePayments->checkoutBalance((int) $user['id'], $billing, $request->getSchemeAndHttpHost().rtrim($request->getBasePath(), '/'), $promoQuote);
                        return new Response('', 303, ['Location' => $url]);
                    } catch (\Throwable $exception) {
                        if (!($exception instanceof PaymentInProgressException)) {
                            if ($exception->getPrevious()) $this->errorReporter->report($exception->getPrevious(), $request);
                            else $this->errorReporter->report($exception, $request);
                        }
                        $paymentError = $exception->getMessage();
                    }
                }
            }
        } elseif ($promoCode !== '') {
            try {
                $promoQuote = $this->promoCodes->quoteOrders((int) $user['id'], $orderIds, $promoCode);
            } catch (\InvalidArgumentException) {
                $session->remove($promoSessionKey);
                $promoCode = '';
            }
        }
        $discountCents = (int) ($promoQuote['discount_cents'] ?? 0);
        $promoFree = $promoQuote !== null && $totalCents - $discountCents === 0;
        if ($promoFree) $betaBlocked = false;
        return $this->page($request, 'payment_balance', [
            'user' => $user, 'orders' => $orders, 'totalCents' => $totalCents, 'billing' => $billing,
            'paymentError' => $paymentError, 'paymentsConfigured' => $this->stripePayments->configured(),
            'paymentMode' => $this->stripePayments->mode(), 'betaAccessBlocked' => $betaBlocked,
            'promoCode' => $promoCode, 'promoQuote' => $promoQuote, 'discountedTotalCents' => max(0, $totalCents - $discountCents),
            'promoFree' => $promoFree, 'ownerComplimentary' => $this->isOwnerAccount($user),
        ]);
    }

    #[Route('/commandes/{orderId}/paiement', name: 'order_payment', requirements: ['orderId' => '\\d+'], methods: ['GET', 'POST'])]
    public function orderPayment(int $orderId, Request $request): Response
    {
        $user = $this->requireUser($request);
        if ($user instanceof Response) return $user;

        $statement = $this->pdo->prepare("SELECT * FROM orders WHERE id = ? AND user_id = ? AND payment_status <> 'paid' AND status NOT IN ('cancelled','refunded')");
        $statement->execute([$orderId, (int) $user['id']]);
        $order = $statement->fetch();
        if (!$order) return new Response('Commande introuvable.', 404);
        $statement = $this->pdo->prepare('SELECT product_code, description, quantity, unit_price_cents, total_cents FROM order_items WHERE order_id = ? ORDER BY id');
        $statement->execute([$orderId]);
        $items = $statement->fetchAll();
        $otherUnpaidOrders = $this->pdo->prepare("SELECT COUNT(*) FROM orders WHERE user_id = ? AND id <> ? AND payment_status <> 'paid' AND payment_status NOT IN ('cancelled','refunded') AND status NOT IN ('cancelled','refunded')");
        $otherUnpaidOrders->execute([(int) $user['id'], $orderId]);
        $otherUnpaidOrderCount = (int) $otherUnpaidOrders->fetchColumn();
        $summaryItems = [];
        foreach ($items as $item) {
            $key = (string) $item['product_code'].'|'.(string) $item['description'];
            $summaryItems[$key] ??= ['description' => $item['description'], 'quantity' => 0, 'total_cents' => 0];
            $summaryItems[$key]['quantity'] += (int) $item['quantity'];
            $summaryItems[$key]['total_cents'] += (int) $item['total_cents'];
        }
        $paymentMode = $this->stripePayments->mode();
        $betaTester = $this->isPaymentBetaTester((int) $user['id']);
        $betaAccessBlocked = $paymentMode === 'test' && !$betaTester;
        if ($this->isOwnerAccount($user)) $betaAccessBlocked = false;
        $paymentError = $request->getSession()->getFlashBag()->get('payment_error')[0] ?? null;
        $billing = [
            'buyer_type' => in_array(($order['buyer_type'] ?? ''), ['business','company'], true) ? 'company' : 'individual',
            'buyer_company_name' => (string) ($order['buyer_company_name'] ?? ''), 'buyer_siren' => (string) ($order['buyer_siren'] ?? ''),
            'buyer_vat_number' => (string) ($order['buyer_vat_number'] ?? ''), 'buyer_phone' => (string) ($order['buyer_phone'] ?? ''),
            'buyer_address_line1' => (string) ($order['buyer_address_line1'] ?? ''), 'buyer_address_line2' => (string) ($order['buyer_address_line2'] ?? ''),
            'buyer_postal_code' => (string) ($order['buyer_postal_code'] ?? ''), 'buyer_city' => (string) ($order['buyer_city'] ?? ''),
            'buyer_region' => (string) ($order['buyer_region'] ?? ''), 'buyer_country_code' => (string) ($order['buyer_country_code'] ?: 'FR'),
        ];
        $session = $request->getSession();
        $promoSessionKey = 'order_promo_'.$orderId;
        $promoCode = (string) $session->get($promoSessionKey, '');
        $promoQuote = null;

        if ($request->isMethod('POST')) {
            $this->checkCsrf($request);
            if ($this->isOwnerAccount($user) && $request->request->get('action') === 'pay') {
                $baseUrl = $request->getSchemeAndHttpHost().rtrim($request->getBasePath(), '/');
                try {
                    $this->stripePayments->expireSessionsBeforeOwnerComp((int) $user['id'], [$orderId], $baseUrl);
                    $this->stripePayments->completeOwnerComplimentaryOrders((int) $user['id'], [$orderId], $billing, $baseUrl);
                    $session->remove($promoSessionKey);
                    return $this->redirect('/commandes/'.$orderId.'/retour?gratuit=1', $request);
                } catch (\Throwable $exception) {
                    if (!($exception instanceof PaymentInProgressException)) $this->errorReporter->report($exception, $request);
                    $request->getSession()->getFlashBag()->add('payment_error', $exception->getMessage());
                    return $this->redirect('/commandes/'.$orderId.'/paiement', $request);
                }
            }
            foreach ($billing as $field => $default) $billing[$field] = trim((string) $request->request->get($field, $default));
            $billing['buyer_type'] = in_array($billing['buyer_type'], ['individual','company'], true) ? $billing['buyer_type'] : 'individual';
            $billing['buyer_country_code'] = strtoupper($billing['buyer_country_code']);
            if ($request->request->get('action') === 'apply_promo') {
                $promoCode = trim((string) $request->request->get('promotion_code', ''));
                $paymentError = null;
                try {
                    // Close any older Checkout session before releasing its one-use code reservation.
                    $this->stripePayments->expireOpenCheckoutSessions($orderId, (int) $user['id']);
                    $this->promoCodes->releaseOrderReservation((int) $user['id'], $orderId);
                    $session->remove($promoSessionKey);
                    if ($promoCode !== '') {
                        $promoQuote = $this->promoCodes->quote((int) $user['id'], $orderId, $promoCode);
                        $promoCode = $promoQuote['code'];
                        $session->set($promoSessionKey, $promoCode);
                        $paymentError = null;
                    }
                } catch (\Throwable $exception) {
                    if ($exception instanceof \InvalidArgumentException) {
                        $paymentError = $exception->getMessage();
                        $promoCode = '';
                    } else {
                        $this->errorReporter->report($exception, $request);
                        $paymentError = 'Le code promotionnel n’a pas pu être modifié. Réessayez dans quelques instants.';
                        $promoCode = (string) $session->get($promoSessionKey, '');
                        if ($promoCode !== '') {
                            try { $promoQuote = $this->promoCodes->quote((int) $user['id'], $orderId, $promoCode); }
                            catch (\Throwable) { $promoCode = ''; $promoQuote = null; }
                        }
                    }
                }
            } else {
                if ($promoCode !== '') {
                    try {
                        $promoQuote = $this->promoCodes->quote((int) $user['id'], $orderId, $promoCode);
                    } catch (\InvalidArgumentException $exception) {
                        $session->remove($promoSessionKey);
                        $promoCode = '';
                        $paymentError = $exception->getMessage();
                    }
                }
                $promoFree = $promoQuote !== null && (int) $order['total_cents'] - (int) $promoQuote['discount_cents'] === 0;
                if ($betaAccessBlocked && !$promoFree) return new Response('Le paiement de test est réservé aux bêta-testeurs.', 403);
                if ($paymentError === null && ($billing['buyer_address_line1'] === '' || $billing['buyer_postal_code'] === '' || $billing['buyer_city'] === ''
                    || !preg_match('/^[A-Z]{2}$/', $billing['buyer_country_code']) || ($billing['buyer_type'] === 'company' && $billing['buyer_company_name'] === ''))) {
                    $paymentError = 'Complétez les informations de facturation obligatoires avant de poursuivre.';
                }
                if ($paymentError === null) {
                    $this->pdo->beginTransaction();
                    try {
                        $values = [$billing['buyer_type'] === 'company' ? 'business' : 'individual', $billing['buyer_company_name'] ?: null, $billing['buyer_siren'] ?: null, $billing['buyer_vat_number'] ?: null, $billing['buyer_phone'] ?: null, $billing['buyer_address_line1'], $billing['buyer_address_line2'] ?: null, $billing['buyer_postal_code'], $billing['buyer_city'], $billing['buyer_region'] ?: null, $billing['buyer_country_code']];
                        $this->pdo->prepare('UPDATE users SET billing_type=?,billing_company_name=?,billing_siren=?,billing_vat_number=?,billing_phone=?,billing_address_line1=?,billing_address_line2=?,billing_postal_code=?,billing_city=?,billing_region=?,billing_country_code=? WHERE id=?')->execute([...$values, (int) $user['id']]);
                        $this->pdo->prepare('UPDATE orders SET buyer_type=?,buyer_company_name=?,buyer_siren=?,buyer_vat_number=?,buyer_phone=?,buyer_address_line1=?,buyer_address_line2=?,buyer_postal_code=?,buyer_city=?,buyer_region=?,buyer_country_code=? WHERE id=? AND user_id=?')->execute([$billing['buyer_type'], ...array_slice($values, 1), $orderId, (int) $user['id']]);
                        $this->pdo->commit();
                    } catch (\Throwable $exception) {
                        if ($this->pdo->inTransaction()) $this->pdo->rollBack();
                        throw $exception;
                    }
                    try {
                        $baseUrl = $request->getSchemeAndHttpHost().rtrim($request->getBasePath(), '/');
                        if ($promoFree) {
                            $this->stripePayments->completePromoFreeOrders((int) $user['id'], [$orderId], $billing, $promoQuote, $baseUrl);
                            $session->remove($promoSessionKey);
                            return $this->redirect('/commandes/'.$orderId.'/retour?gratuit=1', $request);
                        }
                        $checkoutUrl = $this->stripePayments->checkout($orderId, (int) $user['id'], $items, $baseUrl, $promoQuote);
                        return new Response('', 303, ['Location' => $checkoutUrl]);
                    } catch (\Throwable $exception) {
                        $this->errorReporter->report($exception->getPrevious() ?? $exception, $request);
                        $session->getFlashBag()->add('payment_error', $exception instanceof \RuntimeException ? $exception->getMessage() : 'Le paiement n’a pas pu être préparé. Réessayez dans quelques instants.');
                        return $this->redirect('/commandes/'.$orderId.'/paiement', $request);
                    }
                }
            }
        } elseif ($promoCode !== '') {
            try {
                $promoQuote = $this->promoCodes->quote((int) $user['id'], $orderId, $promoCode);
            } catch (\InvalidArgumentException) {
                $session->remove($promoSessionKey);
                $promoCode = '';
            }
        }

        $discountCents = (int) ($promoQuote['discount_cents'] ?? 0);
        $promoFree = $promoQuote !== null && (int) $order['total_cents'] - $discountCents === 0;
        if ($promoFree) $betaAccessBlocked = false;
        return $this->page($request, 'payment_unavailable', [
            'user' => $user, 'order' => $order, 'items' => $items, 'summaryItems' => array_values($summaryItems),
            'paymentsEnabled' => $this->stripePayments->enabled(), 'paymentsConfigured' => $this->stripePayments->configured(),
            'paymentMode' => $paymentMode, 'betaTester' => $betaTester, 'betaAccessBlocked' => $betaAccessBlocked,
            'paymentError' => $paymentError, 'billing' => $billing, 'promoCode' => $promoCode, 'promoQuote' => $promoQuote,
            'otherUnpaidOrderCount' => $otherUnpaidOrderCount,
            'discountedTotalCents' => max(0, (int) $order['total_cents'] - $discountCents),
            'promoFree' => $promoFree, 'ownerComplimentary' => $this->isOwnerAccount($user),
        ]);
    }

    #[Route('/commandes/{orderId}/retour', name: 'order_payment_return', requirements: ['orderId' => '\\d+'], methods: ['GET'])]
    public function orderPaymentReturn(int $orderId, Request $request): Response
    {
        $user = $this->requireUser($request);
        if ($user instanceof Response) return $user;

        $statement = $this->pdo->prepare('SELECT * FROM orders WHERE id = ? AND user_id = ?');
        $statement->execute([$orderId, (int) $user['id']]);
        $order = $statement->fetch();
        if (!$order) return new Response('Commande introuvable.', 404);

        $baseUrl = $request->getSchemeAndHttpHost().rtrim($request->getBasePath(), '/');
        $sessionId = trim((string) $request->query->get('session_id', ''));
        $paymentOrderCount = 1;
        $paymentAmountCents = (int) $order['total_cents'];
        $ownerComplimentary = false;
        $freePayment = $this->pdo->prepare("SELECT p.id, p.promotion_code FROM payments p LEFT JOIN payment_order_allocations a ON a.payment_id = p.id WHERE (p.order_id = ? OR a.order_id = ?) AND p.provider = 'promo_free' AND p.status = 'succeeded' ORDER BY p.id DESC LIMIT 1");
        $freePayment->execute([$orderId, $orderId]);
        if ($freePaymentRow = $freePayment->fetch()) {
            $freePaymentId = (int) $freePaymentRow['id'];
            $ownerComplimentary = ($freePaymentRow['promotion_code'] ?? '') === 'OWNER-COMPLIMENTARY';
            $paymentAmountCents = 0;
            $freeCount = $this->pdo->prepare('SELECT COUNT(*) FROM payment_order_allocations WHERE payment_id = ?');
            $freeCount->execute([(int) $freePaymentId]);
            $paymentOrderCount = max(1, (int) $freeCount->fetchColumn());
        }
        if ($sessionId !== '') {
            try {
                $this->stripePayments->confirmCheckoutReturn($orderId, (int) $user['id'], $sessionId, $baseUrl);
                $summary = $this->pdo->prepare('SELECT p.id, p.amount_cents FROM payments p WHERE p.provider_checkout_id = ? AND p.order_id = ? LIMIT 1');
                $summary->execute([$sessionId, $orderId]);
                if ($payment = $summary->fetch()) {
                    $paymentAmountCents = (int) $payment['amount_cents'];
                    $count = $this->pdo->prepare('SELECT COUNT(*) FROM payment_order_allocations WHERE payment_id = ?');
                    $count->execute([(int) $payment['id']]);
                    $paymentOrderCount = max(1, (int) $count->fetchColumn());
                }
                $statement->execute([$orderId, (int) $user['id']]);
                $order = $statement->fetch();
            } catch (\Throwable $exception) {
                $this->errorReporter->report($exception, $request);
                error_log('Stripe Checkout return confirmation failed: '.$exception->getMessage());
            }
        }

        return $this->page($request, 'payment_return', ['user' => $user, 'order' => $order, 'orderId' => $orderId, 'paymentOrderCount' => $paymentOrderCount, 'paymentAmountCents' => $paymentAmountCents, 'ownerComplimentary' => $ownerComplimentary, 'cancelled' => $request->query->getBoolean('annule'), 'paymentMode' => $this->stripePayments->mode()]);
    }

    #[Route('/stripe/webhook', name: 'stripe_webhook', methods: ['GET', 'POST'])]
    public function stripeWebhook(Request $request): Response
    {
        if (!$request->isMethod('POST')) {
            return new Response('Stripe webhooks require POST.', 405, ['Allow' => 'POST']);
        }

        $contentLength = $request->headers->get('Content-Length');
        if (is_string($contentLength) && ctype_digit($contentLength) && (int) $contentLength > 1048576) {
            return new Response('Webhook payload too large.', 413);
        }

        try {
            $payload = $request->getContent();
            if (strlen($payload) > 1048576) {
                return new Response('Webhook payload too large.', 413);
            }
            $this->stripePayments->handleWebhook(
                $payload,
                (string) $request->headers->get('Stripe-Signature', ''),
                $request->getSchemeAndHttpHost().rtrim($request->getBasePath(), '/'),
                $request,
            );
        } catch (\UnexpectedValueException|\Stripe\Exception\SignatureVerificationException $exception) {
            return new Response('Invalid Stripe webhook.', 400);
        } catch (\Throwable $exception) {
            $this->errorReporter->report($exception, $request, 500);
            return new Response('Stripe webhook processing failed.', 500);
        }

        return new Response('OK', 200);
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
        foreach ($days as &$dayEntry) {
            $dayEntry['images'] = $this->dayImages($dayEntry);
        }
        unset($dayEntry);
        $calendar['share_link'] = $request->getSchemeAndHttpHost().rtrim($request->getBasePath(), '/').'/cadeau/'.$calendar['token'];
        $calendar['recipients'] = $this->recipientLinks($calendarId, $request);
        $calendar['recipient_price'] = self::PLANS[$calendar['plan']]['price'];
        $aiEmailBalance = $calendar['plan'] === 'pro' ? $this->aiCredits->syncProCalendarGrants((int) $user['id']) : 0;

        return $this->page($request, 'calendar_dashboard', ['user' => $user, 'calendar' => $calendar, 'days' => $days, 'aiEmailBalance' => $aiEmailBalance]);
    }

    #[Route('/calendriers-recus', name: 'received_calendars', methods: ['GET'])]
    public function receivedCalendars(Request $request): Response
    {
        $user = $this->requireUser($request);
        if ($user instanceof Response) return $user;

        $statement = $this->pdo->prepare("SELECT rc.status, rc.personal_message, rc.created_at, rc.accepted_at, cr.first_name AS recipient_first_name, cr.last_name AS recipient_last_name, cr.token, c.id AS calendar_id, c.plan, c.include_day25, owner.first_name AS owner_first, owner.last_name AS owner_last, o.payment_status FROM received_calendars rc JOIN calendar_recipients cr ON cr.id = rc.recipient_id JOIN calendars c ON c.id = cr.calendar_id JOIN users owner ON owner.id = c.user_id LEFT JOIN order_items oi ON oi.id = cr.order_item_id LEFT JOIN orders o ON o.id = oi.order_id WHERE rc.user_id = ? ORDER BY CASE WHEN rc.status = 'pending' THEN 0 ELSE 1 END, rc.created_at DESC");
        $statement->execute([(int) $user['id']]);
        $calendars = $statement->fetchAll();
        $base = $request->getSchemeAndHttpHost().rtrim($request->getBasePath(), '/').'/cadeau/';
        foreach ($calendars as &$calendar) $calendar['share_link'] = $base.$calendar['token'];
        unset($calendar);

        return $this->page($request, 'received_calendars', ['user' => $user, 'receivedCalendars' => $calendars]);
    }

    #[Route('/calendriers-recus/{token}/ajouter', name: 'received_calendar_claim', requirements: ['token' => '[a-f0-9]{48}'], methods: ['POST'])]
    public function claimReceivedCalendar(string $token, Request $request): Response
    {
        $user = $this->requireUser($request);
        if ($user instanceof Response) return $user;
        $this->checkCsrf($request);

        if (!$this->acceptReceivedCalendarForUser($token, (int) $user['id'], (string) $user['email'])) {
            return new Response('Ce calendrier ne correspond pas à l’adresse e-mail de votre compte.', 403);
        }

        $returnTo = (string) $request->request->get('return_to', 'list');
        return $returnTo === 'calendar'
            ? $this->redirect('/cadeau/'.$token.'?ajoute=1', $request)
            : $this->redirect('/calendriers-recus?ajoute=1', $request);
    }

    private function rememberReceivedCalendarClaim(Request $request): void
    {
        $token = (string) $request->query->get('claim_calendar', '');
        if (!preg_match('/^[a-f0-9]{48}$/', $token)) return;

        $statement = $this->pdo->prepare('SELECT 1 FROM calendar_recipients WHERE token = ?');
        $statement->execute([$token]);
        if ($statement->fetchColumn()) {
            $request->getSession()->set('pending_received_calendar_token', $token);
        }
    }

    private function acceptReceivedCalendarForUser(string $token, int $userId, string $email): bool
    {
        if (!preg_match('/^[a-f0-9]{48}$/', $token)) return false;

        $this->pdo->beginTransaction();
        try {
            $statement = $this->pdo->prepare('SELECT cr.id AS recipient_id, cr.email, c.user_id AS owner_id FROM calendar_recipients cr JOIN calendars c ON c.id = cr.calendar_id WHERE cr.token = ? FOR UPDATE');
            $statement->execute([$token]);
            $recipient = $statement->fetch();
            if (!$recipient
                || (int) $recipient['owner_id'] === $userId
                || mb_strtolower((string) $recipient['email']) !== mb_strtolower($email)) {
                $this->pdo->rollBack();
                return false;
            }

            $existing = $this->pdo->prepare('SELECT user_id FROM received_calendars WHERE recipient_id = ? FOR UPDATE');
            $existing->execute([(int) $recipient['recipient_id']]);
            $linkedUserId = $existing->fetchColumn();
            if ($linkedUserId !== false && (int) $linkedUserId !== $userId) {
                $this->pdo->rollBack();
                return false;
            }
            if ($linkedUserId === false) {
                $this->pdo->prepare("INSERT INTO received_calendars (recipient_id, user_id, personal_message, status, accepted_at) VALUES (?, ?, '', 'accepted', CURRENT_TIMESTAMP)")
                    ->execute([(int) $recipient['recipient_id'], $userId]);
            } else {
                $this->pdo->prepare("UPDATE received_calendars SET status = 'accepted', accepted_at = COALESCE(accepted_at, CURRENT_TIMESTAMP) WHERE recipient_id = ? AND user_id = ?")
                    ->execute([(int) $recipient['recipient_id'], $userId]);
            }

            $this->pdo->commit();
            return true;
        } catch (\Throwable $exception) {
            if ($this->pdo->inTransaction()) $this->pdo->rollBack();
            throw $exception;
        }
    }

    #[Route('/tableau-de-bord/calendrier/{calendarId}/destinataires/ajouter', name: 'calendar_add_recipient_form', requirements: ['calendarId' => '\\d+'], methods: ['GET'])]
    public function addCalendarRecipientForm(int $calendarId, Request $request): Response
    {
        $user = $this->requireUser($request);
        if ($user instanceof Response) return $user;
        $calendar = $this->ownedCalendar($calendarId, (int) $user['id']);
        if (!$calendar) return new Response('Calendrier introuvable.', 404);

        $calendar['recipient_price'] = self::PLANS[$calendar['plan']]['price'];

        return $this->page($request, 'calendar_add_recipient', ['calendar' => $calendar]);
    }

    #[Route('/tableau-de-bord/calendrier/{calendarId}/destinataires/ajouter', name: 'calendar_add_recipient', requirements: ['calendarId' => '\\d+'], methods: ['POST'])]
    public function addCalendarRecipient(int $calendarId, Request $request): Response
    {
        $user = $this->requireUser($request);
        if ($user instanceof Response) return $user;
        $this->checkCsrf($request);
        $calendar = $this->ownedCalendar($calendarId, (int) $user['id']);
        if (!$calendar) return new Response('Calendrier introuvable.', 404);

        $first = trim((string) $request->request->get('first_name'));
        $last = trim((string) $request->request->get('last_name'));
        $email = mb_strtolower(trim((string) $request->request->get('email')));
        if ($first === '' || $last === '' || mb_strlen($first) > 120 || mb_strlen($last) > 120 || mb_strlen($email) > 254 || !filter_var($email, FILTER_VALIDATE_EMAIL)) {
            return $this->redirect('/tableau-de-bord/calendrier/'.$calendarId.'?message='.rawurlencode('Renseignez un prénom, un nom et une adresse e-mail valide pour cette personne.'), $request);
        }

        $priceCents = (int) self::PLANS[$calendar['plan']]['price_cents'];
        $this->pdo->beginTransaction();
        try {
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
                ->execute([bin2hex(random_bytes(12)), $user['id'], $priceCents, ...$buyer]);
            $orderId = (int) $this->pdo->lastInsertId();
            $this->pdo->prepare("INSERT INTO order_items (order_id, item_type, product_code, description, quantity, currency, unit_price_cents, total_cents, recipient_first_name, recipient_last_name, recipient_email) VALUES (?, 'calendar_recipient', ?, ?, 1, 'EUR', ?, ?, ?, ?, ?)")
                ->execute([$orderId, 'recipient_'.$calendar['plan'], 'Destinataire supplémentaire · Calendrier '.$calendar['plan'], $priceCents, $priceCents, $first, $last, $email]);
            $orderItemId = (int) $this->pdo->lastInsertId();
            $this->pdo->prepare('INSERT INTO calendar_recipients (calendar_id, order_item_id, first_name, last_name, email, token, is_primary) VALUES (?, ?, ?, ?, ?, ?, 0)')
                ->execute([$calendarId, $orderItemId, $first, $last, $email, bin2hex(random_bytes(24))]);
            $this->pdo->commit();
        } catch (\Throwable $exception) {
            if ($this->pdo->inTransaction()) $this->pdo->rollBack();
            throw $exception;
        }

        return $this->redirect('/tableau-de-bord/calendrier/'.$calendarId.'?recipient_added=1', $request);
    }

    #[Route('/tableau-de-bord/calendrier/{calendarId}/destinataires/{recipientId}/email', name: 'calendar_recipient_email', requirements: ['calendarId' => '\\d+', 'recipientId' => '\\d+'], methods: ['POST'])]
    public function sendCalendarRecipientEmail(int $calendarId, int $recipientId, Request $request): Response
    {
        $user = $this->requireUser($request);
        if ($user instanceof Response) return $user;
        $this->checkCsrf($request);
        $calendar = $this->ownedCalendar($calendarId, (int) $user['id']);
        if (!$calendar) return new Response('Calendrier introuvable.', 404);

        $statement = $this->pdo->prepare('SELECT cr.first_name, cr.last_name, cr.email, cr.token, o.payment_status, recipient_user.id AS recipient_user_id FROM calendar_recipients cr LEFT JOIN order_items oi ON oi.id = cr.order_item_id LEFT JOIN orders o ON o.id = oi.order_id LEFT JOIN users recipient_user ON recipient_user.email = cr.email WHERE cr.id = ? AND cr.calendar_id = ?');
        $statement->execute([$recipientId, $calendarId]);
        $recipient = $statement->fetch();
        if (!$recipient) return new Response('Destinataire introuvable.', 404);
        $message = trim((string) $request->request->get('personal_message'));
        if (mb_strlen($message) > 2000) {
            return $this->redirect('/tableau-de-bord/calendrier/'.$calendarId.'?message='.rawurlencode('Votre message personnel ne doit pas dépasser 2 000 caractères.'), $request);
        }
        $link = $request->getSchemeAndHttpHost().rtrim($request->getBasePath(), '/').'/cadeau/'.$recipient['token'];
        $ownerName = trim((string) $user['first_name'].' '.(string) $user['last_name']);
        $deliveryOption = (string) $request->request->get('delivery_option', 'now');
        if ($deliveryOption === 'in_app') {
            if (empty($recipient['recipient_user_id'])) {
                return $this->redirect('/tableau-de-bord/calendrier/'.$calendarId.'?message='.rawurlencode('Aucun compte SurpriCase ne correspond à cette adresse e-mail.'), $request);
            }
            $recipientUserId = (int) $recipient['recipient_user_id'];
            $existing = $this->pdo->prepare('SELECT user_id FROM received_calendars WHERE recipient_id = ?');
            $existing->execute([$recipientId]);
            $linkedUserId = $existing->fetchColumn();
            if ($linkedUserId !== false && (int) $linkedUserId !== $recipientUserId) {
                return $this->redirect('/tableau-de-bord/calendrier/'.$calendarId.'?message='.rawurlencode('Ce destinataire est déjà associé à un autre compte.'), $request);
            }
            if ($linkedUserId === false) {
                $this->pdo->prepare("INSERT INTO received_calendars (recipient_id, user_id, personal_message, status) VALUES (?, ?, ?, 'pending')")
                    ->execute([$recipientId, $recipientUserId, $message]);
            } else {
                $this->pdo->prepare('UPDATE received_calendars SET personal_message = ? WHERE recipient_id = ? AND user_id = ?')
                    ->execute([$message, $recipientId, $recipientUserId]);
            }

            return $this->redirect('/tableau-de-bord/calendrier/'.$calendarId.'?invitation_added_to_account=1', $request);
        }
        if ($deliveryOption === 'tomorrow_9') {
            $scheduledAt = (new \DateTimeImmutable('tomorrow', new \DateTimeZone('Europe/Paris')))->setTime(9, 0);
            $pending = $this->pdo->prepare("SELECT id FROM scheduled_calendar_invitations WHERE recipient_id = ? AND status = 'queued' ORDER BY id DESC LIMIT 1");
            $pending->execute([$recipientId]);
            $pendingId = (int) ($pending->fetchColumn() ?: 0);
            $invitationData = [$recipient['email'], $recipient['first_name'], $ownerName !== '' ? $ownerName : 'Une personne qui vous aime', $link, $message, $scheduledAt->format('Y-m-d H:i:s')];
            if ($pendingId > 0) {
                $this->pdo->prepare('UPDATE scheduled_calendar_invitations SET recipient_email = ?, recipient_first_name = ?, owner_name = ?, calendar_url = ?, personal_message = ?, scheduled_at = ?, error_message = NULL WHERE id = ?')
                    ->execute([...$invitationData, $pendingId]);
            } else {
                $this->pdo->prepare('INSERT INTO scheduled_calendar_invitations (calendar_id, recipient_id, recipient_email, recipient_first_name, owner_name, calendar_url, personal_message, scheduled_at) VALUES (?, ?, ?, ?, ?, ?, ?, ?)')
                    ->execute([$calendarId, $recipientId, ...$invitationData]);
            }

            return $this->redirect('/tableau-de-bord/calendrier/'.$calendarId.'?invitation_scheduled=1', $request);
        }
        if ($deliveryOption !== 'now') {
            return $this->redirect('/tableau-de-bord/calendrier/'.$calendarId.'?message='.rawurlencode('Choisissez un mode d’envoi valide.'), $request);
        }
        try {
            $this->mailer->sendCalendarInvitation($recipient['email'], $recipient['first_name'], $ownerName !== '' ? $ownerName : 'Une personne qui vous aime', $link, $message);
        } catch (MailerException $exception) {
            return $this->redirect('/tableau-de-bord/calendrier/'.$calendarId.'?message='.rawurlencode($exception->getMessage()), $request);
        }

        return $this->redirect('/tableau-de-bord/calendrier/'.$calendarId.'?invitation_sent=1', $request);
    }

    #[Route('/tableau-de-bord/calendrier/{calendarId}/destinataires/correction-ia', name: 'calendar_recipient_email_ai', requirements: ['calendarId' => '\\d+'], methods: ['POST'])]
    public function correctCalendarInvitation(int $calendarId, Request $request): Response
    {
        $user = $this->requireUser($request);
        if ($user instanceof Response) return $user;
        $this->checkCsrf($request);
        $calendar = $this->ownedCalendar($calendarId, (int) $user['id']);
        if (!$calendar || $calendar['plan'] !== 'pro') return $this->json(['error' => 'La correction IA du message est réservée à la formule Pro.'], 403);
        $message = trim((string) $request->request->get('message'));
        if ($message === '' || mb_strlen($message) > 2000) return $this->json(['error' => 'Saisissez un message de 1 à 2 000 caractères.'], 400);

        $charge = 1;
        $balance = $this->aiCredits->syncProCalendarGrants((int) $user['id']);
        if ($balance < $charge || !$this->aiCredits->reserve((int) $user['id'], $charge, 'invitation_email', $calendarId)) return $this->json(['error' => 'Crédits IA insuffisants.', 'balance' => $balance], 402);
        try {
            $result = $this->openAi->text('Corrige les fautes et améliore légèrement la fluidité de ce message personnel destiné à accompagner un cadeau. Garde le sens, le ton personnel et la langue française. Renvoie uniquement le texte corrigé.', $message);
            $this->aiCredits->logUsage((int) $user['id'], 'invitation_email', $result, $calendarId);
            return $this->json(['text' => $result['text'], 'balance' => $this->aiCredits->balance((int) $user['id'])]);
        } catch (\Throwable $exception) {
            $this->errorReporter->report($exception, $request, 502);
            $this->aiCredits->refund((int) $user['id'], $charge, 'invitation_email', $calendarId);
            return $this->json(['error' => $exception->getMessage(), 'balance' => $this->aiCredits->balance((int) $user['id'])], 502);
        }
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
        $entry['images'] = $this->dayImages($entry);
        $uploadWarningCount = max(0, (int) $request->query->get('upload_warning', 0));

        $aiBalance = $calendar['plan'] === 'pro' ? $this->aiCredits->syncProCalendarGrants((int) $user['id']) : 0;
        $canBuyAiCredits = $calendar['plan'] === 'pro' && $this->canBuyAiCredits((int) $user['id']);

        if ($request->isMethod('POST')) {
            // PHP discards the entire multipart body when post_max_size is exceeded.
            // Detect that case before CSRF validation so existing content is left untouched.
            $contentLength = (int) $request->server->get('CONTENT_LENGTH', 0);
            $postMax = trim((string) ini_get('post_max_size'));
            if ($contentLength > 0 && preg_match('/^(\d+)\s*([KMG])?$/i', $postMax, $limitMatch)) {
                $postMaxBytes = (int) $limitMatch[1] * match (strtoupper($limitMatch[2] ?? '')) {
                    'G' => 1024 ** 3,
                    'M' => 1024 ** 2,
                    'K' => 1024,
                    default => 1,
                };
                if ($postMaxBytes > 0 && $contentLength > $postMaxBytes && !$request->request->has('_token')) {
                    return $this->page($request, 'edit_day', ['calendar' => $calendar, 'day' => $day, 'entry' => $entry, 'aiBalance' => $aiBalance, 'canBuyAiCredits' => $canBuyAiCredits, 'error' => 'Le total des photos dépasse la limite de réception du serveur. Réduisez leur taille ou envoyez-en moins à la fois. Aucune modification n’a été enregistrée.']);
                }
            }
            $this->checkCsrf($request);
            $message = trim((string) $request->request->get('message'));
            $isSpecial = $request->request->getBoolean('is_special') ? 1 : 0;
            $entry['is_special'] = $isSpecial;
            if (mb_strlen($message) > 1500) {
                $entry['message'] = $message;
                return $this->page($request, 'edit_day', ['calendar' => $calendar, 'day' => $day, 'entry' => $entry, 'aiBalance' => $aiBalance, 'canBuyAiCredits' => $canBuyAiCredits, 'error' => 'Le message ne peut pas dépasser 1 500 caractères.']);
            }
            $newImagePaths = [];
            $uploadWarningCount = 0;
            $requestedRemovals = array_values(array_unique(array_map('strval', ($request->request->all()['remove_images'] ?? []))));
            $removedImagePaths = array_values(array_intersect($entry['images'], $requestedRemovals));
            $generatedPath = (string) $request->request->get('generated_image_path', '');
            if ($generatedPath !== '' && preg_match('#^/uploads/ia_[a-f0-9]{32}\.png$#', $generatedPath) && is_file($this->projectDir.'/public'.$generatedPath)) {
                $newImagePaths[] = $generatedPath;
            }
            /** @var list<UploadedFile> $images */
            $images = array_values(array_filter((array) $request->files->get('images', []), static fn ($image): bool => $image instanceof UploadedFile && $image->getError() !== UPLOAD_ERR_NO_FILE));
            if ($calendar['plan'] === 'leger' && ($images || $newImagePaths)) {
                return $this->page($request, 'edit_day', ['calendar' => $calendar, 'day' => $day, 'entry' => $entry, 'aiBalance' => $aiBalance, 'canBuyAiCredits' => $canBuyAiCredits, 'error' => 'La formule Léger ne comprend pas les images. Choisissez Standard ou Pro.']);
            }
            $availableImageSlots = max(0, 10 - (count($entry['images']) - count($removedImagePaths) + count($newImagePaths)));
            foreach ($images as $image) {
                $entry['message'] = $message;
                if (!$image->isValid()) {
                    ++$uploadWarningCount;
                    continue;
                }
                $mimeType = $this->detectImageMimeType($image->getPathname());
                if ($image->getSize() > 5 * 1024 * 1024 || !in_array($mimeType, ['image/jpeg', 'image/png', 'image/webp'], true)) {
                    ++$uploadWarningCount;
                    continue;
                }
                if (count($newImagePaths) >= $availableImageSlots) {
                    ++$uploadWarningCount;
                    continue;
                }
                $uploadDirectory = $this->projectDir.'/public/uploads';
                if (!is_dir($uploadDirectory) && !@mkdir($uploadDirectory, 0775, true) && !is_dir($uploadDirectory)) {
                    return $this->page($request, 'edit_day', ['calendar' => $calendar, 'day' => $day, 'entry' => $entry, 'aiBalance' => $aiBalance, 'canBuyAiCredits' => $canBuyAiCredits, 'error' => 'Le dossier de stockage des images ne peut pas être créé. Vérifiez les droits du dossier public.']);
                }
                if (!is_writable($uploadDirectory)) {
                    return $this->page($request, 'edit_day', ['calendar' => $calendar, 'day' => $day, 'entry' => $entry, 'aiBalance' => $aiBalance, 'canBuyAiCredits' => $canBuyAiCredits, 'error' => 'Le dossier public/uploads n’est pas accessible en écriture.']);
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
                    ++$uploadWarningCount;
                    continue;
                }
                $newImagePaths[] = '/uploads/'.$name;
            }

            $this->pdo->beginTransaction();
            try {
                $this->pdo->prepare('UPDATE days SET message = ?, is_special = ? WHERE calendar_id = ? AND day_number = ?')->execute([$message, $isSpecial, $calendarId, $day]);
                if ($removedImagePaths) {
                    $deleteImage = $this->pdo->prepare('DELETE FROM day_images WHERE day_id = ? AND image_path = ?');
                    foreach ($removedImagePaths as $removedPath) {
                        if ($removedPath === (string) $entry['image_path']) {
                            $this->pdo->prepare("UPDATE days SET image_path = '' WHERE id = ?")->execute([$entry['id']]);
                        }
                        $deleteImage->execute([$entry['id'], $removedPath]);
                    }
                }
                $insertImage = $this->pdo->prepare('INSERT INTO day_images (day_id, image_path, sort_order) VALUES (?, ?, ?)');
                $imageOrder = count($entry['images']) - count($removedImagePaths);
                foreach ($newImagePaths as $newImagePath) {
                    $insertImage->execute([$entry['id'], $newImagePath, $imageOrder++]);
                }
                $this->pdo->commit();
            } catch (\Throwable $exception) {
                if ($this->pdo->inTransaction()) $this->pdo->rollBack();
                throw $exception;
            }
            foreach ($removedImagePaths as $removedPath) {
                if (!preg_match('#^/uploads/(?:[a-f0-9]{32}\.(?:jpg|png|webp)|ia_[a-f0-9]{32}\.png)$#', $removedPath)) continue;
                $stillUsed = $this->pdo->prepare('SELECT (SELECT COUNT(*) FROM days WHERE image_path = ?) + (SELECT COUNT(*) FROM day_images WHERE image_path = ?)');
                $stillUsed->execute([$removedPath, $removedPath]);
                $file = $this->projectDir.'/public'.$removedPath;
                if (!(int) $stillUsed->fetchColumn() && is_file($file)) @unlink($file);
            }

            $target = '/tableau-de-bord/calendrier/'.$calendarId;
            if ($uploadWarningCount > 0) $target = '/tableau-de-bord/calendrier/'.$calendarId.'/jour/'.$day.'?upload_warning='.$uploadWarningCount;

            return $this->redirect($target, $request);
        }

        $uploadWarning = null;
        if ($uploadWarningCount === 1) {
            $uploadWarning = '1 photo n’a pas été ajoutée (format non pris en charge, taille supérieure à 5 Mo ou erreur de transfert). Les autres modifications et photos valides ont bien été enregistrées.';
        } elseif ($uploadWarningCount > 1) {
            $uploadWarning = sprintf('%d photos n’ont pas été ajoutées (format non pris en charge, taille supérieure à 5 Mo ou erreur de transfert). Les autres modifications et photos valides ont bien été enregistrées.', $uploadWarningCount);
        }

        return $this->page($request, 'edit_day', ['calendar' => $calendar, 'day' => $day, 'entry' => $entry, 'aiBalance' => $aiBalance, 'canBuyAiCredits' => $canBuyAiCredits, 'uploadWarning' => $uploadWarning]);
    }

    #[Route('/tableau-de-bord/calendrier/{calendarId}/jour/{day}/ia-correction', name: 'ai_correct_day', requirements: ['calendarId' => '\\d+', 'day' => '\\d+'], methods: ['POST'])]
    public function aiCorrectDay(int $calendarId, int $day, Request $request): Response
    {
        $user = $this->requireUser($request);
        if ($user instanceof Response) return $user;
        $this->checkCsrf($request);
        $calendar = $this->ownedCalendar($calendarId, (int) $user['id']);
        if (!$calendar || $calendar['plan'] !== 'pro') return $this->json(['error' => 'Cette fonction est réservée à la formule Pro.'], 403);
        $message = trim((string) $request->request->get('message'));
        if ($day < 1 || $day > 25 || $message === '' || mb_strlen($message) > 1500) return $this->json(['error' => 'Saisissez un message de 1 à 1 500 caractères.'], 400);
        $options = $request->request->all('options');
        $allowed = ['rephrase' => 'Reformule le texte en conservant son sens.', 'improve' => 'Améliore la fluidité et le style.', 'warm' => 'Adopte un ton plus chaleureux et personnel.', 'shorten' => 'Rends le texte plus concis.'];
        $selected = array_intersect(array_keys($allowed), is_array($options) ? $options : []);
        $instructions = 'Corrige uniquement le français du message. Garde le sens et la langue. Renvoie seulement le texte corrigé.';
        foreach ($selected as $option) $instructions .= ' '.$allowed[$option];
        $charge = 1;
        $balance = $this->aiCredits->syncProCalendarGrants((int) $user['id']);
        if ($balance < $charge || !$this->aiCredits->reserve((int) $user['id'], $charge, 'case_correction', $calendarId)) return $this->json(['error' => 'Crédits IA insuffisants. La recharge sera disponible avec le paiement en ligne.', 'balance' => $balance], 402);
        try {
            $result = $this->openAi->text($instructions, $message);
            $this->aiCredits->logUsage((int) $user['id'], 'case_correction', $result, $calendarId);
            return $this->json(['text' => $result['text'], 'balance' => $this->aiCredits->balance((int) $user['id'])]);
        } catch (\Throwable $exception) {
            $this->errorReporter->report($exception, $request, 502);
            $this->aiCredits->refund((int) $user['id'], $charge, 'case_correction', $calendarId);
            return $this->json(['error' => $exception->getMessage(), 'balance' => $this->aiCredits->balance((int) $user['id'])], 502);
        }
    }

    #[Route('/tableau-de-bord/calendrier/{calendarId}/jour/{day}/ia-image', name: 'ai_image_day', requirements: ['calendarId' => '\\d+', 'day' => '\\d+'], methods: ['POST'])]
    public function aiImageDay(int $calendarId, int $day, Request $request): Response
    {
        $user = $this->requireUser($request);
        if ($user instanceof Response) return $user;
        $this->checkCsrf($request);
        $calendar = $this->ownedCalendar($calendarId, (int) $user['id']);
        if (!$calendar || $calendar['plan'] !== 'pro') return $this->json(['error' => 'Cette fonction est réservée à la formule Pro.'], 403);
        $message = trim((string) $request->request->get('message'));
        if ($day < 1 || $day > 25 || $message === '' || mb_strlen($message) > 1500) return $this->json(['error' => 'Ajoutez d’abord un message de 1 à 1 500 caractères.'], 400);
        $charge = 15;
        $balance = $this->aiCredits->syncProCalendarGrants((int) $user['id']);
        if ($balance < $charge || !$this->aiCredits->reserve((int) $user['id'], $charge, 'case_image', $calendarId)) return $this->json(['error' => 'Crédits IA insuffisants. La recharge sera disponible avec le paiement en ligne.', 'balance' => $balance], 402);
        try {
            $result = $this->openAi->image('Crée une illustration carrée, chaleureuse et familiale pour accompagner ce message de calendrier de l’Avent. Pas de texte écrit dans l’image. Message : '.$message);
            $directory = $this->projectDir.'/public/uploads';
            if (!is_dir($directory) && !@mkdir($directory, 0775, true) && !is_dir($directory)) throw new \RuntimeException('Le dossier public/uploads ne peut pas être créé.');
            $name = 'ia_'.bin2hex(random_bytes(16)).'.png';
            if (file_put_contents($directory.'/'.$name, $result['bytes'], LOCK_EX) === false) throw new \RuntimeException('Impossible d’enregistrer l’image générée.');
            $this->aiCredits->logUsage((int) $user['id'], 'case_image', $result, $calendarId);
            return $this->json(['image' => '/uploads/'.$name, 'balance' => $this->aiCredits->balance((int) $user['id'])]);
        } catch (\Throwable $exception) {
            $this->errorReporter->report($exception, $request, 502);
            $this->aiCredits->refund((int) $user['id'], $charge, 'case_image', $calendarId);
            return $this->json(['error' => $exception->getMessage(), 'balance' => $this->aiCredits->balance((int) $user['id'])], 502);
        }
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
        $this->pdo->prepare('UPDATE calendar_recipients SET first_name = ?, last_name = ?, email = ? WHERE calendar_id = ? AND is_primary = 1')
            ->execute([$first, $last, $email, $calendarId]);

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

    #[Route('/tableau-de-bord/calendrier/{calendarId}/offre-destinataire', name: 'calendar_recipient_promo', requirements: ['calendarId' => '\\d+'], methods: ['POST'])]
    public function calendarRecipientPromo(int $calendarId, Request $request): Response
    {
        $user = $this->requireUser($request);
        if ($user instanceof Response) return $user;
        $this->checkCsrf($request);
        if (!$this->ownedCalendar($calendarId, (int) $user['id'])) return new Response('Calendrier introuvable.', 404);
        $enabled = $request->request->getBoolean('allow_recipient_promo') ? 1 : 0;
        $this->pdo->prepare('UPDATE calendars SET allow_recipient_promo = ? WHERE id = ? AND user_id = ?')->execute([$enabled, $calendarId, $user['id']]);
        $this->pdo->prepare($enabled
            ? "UPDATE promo_codes pc JOIN calendar_recipients cr ON cr.id = pc.source_recipient_id SET pc.is_active = 1 WHERE cr.calendar_id = ? AND pc.expires_at >= CURRENT_DATE AND pc.source_recipient_id IS NOT NULL"
            : "UPDATE promo_codes pc JOIN calendar_recipients cr ON cr.id = pc.source_recipient_id SET pc.is_active = 0 WHERE cr.calendar_id = ? AND pc.source_recipient_id IS NOT NULL AND pc.is_active = 1")
            ->execute([$calendarId]);
        return $this->redirect('/tableau-de-bord/calendrier/'.$calendarId, $request);
    }

    #[Route('/cadeau/{token}', name: 'recipient', requirements: ['token' => '[a-f0-9]{48}'], methods: ['GET', 'POST'])]
    public function recipient(string $token, Request $request): Response
    {
        $statement = $this->pdo->prepare('SELECT c.*, cr.id AS recipient_id, cr.token AS recipient_token, COALESCE(cr.first_name, c.recipient_first_name) AS recipient_first_name, COALESCE(cr.last_name, c.recipient_last_name) AS recipient_last_name, COALESCE(cr.email, c.recipient_email) AS recipient_email, COALESCE(cr.order_item_id, c.order_item_id) AS recipient_order_item_id, u.first_name AS owner_first, o.payment_status AS order_payment_status FROM calendars c JOIN users u ON u.id = c.user_id LEFT JOIN calendar_recipients cr ON cr.calendar_id = c.id AND (cr.token = ? OR (c.token = ? AND cr.is_primary = 1)) LEFT JOIN order_items oi ON oi.id = COALESCE(cr.order_item_id, c.order_item_id) LEFT JOIN orders o ON o.id = oi.order_id WHERE c.token = ? OR cr.token = ? LIMIT 1');
        $statement->execute([$token, $token, $token, $token]);
        $calendar = $statement->fetch();
        if (!$calendar) {
            return new Response('Ce calendrier est introuvable.', 404);
        }

        $sessionUserId = $this->currentUserId($request);
        $isCreator = $sessionUserId && (int) $sessionUserId === (int) $calendar['user_id'];
        $paymentPending = $calendar['recipient_order_item_id'] !== null && $calendar['order_payment_status'] !== 'paid';
        $limitedUnpaidAccess = $paymentPending && !$isCreator;
        $recipientAccountMatches = false;
        $alreadyReceived = false;
        $receivedCalendarStatus = null;
        if (!empty($calendar['recipient_id'])) {
            $received = $this->pdo->prepare('SELECT user_id, status FROM received_calendars WHERE recipient_id = ?');
            $received->execute([(int) $calendar['recipient_id']]);
            $receivedRecord = $received->fetch();
            if ($receivedRecord) {
                $alreadyReceived = true;
                if ($sessionUserId && (int) $receivedRecord['user_id'] === (int) $sessionUserId) {
                    $receivedCalendarStatus = $receivedRecord['status'];
                }
            }
        }
        if ($sessionUserId && !$isCreator && !empty($calendar['recipient_id']) && filter_var($calendar['recipient_email'], FILTER_VALIDATE_EMAIL)) {
            $account = $this->pdo->prepare('SELECT email FROM users WHERE id = ?');
            $account->execute([$sessionUserId]);
            $recipientAccountMatches = mb_strtolower((string) $account->fetchColumn()) === mb_strtolower((string) $calendar['recipient_email']);
        }
        $showAddReceived = !$isCreator && !$alreadyReceived;
        $offerAvailable = !$isCreator && !empty($calendar['allow_recipient_promo']) && !empty($calendar['recipient_id']);
        $offerCode = null;
        if (!$request->isMethod('POST') && $offerAvailable && $request->query->getBoolean('show_offer')) {
            $offerCode = $this->promoCodes->issueRecipientOffer((int) $calendar['recipient_id'], (int) $calendar['user_id']);
        }

        $actualDay = $this->currentAdventDay();
        $displayDay = $actualDay;
        if ($limitedUnpaidAccess && $displayDay !== null) $displayDay = min($displayDay, 17);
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
            if (!$day || !$entry) {
                return new Response('Cette case est vide.', 400);
            }
            $entry['images'] = $this->dayImages($entry);
            if ($day === 25 && empty($calendar['include_day25'])) {
                return new Response('Le cadeau du 25 décembre n’est pas activé.', 403);
            }
            if ($limitedUnpaidAccess && (int) $day > 17) {
                return new Response('Cette case n’est pas encore disponible.', 403);
            }
            if ($displayDay !== null && (int) $day > $displayDay) {
                return new Response('Cette case n’est pas encore disponible.', 403);
            }
            if ($entry['message'] === '' && !$entry['images']) {
                return new Response('Cette surprise est encore en préparation.', 400);
            }
            if ($countOpens) {
                $opened = $this->pdo->prepare('INSERT IGNORE INTO opened_days (calendar_id, day_number) VALUES (?, ?)');
                $opened->execute([$calendar['id'], $day]);
            }

            return $this->page($request, 'recipient', [
                'calendar' => $calendar,
                'hideSiteChrome' => !$sessionUserId,
                'days' => $this->recipientDays((int) $calendar['id'], $countOpens),
                'countOpens' => $countOpens,
                'displayDay' => $displayDay,
                'daysUntilAvailable' => $daysUntilAvailable,
                'paymentPending' => $limitedUnpaidAccess,
                'showAddReceived' => $showAddReceived,
                'recipientAccountMatches' => $recipientAccountMatches,
                'receivedCalendarStatus' => $receivedCalendarStatus,
                'opened' => $day,
                'openedEntry' => $entry,
                'offerAvailable' => $offerAvailable,
            ]);
        }

        return $this->page($request, 'recipient', [
            'calendar' => $calendar,
            'hideSiteChrome' => !$sessionUserId,
            'days' => $this->recipientDays((int) $calendar['id'], $countOpens),
            'countOpens' => $countOpens,
            'displayDay' => $displayDay,
            'daysUntilAvailable' => $daysUntilAvailable,
            'paymentPending' => $limitedUnpaidAccess,
            'showAddReceived' => $showAddReceived,
            'recipientAccountMatches' => $recipientAccountMatches,
            'receivedCalendarStatus' => $receivedCalendarStatus,
            'offerCode' => $offerCode,
        ]);
    }

    #[Route('/offres', name: 'plans', methods: ['GET'])]
    public function plans(Request $request): Response
    {
        $user = $this->requireUser($request);
        if ($user instanceof Response) {
            return $user;
        }

        return $this->page($request, 'plans', ['user' => $user, 'plans' => self::PLANS, 'quantities' => ['leger' => 0, 'standard' => 0, 'pro' => 0], 'calendarMode' => 'separate']);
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
        $calendarMode = (string) $request->request->get('calendar_mode', 'separate');
        if (!in_array($calendarMode, ['shared', 'separate'], true)) $calendarMode = 'separate';
        if ($error !== null) {
            return $this->page($request, 'plans', ['user' => $user, 'plans' => self::PLANS, 'quantities' => $quantities, 'calendarMode' => $calendarMode, 'error' => $error]);
        }
        if (array_sum($quantities) < 1) {
            return $this->page($request, 'plans', ['user' => $user, 'plans' => self::PLANS, 'quantities' => $quantities, 'calendarMode' => $calendarMode, 'error' => 'Choisissez au moins un destinataire.']);
        }

        $request->getSession()->set('purchase_cart', $quantities);
        $request->getSession()->set('purchase_mode', $calendarMode);
        $items = $this->purchaseGroups($quantities, $calendarMode);

        return $this->page($request, 'purchase_recipients', [
            'plans' => self::PLANS,
            'items' => $items,
            'total' => $this->purchaseTotal($quantities),
            'recipientCount' => array_sum($quantities),
            'calendarCount' => count($items),
        ]);
    }

    #[Route('/offres/acheter', name: 'purchase_calendars', methods: ['POST'])]
    public function purchaseCalendars(Request $request): Response
    {
        $user = $this->requireUser($request);
        if ($user instanceof Response) return $user;
        $this->checkCsrf($request);
        $quantities = $request->getSession()->get('purchase_cart', []);
        if (!is_array($quantities) || array_sum($quantities) < 1) return $this->redirect('/offres', $request);
        $mode = (string) $request->getSession()->get('purchase_mode', 'separate');
        if (!in_array($mode, ['shared', 'separate'], true)) $mode = 'separate';
        $items = $this->purchaseGroups($quantities, $mode);
        $postedRecipients = $request->request->all('recipients');
        $errors = [];
        foreach ($items as $groupIndex => &$item) {
            $item['recipients'] = [];
            for ($recipientIndex = 0; $recipientIndex < $item['quantity']; ++$recipientIndex) {
                $recipient = $postedRecipients[$groupIndex][$recipientIndex] ?? [];
                $first = trim((string) ($recipient['first_name'] ?? ''));
                $last = trim((string) ($recipient['last_name'] ?? ''));
                $email = mb_strtolower(trim((string) ($recipient['email'] ?? '')));
                if ($first === '' || $last === '' || mb_strlen($first) > 120 || mb_strlen($last) > 120 || mb_strlen($email) > 254 || !filter_var($email, FILTER_VALIDATE_EMAIL)) $errors[$groupIndex.'-'.$recipientIndex] = true;
                $item['recipients'][] = ['first_name' => $first, 'last_name' => $last, 'email' => $email];
            }
        }
        unset($item);
        if ($errors) {
            return $this->page($request, 'purchase_recipients', [
                'plans' => self::PLANS,
                'items' => $items,
                'total' => $this->purchaseTotal($quantities),
                'recipientCount' => array_sum($quantities),
                'calendarCount' => count($items),
                'errors' => $errors,
                'error' => 'Vérifiez les coordonnées des destinataires signalés.',
            ]);
        }

        $this->pdo->beginTransaction();
        try {
            $totalCents = array_sum(array_map(static fn (array $item): int => (int) $item['total_cents'], $items));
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
                $primary = $item['recipients'][0];
                $description = $item['quantity'] > 1 ? 'Calendrier partagé de l’Avent '.$item['name'] : 'Calendrier de l’Avent '.$item['name'];
                $this->pdo->prepare("INSERT INTO order_items (order_id, item_type, product_code, description, quantity, currency, unit_price_cents, total_cents, recipient_first_name, recipient_last_name, recipient_email) VALUES (?, 'calendar', ?, ?, ?, 'EUR', ?, ?, ?, ?, ?)")
                    ->execute([$orderId, $item['plan'], $description, $item['quantity'], $item['price_cents'], $item['total_cents'], $primary['first_name'], $primary['last_name'], $primary['email']]);
                $this->createCalendar((int) $user['id'], $item, (int) $this->pdo->lastInsertId(), $item['recipients']);
            }
            $this->pdo->commit();
        } catch (\Throwable $exception) {
            $this->pdo->rollBack();
            throw $exception;
        }

        $request->getSession()->remove('purchase_cart');
        $request->getSession()->remove('purchase_mode');
        return $this->redirect('/commandes/'.$orderId.'/paiement', $request);
    }
    #[Route('/newsletter', name: 'newsletter', methods: ['GET', 'POST'])]
    public function newsletter(Request $request): Response
    {
        if (!$request->isMethod('POST')) return $this->redirect('/', $request);
        $this->checkCsrf($request);
        $userId = $this->currentUserId($request);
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

    private function createCalendar(int $userId, array $item, int $orderItemId, array $recipients): void
    {
        $primary = $recipients[0];
        $calendarToken = bin2hex(random_bytes(24));
        $this->pdo->prepare('INSERT INTO calendars (user_id, token, recipient_first_name, recipient_last_name, recipient_email, plan, order_item_id) VALUES (?, ?, ?, ?, ?, ?, ?)')
            ->execute([$userId, $calendarToken, $primary['first_name'], $primary['last_name'], $primary['email'], $item['plan'], $orderItemId]);
        $calendarId = (int) $this->pdo->lastInsertId();
        $insertRecipient = $this->pdo->prepare('INSERT INTO calendar_recipients (calendar_id, order_item_id, first_name, last_name, email, token, is_primary) VALUES (?, ?, ?, ?, ?, ?, ?)');
        foreach ($recipients as $index => $recipient) {
            $recipientToken = $index === 0 ? $calendarToken : bin2hex(random_bytes(24));
            $insertRecipient->execute([$calendarId, $orderItemId, $recipient['first_name'], $recipient['last_name'], $recipient['email'], $recipientToken, $index === 0 ? 1 : 0]);
        }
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

    private function recipientLinks(int $calendarId, Request $request): array
    {
        $statement = $this->pdo->prepare('SELECT cr.id, cr.first_name, cr.last_name, cr.email, cr.token, cr.is_primary, o.payment_status, recipient_user.id AS account_user_id FROM calendar_recipients cr LEFT JOIN order_items oi ON oi.id = cr.order_item_id LEFT JOIN orders o ON o.id = oi.order_id LEFT JOIN users recipient_user ON recipient_user.email = cr.email WHERE cr.calendar_id = ? ORDER BY cr.is_primary DESC, cr.id ASC');
        $statement->execute([$calendarId]);
        $base = $request->getSchemeAndHttpHost().rtrim($request->getBasePath(), '/').'/cadeau/';
        $recipients = $statement->fetchAll();
        foreach ($recipients as &$recipient) $recipient['share_link'] = $base.$recipient['token'];
        unset($recipient);
        return $recipients;
    }

    private function removeUnusedCalendarImages(array $imagePaths): void
    {
        $uploadRoot = realpath($this->projectDir.'/public/uploads');
        if ($uploadRoot === false) return;

        $usage = $this->pdo->prepare('SELECT (SELECT COUNT(*) FROM days WHERE image_path = ?) + (SELECT COUNT(*) FROM day_images WHERE image_path = ?)');
        foreach ($imagePaths as $path) {
            if (!preg_match('#^/uploads/(?:[a-f0-9]{32}\.(?:jpg|png|webp)|ia_[a-f0-9]{32}\.png)$#', (string) $path)) continue;
            $usage->execute([$path, $path]);
            if ((int) $usage->fetchColumn() > 0) continue;

            $file = realpath($uploadRoot.DIRECTORY_SEPARATOR.substr((string) $path, strlen('/uploads/')));
            if ($file !== false && str_starts_with($file, $uploadRoot.DIRECTORY_SEPARATOR) && is_file($file)) {
                @unlink($file);
            }
        }
    }

    /** Run one fixed maintenance command without invoking a shell. */
    private function runAdminCommand(array $command, string $workingDirectory): array
    {
        if (!function_exists('proc_open')) {
            throw new \RuntimeException('proc_open est désactivé par la configuration PHP du serveur.');
        }
        $descriptors = [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']];
        $environment = getenv();
        if (!is_array($environment)) $environment = [];
        $environment = array_filter($environment, static fn ($value): bool => is_string($value) || is_numeric($value));
        $environment['GIT_TERMINAL_PROMPT'] = '0';
        $environment['GIT_SSH_COMMAND'] = 'ssh -o BatchMode=yes -o ConnectTimeout=10';

        $process = @proc_open($command, $descriptors, $pipes, $workingDirectory, $environment, ['bypass_shell' => true]);
        if (!is_resource($process)) throw new \RuntimeException('Impossible de démarrer la commande système.');
        fclose($pipes[0]);
        stream_set_blocking($pipes[1], false);
        stream_set_blocking($pipes[2], false);
        $output = '';
        $deadline = microtime(true) + 240;
        $exitCode = -1;
        $timedOut = false;

        do {
            $read = [$pipes[1], $pipes[2]];
            $write = $except = null;
            @stream_select($read, $write, $except, 0, 200000);
            foreach ($read as $stream) {
                $chunk = stream_get_contents($stream);
                if (is_string($chunk) && $chunk !== '' && strlen($output) < 1000000) $output .= $chunk;
            }
            $status = proc_get_status($process);
            if (!$status['running']) {
                $exitCode = (int) $status['exitcode'];
                break;
            }
            if (microtime(true) >= $deadline) {
                $timedOut = true;
                proc_terminate($process);
            }
        } while (!$timedOut);

        foreach ([1, 2] as $index) {
            $chunk = stream_get_contents($pipes[$index]);
            if (is_string($chunk) && $chunk !== '' && strlen($output) < 1000000) $output .= $chunk;
            fclose($pipes[$index]);
        }
        $closedCode = proc_close($process);
        if ($timedOut) throw new \RuntimeException('La commande a dépassé la limite de 4 minutes. Sortie : '.mb_substr($output, 0, 1500));
        if ($exitCode < 0) $exitCode = $closedCode;

        return ['exit_code' => $exitCode, 'output' => trim($output)];
    }

    private function recipientDays(int $calendarId, bool $countOpens): array
    {
        $openedColumn = $countOpens ? '(o.day_number IS NOT NULL)' : '0';
        $join = $countOpens ? 'LEFT JOIN opened_days o ON o.calendar_id = d.calendar_id AND o.day_number = d.day_number' : '';
        $statement = $this->pdo->prepare("SELECT d.*, $openedColumn AS is_open FROM days d $join WHERE d.calendar_id = ?");
        $statement->execute([$calendarId]);
        $days = $statement->fetchAll();
        foreach ($days as &$dayEntry) {
            $dayEntry['images'] = $this->dayImages($dayEntry);
        }
        unset($dayEntry);
        shuffle($days);

        return $days;
    }

    /** @return list<string> */
    private function dayImages(array $day): array
    {
        $paths = [];
        if (!empty($day['image_path'])) {
            $paths[] = (string) $day['image_path'];
        }
        $statement = $this->pdo->prepare('SELECT image_path FROM day_images WHERE day_id = ? ORDER BY sort_order, id');
        $statement->execute([(int) $day['id']]);
        foreach ($statement->fetchAll(PDO::FETCH_COLUMN) as $path) {
            if (is_string($path) && $path !== '') $paths[] = $path;
        }

        return $paths;
    }

    private function requireUser(Request $request): array|Response
    {
        $id = $this->currentUserId($request);
        if (!$id) {
            $response = $this->redirect('/connexion', $request);
            $this->expireRememberCookie($request, $response);
            return $response;
        }
        $statement = $this->pdo->prepare('SELECT * FROM users WHERE id = ?');
        $statement->execute([$id]);

        $user = $statement->fetch();
        if ($user) return $user;
        $response = $this->redirect('/connexion', $request);
        $this->expireRememberCookie($request, $response);
        return $response;
    }

    private function currentUserId(Request $request): ?int
    {
        $session = $request->getSession();
        $id = $session->get('user_id');
        $rememberExpiresAt = $session->get('remember_auth_expires_at');
        if ($id && $rememberExpiresAt !== null && (int) $rememberExpiresAt <= time()) {
            $session->remove('user_id');
            $session->remove('remember_auth_expires_at');
            $session->migrate(true);
            $id = null;
        }
        $supportRequestId = filter_var($session->get('admin_support_request_id'), FILTER_VALIDATE_INT);
        if ($id && $supportRequestId) {
            $supportQuery = $this->pdo->prepare('SELECT user_id, admin_user_id, status, consent_expires_at FROM admin_support_requests WHERE id = ?');
            $supportQuery->execute([(int) $supportRequestId]);
            $support = $supportQuery->fetch();
            if ($support && (int) $support['admin_user_id'] === (int) $id && $support['status'] === 'active') {
                if (strtotime((string) $support['consent_expires_at'].' UTC') > time()) return (int) $support['user_id'];
                $this->finishAdminSupport((int) $supportRequestId, 'expired', false, $request);
            }
            $session->remove('admin_support_request_id');
        }
        if ($id) return (int) $id;

        $token = (string) $request->cookies->get(self::REMEMBER_COOKIE, '');
        if (!preg_match('/^[a-f0-9]{64}$/', $token)) return null;
        $statement = $this->pdo->prepare('SELECT user_id, expires_at FROM remember_tokens WHERE token_hash = ? AND expires_at > ?');
        $statement->execute([hash('sha256', $token), time()]);
        $rememberToken = $statement->fetch();
        if (!$rememberToken) return null;

        $session->migrate(true);
        $session->set('user_id', (int) $rememberToken['user_id']);
        $session->set('remember_auth_expires_at', (int) $rememberToken['expires_at']);

        return (int) $rememberToken['user_id'];
    }

    private function activeAdminSupportForUser(int $userId, ?Request $request = null): ?array
    {
        $statement = $this->pdo->prepare("SELECT r.*, a.first_name AS admin_first_name, a.last_name AS admin_last_name FROM admin_support_requests r JOIN users a ON a.id = r.admin_user_id WHERE r.user_id = ? AND r.status = 'active' ORDER BY r.started_at DESC LIMIT 1");
        $statement->execute([$userId]);
        $active = $statement->fetch();
        if (!$active) return null;
        if (strtotime((string) $active['consent_expires_at'].' UTC') <= time()) {
            $this->finishAdminSupport((int) $active['id'], 'expired', false, $request);
            return null;
        }
        return $active;
    }

    private function acceptedAdminSupportForUser(int $userId): ?array
    {
        $statement = $this->pdo->prepare("SELECT r.*, a.first_name AS admin_first_name, a.last_name AS admin_last_name FROM admin_support_requests r JOIN users a ON a.id = r.admin_user_id WHERE r.user_id = ? AND r.status = 'accepted' AND r.consent_expires_at > UTC_TIMESTAMP() ORDER BY r.decision_at DESC LIMIT 1");
        $statement->execute([$userId]);
        return $statement->fetch() ?: null;
    }

    private function supportEvents(int $requestId): array
    {
        $statement = $this->pdo->prepare('SELECT id, event_type, route_name, page_label, http_method, response_status, created_at FROM admin_support_events WHERE request_id = ? ORDER BY id ASC');
        $statement->execute([$requestId]);
        return $statement->fetchAll();
    }

    private function isAdminSupportOwner(int $requestId, int $adminId): bool
    {
        if ($requestId < 1 || $adminId < 1) return false;
        $statement = $this->pdo->prepare("SELECT 1 FROM admin_support_requests WHERE id = ? AND admin_user_id = ? AND status = 'active'");
        $statement->execute([$requestId, $adminId]);
        return (bool) $statement->fetchColumn();
    }

    private function finishAdminSupport(int $requestId, string $status, bool $interrupted, ?Request $request = null): void
    {
        $statement = $this->pdo->prepare("SELECT r.*, u.first_name, u.last_name, u.email, a.first_name AS admin_first_name, a.last_name AS admin_last_name, a.email AS admin_email FROM admin_support_requests r JOIN users u ON u.id = r.user_id JOIN users a ON a.id = r.admin_user_id WHERE r.id = ? AND r.status = 'active'");
        $statement->execute([$requestId]);
        $support = $statement->fetch();
        if (!$support) return;

        $events = $this->supportEvents($requestId);
        $summary = 'Aucune page ni action n’a été enregistrée.';
        if ($events) {
            try {
                $summary = $this->openAi->summarizeAdminSupport($events);
            } catch (\Throwable) {
                $summary = implode("\n", array_map(static fn (array $event): string => (string) $event['created_at'].' — '.(string) $event['page_label'].' (HTTP '.(int) $event['response_status'].')', $events));
            }
        }
        $now = new \DateTimeImmutable('now', new \DateTimeZone('UTC'));
        $started = new \DateTimeImmutable((string) $support['started_at'], new \DateTimeZone('UTC'));
        $durationSeconds = max(0, $now->getTimestamp() - $started->getTimestamp());
        $duration = sprintf('%d h %02d min', intdiv($durationSeconds, 3600), intdiv($durationSeconds % 3600, 60));
        $paris = new \DateTimeZone('Europe/Paris');
        $startedAt = $started->setTimezone($paris)->format('d/m/Y à H\hi');
        $endedAt = $now->setTimezone($paris)->format('d/m/Y à H\hi');
        $this->pdo->prepare("UPDATE admin_support_requests SET status = ?, ended_at = ?, summary = ? WHERE id = ? AND status = 'active'")
            ->execute([$status, $now->format('Y-m-d H:i:s'), $summary, $requestId]);

        try {
            $this->mailer->sendAdminSupportFinished((string) $support['email'], (string) $support['first_name'], trim($support['admin_first_name'].' '.$support['admin_last_name']), (string) $support['reason'], $startedAt, $endedAt, $duration, $summary, $interrupted);
        } catch (\Throwable $exception) {
            if ($request) $this->errorReporter->report($exception, $request);
        }
        if ($interrupted) {
            try {
                $this->mailer->sendAdminSupportInterrupted((string) $support['admin_email'], trim($support['first_name'].' '.$support['last_name']), (string) $support['email'], $endedAt);
            } catch (\Throwable $exception) {
                if ($request) $this->errorReporter->report($exception, $request);
            }
        }
    }

    private function administratorEmail(): string
    {
        return strtolower(trim((string) ($_SERVER['NEWSLETTER_ADMIN_EMAIL'] ?? $_ENV['NEWSLETTER_ADMIN_EMAIL'] ?? 'mthuet.pro@gmail.com')));
    }

    private function setRememberLogin(Request $request, Response $response, int $userId, bool $remember): void
    {
        $this->revokeRememberToken((string) $request->cookies->get(self::REMEMBER_COOKIE, ''));
        $session = $request->getSession();
        if (!$remember) {
            $session->remove('remember_auth_expires_at');
            $this->expireRememberCookie($request, $response);
            return;
        }

        $now = time();
        $expiresAt = $now + self::REMEMBER_DURATION;
        $this->pdo->prepare('DELETE FROM remember_tokens WHERE expires_at <= ?')->execute([$now]);
        $token = bin2hex(random_bytes(32));
        $this->pdo->prepare('INSERT INTO remember_tokens (user_id, token_hash, expires_at) VALUES (?, ?, ?)')
            ->execute([$userId, hash('sha256', $token), $expiresAt]);
        $session->set('remember_auth_expires_at', $expiresAt);
        $response->headers->setCookie(new Cookie(
            self::REMEMBER_COOKIE,
            $token,
            $expiresAt,
            $request->getBasePath() ?: '/',
            null,
            $this->rememberCookieSecure($request),
            true,
            false,
            Cookie::SAMESITE_LAX,
        ));
    }

    private function revokeRememberToken(string $token): void
    {
        if (!preg_match('/^[a-f0-9]{64}$/', $token)) return;
        $this->pdo->prepare('DELETE FROM remember_tokens WHERE token_hash = ?')->execute([hash('sha256', $token)]);
    }

    private function rememberCookieSecure(Request $request): bool
    {
        $environment = (string) ($_SERVER['APP_ENV'] ?? $_ENV['APP_ENV'] ?? 'dev');

        return $request->isSecure() || $environment === 'prod';
    }

    private function expireRememberCookie(Request $request, Response $response): void
    {
        $response->headers->setCookie(new Cookie(
            self::REMEMBER_COOKIE,
            '',
            time() - 3600,
            $request->getBasePath() ?: '/',
            null,
            $this->rememberCookieSecure($request),
            true,
            false,
            Cookie::SAMESITE_LAX,
        ));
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

    private function purchaseGroups(array $quantities, string $mode): array
    {
        $items = [];
        foreach (self::PLANS as $plan => $details) {
            $recipientCount = (int) ($quantities[$plan] ?? 0);
            $groupSizes = $mode === 'shared' && $recipientCount > 0 ? [$recipientCount] : array_fill(0, $recipientCount, 1);
            foreach ($groupSizes as $groupSize) {
                $items[] = [
                    'plan' => $plan,
                    'name' => $details['name'],
                    'price' => $details['price'],
                    'price_cents' => $details['price_cents'],
                    'quantity' => $groupSize,
                    'total' => $groupSize * $details['price'],
                    'total_cents' => $groupSize * $details['price_cents'],
                    'recipients' => [],
                ];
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

    private function isOwnerAccount(array $user): bool
    {
        return in_array(strtolower(trim((string) ($user['email'] ?? ''))), ['mthuet.pro@gmail.com', 'mattmatt.thuet@gmail.com'], true);
    }

    private function isPaymentBetaTester(int $userId): bool
    {
        $statement = $this->pdo->prepare("SELECT 1 FROM payment_beta_testers WHERE user_id = ? AND status = 'accepted' LIMIT 1");
        $statement->execute([$userId]);

        return (bool) $statement->fetchColumn();
    }

    private function hasPaymentBetaInvitation(int $userId): bool
    {
        $statement = $this->pdo->prepare('SELECT 1 FROM payment_beta_testers WHERE user_id = ? LIMIT 1');
        $statement->execute([$userId]);
        return (bool) $statement->fetchColumn();
    }

    private function hasProCalendar(int $userId): bool
    {
        $statement = $this->pdo->prepare("SELECT 1 FROM calendars WHERE user_id = ? AND plan = 'pro' LIMIT 1");
        $statement->execute([$userId]);
        return (bool) $statement->fetchColumn();
    }

    private function canBuyAiCredits(int $userId): bool
    {
        $mode = $this->stripePayments->mode();
        return $this->hasProCalendar($userId) && ($mode === 'live' || ($mode === 'test' && $this->isPaymentBetaTester($userId)));
    }

    private function validateBetaAnswers(Request $request): array|Response
    {
        $doneAllowed = ['calendar_create', 'direct_payment', 'account_payment', 'credit_purchase'];
        $issueAllowed = ['none', 'order_summary', 'billing', 'stripe', 'confirmation', 'email', 'credits', 'other'];
        $done = $request->request->all('tasks_done');
        $issues = $request->request->all('issues');
        if (count(array_diff($done, $doneAllowed)) || count(array_diff($issues, $issueAllowed))) {
            return new Response('Réponse invalide.', 400);
        }
        $flow = (string) $request->request->get('flow_rating', '');
        $ease = filter_var($request->request->get('ease_rating'), FILTER_VALIDATE_INT);
        $comments = trim((string) $request->request->get('comments', ''));
        $improvement = trim((string) $request->request->get('improvement', ''));
        if (!in_array($flow, ['excellent', 'good', 'average', 'difficult', 'blocked'], true) || $ease === false || $ease < 1 || $ease > 5 || mb_strlen($comments) > 4000 || mb_strlen($improvement) > 2000) {
            return new Response('Vérifiez les réponses du questionnaire.', 422);
        }
        return ['tasks_done' => array_values(array_unique($done)), 'flow_rating' => $flow, 'ease_rating' => $ease, 'issues' => array_values(array_unique($issues)), 'comments' => $comments, 'improvement' => $improvement];
    }

    private function generatePaymentBetaReport(): void
    {
        $accepted = (int) $this->pdo->query("SELECT COUNT(*) FROM payment_beta_testers WHERE status = 'accepted'")->fetchColumn();
        $answered = (int) $this->pdo->query("SELECT COUNT(*) FROM payment_beta_feedback f JOIN payment_beta_testers bt ON bt.user_id = f.user_id WHERE bt.status = 'accepted'")->fetchColumn();
        if ($accepted === 0 || $answered < $accepted) return;
        $existing = $this->pdo->query('SELECT report, emailed_at FROM payment_beta_reports WHERE id = 1')->fetch();
        if ($existing && $existing['emailed_at']) return;
        $report = (string) ($existing['report'] ?? '');
        if ($report === '') {
            try {
                $responses = $this->pdo->query("SELECT f.answers_json FROM payment_beta_feedback f JOIN payment_beta_testers bt ON bt.user_id = f.user_id WHERE bt.status = 'accepted' ORDER BY f.submitted_at")->fetchAll(PDO::FETCH_COLUMN);
                $data = array_map(static fn (string $json): array => json_decode($json, true) ?: [], $responses);
                $generated = $this->openAi->text(
                    'Tu analyses les retours du programme bêta de paiement de SurpriCase. Rédige en français un rapport opérationnel concis avec : résumé, problèmes bloquants classés par fréquence et gravité, irritants, améliorations recommandées, et actions prioritaires. Distingue clairement les faits des interprétations. N’invente rien et précise quand les réponses ne permettent pas de conclure.',
                    json_encode(['nombre_de_reponses' => count($data), 'reponses_anonymisees' => $data], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR)
                );
                $report = $generated['text'];
                $this->pdo->prepare("INSERT INTO payment_beta_reports (id, report, created_at, emailed_at, error_message) VALUES (1, ?, CURRENT_TIMESTAMP, NULL, NULL) ON DUPLICATE KEY UPDATE report = VALUES(report), created_at = VALUES(created_at), error_message = NULL")->execute([$report]);
            } catch (\Throwable $exception) {
                $this->pdo->prepare("INSERT INTO payment_beta_reports (id, report, created_at, emailed_at, error_message) VALUES (1, '', CURRENT_TIMESTAMP, NULL, ?) ON DUPLICATE KEY UPDATE error_message = VALUES(error_message)")->execute([mb_substr($exception->getMessage(), 0, 500)]);
                return;
            }
        }
        try {
            $adminEmail = strtolower(trim((string) ($_SERVER['NEWSLETTER_ADMIN_EMAIL'] ?? $_ENV['NEWSLETTER_ADMIN_EMAIL'] ?? 'mthuet.pro@gmail.com')));
            $this->mailer->sendBetaReport($adminEmail, $report, $answered);
            $this->pdo->prepare('UPDATE payment_beta_reports SET emailed_at = CURRENT_TIMESTAMP, error_message = NULL WHERE id = 1')->execute();
        } catch (\Throwable $exception) {
            $this->pdo->prepare('UPDATE payment_beta_reports SET error_message = ? WHERE id = 1')->execute([mb_substr($exception->getMessage(), 0, 500)]);
        }
    }

    private function page(Request $request, string $template, array $data = []): Response
    {
        if (!isset($data['appVersion'])) {
            $releaseInfo = require $this->projectDir.'/config/releases.php';
            $data['appVersion'] = $releaseInfo['current'];
        }
        $token = $request->getSession()->get('csrf_token');
        if (!$token) {
            $token = bin2hex(random_bytes(32));
            $request->getSession()->set('csrf_token', $token);
        }
        $currentUserId = $this->currentUserId($request);
        $loggedIn = $currentUserId !== null;
        $supportControl = null;
        $supportSessionId = filter_var($request->getSession()->get('admin_support_request_id'), FILTER_VALIDATE_INT);
        if ($loggedIn && $supportSessionId) {
            $supportQuery = $this->pdo->prepare("SELECT r.id, r.user_id, r.admin_user_id, r.reason, r.consent_expires_at, u.first_name AS target_first_name, u.last_name AS target_last_name FROM admin_support_requests r JOIN users u ON u.id = r.user_id WHERE r.id = ? AND r.user_id = ? AND r.status = 'active'");
            $supportQuery->execute([(int) $supportSessionId, $currentUserId]);
            $supportControl = $supportQuery->fetch() ?: null;
        }
        $data['supportControl'] = $supportControl;
        $layoutEmail = '';
        $layoutNewsletterSubscribed = false;
        $layoutIsNewsletterAdmin = false;
        if ($loggedIn) {
            $statement = $this->pdo->prepare('SELECT email FROM users WHERE id = ?');
            $statement->execute([$currentUserId]);
            $layoutEmail = (string) $statement->fetchColumn();
            if ($layoutEmail !== '') {
                $layoutIsNewsletterAdmin = $this->isNewsletterAdmin(['email' => $layoutEmail]);
                $statement = $this->pdo->prepare('SELECT is_active FROM newsletter_subscribers WHERE email = ?');
                $statement->execute([$layoutEmail]);
                $layoutNewsletterSubscribed = (bool) $statement->fetchColumn();
            }
        }
        $data['chestExcluded'] = $layoutEmail !== '' && $this->chestGame->isExcluded($layoutEmail);
        $data['chestGameClosed'] = $this->chestGame->isDrawn();
        $data['chestSolved'] = false;
        if ($loggedIn) {
            $solvedQuery = $this->pdo->prepare('SELECT solved_at FROM chest_user_attempts WHERE user_id = ?');
            $solvedQuery->execute([$currentUserId]);
            $data['chestSolved'] = (bool) $solvedQuery->fetchColumn();
        }
        $data['canPreviewChestClue'] = $loggedIn && $this->isOwnerAccount(['email' => $layoutEmail]) && !empty($data['chestExcluded']);
        $data['showChestClue'] = false;
        $data['chestClueToken'] = '';
        $data['chestClueChance'] = 0;
        if ($loggedIn && empty($data['chestExcluded']) && empty($data['chestSolved'])) {
            $data['chestClueChance'] = $this->chestGame->clueChance($currentUserId);
            $data['showChestClue'] = random_int(1, 100) <= $data['chestClueChance'];
            if ($data['showChestClue']) {
                $data['chestClueToken'] = bin2hex(random_bytes(32));
                $request->getSession()->set('chest_clue_nonce', hash('sha256', $data['chestClueToken']));
            } else {
                $request->getSession()->remove('chest_clue_nonce');
            }
        } elseif (!empty($data['canPreviewChestClue'])) {
            $data['chestClueToken'] = bin2hex(random_bytes(32));
            $request->getSession()->set('chest_clue_nonce', hash('sha256', $data['chestClueToken']));
        } else {
            $request->getSession()->remove('chest_clue_nonce');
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

    private function json(array $data, int $status = 200): Response
    {
        return new Response(json_encode($data, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE), $status, ['Content-Type' => 'application/json; charset=UTF-8']);
    }
}
