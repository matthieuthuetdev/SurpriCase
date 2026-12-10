<?php

namespace App\Service;

use PDO;

final class PromoCodeService
{
    private PDO $pdo;

    public function __construct(Database $database)
    {
        $this->pdo = $database->pdo();
    }

    /** Validate and reserve a code for a short time when it is single use. */
    public function quote(int $userId, int $orderId, string $code): array
    {
        return $this->quoteOrders($userId, [$orderId], $code);
    }

    /** Validate and reserve a code against one or more unpaid orders belonging to the account. */
    public function quoteOrders(int $userId, array $orderIds, string $code): array
    {
        $code = strtoupper(trim($code));
        if ($code === '' || !preg_match('/^[A-Z0-9_-]{3,60}$/', $code)) {
            throw new \InvalidArgumentException('Saisissez un code promotionnel valide.');
        }
        $orderIds = array_values(array_unique(array_filter(array_map('intval', $orderIds), static fn (int $id): bool => $id > 0)));
        sort($orderIds);
        if (!$orderIds) throw new \InvalidArgumentException('Aucune commande impayée ne peut utiliser ce code.');
        $marks = implode(',', array_fill(0, count($orderIds), '?'));

        $this->pdo->beginTransaction();
        try {
            $orderQuery = $this->pdo->prepare("SELECT id, total_cents FROM orders WHERE id IN ($marks) AND user_id = ? AND payment_status <> 'paid' AND status NOT IN ('cancelled','refunded') ORDER BY id FOR UPDATE");
            $orderQuery->execute([...$orderIds, $userId]);
            $orders = $orderQuery->fetchAll();
            if (count($orders) !== count($orderIds)) throw new \InvalidArgumentException('Une ou plusieurs commandes ne peuvent pas utiliser ce code. Actualisez le récapitulatif.');
            $orderId = (int) $orders[0]['id'];
            $totalCents = array_sum(array_map(static fn (array $order): int => (int) $order['total_cents'], $orders));

            $codeQuery = $this->pdo->prepare('SELECT * FROM promo_codes WHERE code = ? AND is_active = 1 FOR UPDATE');
            $codeQuery->execute([$code]);
            $promo = $codeQuery->fetch();
            if (!$promo) throw new \InvalidArgumentException('Ce code promotionnel est invalide ou désactivé.');

            if ((int) $promo['beta_only'] === 1) {
                $beta = $this->pdo->prepare("SELECT 1 FROM payment_beta_testers WHERE user_id = ? AND status = 'accepted' LIMIT 1");
                $beta->execute([$userId]);
                if (!$beta->fetchColumn()) throw new \InvalidArgumentException('Ce code est réservé aux bêta-testeurs acceptés.');
            }

            $baseCents = $totalCents;
            $discountOrderId = $orderId;
            if ($promo['applies_to'] === 'cheapest_calendar') {
                $cheapest = $this->pdo->prepare("SELECT oi.order_id, oi.unit_price_cents FROM order_items oi WHERE oi.order_id IN ($marks) AND oi.item_type IN ('calendar','calendar_recipient') ORDER BY oi.unit_price_cents, oi.order_id, oi.id LIMIT 1");
                $cheapest->execute($orderIds);
                $cheapestItem = $cheapest->fetch();
                $baseCents = (int) ($cheapestItem['unit_price_cents'] ?? 0);
                $discountOrderId = (int) ($cheapestItem['order_id'] ?? $orderId);
                if ($baseCents < 1) throw new \InvalidArgumentException('Cette commande ne contient aucun calendrier auquel appliquer le code.');
            }
            $discountCents = intdiv($baseCents * (int) $promo['discount_percent'] + 50, 100);
            $discountCents = min($totalCents, max(0, $discountCents));
            if ($discountCents < 1) throw new \InvalidArgumentException('La remise calculée est inférieure à un centime.');

            $this->pdo->prepare("UPDATE promo_code_redemptions SET status = 'released', single_use_lock = NULL, per_user_lock = NULL, payment_id = NULL, reserved_until = NULL WHERE promo_code_id = ? AND status = 'reserved' AND reserved_until < CURRENT_TIMESTAMP")
                ->execute([(int) $promo['id']]);
            $this->pdo->prepare("UPDATE promo_code_redemptions SET status = 'released', single_use_lock = NULL, per_user_lock = NULL, payment_id = NULL, reserved_until = NULL WHERE user_id = ? AND order_id IN ($marks) AND status = 'reserved' AND (promo_code_id <> ? OR reserved_until < CURRENT_TIMESTAMP)")
                ->execute([$userId, ...$orderIds, (int) $promo['id']]);

            $redemptionId = null;
            $singleUse = (int) $promo['single_use'] === 1;
            // A discount limited to one calendar must only be claimable once
            // per account, even for promo codes created before this rule.
            $perAccount = $promo['applies_to'] === 'cheapest_calendar' || (int) $promo['per_account'] === 1;
            $existing = false;
            if ($singleUse) {
                $claim = $this->pdo->prepare('SELECT id, user_id, order_id, status FROM promo_code_redemptions WHERE promo_code_id = ? AND single_use_lock = 1 LIMIT 1 FOR UPDATE');
                $claim->execute([(int) $promo['id']]);
                $existing = $claim->fetch();
            }
            if ($perAccount) {
                $claim = $this->pdo->prepare("SELECT id, user_id, order_id, status FROM promo_code_redemptions WHERE promo_code_id = ? AND user_id = ? AND (per_user_lock = 1 OR status = 'redeemed') LIMIT 1 FOR UPDATE");
                $claim->execute([(int) $promo['id'], $userId]);
                $perAccountExisting = $claim->fetch();
                if ($perAccountExisting) {
                    if ($existing && (int) $existing['id'] !== (int) $perAccountExisting['id']) throw new \RuntimeException('Les réservations de ce code sont incohérentes.');
                    $existing = $perAccountExisting;
                }
            }
            if ($existing) {
                if ((int) $existing['user_id'] !== $userId || (int) $existing['order_id'] !== $discountOrderId || $existing['status'] !== 'reserved') {
                    throw new \InvalidArgumentException($existing['status'] === 'redeemed' && $perAccount ? 'Ce code a déjà été utilisé sur ce compte.' : 'Ce code promotionnel a déjà été utilisé ou est momentanément réservé.');
                }
                $redemptionId = (int) $existing['id'];
                $this->pdo->prepare('UPDATE promo_code_redemptions SET discount_cents = ?, reserved_until = DATE_ADD(CURRENT_TIMESTAMP, INTERVAL 30 MINUTE) WHERE id = ?')
                    ->execute([$discountCents, $redemptionId]);
            } elseif ($singleUse || $perAccount) {
                try {
                    $this->pdo->prepare("INSERT INTO promo_code_redemptions (promo_code_id, user_id, order_id, discount_cents, status, single_use_lock, per_user_lock, reserved_until) VALUES (?, ?, ?, ?, 'reserved', ?, ?, DATE_ADD(CURRENT_TIMESTAMP, INTERVAL 30 MINUTE))")
                        ->execute([(int) $promo['id'], $userId, $discountOrderId, $discountCents, $singleUse ? 1 : null, $perAccount ? 1 : null]);
                } catch (\PDOException $exception) {
                    if ((string) $exception->getCode() === '23000') throw new \InvalidArgumentException('Ce code vient d’être utilisé ou réservé par une autre personne.');
                    throw $exception;
                }
                $redemptionId = (int) $this->pdo->lastInsertId();
            }

            $this->pdo->commit();
            return [
                'id' => (int) $promo['id'],
                'code' => (string) $promo['code'],
                'discount_percent' => (int) $promo['discount_percent'],
                'applies_to' => (string) $promo['applies_to'],
                'discount_cents' => $discountCents,
                'discount_order_id' => $discountOrderId,
                'order_id' => $orderId,
                'order_ids' => $orderIds,
                'total_cents' => $totalCents,
                'redemption_id' => $redemptionId,
                'single_use' => $singleUse,
                'per_account' => $perAccount,
            ];
        } catch (\Throwable $exception) {
            if ($this->pdo->inTransaction()) $this->pdo->rollBack();
            throw $exception;
        }
    }

