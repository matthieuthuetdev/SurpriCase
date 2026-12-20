<?php

namespace App\Service;

use PDO;

final class ChestGameService
{
    private PDO $pdo;

    public function __construct(Database $database)
    {
        $this->pdo = $database->pdo();
    }

    public function excludedEmails(): array
    {
        $configured = (string) ($_SERVER['CHEST_EXCLUDED_EMAILS'] ?? $_ENV['CHEST_EXCLUDED_EMAILS'] ?? '');
        $emails = ['mthuet.pro@gmail.com', 'mattmatt.thuet@gmail.com', ...($configured !== '' ? explode(',', $configured) : [])];
        return array_values(array_unique(array_filter(array_map(static fn (string $email): string => mb_strtolower(trim($email)), $emails))));
    }

    public function isExcluded(string $email): bool
    {
        return in_array(mb_strtolower(trim($email)), $this->excludedEmails(), true);
    }

    public function state(?array $user): array
    {
        if ($user) $this->expireAttempt((int) $user['id']);

        $game = $this->pdo->query('SELECT winner_user_id, winner_at, winner_bonus_entries, is_closed FROM chest_game_settings WHERE id = 1')->fetch() ?: [];
        $attempt = null;
        $ticketCount = 0;
        if ($user) {
            $query = $this->pdo->prepare('SELECT attempt_expires_at, failed_attempts, locked_until, solved_at FROM chest_user_attempts WHERE user_id = ?');
            $query->execute([(int) $user['id']]);
            $attempt = $query->fetch() ?: null;
            $tickets = $this->pdo->prepare("SELECT COUNT(*) FROM lottery_tickets WHERE user_id = ? AND source = 'lottery'");
            $tickets->execute([(int) $user['id']]);
            $ticketCount = (int) $tickets->fetchColumn();
        }

        $now = time();
        $expires = !empty($attempt['attempt_expires_at']) ? strtotime((string) $attempt['attempt_expires_at'].' UTC') : false;
        $locked = !empty($attempt['locked_until']) ? strtotime((string) $attempt['locked_until'].' UTC') : false;

        return [
            'isLoggedIn' => $user !== null,
            'excluded' => $user ? $this->isExcluded((string) $user['email']) : false,
            'closed' => !empty($game['is_closed']) || !empty($game['winner_user_id']),
            'attemptSeconds' => $expires ? max(0, $expires - $now) : 0,
            'lockSeconds' => $locked ? max(0, $locked - $now) : 0,
            'failedAttempts' => (int) ($attempt['failed_attempts'] ?? 0),
            'solved' => !empty($attempt['solved_at']),
            'lotteryTickets' => $ticketCount,
            'bonusEntries' => (int) ($game['winner_bonus_entries'] ?? 0),
        ];
    }

    public function begin(int $userId, string $email): array
    {
        $this->pdo->beginTransaction();
        try {
            $gameQuery = $this->pdo->query('SELECT winner_user_id, is_closed FROM chest_game_settings WHERE id = 1 FOR UPDATE');
            $game = $gameQuery->fetch() ?: [];
            $excluded = $this->isExcluded($email);
            if ((!empty($game['is_closed']) || !empty($game['winner_user_id'])) && !$excluded) {
                $this->pdo->commit();
                return ['status' => 'closed'];
            }

            $this->pdo->prepare('INSERT IGNORE INTO chest_user_attempts (user_id) VALUES (?)')->execute([$userId]);
            $query = $this->pdo->prepare('SELECT attempt_expires_at, failed_attempts, locked_until, solved_at FROM chest_user_attempts WHERE user_id = ? FOR UPDATE');
            $query->execute([$userId]);
            $attempt = $query->fetch();
            $now = time();
            $locked = !empty($attempt['locked_until']) ? strtotime((string) $attempt['locked_until'].' UTC') : false;
            if ($locked && $locked > $now) {
                $this->pdo->commit();
                return ['status' => 'locked', 'seconds' => $locked - $now];
            }
            if (!empty($attempt['solved_at'])) {
                $this->pdo->commit();
                return ['status' => $excluded ? 'practice_solved' : 'solved'];
            }
            $expires = !empty($attempt['attempt_expires_at']) ? strtotime((string) $attempt['attempt_expires_at'].' UTC') : false;
            if ($expires && $expires > $now) {
                $this->pdo->commit();
                return ['status' => 'active', 'seconds' => $expires - $now];
            }
            if ($expires && $expires <= $now) {
                $failed = (int) $attempt['failed_attempts'] + 1;
                $lockSql = $failed >= 3 ? ', locked_until = DATE_ADD(UTC_TIMESTAMP(), INTERVAL 24 HOUR)' : ', locked_until = NULL';
                $this->pdo->exec('UPDATE chest_user_attempts SET failed_attempts = '.min(3, $failed).', attempt_started_at = NULL, attempt_expires_at = NULL'.$lockSql.' WHERE user_id = '.(int) $userId);
                if ($failed >= 3) {
                    $this->pdo->commit();
                    return ['status' => 'locked', 'seconds' => 86400];
                }
            }
            $this->pdo->prepare('UPDATE chest_user_attempts SET attempt_started_at = UTC_TIMESTAMP(), attempt_expires_at = DATE_ADD(UTC_TIMESTAMP(), INTERVAL 30 SECOND), locked_until = NULL WHERE user_id = ?')
                ->execute([$userId]);
            $this->pdo->commit();
            return ['status' => 'active', 'seconds' => 30];
        } catch (\Throwable $exception) {
            if ($this->pdo->inTransaction()) $this->pdo->rollBack();
            throw $exception;
        }
    }

