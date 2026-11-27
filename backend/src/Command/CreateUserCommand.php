<?php

namespace App\Command;

use App\Entity\User;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Question\Question;
use Symfony\Component\Console\Style\SymfonyStyle;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;
use Symfony\Component\PasswordHasher\PasswordHasherInterface;

#[AsCommand(name: 'stasis:user:create', description: 'Создать учётную запись Stasis Tracker')]
final class CreateUserCommand extends Command
{
    public function __construct(
        private readonly EntityManagerInterface $entityManager,
        private readonly UserPasswordHasherInterface $passwordHasher,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->addArgument('login', InputArgument::REQUIRED, 'Логин пользователя');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);
        $login = trim($input->getArgument('login'));
        if (1 !== preg_match('/\A[^\s\p{C}\p{Z}]{1,64}\z/u', $login)) {
            $io->error('Укажите логин длиной от 1 до 64 символов без пробелов и управляющих символов.');

            return Command::INVALID;
        }
        if (!$input->isInteractive()) {
            $io->error('Создание пользователя требует интерактивного ввода пароля.');

            return Command::INVALID;
        }

        $password = $this->askPassword($io, 'Пароль');
        if ('' === $password || strlen($password) > PasswordHasherInterface::MAX_PASSWORD_LENGTH) {
            $io->error('Введите непустой пароль длиной до '.PasswordHasherInterface::MAX_PASSWORD_LENGTH.' байт.');

            return Command::INVALID;
        }
        if ($password !== $this->askPassword($io, 'Повторите пароль')) {
            $io->error('Пароли не совпадают.');

            return Command::INVALID;
        }

        $user = new User($login);
        $user->setPasswordHash($this->passwordHasher->hashPassword($user, $password));
        $this->entityManager->persist($user);
        try {
            $this->entityManager->flush();
        } catch (UniqueConstraintViolationException) {
            $io->error('Этот логин уже занят.');

            return Command::FAILURE;
        }

        $io->success('Учётная запись создана.');

        return Command::SUCCESS;
    }

    private function askPassword(SymfonyStyle $io, string $prompt): string
    {
        $question = new Question($prompt);
        $question->setHidden(true);
        $question->setHiddenFallback(false);
        $question->setTrimmable(false);

        return rtrim($io->askQuestion($question) ?? '', "\r\n");
    }
}
