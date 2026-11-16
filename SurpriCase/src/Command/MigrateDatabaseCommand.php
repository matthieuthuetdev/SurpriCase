<?php

namespace App\Command;

use App\Service\Database;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;

#[AsCommand(name: 'app:database:migrate', description: 'Applies the application database schema migrations.')]
final class MigrateDatabaseCommand extends Command
{
    public function __construct(private Database $database)
    {
        parent::__construct();
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $this->database->migrate();
        $output->writeln('<info>Database schema is up to date.</info>');

        return Command::SUCCESS;
    }
}
