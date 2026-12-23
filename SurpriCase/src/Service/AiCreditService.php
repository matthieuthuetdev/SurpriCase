<?php

namespace App\Service;

use PDO;

final class AiCreditService
{
    public function __construct(private Database $database) {}

    public function balance(int $userId): int
    {
        $pdo = $this->database->pdo();
        $pdo->prepare('INSERT IGNORE INTO ai_credit_accounts (user_id) VALUES (?)')->execute([$userId]);
        $statement = $pdo->prepare('SELECT balance_cents FROM ai_credit_accounts WHERE user_id = ?');
        $statement->execute([$userId]);
        return (int) $statement->fetchColumn();
    }

    /** Grant €5 once for every Pro calendar, including calendars whose order is unpaid. */
    public function syncProCalendarGrants(int $userId): int
    {
        $pdo = $this->database->pdo();
        $statement = $pdo->prepare("SELECT 1 FROM calendars WHERE user_id = ? AND plan = 'pro' LIMIT 1");
        $statement->execute([$userId]);
        if (!$statement->fetchColumn()) return $this->balance($userId);

        $pdo->beginTransaction();
        try {
            $pdo->prepare('INSERT IGNORE INTO ai_credit_accounts (user_id) VALUES (?)')->execute([$userId]);
            $pdo->prepare('SELECT balance_cents FROM ai_credit_accounts WHERE user_id = ? FOR UPDATE')->execute([$userId]);
            $calendars = $pdo->prepare("SELECT id FROM calendars WHERE user_id = ? AND plan = 'pro'");
            $calendars->execute([$userId]);
            $grant = $pdo->prepare("SELECT id FROM ai_credit_transactions WHERE user_id = ? AND calendar_id = ? AND event_type = 'grant' AND feature = 'pro_calendar' LIMIT 1");
            $credit = $pdo->prepare('UPDATE ai_credit_accounts SET balance_cents = balance_cents + 500, initial_grant_at = COALESCE(initial_grant_at, CURRENT_TIMESTAMP) WHERE user_id = ?');
            $ledger = $pdo->prepare("INSERT INTO ai_credit_transactions (user_id, calendar_id, amount_cents, event_type, feature, details) VALUES (?, ?, 500, 'grant', 'pro_calendar', JSON_OBJECT('reason', '€5 Pro calendar credit'))");
            foreach ($calendars->fetchAll(PDO::FETCH_COLUMN) as $calendarId) {
                $grant->execute([$userId, $calendarId]);
                if ($grant->fetchColumn() === false) {
                    $credit->execute([$userId]);
                    $ledger->execute([$userId, $calendarId]);
                }
            }
            $pdo->commit();
        } catch (\Throwable $exception) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            throw $exception;
        }
        return $this->balance($userId);
    }

    /** Reserve a known credit amount before spending on an API request. */
    public function reserve(int $userId, int $cents, string $feature, ?int $calendarId = null): bool
    {
        $pdo = $this->database->pdo();
        $pdo->beginTransaction();
        try {
            $pdo->prepare('INSERT IGNORE INTO ai_credit_accounts (user_id) VALUES (?)')->execute([$userId]);
            if ($calendarId !== null && $this->hasUsageReservation($userId, $calendarId, $feature)) {
                $pdo->commit();
                return true;
            }

            $update = $pdo->prepare('UPDATE ai_credit_accounts SET balance_cents = balance_cents - ? WHERE user_id = ? AND balance_cents >= ?');
            $update->execute([$cents, $userId, $cents]);
            if ($update->rowCount() !== 1) { $pdo->rollBack(); return false; }
            $pdo->prepare("INSERT INTO ai_credit_transactions (user_id, calendar_id, amount_cents, event_type, feature) VALUES (?, ?, ?, 'usage', ?)")->execute([$userId, $calendarId, -$cents, $feature]);
            $pdo->commit();
            return true;
        } catch (\Throwable $exception) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            if ($calendarId !== null && $this->isDuplicateKeyViolation($exception) && $this->hasUsageReservation($userId, $calendarId, $feature)) {
                return true;
            }
            throw $exception;
        }
    }

    private function hasUsageReservation(int $userId, int $calendarId, string $feature): bool
    {
        $statement = $this->database->pdo()->prepare("SELECT 1 FROM ai_credit_transactions WHERE user_id = ? AND calendar_id = ? AND event_type = 'usage' AND feature = ? LIMIT 1");
        $statement->execute([$userId, $calendarId, $feature]);
        return $statement->fetchColumn() !== false;
    }

    private function isDuplicateKeyViolation(\Throwable $exception): bool
    {
        if (!$exception instanceof \PDOException) return false;
        $driverCode = (int) ($exception->errorInfo[1] ?? 0);
        return $exception->getCode() === '23000' && in_array($driverCode, [19, 1062], true);
    }

    public function refund(int $userId, int $cents, string $feature, ?int $calendarId = null): void
    {
        $pdo = $this->database->pdo();
        $pdo->beginTransaction();
        try {
            $pdo->prepare('UPDATE ai_credit_accounts SET balance_cents = balance_cents + ? WHERE user_id = ?')->execute([$cents, $userId]);
            $pdo->prepare("INSERT INTO ai_credit_transactions (user_id, calendar_id, amount_cents, event_type, feature) VALUES (?, ?, ?, 'refund', ?)")->execute([$userId, $calendarId, $cents, $feature]);
            $pdo->commit();
        } catch (\Throwable $exception) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            throw $exception;
        }
    }

    public function logUsage(int $userId, string $feature, array $result, ?int $calendarId = null): void
    {
        $usage = $result['usage'] ?? [];
        $input = (int) ($usage['input_tokens'] ?? $usage['prompt_tokens'] ?? 0);
        $output = (int) ($usage['output_tokens'] ?? $usage['completion_tokens'] ?? 0);
        $model = (string) ($result['model'] ?? '');
        $costMicros = null;
        if (str_starts_with($model, 'gpt-6-luna')) {
            $costMicros = (int) round($input * 0.10 + $output * 0.50);
        } elseif (str_starts_with($model, 'gpt-image-2.6-')) {
            $inputDetails = $usage['input_tokens_details'] ?? [];
            $textTokens = (int) ($inputDetails['text_tokens'] ?? 0);
            $imageTokens = (int) ($inputDetails['image_tokens'] ?? max(0, $input - $textTokens));
            $costMicros = (int) round($textTokens * 5.00 + $imageTokens * 8.00 + $output * 30.00);
        }
        $details = json_encode(['usage' => $usage], JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
        $this->database->pdo()->prepare("INSERT INTO ai_credit_transactions (user_id, calendar_id, amount_cents, event_type, feature, model, provider_request_id, input_tokens, output_tokens, estimated_cost_usd_micros, details) VALUES (?, ?, 0, 'usage_detail', ?, ?, ?, ?, ?, ?, ?)")
            ->execute([$userId, $calendarId, $feature, $model ?: null, $result['request_id'] ?? null, $input, $output, $costMicros, $details]);
    }
}
