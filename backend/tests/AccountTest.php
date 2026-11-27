<?php

namespace App\Tests;

use Doctrine\DBAL\Connection;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;

final class AccountTest extends WebTestCase
{
    private const PASSWORD = ' unique-password-for-testing ';

    private KernelBrowser $client;
    private Application $application;
    private Connection $connection;
    private string $loginPrefix;
    private array $createdLogins = [];

    protected function setUp(): void
    {
        $this->client = self::createClient();
        $this->application = new Application($this->client->getKernel());
        $this->connection = self::getContainer()->get(Connection::class);
        self::assertSame(['stasis_test', 'stasis_test'], $this->connection->fetchNumeric('SELECT current_database(), current_user'));
        $this->loginPrefix = 'account-test-'.bin2hex(random_bytes(8));

        $migration = new CommandTester($this->application->find('doctrine:migrations:migrate'));
        $migration->execute(['--no-interaction' => true, '--allow-no-migration' => true]);
        $migration->assertCommandIsSuccessful();
    }

    protected function tearDown(): void
    {
        foreach ($this->createdLogins as $login) {
            $this->connection->delete('app_user', ['login' => $login]);
        }

        parent::tearDown();
    }

    public function testCreatesAccountsWithHashedPasswordsAndRejectsDuplicateLogins(): void
    {
        $firstLogin = $this->loginPrefix.'-first';
        $secondLogin = $this->loginPrefix.'-second';
        $first = $this->createAccount($firstLogin);
        $first->assertCommandIsSuccessful();
        $this->createAccount($secondLogin)->assertCommandIsSuccessful();

        $duplicate = $this->createAccount($firstLogin, 'different-test-password');
        self::assertSame(Command::FAILURE, $duplicate->getStatusCode());
        self::assertStringContainsString('уже занят', $duplicate->getDisplay());

        foreach ([$firstLogin, $secondLogin] as $login) {
            $hash = $this->connection->fetchOne('SELECT password FROM app_user WHERE login = ?', [$login]);
            self::assertIsString($hash);
            self::assertTrue(password_verify(self::PASSWORD, $hash));
        }
        self::assertStringNotContainsString(trim(self::PASSWORD), $first->getDisplay());
    }

    public function testGuestAndInvalidCredentialsReceiveUnauthorized(): void
    {
        $this->client->request('GET', '/api/auth/me');
        self::assertResponseStatusCodeSame(401);

        $login = $this->loginPrefix.'-member';
        $this->createAccount($login)->assertCommandIsSuccessful();
        $this->logIn($this->client, $login, 'incorrect-password');
        self::assertResponseStatusCodeSame(401);
        self::assertSame(['error' => 'invalid_credentials'], $this->json($this->client));

        $this->logIn($this->client, $this->loginPrefix.'-unknown', self::PASSWORD);
        self::assertResponseStatusCodeSame(401);
        self::assertSame(['error' => 'invalid_credentials'], $this->json($this->client));

        $this->client->request('GET', '/api/auth/me');
        self::assertResponseStatusCodeSame(401);
    }

    public function testLoginAndLogoutRequireSessionCsrfTokens(): void
    {
        $login = $this->loginPrefix.'-member';
        $this->createAccount($login)->assertCommandIsSuccessful();
        $other = new KernelBrowser($this->client->getKernel());
        $otherTokens = $this->csrfTokens($other);

        $this->client->request('POST', '/api/auth/login', ['login' => $login, 'password' => self::PASSWORD]);
        self::assertResponseStatusCodeSame(403);
        $this->client->request('POST', '/api/auth/login', [
            'login' => $login,
            'password' => self::PASSWORD,
            '_csrf_token' => $otherTokens['login'],
        ]);
        self::assertResponseStatusCodeSame(403);
        $this->client->request('GET', '/api/auth/me');
        self::assertResponseStatusCodeSame(401);

        $this->logIn($this->client, $login, self::PASSWORD);
        self::assertResponseStatusCodeSame(200);
        $this->client->request('GET', '/api/auth/logout');
        self::assertResponseStatusCodeSame(405);
        $this->client->request('POST', '/api/auth/logout');
        self::assertResponseStatusCodeSame(403);
        $this->client->request('POST', '/api/auth/logout', ['_csrf_token' => $otherTokens['logout']]);
        self::assertResponseStatusCodeSame(403);
        $this->client->request('GET', '/api/auth/me');
        self::assertResponseStatusCodeSame(200);
    }