    public function submit(int $userId, string $email, string $code): array
    {
        $this->pdo->beginTransaction();
        try {
            $gameQuery = $this->pdo->query('SELECT access_code, winner_user_id, winner_bonus_entries, is_closed FROM chest_game_settings WHERE id = 1 FOR UPDATE');
            $game = $gameQuery->fetch() ?: throw new \RuntimeException('Le coffre n’est pas configuré.');
            $this->pdo->prepare('INSERT IGNORE INTO chest_user_attempts (user_id) VALUES (?)')->execute([$userId]);
            $query = $this->pdo->prepare('SELECT attempt_expires_at, failed_attempts, locked_until, solved_at FROM chest_user_attempts WHERE user_id = ? FOR UPDATE');
            $query->execute([$userId]);
            $attempt = $query->fetch();
            $now = time();
            $locked = !empty($attempt['locked_until']) ? strtotime((string) $attempt['locked_until'].' UTC') : false;
            if ($locked && $locked > $now) {
                $this->pdo->commit();
                return ['status' => 'locked', 'seconds' => $locked - $now];
            }
            if (!empty($attempt['solved_at'])) {
                $this->pdo->commit();
                return ['status' => $this->isExcluded($email) ? 'practice_solved' : 'solved'];
            }
            if (empty($attempt['attempt_expires_at'])) {
                $this->pdo->commit();
                return ['status' => 'not_started'];
            }
            $expires = strtotime((string) $attempt['attempt_expires_at'].' UTC');
            if ($expires <= $now) {
                $result = $this->registerFailure($userId, (int) $attempt['failed_attempts'], 'expired');
                $this->pdo->commit();
                return $result;
            }
            if (!preg_match('/^\d{4}$/', $code) || !hash_equals((string) $game['access_code'], $code)) {
                $result = $this->registerFailure($userId, (int) $attempt['failed_attempts'], 'incorrect');
                $this->pdo->commit();
                return $result;
            }

            $this->pdo->prepare('UPDATE chest_user_attempts SET solved_at = UTC_TIMESTAMP(), attempt_started_at = NULL, attempt_expires_at = NULL WHERE user_id = ?')->execute([$userId]);
            if ($this->isExcluded($email)) {
                $this->pdo->commit();
                return ['status' => 'practice_solved'];
            }
            if (!empty($game['is_closed']) || !empty($game['winner_user_id'])) {
                $this->pdo->commit();
                return ['status' => 'closed'];
            }
            $ticketQuery = $this->pdo->prepare("SELECT COUNT(*) FROM lottery_tickets WHERE user_id = ? AND source = 'lottery'");
            $ticketQuery->execute([$userId]);
            $ticketCount = (int) $ticketQuery->fetchColumn();
            $bonusEntries = $ticketCount;
            $this->pdo->prepare('UPDATE chest_game_settings SET winner_user_id = ?, winner_at = UTC_TIMESTAMP(), winner_bonus_entries = ?, is_closed = 1 WHERE id = 1 AND is_closed = 0 AND winner_user_id IS NULL')->execute([$userId, $bonusEntries]);
            if ($bonusEntries > 0) {
                $insertDrop = $this->pdo->prepare("INSERT INTO lottery_drops (user_id, scheduled_at, status, claimed_at) VALUES (?, ?, 'claimed', UTC_TIMESTAMP())");
                $insertTicket = $this->pdo->prepare("INSERT INTO lottery_tickets (user_id, drop_id, ticket_code, source) VALUES (?, ?, ?, 'chest_bonus')");
                for ($i = 0; $i < $bonusEntries; $i++) {
                    $scheduledAt = gmdate('Y-m-d H:i:s', 946684800 + ($userId * 1000) + $i);
                    $exists = $this->pdo->prepare('SELECT id FROM lottery_drops WHERE user_id = ? AND scheduled_at = ? LIMIT 1');
                    $exists->execute([$userId, $scheduledAt]);
                    while ($exists->fetchColumn()) {
                        $scheduledAt = gmdate('Y-m-d H:i:s', strtotime($scheduledAt.' UTC') + 1);
                        $exists->execute([$userId, $scheduledAt]);
                    }
                    $insertDrop->execute([$userId, $scheduledAt]);
                    $insertTicket->execute([$userId, (int) $this->pdo->lastInsertId(), bin2hex(random_bytes(16))]);
                }
            }
            $this->pdo->commit();
            return ['status' => 'won', 'ticketCount' => $ticketCount, 'bonusEntries' => $bonusEntries, 'totalChances' => $ticketCount + $bonusEntries];
        } catch (\Throwable $exception) {
            if ($this->pdo->inTransaction()) $this->pdo->rollBack();
            throw $exception;
        }
    }

