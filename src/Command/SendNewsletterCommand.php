<?php

namespace App\Command;

use App\Service\Database;
use App\Service\Mailer;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;

#[AsCommand(name: 'app:newsletter:send', description: 'Envoie une annonce aux personnes inscrites à la newsletter.')]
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
        $recipients = $this->database->pdo()->query('SELECT email FROM newsletter_subscribers')->fetchAll();
        foreach ($recipients as $recipient) $this->mailer->send($recipient['email'], (string) $input->getArgument('subject'), (string) $input->getArgument('message'));
        $output->writeln(sprintf('%d annonce(s) envoyée(s).', count($recipients)));
        return Command::SUCCESS;
    }
}
