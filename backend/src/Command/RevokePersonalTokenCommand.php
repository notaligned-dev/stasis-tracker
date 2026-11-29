<?php

namespace App\Command;

use Doctrine\DBAL\Connection;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

#[AsCommand(name: 'stasis:token:revoke', description: 'Отозвать персональный токен пользователя')]
final class RevokePersonalTokenCommand extends Command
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
        $io = new SymfonyStyle($input, $output);
        $updated = $this->connection->update('app_user', ['api_token_hash' => null], ['login' => $input->getArgument('login')]);
        if (0 === $updated) {
            $io->getErrorStyle()->error('Учётная запись не найдена.');

            return Command::FAILURE;
        }

        $io->success('Персональный токен отозван.');

        return Command::SUCCESS;
    }
}
