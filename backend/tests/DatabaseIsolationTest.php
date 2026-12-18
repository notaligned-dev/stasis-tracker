<?php

namespace App\Tests;

use App\Board\TaskRelationStore;
use App\Board\TaskSubtaskStore;
use App\Database\Sql;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Exception\DriverException;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Console\Tester\CommandTester;

final class DatabaseIsolationTest extends KernelTestCase
{
    public function testDoctrineUsesTheDedicatedTestDatabase(): void
    {
        self::bootKernel();

        $connection = self::getContainer()->get(Connection::class);
        self::assertSame(['stasis_test', 'stasis_test'], TestDatabase::identity($connection));
        if (Sql::isMysql($connection)) {
            self::assertSame(['+00:00', 'READ-COMMITTED'], $connection->fetchNumeric(
                'SELECT @@session.time_zone, @@session.transaction_isolation',
            ));
        }
    }

    public function testDatabaseDriverAndCredentialsFollowTheTestConfiguration(): void
    {
        self::bootKernel();
        $connection = self::getContainer()->get(Connection::class);
        $driver = $_SERVER['STASIS_DB_DRIVER'] ?? 'pgsql';
        $expectedHost = 'mysql' === $driver ? $_SERVER['TEST_MYSQL_HOST'] : $_SERVER['TEST_POSTGRES_HOST'];

        self::assertSame('pdo_'.$driver, $connection->getParams()['driver']);
        self::assertSame($expectedHost, $connection->getParams()['host']);
        self::assertSame('stasis_test', $connection->getParams()['dbname']);
        self::assertSame('stasis_test', $connection->getParams()['user']);
    }

    public function testTheDatabaseEnforcesTaskLinkConstraints(): void
    {
        $db = $this->migratedDatabase();
        $db->beginTransaction();
        try {
            [$first, $second, $third] = self::tasks($db, 3);
            $db->insert('task_subtask', ['parent_id' => $first, 'child_id' => $third]);

            self::assertRejected($db, 'INSERT INTO task_subtask (parent_id, child_id) VALUES (?, ?)', [$first, $first], '23514', 3819);
            self::assertRejected($db, 'INSERT INTO task_subtask (parent_id, child_id) VALUES (?, ?)', [$second, $third], '23505', 1062);
            self::assertRejected($db, "INSERT INTO task_relation (first_task_id, second_task_id, kind) VALUES (?, ?, 'blocks')", [$second, $first], '23514', 3819);
            self::assertRejected($db, "INSERT INTO task_relation (first_task_id, second_task_id, kind) VALUES (?, ?, 'blocks')", [$second, 2147483647], '23503', 1452);
            $db->delete('task', ['id' => $first]);
            self::assertFalse($db->fetchOne('SELECT child_id FROM task_subtask WHERE child_id = ?', [$third]));
        } finally {
            $db->rollBack();
        }
    }

    public function testDependencyCycleCheckTraversesLongChains(): void
    {
        $db = $this->migratedDatabase();
        $db->beginTransaction();
        try {
            $ids = self::tasks($db, 1003);
            $edges = [];
            for ($i = 1; $i < count($ids); ++$i) {
                $edges[] = '('.$ids[$i - 1].', '.$ids[$i].", 'blocks')";
            }
            $db->executeStatement('INSERT INTO task_relation (first_task_id, second_task_id, kind) VALUES '.implode(', ', $edges));

            $relations = new TaskRelationStore($db, new TaskSubtaskStore($db));
            self::assertTrue($relations->wouldCycle($ids[1002], $ids[0]));
            self::assertFalse($relations->wouldCycle($ids[0], $ids[1002]));
        } finally {
            $db->rollBack();
        }
    }

    private function migratedDatabase(): Connection
    {
        $kernel = self::bootKernel();
        $db = self::getContainer()->get(Connection::class);
        self::assertSame(['stasis_test', 'stasis_test'], TestDatabase::identity($db));
        $migration = new CommandTester((new Application($kernel))->find('doctrine:migrations:migrate'));
        $migration->execute(['--no-interaction' => true, '--allow-no-migration' => true]);
        $migration->assertCommandIsSuccessful();

        return $db;
    }

    /** @return list<int> */
    private static function tasks(Connection $db, int $count): array
    {
        $name = 'sql-constraints-'.bin2hex(random_bytes(6));
        $values = implode(', ', array_fill(0, $count, "(?, '')"));
        $db->executeStatement('INSERT INTO task (name, description) VALUES '.$values, array_fill(0, $count, $name));

        return array_map(intval(...), $db->fetchFirstColumn('SELECT id FROM task WHERE name = ? ORDER BY id', [$name]));
    }

    private static function assertRejected(Connection $db, string $sql, array $params, string $pgsqlState, int $mysqlCode): void
    {
        try {
            $db->transactional(static fn () => $db->executeStatement($sql, $params));
            self::fail('The database accepted an invalid task link.');
        } catch (DriverException $error) {
            if (Sql::isMysql($db)) {
                self::assertSame($mysqlCode, (int) $error->getCode());
            } else {
                self::assertSame($pgsqlState, $error->getSQLState());
            }
        }
    }
}
