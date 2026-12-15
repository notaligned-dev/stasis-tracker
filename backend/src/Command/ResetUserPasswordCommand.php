<?php

namespace App\Command;

use App\Account\AccountAccess;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

#[AsCommand(name: 'stasis:user:reset-password', description: 'Сбросить пароль существующего пользователя')]
final class ResetUserPasswordCommand extends Command
{
    public function __construct(private AccountAccess $access)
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
        if (!$input->isInteractive()) {
            $io->error('Сброс пароля требует интерактивного ввода.');

            return Command::INVALID;
        }
        $password = PasswordPrompt::ask($io, 'Новый пароль');
        $confirmation = PasswordPrompt::ask($io, 'Повторите пароль');
        $error = $this->access->resetByOperator($input->getArgument('login'), $password, $confirmation);

        switch ($error) {
            case null:
                $io->success('Пароль изменён. Прежние сеансы, ссылки восстановления и персональный токен больше не действуют.');

                return Command::SUCCESS;
            case 'account_missing':
                $io->error('Учётная запись не найдена.');

                return Command::FAILURE;
            default:
                $io->error('password_mismatch' === $error ? 'Пароли не совпадают.' : PasswordPrompt::invalidMessage());

                return Command::INVALID;
        }
    }
}

