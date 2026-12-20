<?php

namespace App\Service;

use PDO;
use Stripe\StripeClient;
use Stripe\Webhook;
use Symfony\Component\HttpFoundation\Request;

final class StripePaymentService
{
    private PDO $pdo;

    public function __construct(Database $database, private Mailer $mailer, private PromoCodeService $promoCodes)
    {
        $this->pdo = $database->pdo();
    }

    public function enabled(): bool
    {
        return $this->setting('PAYMENT_ENABLED') === '1';
    }

    public function configured(): bool
    {
        if (!$this->enabled()) return false;

        $mode = $this->mode();
        $secret = $this->setting('STRIPE_SECRET_KEY');
        $webhookSecret = $this->setting('STRIPE_WEBHOOK_SECRET');
        $expectedKeyPrefixes = match ($mode) {
            'test' => ['sk_test_', 'rk_test_'],
            'live' => ['sk_live_', 'rk_live_'],
            default => [],
        };
        $validKeyPrefix = false;
        foreach ($expectedKeyPrefixes as $prefix) {
            if (str_starts_with($secret, $prefix)) {
                $validKeyPrefix = true;
                break;
            }
        }
        if (!$validKeyPrefix || $webhookSecret === '' || !str_starts_with($webhookSecret, 'whsec_')) return false;

        return true;
    }

    /** Expires any still-open Checkout Session before an unpaid calendar is removed. */
    public function expireOpenCheckoutSessions(int $orderId, int $userId): void
    {
        $groupCheckout = $this->pdo->prepare("SELECT COUNT(DISTINCT p.id) FROM payments p LEFT JOIN payment_order_allocations a ON a.payment_id = p.id WHERE (p.order_id = ? OR a.order_id = ?) AND p.provider = ? AND p.status IN ('creating','checkout_open') AND (p.order_id <> ? OR EXISTS (SELECT 1 FROM payment_order_allocations a2 WHERE a2.payment_id = p.id AND a2.order_id <> ?))");
        $groupCheckout->execute([$orderId, $orderId, $this->provider(), $orderId, $orderId]);
        if ((int) $groupCheckout->fetchColumn() > 0) {
            throw new CalendarDeletionException('Une session de paiement inclut cette commande. Terminez ou laissez expirer le paiement avant de supprimer ce calendrier.');
        }
        $query = $this->pdo->prepare("SELECT o.payment_status, p.id, p.provider_checkout_id, p.status FROM orders o LEFT JOIN payments p ON p.order_id = o.id AND p.provider = ? AND p.status IN ('creating', 'checkout_open') WHERE o.id = ? AND o.user_id = ? FOR UPDATE");
        $query->execute([$this->provider(), $orderId, $userId]);
        $attempts = $query->fetchAll();
        if (!$attempts) {
            throw new CalendarDeletionException('La commande associée au calendrier est introuvable.');
        }

        if ((string) $attempts[0]['payment_status'] === 'paid') {
            throw new CalendarDeletionException('Cette commande vient d’être payée. Actualisez la page puis réessayez.');
        }

        $activeAttempts = array_values(array_filter($attempts, static fn (array $attempt): bool => $attempt['id'] !== null));
        if ($activeAttempts === []) {
            return;
        }
        if (!$this->configured()) {
            throw new CalendarDeletionException('Impossible de vérifier une session Stripe active. Réessayez dans quelques instants.');
        }

        $stripe = $this->client();
        foreach ($activeAttempts as $attempt) {
            if ($attempt['status'] === 'creating') {
                throw new CalendarDeletionException('Une préparation de paiement est en cours. Attendez quelques instants puis réessayez.');
            }
            $checkoutId = trim((string) $attempt['provider_checkout_id']);
            if ($checkoutId === '') {
                throw new CalendarDeletionException('La session de paiement est en cours de finalisation. Réessayez dans quelques instants.');
            }

            try {
                $session = $stripe->checkout->sessions->retrieve($checkoutId);
            } catch (\Stripe\Exception\InvalidRequestException) {
                $this->pdo->prepare("UPDATE payments SET status = 'failed', failure_code = 'session_not_found' WHERE id = ? AND status = 'checkout_open'")
                    ->execute([(int) $attempt['id']]);
                continue;
            }

            if ($session->status === 'complete' || (string) ($session->payment_status ?? '') === 'paid') {
                throw new CalendarDeletionException('Le paiement est déjà en cours de confirmation. Actualisez la page puis réessayez.');
            }
            if ($session->status === 'open') {
                $stripe->checkout->sessions->expire($checkoutId);
            } elseif ($session->status !== 'expired') {
                throw new CalendarDeletionException('La session Stripe ne peut pas être fermée maintenant. Réessayez plus tard.');
            }
            $this->pdo->prepare("UPDATE payments SET status = 'expired' WHERE id = ? AND status = 'checkout_open'")
                ->execute([(int) $attempt['id']]);
        }

        $this->pdo->prepare("UPDATE orders SET payment_status = 'expired' WHERE id = ? AND user_id = ? AND payment_status = 'pending'")
            ->execute([$orderId, $userId]);
    }

    public function mode(): string
    {
        return $this->setting('PAYMENT_MODE') ?: 'test';
    }

    /** Completes fully discounted orders without opening a Stripe Checkout session. */
    public function completePromoFreeOrders(int $userId, array $orderIds, array $billing, array $promoQuote, string $baseUrl): void
    {
        $orderIds = array_values(array_unique(array_filter(array_map('intval', $orderIds), static fn (int $id): bool => $id > 0)));
        sort($orderIds);
        if ($orderIds === []) throw new \RuntimeException('Aucune commande ne peut être validée.');

        $this->pdo->beginTransaction();
        try {
            $marks = implode(',', array_fill(0, count($orderIds), '?'));
            $query = $this->pdo->prepare("SELECT * FROM orders WHERE user_id = ? AND id IN ($marks) AND payment_status <> 'paid' AND status NOT IN ('cancelled','refunded') ORDER BY id FOR UPDATE");
            $query->execute([$userId, ...$orderIds]);
            $orders = $query->fetchAll();
            $currentIds = array_map(static fn (array $order): int => (int) $order['id'], $orders);
            if ($currentIds !== $orderIds) throw new \RuntimeException('Une commande a changé. Actualisez le récapitulatif.');

            $total = array_sum(array_map(static fn (array $order): int => (int) $order['total_cents'], $orders));
            $quotedIds = array_values(array_map('intval', $promoQuote['order_ids'] ?? []));
            sort($quotedIds);
            if ((int) ($promoQuote['total_cents'] ?? -1) !== $total
                || $quotedIds !== $orderIds
                || (int) ($promoQuote['discount_cents'] ?? 0) !== $total) {
                throw new \RuntimeException('La remise ne couvre plus la totalité de la commande. Vérifiez de nouveau le code promotionnel.');
            }

            $active = $this->pdo->prepare("SELECT COUNT(DISTINCT p.id) FROM payments p LEFT JOIN payment_order_allocations a ON a.payment_id = p.id WHERE (p.order_id IN ($marks) OR a.order_id IN ($marks)) AND p.status IN ('creating','checkout_open')");
            $active->execute([...$orderIds, ...$orderIds]);
            if ((int) $active->fetchColumn() > 0) throw new \RuntimeException('Un paiement Stripe est déjà en cours pour cette commande. Terminez-le ou attendez son expiration.');

            $anchor = $orders[0];
            $idempotencyKey = hash('sha256', 'promo-free:'.$userId.':'.implode(',', $orderIds).':'.(int) $promoQuote['id'].':'.(int) ($promoQuote['redemption_id'] ?? 0));
            $this->pdo->prepare("INSERT INTO payments (order_id, provider, idempotency_key, status, amount_cents, promotion_code, promo_code_id, discount_cents, currency, paid_at) VALUES (?, 'promo_free', ?, 'succeeded', 0, ?, ?, ?, 'EUR', CURRENT_TIMESTAMP)")
                ->execute([(int) $anchor['id'], $idempotencyKey, (string) $promoQuote['code'], (int) $promoQuote['id'], $total]);
            $paymentId = (int) $this->pdo->lastInsertId();
            $this->promoCodes->attachToPayment($promoQuote, $paymentId, $userId, (int) ($promoQuote['discount_order_id'] ?? $anchor['id']));

            $allocation = $this->pdo->prepare('INSERT INTO payment_order_allocations (payment_id, order_id, amount_cents) VALUES (?, ?, 0)');
            foreach ($orders as $order) {
                $allocation->execute([$paymentId, (int) $order['id']]);
                $this->pdo->prepare("UPDATE orders SET status = 'paid', payment_status = 'paid', buyer_type = ?, buyer_company_name = ?, buyer_siren = ?, buyer_vat_number = ?, buyer_phone = ?, buyer_address_line1 = ?, buyer_address_line2 = ?, buyer_postal_code = ?, buyer_city = ?, buyer_region = ?, buyer_country_code = ? WHERE id = ? AND user_id = ?")
                    ->execute([$billing['buyer_type'], $billing['buyer_company_name'] ?: null, $billing['buyer_siren'] ?: null, $billing['buyer_vat_number'] ?: null, $billing['buyer_phone'] ?: null, $billing['buyer_address_line1'], $billing['buyer_address_line2'] ?: null, $billing['buyer_postal_code'], $billing['buyer_city'], $billing['buyer_region'] ?: null, $billing['buyer_country_code'], (int) $order['id'], $userId]);
            }
            $this->promoCodes->finishPayment($paymentId, true);
            $this->pdo->commit();
        } catch (\Throwable $exception) {
            if ($this->pdo->inTransaction()) $this->pdo->rollBack();
            throw $exception;
        }

        $this->notifyPaymentOutcome($paymentId, 'succeeded', $baseUrl);
    }

