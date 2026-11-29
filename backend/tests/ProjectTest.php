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
    private array $taskIds = [];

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
        foreach ($this->taskIds as $id) {
            $this->connection->delete('task', ['id' => $id]);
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

    public function testProjectAccessMatrixAndRevocationForExistingSessionAndToken(): void
    {
        [$ownerId, $ownerLogin, $ownerToken] = $this->createAccount();
        [$memberId, $memberLogin, $memberToken] = $this->createAccount();
        [, $outsiderLogin, $outsiderToken] = $this->createAccount();
        $owner = ['HTTP_AUTHORIZATION' => 'Bearer '.$ownerToken];
        $member = ['HTTP_AUTHORIZATION' => 'Bearer '.$memberToken];
        $outsider = ['HTTP_AUTHORIZATION' => 'Bearer '.$outsiderToken];
        $ownerEntry = ['id' => $ownerId, 'login' => $ownerLogin, 'role' => 'owner'];
        $memberEntry = ['id' => $memberId, 'login' => $memberLogin, 'role' => 'member'];

        $project = $this->request('POST', self::COLLECTION, 201, ['name' => 'Совместный проект'], $owner);
        $this->projectIds[] = $project['id'];
        $otherProject = $this->request('POST', self::COLLECTION, 201, ['name' => 'Другой проект'], $outsider);
        $this->projectIds[] = $otherProject['id'];
        $detail = self::COLLECTION.'/'.$project['id'];
        $roster = $detail.'/members';
        $memberPath = $roster.'/'.$memberId;
        $invite = ['login' => $memberLogin];
        $change = ['description' => 'Общее описание'];
        $missing = ['error' => 'project_not_found'];

        $this->request('GET', $roster, 401);
        $this->request('POST', $roster, 401, $invite);
        $this->request('DELETE', $memberPath, 401);
        self::assertSame([$project], $this->request('GET', self::COLLECTION, 200, headers: $owner));
        self::assertSame($project, $this->request('GET', $detail, 200, headers: $owner));
        self::assertSame([$ownerEntry], $this->request('GET', $roster, 200, headers: $owner));
        self::assertSame([], $this->request('GET', self::COLLECTION, 200, headers: $member));
        self::assertSame($missing, $this->request('GET', $detail, 404, headers: $member));
        self::assertSame($missing, $this->request('GET', $roster, 404, headers: $member));

        self::assertSame([$otherProject], $this->request('GET', self::COLLECTION, 200, headers: $outsider));
        self::assertSame($missing, $this->request('GET', $roster, 404, headers: $outsider));
        self::assertSame($missing, $this->request('POST', $roster, 404, ['login' => 'unknown'], $outsider));
        self::assertSame($missing, $this->request('DELETE', $memberPath, 404, headers: $outsider));
        $otherRoster = self::COLLECTION.'/'.$otherProject['id'].'/members';
        self::assertSame($missing, $this->request('POST', $otherRoster, 404, $invite, $owner));
        self::assertSame($missing, $this->request('DELETE', $otherRoster.'/'.$memberId, 404, headers: $owner));

        $this->signIn($memberLogin);
        self::assertSame($memberEntry, $this->request('POST', $roster, 200, $invite, $owner));
        self::assertSame($memberEntry, $this->request('POST', $roster, 200, $invite, $owner));
        $project = array_replace($project, $change);
        self::assertSame($project, $this->request('PATCH', $detail, 200, $change, $owner));
        foreach ([[], $member] as $credentials) {
            self::assertSame([$project], $this->request('GET', self::COLLECTION, 200, headers: $credentials));
            self::assertSame($project, $this->request('GET', $detail, 200, headers: $credentials));
            self::assertSame([$ownerEntry, $memberEntry], $this->request('GET', $roster, 200, headers: $credentials));
        }
        self::assertSame($missing, $this->request('PATCH', $detail, 404, ['name' => 'Запрещено'], $member));
        self::assertSame($missing, $this->request('POST', $roster, 404, ['login' => $outsiderLogin], $member));
        self::assertSame($missing, $this->request('DELETE', $memberPath, 404, headers: $member));

        self::assertSame(['id' => $memberId], $this->request('DELETE', $memberPath, 200, headers: $owner));
        self::assertSame(['id' => $memberId], $this->request('DELETE', $memberPath, 200, headers: $owner));
        foreach ([[], $member] as $credentials) {
            self::assertSame(['id' => $memberId, 'login' => $memberLogin], $this->request('GET', '/api/auth/me', 200, headers: $credentials));
            self::assertSame([], $this->request('GET', self::COLLECTION, 200, headers: $credentials));
            self::assertSame($missing, $this->request('GET', $detail, 404, headers: $credentials));
            self::assertSame($missing, $this->request('GET', $roster, 404, headers: $credentials));
        }
        self::assertSame([$ownerEntry], $this->request('GET', $roster, 200, headers: $owner));
        self::assertSame($project, $this->request('GET', $detail, 200, headers: $owner));
    }

    public function testMembershipWritesRequireCsrfAndPreserveOwner(): void
    {
        [$ownerId, $ownerLogin, $ownerToken] = $this->createAccount();
        [$memberId, $memberLogin] = $this->createAccount();
        $owner = ['HTTP_AUTHORIZATION' => 'Bearer '.$ownerToken];
        $project = $this->request('POST', self::COLLECTION, 201, ['name' => 'Проект владельца'], $owner);
        $this->projectIds[] = $project['id'];
        $detail = self::COLLECTION.'/'.$project['id'];
        $roster = $detail.'/members';
        $memberPath = $roster.'/'.$memberId;
        $csrf = ['HTTP_X_CSRF_TOKEN' => $this->signIn($ownerLogin)];
        $invite = ['login' => $memberLogin];

        self::assertSame(['error' => 'invalid_csrf_token'], $this->request('POST', $roster, 403, $invite));
        self::assertSame(['error' => 'invalid_csrf_token'], $this->request('DELETE', $memberPath, 403));
        self::assertSame(['error' => 'invalid_project_member'], $this->request('POST', $roster, 400, $invite + ['role' => 'owner'], $csrf));
        self::assertSame(['error' => 'user_not_found'], $this->request('POST', $roster, 404, ['login' => 'missing-'.bin2hex(random_bytes(8))], $csrf));
        self::assertSame(['error' => 'project_owner'], $this->request('POST', $roster, 409, ['login' => $ownerLogin], $csrf));
        self::assertSame(['error' => 'project_owner'], $this->request('DELETE', $roster.'/'.$ownerId, 409, headers: $csrf));

        self::assertSame(['id' => $memberId, 'login' => $memberLogin, 'role' => 'member'], $this->request('POST', $roster, 200, $invite, $csrf));
        self::assertSame(['id' => $memberId], $this->request('DELETE', $memberPath, 200, headers: $csrf));
        self::assertSame([['id' => $ownerId, 'login' => $ownerLogin, 'role' => 'owner']], $this->request('GET', $roster, 200));
        self::assertSame($project, $this->request('GET', $detail, 200));
        $project['description'] = 'Владелец сохранил права';
        self::assertSame($project, $this->request('PATCH', $detail, 200, ['description' => $project['description']], $csrf));
    }

    public function testBoardRolesAndBoardScopedTasks(): void
    {
        [, $ownerLogin, $ownerToken] = $this->createAccount();
        [$memberId, $memberLogin, $memberToken] = $this->createAccount();
        [, , $outsiderToken] = $this->createAccount();
        $owner = ['HTTP_AUTHORIZATION' => 'Bearer '.$ownerToken];
        $member = ['HTTP_AUTHORIZATION' => 'Bearer '.$memberToken];
        $outsider = ['HTTP_AUTHORIZATION' => 'Bearer '.$outsiderToken];
        $project = $this->createProjectForBoard($owner);
        $otherProject = $this->createProjectForBoard($owner);
        $this->request('POST', $project.'/members', 200, ['login' => $memberLogin], $owner);

        $board = $this->request('GET', $project.'/board', 200, headers: $owner);
        self::assertSame((int) basename($project), $board['projectId']);
        self::assertSame(['К работе', 'В работе', 'Готово'], array_column($board['sections'], 'name'));
        self::assertSame([[], [], []], array_column($board['sections'], 'tasks'));
        self::assertSame($board, $this->request('GET', $project.'/board', 200, headers: $member));
        $this->request('GET', $project.'/board', 401);

        $sections = $project.'/sections';
        $tasks = $project.'/tasks';
        $otherBoard = $this->request('GET', $otherProject.'/board', 200, headers: $owner);
        $foreignSection = $otherBoard['sections'][0]['id'];
        $draft = ['name' => 'Обзор', 'description' => "Строка 1\nСтрока 2"];
        self::assertSame(['error' => 'section_not_found'], $this->request('POST', $tasks, 404, $draft + ['sectionId' => $foreignSection], $owner));
        $this->request('PATCH', $sections.'/'.$foreignSection, 404, ['name' => 'Из другого проекта'], $owner);
        $this->request('POST', $sections, 404, ['name' => 'Запрещено'], $member);
        $this->request('PATCH', $sections.'/'.$board['sections'][0]['id'], 404, ['name' => 'Запрещено'], $member);

        $column = $this->request('POST', $sections, 201, ['name' => '  Проверка  '], $owner);
        self::assertIsInt($column['id']);
        self::assertSame('Проверка', $column['name']);
        $sectionId = $column['id'];
        $section = $sections.'/'.$sectionId;
        self::assertSame(['id' => $sectionId, 'name' => 'Ревью'], $this->request('PATCH', $section, 200, ['name' => 'Ревью'], $owner));
        $this->request('POST', $tasks, 400, $draft + ['sectionId' => (string) $sectionId], $member);
        $task = $this->request('POST', $tasks, 201, $draft + ['sectionId' => $sectionId], $member);
        $this->taskIds[] = $task['id'];
        self::assertIsInt($task['id']);
        self::assertSame(['id' => $task['id'], ...$draft, 'sectionId' => $sectionId, 'position' => 0], $task);
        $nextTask = $this->request('POST', $tasks, 201, ['name' => 'Дальше', 'sectionId' => $sectionId], $owner);
        $this->taskIds[] = $nextTask['id'];
        self::assertSame(1, $nextTask['position']);
        self::assertSame('', $nextTask['description']);
        $taskPath = $tasks.'/'.$task['id'];

        $this->request('GET', $otherProject.'/tasks/'.$task['id'], 404, headers: $owner);
        $this->request('PATCH', $otherProject.'/tasks/'.$task['id'], 404, ['name' => 'Запрещено'], $owner);
        $this->request('PATCH', $taskPath, 400, ['sectionId' => $foreignSection], $member);
        $task['name'] = 'Завершить обзор';
        self::assertSame($task, $this->request('PATCH', $taskPath, 200, ['name' => $task['name']], $owner));
        $task['description'] = '';
        self::assertSame($task, $this->request('PATCH', $taskPath, 200, ['description' => ''], $member));
        self::assertSame($task, $this->request('GET', $taskPath, 200, headers: $owner));
        $board['sections'][] = ['id' => $sectionId, 'name' => 'Ревью', 'tasks' => [$task, $nextTask]];
        self::assertSame($board, $this->request('GET', $project.'/board', 200, headers: $member));

        $privateRequests = [
            ['GET', $project, null], ['GET', $project.'/board', null], ['GET', $taskPath, null],
            ['POST', $sections, ['name' => 'Запрещено']], ['PATCH', $section, ['name' => 'Запрещено']],
            ['POST', $tasks, $draft + ['sectionId' => $sectionId]], ['PATCH', $taskPath, ['name' => 'Запрещено']],
        ];
        foreach ($privateRequests as [$method, $path, $body]) {
            self::assertSame(['error' => 'project_not_found'], $this->request($method, $path, 404, $body, $outsider));
        }
        $this->request('DELETE', $project.'/members/'.$memberId, 200, headers: $owner);
        foreach ($privateRequests as [$method, $path, $body]) {
            self::assertSame(['error' => 'project_not_found'], $this->request($method, $path, 404, $body, $member));
        }

        $csrf = ['HTTP_X_CSRF_TOKEN' => $this->signIn($ownerLogin)];
        self::assertSame(['error' => 'invalid_csrf_token'], $this->request('PATCH', $section, 403, ['name' => 'Без CSRF']));
        self::assertSame(['error' => 'invalid_csrf_token'], $this->request('PATCH', $taskPath, 403, ['name' => 'Без CSRF']));
        self::assertSame(['error' => 'invalid_section'], $this->request('PATCH', $section, 400, ['name' => '   '], $csrf));
        $task['name'] = 'Правка через сессию';
        self::assertSame($task, $this->request('PATCH', $taskPath, 200, ['name' => $task['name']], $csrf));
        self::assertSame($task, $this->request('GET', $taskPath, 200, headers: $owner));
    }

    private function createProjectForBoard(array $headers): string
    {
        $project = $this->request('POST', self::COLLECTION, 201, ['name' => 'Проект с доской'], $headers);
        $this->projectIds[] = $project['id'];

        return self::COLLECTION.'/'.$project['id'];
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
