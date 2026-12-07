<?php

namespace App\Service;

use PDO;
use Stripe\StripeClient;
use Stripe\Webhook;

final class StripePaymentService
{
    private PDO $pdo;

    public function __construct(Database $database, private Mailer $mailer)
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

        $mode = $this->setting('PAYMENT_MODE') ?: 'test';
        $secret = $this->setting('STRIPE_SECRET_KEY');
        $webhookSecret = $this->setting('STRIPE_WEBHOOK_SECRET');
        // This release intentionally supports test keys only. Live charges stay blocked
        // until tax and invoice settings have been reviewed and the live flow is enabled.
        if ($mode !== 'test' || $secret === '' || $webhookSecret === '' || !str_starts_with($secret, 'sk_test_')) return false;

        return true;
    }

    /** Expires any still-open Checkout Session before an unpaid calendar is removed. */
    public function expireOpenCheckoutSessions(int $orderId, int $userId): void
    {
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

    /** Creates or reuses an open Checkout Session for an owned order. */
    public function checkout(int $orderId, int $userId, array $items, string $baseUrl): string
    {
        if (!$this->configured()) {
            throw new \RuntimeException('Le paiement Stripe est désactivé ou sa configuration est incomplète.');
        }

        $this->pdo->beginTransaction();
        try {
            $provider = $this->provider();
            $query = $this->pdo->prepare("SELECT * FROM orders WHERE id = ? AND user_id = ? AND payment_status <> 'paid' AND status NOT IN ('cancelled', 'refunded') FOR UPDATE");
            $query->execute([$orderId, $userId]);
            $order = $query->fetch();
            if (!$order) throw new \RuntimeException('Cette commande ne peut pas être payée.');

            $query = $this->pdo->prepare("SELECT * FROM payments WHERE order_id = ? AND provider = ? AND status IN ('creating', 'checkout_open') ORDER BY id DESC LIMIT 1 FOR UPDATE");
            $query->execute([$orderId, $provider]);
            $existing = $query->fetch();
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
                $this->pdo->prepare("INSERT INTO payments (order_id, provider, idempotency_key, status, amount_cents, currency) VALUES (?, ?, ?, 'creating', ?, 'EUR')")
                    ->execute([$orderId, $provider, $idempotencyKey, (int) $order['total_cents']]);
                $paymentId = (int) $this->pdo->lastInsertId();
                $this->pdo->prepare("UPDATE orders SET payment_status = 'pending' WHERE id = ? AND user_id = ?")
                    ->execute([$orderId, $userId]);
                $this->pdo->commit();
            } catch (\Throwable $exception) {
                if ($this->pdo->inTransaction()) $this->pdo->rollBack();
                throw $exception;
            }

            $lineItems = [];
            foreach ($items as $item) {
                $lineItems[] = [
                    'quantity' => (int) $item['quantity'],
                    'price_data' => [
                        'currency' => 'eur',
                        'unit_amount' => (int) $item['unit_price_cents'],
                        'product_data' => ['name' => (string) $item['description']],
                    ],
                ];
            }

            try {
                $session = $stripe->checkout->sessions->create([
                    'mode' => 'payment',
                    'locale' => 'fr',
                    'customer_email' => (string) $order['buyer_email'],
                    'client_reference_id' => (string) $order['order_reference'],
                    'line_items' => $lineItems,
                    'billing_address_collection' => 'auto',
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
                ], ['idempotency_key' => $idempotencyKey]);
            } catch (\Throwable $exception) {
                $this->pdo->prepare("UPDATE payments SET status = 'failed', failure_code = 'checkout_creation_failed', failure_message = ? WHERE id = ?")
                    ->execute([mb_substr($exception->getMessage(), 0, 500), $paymentId]);
                throw new \RuntimeException('Stripe n’a pas pu préparer le paiement. Vérifiez la configuration du compte et réessayez.', 0, $exception);
            }

            $this->pdo->prepare("UPDATE payments SET provider_checkout_id = ?, status = 'checkout_open' WHERE id = ?")
                ->execute([(string) $session->id, $paymentId]);
            return (string) $session->url;
        } catch (\Throwable $exception) {
            if ($this->pdo->inTransaction()) $this->pdo->rollBack();
            throw $exception;
        }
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
    public function handleWebhook(string $payload, string $signature, string $baseUrl): void
    {
        $secret = $this->setting('STRIPE_WEBHOOK_SECRET');
        if ($secret === '') throw new \RuntimeException('Stripe webhook secret is not configured.');
        $event = Webhook::constructEvent($payload, $signature, $secret);
        if ((bool) $event->livemode !== ($this->mode() === 'live')) {
            throw new \UnexpectedValueException('Stripe webhook mode does not match the configured payment mode.');
        }
        $eventId = (string) $event->id;
        $eventType = (string) $event->type;
        $object = $event->data->object;
        $provider = $this->provider();
        $sessionEvents = ['checkout.session.completed', 'checkout.session.async_payment_succeeded', 'checkout.session.async_payment_failed', 'checkout.session.expired'];
        $intentFailure = $eventType === 'payment_intent.payment_failed';
        if (!in_array($eventType, $sessionEvents, true) && !$intentFailure) return;

        $paymentId = 0;
        $payment = false;
        $metadata = $object->metadata ?? null;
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
                && (string) ($object->payment_status ?? '') === 'paid') {
                $this->markPaymentSucceeded($paymentId, (int) $payment['order_id'], $object);
                $outcome = 'succeeded';
            } elseif ($eventType === 'checkout.session.async_payment_failed' && $payment['status'] !== 'succeeded') {
                $this->pdo->prepare("UPDATE payments SET status = 'failed', failure_code = 'async_payment_failed', failure_message = 'Le paiement différé a échoué.' WHERE id = ? AND status <> 'succeeded'")
                    ->execute([$paymentId]);
                $this->pdo->prepare("UPDATE orders SET payment_status = 'failed' WHERE id = ? AND payment_status <> 'paid'")
                    ->execute([(int) $payment['order_id']]);
                $outcome = 'failed';
            } elseif ($eventType === 'checkout.session.expired' && $payment['status'] !== 'succeeded') {
                $this->pdo->prepare("UPDATE payments SET status = 'expired' WHERE id = ? AND status <> 'succeeded'")
                    ->execute([$paymentId]);
                $this->pdo->prepare("UPDATE orders SET payment_status = 'expired' WHERE id = ? AND payment_status <> 'paid'")
                    ->execute([(int) $payment['order_id']]);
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
        $this->pdo->prepare("UPDATE orders SET status = 'paid', payment_status = 'paid', buyer_phone = COALESCE(?, buyer_phone), buyer_address_line1 = COALESCE(?, buyer_address_line1), buyer_address_line2 = COALESCE(?, buyer_address_line2), buyer_postal_code = COALESCE(?, buyer_postal_code), buyer_city = COALESCE(?, buyer_city), buyer_region = COALESCE(?, buyer_region), buyer_country_code = COALESCE(?, buyer_country_code) WHERE id = ?")
            ->execute([$customerDetails->phone ?? null, $billingAddress->line1 ?? null, $billingAddress->line2 ?? null, $billingAddress->postal_code ?? null, $billingAddress->city ?? null, $billingAddress->state ?? null, isset($billingAddress->country) ? strtoupper((string) $billingAddress->country) : null, $orderId]);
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
        $query = $this->pdo->prepare('SELECT p.order_id, o.* FROM payments p JOIN orders o ON o.id = p.order_id WHERE p.id = ?');
        $query->execute([$paymentId]);
        $order = $query->fetch();
        if (!$order) return;
        $lines = $this->pdo->prepare('SELECT description, quantity, total_cents FROM order_items WHERE order_id = ? ORDER BY id');
        $lines->execute([(int) $order['order_id']]);
        try {
            $path = $outcome === 'succeeded' ? '/tableau-de-bord' : '/commandes/'.(int) $order['order_id'].'/paiement';
            $this->mailer->sendPaymentStatus((string) $order['buyer_email'], $order, $lines->fetchAll(), $outcome === 'succeeded', $this->mode() === 'test', rtrim($baseUrl, '/').$path);
            $this->pdo->prepare("UPDATE payment_notifications SET status = 'sent', sent_at = CURRENT_TIMESTAMP, error_message = NULL WHERE payment_id = ? AND outcome = ?")
                ->execute([$paymentId, $outcome]);
        } catch (\Throwable $exception) {
            error_log('Payment outcome email failed: '.$exception->getMessage());
            $this->pdo->prepare("UPDATE payment_notifications SET status = 'failed', error_message = ? WHERE payment_id = ? AND outcome = ?")
                ->execute([mb_substr($exception->getMessage(), 0, 500), $paymentId, $outcome]);
        }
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