    /** Cancels open Stripe sessions before privately comping one of the owner's orders. */
    public function expireSessionsBeforeOwnerComp(int $userId, array $orderIds, string $baseUrl): void
    {
        $orderIds = array_values(array_unique(array_filter(array_map('intval', $orderIds), static fn (int $id): bool => $id > 0)));
        if ($orderIds === []) return;
        $marks = implode(',', array_fill(0, count($orderIds), '?'));
        $query = $this->pdo->prepare("SELECT DISTINCT p.* FROM payments p LEFT JOIN payment_order_allocations a ON a.payment_id = p.id WHERE (p.order_id IN ($marks) OR a.order_id IN ($marks)) AND p.provider = ? AND p.status IN ('creating','checkout_open') ORDER BY p.id");
        $query->execute([...$orderIds, ...$orderIds, $this->provider()]);
        $active = $query->fetchAll();
        if ($active && !$this->configured()) throw new PaymentInProgressException('Une session de paiement Stripe est encore ouverte. Elle doit être vérifiée avant de prendre en charge cette commande.');

        foreach ($active as $payment) {
            if ($payment['status'] === 'creating' || trim((string) $payment['provider_checkout_id']) === '') {
                throw new PaymentInProgressException('Une session de paiement est en cours de préparation. Attendez quelques instants puis réessayez.');
            }
            $session = $this->client()->checkout->sessions->retrieve((string) $payment['provider_checkout_id']);
            if ((bool) ($session->livemode ?? false) !== ($this->mode() === 'live')
                || (int) ($session->metadata->surpricase_payment_id ?? 0) !== (int) $payment['id']
                || (int) ($session->metadata->surpricase_order_id ?? 0) !== (int) $payment['order_id']
                || (int) ($session->amount_total ?? -1) !== (int) $payment['amount_cents']) {
                throw new \UnexpectedValueException('La session Stripe ouverte ne correspond pas à la commande à prendre en charge.');
            }
            if ($session->status === 'complete' && ($session->payment_status ?? '') === 'paid') {
                $this->pdo->beginTransaction();
                try {
                    $this->markPaymentSucceeded((int) $payment['id'], (int) $payment['order_id'], $session);
                    $this->pdo->commit();
                } catch (\Throwable $exception) {
                    if ($this->pdo->inTransaction()) $this->pdo->rollBack();
                    throw $exception;
                }
                $this->notifyPaymentOutcome((int) $payment['id'], 'succeeded', $baseUrl);
                throw new PaymentInProgressException('Stripe vient de confirmer un paiement pour cette commande. Actualisez la page avant de continuer.');
            }
            if ($session->status === 'open') $this->client()->checkout->sessions->expire((string) $payment['provider_checkout_id']);
            elseif ($session->status !== 'expired') throw new PaymentInProgressException('Stripe vérifie encore une tentative de paiement. Actualisez votre compte avant de réessayer.');
            $this->pdo->prepare("UPDATE payments SET status = 'expired', failure_code = 'owner_comp' WHERE id = ? AND status IN ('creating','checkout_open')")->execute([(int) $payment['id']]);
            $this->promoCodes->finishPayment((int) $payment['id'], false);
        }
    }

    /** Records the owner's order as complimentary without creating a Stripe charge. */
    public function completeOwnerComplimentaryOrders(int $userId, array $orderIds, array $billing, string $baseUrl): void
    {
        $orderIds = array_values(array_unique(array_filter(array_map('intval', $orderIds), static fn (int $id): bool => $id > 0)));
        sort($orderIds);
        if ($orderIds === []) throw new \RuntimeException('Aucune commande ne peut être validée.');

        $this->pdo->beginTransaction();
        try {
            $marks = implode(',', array_fill(0, count($orderIds), '?'));
            $query = $this->pdo->prepare("SELECT * FROM orders WHERE user_id = ? AND id IN ($marks) AND payment_status <> 'paid' AND status NOT IN ('cancelled','refunded') ORDER BY id FOR UPDATE");
            $query->execute([$userId, ...$orderIds]);
            $orders = $query->fetchAll();
            $currentIds = array_map(static fn (array $order): int => (int) $order['id'], $orders);
            if ($currentIds !== $orderIds) throw new \RuntimeException('Une commande a changé. Actualisez le récapitulatif.');

            $active = $this->pdo->prepare("SELECT COUNT(DISTINCT p.id) FROM payments p LEFT JOIN payment_order_allocations a ON a.payment_id = p.id WHERE (p.order_id IN ($marks) OR a.order_id IN ($marks)) AND p.provider = ? AND p.status IN ('creating','checkout_open')");
            $active->execute([...$orderIds, ...$orderIds, $this->provider()]);
            if ((int) $active->fetchColumn() > 0) throw new PaymentInProgressException('Une tentative de paiement reste active. Actualisez votre compte puis réessayez.');

            $total = array_sum(array_map(static fn (array $order): int => (int) $order['total_cents'], $orders));
            $anchor = $orders[0];
            $idempotencyKey = hash('sha256', 'owner-comp:'.$userId.':'.implode(',', $orderIds));
            $this->pdo->prepare("INSERT INTO payments (order_id, provider, idempotency_key, status, amount_cents, promotion_code, discount_cents, currency, paid_at) VALUES (?, 'promo_free', ?, 'succeeded', 0, 'OWNER-COMPLIMENTARY', ?, 'EUR', CURRENT_TIMESTAMP)")
                ->execute([(int) $anchor['id'], $idempotencyKey, $total]);
            $paymentId = (int) $this->pdo->lastInsertId();
            $allocation = $this->pdo->prepare('INSERT INTO payment_order_allocations (payment_id, order_id, amount_cents) VALUES (?, ?, 0)');
            foreach ($orders as $order) {
                $allocation->execute([$paymentId, (int) $order['id']]);
                $this->pdo->prepare("UPDATE orders SET status = 'paid', payment_status = 'paid', buyer_type = ?, buyer_company_name = ?, buyer_siren = ?, buyer_vat_number = ?, buyer_phone = ?, buyer_address_line1 = ?, buyer_address_line2 = ?, buyer_postal_code = ?, buyer_city = ?, buyer_region = ?, buyer_country_code = ? WHERE id = ? AND user_id = ?")
                    ->execute([$billing['buyer_type'] ?? ($order['buyer_type'] ?: 'individual'), $billing['buyer_company_name'] ?: null, $billing['buyer_siren'] ?: null, $billing['buyer_vat_number'] ?: null, $billing['buyer_phone'] ?: null, $billing['buyer_address_line1'] ?: null, $billing['buyer_address_line2'] ?: null, $billing['buyer_postal_code'] ?: null, $billing['buyer_city'] ?: null, $billing['buyer_region'] ?: null, $billing['buyer_country_code'] ?: null, (int) $order['id'], $userId]);
            }
            $this->pdo->commit();
        } catch (\Throwable $exception) {
            if ($this->pdo->inTransaction()) $this->pdo->rollBack();
            throw $exception;
        }
        $this->notifyPaymentOutcome($paymentId, 'succeeded', $baseUrl);
    }

