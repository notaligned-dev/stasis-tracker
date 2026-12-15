<?php

namespace App\Command;

use App\Account\AccountAccess;
use App\Account\AccountInput;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

#[AsCommand(name: 'stasis:user:bind-email', description: 'Однократно привязать проверенный адрес к учётной записи')]
final class BindUserEmailCommand extends Command
{
    public function __construct(private AccountAccess $access)
    {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->addArgument('login', InputArgument::REQUIRED, 'Логин существующего пользователя')
            ->addArgument('email', InputArgument::REQUIRED, 'Проверенная почта пользователя');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);
        $login = $input->getArgument('login');
        $email = AccountInput::email($input->getArgument('email'));
        if (null === $email || !$input->isInteractive()) {
            $io->error('Укажите корректный адрес и подтвердите привязку в интерактивном режиме.');

            return Command::INVALID;
        }
        if (!$io->confirm(sprintf('Подтверждаете, что адрес %s принадлежит пользователю %s?', $email, $login), false)) {
            return Command::FAILURE;
        }
        $error = $this->access->bindEmail($login, $email);
        if (null === $error) {
            $io->success('Почта привязана к учётной записи.');

            return Command::SUCCESS;
        }
        $io->error(match ($error) {
            'account_missing' => 'Учётная запись не найдена.',
            'email_already_bound' => 'У этой учётной записи уже есть привязанный адрес.',
            default => 'Этот адрес уже используется другой учётной записью.',
        });

        return Command::FAILURE;
    }
}