    public function clue(int $userId): string
    {
        $this->pdo->prepare('INSERT IGNORE INTO chest_user_attempts (user_id) VALUES (?)')->execute([$userId]);
        $limited = $this->pdo->prepare('UPDATE chest_user_attempts SET clue_count = LEAST(clue_count + 1, 5) WHERE user_id = ?');
        $limited->execute([$userId]);
        $code = (string) $this->pdo->query('SELECT access_code FROM chest_game_settings WHERE id = 1')->fetchColumn();
        $position = random_int(0, 3);
        return str_repeat('_', $position).$code[$position].str_repeat('_', 3 - $position);
    }

    public function clueChance(int $userId): int
    {
        $this->pdo->prepare('INSERT IGNORE INTO chest_user_attempts (user_id) VALUES (?)')->execute([$userId]);
        $query = $this->pdo->prepare('SELECT clue_count FROM chest_user_attempts WHERE user_id = ?');
        $query->execute([$userId]);
        $openedClues = (int) $query->fetchColumn();
        $chances = [25, 20, 15, 10, 1];
        return $chances[min($openedClues, count($chances) - 1)];
    }

    private function expireAttempt(int $userId): void
    {
        $this->pdo->prepare("UPDATE chest_user_attempts SET locked_until = IF(failed_attempts >= 2, DATE_ADD(UTC_TIMESTAMP(), INTERVAL 24 HOUR), NULL), failed_attempts = LEAST(failed_attempts + 1, 3), attempt_started_at = NULL, attempt_expires_at = NULL WHERE user_id = ? AND attempt_expires_at <= UTC_TIMESTAMP() AND (locked_until IS NULL OR locked_until <= UTC_TIMESTAMP())")
            ->execute([$userId]);
    }

    private function registerFailure(int $userId, int $failedAttempts, string $reason): array
    {
        $failed = min(3, $failedAttempts + 1);
        if ($failed >= 3) {
            $this->pdo->prepare('UPDATE chest_user_attempts SET failed_attempts = 3, attempt_started_at = NULL, attempt_expires_at = NULL, locked_until = DATE_ADD(UTC_TIMESTAMP(), INTERVAL 24 HOUR) WHERE user_id = ?')->execute([$userId]);
            return ['status' => 'locked', 'seconds' => 86400, 'reason' => $reason];
        }
        $this->pdo->prepare('UPDATE chest_user_attempts SET failed_attempts = ?, attempt_started_at = NULL, attempt_expires_at = NULL WHERE user_id = ?')->execute([$failed, $userId]);
        return ['status' => $reason, 'failedAttempts' => $failed, 'attemptsLeft' => 3 - $failed];
    }
}