    /** Creates or reuses an open Checkout Session for an owned order. */
    public function checkout(int $orderId, int $userId, array $items, string $baseUrl, ?array $promoQuote = null): string
    {
        if (!$this->configured()) {
            throw new \RuntimeException('Le paiement Stripe est désactivé ou sa configuration est incomplète.');
        }
        $promotionCode = trim((string) ($promoQuote['code'] ?? ''));
        $discountCents = (int) ($promoQuote['discount_cents'] ?? 0);

        $this->pdo->beginTransaction();
        try {
            $provider = $this->provider();
            $query = $this->pdo->prepare("SELECT * FROM orders WHERE id = ? AND user_id = ? AND payment_status <> 'paid' AND status NOT IN ('cancelled', 'refunded') FOR UPDATE");
            $query->execute([$orderId, $userId]);
            $order = $query->fetch();
            if (!$order) throw new \RuntimeException('Cette commande ne peut pas être payée.');
            if ((int) $order['total_cents'] - $discountCents < 1) throw new \RuntimeException('La remise doit laisser au moins 0,01 € à payer.');

            $groupedAttempt = $this->pdo->prepare("SELECT p.id FROM payment_order_allocations a JOIN payments p ON p.id = a.payment_id WHERE a.order_id = ? AND p.order_id <> ? AND p.provider = ? AND p.status IN ('creating','checkout_open') LIMIT 1");
            $groupedAttempt->execute([$orderId, $orderId, $provider]);
            if ($groupedAttempt->fetchColumn()) throw new \RuntimeException('Cette commande fait partie d’un paiement groupé déjà en cours. Terminez-le ou attendez son expiration.');

            $query = $this->pdo->prepare("SELECT * FROM payments WHERE order_id = ? AND provider = ? AND status IN ('creating', 'checkout_open') ORDER BY id DESC LIMIT 1 FOR UPDATE");
            $query->execute([$orderId, $provider]);
            $existing = $query->fetch();
            if ($existing && ((string) ($existing['promotion_code'] ?? '') !== $promotionCode || (int) $existing['amount_cents'] !== max(0, (int) $order['total_cents'] - $discountCents))) {
                if ($existing['status'] === 'creating') {
                    $this->pdo->prepare("UPDATE payments SET status = 'expired', failure_code = 'promotion_changed' WHERE id = ?")->execute([(int) $existing['id']]);
                    $existing = false;
                } elseif (!empty($existing['provider_checkout_id'])) {
                    $openSession = $this->client()->checkout->sessions->retrieve((string) $existing['provider_checkout_id']);
                    if ($openSession->status === 'complete') throw new \RuntimeException('Stripe traite déjà cette commande. La confirmation va apparaître dans votre compte sous peu.');
                    if ($openSession->status === 'open') $this->client()->checkout->sessions->expire((string) $existing['provider_checkout_id']);
                    $this->pdo->prepare("UPDATE payments SET status = 'expired', failure_code = 'promotion_changed' WHERE id = ?")->execute([(int) $existing['id']]);
                    $existing = false;
                }
            }
            if ($existing && $existing['status'] === 'creating' && strtotime((string) $existing['created_at']) > time() - 300) {
                throw new \RuntimeException('La préparation du paiement est déjà en cours. Réessayez dans quelques instants.');
            }
            if ($existing && $existing['status'] === 'creating') {
                $this->pdo->prepare("UPDATE payments SET status = 'failed', failure_code = 'checkout_timeout' WHERE id = ?")
                    ->execute([(int) $existing['id']]);
                $existing = false;
            }
            $this->pdo->commit();

            $stripe = $this->client();
            if ($existing && $existing['provider_checkout_id']) {
                try {
                    $session = $stripe->checkout->sessions->retrieve((string) $existing['provider_checkout_id']);
                    if ($session->status === 'open' && $session->url) return (string) $session->url;
                    if ($session->status === 'complete') {
                        throw new \RuntimeException('Stripe traite déjà cette commande. La confirmation va apparaître dans votre compte sous peu.');
                    }
                    $this->pdo->prepare("UPDATE payments SET status = 'expired' WHERE id = ? AND status = 'checkout_open'")
                        ->execute([(int) $existing['id']]);
                } catch (\Stripe\Exception\InvalidRequestException $exception) {
                    $this->pdo->prepare("UPDATE payments SET status = 'failed', failure_code = 'session_lookup_failed' WHERE id = ? AND status = 'checkout_open'")
                        ->execute([(int) $existing['id']]);
                }
            }

            $idempotencyKey = hash('sha256', $orderId.':'.bin2hex(random_bytes(24)));
            $this->pdo->beginTransaction();
            try {
                $netAmountCents = max(0, (int) $order['total_cents'] - $discountCents);
                $this->pdo->prepare("INSERT INTO payments (order_id, provider, idempotency_key, status, amount_cents, currency) VALUES (?, ?, ?, 'creating', ?, 'EUR')")
                    ->execute([$orderId, $provider, $idempotencyKey, $netAmountCents]);
                $paymentId = (int) $this->pdo->lastInsertId();
                if ($promoQuote !== null) $this->promoCodes->attachToPayment($promoQuote, $paymentId, $userId, $orderId);
                $this->pdo->prepare("UPDATE orders SET payment_status = 'pending' WHERE id = ? AND user_id = ?")
                    ->execute([$orderId, $userId]);
                $this->pdo->commit();
            } catch (\Throwable $exception) {
                if ($this->pdo->inTransaction()) $this->pdo->rollBack();
                throw $exception;
            }

            $netAmountCents = (int) $order['total_cents'] - $discountCents;
            // Stripe receives only the final amount. Promo codes and discount details stay in SurpriCase.
            $lineItems = [[
                'quantity' => 1,
                'price_data' => [
                    'currency' => 'eur',
                    'unit_amount' => $netAmountCents,
                    'product_data' => ['name' => 'Commande SurpriCase'],
                ],
            ]];

            try {
                $checkoutData = [
                    'mode' => 'payment',
                    'locale' => 'fr',
                    'customer_email' => (string) $order['buyer_email'],
                    'client_reference_id' => (string) $order['order_reference'],
                    'line_items' => $lineItems,
                    'success_url' => rtrim($baseUrl, '/').'/commandes/'.$orderId.'/retour?session_id={CHECKOUT_SESSION_ID}',
                    'cancel_url' => rtrim($baseUrl, '/').'/commandes/'.$orderId.'/retour?annule=1',
                    'payment_intent_data' => [
                        'metadata' => [
                            'surpricase_order_id' => (string) $orderId,
                            'surpricase_order_reference' => (string) $order['order_reference'],
                            'surpricase_payment_id' => (string) $paymentId,
                        ],
                    ],
                    'metadata' => [
                        'surpricase_order_id' => (string) $orderId,
                        'surpricase_order_reference' => (string) $order['order_reference'],
                        'surpricase_payment_id' => (string) $paymentId,
                    ],
                ];
                $session = $stripe->checkout->sessions->create($checkoutData, ['idempotency_key' => $idempotencyKey]);
            } catch (\Throwable $exception) {
                $this->pdo->prepare("UPDATE payments SET status = 'failed', failure_code = 'checkout_creation_failed', failure_message = ? WHERE id = ?")
                    ->execute([mb_substr($exception->getMessage(), 0, 500), $paymentId]);
                $this->promoCodes->finishPayment($paymentId, false);
                throw new \RuntimeException('Stripe n’a pas pu préparer le paiement. Vérifiez la configuration du compte et réessayez.', 0, $exception);
            }

            $this->pdo->prepare("UPDATE payments SET provider_checkout_id = ?, status = 'checkout_open', amount_cents = ? WHERE id = ?")
                ->execute([(string) $session->id, (int) $session->amount_total, $paymentId]);
            return (string) $session->url;
        } catch (\Throwable $exception) {
            if ($this->pdo->inTransaction()) $this->pdo->rollBack();
            throw $exception;
        }
    }

