<?php

namespace App\Account;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;

final class AccountStore
{
    private const RECOVERY_LIFETIME = "INTERVAL '15 minutes'";

    public function __construct(private Connection $db)
    {
    }

    public function transaction(callable $action): mixed
    {
        return $this->db->transactional($action);
    }

    public function emailInUse(string $email): bool
    {
        return false !== $this->db->fetchOne('SELECT 1 FROM app_user WHERE email = ?', [$email]);
    }

    public function bindEmail(string $login, string $address): ?string
    {
        try {
            $updated = $this->db->executeStatement('UPDATE app_user SET email = ? WHERE login = ? AND email IS NULL', [$address, $login]);
        } catch (UniqueConstraintViolationException) {
            return 'email_in_use';
        }

        if (0 !== $updated) {
            return null;
        }

        return false === $this->db->fetchOne('SELECT 1 FROM app_user WHERE login = ?', [$login])
            ? 'account_missing'
            : 'email_already_bound';
    }

    public function createAccount(string $login, #[\SensitiveParameter] string $passwordHash, string $email): ?string
    {
        $id = $this->db->fetchOne('INSERT INTO app_user (login, password, email) VALUES (?, ?, ?)
            ON CONFLICT DO NOTHING RETURNING id', [$login, $passwordHash, $email]);
        if (false !== $id) {
            return null;
        }

        return $this->emailInUse($email) ? 'invalid_link' : 'login_taken';
    }

    public function inviteEmail(?string $hash, bool $lock = false): ?string
    {
        if (null === $hash) {
            return null;
        }
        $email = $this->db->fetchOne("SELECT l.email FROM account_link l WHERE token_hash = ? AND purpose = 'invite'
            AND expires_at > clock_timestamp() AND NOT EXISTS (SELECT 1 FROM app_user u WHERE u.email = l.email)"
            .($lock ? ' FOR UPDATE OF l' : ''), [$hash]);

        return false === $email ? null : $email;
    }

    public function resetUser(?string $hash): ?int
    {
        if (null === $hash) {
            return null;
        }
        $id = $this->db->fetchOne("SELECT user_id FROM account_link WHERE token_hash = ? AND purpose = 'reset'
            AND expires_at > clock_timestamp()", [$hash]);

        return false === $id ? null : (int) $id;
    }

    public function lockUserById(int $userId): ?string
    {
        $login = $this->db->fetchOne('SELECT login FROM app_user WHERE id = ? FOR NO KEY UPDATE', [$userId]);

        return false === $login ? null : $login;
    }

    public function lockUserByLogin(string $login): ?int
    {
        $id = $this->db->fetchOne('SELECT id FROM app_user WHERE login = ? FOR NO KEY UPDATE', [$login]);

        return false === $id ? null : (int) $id;
    }

    public function changePassword(int $userId, #[\SensitiveParameter] string $hash): void
    {
        $this->db->executeStatement('UPDATE app_user SET password = ?, api_token_hash = NULL,
            password_changed_us = (EXTRACT(EPOCH FROM clock_timestamp()) * 1000000)::bigint WHERE id = ?', [$hash, $userId]);
        $this->db->delete('account_link', ['user_id' => $userId]);
    }

    public function addLink(string $hash, string $purpose, ?string $email, ?int $userId, int $seconds): void
    {
        $this->db->executeStatement('INSERT INTO account_link (token_hash, purpose, email, user_id, expires_at)
            VALUES (?, ?, ?, ?, clock_timestamp() + make_interval(secs => ?))', [$hash, $purpose, $email, $userId, $seconds]);
    }

    public function removeLink(string $hash): void
    {
        $this->db->delete('account_link', ['token_hash' => $hash]);
    }

    public function enqueueRecovery(string $email, string $client): void
    {
        $bucket = intdiv(time(), 900);
        $this->db->executeStatement('DELETE FROM account_recovery_rate WHERE bucket < ?', [$bucket - 1]);
        $this->db->transactional(function () use ($email, $client, $bucket): void {
            if (!$this->allowRecovery($bucket, 'client:'.$client, 60) || !$this->allowRecovery($bucket, 'email:'.$email, 3)) {
                return;
            }

            // Queue every accepted address. Only the worker looks up the account.
            $this->db->executeStatement('INSERT INTO account_recovery_job (email) VALUES (?)
                ON CONFLICT (email) DO UPDATE SET requested_at = clock_timestamp()', [$email]);
        });
    }

    private function allowRecovery(int $bucket, string $key, int $limit): bool
    {
        return false !== $this->db->fetchOne('INSERT INTO account_recovery_rate AS rate (bucket, key_hash, attempts)
            VALUES (?, ?, 1)
            ON CONFLICT (bucket, key_hash) DO UPDATE SET attempts = rate.attempts + 1
            WHERE rate.attempts < ? RETURNING attempts', [$bucket, hash('sha256', $key), $limit]);
    }

    public function takeRecovery(): ?array
    {
        $job = $this->db->fetchAssociative('SELECT email, requested_at FROM account_recovery_job
            WHERE requested_at > clock_timestamp() - '.self::RECOVERY_LIFETIME.'
            ORDER BY requested_at LIMIT 1 FOR UPDATE SKIP LOCKED');
        if (false === $job) {
            return null;
        }

        $this->db->delete('account_recovery_job', ['email' => $job['email']]);
        $user = $this->db->fetchAssociative('SELECT id, email FROM app_user WHERE email = ?
            AND (password_changed_us IS NULL OR password_changed_us <
                (EXTRACT(EPOCH FROM CAST(? AS TIMESTAMP WITH TIME ZONE)) * 1000000)::bigint)
            FOR NO KEY UPDATE', [$job['email'], $job['requested_at']]);

        return false === $user ? [] : $user + ['requested_at' => $job['requested_at']];
    }

    public function isRecoveryFresh(string $requestedAt): bool
    {
        return false !== $this->db->fetchOne(
            'SELECT 1 WHERE CAST(? AS TIMESTAMP WITH TIME ZONE) > clock_timestamp() - '.self::RECOVERY_LIFETIME,
            [$requestedAt],
        );
    }

    public function discardExpiredRecoveryJobs(): void
    {
        $this->db->executeStatement('DELETE FROM account_recovery_job WHERE email IN (
            SELECT email FROM account_recovery_job
            WHERE requested_at <= clock_timestamp() - '.self::RECOVERY_LIFETIME.' FOR UPDATE SKIP LOCKED
        )');
    }

    public function discardExpiredData(): void
    {
        $this->discardExpiredRecoveryJobs();
        $this->db->executeStatement('DELETE FROM account_link WHERE expires_at <= clock_timestamp()');
        $this->db->executeStatement('DELETE FROM account_recovery_rate WHERE bucket < ?', [intdiv(time(), 900) - 1]);
    }
}

