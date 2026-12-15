<?php

namespace App\Account;

use Symfony\Component\PasswordHasher\PasswordHasherInterface;

final class AccountInput
{
    public static function email(string $value): ?string
    {
        $value = strtolower(trim($value));

        return strlen($value) <= 254 && false !== filter_var($value, FILTER_VALIDATE_EMAIL) ? $value : null;
    }

    public static function passwordError(#[\SensitiveParameter] string $password, #[\SensitiveParameter] string $confirmation): ?string
    {
        if ('' === $password || strlen($password) > PasswordHasherInterface::MAX_PASSWORD_LENGTH || str_contains($password, "\0")) {
            return 'invalid_password';
        }

        return $password === $confirmation ? null : 'password_mismatch';
    }

    public static function tokenHash(#[\SensitiveParameter] string $token): ?string
    {
        return 1 === preg_match('/\A[0-9a-f]{64}\z/', $token) ? hash('sha256', $token) : null;
    }
}