    /** Creates one Stripe Checkout for every currently unpaid order owned by the account. */
    public function checkoutBalance(int $userId, array $billing, string $baseUrl, ?array $promoQuote = null): string
    {
        if (!$this->configured()) throw new \RuntimeException('Le paiement Stripe est désactivé ou sa configuration est incomplète.');
        $this->pdo->beginTransaction();
        try {
            $query = $this->pdo->prepare("SELECT * FROM orders WHERE user_id = ? AND payment_status <> 'paid' AND status NOT IN ('cancelled','refunded') ORDER BY id FOR UPDATE");
            $query->execute([$userId]);
            $orders = $query->fetchAll();
            if (!$orders) throw new \RuntimeException('Aucune commande impayée à régler.');
            $orderIds = array_map(static fn(array $o): int => (int) $o['id'], $orders);
            $marks = implode(',', array_fill(0, count($orderIds), '?'));
            $this->pdo->prepare("UPDATE payments p LEFT JOIN payment_order_allocations a ON a.payment_id = p.id SET p.status = 'failed', p.failure_code = 'checkout_timeout' WHERE (p.order_id IN ($marks) OR a.order_id IN ($marks)) AND p.status = 'creating' AND p.created_at < DATE_SUB(CURRENT_TIMESTAMP, INTERVAL 5 MINUTE)")
                ->execute(array_merge($orderIds, $orderIds));
            $total = array_sum(array_map(static fn(array $o): int => (int) $o['total_cents'], $orders));
            if ($total < 1) throw new \RuntimeException('Le solde des commandes est nul.');
            $currentOrderIds = array_map('intval', $orderIds);
            if ($promoQuote !== null && (($promoQuote['order_ids'] ?? []) !== $currentOrderIds || (int) ($promoQuote['total_cents'] ?? -1) !== $total)) {
                throw new \RuntimeException("Le montant des commandes a chang\u{e9}. V\u{e9}rifiez de nouveau le code promotionnel.");
            }
            $discountCents = (int) ($promoQuote['discount_cents'] ?? 0);
            if ($discountCents < 0 || $discountCents >= $total) throw new \RuntimeException("La remise doit laisser un montant positif \u{e0} r\u{e9}gler.");
            $netTotal = $total - $discountCents;

            // Reuse a still-open Checkout for the same balance when the browser retries its POST.
            $active = $this->pdo->prepare("SELECT p.* FROM payments p WHERE p.provider = ? AND p.status IN ('creating','checkout_open') AND (p.order_id IN ($marks) OR p.id IN (SELECT payment_id FROM payment_order_allocations WHERE order_id IN ($marks))) ORDER BY p.id DESC FOR UPDATE");
            $active->execute([$this->provider(), ...$orderIds, ...$orderIds]);
            foreach ($active->fetchAll() as $activePayment) {
                if ($activePayment['status'] === 'creating') {
                    throw new PaymentInProgressException("La pr\u{e9}paration du paiement est en cours. R\u{e9}essayez dans quelques instants.");
                }

                $checkoutId = (string) ($activePayment['provider_checkout_id'] ?? '');
                if ($checkoutId === '') {
                    $this->pdo->prepare("UPDATE payments SET status = 'expired', failure_code = 'missing_checkout_session' WHERE id = ? AND status = 'checkout_open'")->execute([(int) $activePayment['id']]);
                    continue;
                }
                try {
                    $existingSession = $this->client()->checkout->sessions->retrieve($checkoutId);
                } catch (\Stripe\Exception\InvalidRequestException) {
                    $this->pdo->prepare("UPDATE payments SET status = 'failed', failure_code = 'session_not_found' WHERE id = ? AND status = 'checkout_open'")->execute([(int) $activePayment['id']]);
                    continue;
                }

                if ($existingSession->status === 'expired') {
                    $this->pdo->prepare("UPDATE payments SET status = 'expired' WHERE id = ? AND status = 'checkout_open'")->execute([(int) $activePayment['id']]);
                    continue;
                }

                $metadata = $existingSession->metadata ?? null;
                if ((bool) ($existingSession->livemode ?? false) !== ($this->mode() === 'live')
                    || (int) ($metadata->surpricase_payment_id ?? 0) !== (int) $activePayment['id']
                    || (int) ($metadata->surpricase_order_id ?? 0) !== (int) $activePayment['order_id']
                    || (int) ($existingSession->amount_total ?? -1) !== (int) $activePayment['amount_cents']
                    || strtolower((string) ($existingSession->currency ?? '')) !== strtolower((string) $activePayment['currency'])) {
                    throw new \UnexpectedValueException("La session Stripe existante ne correspond pas au paiement enregistr\u{e9}.");
                }

                if ($existingSession->status === 'complete') {
                    if ((string) ($existingSession->payment_status ?? '') === 'paid') {
                        $this->markPaymentSucceeded((int) $activePayment['id'], (int) $activePayment['order_id'], $existingSession);
                        $this->pdo->commit();
                        $this->notifyPaymentOutcome((int) $activePayment['id'], 'succeeded', $baseUrl);
                        return rtrim($baseUrl, '/').'/tableau-de-bord';
                    }
                    throw new PaymentInProgressException("Stripe confirme encore ce paiement. Actualisez votre compte dans quelques instants avant de r\u{e9}essayer.");
                }
                if ($existingSession->status !== 'open') {
                    throw new PaymentInProgressException("Une session Stripe est en cours de v\u{e9}rification. Actualisez votre compte dans quelques instants.");
                }

                $allocationQuery = $this->pdo->prepare('SELECT order_id FROM payment_order_allocations WHERE payment_id = ? ORDER BY order_id');
                $allocationQuery->execute([(int) $activePayment['id']]);
                $allocatedOrderIds = array_map('intval', $allocationQuery->fetchAll(PDO::FETCH_COLUMN));
                $expectedOrderIds = $currentOrderIds;
                sort($allocatedOrderIds);
                sort($expectedOrderIds);
                $samePromotion = (string) ($activePayment['promotion_code'] ?? '') === (string) ($promoQuote['code'] ?? '');
                if ($allocatedOrderIds === $expectedOrderIds
                    && (int) $activePayment['amount_cents'] === $netTotal
                    && $samePromotion
                    && !empty($existingSession->url)) {
                    $this->pdo->commit();
                    return (string) $existingSession->url;
                }

                // Replacing a different open Checkout first prevents two sessions from charging the same order.
                $this->client()->checkout->sessions->expire($checkoutId);
                $this->pdo->prepare("UPDATE payments SET status = 'expired', failure_code = 'balance_replaced' WHERE id = ? AND status = 'checkout_open'")->execute([(int) $activePayment['id']]);
                $this->promoCodes->finishPayment((int) $activePayment['id'], false);
            }
            $anchor = $orders[0];
            $provider = $this->provider();
            $idempotencyKey = hash('sha256', $userId.':balance:'.implode(',', $orderIds).':'.bin2hex(random_bytes(16)));
            $this->pdo->prepare("INSERT INTO payments (order_id, provider, idempotency_key, status, amount_cents, currency) VALUES (?, ?, ?, 'creating', ?, 'EUR')")
                ->execute([(int) $anchor['id'], $provider, $idempotencyKey, $netTotal]);
            $paymentId = (int) $this->pdo->lastInsertId();
            if ($promoQuote !== null) $this->promoCodes->attachToPayment($promoQuote, $paymentId, $userId, (int) ($promoQuote['discount_order_id'] ?? $anchor['id']));
            $allocation = $this->pdo->prepare('INSERT INTO payment_order_allocations (payment_id, order_id, amount_cents) VALUES (?, ?, ?)');
            $discountLeft = $discountCents;
            $discountOrderId = (int) ($promoQuote['discount_order_id'] ?? $anchor['id']);
            foreach ($orders as $order) {
                $orderAmount = (int) $order['total_cents'];
                $orderDiscount = 0;
                if ($promoQuote !== null && ($promoQuote['applies_to'] ?? '') === 'cheapest_calendar') {
                    if ((int) $order['id'] === $discountOrderId) $orderDiscount = min($orderAmount, $discountLeft);
                } elseif ($discountLeft > 0) {
                    $orderDiscount = min($orderAmount, $discountLeft);
                }
                $discountLeft -= $orderDiscount;
                $allocation->execute([$paymentId, (int) $order['id'], $orderAmount - $orderDiscount]);
                $this->pdo->prepare("UPDATE orders SET payment_status = 'pending', buyer_type = ?, buyer_company_name = ?, buyer_siren = ?, buyer_vat_number = ?, buyer_phone = ?, buyer_address_line1 = ?, buyer_address_line2 = ?, buyer_postal_code = ?, buyer_city = ?, buyer_region = ?, buyer_country_code = ? WHERE id = ?")
                    ->execute([$billing['buyer_type'], $billing['buyer_company_name'] ?: null, $billing['buyer_siren'] ?: null, $billing['buyer_vat_number'] ?: null, $billing['buyer_phone'] ?: null, $billing['buyer_address_line1'], $billing['buyer_address_line2'] ?: null, $billing['buyer_postal_code'], $billing['buyer_city'], $billing['buyer_region'] ?: null, $billing['buyer_country_code'], (int) $order['id']]);
            }
            $this->pdo->commit();

            // Promo details remain in SurpriCase. Stripe receives only the final grouped amount.
            $lineItems = [['quantity' => 1, 'price_data' => ['currency' => 'eur', 'unit_amount' => $netTotal, 'product_data' => ['name' => 'Commandes SurpriCase']]]];
            $metadata = ['surpricase_order_id' => (string) $anchor['id'], 'surpricase_order_reference' => (string) $anchor['order_reference'], 'surpricase_payment_id' => (string) $paymentId, 'surpricase_order_count' => (string) count($orders)];
            try {
                $session = $this->client()->checkout->sessions->create([
                    'mode' => 'payment', 'locale' => 'fr', 'customer_email' => (string) $anchor['buyer_email'],
                    'client_reference_id' => (string) $anchor['order_reference'], 'line_items' => $lineItems,
                    'success_url' => rtrim($baseUrl, '/').'/commandes/'.(int) $anchor['id'].'/retour?session_id={CHECKOUT_SESSION_ID}',
                    'cancel_url' => rtrim($baseUrl, '/').'/commandes/'.(int) $anchor['id'].'/retour?annule=1',
                    'payment_intent_data' => ['metadata' => $metadata], 'metadata' => $metadata,
                ], ['idempotency_key' => $idempotencyKey]);
            } catch (\Throwable $exception) {
                $this->pdo->prepare("UPDATE payments SET status = 'failed', failure_code = 'checkout_creation_failed', failure_message = ? WHERE id = ?")
                    ->execute([mb_substr($exception->getMessage(), 0, 500), $paymentId]);
                $this->promoCodes->finishPayment($paymentId, false);
                $this->pdo->prepare("UPDATE orders SET payment_status = 'failed' WHERE id IN ($marks) AND payment_status <> 'paid'")->execute($orderIds);
                throw new \RuntimeException('Stripe n’a pas pu préparer le paiement. Vérifiez la configuration et réessayez.', 0, $exception);
            }
            $this->pdo->prepare("UPDATE payments SET provider_checkout_id = ?, status = 'checkout_open' WHERE id = ?")
                ->execute([(string) $session->id, $paymentId]);
            return (string) $session->url;
        } catch (\Throwable $exception) {
            if ($this->pdo->inTransaction()) $this->pdo->rollBack();
            throw $exception;
        }
    }

