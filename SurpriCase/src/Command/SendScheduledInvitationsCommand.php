<?php

namespace App\Command;

use App\Service\ScheduledInvitationService;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;

#[AsCommand(name: 'app:calendar:send-scheduled-invitations', description: 'Envoie les invitations de calendrier arrivées à leur heure prévue.')]
final class SendScheduledInvitationsCommand extends Command
{
    public function __construct(private ScheduledInvitationService $invitations)
    {
        parent::__construct();
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $result = $this->invitations->sendQueued();
        $output->writeln(sprintf('%d invitation(s) envoyée(s), %d échec(s).', $result['sent'], $result['failed']));

        return $result['failed'] > 0 ? Command::FAILURE : Command::SUCCESS;
    }
}