    public function releaseOrderReservation(int $userId, int $orderId): void
    {
        $this->releaseOrdersReservation($userId, [$orderId]);
    }

    public function releaseOrdersReservation(int $userId, array $orderIds): void
    {
        $orderIds = array_values(array_unique(array_filter(array_map('intval', $orderIds), static fn (int $id): bool => $id > 0)));
        if (!$orderIds) return;
        $marks = implode(',', array_fill(0, count($orderIds), '?'));
        $this->pdo->prepare("UPDATE promo_code_redemptions SET status = 'released', single_use_lock = NULL, per_user_lock = NULL, payment_id = NULL, reserved_until = NULL WHERE user_id = ? AND order_id IN ($marks) AND status = 'reserved'")
            ->execute([$userId, ...$orderIds]);
    }

    public function attachToPayment(array $quote, int $paymentId, int $userId, int $orderId): void
    {
        $redemptionId = isset($quote['redemption_id']) ? (int) $quote['redemption_id'] : null;
        $this->pdo->prepare('UPDATE payments SET promo_code_id = ?, promo_code_redemption_id = ?, promotion_code = ?, discount_cents = ? WHERE id = ?')
            ->execute([(int) $quote['id'], $redemptionId, (string) $quote['code'], (int) $quote['discount_cents'], $paymentId]);
        if ($redemptionId !== null) {
            $claim = $this->pdo->prepare('UPDATE promo_code_redemptions SET payment_id = ?, order_id = ?, reserved_until = DATE_ADD(CURRENT_TIMESTAMP, INTERVAL 48 HOUR) WHERE id = ? AND user_id = ? AND status = \'reserved\'');
            $claim->execute([$paymentId, (int) ($quote['discount_order_id'] ?? $orderId), $redemptionId, $userId]);
            if ($claim->rowCount() !== 1) throw new \RuntimeException('La réservation du code promotionnel a expiré. Appliquez de nouveau le code avant de payer.');
        }
    }