    /** Creates a Stripe Checkout for AI credits (20% commission added to the credit value). */
    public function checkoutAiCredits(int $userId, int $creditCents, string $baseUrl): string
    {
        if (!$this->configured()) {
            throw new \RuntimeException('Le paiement Stripe n’est pas configuré.');
        }
        if (!in_array($creditCents, [500, 1000, 2000], true)) {
            throw new \InvalidArgumentException('Montant de recharge invalide.');
        }

        $userQuery = $this->pdo->prepare('SELECT email FROM users WHERE id = ?');
        $userQuery->execute([$userId]);
        $email = $userQuery->fetchColumn();
        if (!$email) throw new \RuntimeException('Compte introuvable.');

        $feeCents = (int) round($creditCents * 0.20);
        $amountCents = $creditCents + $feeCents;
        $idempotencyKey = hash('sha256', 'ai-credit:'.$userId.':'.bin2hex(random_bytes(24)));
        $this->pdo->prepare("INSERT INTO ai_credit_purchases (user_id, provider, idempotency_key, status, credit_cents, commission_cents, amount_cents, currency) VALUES (?, ?, ?, 'creating', ?, ?, ?, 'EUR')")
            ->execute([$userId, $this->provider(), $idempotencyKey, $creditCents, $feeCents, $amountCents]);
        $purchaseId = (int) $this->pdo->lastInsertId();

        $metadata = ['surpricase_credit_purchase_id' => (string) $purchaseId, 'surpricase_user_id' => (string) $userId];
        try {
            $session = $this->client()->checkout->sessions->create([
                'mode' => 'payment',
                'locale' => 'fr',
                'customer_email' => (string) $email,
                'client_reference_id' => 'ai-credit-'.$purchaseId,
                'line_items' => [[
                    'quantity' => 1,
                    'price_data' => [
                        'currency' => 'eur',
                        'unit_amount' => $amountCents,
                        'product_data' => ['name' => 'Recharge de crédits IA SurpriCase ('.number_format($creditCents / 100, 2, ',', ' ').' € de crédits + commission)'],
                    ],
                ]],
                'success_url' => rtrim($baseUrl, '/').'/credits-ia/retour?session_id={CHECKOUT_SESSION_ID}',
                'cancel_url' => rtrim($baseUrl, '/').'/credits-ia/retour?annule=1&purchase_id='.$purchaseId,
                'payment_intent_data' => ['metadata' => $metadata],
                'metadata' => $metadata,
            ], ['idempotency_key' => $idempotencyKey]);
            $this->pdo->prepare("UPDATE ai_credit_purchases SET provider_checkout_id = ?, status = 'checkout_open' WHERE id = ?")
                ->execute([(string) $session->id, $purchaseId]);
            return (string) $session->url;
        } catch (\Throwable $exception) {
            $this->pdo->prepare("UPDATE ai_credit_purchases SET status = 'failed', failure_code = 'checkout_creation_failed' WHERE id = ?")
                ->execute([$purchaseId]);
            throw new \RuntimeException('Stripe n’a pas pu préparer la recharge. Vérifiez la configuration et réessayez.', 0, $exception);
        }
    }

    /** Confirms a test Checkout server-to-server; a return URL alone never credits an account. */
    public function confirmAiCreditCheckoutReturn(int $userId, string $sessionId): ?string
    {
        if (!$this->configured() || !str_starts_with($sessionId, 'cs_test_')) return null;
        $query = $this->pdo->prepare('SELECT * FROM ai_credit_purchases WHERE user_id = ? AND provider = ? AND provider_checkout_id = ? LIMIT 1');
        $query->execute([$userId, $this->provider(), $sessionId]);
        $purchase = $query->fetch();
        if (!$purchase) return null;
        $session = $this->client()->checkout->sessions->retrieve($sessionId);
        $this->assertAiCreditSession($purchase, $session);
        if (in_array((string) ($session->payment_status ?? ''), ['paid', 'no_payment_required'], true)) {
            $this->completeAiCreditPurchase($purchase, $session);
            return 'paid';
        }
        $statusQuery = $this->pdo->prepare('SELECT status FROM ai_credit_purchases WHERE id = ?');
        $statusQuery->execute([(int) $purchase['id']]);
        $currentStatus = (string) $statusQuery->fetchColumn();
        if ($currentStatus === 'failed') return 'failed';
        if ((string) ($session->status ?? '') === 'expired') {
            $this->pdo->prepare("UPDATE ai_credit_purchases SET status = 'expired' WHERE id = ? AND status <> 'succeeded'")->execute([(int) $purchase['id']]);
            return 'expired';
        }
        return 'pending';
    }

