<?php

namespace App\Tests;

use App\Account\AccountMailer;
use Doctrine\DBAL\Connection;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;

final class AccountAccessTest extends WebTestCase
{
    private KernelBrowser $client;
    private Application $console;
    private Connection $db;
    private string $login;

    protected function setUp(): void
    {
        $this->client = self::createClient();
        $this->client->disableReboot();
        $this->db = self::getContainer()->get(Connection::class);
        self::assertSame(['stasis_test', 'stasis_test'], TestDatabase::identity($this->db));
        $this->console = new Application($this->client->getKernel());
        $this->command('doctrine:migrations:migrate', ['--no-interaction' => true, '--allow-no-migration' => true])->assertCommandIsSuccessful();
        $this->login = 'access-'.bin2hex(random_bytes(6));
    }

    protected function tearDown(): void
    {
        if (isset($this->login)) {
            $this->db->delete('app_user', ['login' => $this->login]);
        }
        parent::tearDown();
    }

    public function testUnknownEmailAndUnavailableTokens(): void
    {
        $this->post('/api/auth/recovery/request', ['email' => $this->login.'@example.com']);
        self::assertResponseStatusCodeSame(202);
        self::assertSame(['status' => 'accepted'], $this->json());
        $this->post('/api/auth/recovery/check', ['token' => str_repeat('a', 64)]);
        self::assertResponseStatusCodeSame(404);
        self::assertSame(['error' => 'invalid_link'], $this->json());
        $this->post('/api/auth/invite/check', ['token' => str_repeat('a', 64)]);
        self::assertResponseStatusCodeSame(404);
        self::assertSame(['error' => 'invalid_link'], $this->json());
    }

    public function testOperatorBindsOnlyOnceAndChangesPassword(): void
    {
        $previous = ' previous test password ';
        $next = ' next test password ';
        $this->command('stasis:user:create', ['login' => $this->login], [$previous, $previous])->assertCommandIsSuccessful();
        $email = $this->login.'@example.com';
        $input = ['login' => $this->login, 'email' => strtoupper($email)];
        self::assertSame(Command::FAILURE, $this->command('stasis:user:bind-email', $input, ['no'])->getStatusCode());
        $this->command('stasis:user:bind-email', $input, ['yes'])->assertCommandIsSuccessful();
        self::assertSame(Command::FAILURE, $this->command('stasis:user:bind-email', [
            'login' => $this->login, 'email' => 'other-'.$email,
        ], ['yes'])->getStatusCode());
        self::assertSame($email, $this->db->fetchOne('SELECT email FROM app_user WHERE login = ?', [$this->login]));

        $this->logIn($previous);
        self::assertResponseIsSuccessful();
        self::assertSame(Command::INVALID, $this->command('stasis:user:reset-password', ['login' => $this->login], [$next, 'different'])->getStatusCode());
        $this->command('stasis:user:reset-password', ['login' => $this->login], [$next, $next])->assertCommandIsSuccessful();
        $this->client->request('GET', '/api/auth/me');
        self::assertResponseStatusCodeSame(401);
        $this->logIn($previous);
        self::assertResponseStatusCodeSame(401);
        $this->logIn($next);
        self::assertResponseIsSuccessful();
    }


    public function testInvitationKeepsItsAddressAndSurvivesInvalidInput(): void
    {
        $otherLogin = $this->login.'-existing';
        $this->command('stasis:user:create', ['login' => $otherLogin], ['seed pass', 'seed pass'])->assertCommandIsSuccessful();
        $token = bin2hex(random_bytes(32));
        $email = $this->login.'@example.com';
        $this->link($token, 'invite', $email);
        try {
            $this->client->request('POST', '/api/auth/invite/check', ['token' => $token]);
            self::assertResponseStatusCodeSame(403);
            $this->post('/api/auth/invite/check', ['token' => $token]);
            self::assertResponseIsSuccessful();
            self::assertSame(['email' => $email], $this->json());
            self::assertTrue($this->client->getResponse()->headers->hasCacheControlDirective('no-store'));
            self::assertSame('no-referrer', $this->client->getResponse()->headers->get('Referrer-Policy'));

            $payload = ['token' => $token, 'password' => 'new pass', 'confirmation' => 'new pass', 'email' => 'other@example.com'];
            $this->post('/api/auth/invite/register', $payload + ['login' => $otherLogin]);
            self::assertResponseStatusCodeSame(409);
            self::assertSame('login_taken', $this->json()['error']);
            $this->post('/api/auth/invite/register', ['confirmation' => 'mismatch'] + $payload + ['login' => $this->login]);
            self::assertResponseStatusCodeSame(422);
            $this->post('/api/auth/recovery/reset', $payload);
            self::assertResponseStatusCodeSame(404);
            $this->post('/api/auth/invite/register', $payload + ['login' => $this->login]);
            self::assertResponseStatusCodeSame(201);
            self::assertSame($email, $this->db->fetchOne('SELECT email FROM app_user WHERE login = ?', [$this->login]));

            $this->client->request('GET', '/api/auth/me');
            self::assertResponseStatusCodeSame(401);
            $this->post('/api/auth/invite/register', $payload + ['login' => $otherLogin]);
            self::assertResponseStatusCodeSame(404);
            $this->logIn('new pass');
            self::assertResponseIsSuccessful();

            $duplicate = $this->command('stasis:user:bind-email', ['login' => $otherLogin, 'email' => strtoupper($email)], ['yes']);
            self::assertSame(Command::FAILURE, $duplicate->getStatusCode());
            self::assertNull($this->db->fetchOne('SELECT email FROM app_user WHERE login = ?', [$otherLogin]));
        } finally {
            $this->db->delete('app_user', ['login' => $otherLogin]);
            $this->db->delete('account_link', ['email' => $email]);
        }
    }

