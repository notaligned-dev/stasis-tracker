<?php

declare(strict_types=1);

namespace Stasis\Cli;

use RuntimeException;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;

final class ProjectMemberCommand extends ApiCommand
{
    public const ACTIONS = [
        'list' => 'Показать владельца и участников проекта',
        'add' => 'Добавить существующего пользователя по логину',
        'remove' => 'Удалить участника по ID из состава проекта',
    ];

    public function __construct(private string $action, ApiClient $api)
    {
        parent::__construct('projects:members:'.$action, $api);
        $this->setDescription(self::ACTIONS[$action]);
        $this->addArgument('id', InputArgument::REQUIRED, 'Числовой ID проекта из projects:list или projects:create');

        if ('add' === $action) {
            $this->addArgument('login', InputArgument::REQUIRED, 'Точный логин существующей учётной записи');
            $this->setHelp('Для добавления попросите у пользователя его логин. Свой логин можно узнать через whoami.');
        }
        if ('remove' === $action) {
            $this->addArgument('user-id', InputArgument::REQUIRED, 'Числовой ID участника из projects:members:list или projects:members:add');
        }
    }

    protected function fetch(InputInterface $input): array
    {
        $id = $this->positiveId($input->getArgument('id'), 'Укажите корректный числовой ID проекта.');
        $path = '/projects/'.$id.'/members';

        return match ($this->action) {
            'list' => $this->listMembers($path),
            'add' => $this->member($this->api->request('POST', $path, data: ['login' => $input->getArgument('login')])),
            'remove' => $this->removeMember($path, $input->getArgument('user-id')),
        };
    }

    protected function format(array $data): string
    {
        if ('remove' === $this->action) {
            return sprintf('Доступ пользователя с ID %d отозван.', $data['id']);
        }

        $members = 'list' === $this->action ? $data : [$data];
        $line = static fn (array $member): string => sprintf(
            '%s (ID %d) — %s',
            $member['login'],
            $member['id'],
            'owner' === $member['role'] ? 'владелец' : 'участник',
        );

        return implode(PHP_EOL, array_map($line, $members));
    }

    private function listMembers(string $path): array
    {
        $data = $this->api->request('GET', $path);
        if (!is_array($data)) {
            throw new RuntimeException('API вернул JSON в неожиданном формате.');
        }

        return array_map($this->member(...), $data);
    }

    private function removeMember(string $path, string $userId): array
    {
        $id = $this->positiveId($userId, 'Укажите корректный числовой ID участника.');
        $data = $this->api->request('DELETE', $path.'/'.$id);
        if ($id !== ($data->id ?? null)) {
            throw new RuntimeException('API вернул JSON в неожиданном формате.');
        }

        return ['id' => $id];
    }

    private function member(mixed $data): array
    {
        if (!is_int($data->id ?? null) || $data->id <= 0 || !is_string($data->login ?? null)
            || !in_array($data->role ?? null, ['owner', 'member'], true)) {
            throw new RuntimeException('API вернул JSON в неожиданном формате.');
        }

        return ['id' => $data->id, 'login' => $data->login, 'role' => $data->role];
    }
}