    /** Confirms a Checkout return server-to-server; the browser query string alone never marks an order paid. */
    public function confirmCheckoutReturn(int $orderId, int $userId, string $sessionId, string $baseUrl): ?string
    {
        if (!$this->configured() || !str_starts_with($sessionId, 'cs_test_')) return null;
        $query = $this->pdo->prepare('SELECT p.*, o.order_reference, o.user_id, o.total_cents, o.currency AS order_currency FROM payments p JOIN orders o ON o.id = p.order_id WHERE p.order_id = ? AND o.user_id = ? AND p.provider = ? AND p.provider_checkout_id = ? LIMIT 1');
        $query->execute([$orderId, $userId, $this->provider(), $sessionId]);
        $payment = $query->fetch();
        if (!$payment) return null;

        $session = $this->client()->checkout->sessions->retrieve($sessionId);
        $metadata = $session->metadata ?? null;
        if ((bool) $session->livemode || (int) ($metadata->surpricase_payment_id ?? 0) !== (int) $payment['id']
            || (int) ($metadata->surpricase_order_id ?? 0) !== $orderId
            || (string) ($session->client_reference_id ?? '') !== (string) $payment['order_reference']
            || (int) ($session->amount_total ?? -1) !== (int) $payment['amount_cents']
            || strtolower((string) ($session->currency ?? '')) !== strtolower((string) $payment['currency'])) {
            throw new \UnexpectedValueException('Stripe Checkout session does not match this order.');
        }

        if ((string) ($session->payment_status ?? '') === 'paid') {
            $this->pdo->beginTransaction();
            try {
                $this->markPaymentSucceeded((int) $payment['id'], (int) $payment['order_id'], $session);
                $this->pdo->commit();
            } catch (\Throwable $exception) {
                if ($this->pdo->inTransaction()) $this->pdo->rollBack();
                throw $exception;
            }
            $this->notifyPaymentOutcome((int) $payment['id'], 'succeeded', $baseUrl);
            return 'paid';
        }
        if ((string) ($session->status ?? '') === 'expired') {
            return 'expired';
        }
        return 'pending';
    }

    /** Validates Stripe's signature, deduplicates events, updates state and sends one outcome email. */
    public function handleWebhook(string $payload, string $signature, string $baseUrl, ?Request $request = null): void
    {
        $secret = $this->setting('STRIPE_WEBHOOK_SECRET');
        if ($secret === '') throw new \RuntimeException('Stripe webhook secret is not configured.');
        $event = Webhook::constructEvent($payload, $signature, $secret);
        if ((bool) $event->livemode !== ($this->mode() === 'live')) {
            throw new \UnexpectedValueException('Stripe webhook mode does not match the configured payment mode.');
        }
        if ($request !== null) {
            $object = $event->data->object;
            $metadata = $object->metadata ?? null;
            $paymentId = (int) ($metadata->surpricase_payment_id ?? 0);
            $orderId = (int) ($metadata->surpricase_order_id ?? 0);
            $accountQuery = null;
            $creditPurchaseId = (int) ($metadata->surpricase_credit_purchase_id ?? 0);
            if ($creditPurchaseId > 0) {
                $accountQuery = $this->pdo->prepare('SELECT user_id FROM ai_credit_purchases WHERE id = ? LIMIT 1');
                $accountQuery->execute([$creditPurchaseId]);
            } elseif ($paymentId > 0 && $orderId > 0) {
                $accountQuery = $this->pdo->prepare('SELECT u.id FROM payments p JOIN orders o ON o.id = p.order_id JOIN users u ON u.id = o.user_id WHERE p.id = ? AND p.order_id = ? LIMIT 1');
                $accountQuery->execute([$paymentId, $orderId]);
            } else {
                $checkoutId = (string) ($object->id ?? '');
                if ($checkoutId !== '' && preg_match('/^cs_(?:test|live)_/', $checkoutId)) {
                    $accountQuery = $this->pdo->prepare('SELECT u.id FROM payments p JOIN orders o ON o.id = p.order_id JOIN users u ON u.id = o.user_id WHERE p.provider_checkout_id = ? LIMIT 1');
                    $accountQuery->execute([$checkoutId]);
                }
            }
            if ($accountQuery && ($accountId = $accountQuery->fetchColumn())) {
                $request->attributes->set('_surpricase_verified_error_user_id', (int) $accountId);
            }
        }
        $eventId = (string) $event->id;
        $eventType = (string) $event->type;
        $object = $event->data->object;
        $provider = $this->provider();
        $sessionEvents = ['checkout.session.completed', 'checkout.session.async_payment_succeeded', 'checkout.session.async_payment_failed', 'checkout.session.expired'];
        $intentFailure = $eventType === 'payment_intent.payment_failed';
        if (!in_array($eventType, $sessionEvents, true) && !$intentFailure) return;

        $metadata = $object->metadata ?? null;
        if ((int) ($metadata->surpricase_credit_purchase_id ?? 0) > 0) {
            $this->handleAiCreditWebhook($provider, $eventId, $eventType, $object, $metadata, $intentFailure);
            return;
        }

        $paymentId = 0;
        $payment = false;
        if ($intentFailure) {
            $paymentId = (int) ($metadata->surpricase_payment_id ?? 0);
            if ($paymentId > 0) {
                $paymentQuery = $this->pdo->prepare('SELECT p.*, o.order_reference FROM payments p JOIN orders o ON o.id = p.order_id WHERE p.id = ? AND p.provider = ?');
                $paymentQuery->execute([$paymentId, $provider]);
                $payment = $paymentQuery->fetch();
            }
        } else {
            $paymentQuery = $this->pdo->prepare('SELECT p.*, o.order_reference FROM payments p JOIN orders o ON o.id = p.order_id WHERE p.provider = ? AND p.provider_checkout_id = ?');
            $paymentQuery->execute([$provider, (string) ($object->id ?? '')]);
            $payment = $paymentQuery->fetch();
            $paymentId = $payment ? (int) $payment['id'] : 0;
        }

        $outcome = null;
        $this->pdo->beginTransaction();
        try {
            $check = $this->pdo->prepare('SELECT id FROM payment_events WHERE provider = ? AND provider_event_id = ?');
            $check->execute([$provider, $eventId]);
            if ($check->fetchColumn()) {
                $this->pdo->commit();
                return;
            }
            $this->pdo->prepare("INSERT INTO payment_events (payment_id, provider, provider_event_id, event_type, processing_status) VALUES (?, ?, ?, ?, 'received')")
                ->execute([$paymentId > 0 ? $paymentId : null, $provider, $eventId, $eventType]);
            $eventRowId = (int) $this->pdo->lastInsertId();

            if (!$payment || $payment['status'] === 'test_reset') {
                $this->pdo->prepare("UPDATE payment_events SET processing_status = 'ignored', error_message = ?, processed_at = CURRENT_TIMESTAMP WHERE id = ?")
                    ->execute([$payment && $payment['status'] === 'test_reset' ? 'Test payment was reset by the beta program' : null, $eventRowId]);
                $this->pdo->commit();
                return;
            }

            $metadataPaymentId = (int) ($metadata->surpricase_payment_id ?? 0);
            $metadataOrderId = (int) ($metadata->surpricase_order_id ?? 0);
            if ($metadataPaymentId !== $paymentId || $metadataOrderId !== (int) $payment['order_id']) {
                $this->pdo->prepare("UPDATE payment_events SET processing_status = 'failed', error_message = 'Stripe metadata mismatch', processed_at = CURRENT_TIMESTAMP WHERE id = ?")
                    ->execute([$eventRowId]);
                $this->pdo->commit();
                return;
            }

            if ($intentFailure) {
                if ((int) ($object->amount ?? -1) !== (int) $payment['amount_cents']
                    || strtolower((string) ($object->currency ?? '')) !== strtolower((string) $payment['currency'])) {
                    $this->pdo->prepare("UPDATE payment_events SET processing_status = 'failed', error_message = 'PaymentIntent amount or currency mismatch', processed_at = CURRENT_TIMESTAMP WHERE id = ?")
                        ->execute([$eventRowId]);
                    $this->pdo->commit();
                    return;
                }
                if ($payment['status'] !== 'succeeded') {
                    $error = $object->last_payment_error ?? null;
                    // A declined card can be retried inside the same still-open Checkout Session.
                    // Keep the session reusable and only record/notify the failed attempt.
                    $this->pdo->prepare("UPDATE payments SET provider_payment_id = ?, failure_code = ?, failure_message = ? WHERE id = ? AND status <> 'succeeded'")
                        ->execute([(string) ($object->id ?? ''), $error->code ?? 'payment_failed', isset($error->message) ? mb_substr((string) $error->message, 0, 500) : 'Le paiement a été refusé par Stripe.', $paymentId]);
                    $outcome = 'failed';
                }
            } elseif ((int) ($object->amount_total ?? -1) !== (int) $payment['amount_cents']
                || strtolower((string) ($object->currency ?? '')) !== strtolower((string) $payment['currency'])
                || (string) ($object->client_reference_id ?? '') !== (string) $payment['order_reference']) {
                $this->pdo->prepare("UPDATE payment_events SET processing_status = 'failed', error_message = 'Checkout amount, currency or reference mismatch', processed_at = CURRENT_TIMESTAMP WHERE id = ?")
                    ->execute([$eventRowId]);
                $this->pdo->commit();
                return;
            } elseif (in_array($eventType, ['checkout.session.completed', 'checkout.session.async_payment_succeeded'], true)
                && in_array((string) ($object->payment_status ?? ''), ['paid', 'no_payment_required'], true)) {
                $this->markPaymentSucceeded($paymentId, (int) $payment['order_id'], $object);
                $outcome = 'succeeded';
            } elseif ($eventType === 'checkout.session.async_payment_failed' && $payment['status'] !== 'succeeded') {
                $this->pdo->prepare("UPDATE payments SET status = 'failed', failure_code = 'async_payment_failed', failure_message = 'Le paiement différé a échoué.' WHERE id = ? AND status <> 'succeeded'")
                    ->execute([$paymentId]);
                $this->pdo->prepare("UPDATE orders SET payment_status = 'failed' WHERE id = ? AND payment_status <> 'paid'")
                    ->execute([(int) $payment['order_id']]);
                $this->updateAllocatedOrderStatus($paymentId, 'failed');
                $this->promoCodes->finishPayment($paymentId, false);
                $outcome = 'failed';
            } elseif ($eventType === 'checkout.session.expired' && $payment['status'] !== 'succeeded') {
                $this->pdo->prepare("UPDATE payments SET status = 'expired' WHERE id = ? AND status <> 'succeeded'")
                    ->execute([$paymentId]);
                $this->pdo->prepare("UPDATE orders SET payment_status = 'expired' WHERE id = ? AND payment_status <> 'paid'")
                    ->execute([(int) $payment['order_id']]);
                $this->updateAllocatedOrderStatus($paymentId, 'expired');
                $this->promoCodes->finishPayment($paymentId, false);
            }

            $this->pdo->prepare("UPDATE payment_events SET processing_status = 'processed', processed_at = CURRENT_TIMESTAMP WHERE id = ?")
                ->execute([$eventRowId]);
            $this->pdo->commit();
        } catch (\Throwable $exception) {
            if ($this->pdo->inTransaction()) $this->pdo->rollBack();
            throw $exception;
        }

        if ($outcome !== null) $this->notifyPaymentOutcome($paymentId, $outcome, $baseUrl);
    }

