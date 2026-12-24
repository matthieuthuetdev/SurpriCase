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

    /** Select and persist the weighted winner as soon as the scheduled draw begins. */
    public function drawIfDue(?DateTimeImmutable $now = null): void
    {
        $now ??= new DateTimeImmutable('now', new DateTimeZone('UTC'));
        $now = $now->setTimezone(new DateTimeZone('UTC'));

        try {
            $this->pdo->beginTransaction();
            $draw = $this->pdo->query('SELECT scheduled_at, drawn_at, animation_ends_at FROM lottery_draws WHERE id = 1 FOR UPDATE')->fetch();
            if (!$draw) {
                $this->pdo->commit();
                return;
            }

            if (!empty($draw['drawn_at'])) {
                $this->pdo->commit();
                if (empty($draw['animation_ends_at']) || new DateTimeImmutable((string) $draw['animation_ends_at'], new DateTimeZone('UTC')) <= $now) {
                    $this->sendPendingNotifications();
                }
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
            $entries = self::expandEntries($participants);
            $winningSegment = $totalTickets > 0 ? random_int(0, $totalTickets - 1) : null;
            $winnerId = $winningSegment !== null ? $entries[$winningSegment]['user_id'] : null;

            $insertNotification = $this->pdo->prepare('INSERT INTO lottery_draw_notifications (draw_id, user_id, recipient_email, first_name, ticket_count, is_winner) VALUES (1, ?, ?, ?, ?, ?)');
            foreach ($participants as $participant) {
                $insertNotification->execute([
                    $participant['user_id'],
                    $participant['email'],
                    $participant['first_name'],
                    $participant['ticket_count'],
                    $participant['user_id'] === $winnerId ? 1 : 0,
                ]);
            }

            $insertEntry = $this->pdo->prepare('INSERT INTO lottery_draw_entries (draw_id, segment_index, user_id, display_name) VALUES (1, ?, ?, ?)');
            foreach ($entries as $index => $entry) {
                $insertEntry->execute([$index, $entry['user_id'], $entry['display_name']]);
            }

            $scheduledAt = new DateTimeImmutable((string) $draw['scheduled_at'], new DateTimeZone('UTC'));
            $startedAt = $scheduledAt->format('Y-m-d H:i:s');
            $endsAt = $scheduledAt->modify('+10 minutes')->format('Y-m-d H:i:s');
            $update = $this->pdo->prepare('UPDATE lottery_draws SET drawn_at = ?, animation_started_at = ?, animation_ends_at = ?, winner_user_id = ?, winning_segment = ?, total_tickets = ?, participant_count = ? WHERE id = 1 AND drawn_at IS NULL');
            $update->execute([$startedAt, $startedAt, $endsAt, $winnerId, $winningSegment, $totalTickets, count($participants)]);
            $this->pdo->commit();
            if (new DateTimeImmutable($endsAt, new DateTimeZone('UTC')) <= $now) {
                $this->sendPendingNotifications();
            }
        } catch (\Throwable $exception) {
            if ($this->pdo->inTransaction()) $this->pdo->rollBack();
            error_log('SurpriCase lottery draw failed: '.$exception->getMessage());
            return;
        }
    }

    /** Expand one wheel segment per ticket in stable participant order. */
    public static function expandEntries(array $participants): array
    {
        $entries = [];
        foreach ($participants as $participant) {
            $ticketCount = max(0, (int) ($participant['ticket_count'] ?? 0));
            $userId = (int) ($participant['user_id'] ?? 0);
            $displayName = trim((string) ($participant['display_name'] ?? $participant['first_name'] ?? 'Participant'));
            if ($userId < 1 || $ticketCount === 0) continue;
            for ($ticket = 0; $ticket < $ticketCount; ++$ticket) {
                $entries[] = ['user_id' => $userId, 'display_name' => $displayName];
            }
        }
        return $entries;
    }

    /** A weighted, deterministic selector; $roll is between 1 and all tickets. */
    public static function selectWinnerId(array $participants, int $roll): int
    {
        $total = array_sum(array_map(static fn (array $participant): int => max(0, (int) ($participant['ticket_count'] ?? 0)), $participants));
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

    public static function targetRotationDegrees(int $entryCount, int $winningSegment, int $fullSpins = 12): float
    {
        if ($entryCount < 1 || $winningSegment < 0 || $winningSegment >= $entryCount || $fullSpins < 1) {
            throw new \InvalidArgumentException('Le segment gagnant de la roue est invalide.');
        }
        $centerAngle = ($winningSegment + 0.5) * (360 / $entryCount);
        return ($fullSpins * 360) + fmod(360 - $centerAngle + 360, 360);
    }

    /** Public state is a frozen ticket list and the same stored winning segment for every visitor. */
    public function state(?DateTimeImmutable $now = null): array
    {
        $now ??= new DateTimeImmutable('now', new DateTimeZone('UTC'));
        $now = $now->setTimezone(new DateTimeZone('UTC'));
        $draw = $this->pdo->query('SELECT scheduled_at, drawn_at, animation_started_at, animation_ends_at, winner_user_id, winning_segment, total_tickets, participant_count FROM lottery_draws WHERE id = 1')->fetch() ?: [];
        $scheduledAt = $this->parseUtc($draw['scheduled_at'] ?? null);
        $startedAt = $this->parseUtc($draw['animation_started_at'] ?? null);
        $endsAt = $this->parseUtc($draw['animation_ends_at'] ?? null);
        $hasStarted = $startedAt !== null;
        $isFinished = $hasStarted && ($endsAt === null || $endsAt <= $now);
        $status = !$hasStarted ? 'upcoming' : ($isFinished ? 'finished' : 'spinning');
        $entries = [];
        $winnerName = null;

        if ($hasStarted) {
            $entries = $this->pdo->query('SELECT segment_index, display_name FROM lottery_draw_entries WHERE draw_id = 1 ORDER BY segment_index')->fetchAll();
            if ($isFinished && isset($draw['winner_user_id'])) {
                $winnerQuery = $this->pdo->prepare('SELECT display_name FROM lottery_draw_entries WHERE draw_id = 1 AND user_id = ? ORDER BY segment_index LIMIT 1');
                $winnerQuery->execute([(int) $draw['winner_user_id']]);
                $winnerName = $winnerQuery->fetchColumn() ?: null;
            }
        }

        $paris = new DateTimeZone('Europe/Paris');
        return [
            'status' => $status,
            'scheduledAt' => $scheduledAt?->setTimezone($paris)->format('d/m/Y à H:i'),
            'scheduledAtIso' => $scheduledAt?->format('Y-m-d\TH:i:s\Z'),
            'startedAtIso' => $startedAt?->format('Y-m-d\TH:i:s\Z'),
            'endsAtIso' => $endsAt?->format('Y-m-d\TH:i:s\Z'),
            'serverNowIso' => $now->format('Y-m-d\TH:i:s\Z'),
            'entries' => array_map(static fn (array $entry): string => (string) $entry['display_name'], $entries),
            'winningSegment' => $hasStarted && $draw['winning_segment'] !== null ? (int) $draw['winning_segment'] : null,
            'targetRotationDegrees' => $hasStarted && $draw['winning_segment'] !== null && count($entries) > 0
                ? self::targetRotationDegrees(count($entries), (int) $draw['winning_segment'])
                : null,
            'winnerName' => $winnerName,
            'ticketCount' => (int) ($draw['total_tickets'] ?? 0),
            'participantCount' => (int) ($draw['participant_count'] ?? 0),
        ];
    }

    private function participants(): array
    {
        $excluded = $this->chestGame->excludedEmails();
        $rows = $this->pdo->query("SELECT u.id AS user_id, u.email, u.first_name, u.last_name, COUNT(t.id) AS ticket_count
            FROM users u
            INNER JOIN lottery_tickets t ON t.user_id = u.id AND t.source IN ('lottery', 'chest_bonus')
            GROUP BY u.id, u.email, u.first_name, u.last_name
            ORDER BY u.id")->fetchAll();

        return array_values(array_filter(array_map(static function (array $row): array {
            $displayName = trim((string) $row['first_name'].' '.(string) $row['last_name']);
            return [
                'user_id' => (int) $row['user_id'],
                'email' => (string) $row['email'],
                'first_name' => (string) $row['first_name'],
                'display_name' => $displayName !== '' ? $displayName : 'Participant',
                'ticket_count' => (int) $row['ticket_count'],
            ];
        }, $rows), static fn (array $row): bool => !in_array(mb_strtolower(trim($row['email'])), $excluded, true) && $row['ticket_count'] > 0));
    }

    private function sendPendingNotifications(): void
    {
        $pending = $this->pdo->query("SELECT id, recipient_email, first_name, ticket_count, is_winner
            FROM lottery_draw_notifications
            WHERE (status = 'pending' AND (next_attempt_at IS NULL OR next_attempt_at <= UTC_TIMESTAMP()))
               OR (status = 'sending' AND locked_at <= DATE_SUB(UTC_TIMESTAMP(), INTERVAL 10 MINUTE))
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

    private function parseUtc(mixed $value): ?DateTimeImmutable
    {
        return is_string($value) && $value !== '' ? new DateTimeImmutable($value, new DateTimeZone('UTC')) : null;
    }
}
