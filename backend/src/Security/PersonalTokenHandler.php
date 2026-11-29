<?php

namespace App\Security;

use Doctrine\DBAL\Connection;
use Symfony\Component\Security\Core\Exception\BadCredentialsException;
use Symfony\Component\Security\Http\AccessToken\AccessTokenHandlerInterface;
use Symfony\Component\Security\Http\Authenticator\Passport\Badge\UserBadge;

final class PersonalTokenHandler implements AccessTokenHandlerInterface
{
    public function __construct(private readonly Connection $connection)
    {
    }

    public function getUserBadgeFrom(#[\SensitiveParameter] string $accessToken): UserBadge
    {
        if (1 !== preg_match('/\A[0-9a-f]{64}\z/', $accessToken)) {
            throw new BadCredentialsException();
        }

        $login = $this->connection->fetchOne('SELECT login FROM app_user WHERE api_token_hash = ?', [hash('sha256', $accessToken)]);
        if (false === $login) {
            throw new BadCredentialsException();
        }

        return new UserBadge($login);
    }
}
