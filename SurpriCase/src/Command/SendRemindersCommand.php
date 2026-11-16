<?php

namespace App\Command;

use App\Service\Database;
use App\Service\Mailer;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;

#[AsCommand(name: 'app:calendar:send-reminders', description: 'Envoie un rappel aux destinataires des calendriers activés.')]
final class SendRemindersCommand extends Command
{
    public function __construct(private Database $database, private Mailer $mailer)
    {
        parent::__construct();
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $statement = $this->database->pdo()->query("SELECT recipient_first_name, recipient_email FROM calendars WHERE daily_reminder = 1 AND recipient_email <> ''");
        $count = 0;
        foreach ($statement->fetchAll() as $recipient) {
            $name = $recipient['recipient_first_name'] ?: 'bonjour';
            $this->mailer->send($recipient['recipient_email'], 'Une petite pensée pour votre calendrier', "Bonjour $name,\n\nUne nouvelle case de votre calendrier de l’Avent vous attend !");
            ++$count;
        }
        $output->writeln(sprintf('%d rappel(s) envoyé(s).', $count));
        return Command::SUCCESS;
    }
}
