<?php

namespace App\Account;

use App\Database\Sql;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;

final class AccountStore
{
    public function __construct(private Connection $db)
    {
    }

    private function now(): string
    {
        return Sql::isMysql($this->db) ? 'CURRENT_TIMESTAMP(6)' : 'clock_timestamp()';
    }

    private function recoveryCutoff(): string
    {
        return $this->now().(Sql::isMysql($this->db) ? ' - INTERVAL 15 MINUTE' : " - INTERVAL '15 minutes'");
    }

    private function unixMicroseconds(string $timestamp): string
    {
        return Sql::isMysql($this->db)
            ? "TIMESTAMPDIFF(MICROSECOND, '1970-01-01 00:00:00', $timestamp)"
            : "(EXTRACT(EPOCH FROM $timestamp) * 1000000)::bigint";
    }

    private function timestampParameter(): string
    {
        return Sql::isMysql($this->db) ? 'CAST(? AS DATETIME(6))' : 'CAST(? AS TIMESTAMP WITH TIME ZONE)';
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
        $insert = 'INSERT INTO app_user (login, password, email) VALUES (?, ?, ?)';
        if (!Sql::isMysql($this->db)) {
            $insert .= ' ON CONFLICT DO NOTHING';
        }
        try {
            if (0 !== $this->db->executeStatement($insert, [$login, $passwordHash, $email])) {
                return null;
            }
        } catch (UniqueConstraintViolationException) {
            // MySQL leaves the transaction usable after the failed INSERT.
        }

        return $this->emailInUse($email) ? 'invalid_link' : 'login_taken';
    }

    public function inviteEmail(?string $hash, bool $lock = false): ?string
    {
        if (null === $hash) {
            return null;
        }
        $now = $this->now();
        $email = $this->db->fetchOne("SELECT l.email FROM account_link l WHERE token_hash = ? AND purpose = 'invite'
            AND expires_at > $now AND NOT EXISTS (SELECT 1 FROM app_user u WHERE u.email = l.email)"
            .($lock ? ' FOR UPDATE OF l' : ''), [$hash]);

        return false === $email ? null : $email;
    }

    public function resetUser(?string $hash): ?int
    {
        if (null === $hash) {
            return null;
        }
        $now = $this->now();
        $id = $this->db->fetchOne("SELECT user_id FROM account_link WHERE token_hash = ? AND purpose = 'reset'
            AND expires_at > $now", [$hash]);

        return false === $id ? null : (int) $id;
    }

    public function lockUserById(int $userId): ?string
    {
        $login = $this->db->fetchOne('SELECT login FROM app_user WHERE id = ?'.Sql::writeLock($this->db), [$userId]);

        return false === $login ? null : $login;
    }

    public function lockUserByLogin(string $login): ?int
    {
        $id = $this->db->fetchOne('SELECT id FROM app_user WHERE login = ?'.Sql::writeLock($this->db), [$login]);

        return false === $id ? null : (int) $id;
    }

    public function changePassword(int $userId, #[\SensitiveParameter] string $hash): void
    {
        $this->db->executeStatement('UPDATE app_user SET password = ?, api_token_hash = NULL, password_changed_us = '
            .$this->unixMicroseconds($this->now()).' WHERE id = ?', [$hash, $userId]);
        $this->db->delete('account_link', ['user_id' => $userId]);
    }

    public function addLink(string $hash, string $purpose, ?string $email, ?int $userId, int $seconds): void
    {
        $expiry = $this->now().(Sql::isMysql($this->db) ? ' + INTERVAL ? SECOND' : ' + make_interval(secs => ?)');
        $this->db->executeStatement('INSERT INTO account_link (token_hash, purpose, email, user_id, expires_at)
            VALUES (?, ?, ?, ?, '.$expiry.')', [$hash, $purpose, $email, $userId, $seconds]);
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
            $upsert = Sql::isMysql($this->db)
                ? ' ON DUPLICATE KEY UPDATE requested_at = CURRENT_TIMESTAMP(6)'
                : ' ON CONFLICT (email) DO UPDATE SET requested_at = clock_timestamp()';
            $this->db->executeStatement('INSERT INTO account_recovery_job (email) VALUES (?)'.$upsert, [$email]);
        });
    }

    private function allowRecovery(int $bucket, string $key, int $limit): bool
    {
        $hash = hash('sha256', $key);
        if (Sql::isMysql($this->db)) {
            $this->db->executeStatement('INSERT INTO account_recovery_rate (bucket, key_hash, attempts)
                VALUES (?, ?, 0) ON DUPLICATE KEY UPDATE attempts = account_recovery_rate.attempts', [$bucket, $hash]);

            return 0 !== $this->db->executeStatement('UPDATE account_recovery_rate SET attempts = attempts + 1
                WHERE bucket = ? AND key_hash = ? AND attempts < ?', [$bucket, $hash, $limit]);
        }

        return false !== $this->db->fetchOne('INSERT INTO account_recovery_rate AS rate (bucket, key_hash, attempts)
            VALUES (?, ?, 1)
            ON CONFLICT (bucket, key_hash) DO UPDATE SET attempts = rate.attempts + 1
            WHERE rate.attempts < ? RETURNING attempts', [$bucket, $hash, $limit]);
    }

    public function takeRecovery(): ?array
    {
        $job = $this->db->fetchAssociative('SELECT email, requested_at FROM account_recovery_job
            WHERE requested_at > '.$this->recoveryCutoff().'
            ORDER BY requested_at LIMIT 1 FOR UPDATE SKIP LOCKED');
        if (false === $job) {
            return null;
        }

        $this->db->delete('account_recovery_job', ['email' => $job['email']]);
        $user = $this->db->fetchAssociative(
            'SELECT id, email FROM app_user WHERE email = ? AND (password_changed_us IS NULL OR password_changed_us < '
            .$this->unixMicroseconds($this->timestampParameter()).')'.Sql::writeLock($this->db),
            [$job['email'], $job['requested_at']],
        );

        return false === $user ? [] : $user + ['requested_at' => $job['requested_at']];
    }

    public function isRecoveryFresh(string $requestedAt): bool
    {
        return false !== $this->db->fetchOne(
            'SELECT 1 WHERE '.$this->timestampParameter().' > '.$this->recoveryCutoff(),
            [$requestedAt],
        );
    }

    public function discardExpiredRecoveryJobs(): void
    {
        $expired = 'SELECT email FROM account_recovery_job WHERE requested_at <= '.$this->recoveryCutoff().' FOR UPDATE SKIP LOCKED';
        if (Sql::isMysql($this->db)) {
            $this->db->transactional(function () use ($expired): void {
                $emails = $this->db->fetchFirstColumn($expired);
                if ([] !== $emails) {
                    $this->db->executeStatement('DELETE FROM account_recovery_job WHERE email IN (?)', [$emails], [ArrayParameterType::STRING]);
                }
            });

            return;
        }

        $this->db->executeStatement('DELETE FROM account_recovery_job WHERE email IN ('.$expired.')');
    }

    public function discardExpiredData(): void
    {
        $this->discardExpiredRecoveryJobs();
        $this->db->executeStatement('DELETE FROM account_link WHERE expires_at <= '.$this->now());
        $this->db->executeStatement('DELETE FROM account_recovery_rate WHERE bucket < ?', [intdiv(time(), 900) - 1]);
    }
}

