<?php

namespace App\Account;

use App\Entity\User;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;

final class AccountAccess
{
    private const INVITE_SECONDS = 86400;
    private const RESET_SECONDS = 1800;

    public function __construct(
        private AccountStore $store,
        private AccountMailer $mailer,
        private UserPasswordHasherInterface $passwordHasher,
    ) {
    }

    public function sendInvitation(string $address): ?string
    {
        $email = AccountInput::email($address);
        if (null === $email) {
            return 'invalid_email';
        }
        if ($this->store->emailInUse($email)) {
            return 'email_in_use';
        }

        $token = bin2hex(random_bytes(32));
        $hash = hash('sha256', $token);
        $this->store->addLink($hash, 'invite', $email, null, self::INVITE_SECONDS);
        if (!$this->mailer->send($email, 'invite', $token)) {
            $this->store->removeLink($hash);

            return 'mail_unavailable';
        }

        return null;
    }

    public function invitationAddress(#[\SensitiveParameter] string $token): ?string
    {
        return $this->store->inviteEmail(AccountInput::tokenHash($token));
    }

    public function register(#[\SensitiveParameter] string $token, string $login, #[\SensitiveParameter] string $password, #[\SensitiveParameter] string $confirmation): ?string
    {
        $hash = AccountInput::tokenHash($token);
        if (null === $this->store->inviteEmail($hash)) {
            return 'invalid_link';
        }
        $login = trim($login);
        if (!User::isValidLogin($login)) {
            return 'invalid_login';
        }
        if (null !== $error = AccountInput::passwordError($password, $confirmation)) {
            return $error;
        }

        $passwordHash = $this->passwordHasher->hashPassword(new User($login), $password);

        return $this->store->transaction(function () use ($hash, $login, $passwordHash): ?string {
            $email = $this->store->inviteEmail($hash, lock: true);
            if (null === $email) {
                return 'invalid_link';
            }
            $error = $this->store->createAccount($login, $passwordHash, $email);
            if (null === $error) {
                $this->store->removeLink($hash);
            }

            return $error;
        });
    }

    public function bindEmail(string $login, string $address): ?string
    {
        $email = AccountInput::email($address);

        return null === $email ? 'invalid_email' : $this->store->bindEmail($login, $email);
    }

    public function requestRecovery(string $address, string $client): bool
    {
        $email = AccountInput::email($address);
        if (null === $email) {
            return false;
        }
        $this->store->discardExpiredRecoveryJobs();
        if ($this->mailer->isConfigured()) {
            $this->store->enqueueRecovery($email, $client);
        }

        return true;
    }

    public function deliverNextRecovery(): ?bool
    {
        $token = bin2hex(random_bytes(32));
        $hash = hash('sha256', $token);
        $job = $this->store->transaction(function () use ($hash): ?array {
            $job = $this->store->takeRecovery();
            if ([] !== $job && null !== $job) {
                $this->store->addLink($hash, 'reset', null, (int) $job['id'], self::RESET_SECONDS);
            }

            return $job;
        });

        if (null === $job) {
            return null;
        }
        if ([] === $job) {
            return true;
        }
        // A password change holding the account lock can delay the claim past the deadline.
        if (!$this->store->isRecoveryFresh($job['requested_at'])) {
            $this->store->removeLink($hash);

            return true;
        }
        if (!$this->mailer->send($job['email'], 'reset', $token)) {
            $this->store->removeLink($hash);

            return false;
        }

        return true;
    }

    public function discardExpiredData(): void
    {
        $this->store->discardExpiredData();
    }

    public function canReset(#[\SensitiveParameter] string $token): bool
    {
        return null !== $this->store->resetUser(AccountInput::tokenHash($token));
    }

    public function reset(#[\SensitiveParameter] string $token, #[\SensitiveParameter] string $password, #[\SensitiveParameter] string $confirmation): ?string
    {
        $hash = AccountInput::tokenHash($token);
        $userId = $this->store->resetUser($hash);
        if (null === $userId) {
            return 'invalid_link';
        }
        if (null !== $error = AccountInput::passwordError($password, $confirmation)) {
            return $error;
        }

        return $this->store->transaction(function () use ($hash, $userId, $password): ?string {
            $login = $this->store->lockUserById($userId);
            if (null === $login || $userId !== $this->store->resetUser($hash)) {
                return 'invalid_link';
            }
            $this->changePassword($userId, $login, $password);

            return null;
        });
    }

    public function resetByOperator(string $login, #[\SensitiveParameter] string $password, #[\SensitiveParameter] string $confirmation): ?string
    {
        if (null !== $error = AccountInput::passwordError($password, $confirmation)) {
            return $error;
        }

        return $this->store->transaction(function () use ($login, $password): ?string {
            $userId = $this->store->lockUserByLogin($login);
            if (null === $userId) {
                return 'account_missing';
            }
            $this->changePassword($userId, $login, $password);

            return null;
        });
    }

    private function changePassword(int $userId, string $login, #[\SensitiveParameter] string $password): void
    {
        $hash = $this->passwordHasher->hashPassword(new User($login), $password);
        $this->store->changePassword($userId, $hash);
    }
}

