<?php

namespace App\Tests;

use App\Entity\User;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;

final class ProjectTest extends WebTestCase
{
    private const PASSWORD = 'project-test-password';
    private const COLLECTION = '/api/projects';

    private KernelBrowser $browser;
    private Connection $connection;
    private array $accountIds = [];
    private array $projectIds = [];

    protected function setUp(): void
    {
        $this->browser = self::createClient();
        $this->connection = self::getContainer()->get(Connection::class);
        self::assertSame(['stasis_test', 'stasis_test'], $this->connection->fetchNumeric('SELECT current_database(), current_user'));

        $application = new Application($this->browser->getKernel());
        $migration = new CommandTester($application->find('doctrine:migrations:migrate'));
        $migration->execute(['--no-interaction' => true, '--allow-no-migration' => true]);
        $migration->assertCommandIsSuccessful();
    }

    protected function tearDown(): void
    {
        foreach ($this->projectIds as $id) {
            $this->connection->delete('project', ['id' => $id]);
        }
        foreach ($this->accountIds as $id) {
            $this->connection->delete('app_user', ['id' => $id]);
        }

        parent::tearDown();
    }

    public function testBearerAndSessionShareProjectsAndSessionWritesRequireCsrf(): void
    {
        [$id, $login, $token] = $this->createAccount();
        $bearer = ['HTTP_AUTHORIZATION' => 'Bearer '.$token];

        self::assertSame([], $this->request('GET', self::COLLECTION, 200, headers: $bearer));
        $project = $this->request('POST', self::COLLECTION, 201, ['name' => '  Локальный проект  '], $bearer);
        $this->projectIds[] = $project['id'];
        self::assertIsInt($project['id']);
        self::assertGreaterThan(0, $project['id']);
        self::assertSame(['id' => $project['id'], 'name' => 'Локальный проект', 'description' => '', 'ownerId' => $id], $project);
        self::assertFalse($this->browser->getResponse()->headers->has('Set-Cookie'));
        $detail = self::COLLECTION.'/'.$project['id'];

        $csrf = $this->signIn($login);
        self::assertSame([$project], $this->request('GET', self::COLLECTION, 200));
        self::assertSame($project, $this->request('GET', $detail, 200));

        self::assertSame(['error' => 'invalid_csrf_token'], $this->request('POST', self::COLLECTION, 403, ['name' => 'Без CSRF']));
        self::assertSame(['error' => 'invalid_csrf_token'], $this->request('PATCH', $detail, 403, ['description' => 'Не сохранить'], ['HTTP_X_CSRF_TOKEN' => 'invalid']));
        self::assertSame(['error' => 'unauthenticated'], $this->request('PATCH', $detail, 401, ['name' => 'Не сохранить'], ['HTTP_AUTHORIZATION' => 'Basic invalid']));
        self::assertSame($project, $this->request('GET', $detail, 200));

        $sessionHeaders = ['HTTP_X_CSRF_TOKEN' => $csrf];
        $description = "Первая строка\nВторая строка";
        $project['description'] = $description;
        self::assertSame($project, $this->request('PATCH', $detail, 200, ['description' => $description], $sessionHeaders));
        self::assertSame($project, $this->request('GET', $detail, 200, headers: $bearer));

        $project['name'] = 'Новое название';
        self::assertSame($project, $this->request('PATCH', $detail, 200, ['name' => $project['name']], $bearer));
        $second = $this->request('POST', self::COLLECTION, 201, ['name' => 'Второй проект', 'description' => 'Через сессию'], $sessionHeaders);
        $this->projectIds[] = $second['id'];
        self::assertSame('Через сессию', $second['description']);
        self::assertSame($id, $second['ownerId']);
        self::assertSame([$project, $second], $this->request('GET', self::COLLECTION, 200, headers: $bearer));
    }

