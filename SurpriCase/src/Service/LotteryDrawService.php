<?php

namespace App\Service;

use DateTimeImmutable;
use DateTimeZone;
use PDO;

final class LotteryDrawService
{
    private PDO $pdo;

    public function __construct(Database $database, private Mailer $mailer, private ChestGameService $chestGame)
    {
        $this->pdo = $database->pdo();
    }

    /** Run the one-time draw once its scheduled moment has arrived. */
    public function drawIfDue(?DateTimeImmutable $now = null): void
    {
        $now ??= new DateTimeImmutable('now', new DateTimeZone('UTC'));
        try {
            $this->pdo->beginTransaction();
            $drawQuery = $this->pdo->query('SELECT scheduled_at, drawn_at FROM lottery_draws WHERE id = 1 FOR UPDATE');
            $draw = $drawQuery->fetch();
            if (!$draw) {
                $this->pdo->commit();
                return;
            }
            if (!empty($draw['drawn_at'])) {
                $this->pdo->commit();
                $this->sendPendingNotifications();
                return;
            }
            if (new DateTimeImmutable((string) $draw['scheduled_at'], new DateTimeZone('UTC')) > $now) {
                $this->pdo->commit();
                return;
            }

            // Chest attempts use this same row lock, so no bonus ticket can be
            // added between the participant snapshot and the draw result.
            $this->pdo->query('SELECT id FROM chest_game_settings WHERE id = 1 FOR UPDATE')->fetchColumn();
            $participants = $this->participants();
            $totalTickets = array_sum(array_column($participants, 'ticket_count'));
            $winnerId = $totalTickets > 0
                ? self::selectWinnerId($participants, random_int(1, $totalTickets))
                : null;

            $insert = $this->pdo->prepare('INSERT INTO lottery_draw_notifications (draw_id, user_id, recipient_email, first_name, ticket_count, is_winner) VALUES (1, ?, ?, ?, ?, ?)');
            foreach ($participants as $participant) {
                $insert->execute([
                    $participant['user_id'],
                    $participant['email'],
                    $participant['first_name'],
                    $participant['ticket_count'],
                    $participant['user_id'] === $winnerId ? 1 : 0,
                ]);
            }

            $update = $this->pdo->prepare('UPDATE lottery_draws SET drawn_at = UTC_TIMESTAMP(), winner_user_id = ?, total_tickets = ?, participant_count = ? WHERE id = 1 AND drawn_at IS NULL');
            $update->execute([$winnerId, $totalTickets, count($participants)]);
            $this->pdo->commit();
        } catch (\Throwable $exception) {
            if ($this->pdo->inTransaction()) $this->pdo->rollBack();
            error_log('SurpriCase lottery draw failed: '.$exception->getMessage());
            return;
        }

        $this->sendPendingNotifications();
    }

    /** A weighted, deterministic selector; $roll is between 1 and all tickets. */
    public static function selectWinnerId(array $participants, int $roll): int
    {
        $total = 0;
        foreach ($participants as $participant) {
            $total += max(0, (int) ($participant['ticket_count'] ?? 0));
        }
        if ($roll < 1 || $roll > $total) {
            throw new \InvalidArgumentException('Le rang du ticket tiré est hors limites.');
        }

        foreach ($participants as $participant) {
            $ticketCount = max(0, (int) ($participant['ticket_count'] ?? 0));
            if ($roll <= $ticketCount) return (int) $participant['user_id'];
            $roll -= $ticketCount;
        }

        throw new \LogicException('Aucun gagnant ne correspond au ticket tiré.');
    }

    public function state(): array
    {
        $draw = $this->pdo->query('SELECT scheduled_at, drawn_at, total_tickets, participant_count FROM lottery_draws WHERE id = 1')->fetch() ?: [];
        $scheduledAt = !empty($draw['scheduled_at'])
            ? (new DateTimeImmutable((string) $draw['scheduled_at'], new DateTimeZone('UTC')))->setTimezone(new DateTimeZone('Europe/Paris'))
            : null;

        return [
            'scheduledAt' => $scheduledAt?->format('d/m/Y H\hi'),
            'drawn' => !empty($draw['drawn_at']),
            'participantCount' => (int) ($draw['participant_count'] ?? 0),
        ];
    }

    private function participants(): array
    {
        $excluded = $this->chestGame->excludedEmails();
        $rows = $this->pdo->query("SELECT u.id AS user_id, u.email, u.first_name, COUNT(t.id) AS ticket_count
            FROM users u
            INNER JOIN lottery_tickets t ON t.user_id = u.id AND t.source IN ('lottery', 'chest_bonus')
            GROUP BY u.id, u.email, u.first_name
            ORDER BY u.id")->fetchAll();

        return array_values(array_filter(array_map(static function (array $row): array {
            return [
                'user_id' => (int) $row['user_id'],
                'email' => (string) $row['email'],
                'first_name' => (string) $row['first_name'],
                'ticket_count' => (int) $row['ticket_count'],
            ];
        }, $rows), static fn (array $row): bool => !in_array(mb_strtolower(trim($row['email'])), $excluded, true) && $row['ticket_count'] > 0));
    }

    private function sendPendingNotifications(): void
    {
        $pending = $this->pdo->query("SELECT id, recipient_email, first_name, ticket_count, is_winner
            FROM lottery_draw_notifications
            WHERE status = 'pending' AND (next_attempt_at IS NULL OR next_attempt_at <= UTC_TIMESTAMP())
               OR status = 'sending' AND locked_at <= DATE_SUB(UTC_TIMESTAMP(), INTERVAL 10 MINUTE)
            ORDER BY id LIMIT 50")->fetchAll();

        foreach ($pending as $notification) {
            $claim = $this->pdo->prepare("UPDATE lottery_draw_notifications SET status = 'sending', locked_at = UTC_TIMESTAMP(), last_error = NULL
                WHERE id = ? AND ((status = 'pending' AND (next_attempt_at IS NULL OR next_attempt_at <= UTC_TIMESTAMP()))
                    OR (status = 'sending' AND locked_at <= DATE_SUB(UTC_TIMESTAMP(), INTERVAL 10 MINUTE)))");
            $claim->execute([(int) $notification['id']]);
            if ($claim->rowCount() !== 1) continue;

            try {
                $this->mailer->sendLotteryDrawResult(
                    (string) $notification['recipient_email'],
                    (string) $notification['first_name'],
                    (int) $notification['ticket_count'],
                    (bool) $notification['is_winner'],
                );
                $this->pdo->prepare("UPDATE lottery_draw_notifications SET status = 'sent', sent_at = UTC_TIMESTAMP(), locked_at = NULL, next_attempt_at = NULL WHERE id = ?")
                    ->execute([(int) $notification['id']]);
            } catch (\Throwable $exception) {
                error_log('SurpriCase lottery draw email failed for notification '.(int) $notification['id'].': '.$exception->getMessage());
                $this->pdo->prepare("UPDATE lottery_draw_notifications SET status = 'pending', locked_at = NULL, next_attempt_at = DATE_ADD(UTC_TIMESTAMP(), INTERVAL 5 MINUTE), last_error = ? WHERE id = ?")
                    ->execute([mb_substr($exception->getMessage(), 0, 500), (int) $notification['id']]);
            }
        }
    }
}
