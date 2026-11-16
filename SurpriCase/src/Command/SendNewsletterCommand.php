<?php

namespace App\Command;

use App\Service\Database;
use App\Service\Mailer;
use App\Service\MailerException;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;

#[AsCommand(name: 'app:newsletter:send', description: 'Envoie une newsletter aux abonnés actifs et l’archive.')]
final class SendNewsletterCommand extends Command
{
    public function __construct(private Database $database, private Mailer $mailer)
    {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->addArgument('subject', InputArgument::REQUIRED, 'Objet du courriel');
        $this->addArgument('message', InputArgument::REQUIRED, 'Contenu du courriel');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $subject = trim((string) $input->getArgument('subject'));
        $message = trim((string) $input->getArgument('message'));
        if ($subject === '' || mb_strlen($subject) > 200 || $message === '') {
            $output->writeln('<error>Objet invalide ou contenu vide.</error>');
            return Command::INVALID;
        }

        $pdo = $this->database->pdo();
        $recipients = $pdo->query('SELECT email, unsubscribe_token FROM newsletter_subscribers WHERE is_active = 1 ORDER BY id')->fetchAll();
        $draftLookup = $pdo->prepare("SELECT id FROM newsletter_campaigns WHERE status = 'draft' AND subject = ? AND body = ? ORDER BY id DESC LIMIT 1");
        $draftLookup->execute([$subject, $message]);
        $campaignId = (int) ($draftLookup->fetchColumn() ?: 0);
        if ($campaignId > 0) {
            $pdo->prepare("UPDATE newsletter_campaigns SET status = 'sending', recipient_count = ?, sent_count = 0, failed_count = 0, sent_at = NULL WHERE id = ?")
                ->execute([count($recipients), $campaignId]);
        } else {
            $pdo->prepare("INSERT INTO newsletter_campaigns (subject, body, status, recipient_count) VALUES (?, ?, 'sending', ?)")
                ->execute([$subject, $message, count($recipients)]);
            $campaignId = (int) $pdo->lastInsertId();
        }
        $baseUrl = rtrim((string) ($_SERVER['APP_BASE_URL'] ?? $_ENV['APP_BASE_URL'] ?? getenv('APP_BASE_URL') ?: $_SERVER['DEFAULT_URI'] ?? $_ENV['DEFAULT_URI'] ?? getenv('DEFAULT_URI') ?: ''), '/');
        $sent = 0;
        $failed = 0;
        $insert = $pdo->prepare("INSERT INTO newsletter_campaign_deliveries (campaign_id, recipient_email, status) VALUES (?, ?, 'queued')");
        $update = $pdo->prepare('UPDATE newsletter_campaign_deliveries SET status = ?, error_message = ?, sent_at = ? WHERE campaign_id = ? AND recipient_email = ?');
        foreach ($recipients as $recipient) {
            $insert->execute([$campaignId, $recipient['email']]);
            try {
                $unsubscribeUrl = $baseUrl.'/newsletter/desabonnement/'.$recipient['unsubscribe_token'];
                $this->mailer->sendNewsletter($recipient['email'], $subject, $message, $unsubscribeUrl);
                ++$sent;
                $update->execute(['sent', null, date('Y-m-d H:i:s'), $campaignId, $recipient['email']]);
            } catch (MailerException $exception) {
                ++$failed;
                $update->execute(['failed', mb_substr($exception->getMessage(), 0, 500), null, $campaignId, $recipient['email']]);
            }
        }

        $status = $failed === 0 ? 'sent' : ($sent === 0 ? 'failed' : 'partial');
        $pdo->prepare('UPDATE newsletter_campaigns SET status = ?, sent_count = ?, failed_count = ?, sent_at = CURRENT_TIMESTAMP WHERE id = ?')
            ->execute([$status, $sent, $failed, $campaignId]);
        $output->writeln(sprintf('%d courriel(s) envoyé(s), %d échec(s). Newsletter archivée.', $sent, $failed));

        return $failed > 0 ? Command::FAILURE : Command::SUCCESS;
    }
}