    private function markPaymentSucceeded(int $paymentId, int $orderId, object $session): void
    {
        $paymentIntent = $session->payment_intent ?? null;
        $customerDetails = $session->customer_details ?? null;
        $billingAddress = $customerDetails->address ?? null;
        $paymentIntentId = is_string($paymentIntent) ? $paymentIntent : ($paymentIntent->id ?? null);
        $this->pdo->prepare("UPDATE payments SET status = 'succeeded', provider_payment_id = ?, paid_at = COALESCE(paid_at, CURRENT_TIMESTAMP), failure_code = NULL, failure_message = NULL WHERE id = ?")
            ->execute([$paymentIntentId, $paymentId]);
        $this->pdo->prepare("UPDATE orders o JOIN (SELECT order_id FROM payment_order_allocations WHERE payment_id = ? UNION SELECT ?) paid ON paid.order_id = o.id SET o.status = 'paid', o.payment_status = 'paid', o.buyer_phone = COALESCE(?, o.buyer_phone), o.buyer_address_line1 = COALESCE(?, o.buyer_address_line1), o.buyer_address_line2 = COALESCE(?, o.buyer_address_line2), o.buyer_postal_code = COALESCE(?, o.buyer_postal_code), o.buyer_city = COALESCE(?, o.buyer_city), o.buyer_region = COALESCE(?, o.buyer_region), o.buyer_country_code = COALESCE(?, o.buyer_country_code)")
            ->execute([$paymentId, $orderId, $customerDetails->phone ?? null, $billingAddress->line1 ?? null, $billingAddress->line2 ?? null, $billingAddress->postal_code ?? null, $billingAddress->city ?? null, $billingAddress->state ?? null, isset($billingAddress->country) ? strtoupper((string) $billingAddress->country) : null]);
        $this->promoCodes->finishPayment($paymentId, true);
    }

    private function handleAiCreditWebhook(string $provider, string $eventId, string $eventType, object $object, ?object $metadata, bool $intentFailure): void
    {
        $purchaseId = (int) ($metadata->surpricase_credit_purchase_id ?? 0);
        $query = $intentFailure
            ? $this->pdo->prepare('SELECT * FROM ai_credit_purchases WHERE id = ? AND provider = ?')
            : $this->pdo->prepare('SELECT * FROM ai_credit_purchases WHERE provider = ? AND provider_checkout_id = ?');
        $intentFailure ? $query->execute([$purchaseId, $provider]) : $query->execute([$provider, (string) ($object->id ?? '')]);
        $purchase = $query->fetch();

        $this->pdo->beginTransaction();
        try {
            $seen = $this->pdo->prepare('SELECT id FROM payment_events WHERE provider = ? AND provider_event_id = ?');
            $seen->execute([$provider, $eventId]);
            if ($seen->fetchColumn()) { $this->pdo->commit(); return; }
            $this->pdo->prepare("INSERT INTO payment_events (payment_id, provider, provider_event_id, event_type, processing_status) VALUES (NULL, ?, ?, ?, 'received')")
                ->execute([$provider, $eventId, $eventType]);
            $eventRowId = (int) $this->pdo->lastInsertId();

            if (!$purchase || (int) $purchase['id'] !== $purchaseId || (int) ($metadata->surpricase_user_id ?? 0) !== (int) ($purchase['user_id'] ?? 0)) {
                $this->pdo->prepare("UPDATE payment_events SET processing_status = 'ignored', processed_at = CURRENT_TIMESTAMP WHERE id = ?")->execute([$eventRowId]);
                $this->pdo->commit();
                return;
            }
            if ($purchase['status'] === 'test_reset') {
                $this->pdo->prepare("UPDATE payment_events SET processing_status = 'ignored', error_message = 'Beta test purchase was reset', processed_at = CURRENT_TIMESTAMP WHERE id = ?")->execute([$eventRowId]);
                $this->pdo->commit();
                return;
            }

            if (!$intentFailure) $this->assertAiCreditSession($purchase, $object);
            if (in_array($eventType, ['checkout.session.completed', 'checkout.session.async_payment_succeeded'], true) && (string) ($object->payment_status ?? '') === 'paid') {
                $this->completeAiCreditPurchase($purchase, $object);
            } elseif ($eventType === 'checkout.session.async_payment_failed' || $eventType === 'payment_intent.payment_failed') {
                $this->pdo->prepare("UPDATE ai_credit_purchases SET status = 'failed', failure_code = 'payment_failed' WHERE id = ? AND status <> 'succeeded'")->execute([$purchaseId]);
            } elseif ($eventType === 'checkout.session.expired') {
                $this->pdo->prepare("UPDATE ai_credit_purchases SET status = 'expired' WHERE id = ? AND status NOT IN ('succeeded','test_reset')")->execute([$purchaseId]);
            }
            $this->pdo->prepare("UPDATE payment_events SET processing_status = 'processed', processed_at = CURRENT_TIMESTAMP WHERE id = ?")->execute([$eventRowId]);
            $this->pdo->commit();
        } catch (\Throwable $exception) {
            if ($this->pdo->inTransaction()) $this->pdo->rollBack();
            throw $exception;
        }
    }