    public function testGuestAndUnrelatedAccountCannotListReadOrUpdatePrivateProject(): void
    {
        [, , $token] = $this->createAccount();
        [, $otherLogin, $otherToken] = $this->createAccount();
        $owner = ['HTTP_AUTHORIZATION' => 'Bearer '.$token];
        $outsider = ['HTTP_AUTHORIZATION' => 'Bearer '.$otherToken];
        $project = $this->request('POST', self::COLLECTION, 201, ['name' => 'Закрытый проект'], $owner);
        $this->projectIds[] = $project['id'];
        $detail = self::COLLECTION.'/'.$project['id'];

        $this->request('GET', self::COLLECTION, 401);
        $this->request('POST', self::COLLECTION, 401, ['name' => 'Гость']);
        $this->request('GET', $detail, 401);
        $this->request('PATCH', $detail, 401, ['name' => 'Гость']);

        self::assertSame([], $this->request('GET', self::COLLECTION, 200, headers: $outsider));
        $missing = ['error' => 'project_not_found'];
        self::assertSame($missing, $this->request('GET', $detail, 404, headers: $outsider));
        self::assertSame($missing, $this->request('GET', self::COLLECTION.'/2147483647', 404, headers: $outsider));
        self::assertSame($missing, $this->request('PATCH', $detail, 404, ['name' => 'Другой токен'], $outsider));

        $csrf = $this->signIn($otherLogin);
        self::assertSame([], $this->request('GET', self::COLLECTION, 200));
        self::assertSame($missing, $this->request('GET', $detail, 404));
        self::assertSame($missing, $this->request('PATCH', $detail, 404, ['name' => 'Другая сессия'], ['HTTP_X_CSRF_TOKEN' => $csrf]));
        self::assertSame($project, $this->request('GET', $detail, 200, headers: $owner));
    }

    public function testInvalidProjectInputDoesNotChangeStoredDataOrOwnership(): void
    {
        [, , $token] = $this->createAccount();
        [$otherId] = $this->createAccount();
        $bearer = ['HTTP_AUTHORIZATION' => 'Bearer '.$token];

        foreach (['{ broken', '[]', '{}', '{"name":"  "}', '{"name":false}', '{"name":"test","description":null}', '{"name":"test","description":"\u0000"}', json_encode(['name' => str_repeat('я', 256)]), json_encode(['name' => 'test', 'ownerId' => $otherId])] as $invalid) {
            self::assertSame(['error' => 'invalid_project'], $this->request('POST', self::COLLECTION, 400, $invalid, $bearer));
        }
        self::assertSame([], $this->request('GET', self::COLLECTION, 200, headers: $bearer));

        $project = $this->request('POST', self::COLLECTION, 201, ['name' => str_repeat('я', 255), 'description' => 'Исходное'], $bearer);
        $this->projectIds[] = $project['id'];
        $detail = self::COLLECTION.'/'.$project['id'];
        foreach (['{}', '{"name":""}', '{"name":"Нельзя сохранить","description":123}', json_encode(['ownerId' => $otherId])] as $invalid) {
            self::assertSame(['error' => 'invalid_project'], $this->request('PATCH', $detail, 400, $invalid, $bearer));
        }
        self::assertSame($project, $this->request('GET', $detail, 200, headers: $bearer));
        $project['description'] = '';
        self::assertSame($project, $this->request('PATCH', $detail, 200, ['description' => ''], $bearer));
    }

    private function createAccount(): array
    {
        $login = 'project-test-'.bin2hex(random_bytes(8));
        $user = new User($login);
        $hasher = self::getContainer()->get(UserPasswordHasherInterface::class);
        $user->setPasswordHash($hasher->hashPassword($user, self::PASSWORD));
        $manager = self::getContainer()->get(EntityManagerInterface::class);
        $manager->persist($user);
        $manager->flush();

        $id = $user->getId();
        $this->accountIds[] = $id;
        $token = bin2hex(random_bytes(32));
        $this->connection->update('app_user', ['api_token_hash' => hash('sha256', $token)], ['id' => $id]);

        return [$id, $login, $token];
    }

    private function signIn(string $login): string
    {
        $csrf = $this->request('GET', '/api/auth/csrf', 200);
        $this->browser->request('POST', '/api/auth/login', [
            'login' => $login,
            'password' => self::PASSWORD,
            '_csrf_token' => $csrf['login'],
        ]);
        self::assertResponseStatusCodeSame(200);

        return $this->request('GET', '/api/auth/csrf', 200)['projects'];
    }

    private function request(string $method, string $path, int $status, array|string|null $body = null, array $headers = []): array
    {
        if (null !== $body) {
            $headers['CONTENT_TYPE'] = 'application/json';
        }
        $this->browser->request($method, $path, server: $headers, content: is_array($body) ? json_encode($body, JSON_THROW_ON_ERROR) : $body);
        self::assertResponseStatusCodeSame($status);
        self::assertTrue($this->browser->getResponse()->headers->hasCacheControlDirective('no-store'));

        return json_decode($this->browser->getResponse()->getContent(), true, flags: JSON_THROW_ON_ERROR);
    }
}