    public function testRecoveryIsNeutralAndPasswordChangeInvalidatesAllCredentials(): void
    {
        $this->configureUnreachableSmtp();
        $password = 'before recovery';
        $this->command('stasis:user:create', ['login' => $this->login], [$password, $password])->assertCommandIsSuccessful();
        $email = $this->login.'@example.com';
        $this->command('stasis:user:bind-email', ['login' => $this->login, 'email' => $email], ['yes'])->assertCommandIsSuccessful();
        $userId = (int) $this->db->fetchOne('SELECT id FROM app_user WHERE login = ?', [$this->login]);
        $this->logIn($password);
        self::assertResponseIsSuccessful();
        $apiToken = trim($this->command('stasis:token:issue', ['login' => $this->login])->getDisplay());

        $this->post('/api/auth/recovery/request', ['email' => 'unknown-'.$email]);
        self::assertResponseStatusCodeSame(202);
        $unknown = $this->json();
        $this->post('/api/auth/recovery/request', ['email' => strtoupper($email)]);
        self::assertResponseStatusCodeSame(202);
        self::assertSame($unknown, $this->json());
        self::assertSame(1, (int) $this->db->fetchOne('SELECT count(*) FROM account_recovery_job WHERE email = ?', [$email]));

        $expired = bin2hex(random_bytes(32));
        $token = bin2hex(random_bytes(32));
        $parallel = bin2hex(random_bytes(32));
        $this->link($expired, 'reset', userId: $userId, expired: true);
        $this->link($token, 'reset', userId: $userId);
        $this->link($parallel, 'reset', userId: $userId);
        $this->post('/api/auth/recovery/check', ['token' => $expired]);
        self::assertResponseStatusCodeSame(404);
        $this->post('/api/auth/recovery/check', ['token' => $token]);
        self::assertResponseIsSuccessful();
        $payload = ['token' => $token, 'password' => 'after recovery', 'confirmation' => 'after recovery'];
        $this->post('/api/auth/recovery/reset', ['confirmation' => 'wrong'] + $payload);
        self::assertResponseStatusCodeSame(422);
        $this->post('/api/auth/recovery/reset', $payload);
        self::assertResponseIsSuccessful();
        $this->client->request('GET', '/api/auth/me');
        self::assertResponseStatusCodeSame(401);

        $this->client->request('GET', '/api/auth/me', server: ['HTTP_AUTHORIZATION' => 'Bearer '.$apiToken]);
        self::assertResponseStatusCodeSame(401);
        $this->post('/api/auth/recovery/reset', $payload);
        self::assertResponseStatusCodeSame(404);
        $this->post('/api/auth/recovery/check', ['token' => $parallel]);
        self::assertResponseStatusCodeSame(404);
        $this->command('stasis:mail:deliver-recovery', [])->assertCommandIsSuccessful();
        self::assertSame(0, (int) $this->db->fetchOne('SELECT count(*) FROM account_recovery_job WHERE email = ?', [$email]));
        $this->logIn($password);
        self::assertResponseStatusCodeSame(401);
        $this->logIn('after recovery');
        self::assertResponseIsSuccessful();
    }

    public function testUnreachableSmtpDoesNotReportDeliveryAndThrottleIsShared(): void
    {
        $this->configureUnreachableSmtp();
        $email = $this->login.'@example.com';
        $invite = $this->command('stasis:user:invite', ['email' => $email]);
        self::assertSame(Command::FAILURE, $invite->getStatusCode());
        self::assertStringNotContainsString('#invite=', $invite->getDisplay());
        self::assertFalse($this->db->fetchOne('SELECT 1 FROM account_link WHERE email = ?', [$email]));

        $this->command('stasis:user:create', ['login' => $this->login], ['valid test password', 'valid test password'])->assertCommandIsSuccessful();
        $this->command('stasis:user:bind-email', ['login' => $this->login, 'email' => $email], ['yes'])->assertCommandIsSuccessful();
        $userId = (int) $this->db->fetchOne('SELECT id FROM app_user WHERE login = ?', [$this->login]);
        for ($i = 0; $i < 3; ++$i) {
            $this->post('/api/auth/recovery/request', ['email' => $email]);
            self::assertResponseStatusCodeSame(202);
        }
        self::assertSame(Command::FAILURE, $this->command('stasis:mail:deliver-recovery', [])->getStatusCode());
        self::assertFalse($this->db->fetchOne('SELECT 1 FROM account_link WHERE user_id = ?', [$userId]));
        $this->post('/api/auth/recovery/request', ['email' => strtoupper($email)]);
        self::assertResponseStatusCodeSame(202);
        self::assertFalse($this->db->fetchOne('SELECT 1 FROM account_recovery_job WHERE email = ?', [$email]));

        $this->post('/api/auth/recovery/request', ['email' => 'invalid-address']);
        self::assertResponseStatusCodeSame(422);
        $this->logIn('valid test password');
        self::assertResponseIsSuccessful();
    }


