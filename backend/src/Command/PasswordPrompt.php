<?php

namespace App\Command;

use Symfony\Component\Console\Question\Question;
use Symfony\Component\Console\Style\SymfonyStyle;
use Symfony\Component\PasswordHasher\PasswordHasherInterface;

final class PasswordPrompt
{
    public static function ask(SymfonyStyle $io, string $prompt): string
    {
        $question = new Question($prompt);
        $question->setHidden(true);
        $question->setHiddenFallback(false);
        $question->setTrimmable(false);

        return rtrim($io->askQuestion($question) ?? '', "\r\n");
    }

    public static function invalidMessage(): string
    {
        return 'Введите непустой пароль длиной до '.PasswordHasherInterface::MAX_PASSWORD_LENGTH.' байт.';
    }
}

