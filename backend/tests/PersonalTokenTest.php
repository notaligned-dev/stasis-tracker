<?php

namespace App\Tests;

use Doctrine\DBAL\Connection;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;

final class PersonalTokenTest extends WebTestCase
{
    private const PASSWORD = 'token-test-account-password';

    private KernelBrowser $browser;
    private Application $application;
    private Connection $connection;
    private array $createdLogins = [];

    protected function setUp(): void
    {
        $this->browser = self::createClient();
        $this->application = new Application($this->browser->getKernel());
        $this->connection = self::getContainer()->get(Connection::class);
        self::assertSame(['stasis_test', 'stasis_test'], $this->connection->fetchNumeric('SELECT current_database(), current_user'));
        $this->command('doctrine:migrations:migrate', ['--no-interaction' => true, '--allow-no-migration' => true])->assertCommandIsSuccessful();
    }

    protected function tearDown(): void
    {
        foreach ($this->createdLogins as $login) {
            $this->connection->delete('app_user', ['login' => $login]);
        }

        parent::tearDown();
    }

    public function testIssueReplaceAndRevokeTokenForOneAccount(): void
    {
        $owner = $this->createAccount();
        $other = $this->createAccount();
        $agent = new KernelBrowser($this->browser->getKernel());

        $first = $this->issue($owner['login']);
        self::assertSame(hash('sha256', $first), $this->connection->fetchOne('SELECT api_token_hash FROM app_user WHERE id = ?', [$owner['id']]));
        $otherToken = $this->issue($other['login']);
        $this->requestAsAgent($agent, $first);
        self::assertSame(200, $agent->getResponse()->getStatusCode());
        self::assertSame($owner, $this->json($agent));
        self::assertTrue($agent->getResponse()->headers->hasCacheControlDirective('no-store'));
        self::assertFalse($agent->getResponse()->headers->has('Set-Cookie'));

        $this->requestAsAgent($agent);
        self::assertSame(401, $agent->getResponse()->getStatusCode());
        $replacement = $this->issue($owner['login']);
        self::assertTrue($first !== $replacement, 'Issuance must create a fresh token.');
        $this->assertRejected($agent, $first);
        $this->requestAsAgent($agent, $replacement);
        self::assertSame(200, $agent->getResponse()->getStatusCode());
        self::assertSame($owner, $this->json($agent));

        $revocation = $this->command('stasis:token:revoke', ['login' => $owner['login']]);
        $revocation->assertCommandIsSuccessful();
        self::assertFalse(str_contains($revocation->getDisplay(), $replacement), 'The revocation output contains the token.');
        self::assertNull($this->connection->fetchOne('SELECT api_token_hash FROM app_user WHERE id = ?', [$owner['id']]));
        $this->assertRejected($agent, $replacement);
        $this->requestAsAgent($agent, $otherToken);
        self::assertSame(200, $agent->getResponse()->getStatusCode());
        self::assertSame($other, $this->json($agent));
    }

    public function testExplicitBearerAndBrowserSessionUseIndependentCredentials(): void
    {
        $account = $this->createAccount();
        $owner = $this->createAccount();
        $token = $this->issue($owner['login']);
        $invalidToken = bin2hex(random_bytes(32));

        $this->browser->request('GET', '/api/auth/csrf');
        $csrf = $this->json($this->browser);
        $this->browser->request('POST', '/api/auth/login', [
            'login' => $account['login'],
            'password' => self::PASSWORD,
            '_csrf_token' => $csrf['login'],
        ]);
        self::assertResponseIsSuccessful();
        self::assertSame($account, $this->json($this->browser));

        $this->requestAsAgent($this->browser, $token);
        self::assertResponseIsSuccessful();
        self::assertSame($owner, $this->json($this->browser));
        $this->assertRejected($this->browser, $invalidToken);
        $this->browser->request('GET', '/api/auth/me', server: ['HTTP_AUTHORIZATION' => 'Bearer !']);
        self::assertResponseStatusCodeSame(401);
        $this->requestAsAgent($this->browser);
        self::assertResponseIsSuccessful();
        self::assertSame($account, $this->json($this->browser));

        $this->browser->request('GET', '/api/auth/csrf');
        $this->browser->request('POST', '/api/auth/logout', ['_csrf_token' => $this->json($this->browser)['logout']]);
        self::assertResponseStatusCodeSame(204);
        $this->requestAsAgent($this->browser, $token);
        self::assertResponseIsSuccessful();
        self::assertSame($owner, $this->json($this->browser));
        $this->requestAsAgent($this->browser);
        self::assertResponseStatusCodeSame(401);
    }

    public function testUnknownLoginCannotIssueOrRevokeToken(): void
    {
        $login = 'missing-'.bin2hex(random_bytes(8));
        foreach (['stasis:token:issue', 'stasis:token:revoke'] as $name) {
            $command = $this->command($name, ['login' => $login], separateStderr: true);
            self::assertSame(Command::FAILURE, $command->getStatusCode());
            self::assertSame('', $command->getDisplay());
            self::assertStringContainsString('Учётная запись не найдена', $command->getErrorOutput());
        }
    }

    private function createAccount(): array
    {
        $login = 'token-test-'.bin2hex(random_bytes(8));
        $command = new CommandTester($this->application->find('stasis:user:create'));
        $command->setInputs([self::PASSWORD, self::PASSWORD]);
        $command->execute(['login' => $login]);
        $command->assertCommandIsSuccessful();
        $this->createdLogins[] = $login;

        return ['id' => $this->connection->fetchOne('SELECT id FROM app_user WHERE login = ?', [$login]), 'login' => $login];
    }

    private function issue(string $login): string
    {
        $issued = $this->command('stasis:token:issue', ['login' => $login], separateStderr: true);
        $issued->assertCommandIsSuccessful();
        $token = trim($issued->getDisplay());
        self::assertTrue(1 === preg_match('/\A[0-9a-f]{64}\z/', $token), 'Issuance must output a 256-bit token.');
        self::assertSame('', $issued->getErrorOutput());

        return $token;
    }

    private function command(string $name, array $arguments, bool $separateStderr = false): CommandTester
    {
        $command = new CommandTester($this->application->find($name));
        $command->execute($arguments, ['interactive' => false, 'capture_stderr_separately' => $separateStderr]);

        return $command;
    }

    private function requestAsAgent(KernelBrowser $client, ?string $token = null): void
    {
        $client->request('GET', '/api/auth/me', server: null === $token ? [] : ['HTTP_AUTHORIZATION' => 'Bearer '.$token]);
    }

    private function assertRejected(KernelBrowser $client, string $token): void
    {
        $this->requestAsAgent($client, $token);
        $response = $client->getResponse();
        self::assertSame(401, $response->getStatusCode());
        self::assertFalse(str_contains($response->headers->get('WWW-Authenticate', '').$response->getContent(), $token), 'The API rejection contains the token.');
    }

    private function json(KernelBrowser $client): array
    {
        return json_decode($client->getResponse()->getContent(), true, flags: JSON_THROW_ON_ERROR);
    }
}
