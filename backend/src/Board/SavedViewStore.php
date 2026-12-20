<?php

declare(strict_types=1);

namespace App\Board;

use App\Database\Sql;
use App\Project\ProjectWriteLock;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Doctrine\DBAL\ParameterType;

final class SavedViewStore
{
    private const ACCESS = <<<'SQL'
        SELECT 1 FROM project
        WHERE project.id = :project AND (project.owner_id = :account OR EXISTS (
            SELECT 1 FROM project_member WHERE project_id = project.id AND user_id = :account
        ))
        SQL;

    public function __construct(private Connection $connection)
    {
    }

    public function list(int $project, int $account): array
    {
        $data = $this->connection->fetchAllAssociative(<<<'SQL'
            SELECT v.id, v.name, v.author_id, u.login AS author, v.shared, v.config
            FROM project_saved_view v JOIN app_user u ON u.id = v.author_id
            WHERE v.project_id = :project AND (v.shared OR v.author_id = :account) AND EXISTS (
            SQL.PHP_EOL.self::ACCESS.PHP_EOL.<<<'SQL'
            ) AND (
                v.author_id = :account OR EXISTS (
                    SELECT 1 FROM project p WHERE p.id = v.project_id AND p.owner_id = v.author_id
                ) OR EXISTS (
                    SELECT 1 FROM project_member m WHERE m.project_id = v.project_id AND m.user_id = v.author_id
                )
            )
            ORDER BY (v.author_id = :account) DESC, v.name, v.id
            SQL, ['project' => $project, 'account' => $account]);

        return array_map(fn (array $row): array => $this->view($row, $account), $data);
    }

    public function create(int $project, int $account, string $login, string $name, bool $shared, array $config): array|string
    {
        return $this->connection->transactional(function () use ($project, $account, $login, $name, $shared, $config): array|string {
            return ProjectWriteLock::active($this->connection, $project)
                ? $this->insert($project, $account, $login, $name, $shared, $config) : 'project_not_found';
        });
    }

    private function insert(int $project, int $account, string $login, string $name, bool $shared, array $config): array|string
    {
        $mysql = Sql::isMysql($this->connection);
        $configJson = json_encode($config, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
        $configType = $mysql ? 'JSON' : 'JSONB';
        $insert = <<<SQL
            INSERT INTO project_saved_view (project_id, author_id, name, shared, config)
            SELECT :project, :account, :name, :shared, CAST(:config AS $configType)
            WHERE EXISTS (
            SQL.PHP_EOL.self::ACCESS.PHP_EOL.')';
        if (!$mysql) {
            $insert .= ' ON CONFLICT (project_id, author_id, name) DO NOTHING';
        }
        try {
            $id = Sql::insertId($this->connection, $insert, [
                'project' => $project, 'account' => $account, 'name' => $name, 'shared' => $shared, 'config' => $configJson,
            ], ['shared' => ParameterType::BOOLEAN]);
        } catch (UniqueConstraintViolationException) {
            return 'saved_view_name_taken';
        }
        if (false === $id) {
            return false === $this->connection->fetchOne(self::ACCESS, ['project' => $project, 'account' => $account])
                ? 'project_not_found' : 'saved_view_name_taken';
        }

        return $this->view([
            'id' => $id, 'name' => $name, 'author_id' => $account, 'author' => $login, 'shared' => $shared, 'config' => $configJson,
        ], $account);
    }

    public function share(int $project, int $account, string $login, int $id, bool $shared): ?array
    {
        return $this->connection->transactional(function () use ($project, $account, $login, $id, $shared): ?array {
            if (!ProjectWriteLock::active($this->connection, $project)) {
                return null;
            }
            $updated = $this->connection->executeStatement(<<<'SQL'
                UPDATE project_saved_view SET shared = :shared
                WHERE id = :id AND project_id = :project AND author_id = :account AND EXISTS (
                SQL.PHP_EOL.self::ACCESS.PHP_EOL.')',
                ['project' => $project, 'account' => $account, 'id' => $id, 'shared' => $shared], ['shared' => ParameterType::BOOLEAN]);
            if (0 === $updated) {
                return null;
            }

            $row = $this->connection->fetchAssociative('SELECT id, name, author_id, shared, config FROM project_saved_view WHERE id = ?', [$id]);

            return $this->view($row + ['author' => $login], $account);
        });
    }

    private function view(array $row, int $account): array
    {
        return [
            'id' => (int) $row['id'], 'name' => $row['name'], 'author' => $row['author'],
            'owned' => $account === (int) $row['author_id'], 'shared' => (bool) $row['shared'],
            'config' => json_decode($row['config'], true, flags: JSON_THROW_ON_ERROR),
        ];
    }
}