    /** Consume a code only after payment succeeds; release a one-use claim on expiry. */
    public function finishPayment(int $paymentId, bool $succeeded): void
    {
        $query = $this->pdo->prepare('SELECT p.promo_code_id, p.promo_code_redemption_id, p.discount_cents, o.user_id, o.id AS order_id FROM payments p JOIN orders o ON o.id = p.order_id WHERE p.id = ?');
        $query->execute([$paymentId]);
        $payment = $query->fetch();
        if (!$payment || empty($payment['promo_code_id'])) return;

        if ($succeeded) {
            if (!empty($payment['promo_code_redemption_id'])) {
                $this->pdo->prepare("UPDATE promo_code_redemptions SET status = 'redeemed', payment_id = ?, redeemed_at = COALESCE(redeemed_at, CURRENT_TIMESTAMP), reserved_until = NULL WHERE id = ? AND status = 'reserved'")
                    ->execute([$paymentId, (int) $payment['promo_code_redemption_id']]);
            } else {
            $this->pdo->prepare("INSERT INTO promo_code_redemptions (promo_code_id, user_id, order_id, payment_id, discount_cents, status, redeemed_at) VALUES (?, ?, ?, ?, ?, 'redeemed', CURRENT_TIMESTAMP)")
                    ->execute([(int) $payment['promo_code_id'], (int) $payment['user_id'], (int) $payment['order_id'], $paymentId, (int) $payment['discount_cents']]);
            }
            return;
        }

        if (!empty($payment['promo_code_redemption_id'])) {
            $this->pdo->prepare("UPDATE promo_code_redemptions SET status = 'released', single_use_lock = NULL, per_user_lock = NULL, payment_id = NULL, reserved_until = NULL WHERE id = ? AND status = 'reserved'")
                ->execute([(int) $payment['promo_code_redemption_id']]);
        }
    }

    public function adminCreate(array $data, int $adminId): void
    {
        $code = strtoupper(trim((string) ($data['code'] ?? '')));
        $percent = filter_var($data['discount_percent'] ?? null, FILTER_VALIDATE_INT);
        $scope = (string) ($data['applies_to'] ?? '');
        if (!preg_match('/^[A-Z0-9_-]{3,60}$/', $code)) throw new \InvalidArgumentException('Le code doit contenir de 3 à 60 lettres, chiffres, tirets ou tirets bas.');
        if ($percent === false || $percent < 1 || $percent > 100) throw new \InvalidArgumentException('Le pourcentage doit être compris entre 1 et 100. Une remise totale valide la commande sans passer par Stripe.');
        if (!in_array($scope, ['cheapest_calendar', 'order_total'], true)) throw new \InvalidArgumentException('Choisissez une portée de remise valide.');

        // Calendar-scoped codes are always limited to one redemption per account.
        $perAccount = $scope === 'cheapest_calendar' || !empty($data['per_account']);

        try {
            $this->pdo->prepare('INSERT INTO promo_codes (code, discount_percent, applies_to, single_use, per_account, beta_only, created_by_user_id) VALUES (?, ?, ?, ?, ?, ?, ?)')
                ->execute([$code, $percent, $scope, !empty($data['single_use']) ? 1 : 0, $perAccount ? 1 : 0, !empty($data['beta_only']) ? 1 : 0, $adminId]);
        } catch (\PDOException $exception) {
            if ((string) $exception->getCode() === '23000') throw new \InvalidArgumentException('Ce code promotionnel existe déjà.');
            throw $exception;
        }
    }

    public function adminToggle(int $promoId): bool
    {
        $statement = $this->pdo->prepare('UPDATE promo_codes SET is_active = 1 - is_active WHERE id = ?');
        $statement->execute([$promoId]);
        return $statement->rowCount() > 0;
    }

    public function adminList(): array
    {
        return $this->pdo->query("SELECT pc.*, GREATEST(pc.per_account, pc.applies_to = 'cheapest_calendar') AS effective_per_account, (SELECT COUNT(*) FROM promo_code_redemptions r WHERE r.promo_code_id = pc.id AND r.status = 'redeemed') AS redemption_count, (SELECT COUNT(*) FROM promo_code_redemptions r WHERE r.promo_code_id = pc.id AND r.status = 'reserved' AND r.reserved_until > CURRENT_TIMESTAMP) AS reservation_count FROM promo_codes pc ORDER BY pc.created_at DESC, pc.id DESC")->fetchAll();
    }
}
