<?php

namespace App\Tests;

use App\Board\Boards;
use App\Board\TaskHistory;
use App\Board\TaskSubtaskStore;
use App\Database\Sql;
use App\Entity\User;
use App\Project\Projects;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\Exception\DriverException;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\DataProvider;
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
        self::assertSame(['stasis_test', 'stasis_test'], TestDatabase::identity($this->connection));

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
            $this->connection->delete('task_history', ['task_id' => $id]);
        }
        foreach ($this->accountIds as $id) {
            $this->connection->delete('app_user', ['id' => $id]);
        }

        parent::tearDown();
    }


    public function testProjectArchiveKeepsPlacementsAndRequiresActiveAccessForWrites(): void
    {
        $owner = ['HTTP_AUTHORIZATION' => 'Bearer '.$this->createAccount()[2]];
        [, $login, $token] = $this->createAccount();
        $member = ['HTTP_AUTHORIZATION' => 'Bearer '.$token];
        [, $outsiderLogin, $outsiderToken] = $this->createAccount();
        $outsider = ['HTTP_AUTHORIZATION' => 'Bearer '.$outsiderToken];
        $archived = $this->createProjectForBoard($owner);
        $active = $this->createProjectForBoard($owner);
        $archivedId = (int) basename($archived);
        $activeId = (int) basename($active);
        $group = $this->request('POST', '/api/project-sections', 201, ['name' => 'Рабочие проекты'], $owner)['id'];
        $this->request('PATCH', $archived, 200, ['code' => 'PA', 'projectSectionId' => $group], $owner);
        $this->request('POST', $archived.'/members', 200, ['login' => $login], $owner);
        $archivedColumn = $this->request('GET', $archived.'/board', 200, headers: $owner)['sections'][0]['id'];
        $activeColumn = $this->request('GET', $active.'/board', 200, headers: $owner)['sections'][0]['id'];
        $shared = $this->createBoardTask($archived, $archivedColumn, 'Общая карточка', $owner);
        $local = $this->createBoardTask($archived, $archivedColumn, 'Только здесь', $owner);
        $retired = $this->createBoardTask($archived, $archivedColumn, 'Старая общая карточка', $owner);
        $dependent = $this->createBoardTask($active, $activeColumn, 'Продолжение', $owner);
        foreach ([$shared, $retired] as $placed) {
            $this->request('POST', "$archived/tasks/$placed/placements", 201, [
                'targetProjectId' => $activeId, 'sectionId' => $activeColumn,
            ], $owner);
        }
        $this->request('POST', "/api/tasks/$retired/archive", 200, headers: $owner);
        $confirmation = $this->request('GET', "/api/tasks/$retired", 200, headers: $owner)['deleteConfirmation'];
        $child = $this->request('POST', "/api/tasks/$local/subtasks", 201, ['name' => 'Внутренняя'], $owner)['id'];
        $this->taskIds[] = $child;
        $this->request('POST', "/api/tasks/$dependent/relations", 201, ['taskId' => $local, 'type' => 'waits_for'], $owner);
        $this->request('POST', "/api/tasks/$local/comments", 201, ['text' => 'Сохранённый комментарий'], $owner);
        $field = $this->request('POST', "$archived/task-fields", 201, ['name' => 'Оценка', 'type' => 'text'], $owner)['key'];
        $this->request('PATCH', "/api/tasks/$local/fields/$field", 200, ['value' => 'Сохранено'], $owner);
        $view = $this->request('POST', "$archived/views", 201, [
            'name' => 'Список задач', 'shared' => true,
            'config' => ['layout' => 'list', 'query' => '', 'sort' => 'id-asc', 'filters' => [], 'fieldKeys' => null],
        ], $owner)['id'];
        self::assertArrayHasKey('archivedAt', $this->request('POST', "$archived/archive", 200, headers: $owner));
        $this->request('POST', "$archived/archive", 404, headers: $member);
        self::assertSame([$activeId], array_column($this->request('GET', self::COLLECTION, 200, headers: $owner), 'id'));
        self::assertSame([$archivedId], array_column($this->request('GET', self::COLLECTION.'/archive', 200, headers: $member), 'id'));
        self::assertSame([], $this->request('GET', self::COLLECTION.'/archive', 200, headers: $outsider));
        $this->request('GET', "$archived/board", 404, headers: $outsider);
        $this->request('GET', "/api/tasks/PA-$local", 200, headers: $member);
        $this->request('GET', "/api/tasks/$child/history", 200, headers: $member);
        $this->request('PATCH', $archived, 404, ['name' => 'Устаревшая форма'], $owner);
        $this->request('PATCH', "$archived/tasks/$shared", 404, ['name' => 'Устаревшая вкладка'], $owner);
        $this->request('POST', "$archived/tasks", 404, ['sectionId' => $archivedColumn, 'name' => 'Лишняя задача'], $owner);
        $this->request('POST', "$archived/sections", 404, ['name' => 'Лишняя колонка'], $owner);
        $this->request('POST', "$archived/task-fields", 404, ['name' => 'Лишнее поле', 'type' => 'text'], $owner);
        $this->request('PATCH', "$archived/views/$view", 404, ['shared' => false], $owner);
        $this->request('PATCH', "$archived/board/fields/list", 404, ['keys' => []], $owner);
        $this->request('DELETE', "$archived/tasks/$shared/placement", 404, headers: $owner);
        $this->request('PATCH', "/api/tasks/$local/fields/$field", 404, ['value' => 'Перезапись'], $owner);
        $this->request('POST', "/api/tasks/$shared/comments", 404, ['text' => 'Архивный контекст'],
            $owner + ['HTTP_X_STASIS_PROJECT_ID' => (string) $archivedId]);
        $this->request('POST', "/api/tasks/$shared/comments", 201, ['text' => 'Активный контекст'], $owner);
        $this->request('POST', "/api/tasks/$shared/archive", 409, headers: $owner);
        $this->request('DELETE', "/api/tasks/$retired", 409, ['confirmation' => $confirmation], $owner);
        self::assertArrayNotHasKey('deleteConfirmation', $this->request('GET', "/api/tasks/$retired", 200, headers: $owner));
        $this->request('POST', "/api/tasks/$local/subtasks", 404, ['name' => 'Архивный контекст'], $owner);
        $this->request('POST', "$active/tasks/$dependent/placements", 404, [
            'targetProjectId' => $archivedId, 'sectionId' => $archivedColumn,
        ], $owner);
        $this->request('POST', "/api/tasks/$shared/comments", 404, ['text' => 'Недоступная запись'], $member);
        $this->request('PATCH', "/api/tasks/$child", 404, ['name' => 'Недоступная запись'], $owner);
        $this->request('PUT', "/api/tasks/$local/completion", 404, ['completed' => true], $owner);
        $sharedBlocker = $this->request('POST', "/api/tasks/$dependent/relations", 201, ['taskId' => $shared, 'type' => 'waits_for'], $owner);
        self::assertSame([$shared], array_column(
            $this->request('PUT', "/api/tasks/$dependent/completion", 409, ['completed' => true], $owner)['blockers'],
            'id',
        ));
        $review = $this->createProjectForBoard($owner);
        $this->request('POST', "$review/members", 200, ['login' => $outsiderLogin], $owner);
        $reviewColumn = $this->request('GET', "$review/board", 200, headers: $owner)['sections'][0]['id'];
        $this->request('POST', "$active/tasks/$dependent/placements", 201, [
            'targetProjectId' => (int) basename($review), 'sectionId' => $reviewColumn,
        ], $owner);
        $this->request('GET', "/api/tasks/$shared", 404, headers: $outsider);
        self::assertSame(['error' => 'completion_blocked', 'blockers' => []],
            $this->request('PUT', "/api/tasks/$dependent/completion", 409, ['completed' => true], $outsider));
        $this->request('DELETE', "/api/tasks/$dependent/relations/".$sharedBlocker['id'], 200, headers: $owner);
        $this->request('PUT', "/api/tasks/$dependent/completion", 200, ['completed' => true], $owner);
        $this->request('PATCH', "$active/tasks/$shared", 200, ['name' => 'Обновлена на активной доске'], $owner);
        self::assertSame('Обновлена на активной доске', $this->request('GET', "$archived/tasks/$shared", 200, headers: $member)['name']);
        self::assertSame(['Сохранённый комментарий'], array_column($this->request('GET', "/api/tasks/$local/comments", 200, headers: $member), 'text'));
        self::assertSame('Сохранено', array_column($this->request('GET', "/api/tasks/$local/fields", 200, headers: $member), 'value', 'key')[$field]);
        self::assertSame($view, $this->request('GET', "$archived/board?savedViewId=$view", 200, headers: $member)['savedView']['id']);
        $this->request('DELETE', "$active/tasks/$shared/placement", 200, headers: $owner);
        $remaining = $this->request('GET', "/api/tasks/$shared", 200, headers: $owner)['placements'];
        self::assertSame([$archivedId], array_column($remaining, 'projectId'));
        self::assertTrue($remaining[0]['projectArchived']);
        $this->request('DELETE', "$archived/archive", 404, headers: $member);
        self::assertSame($group, $this->request('DELETE', "$archived/archive", 200, headers: $owner)['projectSectionId']);
        $this->request('POST', "$archived/archive", 200, headers: $owner);
        $this->request('DELETE', '/api/project-sections/'.$group, 200, headers: $owner);
        self::assertArrayNotHasKey('projectSectionId', $this->request('DELETE', "$archived/archive", 200, headers: $owner));
        self::assertTrue($this->request('GET', "/api/tasks/$dependent", 200, headers: $owner)['completed']);
        self::assertSame([$shared, $local], array_column($this->request('GET', "$archived/board", 200, headers: $owner)['sections'][0]['tasks'], 'id'));
    }

    public static function projectArchiveConcurrentWrites(): iterable
    {
        yield 'global task edit' => ['edit'];
        yield 'internal subtask edit' => ['subtask'];
        yield 'comment from one of two boards' => ['comment'];
        yield 'completion from one of two boards' => ['completion'];
    }

    #[DataProvider('projectArchiveConcurrentWrites')]
    public function testProjectArchiveSerializesGlobalTaskWrites(string $operation): void
    {
        [$ownerId, , $token] = $this->createAccount();
        $headers = ['HTTP_AUTHORIZATION' => 'Bearer '.$token];
        $project = $this->createProjectForBoard($headers);
        $projectId = (int) basename($project);
        $column = $this->request('GET', "$project/board", 200, headers: $headers)['sections'][0]['id'];
        $task = $this->createBoardTask($project, $column, 'Исходная карточка', $headers);
        if ('subtask' === $operation) {
            $task = $this->request('POST', "/api/tasks/$task/subtasks", 201, ['name' => 'Исходная карточка'], $headers)['id'];
            $this->taskIds[] = $task;
        }
        $path = "/api/tasks/$task";
        $method = 'PATCH';
        $payload = ['name' => 'Изменение после архива'];
        $writeHeaders = $headers;
        $contextual = in_array($operation, ['comment', 'completion'], true);
        if ($contextual) {
            $active = $this->createProjectForBoard($headers);
            $destination = $this->request('GET', "$active/board", 200, headers: $headers)['sections'][0]['id'];
            $this->request('POST', "$project/tasks/$task/placements", 201, [
                'targetProjectId' => (int) basename($active), 'sectionId' => $destination,
            ], $headers);
            [$suffix, $method, $payload] = 'comment' === $operation
                ? ['/comments', 'POST', ['text' => 'Изменение после архива']]
                : ['/completion', 'PUT', ['completed' => true]];
            $path .= $suffix;
            $writeHeaders['HTTP_X_STASIS_PROJECT_ID'] = (string) $projectId;
        }
        $workerCode = <<<'PHP'
            require 'tests/bootstrap.php';
            [$method, $path, $payload, $headers] = json_decode(stream_get_contents(STDIN), true, flags: JSON_THROW_ON_ERROR);
            $kernel = new App\Kernel('test', false);
            $kernel->boot();
            $container = $kernel->getContainer()->get('test.service_container');
            $db = $container->get(Doctrine\DBAL\Connection::class);
            App\Tests\TestDatabase::setWorkerTimeout($db);
            echo App\Tests\TestDatabase::connectionId($db), PHP_EOL;
            $browser = new Symfony\Bundle\FrameworkBundle\KernelBrowser($kernel);
            $browser->request($method, $path, server: $headers + ['CONTENT_TYPE' => 'application/json'],
                content: json_encode($payload, JSON_THROW_ON_ERROR));
            $response = $browser->getResponse();
            echo json_encode([$response->getStatusCode(), json_decode($response->getContent(), true)], JSON_THROW_ON_ERROR);
            PHP;

        $container = self::getContainer();
        $archiveDb = $container->get(Connection::class);
        $observer = DriverManager::getConnection($archiveDb->getParams());
        $owner = $container->get(EntityManagerInterface::class)->find(User::class, $ownerId);
        $archivePid = TestDatabase::connectionId($archiveDb);
        $worker = null;
        $archiveDb->beginTransaction();
        try {
            $container->get(Projects::class)->setArchived($owner, $projectId, true);
            $worker = proc_open([PHP_BINARY, '-r', $workerCode], [
                0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w'],
            ], $pipes, dirname(__DIR__));
            self::assertIsResource($worker);
            fwrite($pipes[0], json_encode([$method, $path, $payload, $writeHeaders], JSON_THROW_ON_ERROR));
            fclose($pipes[0]);
            stream_set_timeout($pipes[1], 12);
            $workerPid = trim((string) fgets($pipes[1]));
            self::assertTrue(ctype_digit($workerPid), 'Unexpected worker output: '.$workerPid);
            $deadline = microtime(true) + 5;
            do {
                $blocked = TestDatabase::blocks($observer, $archivePid, (int) $workerPid);
                if (!$blocked) {
                    usleep(20_000);
                }
            } while (!$blocked && !feof($pipes[1]) && microtime(true) < $deadline);
            $archiveDb->commit();

            $response = stream_get_contents($pipes[1]);
            fclose($pipes[1]);
            $errors = stream_get_contents($pipes[2]);
            fclose($pipes[2]);
            $status = proc_close($worker);
            $worker = null;
            self::assertSame(0, $status, $errors);
            self::assertSame([404, ['error' => $contextual ? 'project_not_found' : 'task_not_found']],
                json_decode($response, true, flags: JSON_THROW_ON_ERROR));
            self::assertTrue($blocked, 'The write must wait for the archive transaction on a different connection.');
            $details = $this->request('GET', "/api/tasks/$task", 200, headers: $headers);
            self::assertSame('Исходная карточка', $details['name']);
            self::assertFalse($details['completed'] ?? false);
            self::assertNotContains('updated', array_column($this->taskHistory($task), 'operation'));
            self::assertSame([], $this->request('GET', "/api/tasks/$task/comments", 200, headers: $headers));
            if ($contextual) {
                $this->request($method, $path, 'comment' === $operation ? 201 : 200, $payload, $headers);
            }
        } finally {
            if ($archiveDb->isTransactionActive()) {
                $archiveDb->rollBack();
            }
            if (is_resource($worker)) {
                proc_terminate($worker);
                fclose($pipes[1]);
                fclose($pipes[2]);
                proc_close($worker);
            }
            $observer->close();
        }
    }

    public function testCompletionChecksDependenciesWithoutExposingHiddenTasks(): void
    {
        $owner = ['HTTP_AUTHORIZATION' => 'Bearer '.$this->createAccount()[2]];
        [, $login, $token] = $this->createAccount();
        $member = ['HTTP_AUTHORIZATION' => 'Bearer '.$token];
        $site = $this->createProjectForBoard($owner);
        $closed = $this->createProjectForBoard($owner);
        $this->request('POST', $site.'/members', 200, ['login' => $login], $owner);
        $section = $this->request('GET', $site.'/board', 200, headers: $owner)['sections'][0]['id'];
        $private = $this->request('GET', $closed.'/board', 200, headers: $owner)['sections'][0]['id'];
        $task = $this->createBoardTask($site, $section, 'Проверить отправку', $owner);
        $visible = $this->createBoardTask($site, $section, 'Сверстать форму', $owner);
        $hidden = $this->createBoardTask($closed, $private, 'Подготовить тестовые данные', $owner);
        $url = '/api/tasks/'.$task;
        $placements = $this->request('GET', $url, 200, headers: $member)['placements'];

        $this->request('POST', $url.'/relations', 201, ['taskId' => $visible, 'type' => 'waits_for'], $owner);
        $this->request('POST', '/api/tasks/'.$hidden.'/relations', 201, ['taskId' => $task, 'type' => 'blocks'], $owner);
        self::assertSame(['error' => 'completion_blocked', 'blockers' => [['id' => $visible, 'name' => 'Сверстать форму']]],
            $this->request('PUT', $url.'/completion', 409, ['completed' => true], $member));
        $this->request('PUT', '/api/tasks/'.$visible.'/completion', 200, ['completed' => true], $member);
        self::assertSame(['error' => 'completion_blocked', 'blockers' => []],
            $this->request('PUT', $url.'/completion', 409, ['completed' => true], $member));
        $this->request('POST', '/api/tasks/'.$hidden.'/archive', 200, headers: $owner);
        $this->request('PUT', '/api/tasks/'.$hidden.'/completion', 404, ['completed' => true], $owner);
        self::assertTrue($this->request('PUT', $url.'/completion', 200, ['completed' => true], $member)['completed']);
        $this->request('DELETE', '/api/tasks/'.$hidden.'/archive', 200, headers: $owner);
        self::assertTrue($this->request('GET', $url, 200, headers: $member)['completed']);
        $this->request('PUT', $url.'/completion', 200, ['completed' => true], $member);
        $this->request('PUT', $url.'/completion', 200, ['completed' => false], $member);
        $this->request('PUT', $url.'/completion', 409, ['completed' => true], $member);
        self::assertSame($placements, $this->request('GET', $url, 200, headers: $member)['placements']);
        $events = array_values(array_filter($this->request('GET', $url.'/history', 200, headers: $member)['events'],
            static fn (array $event): bool => 'completion_changed' === $event['operation']));
        self::assertSame([['completed' => false], ['completed' => true]], array_column($events, 'newValues'));
    }


    public function testRelatedTasksAreGlobalDirectionalAndVisibleFromBothEnds(): void
    {
        $owner = ['HTTP_AUTHORIZATION' => 'Bearer '.$this->createAccount()[2]];
        [$memberId, $login, $token] = $this->createAccount();
        $member = ['HTTP_AUTHORIZATION' => 'Bearer '.$token];
        $site = $this->createProjectForBoard($owner);
        $demo = $this->createProjectForBoard($owner);
        $this->request('PATCH', $site, 200, ['code' => 'UX'], $owner);
        $this->request('PATCH', $demo, 200, ['code' => 'DV'], $owner);
        foreach ([$site, $demo] as $project) {
            $this->request('POST', $project.'/members', 200, ['login' => $login], $owner);
        }
        $section = $this->request('GET', $site.'/board', 200, headers: $owner)['sections'][0]['id'];
        $demoSection = $this->request('GET', $demo.'/board', 200, headers: $owner)['sections'][0]['id'];
        $a = $this->createBoardTask($site, $section, 'Сверстать форму', $owner);
        $b = $this->createBoardTask($demo, $demoSection, 'Проверить отправку', $owner);
        $this->request('POST', $site.'/tasks/'.$a.'/placements', 201,
            ['targetProjectId' => (int) basename($demo), 'sectionId' => $demoSection], $owner);
        $aUrl = '/api/tasks/'.$a;
        $bUrl = '/api/tasks/'.$b;
        $c = $this->request('POST', $aUrl.'/subtasks', 201, ['name' => 'Настроить поля'], $owner)['id'];
        $this->taskIds[] = $c;
        $cUrl = '/api/tasks/'.$c;
        $original = $this->request('GET', $aUrl, 200, headers: $owner);

        foreach (['Проверить', 'dv-'.$b, (string) $b] as $query) {
            $found = $this->request('GET', $aUrl.'/relations/candidates?query='.rawurlencode($query), 200, headers: $member);
            self::assertSame([$b], array_column($found, 'id'));
        }
        $found = $this->request('GET', $aUrl.'/relations/candidates?query=ID%20'.$c, 200, headers: $member);
        self::assertSame([['id' => $c, 'name' => 'Настроить поля', 'placements' => []]], $found);
        $related = $this->request('POST', $aUrl.'/relations', 201, ['taskId' => $b, 'type' => 'blocks'], $member);
        $mirror = $this->request('GET', $bUrl.'/relations', 200, headers: $owner)[0];
        self::assertSame([$related['id'], 'waits_for', $a], [$mirror['id'], $mirror['type'], $mirror['task']['id']]);
        self::assertSame(['UX-'.$a, 'DV-'.$a], array_column($mirror['task']['placements'], 'key'));
        self::assertSame([], $this->request('GET', $aUrl.'/relations/candidates?query='.$b, 200, headers: $member));

        $this->request('POST', $bUrl.'/relations', 409, ['taskId' => $a, 'type' => 'related'], $member);
        $this->request('POST', $aUrl.'/relations', 409, ['taskId' => $a, 'type' => 'related'], $member);
        $this->request('POST', $bUrl.'/relations', 201, ['taskId' => $c, 'type' => 'blocks'], $owner);
        self::assertSame(['error' => 'relation_unavailable'], $this->request('POST', $cUrl.'/relations', 409,
            ['taskId' => $a, 'type' => 'blocks'], $owner));
        $neutral = $this->request('POST', $cUrl.'/relations', 201, ['taskId' => $a, 'type' => 'related'], $owner);
        self::assertSame('related', $this->request('GET', $aUrl.'/relations', 200, headers: $owner)[1]['type']);
        self::assertSame($a, $neutral['task']['id']);
        self::assertSame($original, $this->request('GET', $aUrl, 200, headers: $owner));
        self::assertSame('relation_added', $this->request('GET', $aUrl.'/history', 200, headers: $owner)['events'][0]['operation']);

        $this->request('DELETE', $demo.'/members/'.$memberId, 200, headers: $owner);
        $visible = $this->request('GET', $aUrl.'/relations', 200, headers: $member);
        self::assertSame([$c], array_column(array_column($visible, 'task'), 'id'));
        $history = $this->request('GET', $aUrl.'/history', 200, headers: $member);
        self::assertNotContains($b, array_column(array_column($history['events'], 'relatedTask'), 'id'));
        $this->request('GET', '/api/tasks/DV-'.$b, 404, headers: $member);
        $this->request('DELETE', $aUrl.'/relations/'.$related['id'], 404, headers: $member);

        $this->request('POST', $bUrl.'/archive', 200, headers: $owner);
        self::assertSame('waits_for', $this->request('GET', $bUrl.'/relations', 200, headers: $owner)[0]['type']);
        $this->request('DELETE', $aUrl.'/relations/'.$related['id'], 404, headers: $owner);
        $this->request('DELETE', $bUrl.'/archive', 200, headers: $owner);
        $this->request('DELETE', $bUrl.'/relations/'.$related['id'], 200, headers: $owner);
        $recreated = $this->request('POST', $bUrl.'/relations', 201, ['taskId' => $a, 'type' => 'waits_for'], $owner);
        self::assertNotSame($related['id'], $recreated['id']);
        $this->request('DELETE', $aUrl.'/relations/'.$related['id'], 404, headers: $owner);
        $this->request('POST', $bUrl.'/archive', 200, headers: $owner);
        $archived = $this->request('GET', $bUrl, 200, headers: $owner);
        $this->request('DELETE', $bUrl, 200, ['confirmation' => $archived['deleteConfirmation']], $owner);
        self::assertSame($original, $this->request('GET', $aUrl, 200, headers: $owner));
        self::assertSame([$neutral['id']], array_column($this->request('GET', $cUrl.'/relations', 200, headers: $owner), 'id'));
    }



    public function testRelationSearchMatchesTitlesThatLookLikeReferences(): void
    {
        $owner = ['HTTP_AUTHORIZATION' => 'Bearer '.$this->createAccount()[2]];
        [, $login, $token] = $this->createAccount();
        $member = ['HTTP_AUTHORIZATION' => 'Bearer '.$token];
        $site = $this->createProjectForBoard($owner);
        $closed = $this->createProjectForBoard($owner);
        $this->request('PATCH', $closed, 200, ['code' => 'PX'], $owner);
        $this->request('POST', $site.'/members', 200, ['login' => $login], $owner);
        $siteSection = $this->request('GET', $site.'/board', 200, headers: $owner)['sections'][0]['id'];
        $closedSection = $this->request('GET', $closed.'/board', 200, headers: $owner)['sections'][0]['id'];
        $anchor = $this->createBoardTask($site, $siteSection, 'Q-987654', $owner);
        $target = $this->createBoardTask($site, $siteSection, 'Обычное название', $owner);
        $linked = $this->createBoardTask($site, $siteSection, 'Q-987654', $owner);
        $decoy = $this->createBoardTask($site, $siteSection, '987654', $owner);
        $hidden = $this->createBoardTask($closed, $closedSection, 'Q-987654', $owner);
        $path = '/api/tasks/'.$anchor.'/relations';
        $this->request('POST', $path, 201, ['taskId' => $linked, 'type' => 'related'], $member);
        $search = fn (string $query, array $actor): array => $this->request(
            'GET', $path.'/candidates?query='.rawurlencode($query), 200, headers: $actor,
        );

        self::assertSame($target, $search((string) $target, $member)[0]['id'] ?? null);
        self::assertSame([], $search('-'.$target, $member));

        foreach (['404', 'Q-987654', 'ID 987654', '000987654', '0', '000', '-'.$target] as $title) {
            $this->request('PATCH', '/api/tasks/'.$target, 200, ['name' => $title], $owner);
            $found = $search($title, $member);
            self::assertContains($target, array_column($found, 'id'), $title);
            self::assertNotContains($hidden, array_column($found, 'id'), $title);
            self::assertNotContains($anchor, array_column($found, 'id'), $title);
            self::assertNotContains($linked, array_column($found, 'id'), $title);
            if ('000987654' === $title) {
                self::assertNotContains($decoy, array_column($found, 'id'), $title);
            }
        }

        $hiddenKey = 'PX-'.$hidden;
        $this->request('PATCH', '/api/tasks/'.$target, 200, ['name' => $hiddenKey], $owner);
        self::assertSame([$hidden, $target], array_column($search(strtolower($hiddenKey), $owner), 'id'));
        $limited = $search(strtolower($hiddenKey), $member);
        self::assertSame([$target], array_column($limited, 'id'));
        self::assertNotContains($hiddenKey, array_column($limited[0]['placements'], 'key'));
        self::assertNotContains($anchor, array_column($search((string) $anchor, $member), 'id'));
        self::assertNotContains($linked, array_column($search((string) $linked, $member), 'id'));
    }

    public function testRelationSearchPrioritizesExactVisibleReferencesBeforeTheLimit(): void
    {
        $owner = ['HTTP_AUTHORIZATION' => 'Bearer '.$this->createAccount()[2]];
        $site = $this->createProjectForBoard($owner);
        $other = $this->createProjectForBoard($owner);
        $this->request('PATCH', $site, 200, ['code' => 'UX'], $owner);
        $this->request('PATCH', $other, 200, ['code' => 'DV'], $owner);
        $section = $this->request('GET', $site.'/board', 200, headers: $owner)['sections'][0]['id'];
        $otherSection = $this->request('GET', $other.'/board', 200, headers: $owner)['sections'][0]['id'];
        $anchor = $this->createBoardTask($site, $section, 'Открытая задача', $owner);
        $byName = [];
        for ($index = 0; $index < 33; ++$index) {
            $byName[] = $this->createBoardTask($site, $section, 'Совпадение по названию', $owner);
        }
        $exact = $this->createBoardTask($site, $section, 'Точное совпадение', $owner);
        $this->request('POST', $site.'/tasks/'.$exact.'/placements', 201,
            ['targetProjectId' => (int) basename($other), 'sectionId' => $otherSection], $owner);

        foreach ([...$byName, $exact] as $id) {
            $this->connection->update('task', ['name' => "UX-$exact DV-$exact ID 000$exact"], ['id' => $id]);
        }
        $path = '/api/tasks/'.$anchor.'/relations/candidates?query=';
        $expected = [$exact, ...array_slice($byName, 0, 29)];
        foreach ([(string) $exact, '000'.$exact, 'ID 000'.$exact, 'ux-'.$exact, 'DV-'.$exact] as $query) {
            $found = $this->request('GET', $path.rawurlencode($query), 200, headers: $owner);
            self::assertSame($expected, array_column($found, 'id'), $query);
            self::assertSame(['UX-'.$exact, 'DV-'.$exact], array_column($found[0]['placements'], 'key'));
        }
    }


    public static function concurrentRelationWrites(): iterable
    {
        yield 'duplicate pair' => ['duplicate', 'relation_unavailable', 1];
        yield 'cycle closed from another task' => ['cycle', 'relation_unavailable', 2];
        yield 'membership removed while waiting' => ['revoked', 'task_not_found', 0];
    }

    #[DataProvider('concurrentRelationWrites')]
    public function testRelationWriteRechecksGraphAndAccessAfterWaiting(string $scenario, string $rejected, int $count): void
    {
        [$ownerId, , $ownerToken] = $this->createAccount();
        [$memberId, $memberLogin] = $this->createAccount();
        $owner = ['HTTP_AUTHORIZATION' => 'Bearer '.$ownerToken];
        $site = $this->createProjectForBoard($owner);
        $demo = $this->createProjectForBoard($owner);
        foreach ([$site, $demo] as $project) {
            $this->request('POST', $project.'/members', 200, ['login' => $memberLogin], $owner);
        }
        $firstColumn = $this->request('GET', $site.'/board', 200, headers: $owner)['sections'][0]['id'];
        $secondColumn = $this->request('GET', $demo.'/board', 200, headers: $owner)['sections'][0]['id'];
        $a = $this->createBoardTask($site, $firstColumn, 'Первая задача', $owner);
        $b = $this->createBoardTask($demo, $secondColumn, 'Вторая задача', $owner);
        $c = $this->createBoardTask($demo, $secondColumn, 'Третья задача', $owner);

        $db = $this->connection;
        $observer = DriverManager::getConnection($db->getParams());
        $writerPid = TestDatabase::connectionId($db);
        $workerCode = <<<'PHP'
            require 'vendor/autoload.php';
            [$params, $accountId, $from, $to, $type] = json_decode(stream_get_contents(STDIN), true, flags: JSON_THROW_ON_ERROR);
            $db = Doctrine\DBAL\DriverManager::getConnection($params);
            App\Tests\TestDatabase::setWorkerTimeout($db);
            echo App\Tests\TestDatabase::connectionId($db), PHP_EOL;
            $service = new App\Board\TaskRelations($db,
                new App\Board\TaskRelationStore($db, new App\Board\TaskSubtaskStore($db)), new App\Board\TaskHistory($db));
            echo json_encode($service->add($from, $to, App\Board\TaskRelationType::from($type), $accountId), JSON_THROW_ON_ERROR);
            PHP;
        $worker = null;
        $db->beginTransaction();
        try {
            $subtasks = new \App\Board\TaskSubtaskStore($db);
            $store = new \App\Board\TaskRelationStore($db, $subtasks);
            $service = new \App\Board\TaskRelations($db, $store, new TaskHistory($db));
            $from = match ($scenario) { 'cycle' => $c, 'duplicate' => $b, default => $a };
            $target = 'revoked' === $scenario ? $b : $a;

            if ('revoked' === $scenario) {
                // Hold an endpoint, so the member loses access after the graph lock was taken.
                $subtasks->lockTasks([$b]);
            } else {
                self::assertIsArray($service->add($a, $b, \App\Board\TaskRelationType::Blocks, $ownerId));
                if ('cycle' === $scenario) {
                    self::assertIsArray($service->add($b, $c, \App\Board\TaskRelationType::Blocks, $ownerId));
                }
            }

            $worker = proc_open([PHP_BINARY, '-r', $workerCode], [
                0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['redirect', 1],
            ], $pipes, dirname(__DIR__));
            self::assertIsResource($worker);
            fwrite($pipes[0], json_encode([$db->getParams(), $memberId, $from, $target, 'duplicate' === $scenario ? 'related' : 'blocks'], JSON_THROW_ON_ERROR));
            fclose($pipes[0]);
            stream_set_timeout($pipes[1], 12);
            $workerPid = trim((string) fgets($pipes[1]));
            self::assertTrue(ctype_digit($workerPid), 'Unexpected worker output: '.$workerPid);
            $deadline = microtime(true) + 5;
            do {
                $blocked = TestDatabase::blocks($observer, $writerPid, (int) $workerPid);
                if (!$blocked) {
                    usleep(20_000);
                }
            } while (!$blocked && microtime(true) < $deadline);
            self::assertTrue($blocked, 'Relation write must wait for the other transaction.');
            if ('revoked' === $scenario) {
                $db->delete('project_member', ['project_id' => (int) basename($demo), 'user_id' => $memberId]);
            }
            $db->commit();

            $response = stream_get_contents($pipes[1]);
            fclose($pipes[1]);
            $exit = proc_close($worker);
            $worker = null;
            self::assertSame(0, $exit, $response);
            self::assertSame($rejected, json_decode($response, true, flags: JSON_THROW_ON_ERROR));
            self::assertSame($count, (int) $observer->fetchOne(
                'SELECT count(*) FROM task_relation WHERE first_task_id IN (?, ?, ?) AND second_task_id IN (?, ?, ?)',
                [$a, $b, $c, $a, $b, $c],
            ));
            self::assertSame(2 * $count, (int) $observer->fetchOne(
                "SELECT count(*) FROM task_history WHERE operation = 'relation_added' AND task_id IN (?, ?, ?)", [$a, $b, $c],
            ));
        } finally {
            if ($db->isTransactionActive()) {
                $db->rollBack();
            }
            if (is_resource($worker)) {
                proc_terminate($worker);
                fclose($pipes[1]);
                proc_close($worker);
            }
            $observer->close();
        }
    }


    public function testInternalSubtaskKeepsItsOwnIdentityThroughPlacementAndParentDeletion(): void
    {
        [, , $token] = $this->createAccount();
        $headers = ['HTTP_AUTHORIZATION' => 'Bearer '.$token];
        $project = $this->createProjectForBoard($headers);
        $board = $this->request('GET', $project.'/board', 200, headers: $headers);
        $section = $board['sections'][0]['id'];
        $parent = $this->createBoardTask($project, $section, 'Подготовить форму', $headers);
        $url = '/api/tasks/'.$parent;
        $first = $this->request('POST', $url.'/subtasks', 201, ['name' => 'Сверстать поля'], $headers)['id'];
        $second = $this->request('POST', $url.'/subtasks', 201, ['name' => 'Проверить отправку'], $headers)['id'];
        array_push($this->taskIds, $first, $second);

        $this->assertBoardOrder($project, $headers, [[$parent], [], []]);
        $task = $this->request('GET', '/api/tasks/'.$first, 200, headers: $headers);
        self::assertSame([], $task['placements']);
        self::assertSame($parent, $task['parent']['id']);
        self::assertSame([$first, $second], array_column($this->request('GET', $url, 200, headers: $headers)['subtasks'], 'id'));

        $this->request('POST', '/api/tasks/'.$first.'/subtasks', 409, ['name' => 'Второй уровень'], $headers);
        $this->request('DELETE', $url.'/subtasks/'.$second, 409, headers: $headers);
        $projectId = (int) basename($project);
        $this->request('POST', '/api/tasks/'.$first.'/placements', 200, ['projectId' => $projectId, 'sectionId' => $section], $headers);
        $this->request('POST', $url.'/archive', 200, headers: $headers);
        $archive = $this->request('GET', $url, 200, headers: $headers);
        self::assertSame([$second], array_column($archive['deleteSubtasks'], 'id'));
        self::assertArrayNotHasKey('archivedAt', $this->request('GET', '/api/tasks/'.$first, 200, headers: $headers));
        self::assertArrayHasKey('archivedAt', $this->request('GET', '/api/tasks/'.$second, 200, headers: $headers));

        $this->request('DELETE', $url, 200, ['confirmation' => $archive['deleteConfirmation']], $headers);
        $this->request('GET', '/api/tasks/'.$second, 404, headers: $headers);
        self::assertArrayNotHasKey('parent', $this->request('GET', '/api/tasks/'.$first, 200, headers: $headers));
        $remaining = $this->request('GET', $project.'/board', 200, headers: $headers)['sections'][0]['tasks'];
        self::assertSame([$first], array_column($remaining, 'id'));
        self::assertSame([1], array_column($remaining, 'position'));
    }

    public function testSubtaskVisibilityChangesAfterPlacementAndHistoryAndSearchFollowIt(): void
    {
        $owner = ['HTTP_AUTHORIZATION' => 'Bearer '.$this->createAccount()[2]];
        [, $login, $token] = $this->createAccount();
        $member = ['HTTP_AUTHORIZATION' => 'Bearer '.$token];
        $site = $this->createProjectForBoard($owner);
        $demo = $this->createProjectForBoard($owner);
        $siteId = (int) basename($site);
        $demoId = (int) basename($demo);
        $this->request('PATCH', $site, 200, ['code' => 'UX'], $owner);
        $this->request('PATCH', $demo, 200, ['code' => 'DV'], $owner);
        $this->request('POST', $demo.'/members', 200, ['login' => $login], $owner);
        $siteSection = $this->request('GET', $site.'/board', 200, headers: $owner)['sections'][0]['id'];
        $demoSection = $this->request('GET', $demo.'/board', 200, headers: $owner)['sections'][1]['id'];
        $parent = $this->createBoardTask($site, $siteSection, 'Обратная связь', $owner);
        $this->request('POST', $site.'/tasks/'.$parent.'/placements', 201,
            ['targetProjectId' => $demoId, 'sectionId' => $demoSection], $owner);
        $url = '/api/tasks/'.$parent;
        $first = $this->request('POST', $url.'/subtasks', 201, ['name' => 'Сверстать поля'], $member)['id'];
        $second = $this->request('POST', $url.'/subtasks', 201, ['name' => 'Проверить отправку'], $owner)['id'];
        array_push($this->taskIds, $first, $second);
        $placed = '/api/tasks/'.$first;
        $internal = '/api/tasks/'.$second;

        $this->request('PATCH', $placed, 200, ['description' => 'Сохранить текст'], $member);
        $this->request('PATCH', $placed.'/fields/deadline', 200, ['value' => '2026-12-29'], $member);
        $this->request('POST', $placed.'/comments', 201, ['text' => 'Сохранить комментарий'], $member);
        $this->request('GET', '/api/tasks/UX-'.$first, 404, headers: $owner);
        self::assertSame([$first, $second], array_column($this->request('GET', $url, 200, headers: $member)['subtasks'], 'id'));
        $this->request('POST', $internal.'/archive', 409, headers: $owner);
        $this->request('POST', $placed.'/placements', 404, ['projectId' => $siteId, 'sectionId' => $siteSection], $member);
        $this->request('POST', $placed.'/placements', 200, ['projectId' => $siteId, 'sectionId' => $siteSection], $owner);
        foreach (['', '/fields', '/comments', '/history'] as $suffix) {
            $this->request('GET', $placed.$suffix, 404, headers: $member);
        }
        self::assertSame([$second], array_column($this->request('GET', $url, 200, headers: $member)['subtasks'], 'id'));
        $board = $this->request('GET', $demo.'/board', 200, headers: $member);
        self::assertSame(1, $board['sections'][1]['tasks'][0]['subtaskCount']);
        self::assertSame([], $this->request('GET', $url.'/subtask-candidates?query='.$first, 200, headers: $member));
        $events = $this->request('GET', $url.'/history', 200, headers: $member)['events'];
        self::assertSame([$second], array_column(array_column($events, 'relatedTask'), 'id'));
        self::assertSame('Сохранить текст', $this->request('GET', $placed, 200, headers: $owner)['description']);
        self::assertSame('Сохранить комментарий', $this->request('GET', $placed.'/comments', 200, headers: $owner)[0]['text']);

        $existing = $this->createBoardTask($demo, $demoSection, 'Уточнить согласие', $member);
        self::assertSame([$existing], array_column($this->request('GET', $url.'/subtask-candidates?query=DV-'.$existing, 200, headers: $member), 'id'));
        self::assertSame([], $this->request('GET', $url.'/subtask-candidates?query=DV-'.$parent, 200, headers: $member));
        $old = $this->request('GET', '/api/tasks/'.$existing, 200, headers: $member);
        $this->request('PUT', $url.'/subtasks/'.$existing, 200, headers: $member);
        $this->request('PUT', $url.'/subtasks/'.$existing, 409, headers: $member);
        $this->request('PUT', '/api/tasks/'.$existing.'/subtasks/'.$parent, 409, headers: $member);
        $this->request('DELETE', $url.'/subtasks/'.$existing, 200, headers: $member);
        self::assertSame($old, $this->request('GET', '/api/tasks/'.$existing, 200, headers: $member));

        $this->request('POST', $url.'/archive', 200, headers: $owner);
        $this->request('GET', $internal, 200, headers: $member);
        $this->request('DELETE', $url.'/archive', 200, headers: $owner);
        self::assertArrayNotHasKey('archivedAt', $this->request('GET', $internal, 200, headers: $member));
        $this->request('DELETE', $url.'/subtasks/'.$second, 404, ['projectId' => $demoId, 'sectionId' => $siteSection], $member);
        self::assertSame($parent, $this->request('GET', $internal, 200, headers: $member)['parent']['id']);
        $this->request('DELETE', $url.'/subtasks/'.$second, 200, ['projectId' => $demoId, 'sectionId' => $demoSection], $member);
        $independent = $this->request('GET', $internal, 200, headers: $member);
        self::assertArrayNotHasKey('parent', $independent);
        self::assertSame($demoSection, $independent['placements'][0]['sectionId']);
    }

    public function testConcurrentLinksCannotGiveOneChildTwoParents(): void
    {
        [$accountId, , $token] = $this->createAccount();
        $owner = ['HTTP_AUTHORIZATION' => 'Bearer '.$token];
        $project = $this->createProjectForBoard($owner);
        $section = $this->request('GET', $project.'/board', 200, headers: $owner)['sections'][0]['id'];
        $first = $this->createBoardTask($project, $section, 'Родитель один', $owner);
        $second = $this->createBoardTask($project, $section, 'Родитель два', $owner);
        $child = $this->createBoardTask($project, $section, 'Одна подзадача', $owner);
        $params = $this->connection->getParams();
        $observer = DriverManager::getConnection($params);
        $writerPid = TestDatabase::connectionId($this->connection);
        $workerCode = <<<'PHP'
            require 'vendor/autoload.php';
            [$params, $accountId, $parent, $child] = json_decode(stream_get_contents(STDIN), true, flags: JSON_THROW_ON_ERROR);
            $db = Doctrine\DBAL\DriverManager::getConnection($params);
            App\Tests\TestDatabase::setWorkerTimeout($db);
            echo App\Tests\TestDatabase::connectionId($db), PHP_EOL;
            $history = new App\Board\TaskHistory($db);
            $service = new App\Board\TaskSubtasks($db, new App\Board\TaskSubtaskStore($db), $history, new App\Board\Boards($db, $history));
            echo json_encode($service->link($parent, $child, $accountId), JSON_THROW_ON_ERROR);
            PHP;
        $worker = null;
        $this->connection->beginTransaction();
        try {
            (new TaskSubtaskStore($this->connection))->lockStructure();
            $this->connection->insert('task_subtask', ['parent_id' => $first, 'child_id' => $child]);
            $worker = proc_open([PHP_BINARY, '-r', $workerCode], [
                0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['redirect', 1],
            ], $pipes, dirname(__DIR__));
            self::assertIsResource($worker);
            fwrite($pipes[0], json_encode([$params, $accountId, $second, $child], JSON_THROW_ON_ERROR));
            fclose($pipes[0]);
            stream_set_timeout($pipes[1], 12);
            $workerPid = trim((string) fgets($pipes[1]));
            self::assertTrue(ctype_digit($workerPid), 'Unexpected worker output: '.$workerPid);
            $deadline = microtime(true) + 5;
            do {
                $blocked = TestDatabase::blocks($observer, $writerPid, (int) $workerPid);
                if (!$blocked) {
                    usleep(20_000);
                }
            } while (!$blocked && microtime(true) < $deadline);
            self::assertTrue($blocked, 'A conflicting link must wait for the pending relationship.');
            $this->connection->commit();
            $result = stream_get_contents($pipes[1]);
            fclose($pipes[1]);
            $status = proc_close($worker);
            $worker = null;
            self::assertSame(0, $status, $result);
            self::assertSame('subtask_unavailable', json_decode($result, true, flags: JSON_THROW_ON_ERROR));
            self::assertSame($first, (int) $observer->fetchOne('SELECT parent_id FROM task_subtask WHERE child_id = ?', [$child]));
        } finally {
            if ($this->connection->isTransactionActive()) {
                $this->connection->rollBack();
            }
            if (is_resource($worker)) {
                proc_terminate($worker);
                fclose($pipes[1]);
                proc_close($worker);
            }
            $observer->close();
        }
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

    public function testProjectSectionsAndCodesRespectOwnershipAndTaskPlacement(): void
    {
        [, $ownerLogin, $ownerToken] = $this->createAccount();
        [$memberId, $memberLogin, $memberToken] = $this->createAccount();
        [, , $outsiderToken] = $this->createAccount();
        $owner = ['HTTP_AUTHORIZATION' => 'Bearer '.$ownerToken];
        $member = ['HTTP_AUTHORIZATION' => 'Bearer '.$memberToken];
        $outsider = ['HTTP_AUTHORIZATION' => 'Bearer '.$outsiderToken];
        $sections = '/api/project-sections';

        $this->request('GET', $sections, 401);
        $csrf = ['HTTP_X_CSRF_TOKEN' => $this->signIn($ownerLogin)];
        $this->request('POST', $sections, 403, ['name' => 'Без CSRF']);
        $shared = $this->request('POST', $sections, 201, ['name' => '  Студия  '], $csrf);
        self::assertSame('Студия', $shared['name']);
        self::assertSame(['error' => 'project_section_name_taken'], $this->request('POST', $sections, 409, ['name' => 'студия'], $owner));
        $private = $this->request('POST', $sections, 201, ['name' => 'Закрытый раздел'], $owner);
        $this->request('POST', $sections, 400, ['name' => 'Вложенный', 'parentId' => $private['id']], $owner);
        $anotherOwner = $this->request('POST', $sections, 201, ['name' => 'Студия'], $outsider);
        self::assertSame([$shared, $private], $this->request('GET', $sections, 200, headers: $owner));
        self::assertSame([], $this->request('GET', $sections, 200, headers: $member));
        self::assertSame([$anotherOwner], $this->request('GET', $sections, 200, headers: $outsider));

        $source = $this->createProjectForBoard($owner);
        $target = $this->createProjectForBoard($owner);
        $targetId = (int) basename($target);
        $sourceColumn = $this->request('GET', $source.'/board', 200, headers: $owner)['sections'][0]['id'];
        $targetColumn = $this->request('GET', $target.'/board', 200, headers: $owner)['sections'][1]['id'];
        $task = $this->createBoardTask($source, $sourceColumn, 'Общая задача', $owner);
        $sourceTask = $source.'/tasks/'.$task;
        $targetTask = $target.'/tasks/'.$task;

        $sourceProject = $this->request('PATCH', $source, 200, ['code' => ' sa ', 'projectSectionId' => $shared['id']], $owner);
        self::assertSame('SA', $sourceProject['code']);
        self::assertSame($shared['id'], $sourceProject['projectSectionId']);
        $this->request('PATCH', $target, 200, ['code' => 'UX', 'projectSectionId' => $private['id']], $owner);
        $this->request('POST', $source.'/members', 200, ['login' => $memberLogin], $owner);
        self::assertSame([$shared], $this->request('GET', $sections, 200, headers: $member));
        self::assertSame([$sourceProject], $this->request('GET', self::COLLECTION, 200, headers: $member));
        self::assertSame(['error' => 'project_not_found'], $this->request('PATCH', $source, 404, ['code' => 'NO'], $member));
        $missingSection = ['error' => 'project_section_not_found'];
        self::assertSame($missingSection, $this->request('PATCH', $source, 404, ['projectSectionId' => $anotherOwner['id']], $owner));
        foreach ([$private['id'], $shared['id'], 2147483647] as $sectionId) {
            self::assertSame($missingSection, $this->request('POST', self::COLLECTION, 404, ['name' => 'Чужой раздел', 'projectSectionId' => $sectionId], $member));
        }
        self::assertSame(['error' => 'invalid_project_code'], $this->request('PATCH', $source, 400, ['code' => 'SA-13'], $owner));
        $taken = ['error' => 'project_code_taken'];
        self::assertSame($taken, $this->request('POST', self::COLLECTION, 409, ['name' => 'Дубль', 'code' => 'sA'], $outsider));
        self::assertSame($taken, $this->request('PATCH', $source, 409, ['code' => 'ux', 'projectSectionId' => null], $owner));
        self::assertSame($sourceProject, $this->request('GET', $source, 200, headers: $owner));

        $placement = $this->request('POST', $sourceTask.'/placements', 201, ['targetProjectId' => $targetId, 'sectionId' => $targetColumn], $owner);
        self::assertSame('UX-'.$task, $placement['key']);
        self::assertSame('SA-'.$task, $this->request('GET', $sourceTask, 200, headers: $member)['key']);
        $this->request('GET', $targetTask, 404, headers: $member);
        $this->request('PATCH', $source, 200, ['code' => 'ST', 'projectSectionId' => $private['id']], $owner);
        $boardTask = $this->request('GET', $source.'/board', 200, headers: $member)['sections'][0]['tasks'][0];
        self::assertSame([$task, 'ST-'.$task, $sourceColumn, 0], [$boardTask['id'], $boardTask['key'], $boardTask['sectionId'], $boardTask['position']]);
        self::assertSame($placement, $this->request('GET', $targetTask, 200, headers: $owner));
        $ungrouped = $this->request('PATCH', $source, 200, ['projectSectionId' => null], $owner);
        self::assertArrayNotHasKey('projectSectionId', $ungrouped);
        $this->request('DELETE', $source.'/members/'.$memberId, 200, headers: $owner);
        self::assertSame([], $this->request('GET', $sections, 200, headers: $member));
        self::assertSame($boardTask, $this->request('GET', $sourceTask, 200, headers: $owner));
        $this->request('PATCH', $source, 200, ['code' => null], $owner);
        self::assertArrayNotHasKey('key', $this->request('GET', $sourceTask, 200, headers: $owner));
    }

    public function testOnlySectionOwnerCanRenameOrDeleteWithoutChangingItsProjects(): void
    {
        [$ownerId, $ownerLogin, $ownerToken] = $this->createAccount();
        [$memberId, $memberLogin, $memberToken] = $this->createAccount();
        [, , $outsiderToken] = $this->createAccount();
        $owner = ['HTTP_AUTHORIZATION' => 'Bearer '.$ownerToken];
        $member = ['HTTP_AUTHORIZATION' => 'Bearer '.$memberToken];
        $outsider = ['HTTP_AUTHORIZATION' => 'Bearer '.$outsiderToken];
        $sections = '/api/project-sections';

        $shared = $this->request('POST', $sections, 201, ['name' => 'Студия'], $owner);
        $empty = $this->request('POST', $sections, 201, ['name' => 'Пустой раздел'], $owner);
        $sharedPath = $sections.'/'.$shared['id'];
        $emptyPath = $sections.'/'.$empty['id'];
        $source = $this->createProjectForBoard($owner);
        $target = $this->createProjectForBoard($owner);
        $sourceProject = $this->request('PATCH', $source, 200, ['code' => 'SA', 'projectSectionId' => $shared['id']], $owner);
        $targetProject = $this->request('PATCH', $target, 200, ['projectSectionId' => $shared['id']], $owner);
        $this->request('POST', $source.'/members', 200, ['login' => $memberLogin], $owner);
        $column = $this->request('GET', $source.'/board', 200, headers: $owner)['sections'][0]['id'];
        $taskPath = $source.'/tasks/'.$this->createBoardTask($source, $column, 'Исходная задача', $owner);
        $task = $this->request('GET', $taskPath, 200, headers: $member);
        $roster = $this->request('GET', $source.'/members', 200, headers: $member);

        $renamed = $shared;
        $renamed['name'] = 'Новая студия';
        self::assertSame($renamed, $this->request('PATCH', $sharedPath, 200, ['name' => '  Новая студия  '], $owner));
        self::assertSame($renamed, $this->request('PATCH', $sharedPath, 200, ['name' => 'Новая студия'], $owner));
        self::assertSame([$renamed], $this->request('GET', $sections, 200, headers: $member));
        self::assertSame($sourceProject, $this->request('GET', $source, 200, headers: $member));
        self::assertSame(['error' => 'project_section_name_taken'],
            $this->request('PATCH', $sharedPath, 409, ['name' => 'пустой раздел'], $owner));
        foreach (['{"name":" "}', '{"name":"x","ownerId":0}', '{"name":"\u0000"}', json_encode(['name' => str_repeat('я', 256)])] as $invalid) {
            self::assertSame(['error' => 'invalid_project_section'], $this->request('PATCH', $sharedPath, 400, $invalid, $owner));
        }

        $missing = ['error' => 'project_section_not_found'];
        $memberWeb = ['HTTP_X_CSRF_TOKEN' => $this->signIn($memberLogin)];
        foreach ([$member, $outsider, $memberWeb] as $headers) {
            self::assertSame($missing, $this->request('PATCH', $sharedPath, 404, ['name' => 'Чужой раздел'], $headers));
            self::assertSame($missing, $this->request('DELETE', $sharedPath, 404, headers: $headers));
        }

        $ownerWeb = ['HTTP_X_CSRF_TOKEN' => $this->signIn($ownerLogin), 'HTTP_X_STASIS_ACCOUNT_ID' => (string) $ownerId];
        $this->request('PATCH', $sharedPath, 403, ['name' => 'Без CSRF']);
        $this->request('DELETE', $sharedPath, 403);
        $this->request('DELETE', $sharedPath, 409, headers: array_replace($ownerWeb, ['HTTP_X_STASIS_ACCOUNT_ID' => (string) $memberId]));
        self::assertSame([$renamed, $empty], $this->request('GET', $sections, 200, headers: $owner));
        self::assertSame(['id' => $empty['id']], $this->request('DELETE', $emptyPath, 200, headers: $owner));
        self::assertSame(['id' => $shared['id']], $this->request('DELETE', $sharedPath, 200, headers: $ownerWeb));
        foreach ([$sharedPath, $emptyPath, $sections.'/0'] as $deleted) {
            self::assertSame($missing, $this->request('PATCH', $deleted, 404, ['name' => 'Раздел'], $owner));
            self::assertSame($missing, $this->request('DELETE', $deleted, 404, headers: $owner));
        }

        unset($sourceProject['projectSectionId'], $targetProject['projectSectionId']);
        self::assertSame([], $this->request('GET', $sections, 200, headers: $owner));
        self::assertSame([], $this->request('GET', $sections, 200, headers: $member));
        self::assertSame([$sourceProject, $targetProject], $this->request('GET', self::COLLECTION, 200, headers: $owner));
        self::assertSame([$sourceProject], $this->request('GET', self::COLLECTION, 200, headers: $member));
        self::assertSame($roster, $this->request('GET', $source.'/members', 200, headers: $member));
        self::assertSame($task, $this->request('GET', $taskPath, 200, headers: $member));
        $this->request('GET', $target.'/board', 404, headers: $member);
        $this->request('GET', $source.'/board', 404, headers: $outsider);
    }

    public function testGlobalTaskLookupUsesOnlyAccessiblePlacementsAndCurrentKeys(): void
    {
        [, , $ownerToken] = $this->createAccount();
        [$memberId, $memberLogin, $memberToken] = $this->createAccount();
        [, , $outsiderToken] = $this->createAccount();
        $owner = ['HTTP_AUTHORIZATION' => 'Bearer '.$ownerToken];
        $member = ['HTTP_AUTHORIZATION' => 'Bearer '.$memberToken];
        $outsider = ['HTTP_AUTHORIZATION' => 'Bearer '.$outsiderToken];
        $lookup = '/api/tasks/';
        $this->request('GET', $lookup.'13', 401);

        $source = $this->createProjectForBoard($owner);
        $target = $this->createProjectForBoard($owner);
        $sourceProject = $this->request('PATCH', $source, 200, ['name' => 'Системный анализ', 'code' => 'SA'], $owner);
        $targetProject = $this->request('PATCH', $target, 200, ['name' => 'UX-исследования', 'code' => 'UX'], $owner);
        $sourceColumn = $this->request('GET', $source.'/board', 200, headers: $owner)['sections'][0];
        $targetColumn = $this->request('GET', $target.'/board', 200, headers: $owner)['sections'][1];
        $task = $this->createBoardTask($source, $sourceColumn['id'], 'Общая задача', $owner);
        $this->request('PATCH', $source.'/tasks/'.$task, 200, ['description' => 'Одно описание'], $owner);
        $this->request('POST', $source.'/tasks/'.$task.'/placements', 201, [
            'targetProjectId' => $targetProject['id'], 'sectionId' => $targetColumn['id'],
        ], $owner);
        $this->request('POST', $source.'/members', 200, ['login' => $memberLogin], $owner);
        $sourcePlacement = ['projectId' => $sourceProject['id'], 'projectName' => $sourceProject['name'],
            'sectionId' => $sourceColumn['id'], 'sectionName' => $sourceColumn['name'], 'position' => 0, 'key' => 'SA-'.$task];
        $targetPlacement = ['projectId' => $targetProject['id'], 'projectName' => $targetProject['name'],
            'sectionId' => $targetColumn['id'], 'sectionName' => $targetColumn['name'], 'position' => 0, 'key' => 'UX-'.$task];
        $identity = ['id' => $task, 'name' => 'Общая задача', 'description' => 'Одно описание'];
        $both = $identity + ['placements' => [$sourcePlacement, $targetPlacement]];
        $onlySource = $identity + ['placements' => [$sourcePlacement]];
        foreach ([$task, 'SA-'.$task, 'ux-'.$task] as $reference) {
            self::assertSame($both, $this->request('GET', $lookup.$reference, 200, headers: $owner));
        }
        self::assertSame($onlySource, $this->request('GET', $lookup.$task, 200, headers: $member));
        $this->signIn($memberLogin);
        self::assertSame($onlySource, $this->request('GET', $lookup.'SA-'.$task, 200));
        $missing = ['error' => 'task_not_found'];
        foreach (['UX-'.$task, 'MISSING-'.$task, 'SA-2147483648', '0', 'invalid'] as $reference) {
            self::assertSame($missing, $this->request('GET', $lookup.$reference, 404, headers: $member));
        }
        foreach ([$task, 'SA-'.$task, 'UX-'.$task, '2147483647'] as $reference) {
            self::assertSame($missing, $this->request('GET', $lookup.$reference, 404, headers: $outsider));
        }

        $this->request('PATCH', $source, 200, ['code' => 'ST'], $owner);
        $sourcePlacement['key'] = 'ST-'.$task;
        $renamed = $identity + ['placements' => [$sourcePlacement, $targetPlacement]];
        self::assertSame($renamed, $this->request('GET', $lookup.$task, 200, headers: $owner));
        self::assertSame($renamed, $this->request('GET', $lookup.'ST-'.$task, 200, headers: $owner));
        self::assertSame($missing, $this->request('GET', $lookup.'SA-'.$task, 404, headers: $owner));
        $this->request('PATCH', $source, 200, ['code' => null], $owner);
        unset($sourcePlacement['key']);
        self::assertSame($identity + ['placements' => [$sourcePlacement]], $this->request('GET', $lookup.$task, 200));
        self::assertSame($missing, $this->request('GET', $lookup.'ST-'.$task, 404));
        $this->request('DELETE', $source.'/members/'.$memberId, 200, headers: $owner);
        self::assertSame($missing, $this->request('GET', $lookup.$task, 404));
    }

    public function testGlobalTaskCommentsShareAccessAndRecordSource(): void
    {
        [$ownerId, $ownerLogin, $ownerToken] = $this->createAccount();
        [$memberId, $memberLogin, $memberToken] = $this->createAccount();
        [, , $outsiderToken] = $this->createAccount();
        $owner = ['HTTP_AUTHORIZATION' => 'Bearer '.$ownerToken];
        $member = ['HTTP_AUTHORIZATION' => 'Bearer '.$memberToken];
        $outsider = ['HTTP_AUTHORIZATION' => 'Bearer '.$outsiderToken];
        $source = $this->createProjectForBoard($owner);
        $target = $this->createProjectForBoard($owner);
        $sourceColumn = $this->request('GET', $source.'/board', 200, headers: $owner)['sections'][0]['id'];
        $targetColumn = $this->request('GET', $target.'/board', 200, headers: $owner)['sections'][1]['id'];
        $task = $this->createBoardTask($source, $sourceColumn, 'Общее обсуждение', $owner);
        $this->request('POST', $source.'/tasks/'.$task.'/placements', 201, [
            'targetProjectId' => (int) basename($target), 'sectionId' => $targetColumn,
        ], $owner);
        $this->request('POST', $source.'/members', 200, ['login' => $memberLogin], $owner);
        $path = '/api/tasks/'.$task.'/comments';
        $unknown = '/api/tasks/2147483647/comments';
        $missing = ['error' => 'task_not_found'];
        $this->request('GET', $path, 401);
        self::assertSame([], $this->request('GET', $path, 200, headers: $member));
        foreach ([$path, $unknown] as $unavailable) {
            self::assertSame($missing, $this->request('GET', $unavailable, 404, headers: $outsider));
            self::assertSame($missing, $this->request('POST', $unavailable, 404, ['text' => 'Недоступно'], $outsider));
        }

        $ownerSession = ['HTTP_X_CSRF_TOKEN' => $this->signIn($ownerLogin)];
        $this->request('POST', $path, 403, ['text' => 'Без CSRF']);
        $this->request('POST', $path, 409, ['text' => 'Другая сессия'],
            $ownerSession + ['HTTP_X_STASIS_ACCOUNT_ID' => (string) $memberId]);
        $this->request('POST', $path, 422, ['text' => 'Подмена', 'source' => 'ai'], $ownerSession);
        foreach ([
            ['text' => " \n\t"], ['text' => "\u{00a0}"], ['text' => 'Подмена', 'source' => 'web'],
            ['text' => 'Неизвестный источник', 'source' => 'other'], ['text' => 'Null', 'source' => null],
            ['text' => 'Подмена автора', 'authorId' => $memberId],
        ] as $invalid) {
            $this->request('POST', $path, 422, $invalid, $owner);
        }
        self::assertSame([], $this->request('GET', $path, 200, headers: $owner));

        $web = $this->request('POST', $path, 201, ['text' => 'Реплика с доски'], $ownerSession);
        $api = $this->request('POST', $path, 201, ['text' => 'Проверка ссылки из клиента'], $owner);
        $ai = $this->request('POST', $path, 201, ['text' => "Агент проверил\nперенос строки", 'source' => 'ai'], $owner);
        $reply = $this->request('POST', $path, 201, ['text' => 'Ответ участника', 'source' => 'api'], $member);
        self::assertSame(['web', 'api', 'ai', 'api'], array_column([$web, $api, $ai, $reply], 'source'));
        foreach ([$web, $api, $ai] as $comment) {
            self::assertSame(['id' => $ownerId, 'login' => $ownerLogin], $comment['author']);
            self::assertGreaterThan(time() - 120, (new \DateTimeImmutable($comment['createdAt']))->getTimestamp());
        }
        self::assertSame(['id' => $memberId, 'login' => $memberLogin], $reply['author']);
        self::assertSame("Агент проверил\nперенос строки", $ai['text']);
        self::assertSame([$web, $api, $ai, $reply], $this->request('GET', $path, 200, headers: $member));

        $this->connection->update('task_comment', ['created_at' => $web['createdAt']], ['task_id' => $task]);
        $ids = array_column([$web, $api, $ai, $reply], 'id');
        self::assertSame($ids, array_column($this->request('GET', $path, 200), 'id'));
        $memberSession = ['HTTP_X_CSRF_TOKEN' => $this->signIn($memberLogin)];
        self::assertSame($ids, array_column($this->request('GET', $path, 200), 'id'));
        $this->request('DELETE', $source.'/members/'.$memberId, 200, headers: $owner);
        foreach ([$member, $memberSession] as $headers) {
            self::assertSame($missing, $this->request('GET', $path, 404, headers: $headers));
            self::assertSame($missing, $this->request('POST', $path, 404, ['text' => 'После отзыва'], $headers));
        }
        self::assertSame($ids, array_column($this->request('GET', $path, 200, headers: $owner), 'id'));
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
        [$ownerId, $ownerLogin, $ownerToken] = $this->createAccount();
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

        $memberSession = [
            'HTTP_X_CSRF_TOKEN' => $this->signIn($memberLogin),
            'HTTP_X_STASIS_ACCOUNT_ID' => (string) $memberId,
        ];
        self::assertSame(['error' => 'project_not_found'], $this->request('PATCH', $taskPath, 404, ['name' => 'Доступ отозван'], $memberSession));

        $csrf = ['HTTP_X_CSRF_TOKEN' => $this->signIn($ownerLogin)];
        self::assertSame(['error' => 'invalid_csrf_token'], $this->request('PATCH', $section, 403, ['name' => 'Без CSRF']));
        self::assertSame(['error' => 'invalid_csrf_token'], $this->request('PATCH', $taskPath, 403, ['name' => 'Без CSRF']));
        self::assertSame(['error' => 'invalid_section'], $this->request('PATCH', $section, 400, ['name' => '   '], $csrf));
        self::assertSame(['error' => 'session_changed'], $this->request('PATCH', $taskPath, 409, ['name' => 'Чужой черновик'], $csrf + [
            'HTTP_X_STASIS_ACCOUNT_ID' => (string) $memberId,
        ]));
        self::assertSame($task, $this->request('GET', $taskPath, 200, headers: $owner));
        $task['name'] = 'Правка через сессию';
        self::assertSame($task, $this->request('PATCH', $taskPath, 200, ['name' => $task['name']], $csrf));
        $task['description'] = 'Правка в том же аккаунте';
        self::assertSame($task, $this->request('PATCH', $taskPath, 200, ['description' => $task['description']], $csrf + [
            'HTTP_X_STASIS_ACCOUNT_ID' => (string) $ownerId,
        ]));
        self::assertSame($task, $this->request('GET', $taskPath, 200, headers: $owner));
    }

    public function testTaskPlacementSharesFieldsAndKeepsSectionAndPositionLocal(): void
    {
        [, , $ownerToken] = $this->createAccount();
        [, $memberLogin, $memberToken] = $this->createAccount();
        $owner = ['HTTP_AUTHORIZATION' => 'Bearer '.$ownerToken];
        $member = ['HTTP_AUTHORIZATION' => 'Bearer '.$memberToken];
        $source = $this->createProjectForBoard($owner);
        $target = $this->createProjectForBoard($owner);
        foreach ([$source, $target] as $project) {
            $this->request('POST', $project.'/members', 200, ['login' => $memberLogin], $owner);
        }
        $sourceSection = $this->request('GET', $source.'/board', 200, headers: $member)['sections'][0]['id'];
        $targetSection = $this->request('GET', $target.'/board', 200, headers: $member)['sections'][1]['id'];
        $task = $this->request('POST', $source.'/tasks', 201, ['name' => 'Общая задача', 'description' => 'Черновик', 'sectionId' => $sourceSection], $owner);
        $blocker = $this->request('POST', $target.'/tasks', 201, ['name' => 'Первая в колонке', 'sectionId' => $targetSection], $owner);
        $this->taskIds = [$task['id'], $blocker['id']];
        $sourceTask = $source.'/tasks/'.$task['id'];
        $targetTask = $target.'/tasks/'.$task['id'];
        $targetId = (int) basename($target);
        $link = ['targetProjectId' => $targetId, 'sectionId' => $targetSection];
        $csrf = ['HTTP_X_CSRF_TOKEN' => $this->signIn($memberLogin)];

        self::assertSame(['error' => 'invalid_csrf_token'], $this->request('POST', $sourceTask.'/placements', 403, $link));
        self::assertSame(['error' => 'invalid_csrf_token'], $this->request('DELETE', $sourceTask.'/placement', 403));
        self::assertSame(['error' => 'invalid_placement'], $this->request('POST', $sourceTask.'/placements', 400, ['targetProjectId' => (int) basename($source), 'sectionId' => $sourceSection], $csrf));
        self::assertSame(['error' => 'invalid_placement'], $this->request('POST', $sourceTask.'/placements', 400, ['targetProjectId' => (string) $targetId, 'sectionId' => $targetSection], $csrf));
        self::assertSame(['error' => 'section_not_found'], $this->request('POST', $sourceTask.'/placements', 404, ['targetProjectId' => $targetId, 'sectionId' => $sourceSection], $csrf));
        self::assertSame(['error' => 'archive_required'], $this->request('DELETE', $sourceTask.'/placement', 409, headers: $csrf));

        $placement = array_replace($task, ['sectionId' => $targetSection, 'position' => 1]);
        self::assertSame($placement, $this->request('POST', $sourceTask.'/placements', 201, $link, $csrf));
        $duplicate = ['error' => 'placement_exists'];
        self::assertSame($duplicate, $this->request('POST', $sourceTask.'/placements', 409, $link, $owner));
        $otherColumn = $this->request('GET', $target.'/board', 200, headers: $owner)['sections'][0]['id'];
        self::assertSame($duplicate, $this->request('POST', $sourceTask.'/placements', 409, array_replace($link, ['sectionId' => $otherColumn]), $owner));
        self::assertSame($task, $this->request('GET', $sourceTask, 200, headers: $member));
        self::assertSame([$blocker, $placement], $this->request('GET', $target.'/board', 200, headers: $member)['sections'][1]['tasks']);

        $changes = ['name' => 'Обновлённая задача', 'description' => "Детали\nНа двух досках"];
        $task = array_replace($task, $changes);
        $placement = array_replace($placement, $changes);
        self::assertSame($placement, $this->request('PATCH', $targetTask, 200, $changes, $member));
        self::assertSame([$task], $this->request('GET', $source.'/board', 200, headers: $member)['sections'][0]['tasks']);
        self::assertSame([$blocker, $placement], $this->request('GET', $target.'/board', 200, headers: $owner)['sections'][1]['tasks']);

        self::assertSame(['id' => $task['id']], $this->request('DELETE', $targetTask.'/placement', 200, headers: $csrf));
        self::assertSame(['error' => 'task_not_found'], $this->request('DELETE', $targetTask.'/placement', 404, headers: $member));
        self::assertSame(['error' => 'task_not_found'], $this->request('GET', $targetTask, 404, headers: $owner));
        self::assertSame([$blocker], $this->request('GET', $target.'/board', 200, headers: $member)['sections'][1]['tasks']);
        self::assertSame($task, $this->request('GET', $sourceTask, 200, headers: $owner));
        self::assertSame(['error' => 'archive_required'], $this->request('DELETE', $sourceTask.'/placement', 409, headers: $owner));
        self::assertSame($task, $this->request('GET', $sourceTask, 200, headers: $owner));
    }

    public function testTaskPlacementRequiresBothProjectsAndDoesNotDiscloseHiddenPlacements(): void
    {
        [, , $ownerToken] = $this->createAccount();
        [$memberId, $memberLogin, $memberToken] = $this->createAccount();
        $owner = ['HTTP_AUTHORIZATION' => 'Bearer '.$ownerToken];
        $member = ['HTTP_AUTHORIZATION' => 'Bearer '.$memberToken];
        $source = $this->createProjectForBoard($owner);
        $target = $this->createProjectForBoard($owner);
        $other = $this->createProjectForBoard($member);
        $sourceSection = $this->request('GET', $source.'/board', 200, headers: $owner)['sections'][0]['id'];
        $targetSection = $this->request('GET', $target.'/board', 200, headers: $owner)['sections'][1]['id'];
        $otherSection = $this->request('GET', $other.'/board', 200, headers: $member)['sections'][0]['id'];
        $task = $this->request('POST', $source.'/tasks', 201, ['name' => 'Видимая задача', 'sectionId' => $sourceSection], $owner);
        $this->taskIds[] = $task['id'];
        $sourceTask = $source.'/tasks/'.$task['id'];
        $targetTask = $target.'/tasks/'.$task['id'];
        $placement = array_replace($task, ['sectionId' => $targetSection]);
        $toTarget = ['targetProjectId' => (int) basename($target), 'sectionId' => $targetSection];
        $toOther = ['targetProjectId' => (int) basename($other), 'sectionId' => $otherSection];
        $missingProject = ['error' => 'project_not_found'];
        $missingTask = ['error' => 'task_not_found'];

        self::assertSame($missingProject, $this->request('POST', $sourceTask.'/placements', 404, $toOther, $member));
        $this->request('POST', $source.'/members', 200, ['login' => $memberLogin], $owner);
        self::assertSame($missingProject, $this->request('POST', $sourceTask.'/placements', 404, $toTarget, $member));
        self::assertSame($missingProject, $this->request('POST', $sourceTask.'/placements', 404, array_replace($toTarget, ['targetProjectId' => 2147483647]), $member));
        self::assertSame(['error' => 'section_not_found'], $this->request('POST', $sourceTask.'/placements', 404, array_replace($toOther, ['sectionId' => $targetSection]), $member));
        self::assertSame($missingTask, $this->request('POST', $other.'/tasks/'.$task['id'].'/placements', 404, [
            'targetProjectId' => (int) basename($source), 'sectionId' => $sourceSection,
        ], $member));
        self::assertSame(['error' => 'archive_required'], $this->request('DELETE', $sourceTask.'/placement', 409, headers: $member));

        $this->request('POST', $target.'/members', 200, ['login' => $memberLogin], $owner);
        self::assertSame($placement, $this->request('POST', $sourceTask.'/placements', 201, $toTarget, $owner));
        self::assertSame($placement, $this->request('GET', $targetTask, 200, headers: $member));
        $csrf = ['HTTP_X_CSRF_TOKEN' => $this->signIn($memberLogin)];
        $this->request('DELETE', $target.'/members/'.$memberId, 200, headers: $owner);

        foreach ([[$member, $member], [[], $csrf]] as [$read, $write]) {
            self::assertSame([(int) basename($source), (int) basename($other)], array_column($this->request('GET', self::COLLECTION, 200, headers: $read), 'id'));
            self::assertSame($task, $this->request('GET', $sourceTask, 200, headers: $read));
            self::assertSame([$task], $this->request('GET', $source.'/board', 200, headers: $read)['sections'][0]['tasks']);
            self::assertSame($missingProject, $this->request('GET', $target.'/board', 404, headers: $read));
            self::assertSame($missingProject, $this->request('GET', $targetTask, 404, headers: $read));
            self::assertSame($missingProject, $this->request('POST', $sourceTask.'/placements', 404, $toTarget, $write));
            self::assertSame($missingProject, $this->request('POST', $targetTask.'/placements', 404, $toOther, $write));
            self::assertSame($missingProject, $this->request('DELETE', $targetTask.'/placement', 404, headers: $write));
            self::assertSame(['error' => 'task_action_unavailable'], $this->request('DELETE', $sourceTask.'/placement', 409, headers: $write));
        }
        self::assertSame($placement, $this->request('GET', $targetTask, 200, headers: $owner));
    }

    public function testArchivePreservesSharedTaskAndLocksWritesAfterMembershipChanges(): void
    {
        $owner = ['HTTP_AUTHORIZATION' => 'Bearer '.$this->createAccount()[2]];
        [$memberId, $memberLogin, $memberToken] = $this->createAccount();
        $member = ['HTTP_AUTHORIZATION' => 'Bearer '.$memberToken];
        $source = $this->createProjectForBoard($owner);
        $target = $this->createProjectForBoard($owner);
        $sourceColumn = $this->request('GET', $source.'/board', 200, headers: $owner)['sections'][0]['id'];
        $targetColumn = $this->request('GET', $target.'/board', 200, headers: $owner)['sections'][1]['id'];
        $task = $this->request('POST', $source.'/tasks', 201, ['name' => 'Архивная общая задача', 'sectionId' => $sourceColumn], $owner);
        $id = $task['id'];
        $this->taskIds[] = $id;
        $global = '/api/tasks/'.$id;
        $local = $source.'/tasks/'.$id;
        $placement = ['targetProjectId' => (int) basename($target), 'sectionId' => $targetColumn];
        $this->request('POST', $local.'/placements', 201, $placement, $owner);
        $this->request('POST', $source.'/members', 200, ['login' => $memberLogin], $owner);
        $this->request('POST', $target.'/members', 200, ['login' => $memberLogin], $owner);
        $this->request('PATCH', $global.'/fields/deadline', 200, ['value' => '2026-12-22'], $member);
        $comment = $this->request('POST', $global.'/comments', 201, ['text' => 'Общий комментарий'], $member);
        $before = $this->request('GET', $global, 200, headers: $member);

        $this->request('DELETE', $target.'/members/'.$memberId, 200, headers: $owner);
        self::assertSame(['error' => 'task_action_unavailable'], $this->request('POST', $global.'/archive', 409, headers: $member));
        $this->request('POST', $global.'/archive', 200, headers: $owner);
        self::assertSame([], $this->request('GET', $source.'/board?query=Архивная', 200, headers: $owner)['taskOrder']);
        self::assertSame([], $this->request('GET', $target.'/board', 200, headers: $owner)['sections'][1]['tasks']);
        self::assertSame([$id], array_column($this->request('GET', $source.'/archived-tasks', 200, headers: $member)['tasks'], 'id'));
        $visible = $this->request('GET', $global, 200, headers: $member);
        self::assertIsString($visible['archivedAt']);
        self::assertSame([$before['placements'][0]], $visible['placements']);
        self::assertSame([$comment], $this->request('GET', $global.'/comments', 200, headers: $member));
        self::assertSame('archived', $this->request('GET', $global.'/history', 200, headers: $member)['events'][0]['operation']);
        $this->request('PATCH', $local, 404, ['name' => 'Попытка правки'], $owner);
        $this->request('PATCH', $local.'/placement', 404, ['sectionId' => $sourceColumn], $owner);
        $this->request('POST', $local.'/placements', 404, $placement, $owner);
        $this->request('DELETE', $local.'/placement', 404, headers: $owner);
        $this->request('PATCH', $global.'/fields/deadline', 404, ['value' => null], $owner);
        $this->request('POST', $global.'/comments', 404, ['text' => 'Попытка записи'], $owner);
        self::assertSame(['error' => 'task_action_unavailable'], $this->request('DELETE', $global.'/archive', 409, headers: $member));
        $this->request('POST', $target.'/members', 200, ['login' => $memberLogin], $owner);
        $this->request('DELETE', $global.'/archive', 200, headers: $member);
        self::assertSame($before, $this->request('GET', $global, 200, headers: $member));
        self::assertSame('restored', $this->request('GET', $global.'/history', 200, headers: $member)['events'][0]['operation']);
    }

    public function testPermanentDeletionChecksArchiveRevisionOwnershipAndPlacements(): void
    {
        [$ownerId, , $ownerToken] = $this->createAccount();
        [$memberId, $memberLogin, $memberToken] = $this->createAccount();
        [, , $otherToken] = $this->createAccount();
        $owner = ['HTTP_AUTHORIZATION' => 'Bearer '.$ownerToken];
        $member = ['HTTP_AUTHORIZATION' => 'Bearer '.$memberToken];
        $outsider = ['HTTP_AUTHORIZATION' => 'Bearer '.$otherToken];

        $source = $this->createProjectForBoard($owner);
        $target = $this->createProjectForBoard($owner);
        $targetId = (int) basename($target);
        $this->connection->update('project', ['code' => 'REM'], ['id' => (int) basename($source)]);
        $firstColumn = $this->request('GET', $source.'/board', 200, headers: $owner)['sections'][0]['id'];
        $secondColumn = $this->request('GET', $target.'/board', 200, headers: $owner)['sections'][1]['id'];
        $first = $this->createBoardTask($source, $firstColumn, 'Первая соседняя задача', $owner);
        $id = $this->createBoardTask($source, $firstColumn, 'Навсегда удаляемая задача', $owner);
        $last = $this->createBoardTask($source, $firstColumn, 'Последняя соседняя задача', $owner);
        $task = '/api/tasks/'.$id;
        $key = '/api/tasks/REM-'.$id;
        $this->request('POST', $source.'/tasks/'.$id.'/placements', 201, ['targetProjectId' => $targetId, 'sectionId' => $secondColumn], $owner);
        $this->request('POST', $source.'/members', 200, ['login' => $memberLogin], $owner);
        $this->request('POST', $target.'/members', 200, ['login' => $memberLogin], $owner);
        $field = $this->request('POST', $source.'/task-fields', 201, ['name' => 'Проверяющий', 'type' => 'text'], $owner);
        $this->request('PATCH', $task.'/fields/'.$field['key'], 200, ['value' => 'Удаляемое значение'], $owner);
        $this->request('PATCH', '/api/tasks/'.$first.'/fields/'.$field['key'], 200, ['value' => 'Сохранённое значение'], $owner);
        $this->request('POST', $task.'/comments', 201, ['text' => 'Удаляемый комментарий'], $owner);
        self::assertArrayNotHasKey('deleteConfirmation', $this->request('GET', $key, 200, headers: $owner));

        $this->request('POST', $task.'/archive', 200, headers: $owner);
        $archived = $this->request('GET', $key, 200, headers: $owner);
        self::assertArrayHasKey('deleteConfirmation', $archived);
        $original = ['confirmation' => $archived['deleteConfirmation']];
        self::assertMatchesRegularExpression('/^[0-9a-f]{64}$/', $original['confirmation']);
        $denied = ['error' => 'task_action_unavailable'];
        $missing = ['error' => 'task_not_found'];

        self::assertSame(['error' => 'invalid_task_action'], $this->request('DELETE', $task, 400, headers: $owner));
        self::assertSame($missing, $this->request('DELETE', $task, 404, $original, $outsider));
        self::assertArrayNotHasKey('deleteConfirmation', $this->request('GET', $task, 200, headers: $member));
        self::assertSame($denied, $this->request('DELETE', $task, 409, $original, $member));
        $this->request('DELETE', $target.'/members/'.$memberId, 200, headers: $owner);
        $partial = $this->request('GET', $task, 200, headers: $member);
        self::assertArrayNotHasKey('deleteConfirmation', $partial);
        self::assertCount(1, $partial['placements']);
        self::assertSame($denied, $this->request('DELETE', $task, 409, $original, $member));

        // Simulate a change in project ownership while the owner has a confirmation open.
        $this->connection->update('project', ['owner_id' => $memberId], ['id' => $targetId]);
        self::assertArrayNotHasKey('deleteConfirmation', $this->request('GET', $task, 200, headers: $owner));
        self::assertSame($denied, $this->request('DELETE', $task, 409, $original, $owner));
        $this->connection->update('project', ['owner_id' => $ownerId], ['id' => $targetId]);
        $this->request('POST', $target.'/members', 200, ['login' => $memberLogin], $owner);

        $position = $this->connection->fetchOne('SELECT position FROM task_placement WHERE task_id = ? AND project_id = ?', [$id, $targetId]);
        $this->connection->update('task_placement', ['position' => $position + 1], ['task_id' => $id, 'project_id' => $targetId]);
        self::assertSame($denied, $this->request('DELETE', $task, 409, $original, $owner));
        $this->connection->update('task_placement', ['position' => $position], ['task_id' => $id, 'project_id' => $targetId]);

        $csrf = ['HTTP_X_CSRF_TOKEN' => $this->signIn($memberLogin)];
        self::assertSame(['error' => 'invalid_csrf_token'], $this->request('DELETE', $task, 403, $original));
        $this->request('DELETE', $task.'/archive', 200, headers: $csrf);
        self::assertSame($denied, $this->request('DELETE', $task, 409, $original, $owner));
        $this->request('POST', $task.'/archive', 200, headers: $owner);
        // Even a repeated timestamp cannot revive a previous confirmation.
        $this->connection->update('task', ['archived_at' => $archived['archivedAt']], ['id' => $id]);
        self::assertSame($denied, $this->request('DELETE', $task, 409, $original, $owner));

        $board = $this->request('GET', $source.'/board', 200, headers: $owner);
        self::assertSame([$first, $last], array_column($board['sections'][0]['tasks'], 'id'));
        $current = $this->request('GET', $key, 200, headers: $owner);
        self::assertNotSame($original['confirmation'], $current['deleteConfirmation']);
        $body = ['confirmation' => $current['deleteConfirmation']];
        self::assertSame(['id' => $id], $this->request('DELETE', $task, 200, $body, $owner));
        self::assertSame($missing, $this->request('DELETE', $task, 404, $body, $owner));
        foreach ([$task, $key, $task.'/fields', $task.'/comments', $task.'/history'] as $path) {
            self::assertSame($missing, $this->request('GET', $path, 404, headers: $owner));
        }
        foreach ([$source, $target] as $project) {
            self::assertSame([], $this->request('GET', $project.'/archived-tasks', 200, headers: $owner)['tasks']);
            self::assertSame([], $this->request('GET', $project.'/board?query=Навсегда', 200, headers: $owner)['taskOrder']);
        }
        foreach (['task_placement', 'task_field_value', 'task_comment', 'task_history'] as $table) {
            self::assertSame(0, (int) $this->connection->fetchOne('SELECT COUNT(*) FROM '.$table.' WHERE task_id = ?', [$id]));
        }
        self::assertSame($board, $this->request('GET', $source.'/board', 200, headers: $owner));
        self::assertSame('Сохранённое значение', $this->connection->fetchOne(
            'SELECT value FROM task_field_value WHERE task_id = ?', [$first],
        ));
        self::assertContains($field, $this->request('GET', $source.'/task-fields', 200, headers: $owner));
    }

    public function testDeletionWaitsForConcurrentProjectOwnershipChange(): void
    {
        [$ownerId, , $ownerToken] = $this->createAccount();
        [$newOwnerId] = $this->createAccount();
        $owner = ['HTTP_AUTHORIZATION' => 'Bearer '.$ownerToken];
        $source = $this->createProjectForBoard($owner);
        $target = $this->createProjectForBoard($owner);
        $targetId = (int) basename($target);
        $from = $this->request('GET', $source.'/board', 200, headers: $owner)['sections'][0]['id'];
        $to = $this->request('GET', $target.'/board', 200, headers: $owner)['sections'][0]['id'];
        $id = $this->createBoardTask($source, $from, 'Гонка подтверждения', $owner);
        $this->request('POST', $source.'/tasks/'.$id.'/placements', 201, ['targetProjectId' => $targetId, 'sectionId' => $to], $owner);
        $task = '/api/tasks/'.$id;
        $this->request('POST', $task.'/archive', 200, headers: $owner);
        $confirmation = $this->request('GET', $task, 200, headers: $owner)['deleteConfirmation'];

        $params = $this->connection->getParams();
        $observer = DriverManager::getConnection($params);
        $writerPid = TestDatabase::connectionId($this->connection);
        $workerCode = <<<'PHP'
            require 'vendor/autoload.php';
            [$params, $ownerId, $taskId, $confirmation] = json_decode(stream_get_contents(STDIN), true, flags: JSON_THROW_ON_ERROR);
            $db = Doctrine\DBAL\DriverManager::getConnection($params);
            App\Tests\TestDatabase::setWorkerTimeout($db);
            echo App\Tests\TestDatabase::connectionId($db), PHP_EOL;
            $user = new App\Entity\User('deletion-worker');
            (new ReflectionProperty($user, 'id'))->setValue($user, $ownerId);
            $subtasks = new App\Board\TaskSubtaskStore($db);
            $lookup = new App\Board\TaskLookup(new App\Board\Boards($db, new App\Board\TaskHistory($db)), $subtasks);
            $result = (new App\Board\TaskDeletion($db, new App\Board\TaskArchiveStore($db), $lookup, $subtasks))->delete($taskId, $user, $confirmation);
            echo json_encode($result, JSON_THROW_ON_ERROR);
            PHP;
        $worker = null;
        $this->connection->beginTransaction();
        try {
            $this->connection->update('project', ['owner_id' => $newOwnerId], ['id' => $targetId]);
            $worker = proc_open([PHP_BINARY, '-r', $workerCode], [
                0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['redirect', 1],
            ], $pipes, dirname(__DIR__));
            self::assertIsResource($worker);
            fwrite($pipes[0], json_encode([$params, $ownerId, $id, $confirmation], JSON_THROW_ON_ERROR));
            fclose($pipes[0]);
            stream_set_timeout($pipes[1], 12);
            $workerPid = trim((string) fgets($pipes[1]));
            self::assertTrue(ctype_digit($workerPid), 'Unexpected worker output: '.$workerPid);
            $deadline = microtime(true) + 5;
            do {
                $blocked = TestDatabase::blocks($observer, $writerPid, (int) $workerPid);
                if (!$blocked) {
                    usleep(20_000);
                }
            } while (!$blocked && microtime(true) < $deadline);
            self::assertTrue($blocked, 'Deletion must wait for the pending ownership change.');
            $this->connection->commit();
            $result = stream_get_contents($pipes[1]);
            fclose($pipes[1]);
            $status = proc_close($worker);
            $worker = null;
            self::assertSame(0, $status, $result);
            self::assertSame('task_action_unavailable', json_decode($result, true, flags: JSON_THROW_ON_ERROR));
            self::assertSame(2, (int) $observer->fetchOne('SELECT COUNT(*) FROM task_placement WHERE task_id = ?', [$id]));
        } finally {
            if ($this->connection->isTransactionActive()) {
                $this->connection->rollBack();
            }
            if (is_resource($worker)) {
                proc_terminate($worker);
                fclose($pipes[1]);
                proc_close($worker);
            }
            $observer->close();
        }
    }

    public function testMovesUseTheChosenColumnAndKeepOtherPlacementsIndependent(): void
    {
        $owner = ['HTTP_AUTHORIZATION' => 'Bearer '.$this->createAccount()[2]];
        [, $memberLogin, $memberToken] = $this->createAccount();
        $member = ['HTTP_AUTHORIZATION' => 'Bearer '.$memberToken];
        $outsider = ['HTTP_AUTHORIZATION' => 'Bearer '.$this->createAccount()[2]];
        $source = $this->createProjectForBoard($owner);
        $other = $this->createProjectForBoard($owner);
        $this->request('POST', $source.'/members', 200, ['login' => $memberLogin], $owner);
        [$from, $to, $empty] = array_column($this->request('GET', $source.'/board', 200, headers: $owner)['sections'], 'id');
        $otherSection = $this->request('GET', $other.'/board', 200, headers: $owner)['sections'][0]['id'];
        [$first, $moved, $last, $anchor, $foreign] = [
            $this->createBoardTask($source, $from, 'Первая', $owner),
            $this->createBoardTask($source, $from, 'Общая', $owner),
            $this->createBoardTask($source, $from, 'Последняя', $owner),
            $this->createBoardTask($source, $to, 'Ориентир', $owner),
            $this->createBoardTask($other, $otherSection, 'Чужая', $owner),
        ];
        $path = $source.'/tasks/'.$moved.'/placement';
        $shared = $this->request('POST', $source.'/tasks/'.$moved.'/placements', 201, [
            'targetProjectId' => (int) basename($other), 'sectionId' => $otherSection,
        ], $owner);
        $this->connection->executeStatement('UPDATE task_placement SET position = position * 10 + 7 WHERE section_id = ?', [$from]);
        $before = ['sectionId' => $from, 'beforeTaskId' => $first];
        self::assertSame(['error' => 'unauthenticated'], $this->request('PATCH', $path, 401, $before));
        self::assertSame(['error' => 'project_not_found'], $this->request('PATCH', $path, 404, $before, $outsider));
        self::assertSame(['error' => 'task_not_found'], $this->request('PATCH', $source.'/tasks/'.$foreign.'/placement', 404, $before, $member));
        self::assertSame(['error' => 'section_not_found'], $this->request('PATCH', $path, 404, ['sectionId' => $otherSection], $member));
        foreach ([$first, $foreign, $moved, 2147483647] as $invalidAnchor) {
            self::assertSame(['error' => 'anchor_not_found'], $this->request('PATCH', $path, 404, [
                'sectionId' => $to, 'beforeTaskId' => $invalidAnchor,
            ], $member));
        }
        self::assertSame(['error' => 'anchor_not_found'], $this->request('PATCH', $path, 404, [
            'sectionId' => $from, 'beforeTaskId' => $moved,
        ], $member));
        foreach ([[], ['sectionId' => (string) $from], ['sectionId' => $from, 'beforeTaskId' => 0], ['sectionId' => $from, 'targetProjectId' => 1]] as $invalid) {
            self::assertSame(['error' => 'invalid_move'], $this->request('PATCH', $path, 400, $invalid, $member));
        }
        self::assertSame([7, 17, 27], array_column($this->request('GET', $source.'/board', 200, headers: $member)['sections'][0]['tasks'], 'position'));

        $csrf = ['HTTP_X_CSRF_TOKEN' => $this->signIn($memberLogin)];
        self::assertSame(['error' => 'invalid_csrf_token'], $this->request('PATCH', $path, 403, $before));
        $firstPosition = array_replace($shared, ['sectionId' => $from, 'position' => 0]);
        self::assertSame($firstPosition, $this->request('PATCH', $path, 200, $before, $csrf));
        self::assertSame($firstPosition, $this->request('PATCH', $path, 200, $before, $member));
        $this->assertBoardOrder($source, $member, [[$moved, $first, $last], [$anchor], []]);

        $this->request('PATCH', $path, 200, ['sectionId' => $from], $owner);
        $this->assertBoardOrder($source, $member, [[$first, $last, $moved], [$anchor], []]);
        $this->request('PATCH', $path, 200, ['sectionId' => $to, 'beforeTaskId' => $anchor], $member);
        $this->assertBoardOrder($source, $member, [[$first, $last], [$moved, $anchor], []]);
        $this->request('PATCH', $path, 200, ['sectionId' => $empty, 'beforeTaskId' => null], $member);
        $this->assertBoardOrder($source, $member, [[$first, $last], [$anchor], [$moved]]);
        self::assertSame($shared, $this->request('GET', $other.'/tasks/'.$moved, 200, headers: $owner));
    }

    public function testTaskCreationRecordsOneHistoryEventWithFirstPlacement(): void
    {
        [$authorId, , $token] = $this->createAccount();
        $owner = ['HTTP_AUTHORIZATION' => 'Bearer '.$token];
        $project = $this->createProjectForBoard($owner);
        $section = $this->request('GET', $project.'/board', 200, headers: $owner)['sections'][0]['id'];
        $taskId = $this->createBoardTask($project, $section, 'Задача с историей', $owner);

        self::assertEquals([[
            'operation' => 'created',
            'author_id' => $authorId,
            'project_id' => (int) basename($project),
            'old_values' => null,
            'new_values' => ['name' => 'Задача с историей', 'description' => '', 'sectionId' => $section, 'position' => 0],
        ]], $this->taskHistory($taskId));
        $created = new \DateTimeImmutable($this->connection->fetchOne(
            'SELECT created_at FROM task_history WHERE task_id = ?', [$taskId],
        ), new \DateTimeZone('UTC'));
        self::assertLessThan(60, abs(time() - $created->getTimestamp()));
    }

    public function testTaskHistoryRecordsSharedEditsAndPlacementChangesOnlyOnce(): void
    {
        [$ownerId, , $ownerToken] = $this->createAccount();
        [$memberId, $memberLogin] = $this->createAccount();
        $outsider = ['HTTP_AUTHORIZATION' => 'Bearer '.$this->createAccount()[2]];
        $owner = ['HTTP_AUTHORIZATION' => 'Bearer '.$ownerToken];
        $first = $this->createProjectForBoard($owner);
        $second = $this->createProjectForBoard($owner);
        $firstId = (int) basename($first);
        $secondId = (int) basename($second);
        [$left, $right] = array_column($this->request('GET', $first.'/board', 200, headers: $owner)['sections'], 'id');
        $other = $this->request('GET', $second.'/board', 200, headers: $owner)['sections'][0]['id'];
        $this->request('POST', $second.'/members', 200, ['login' => $memberLogin], $owner);
        $taskId = $this->createBoardTask($first, $left, 'Original', $owner);
        $neighbour = $this->createBoardTask($first, $left, 'Neighbour', $owner);
        $source = $first.'/tasks/'.$taskId;
        $target = $second.'/tasks/'.$taskId;
        $placement = ['targetProjectId' => $secondId, 'sectionId' => $other];

        $this->request('DELETE', $source.'/placement', 409, headers: $owner);
        $this->request('PATCH', $source, 404, ['name' => 'Unauthorized'], $outsider);
        $this->request('POST', $source.'/placements', 201, $placement, $owner);
        $this->request('POST', $source.'/placements', 409, $placement, $owner);
        $this->request('PATCH', $source.'/placement', 404, ['sectionId' => $left, 'beforeTaskId' => $taskId], $owner);
        self::assertCount(2, $this->taskHistory($taskId));

        $this->request('PATCH', $source.'/placement', 200, ['sectionId' => $left], $owner);
        $this->request('PATCH', $source.'/placement', 200, ['sectionId' => $left], $owner);
        $this->request('PATCH', $source.'/placement', 200, ['sectionId' => $right], $owner);
        $csrf = ['HTTP_X_CSRF_TOKEN' => $this->signIn($memberLogin)];
        $this->request('PATCH', $target, 200, ['name' => 'Renamed', 'description' => ''], $csrf);
        $this->request('PATCH', $target, 200, ['name' => 'Renamed'], $csrf);
        $this->request('POST', '/api/tasks/'.$taskId.'/comments', 201, ['text' => 'Discussion'], $csrf);

        $this->browser->restart();
        self::assertSame('Renamed', $this->request('GET', $source, 200, headers: $owner)['name']);
        $this->request('DELETE', $source.'/placement', 200, headers: $owner);
        $this->request('DELETE', $source.'/placement', 404, headers: $owner);
        self::assertCount(1, $this->taskHistory($neighbour));

        $events = $this->taskHistory($taskId);
        self::assertSame(['created', 'placement_added', 'moved', 'moved', 'updated', 'placement_removed'], array_column($events, 'operation'));
        self::assertSame([$firstId, $secondId, $firstId, $firstId, null, $firstId], array_column($events, 'project_id'));
        self::assertSame([$ownerId, $ownerId, $ownerId, $ownerId, $memberId, $ownerId], array_column($events, 'author_id'));
        self::assertEquals(['sectionId' => $other, 'position' => 0], $events[1]['new_values']);
        self::assertEquals(['sectionId' => $left, 'position' => 0, 'index' => 0], $events[2]['old_values']);
        self::assertEquals(['sectionId' => $left, 'position' => 1, 'index' => 1], $events[2]['new_values']);
        self::assertSame($events[2]['new_values'], $events[3]['old_values']);
        self::assertEquals(['sectionId' => $right, 'position' => 0, 'index' => 0], $events[3]['new_values']);
        self::assertEquals(['sectionId' => $right, 'position' => 0], $events[5]['old_values']);
        self::assertSame(['name' => 'Original'], $events[4]['old_values']);
        self::assertSame(['name' => 'Renamed'], $events[4]['new_values']);

        // Exercise the retention guarantee without adding a public deletion operation.
        $this->connection->delete('task', ['id' => $taskId]);
        self::assertSame($events, $this->taskHistory($taskId));
    }

    public function testTaskHistoryDistinguishesCompactionFromRealMovesInGappedColumn(): void
    {
        $owner = ['HTTP_AUTHORIZATION' => 'Bearer '.$this->createAccount()[2]];
        $project = $this->createProjectForBoard($owner);
        $section = $this->request('GET', $project.'/board', 200, headers: $owner)['sections'][0]['id'];
        $tasks = [
            $this->createBoardTask($project, $section, 'First', $owner),
            $this->createBoardTask($project, $section, 'Middle', $owner),
            $this->createBoardTask($project, $section, 'Last', $owner),
        ];
        [$first, $middle, $last] = $tasks;
        $this->connection->update('task_placement', ['position' => 4], ['task_id' => $last]);
        $this->connection->update('task_placement', ['position' => 2], ['task_id' => $middle]);

        $this->request('PATCH', $project.'/tasks/'.$first.'/placement', 200, ['sectionId' => $section, 'beforeTaskId' => $middle], $owner);
        $this->assertBoardOrder($project, $owner, [$tasks, [], []]);
        foreach ($tasks as $task) {
            self::assertCount(1, $this->taskHistory($task));
        }

        $this->connection->update('task_placement', ['position' => 4], ['task_id' => $last]);
        $this->connection->update('task_placement', ['position' => 2], ['task_id' => $middle]);
        $this->request('PATCH', $project.'/tasks/'.$middle.'/placement', 200, ['sectionId' => $section], $owner);
        $event = $this->taskHistory($middle)[1];
        self::assertEquals(['sectionId' => $section, 'position' => 2, 'index' => 1], $event['old_values']);
        self::assertEquals(['sectionId' => $section, 'position' => 2, 'index' => 2], $event['new_values']);
        $this->assertBoardOrder($project, $owner, [[$first, $last, $middle], [], []]);
    }

    public function testTaskHistoryWriteFailureRollsBackBoardChanges(): void
    {
        [$authorId, , $token] = $this->createAccount();
        $owner = ['HTTP_AUTHORIZATION' => 'Bearer '.$token];
        $first = $this->createProjectForBoard($owner);
        $second = $this->createProjectForBoard($owner);
        $third = $this->createProjectForBoard($owner);
        [$left, $right] = array_column($this->request('GET', $first.'/board', 200, headers: $owner)['sections'], 'id');
        $other = $this->request('GET', $second.'/board', 200, headers: $owner)['sections'][0]['id'];
        $thirdSection = $this->request('GET', $third.'/board', 200, headers: $owner)['sections'][0]['id'];
        $taskId = $this->createBoardTask($first, $left, 'Original', $owner);
        $this->createBoardTask($first, $left, 'Neighbour', $owner);
        $source = $first.'/tasks/'.$taskId;
        $this->request('POST', $source.'/placements', 201, ['targetProjectId' => (int) basename($second), 'sectionId' => $other], $owner);
        $boards = [];
        foreach ([$first, $second, $third] as $project) {
            $boards[$project] = $this->request('GET', $project.'/board', 200, headers: $owner);
        }
        $events = $this->taskHistory($taskId);
        $taskCount = $this->connection->fetchOne('SELECT count(*) FROM task');

        $mysql = Sql::isMysql($this->connection);
        $check = 'author_id <> '.(int) $authorId;
        if ($mysql) {
            $latestTime = $this->connection->fetchOne('SELECT MAX(created_at) FROM task_history WHERE author_id = ?', [$authorId]);
            $check .= ' OR created_at <= '.$this->connection->quote($latestTime);
        }
        $this->connection->executeStatement(
            'ALTER TABLE task_history ADD CONSTRAINT test_reject_history CHECK ('.$check.')'.($mysql ? '' : ' NOT VALID'),
        );
        try {
            $this->browser->catchExceptions(false);
            foreach ([
                ['POST', $first.'/tasks', ['name' => 'Rejected', 'sectionId' => $left]],
                ['PATCH', $source, ['name' => 'Rejected', 'description' => 'Discard me']],
                ['PATCH', $source.'/placement', ['sectionId' => $right]],
                ['POST', $source.'/placements', ['targetProjectId' => (int) basename($third), 'sectionId' => $thirdSection]],
                ['DELETE', $source.'/placement', null],
            ] as [$method, $path, $fields]) {
                try {
                    $this->browser->request($method, $path, server: $owner + ['CONTENT_TYPE' => 'application/json'], content: json_encode($fields, JSON_THROW_ON_ERROR));
                    self::fail('The database must reject the history insert for '.$method.' '.$path);
                } catch (DriverException $error) {
                    self::assertSame($mysql ? 'HY000' : '23514', $error->getSQLState());
                    self::assertStringContainsString('test_reject_history', $error->getMessage());
                }
            }

            foreach ($boards as $project => $board) {
                self::assertSame($board, $this->request('GET', $project.'/board', 200, headers: $owner));
            }
            self::assertSame($taskCount, $this->connection->fetchOne('SELECT count(*) FROM task'));
            self::assertSame($events, $this->taskHistory($taskId));
        } finally {
            $this->connection->executeStatement('ALTER TABLE task_history DROP CONSTRAINT test_reject_history');
        }
        $this->request('PATCH', $source, 200, ['name' => 'Accepted', 'description' => 'Keep me'], $owner);
        $written = $this->taskHistory($taskId);
        self::assertSame(['name' => 'Original', 'description' => ''], $written[2]['old_values']);
        self::assertSame(['name' => 'Accepted', 'description' => 'Keep me'], $written[2]['new_values']);
    }

    public function testVisibleTaskHistoryUsesCurrentProjectAccessAndNames(): void
    {
        [$ownerId, $ownerLogin, $ownerToken] = $this->createAccount();
        [$memberId, $memberLogin, $memberToken] = $this->createAccount();
        $owner = ['HTTP_AUTHORIZATION' => 'Bearer '.$ownerToken];
        $member = ['HTTP_AUTHORIZATION' => 'Bearer '.$memberToken];
        $outsider = ['HTTP_AUTHORIZATION' => 'Bearer '.$this->createAccount()[2]];
        $first = $this->createProjectForBoard($owner);
        $second = $this->createProjectForBoard($owner);
        $firstProject = $this->request('PATCH', $first, 200, ['name' => 'Stasis Tracker'], $owner);
        $hiddenProject = $this->request('PATCH', $second, 200, ['name' => 'Закрытый проект'], $owner);
        [$left, $right] = $this->request('GET', $first.'/board', 200, headers: $owner)['sections'];
        $hidden = $this->request('GET', $second.'/board', 200, headers: $owner)['sections'][0];
        $original = 'Согласовать общий сценарий сверки постоянной ссылки на обеих досках';
        $task = $this->createBoardTask($first, $left['id'], $original, $owner);
        $this->createBoardTask($first, $left['id'], 'Соседняя задача', $owner);
        $source = $first.'/tasks/'.$task;
        $target = $second.'/tasks/'.$task;
        $path = '/api/tasks/'.$task.'/history';
        self::assertSame(['error' => 'unauthenticated'], $this->request('GET', $path, 401));

        $this->request('POST', $first.'/members', 200, ['login' => $memberLogin], $owner);
        $this->request('POST', $source.'/placements', 201, [
            'targetProjectId' => $hiddenProject['id'], 'sectionId' => $hidden['id'],
        ], $owner);
        $this->request('PATCH', $source.'/placement', 200, ['sectionId' => $left['id']], $owner);
        $csrf = ['HTTP_X_CSRF_TOKEN' => $this->signIn($memberLogin)];
        $description = "Проверить положение карточки.\n".str_repeat('Сверить итог на обеих досках. ', 40);
        $this->request('PATCH', $source, 200, ['name' => 'Согласовать общий сценарий', 'description' => $description], $csrf);
        $this->request('PATCH', $source.'/placement', 200, ['sectionId' => $right['id']], $owner);
        $this->request('DELETE', $target.'/placement', 200, headers: $owner);

        $ownerPage = $this->request('GET', $path, 200, headers: $owner);
        $memberPage = $this->request('GET', $path, 200, headers: $member);
        self::assertSame($memberPage, $this->request('GET', $path, 200));
        self::assertNull($ownerPage['nextCursor']);
        self::assertNull($memberPage['nextCursor']);
        $events = $memberPage['events'];
        self::assertSame(['placement_removed', 'moved', 'updated', 'moved', 'placement_added', 'created'], array_column($ownerPage['events'], 'operation'));
        self::assertSame(['moved', 'updated', 'moved', 'created'], array_column($events, 'operation'));
        self::assertSame(['id' => $hiddenProject['id'], 'name' => 'Закрытый проект'], $ownerPage['events'][0]['project']);
        self::assertSame(['id' => $firstProject['id'], 'name' => 'Stasis Tracker'], $events[0]['project']);
        self::assertSame(['id' => $ownerId, 'login' => $ownerLogin], $events[0]['author']);
        self::assertSame(['id' => $memberId, 'login' => $memberLogin], $events[1]['author']);
        self::assertMatchesRegularExpression('/\A\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}\.\d{6}\+00:00\z/', $events[0]['createdAt']);
        self::assertSame($left['name'], $events[0]['oldValues']['sectionName']);
        self::assertSame($right['name'], $events[0]['newValues']['sectionName']);
        self::assertNull($events[1]['project']);
        self::assertEquals(['name' => $original, 'description' => ''], $events[1]['oldValues']);
        self::assertEquals(['name' => 'Согласовать общий сценарий', 'description' => $description], $events[1]['newValues']);
        self::assertSame($left['id'], $events[2]['oldValues']['sectionId']);
        self::assertSame($left['id'], $events[2]['newValues']['sectionId']);
        self::assertSame(0, $events[2]['oldValues']['index']);
        self::assertSame(1, $events[2]['newValues']['index']);
        self::assertSame(0, $events[2]['oldValues']['position']);
        self::assertSame(1, $events[2]['newValues']['position']);
        self::assertArrayNotHasKey('id', $events[0]);

        $this->request('PATCH', $first, 200, ['name' => 'Stasis Tracker QA'], $owner);
        $this->request('PATCH', $first.'/sections/'.$left['id'], 200, ['name' => 'Готово к проверке'], $owner);
        $renamed = $this->request('GET', $path, 200)['events'];
        self::assertSame('Stasis Tracker QA', $renamed[0]['project']['name']);
        self::assertSame('Готово к проверке', $renamed[0]['oldValues']['sectionName']);

        $empty = $this->createBoardTask($first, $right['id'], 'Задача до журнала', $owner);
        $this->connection->delete('task_history', ['task_id' => $empty]);
        self::assertSame(['events' => [], 'nextCursor' => null], $this->request('GET', '/api/tasks/'.$empty.'/history', 200));
        $missing = ['error' => 'task_not_found'];
        self::assertSame($missing, $this->request('GET', $path.'?cursor[]=invalid', 404, headers: $outsider));
        self::assertSame($missing, $this->request('GET', '/api/tasks/2147483648/history', 404, headers: $owner));
        self::assertSame($missing, $this->request('GET', '/api/tasks/2147483647/history', 404, headers: $outsider));

        $this->request('DELETE', $first.'/members/'.$memberId, 200, headers: $owner);
        self::assertSame($missing, $this->request('GET', $path, 404, headers: $member));
        self::assertSame($missing, $this->request('GET', $path, 404));
    }

    public function testVisibleTaskHistoryPaginatesOnlyVisibleEventsWithStableTies(): void
    {
        $owner = ['HTTP_AUTHORIZATION' => 'Bearer '.$this->createAccount()[2]];
        [, $memberLogin, $memberToken] = $this->createAccount();
        $member = ['HTTP_AUTHORIZATION' => 'Bearer '.$memberToken];
        $first = $this->createProjectForBoard($owner);
        $second = $this->createProjectForBoard($owner);
        $this->request('POST', $first.'/members', 200, ['login' => $memberLogin], $owner);
        $visible = $this->request('GET', $first.'/board', 200, headers: $owner)['sections'][0]['id'];
        $hiddenColumns = $this->request('GET', $second.'/board', 200, headers: $owner)['sections'];
        $task = $this->createBoardTask($first, $visible, 'Initial', $owner);
        $source = $first.'/tasks/'.$task;
        $path = '/api/tasks/'.$task.'/history';
        $this->request('POST', $source.'/placements', 201, [
            'targetProjectId' => (int) basename($second), 'sectionId' => $hiddenColumns[0]['id'],
        ], $owner);
        for ($i = 1; $i <= 21; ++$i) {
            $this->request('PATCH', $source, 200, ['name' => 'Edit '.$i], $owner);
            $this->request('PATCH', $second.'/tasks/'.$task.'/placement', 200, ['sectionId' => $hiddenColumns[$i % 2]['id']], $owner);
        }
        $this->connection->update('task_history', ['created_at' => '2026-12-01 10:00:00.654321'], ['task_id' => $task]);

        $firstPage = $this->request('GET', $path, 200, headers: $member);
        self::assertSame(array_map(fn ($i) => 'Edit '.$i, range(21, 2)), array_map(fn ($event) => $event['newValues']['name'], $firstPage['events']));
        self::assertStringEndsWith('-3', $firstPage['nextCursor'], 'Only visible rows contribute to the tie rank.');
        $cursorPath = $path.'?cursor='.rawurlencode($firstPage['nextCursor']);
        $this->request('PATCH', $source, 200, ['name' => 'New after first page'], $owner);
        $secondPage = $this->request('GET', $cursorPath, 200, headers: $member);
        self::assertSame(['Edit 1', 'Initial'], array_map(fn ($event) => $event['newValues']['name'], $secondPage['events']));
        self::assertNull($secondPage['nextCursor']);
        self::assertSame(['error' => 'invalid_cursor'], $this->request('GET', $cursorPath, 400, headers: $owner));
        $malformedCursor = 'x'.$firstPage['nextCursor'];
        self::assertSame(['error' => 'invalid_cursor'], $this->request('GET', $path.'?cursor='.$malformedCursor, 400, headers: $member));
        self::assertSame(['error' => 'invalid_cursor'], $this->request('GET', $path.'?cursor[]=invalid', 400, headers: $member));
    }


    public function testTypedFieldsRespectProjectAccessAndKeepStableValues(): void
    {
        [$ownerId, , $ownerToken] = $this->createAccount();
        [$assigneeId, $assigneeLogin, $assigneeToken] = $this->createAccount();
        [$peerId, $peerLogin, $peerToken] = $this->createAccount();
        $owner = ['HTTP_AUTHORIZATION' => 'Bearer '.$ownerToken];
        $assignee = ['HTTP_AUTHORIZATION' => 'Bearer '.$assigneeToken];
        $peer = ['HTTP_AUTHORIZATION' => 'Bearer '.$peerToken];
        $source = $this->createProjectForBoard($owner);
        $target = $this->createProjectForBoard($owner);
        $this->request('POST', $source.'/members', 200, ['login' => $assigneeLogin], $owner);
        $this->request('POST', $target.'/members', 200, ['login' => $peerLogin], $owner);
        $sourceSection = $this->request('GET', $source.'/board', 200, headers: $owner)['sections'][0]['id'];
        $targetSection = $this->request('GET', $target.'/board', 200, headers: $owner)['sections'][0]['id'];
        $taskId = $this->createBoardTask($source, $sourceSection, 'Проверить отправку', $owner);
        $zero = $this->createBoardTask($source, $sourceSection, 'Нулевая оценка', $owner);
        $ten = $this->createBoardTask($source, $sourceSection, 'Десять', $owner);
        $this->request('POST', $source.'/tasks/'.$taskId.'/placements', 201, [
            'targetProjectId' => (int) basename($target), 'sectionId' => $targetSection,
        ], $owner);

        $definitions = $source.'/task-fields';
        $number = $this->request('POST', $definitions, 201, ['name' => 'Оценка', 'type' => 'number'], $owner)['key'];
        $member = $this->request('POST', $definitions, 201, ['name' => 'Исполнитель', 'type' => 'member'], $owner)['key'];
        $duration = $this->request('POST', $definitions, 201, ['name' => 'Оценка времени', 'type' => 'duration'], $owner)['key'];
        $choice = $this->request('POST', $definitions, 201, ['name' => 'Приоритет', 'type' => 'choice',
            'options' => [['label' => 'Обычный'], ['label' => 'Высокий']]], $owner);
        $high = $choice['options'][1]['id'];
        $fields = '/api/tasks/'.$taskId.'/fields';
        $write = fn (string $key, ?string $value, int $status = 200) =>
            $this->request('PATCH', $fields.'/'.$key, $status, ['value' => $value], $owner);
        $read = fn (array $headers) => array_column($this->request('GET', $fields, 200, headers: $headers), null, 'key');

        $write($number, '02,50');
        $write($number, 'два', 422);
        foreach ([$zero => '0', $ten => '10'] as $id => $value) {
            $this->request('PATCH', '/api/tasks/'.$id.'/fields/'.$number, 200, ['value' => $value], $owner);
        }
        $write($duration, '90');
        self::assertSame('5400', $read($owner)[$duration]['value']);
        $write($duration, '1:30');
        $write($duration, '1:99', 422);
        $write($member, (string) $peerId, 422);
        $write($member, (string) $assigneeId);
        $write($choice['key'], $high);

        $sort = ['layout' => 'list', 'sort' => $number.'-asc', 'filters' => [['field' => $number, 'op' => 'lte', 'value' => '3']]];
        self::assertSame([$zero, $taskId], $this->request('GET', $source.'/board?'.http_build_query(
            array_replace($sort, ['filters' => json_encode($sort['filters'], JSON_THROW_ON_ERROR)])), 200, headers: $owner)['taskOrder']);
        $view = $this->request('POST', $source.'/views', 201, ['name' => 'Мои задачи', 'shared' => true, 'config' => [
            'layout' => 'list', 'fieldKeys' => [$duration], 'filters' => [['field' => $member, 'op' => 'is', 'value' => 'me']],
        ]], $owner);
        $viewUrl = $source.'/board?savedViewId='.$view['id'];
        self::assertSame([$taskId], $this->request('GET', $viewUrl, 200, headers: $assignee)['taskOrder']);
        self::assertSame([], $this->request('GET', $viewUrl, 200, headers: $owner)['taskOrder']);
        $this->request('GET', $viewUrl, 404, headers: $peer);
        $this->request('GET', $target.'/board?'.http_build_query(['filters' => json_encode([
            ['field' => $member, 'op' => 'is', 'value' => (string) $assigneeId],
        ], JSON_THROW_ON_ERROR)]), 422, headers: $peer);
        $this->request('PATCH', $fields.'/'.$member, 404, ['value' => null], $peer);

        $other = $read($peer);
        self::assertSame('2.5', $other[$number]['value']);
        self::assertSame('90', $other[$duration]['value']);
        self::assertSame(['key' => $member, 'name' => 'Исполнитель', 'type' => 'member', 'value' => null, 'unavailable' => true], $other[$member]);
        $timeline = '/api/tasks/'.$taskId.'/history';
        self::assertStringNotContainsString($assigneeLogin, json_encode($this->request('GET', $timeline, 200, headers: $peer), JSON_THROW_ON_ERROR));
        self::assertStringContainsString($assigneeLogin, json_encode($this->request('GET', $timeline, 200, headers: $owner), JSON_THROW_ON_ERROR));
        $this->request('DELETE', $source.'/members/'.$assigneeId, 200, headers: $owner);
        self::assertTrue($read($owner)[$member]['formerMember']);
        self::assertSame($assigneeLogin, $read($owner)[$member]['label']);
        $write($member, (string) $ownerId);
        $write($member, null);

        $this->request('PATCH', $definitions.'/'.$choice['key'], 200, ['name' => 'Приоритет',
            'options' => [['id' => $high, 'label' => 'Срочный']]], $owner);
        self::assertSame($high, $read($owner)[$choice['key']]['value']);
        self::assertSame('Срочный', $read($owner)[$choice['key']]['label']);
        $this->request('PATCH', $definitions.'/'.$choice['key'], 200, ['name' => 'Приоритет',
            'options' => [['label' => 'Новый вариант']]], $owner);
        self::assertSame($high, $read($owner)[$choice['key']]['value']);

        $subtask = $this->request('POST', '/api/tasks/'.$taskId.'/subtasks', 201, ['name' => 'Проверить результат'], $owner);
        self::assertSame(['deadline'], array_column($this->request('GET', '/api/tasks/'.$subtask['id'].'/fields', 200, headers: $owner), 'key'));
        $this->request('POST', '/api/tasks/'.$taskId.'/archive', 200, headers: $owner);
        $write($duration, null, 404);
        self::assertSame('90', $read($owner)[$duration]['value']);
    }

    public function testBoardFieldDisplayIsPersonalAndDoesNotChangeTaskData(): void
    {
        [$ownerId, , $ownerToken] = $this->createAccount();
        [, $memberLogin, $memberToken] = $this->createAccount();
        [, , $outsiderToken] = $this->createAccount();
        $owner = ['HTTP_AUTHORIZATION' => 'Bearer '.$ownerToken];
        $member = ['HTTP_AUTHORIZATION' => 'Bearer '.$memberToken];
        $outsider = ['HTTP_AUTHORIZATION' => 'Bearer '.$outsiderToken];
        $source = $this->createProjectForBoard($owner);
        $target = $this->createProjectForBoard($owner);
        $memberId = $this->request('POST', $source.'/members', 200, ['login' => $memberLogin], $owner)['id'];
        $read = $source.'/board?include=fields';
        $kanban = $source.'/board/fields/board';
        $list = $source.'/board/fields/list';
        $section = $this->request('GET', $source.'/board', 200, headers: $owner)['sections'][0]['id'];
        $task = $this->createBoardTask($source, $section, 'Задача с полями', $owner);
        $local = $this->request('POST', $source.'/task-fields', 201, ['name' => 'Ревьюер', 'type' => 'text'], $owner);
        $foreign = $this->request('POST', $target.'/task-fields', 201, ['name' => 'Другая дата', 'type' => 'date'], $owner);
        $taskFields = '/api/tasks/'.$task.'/fields';
        $this->request('PATCH', $taskFields.'/deadline', 200, ['value' => '2028-02-29'], $owner);
        $values = $this->request('PATCH', $taskFields.'/'.$local['key'], 200, ['value' => 'Анна Волкова'], $owner);
        $board = $this->request('GET', $source.'/board', 200, headers: $owner);
        $ordered = ['keys' => [$local['key'], 'deadline']];
        $hidden = ['keys' => []];
        self::assertSame($ordered, $this->request('PATCH', $kanban, 200, $ordered, $owner));
        self::assertSame($hidden, $this->request('PATCH', $list, 200, $hidden, $owner));

        $defaults = ['board' => null, 'list' => null];
        $definitions = [['key' => 'deadline', 'name' => 'Срок', 'type' => 'date'], $local];
        $memberBoard = $this->request('GET', $read, 200, headers: $member);
        self::assertSame(['definitions' => $definitions, 'views' => $defaults], $memberBoard['fieldDisplay']);
        self::assertSame($values, $memberBoard['sections'][0]['tasks'][0]['fields']);
        $this->request('GET', $source.'/task-fields', 404, headers: $member);
        self::assertSame($defaults, $this->request('GET', $target.'/board?include=fields', 200, headers: $owner)['fieldDisplay']['views']);
        $this->request('GET', $read, 404, headers: $outsider);
        $this->request('PATCH', $kanban, 404, $hidden, $outsider);
        $this->browser->request('PATCH', $source.'/board/fields/other', server: $owner);
        self::assertResponseStatusCodeSame(404);

        foreach ([
            '{"keys":{}}', '{"keys":null}', '{"keys":[],"accountId":'.$ownerId.'}',
            ['keys' => ['deadline', 'deadline']], ['keys' => [$foreign['key']]], ['keys' => [[]]],
        ] as $invalid) {
            $this->request('PATCH', $kanban, 422, $invalid, $owner);
        }

        $csrf = $this->signIn($memberLogin);
        $this->request('PATCH', $kanban, 403, $hidden);
        $this->request('PATCH', $kanban, 409, $hidden, ['HTTP_X_CSRF_TOKEN' => $csrf, 'HTTP_X_STASIS_ACCOUNT_ID' => (string) $ownerId]);
        $this->request('PATCH', $kanban, 200, $hidden, ['HTTP_X_CSRF_TOKEN' => $csrf, 'HTTP_X_STASIS_ACCOUNT_ID' => (string) $memberId]);
        self::assertSame(['board' => [], 'list' => null], $this->request('GET', $read, 200)['fieldDisplay']['views']);
        $renamed = $this->request('PATCH', $source.'/task-fields/'.$local['key'], 200, ['name' => 'Проверяющий'], $owner);
        $ownerBoard = $this->request('GET', $read, 200, headers: $owner);
        self::assertSame(['board' => $ordered['keys'], 'list' => []], $ownerBoard['fieldDisplay']['views']);
        self::assertSame($renamed, $ownerBoard['fieldDisplay']['definitions'][1]);
        self::assertSame($board, $this->request('GET', $source.'/board', 200, headers: $owner));
        $values[1]['name'] = $renamed['name'];
        self::assertSame($values, $this->request('GET', $taskFields, 200, headers: $owner));
        $this->request('DELETE', $source.'/members/'.$memberId, 200, headers: $owner);
        $this->request('PATCH', $list, 404, $hidden, $member);
    }

    public function testBoardSearchAndSavedViewsRespectProjectAndPersonalSettings(): void
    {
        [, , $token] = $this->createAccount();
        [, $login, $memberToken] = $this->createAccount();
        $owner = ['HTTP_AUTHORIZATION' => 'Bearer '.$token];
        $member = ['HTTP_AUTHORIZATION' => 'Bearer '.$memberToken];
        $project = $this->request('POST', self::COLLECTION, 201, ['name' => 'Проверка', 'code' => 'QA'], $owner);
        $this->projectIds[] = $project['id'];
        $path = self::COLLECTION.'/'.$project['id'];
        $other = $this->createProjectForBoard($owner);
        $memberId = $this->request('POST', $path.'/members', 200, ['login' => $login], $owner)['id'];
        $sections = $this->request('GET', $path.'/board', 200, headers: $owner)['sections'];
        $target = $this->request('GET', $other.'/board', 200, headers: $owner)['sections'][0]['id'];
        $work = $sections[1]['id'];
        $reviewer = $this->request('POST', $path.'/task-fields', 201, ['name' => 'Проверяющий', 'type' => 'text'], $owner)['key'];
        $run = $this->request('POST', $path.'/task-fields', 201, ['name' => 'Дата прогона', 'type' => 'date'], $owner)['key'];
        $foreign = $this->request('POST', $other.'/task-fields', 201, ['name' => 'Чужое поле', 'type' => 'text'], $owner)['key'];
        $first = $this->request('POST', $path.'/tasks', 201, [
            'sectionId' => $work, 'name' => 'Проверить паузу', 'description' => 'Переключение с геймпада',
        ], $owner)['id'];
        $this->taskIds[] = $first;
        $second = $this->request('POST', $path.'/tasks', 201, [
            'sectionId' => $work, 'name' => 'Проверить меню', 'description' => 'Кнопки геймпада',
        ], $owner)['id'];
        $this->taskIds[] = $second;
        $decoy = $this->request('POST', $path.'/tasks', 201, [
            'sectionId' => $sections[0]['id'], 'name' => 'Сборка', 'description' => 'Номер '.$first,
        ], $owner)['id'];
        $this->taskIds[] = $decoy;
        $this->request('POST', $path.'/tasks/'.$second.'/placements', 201, ['targetProjectId' => (int) basename($other), 'sectionId' => $target], $owner);
        foreach ([$first => '2026-12-23', $second => '2026-12-20'] as $task => $due) {
            foreach (['deadline' => $due, $reviewer => 'Илья Серов', $run => '2026-12-18'] as $key => $value) {
                $this->request('PATCH', "/api/tasks/$task/fields/$key", 200, ['value' => $value], $owner);
            }
        }
        $this->request('PATCH', "/api/tasks/$second/fields/$foreign", 200, ['value' => 'Заполнено на второй доске'], $owner);
        $original = $this->request('GET', $path.'/board?include=fields', 200, headers: $owner);
        $query = fn (array $params): string => $path.'/board?'.http_build_query($params, '', '&', PHP_QUERY_RFC3986);
        foreach (['ПАУЗ' => [$first], 'ГЕЙМП' => [$first, $second], 'ГеЙмП пауЗ' => [$first],
            (string) $first => [$first], 'qa-'.$second => [$second], 'нет совпадений' => []] as $term => $expected) {
            $result = $this->request('GET', $query(['query' => (string) $term, 'layout' => 'list']), 200, headers: $owner);
            self::assertSame($expected, $result['taskOrder']);
        }
        $filters = [
            ['field' => 'section', 'op' => 'is', 'value' => $work],
            ['field' => 'deadline', 'op' => 'on-or-before', 'value' => '2026-12-24'],
            ['field' => $reviewer, 'op' => 'contains', 'value' => 'ИЛЬ'],
            ['field' => $run, 'op' => 'on-or-after', 'value' => '2026-12-17'],
        ];
        $config = ['layout' => 'list', 'query' => 'ПРОВЕР гейм', 'sort' => 'deadline-asc', 'filters' => $filters,
            'fieldKeys' => [$run, $reviewer, 'deadline']];
        $invalid = [['field' => $foreign, 'op' => 'contains', 'value' => 'x']];
        $this->request('GET', $query(['filters' => json_encode($invalid)]), 422, headers: $owner);
        $this->request('GET', $query(['filters' => json_encode([['field' => 'deadline', 'op' => 'is', 'value' => '2026-02-31']])]), 422, headers: $owner);
        $saved = $this->request('POST', $path.'/views', 201, ['name' => 'Прогон', 'config' => $config], $owner);
        self::assertFalse($saved['shared']);
        self::assertSame([], $this->request('GET', $path.'/views', 200, headers: $member));
        $byName = $query(['savedView' => 'Прогон']);
        $this->request('GET', $byName, 404, headers: $member);
        $this->request('GET', $other.'/board?savedViewId='.$saved['id'], 404, headers: $owner);
        $opened = $this->request('GET', $byName, 200, headers: $owner);
        self::assertSame([$second, $first], $opened['taskOrder']);
        self::assertEquals($config, $opened['savedView']['config']);
        $this->request('PATCH', $path.'/views/'.$saved['id'], 404, ['shared' => true], $member);
        $this->request('PATCH', $path.'/views/'.$saved['id'], 200, ['shared' => true], $owner);
        $shared = $this->request('GET', $byName, 200, headers: $member);
        self::assertSame($opened['taskOrder'], $shared['taskOrder']);
        self::assertFalse($shared['savedView']['owned']);
        $copy = $this->request('POST', $path.'/views', 201, [
            'name' => 'Прогон', 'config' => array_replace($config, ['sort' => 'deadline-desc']),
        ], $member);
        self::assertFalse($copy['shared']);
        self::assertSame([$first, $second], $this->request('GET', $byName, 200, headers: $member)['taskOrder']);
        self::assertSame($opened['taskOrder'], $this->request('GET', $byName, 200, headers: $owner)['taskOrder']);
        self::assertSame($original, $this->request('GET', $path.'/board?include=fields', 200, headers: $owner));

        $defaultConfig = ['layout' => 'list', 'query' => 'qa-'.$second, 'fieldKeys' => null];
        foreach ([
            ['layout' => 'board', 'fieldKeys' => null],
            ['layout' => 'list', 'fieldKeys' => [$foreign]],
            ['layout' => 'list'],
        ] as $invalidConfig) {
            $this->request('POST', $path.'/views', 422, ['name' => 'Недопустимый вид', 'config' => $invalidConfig], $owner);
        }
        $personalFields = ['keys' => [$reviewer]];
        $this->request('PATCH', $path.'/board/fields/list', 200, $personalFields, $member);
        $default = $this->request('POST', $path.'/views', 201, ['name' => 'Исходный список', 'shared' => true, 'config' => $defaultConfig], $owner);
        $this->request('GET', $other.'/board?savedViewId='.$default['id'], 404, headers: $member);
        $pathToDefault = $query(['include' => 'fields', 'savedViewId' => $default['id']]);
        $restored = $this->request('GET', $pathToDefault, 200, headers: $member);
        self::assertNull($restored['savedView']['config']['fieldKeys']);
        self::assertSame([$second], $restored['taskOrder']);
        self::assertSame($personalFields['keys'], $restored['fieldDisplay']['views']['list']);
        $ordinary = $this->request('GET', $path.'/board?include=fields', 200, headers: $member);
        self::assertSame($ordinary['sections'][1]['tasks'][1], $restored['sections'][1]['tasks'][0]);
        self::assertContains('Заполнено на второй доске', array_column($restored['sections'][1]['tasks'][0]['fields'], 'value'));
        $empty = $this->request('POST', $path.'/views', 201, [
            'name' => 'Поля скрыты', 'config' => array_replace($defaultConfig, ['fieldKeys' => []]),
        ], $member);
        $restoredEmpty = $this->request('GET', $query(['savedViewId' => $empty['id']]), 200, headers: $member);
        self::assertSame([], $restoredEmpty['savedView']['config']['fieldKeys']);
        self::assertSame($restored['taskOrder'], $restoredEmpty['taskOrder']);

        $this->request('DELETE', $path.'/members/'.$memberId, 200, headers: $owner);
        $this->request('GET', $byName, 404, headers: $member);
        $this->request('GET', $pathToDefault, 404, headers: $member);
        $this->request('GET', $path.'/views', 404, headers: $member);
    }

    public function testProjectFieldsApplyToExistingTasksAndKeepTheirKeysAndValues(): void
    {
        [, , $token] = $this->createAccount();
        $owner = ['HTTP_AUTHORIZATION' => 'Bearer '.$token];
        $project = $this->createProjectForBoard($owner);
        $section = $this->request('GET', $project.'/board', 200, headers: $owner)['sections'][0]['id'];
        $old = $this->createBoardTask($project, $section, 'До добавления поля', $owner);
        $fields = $project.'/task-fields';
        self::assertSame([], $this->request('GET', $fields, 200, headers: $owner));
        $this->request('POST', $fields, 422, ['name' => 'Недопустимый тип', 'type' => 'unsupported'], $owner);
        $text = $this->request('POST', $fields, 201, ['name' => 'Ревьюер', 'type' => 'text'], $owner);
        $date = $this->request('POST', $fields, 201, ['name' => 'Дата прогона', 'type' => 'date'], $owner);
        $new = $this->createBoardTask($project, $section, 'После добавления поля', $owner);
        $oldPath = '/api/tasks/'.$old.'/fields';
        $newPath = '/api/tasks/'.$new.'/fields';
        $empty = [
            ['key' => 'deadline', 'name' => 'Срок', 'type' => 'date', 'value' => null],
            $text + ['value' => null],
            $date + ['value' => null],
        ];
        self::assertSame($empty, $this->request('GET', $oldPath, 200, headers: $owner));
        self::assertSame($empty, $this->request('GET', $newPath, 200, headers: $owner));
        $key = $text['key'];
        $this->request('PATCH', $oldPath.'/'.$key, 200, ['value' => 'Анна Волкова'], $owner);
        $this->request('PATCH', $newPath.'/'.$key, 200, ['value' => 'Илья Серов'], $owner);
        $this->request('PATCH', $oldPath.'/deadline', 200, ['value' => '2028-02-29'], $owner);
        $this->request('PATCH', $oldPath.'/'.$date['key'], 422, ['value' => '2028-02-30'], $owner);
        $this->request('PATCH', $oldPath.'/deadline', 422, ['value' => '2028-02-29T00:00:00+05:00'], $owner);
        $this->request('PATCH', $fields.'/'.$key, 422, ['name' => 'Проверяющий', 'type' => 'date'], $owner);
        $eventCount = count($this->taskHistory($old));
        $this->request('PATCH', $oldPath.'/deadline', 200, ['value' => '2028-02-29'], $owner);
        self::assertCount($eventCount, $this->taskHistory($old));
        $renamed = $this->request('PATCH', $fields.'/'.$key, 200, ['name' => 'Проверяющий'], $owner);
        self::assertSame(array_replace($text, ['name' => 'Проверяющий']), $renamed);
        self::assertSame($renamed + ['value' => 'Анна Волкова'], $this->request('GET', $oldPath, 200, headers: $owner)[1]);
        $after = $this->request('PATCH', $newPath.'/'.$key, 200, ['value' => null], $owner);
        self::assertSame($renamed + ['value' => null], $after[1]);
        $rows = $this->request('GET', $project.'/board?include=fields', 200, headers: $owner)['sections'][0]['tasks'];
        self::assertSame(['2028-02-29', 'Анна Волкова', null], array_column($rows[0]['fields'], 'value'));
        self::assertSame([null, null, null], array_column($rows[1]['fields'], 'value'));
        self::assertArrayNotHasKey('fields', $this->request('GET', $project.'/board', 200, headers: $owner)['sections'][0]['tasks'][0]);
    }

    public function testTaskFieldsAreSharedWithoutSharingFieldAdministrationOrPlacements(): void
    {
        [, , $ownerToken] = $this->createAccount();
        [, $memberLogin, $memberToken] = $this->createAccount();
        [, , $outsiderToken] = $this->createAccount();
        $owner = ['HTTP_AUTHORIZATION' => 'Bearer '.$ownerToken];
        $member = ['HTTP_AUTHORIZATION' => 'Bearer '.$memberToken];
        $outsider = ['HTTP_AUTHORIZATION' => 'Bearer '.$outsiderToken];
        $source = $this->createProjectForBoard($owner);
        $target = $this->createProjectForBoard($owner);
        $this->request('POST', $source.'/members', 200, ['login' => $memberLogin], $owner);
        $sourceSection = $this->request('GET', $source.'/board', 200, headers: $owner)['sections'][0]['id'];
        $targetSection = $this->request('GET', $target.'/board', 200, headers: $owner)['sections'][1]['id'];
        $taskId = $this->createBoardTask($source, $sourceSection, 'Общая задача', $owner);
        $privateId = $this->createBoardTask($target, $targetSection, 'Закрытая задача', $owner);
        $definition = ['name' => 'Ревьюер', 'type' => 'text'];
        $sourceField = $this->request('POST', $source.'/task-fields', 201, $definition, $owner);
        $targetField = $this->request('POST', $target.'/task-fields', 201, $definition, $owner);
        self::assertNotSame($sourceField['key'], $targetField['key']);
        $this->request('PATCH', $source.'/task-fields/'.$targetField['key'], 404, ['name' => 'Несвойственное поле'], $owner);
        $placement = ['targetProjectId' => (int) basename($target), 'sectionId' => $targetSection];
        $this->request('POST', $source.'/tasks/'.$taskId.'/placements', 201, $placement, $owner);
        $fields = '/api/tasks/'.$taskId.'/fields';
        $this->request('GET', $fields, 404, headers: $outsider);
        $this->request('GET', '/api/tasks/'.$privateId.'/fields', 404, headers: $member);
        $this->request('PATCH', '/api/tasks/'.$privateId.'/fields/'.$targetField['key'], 404, ['value' => 'Нет доступа'], $member);
        $this->request('GET', $target.'/task-fields', 404, headers: $member);
        $this->request('GET', $target.'/board?include=fields', 404, headers: $member);
        $this->request('POST', $source.'/task-fields', 404, $definition, $member);
        $this->request('PATCH', $target.'/task-fields/'.$targetField['key'], 404, ['name' => 'Другое'], $member);
        $this->request('PATCH', $fields.'/'.$targetField['key'], 404, ['value' => 'Нет доступа'], $outsider);
        $empty = $this->request('GET', $fields, 200, headers: $owner);
        self::assertSame($targetField + ['value' => null], $empty[2]);
        self::assertSame($empty, $this->request('GET', $fields, 200, headers: $member));
        self::assertSame($empty, $this->request('GET', $source.'/board?include=fields', 200, headers: $member)['sections'][0]['tasks'][0]['fields']);
        $this->request('PATCH', $fields.'/'.$targetField['key'], 200, ['value' => 'Общие данные'], $owner);
        $csrf = ['HTTP_X_CSRF_TOKEN' => $this->signIn($memberLogin)];
        $this->request('PATCH', $fields.'/'.$targetField['key'], 403, ['value' => 'Нет CSRF']);
        self::assertSame($empty, $this->request('PATCH', $fields.'/'.$targetField['key'], 200, ['value' => null], $member));
        self::assertSame($empty, $this->request('GET', $fields, 200, headers: $member));
        $values = $this->request('PATCH', $fields.'/'.$targetField['key'], 200, ['value' => 'Значение общей задачи'], $csrf);
        self::assertSame($targetField + ['value' => 'Значение общей задачи'], $values[2]);
        $targetTasks = $this->request('GET', $target.'/board?include=fields', 200, headers: $owner)['sections'][1]['tasks'];
        self::assertSame($values, $targetTasks[1]['fields']);
        $sourceTask = $this->request('GET', $source.'/board?include=fields', 200, headers: $member)['sections'][0]['tasks'][0];
        self::assertSame($values, $sourceTask['fields']);
        self::assertSame([$sourceSection, 0], [$sourceTask['sectionId'], $sourceTask['position']]);
        self::assertSame([$targetSection, 1], [$targetTasks[1]['sectionId'], $targetTasks[1]['position']]);
        self::assertCount(1, $this->request('GET', '/api/tasks/'.$taskId, 200, headers: $member)['placements']);
        $history = $this->request('GET', '/api/tasks/'.$taskId.'/history', 200, headers: $member)['events'][0];
        self::assertNull($history['project']);
        self::assertSame(['field' => $targetField + ['value' => 'Значение общей задачи']], $history['newValues']);
        $this->request('DELETE', $target.'/tasks/'.$taskId.'/placement', 200, headers: $owner);
        self::assertSame($values, $this->request('GET', $fields, 200, headers: $member));
        self::assertSame($empty, $this->request('PATCH', $fields.'/'.$targetField['key'], 200, ['value' => null], $member));
        self::assertSame($values, $this->request('PATCH', $fields.'/'.$targetField['key'], 200, ['value' => 'Значение общей задачи'], $member));
    }

    private function taskHistory(int $taskId): array
    {
        $events = $this->connection->fetchAllAssociative(
            'SELECT operation, author_id, project_id, old_values, new_values FROM task_history WHERE task_id = ? ORDER BY id',
            [$taskId],
        );
        foreach ($events as &$event) {
            foreach (['old_values', 'new_values'] as $field) {
                if (null !== $event[$field]) {
                    $event[$field] = json_decode($event[$field], true, flags: JSON_THROW_ON_ERROR);
                }
            }
        }

        return $events;
    }

    public static function writesWaitingForFirstSubtaskPlacement(): iterable
    {
        yield 'comment denied after losing access' => ['comment', false];
        yield 'comment allowed with access to the placement' => ['comment', true];
        yield 'field denied after losing access' => ['field', false];
        yield 'text edit denied after losing access' => ['edit', false];
    }

    #[DataProvider('writesWaitingForFirstSubtaskPlacement')]
    public function testSubtaskWriteUsesVisibilityAfterWaitingForFirstPlacement(string $operation, bool $visibleAfter): void
    {
        [$ownerId, , $ownerToken] = $this->createAccount();
        [$memberId, $memberLogin, $memberToken] = $this->createAccount();
        $owner = ['HTTP_AUTHORIZATION' => 'Bearer '.$ownerToken];
        $member = ['HTTP_AUTHORIZATION' => 'Bearer '.$memberToken];
        $source = $this->createProjectForBoard($owner);
        $target = $this->createProjectForBoard($owner);
        $this->request('POST', $source.'/members', 200, ['login' => $memberLogin], $owner);
        if ($visibleAfter) {
            $this->request('POST', $target.'/members', 200, ['login' => $memberLogin], $owner);
        }
        $from = $this->request('GET', $source.'/board', 200, headers: $owner)['sections'][0]['id'];
        $to = $this->request('GET', $target.'/board', 200, headers: $owner)['sections'][0]['id'];
        $parent = $this->createBoardTask($source, $from, 'Родитель с доступом участника', $owner);
        $child = $this->request('POST', '/api/tasks/'.$parent.'/subtasks', 201, ['name' => 'Внутренняя подзадача'], $owner)['id'];
        $this->taskIds[] = $child;
        $reference = '/api/tasks/'.$child;
        self::assertSame([], $this->request('GET', $reference, 200, headers: $member)['placements']);

        $params = $this->connection->getParams();
        $observer = DriverManager::getConnection($params);
        $writerPid = TestDatabase::connectionId($this->connection);
        $workerCode = <<<'PHP'
            require 'vendor/autoload.php';
            [$params, $operation, $memberId, $child] = json_decode(stream_get_contents(STDIN), true, flags: JSON_THROW_ON_ERROR);
            $db = Doctrine\DBAL\DriverManager::getConnection($params);
            App\Tests\TestDatabase::setWorkerTimeout($db);
            echo App\Tests\TestDatabase::connectionId($db), PHP_EOL;
            $history = new App\Board\TaskHistory($db);
            $result = match ($operation) {
                'comment' => (new App\Board\TaskCommentStore($db))->create($child, $memberId, 'Текст после ожидания', App\Board\TaskCommentSource::Api),
                'field' => (new App\Board\TaskFields($db, new App\Board\TaskFieldStore($db), $history))
                    ->change($child, $memberId, 'deadline', (object) ['value' => '2026-12-29']),
                'edit' => (new App\Board\TaskSubtasks($db, new App\Board\TaskSubtaskStore($db), $history, new App\Board\Boards($db, $history)))
                    ->edit($child, $memberId, null, 'Текст после ожидания'),
            };
            echo json_encode($result, JSON_THROW_ON_ERROR);
            PHP;

        $worker = null;
        $this->connection->beginTransaction();
        try {
            $history = new TaskHistory($this->connection);
            $subtasks = new \App\Board\TaskSubtasks(
                $this->connection, new \App\Board\TaskSubtaskStore($this->connection), $history,
                new Boards($this->connection, $history),
            );
            $placement = $subtasks->place($child, $ownerId, (int) basename($target), $to);
            self::assertIsArray($placement);
            self::assertSame($to, $placement['sectionId']);

            $worker = proc_open([PHP_BINARY, '-r', $workerCode], [
                0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['redirect', 1],
            ], $pipes, dirname(__DIR__));
            self::assertIsResource($worker);
            fwrite($pipes[0], json_encode([$params, $operation, $memberId, $child], JSON_THROW_ON_ERROR));
            fclose($pipes[0]);
            stream_set_timeout($pipes[1], 12);
            $workerPid = trim((string) fgets($pipes[1]));
            self::assertTrue(ctype_digit($workerPid), 'Unexpected worker output: '.$workerPid);
            $deadline = microtime(true) + 5;
            do {
                $blocked = TestDatabase::blocks($observer, $writerPid, (int) $workerPid);
                if (!$blocked) {
                    usleep(20_000);
                }
            } while (!$blocked && microtime(true) < $deadline);
            self::assertTrue($blocked, 'The waiting write must use its own connection and wait for placement to commit.');
            $this->connection->commit();

            $response = stream_get_contents($pipes[1]);
            fclose($pipes[1]);
            $exit = proc_close($worker);
            $worker = null;
            self::assertSame(0, $exit, $response);
            $result = json_decode($response, true, flags: JSON_THROW_ON_ERROR);
            $comments = $this->request('GET', $reference.'/comments', 200, headers: $owner);
            if ($visibleAfter) {
                self::assertSame('Текст после ожидания', $result['text']);
                self::assertSame($memberId, $result['author']['id']);
                self::assertSame([$result], $comments);
                self::assertSame($to, $this->request('GET', $reference, 200, headers: $member)['placements'][0]['sectionId']);
            } else {
                self::assertSame([], $comments, 'A request which lost access must not insert a comment.');
                self::assertSame('edit' === $operation ? 'task_not_found' : null, $result);
                self::assertNull($observer->fetchOne('SELECT deadline FROM task WHERE id = ?', [$child]));
                self::assertSame('', $observer->fetchOne('SELECT description FROM task WHERE id = ?', [$child]));
                self::assertNotContains('updated', array_column($this->taskHistory($child), 'operation'));
                $this->request('GET', $reference, 404, headers: $member);
            }
        } finally {
            if ($this->connection->isTransactionActive()) {
                $this->connection->rollBack();
            }
            if (is_resource($worker)) {
                proc_terminate($worker);
                fclose($pipes[1]);
                proc_close($worker);
            }
            $observer->close();
        }
    }

    public static function firstSubtaskPlacementOperations(): iterable
    {
        yield 'place while parent placement is removed' => ['place'];
        yield 'detach while source project membership is revoked' => ['detach'];
    }

    #[DataProvider('firstSubtaskPlacementOperations')]
    public function testFirstSubtaskPlacementRechecksSourceAfterWaitingForTarget(string $operation): void
    {
        [$ownerId, , $ownerToken] = $this->createAccount();
        [$memberId, $memberLogin, $memberToken] = $this->createAccount();
        $owner = ['HTTP_AUTHORIZATION' => 'Bearer '.$ownerToken];
        $member = ['HTTP_AUTHORIZATION' => 'Bearer '.$memberToken];
        $source = $this->createProjectForBoard($owner);
        $other = $this->createProjectForBoard($owner);
        $target = $this->createProjectForBoard($owner);
        $sourceId = (int) basename($source);
        $otherId = (int) basename($other);
        $targetId = (int) basename($target);
        $this->request('POST', $source.'/members', 200, ['login' => $memberLogin], $owner);
        $this->request('POST', $target.'/members', 200, ['login' => $memberLogin], $owner);
        $from = $this->request('GET', $source.'/board', 200, headers: $owner)['sections'][0]['id'];
        $alternative = $this->request('GET', $other.'/board', 200, headers: $owner)['sections'][0]['id'];
        $to = $this->request('GET', $target.'/board', 200, headers: $member)['sections'][0]['id'];
        $parent = $this->createBoardTask($source, $from, 'Родитель с двумя размещениями', $owner);
        $this->request('POST', $source.'/tasks/'.$parent.'/placements', 201,
            ['targetProjectId' => $otherId, 'sectionId' => $alternative], $owner);
        $child = $this->request('POST', '/api/tasks/'.$parent.'/subtasks', 201, ['name' => 'Подзадача без размещения'], $owner)['id'];
        $this->taskIds[] = $child;
        $reference = '/api/tasks/'.$child;
        self::assertSame($parent, $this->request('GET', $reference, 200, headers: $member)['parent']['id']);

        $params = $this->connection->getParams();
        $observer = DriverManager::getConnection($params);
        $ownerBoards = new Boards($observer, new TaskHistory($observer));
        $writerPid = TestDatabase::connectionId($this->connection);
        $workerCode = <<<'PHP'
            require 'vendor/autoload.php';
            [$params, $operation, $parent, $child, $memberId, $projectId, $sectionId] =
                json_decode(stream_get_contents(STDIN), true, flags: JSON_THROW_ON_ERROR);
            $db = Doctrine\DBAL\DriverManager::getConnection($params);
            App\Tests\TestDatabase::setWorkerTimeout($db);
            echo App\Tests\TestDatabase::connectionId($db), PHP_EOL;
            $history = new App\Board\TaskHistory($db);
            $service = new App\Board\TaskSubtasks($db, new App\Board\TaskSubtaskStore($db), $history, new App\Board\Boards($db, $history));
            $result = 'place' === $operation
                ? $service->place($child, $memberId, $projectId, $sectionId)
                : $service->detach($parent, $child, $memberId, $projectId, $sectionId);
            echo json_encode($result, JSON_THROW_ON_ERROR);
            PHP;

        $worker = null;
        $this->connection->beginTransaction();
        try {
            $this->connection->fetchOne('SELECT id FROM project WHERE id = ?'.Sql::writeLock($this->connection), [$targetId]);
            $worker = proc_open([PHP_BINARY, '-r', $workerCode], [
                0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['redirect', 1],
            ], $pipes, dirname(__DIR__));
            self::assertIsResource($worker);
            fwrite($pipes[0], json_encode([$params, $operation, $parent, $child, $memberId, $targetId, $to], JSON_THROW_ON_ERROR));
            fclose($pipes[0]);
            stream_set_timeout($pipes[1], 12);
            $workerPid = trim((string) fgets($pipes[1]));
            self::assertTrue(ctype_digit($workerPid), 'Unexpected worker output: '.$workerPid);
            $deadline = microtime(true) + 5;
            do {
                $blocked = TestDatabase::blocks($observer, $writerPid, (int) $workerPid);
                if (!$blocked) {
                    usleep(20_000);
                }
            } while (!$blocked && microtime(true) < $deadline);
            self::assertTrue($blocked, 'Placement must wait for the target project after checking the source.');

            TestDatabase::setWorkerTimeout($observer, 3);
            if ('place' === $operation) {
                self::assertSame(['id' => $parent], $ownerBoards->removePlacement($sourceId, $parent, $ownerId));
            } else {
                self::assertSame(1, $observer->delete('project_member', ['project_id' => $sourceId, 'user_id' => $memberId]));
            }
            $this->connection->commit();

            $response = stream_get_contents($pipes[1]);
            fclose($pipes[1]);
            $exit = proc_close($worker);
            $worker = null;
            self::assertSame(0, $exit, $response);
            self::assertSame([], $observer->fetchFirstColumn('SELECT project_id FROM task_placement WHERE task_id = ?', [$child]),
                'Losing access while waiting must not create a placement on the target board.');
            self::assertSame('task_not_found', json_decode($response, true, flags: JSON_THROW_ON_ERROR));
            $this->request('GET', $reference, 404, headers: $member);
            self::assertSame($parent, $this->request('GET', $reference, 200, headers: $owner)['parent']['id']);
            self::assertNotContains('placement_added', array_column($this->taskHistory($child), 'operation'));
        } finally {
            if ($this->connection->isTransactionActive()) {
                $this->connection->rollBack();
            }
            if (is_resource($worker)) {
                proc_terminate($worker);
                fclose($pipes[1]);
                proc_close($worker);
            }
            $observer->close();
        }
    }

    public static function concurrentBoardWrites(): iterable
    {
        yield 'move in the opposite direction' => ['moveTask'];
        yield 'append a new task' => ['createTask'];
        yield 'append another placement' => ['placeTask'];
        yield 'remove a placement' => ['removePlacement'];
    }

    #[DataProvider('concurrentBoardWrites')]
    public function testMoveSerializesWithAnotherPlacementWrite(string $operation): void
    {
        [$authorId, , $token] = $this->createAccount();
        $owner = ['HTTP_AUTHORIZATION' => 'Bearer '.$token];
        $project = $this->createProjectForBoard($owner);
        $other = $this->createProjectForBoard($owner);
        $projectId = (int) basename($project);
        $otherId = (int) basename($other);
        [$left, $right] = array_column($this->request('GET', $project.'/board', 200, headers: $owner)['sections'], 'id');
        $otherSection = $this->request('GET', $other.'/board', 200, headers: $owner)['sections'][0]['id'];
        $a = $this->createBoardTask($project, $left, 'A', $owner);
        $b = $this->createBoardTask($project, $left, 'B', $owner);
        $x = $this->createBoardTask($project, $right, 'X', $owner);
        $y = $this->createBoardTask($project, $right, 'Y', $owner);
        $external = $this->createBoardTask($other, $otherSection, 'External', $owner);
        $this->request('POST', $project.'/tasks/'.$x.'/placements', 201, [
            'targetProjectId' => $otherId, 'sectionId' => $otherSection,
        ], $owner);
        $args = match ($operation) {
            'moveTask' => [$projectId, $x, $left, $b],
            'createTask' => [$projectId, $right, 'New', ''],
            'placeTask' => [$otherId, $external, $projectId, $right],
            'removePlacement' => [$projectId, $x],
        };
        $args[] = $authorId;
        $connectionParams = $this->connection->getParams();
        $reader = DriverManager::getConnection($connectionParams);
        $readerBoards = new Boards($reader, new TaskHistory($reader));
        $before = $readerBoards->read($projectId);
        $historySql = 'SELECT count(*) FROM task_history WHERE task_id = ?';
        $previousCount = $reader->fetchOne($historySql, [$a]);
        $writerPid = TestDatabase::connectionId($this->connection);
        $workerCode = <<<'PHP'
            require 'vendor/autoload.php';
            $params = json_decode(stream_get_contents(STDIN), true, flags: JSON_THROW_ON_ERROR);
            $db = Doctrine\DBAL\DriverManager::getConnection($params);
            App\Tests\TestDatabase::setWorkerTimeout($db);
            echo App\Tests\TestDatabase::connectionId($db), PHP_EOL;
            $boards = new App\Board\Boards($db, new App\Board\TaskHistory($db));
            echo json_encode($boards->{$argv[1]}(...json_decode($argv[2], true, flags: JSON_THROW_ON_ERROR)), JSON_THROW_ON_ERROR);
            PHP;
        $worker = null;
        $this->connection->beginTransaction();
        try {
            $moved = (new Boards($this->connection, new TaskHistory($this->connection)))->moveTask($projectId, $a, $right, $x, $authorId);
            self::assertSame($right, $moved['sectionId']);
            $worker = proc_open(
                [PHP_BINARY, '-r', $workerCode, $operation, json_encode($args, JSON_THROW_ON_ERROR)],
                [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['redirect', 1]],
                $pipes,
                dirname(__DIR__),
            );
            self::assertIsResource($worker);
            fwrite($pipes[0], json_encode($connectionParams, JSON_THROW_ON_ERROR));
            fclose($pipes[0]);
            stream_set_timeout($pipes[1], 12);
            $ready = trim((string) fgets($pipes[1]));
            self::assertTrue(ctype_digit($ready), 'Unexpected worker output: '.$ready);
            $pid = (int) $ready;
            $deadline = microtime(true) + 5;
            do {
                $blocked = TestDatabase::blocks($reader, $writerPid, $pid);
                if (!$blocked) {
                    usleep(20_000);
                }
            } while (!$blocked && microtime(true) < $deadline);
            self::assertTrue($blocked, 'The second database connection must wait for the first writer.');
            self::assertSame($before, $readerBoards->read($projectId), 'Uncommitted ordering must be invisible.');
            self::assertSame($previousCount, $reader->fetchOne($historySql, [$a]), 'Uncommitted events must be invisible.');
            $this->connection->commit();
            $output = stream_get_contents($pipes[1]);
            fclose($pipes[1]);
            $exit = proc_close($worker);
            $worker = null;
            self::assertSame(0, $exit, $output);
            $written = json_decode($output, true, flags: JSON_THROW_ON_ERROR);
            self::assertIsArray($written);
            if ('createTask' === $operation) {
                $this->taskIds[] = $written['id'];
            }
            $expected = match ($operation) {
                'moveTask' => [[$x, $b], [$a, $y], []],
                'createTask', 'placeTask' => [[$b], [$a, $x, $y, $written['id']], []],
                'removePlacement' => [[$b], [$a, $y], []],
            };
            self::assertSame((int) $previousCount + 1, (int) $reader->fetchOne($historySql, [$a]));
            $events = $this->taskHistory($written['id']);
            $secondEvent = end($events);
            self::assertSame(match ($operation) {
                'moveTask' => 'moved',
                'createTask' => 'created',
                'placeTask' => 'placement_added',
                'removePlacement' => 'placement_removed',
            }, $secondEvent['operation']);
            self::assertSame($projectId, $secondEvent['project_id']);
            if (in_array($operation, ['moveTask', 'removePlacement'], true)) {
                self::assertSame(1, $secondEvent['old_values']['position']);
            }
            $sections = $readerBoards->read($projectId)['sections'];
            self::assertSame($expected, array_map(static fn (array $section): array => array_column($section['tasks'], 'id'), $sections));
            $positions = array_column($sections[1]['tasks'], 'position');
            self::assertSame('removePlacement' === $operation ? [0, 2] : array_keys($positions), $positions);
            self::assertSame([$external, $x], array_column($readerBoards->read($otherId)['sections'][0]['tasks'], 'id'));
        } finally {
            if ($this->connection->isTransactionActive()) {
                $this->connection->rollBack();
            }
            if (is_resource($worker)) {
                proc_terminate($worker);
                fclose($pipes[1]);
                proc_close($worker);
            }
            $reader->close();
        }
    }

    private function assertBoardOrder(string $project, array $headers, array $expected): void
    {
        $sections = $this->request('GET', $project.'/board', 200, headers: $headers)['sections'];
        self::assertSame($expected, array_map(static fn (array $section): array => array_column($section['tasks'], 'id'), $sections));
        foreach ($sections as $section) {
            self::assertSame(array_keys($section['tasks']), array_column($section['tasks'], 'position'));
        }
    }

    private function createBoardTask(string $project, int $section, string $name, array $headers): int
    {
        $task = $this->request('POST', $project.'/tasks', 201, ['sectionId' => $section, 'name' => $name], $headers);
        $this->taskIds[] = $task['id'];

        return $task['id'];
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
