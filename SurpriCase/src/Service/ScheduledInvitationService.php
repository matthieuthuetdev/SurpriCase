<?php

namespace App\Service;

use DateTimeImmutable;
use DateTimeZone;
use PDO;
use Throwable;

final class ScheduledInvitationService
{
    private PDO $pdo;

    public function __construct(Database $database, private Mailer $mailer)
    {
        $this->pdo = $database->pdo();
    }

    /** @return array{sent: int, failed: int} */
    public function sendQueued(bool $includeFuture = false): array
    {
        $now = new DateTimeImmutable('now', new DateTimeZone('Europe/Paris'));
        if ($includeFuture) {
            $statement = $this->pdo->query("SELECT * FROM scheduled_calendar_invitations WHERE status = 'queued' ORDER BY scheduled_at, id");
        } else {
            $statement = $this->pdo->prepare("SELECT * FROM scheduled_calendar_invitations WHERE status = 'queued' AND scheduled_at <= ? ORDER BY scheduled_at, id");
            $statement->execute([$now->format('Y-m-d H:i:s')]);
        }

        $sent = 0;
        $failed = 0;
        $claim = $this->pdo->prepare("UPDATE scheduled_calendar_invitations SET status = 'sending', error_message = NULL WHERE id = ? AND status = 'queued'");
        $markSent = $this->pdo->prepare("UPDATE scheduled_calendar_invitations SET status = 'sent', sent_at = ?, error_message = NULL WHERE id = ? AND status = 'sending'");
        $markFailed = $this->pdo->prepare("UPDATE scheduled_calendar_invitations SET status = 'queued', error_message = ? WHERE id = ? AND status = 'sending'");

        foreach ($statement->fetchAll() as $invitation) {
            $claim->execute([$invitation['id']]);
            if ($claim->rowCount() !== 1) continue;

            try {
                $this->mailer->sendCalendarInvitation(
                    $invitation['recipient_email'],
                    $invitation['recipient_first_name'],
                    $invitation['owner_name'],
                    $invitation['calendar_url'],
                    $invitation['personal_message'],
                );
                $markSent->execute([$now->format('Y-m-d H:i:s'), $invitation['id']]);
                ++$sent;
            } catch (Throwable $exception) {
                $markFailed->execute([mb_substr($exception->getMessage(), 0, 500), $invitation['id']]);
                ++$failed;
            }
        }

        return ['sent' => $sent, 'failed' => $failed];
    }
}
