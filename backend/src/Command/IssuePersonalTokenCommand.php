<?php

namespace App\Command;

use Doctrine\DBAL\Connection;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

#[AsCommand(name: 'stasis:token:issue', description: 'Выдать персональный токен и заменить предыдущий')]
final class IssuePersonalTokenCommand extends Command
{
    public function __construct(private readonly Connection $connection)
    {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->addArgument('login', InputArgument::REQUIRED, 'Логин существующего пользователя');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $token = bin2hex(random_bytes(32));
        $updated = $this->connection->update('app_user', ['api_token_hash' => hash('sha256', $token)], ['login' => $input->getArgument('login')]);
        if (0 === $updated) {
            (new SymfonyStyle($input, $output))->getErrorStyle()->error('Учётная запись не найдена.');

            return Command::FAILURE;
        }

        $output->writeln($token, OutputInterface::OUTPUT_RAW);

        return Command::SUCCESS;
    }
}