    public function testDefaultInstallationDoesNotStoreKnownOrUnknownRecoveryAddresses(): void
    {
        $email = $this->login.'@example.com';
        $unknown = 'unknown-'.$email;
        $password = 'test password without smtp';
        $this->command('stasis:user:create', ['login' => $this->login], [$password, $password])->assertCommandIsSuccessful();
        $this->command('stasis:user:bind-email', ['login' => $this->login, 'email' => $email], ['yes'])->assertCommandIsSuccessful();

        $expired = 'expired-'.$email;
        $fresh = 'fresh-'.$email;
        $now = new \DateTimeImmutable('now', new \DateTimeZone('UTC'));
        $this->db->insert('account_recovery_job', ['email' => $expired, 'requested_at' => $now->modify('-16 minutes')->format('Y-m-d H:i:s.u')]);
        $this->db->insert('account_recovery_job', ['email' => $fresh, 'requested_at' => $now->format('Y-m-d H:i:s.u')]);

        $this->post('/api/auth/recovery/request', ['email' => strtoupper($email)]);
        self::assertResponseStatusCodeSame(202);
        $knownResponse = $this->json();
        $this->post('/api/auth/recovery/request', ['email' => $unknown]);
        self::assertResponseStatusCodeSame(202);
        self::assertSame(['status' => 'accepted'], $knownResponse);
        self::assertSame($knownResponse, $this->json());
        self::assertSame(0, (int) $this->db->fetchOne(
            'SELECT count(*) FROM account_recovery_job WHERE email IN (?, ?)', [$email, $unknown],
        ));

        self::assertFalse($this->db->fetchOne('SELECT 1 FROM account_recovery_job WHERE email = ?', [$expired]));
        self::assertNotFalse($this->db->fetchOne('SELECT 1 FROM account_recovery_job WHERE email = ?', [$fresh]));
        $this->db->delete('account_recovery_job', ['email' => $fresh]);
        $this->logIn($password);
        self::assertResponseIsSuccessful();
    }

    public function testMalformedSmtpConfigurationDoesNotQueue(): void
    {
        self::getContainer()->set(AccountMailer::class, new AccountMailer(
            'smtp://user@:1025', 'tracker@example.com', 'http://127.0.0.1:8089/',
        ));
        $email = $this->login.'@example.com';
        $this->post('/api/auth/recovery/request', ['email' => $email]);
        self::assertResponseStatusCodeSame(202);
        self::assertFalse($this->db->fetchOne('SELECT 1 FROM account_recovery_job WHERE email = ?', [$email]));
    }

    private function configureUnreachableSmtp(): void
    {
        self::getContainer()->set(AccountMailer::class, new AccountMailer(
            'smtp://127.0.0.1:1?auto_tls=false', 'tracker@example.com', 'http://127.0.0.1:8089/',
        ));
    }

    private function link(#[\SensitiveParameter] string $token, string $purpose, ?string $email = null, ?int $userId = null, bool $expired = false): void
    {
        $this->db->insert('account_link', [
            'token_hash' => hash('sha256', $token),
            'purpose' => $purpose,
            'email' => $email,
            'user_id' => $userId,
            'expires_at' => gmdate('c', time() + ($expired ? -60 : 3600)),
        ]);
    }


    private function command(string $name, array $arguments, array $answers = []): CommandTester
    {
        $tester = new CommandTester($this->console->find($name));
        $tester->setInputs($answers);
        $tester->execute($arguments);

        return $tester;
    }

    private function logIn(string $password): void
    {
        $this->client->request('GET', '/api/auth/csrf');
        $this->client->request('POST', '/api/auth/login', [
            'login' => $this->login, 'password' => $password, '_csrf_token' => $this->json()['login'],
        ]);
    }

    private function post(string $path, array $parameters): void
    {
        $this->client->request('GET', '/api/auth/csrf');
        $token = $this->json()['accountAccess'] ?? 'not-implemented';
        $this->client->request('POST', $path, $parameters + ['_csrf_token' => $token]);
    }

    private function json(): array
    {
        return json_decode($this->client->getResponse()->getContent(), true, flags: JSON_THROW_ON_ERROR);
    }
}

