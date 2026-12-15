<?php

namespace App\Command;

use App\Account\AccountAccess;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

#[AsCommand(name: 'stasis:user:invite', description: 'Отправить одноразовое приглашение по почте')]
final class InviteUserCommand extends Command
{
    public function __construct(private AccountAccess $access)
    {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->addArgument('email', InputArgument::REQUIRED, 'Почта получателя');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);
        $error = $this->access->sendInvitation($input->getArgument('email'));
        if (null === $error) {
            $io->success('SMTP-сервер принял письмо с приглашением.');

            return Command::SUCCESS;
        }
        $io->error(match ($error) {
            'invalid_email' => 'Проверьте адрес электронной почты.',
            'email_in_use' => 'Этот адрес уже привязан к учётной записи.',
            default => 'Не удалось подтвердить отправку приглашения. Проверьте настройки SMTP, отправителя и адрес трекера.',
        });

        return 'invalid_email' === $error ? Command::INVALID : Command::FAILURE;
    }
}