    private function assertAiCreditSession(array $purchase, object $session): void
    {
        $metadata = $session->metadata ?? null;
        if ((bool) ($session->livemode ?? true)
            || (int) ($metadata->surpricase_credit_purchase_id ?? 0) !== (int) $purchase['id']
            || (int) ($metadata->surpricase_user_id ?? 0) !== (int) $purchase['user_id']
            || (string) ($session->client_reference_id ?? '') !== 'ai-credit-'.(int) $purchase['id']
            || (int) ($session->amount_total ?? -1) !== (int) $purchase['amount_cents']
            || strtolower((string) ($session->currency ?? '')) !== strtolower((string) $purchase['currency'])) {
            throw new \UnexpectedValueException('Stripe Checkout session does not match this AI credit purchase.');
        }
    }

    private function completeAiCreditPurchase(array $purchase, object $session): void
    {
        $this->assertAiCreditSession($purchase, $session);
        $ownsTransaction = !$this->pdo->inTransaction();
        if ($ownsTransaction) $this->pdo->beginTransaction();
        try {
            $lock = $this->pdo->prepare('SELECT status, user_id, credit_cents FROM ai_credit_purchases WHERE id = ? FOR UPDATE');
            $lock->execute([(int) $purchase['id']]);
            $current = $lock->fetch();
            if (!$current || $current['status'] === 'test_reset') { if ($ownsTransaction) $this->pdo->commit(); return; }
            if ($current['status'] !== 'succeeded') {
                $this->pdo->prepare('INSERT IGNORE INTO ai_credit_accounts (user_id) VALUES (?)')->execute([(int) $current['user_id']]);
                $this->pdo->prepare('UPDATE ai_credit_accounts SET balance_cents = balance_cents + ? WHERE user_id = ?')->execute([(int) $current['credit_cents'], (int) $current['user_id']]);
                $details = json_encode(['purchase_id' => (int) $purchase['id'], 'commission_cents' => (int) $purchase['commission_cents']], JSON_UNESCAPED_UNICODE);
                $this->pdo->prepare("INSERT INTO ai_credit_transactions (user_id, amount_cents, event_type, feature, details) VALUES (?, ?, 'purchase', 'credit_purchase', ?)")
                    ->execute([(int) $current['user_id'], (int) $current['credit_cents'], $details]);
                $paymentIntent = $session->payment_intent ?? null;
                $paymentIntentId = is_string($paymentIntent) ? $paymentIntent : ($paymentIntent->id ?? null);
                $this->pdo->prepare("UPDATE ai_credit_purchases SET status = 'succeeded', provider_payment_id = ?, paid_at = COALESCE(paid_at, CURRENT_TIMESTAMP), failure_code = NULL WHERE id = ?")
                    ->execute([$paymentIntentId, (int) $purchase['id']]);
            }
            if ($ownsTransaction) $this->pdo->commit();
        } catch (\Throwable $exception) {
            if ($ownsTransaction && $this->pdo->inTransaction()) $this->pdo->rollBack();
            throw $exception;
        }
    }

    private function notifyPaymentOutcome(int $paymentId, string $outcome, string $baseUrl): void
    {
        $this->pdo->prepare("INSERT IGNORE INTO payment_notifications (payment_id, outcome, status) VALUES (?, ?, 'pending')")
            ->execute([$paymentId, $outcome]);
        $claim = $this->pdo->prepare("SELECT status FROM payment_notifications WHERE payment_id = ? AND outcome = ?");
        $claim->execute([$paymentId, $outcome]);
        $status = (string) $claim->fetchColumn();
        if ($status === 'sent' || $status === 'sending') return;
        $this->pdo->prepare("UPDATE payment_notifications SET status = 'sending', attempts = attempts + 1, error_message = NULL WHERE payment_id = ? AND outcome = ?")
            ->execute([$paymentId, $outcome]);
        $query = $this->pdo->prepare('SELECT p.order_id, p.discount_cents, p.promotion_code, p.provider, o.* FROM payments p JOIN orders o ON o.id = p.order_id WHERE p.id = ?');
        $query->execute([$paymentId]);
        $order = $query->fetch();
        if (!$order) return;
        $allocated = $this->pdo->prepare('SELECT order_id FROM payment_order_allocations WHERE payment_id = ?');
        $allocated->execute([$paymentId]);
        $orderIds = array_map('intval', $allocated->fetchAll(PDO::FETCH_COLUMN));
        if (!$orderIds) $orderIds = [(int) $order['order_id']];
        $marks = implode(',', array_fill(0, count($orderIds), '?'));
        $lines = $this->pdo->prepare("SELECT description, SUM(quantity) AS quantity, SUM(total_cents) AS total_cents FROM order_items WHERE order_id IN ($marks) GROUP BY description ORDER BY MIN(id)");
        $lines->execute($orderIds);
        $amount = $this->pdo->prepare('SELECT amount_cents FROM payments WHERE id = ?');
        $amount->execute([$paymentId]);
        $order['total_cents'] = (int) $amount->fetchColumn();
        try {
            $path = $outcome === 'succeeded' ? '/tableau-de-bord' : '/commandes/'.(int) $order['order_id'].'/paiement';
            $this->mailer->sendPaymentStatus((string) $order['buyer_email'], $order, $lines->fetchAll(), $outcome === 'succeeded', $order['provider'] === 'stripe_test', rtrim($baseUrl, '/').$path, $order['provider'] === 'promo_free');
            $this->pdo->prepare("UPDATE payment_notifications SET status = 'sent', sent_at = CURRENT_TIMESTAMP, error_message = NULL WHERE payment_id = ? AND outcome = ?")
                ->execute([$paymentId, $outcome]);
        } catch (\Throwable $exception) {
            error_log('Payment outcome email failed: '.$exception->getMessage());
            $this->pdo->prepare("UPDATE payment_notifications SET status = 'failed', error_message = ? WHERE payment_id = ? AND outcome = ?")
                ->execute([mb_substr($exception->getMessage(), 0, 500), $paymentId, $outcome]);
        }
    }

    private function updateAllocatedOrderStatus(int $paymentId, string $status): void
    {
        if (!in_array($status, ['failed', 'expired'], true)) return;
        $statement = $this->pdo->prepare("UPDATE orders o JOIN payment_order_allocations a ON a.order_id = o.id SET o.payment_status = ? WHERE a.payment_id = ? AND o.payment_status <> 'paid'");
        $statement->execute([$status, $paymentId]);
    }

    private function client(): StripeClient
    {
        return new StripeClient($this->setting('STRIPE_SECRET_KEY'));
    }

    private function provider(): string
    {
        return $this->mode() === 'test' ? 'stripe_test' : 'stripe';
    }

    private function setting(string $name): string
    {
        return trim((string) ($_SERVER[$name] ?? $_ENV[$name] ?? getenv($name) ?: ''));
    }
}