    public function testRefreshAndLogoutAffectOnlyTheCurrentSession(): void
    {
        $firstLogin = $this->loginPrefix.'-first';
        $secondLogin = $this->loginPrefix.'-second';
        $this->createAccount($firstLogin)->assertCommandIsSuccessful();
        $this->createAccount($secondLogin)->assertCommandIsSuccessful();
        $secondClient = new KernelBrowser($this->client->getKernel());

        $this->logIn($this->client, $firstLogin, self::PASSWORD);
        $firstUser = $this->assertUserResponse($this->client, $firstLogin);
        $this->logIn($secondClient, $secondLogin, self::PASSWORD);
        $secondUser = $this->assertUserResponse($secondClient, $secondLogin);
        self::assertNotSame($firstUser['id'], $secondUser['id']);

        foreach ([[$this->client, $firstUser], [$secondClient, $secondUser]] as [$browser, $user]) {
            $browser->request('GET', '/api/auth/me');
            self::assertSame($user, $this->assertUserResponse($browser, $user['login']));
        }

        $token = $this->csrfTokens($this->client)['logout'];
        $closedSession = new KernelBrowser($this->client->getKernel());
        foreach ($this->client->getCookieJar()->all() as $cookie) {
            $closedSession->getCookieJar()->set($cookie);
        }
        $this->client->request('POST', '/api/auth/logout', ['_csrf_token' => $token]);
        self::assertSame(204, $this->client->getResponse()->getStatusCode());

        $this->client->request('GET', '/api/auth/me');
        self::assertSame(401, $this->client->getResponse()->getStatusCode());
        $closedSession->request('GET', '/api/auth/me');
        self::assertSame(401, $closedSession->getResponse()->getStatusCode());

        $secondClient->request('GET', '/api/auth/me');
        self::assertSame($secondUser, $this->assertUserResponse($secondClient, $secondLogin));
    }

    private function createAccount(string $login, string $password = self::PASSWORD): CommandTester
    {
        $command = new CommandTester($this->application->find('stasis:user:create'));
        $command->setInputs([$password, $password]);
        if (Command::SUCCESS === $command->execute(['login' => $login])) {
            $this->createdLogins[] = $login;
        }

        return $command;
    }

    private function logIn(KernelBrowser $client, string $login, string $password): void
    {
        $token = $this->csrfTokens($client)['login'];
        $client->request('POST', '/api/auth/login', [
            'login' => $login,
            'password' => $password,
            '_csrf_token' => $token,
        ]);
    }

    private function csrfTokens(KernelBrowser $client): array
    {
        $client->request('GET', '/api/auth/csrf');
        self::assertSame(200, $client->getResponse()->getStatusCode());
        self::assertTrue($client->getResponse()->headers->hasCacheControlDirective('no-store'));

        return $this->json($client);
    }

    private function assertUserResponse(KernelBrowser $client, string $login): array
    {
        self::assertSame(200, $client->getResponse()->getStatusCode());
        $user = $this->json($client);
        self::assertIsInt($user['id']);
        self::assertSame(['id' => $user['id'], 'login' => $login], $user);

        return $user;
    }

    private function json(KernelBrowser $client): array
    {
        return json_decode($client->getResponse()->getContent(), true, flags: JSON_THROW_ON_ERROR);
    }
}
