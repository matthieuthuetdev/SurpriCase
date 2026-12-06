<?php

namespace App\Service;

use PDO;
use Stripe\StripeClient;
use Stripe\Webhook;

final class StripePaymentService
{
    private PDO $pdo;

    public function __construct(Database $database)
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
                    'billing_address_collection' => 'required',
                    'success_url' => rtrim($baseUrl, '/').'/commandes/'.$orderId.'/retour?session_id={CHECKOUT_SESSION_ID}',
                    'cancel_url' => rtrim($baseUrl, '/').'/commandes/'.$orderId.'/paiement?annule=1',
                    'metadata' => [
                        'surpricase_order_id' => (string) $orderId,
                        'surpricase_order_reference' => (string) $order['order_reference'],
                        'surpricase_payment_id' => (string) $paymentId,
                    ],
                ], ['idempotency_key' => $idempotencyKey]);
            } catch (\Throwable $exception) {
                $this->pdo->prepare("UPDATE payments SET status = 'failed', failure_code = 'checkout_creation_failed', failure_message = ? WHERE id = ?")
                    ->execute([mb_substr($exception->getMessage(), 0, 500), $paymentId]);
                throw new \RuntimeException('Stripe n’a pas pu préparer le paiement. Vérifiez la configuration du compte et réessayez.');
            }

            $this->pdo->prepare("UPDATE payments SET provider_checkout_id = ?, status = 'checkout_open' WHERE id = ?")
                ->execute([(string) $session->id, $paymentId]);
            return (string) $session->url;
        } catch (\Throwable $exception) {
            if ($this->pdo->inTransaction()) $this->pdo->rollBack();
            throw $exception;
        }
    }

    /** Validates Stripe's signature, deduplicates events, and updates the local payment state. */
    public function handleWebhook(string $payload, string $signature): void
    {
        $secret = $this->setting('STRIPE_WEBHOOK_SECRET');
        if ($secret === '') throw new \RuntimeException('Stripe webhook secret is not configured.');
        $event = Webhook::constructEvent($payload, $signature, $secret);
        $expectedLiveMode = $this->mode() === 'live';
        if ((bool) $event->livemode !== $expectedLiveMode) {
            throw new \UnexpectedValueException('Stripe webhook mode does not match the configured payment mode.');
        }
        $eventId = (string) $event->id;
        $eventType = (string) $event->type;
        $session = $event->data->object;
        $sessionId = (string) ($session->id ?? '');
        $provider = $this->provider();

        $this->pdo->beginTransaction();
        try {
            $check = $this->pdo->prepare('SELECT id FROM payment_events WHERE provider = ? AND provider_event_id = ?');
            $check->execute([$provider, $eventId]);
            if ($check->fetchColumn()) {
                $this->pdo->commit();
                return;
            }

            $paymentQuery = $this->pdo->prepare('SELECT p.*, o.order_reference FROM payments p JOIN orders o ON o.id = p.order_id WHERE p.provider = ? AND p.provider_checkout_id = ? FOR UPDATE');
            $paymentQuery->execute([$provider, $sessionId]);
            $payment = $paymentQuery->fetch();
            $paymentId = $payment ? (int) $payment['id'] : null;
            $this->pdo->prepare("INSERT INTO payment_events (payment_id, provider, provider_event_id, event_type, processing_status) VALUES (?, ?, ?, ?, 'received')")
                ->execute([$paymentId, $provider, $eventId, $eventType]);
            $eventRowId = (int) $this->pdo->lastInsertId();

            if (!$payment || !in_array($eventType, [
                'checkout.session.completed',
                'checkout.session.async_payment_succeeded',
                'checkout.session.async_payment_failed',
                'checkout.session.expired',
            ], true)) {
                $this->pdo->prepare("UPDATE payment_events SET processing_status = 'ignored', processed_at = CURRENT_TIMESTAMP WHERE id = ?")
                    ->execute([$eventRowId]);
                $this->pdo->commit();
                return;
            }

            $metadata = $session->metadata ?? null;
            $metadataPaymentId = (int) ($metadata->surpricase_payment_id ?? 0);
            $metadataOrderId = (int) ($metadata->surpricase_order_id ?? 0);
            $amountMatches = (int) ($session->amount_total ?? -1) === (int) $payment['amount_cents'];
            $currencyMatches = strtolower((string) ($session->currency ?? '')) === strtolower((string) $payment['currency']);
            $referenceMatches = (string) ($session->client_reference_id ?? '') === (string) $payment['order_reference'];
            if ($metadataPaymentId !== $paymentId || $metadataOrderId !== (int) $payment['order_id'] || !$amountMatches || !$currencyMatches || !$referenceMatches) {
                $this->pdo->prepare("UPDATE payment_events SET processing_status = 'failed', error_message = 'Checkout metadata or amount mismatch', processed_at = CURRENT_TIMESTAMP WHERE id = ?")
                    ->execute([$eventRowId]);
                $this->pdo->commit();
                return;
            }

            if (in_array($eventType, ['checkout.session.completed', 'checkout.session.async_payment_succeeded'], true)
                && (string) ($session->payment_status ?? '') === 'paid') {
                $paymentIntent = $session->payment_intent ?? null;
                $customerDetails = $session->customer_details ?? null;
                $billingAddress = $customerDetails->address ?? null;
                $this->pdo->prepare("UPDATE payments SET status = 'succeeded', provider_payment_id = ?, paid_at = COALESCE(paid_at, CURRENT_TIMESTAMP), failure_code = NULL, failure_message = NULL WHERE id = ?")
                    ->execute([is_string($paymentIntent) ? $paymentIntent : null, $paymentId]);
                $this->pdo->prepare("UPDATE orders SET status = 'paid', payment_status = 'paid', buyer_phone = COALESCE(?, buyer_phone), buyer_address_line1 = COALESCE(?, buyer_address_line1), buyer_address_line2 = COALESCE(?, buyer_address_line2), buyer_postal_code = COALESCE(?, buyer_postal_code), buyer_city = COALESCE(?, buyer_city), buyer_region = COALESCE(?, buyer_region), buyer_country_code = COALESCE(?, buyer_country_code) WHERE id = ? AND payment_status <> 'paid'")
                    ->execute([
                        $customerDetails->phone ?? null,
                        $billingAddress->line1 ?? null,
                        $billingAddress->line2 ?? null,
                        $billingAddress->postal_code ?? null,
                        $billingAddress->city ?? null,
                        $billingAddress->state ?? null,
                        isset($billingAddress->country) ? strtoupper((string) $billingAddress->country) : null,
                        (int) $payment['order_id'],
                    ]);
            } elseif ($eventType === 'checkout.session.async_payment_failed') {
                $this->pdo->prepare("UPDATE payments SET status = 'failed', failure_code = 'async_payment_failed' WHERE id = ? AND status <> 'succeeded'")
                    ->execute([$paymentId]);
                $this->pdo->prepare("UPDATE orders SET payment_status = 'failed' WHERE id = ? AND payment_status <> 'paid'")
                    ->execute([(int) $payment['order_id']]);
            } elseif ($eventType === 'checkout.session.expired') {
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
