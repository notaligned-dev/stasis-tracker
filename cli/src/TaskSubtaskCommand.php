<?php

declare(strict_types=1);

namespace Stasis\Cli;

use InvalidArgumentException;
use RuntimeException;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;

final class TaskSubtaskCommand extends ApiCommand
{
    public const ACTIONS = [
        'tasks:subtask-create' => 'Создать подзадачу внутри родительской задачи',
        'tasks:subtask-find' => 'Найти доступную задачу для привязки',
        'tasks:subtask-link' => 'Привязать существующую задачу как подзадачу',
        'tasks:subtask-detach' => 'Отсоединить подзадачу без удаления',
        'tasks:subtask-place' => 'Добавить внутреннюю подзадачу на доску',
        'tasks:edit' => 'Изменить название или описание задачи по глобальному ID',
    ];

    public function __construct(private string $action, ApiClient $api)
    {
        parent::__construct($action, $api);
        $this->setDescription(self::ACTIONS[$action]);
        $argument = in_array($action, ['tasks:subtask-place', 'tasks:edit'], true) ? 'task-id' : 'parent-id';
        $this->addArgument($argument, InputArgument::REQUIRED, 'Числовой ID задачи');
        if (in_array($action, ['tasks:subtask-link', 'tasks:subtask-detach'], true)) {
            $this->addArgument('child-id', InputArgument::REQUIRED, 'Числовой ID подзадачи');
        }
        if ('tasks:subtask-create' === $action) {
            $this->addArgument('name', InputArgument::REQUIRED, 'Название подзадачи');
        }
        if ('tasks:subtask-find' === $action) {
            $this->addArgument('query', InputArgument::REQUIRED, 'Название, числовой ID или ключ задачи');
        }
        if ('tasks:edit' === $action) {
            $this->addOption('name', null, InputOption::VALUE_REQUIRED, 'Название задачи');
        }
        if (in_array($action, ['tasks:subtask-create', 'tasks:edit'], true)) {
            $this->addOption('description', null, InputOption::VALUE_REQUIRED, 'Описание задачи');
        }
        if (in_array($action, ['tasks:subtask-detach', 'tasks:subtask-place'], true)) {
            $this->addOption('project', null, InputOption::VALUE_REQUIRED, 'Числовой ID целевого проекта');
            $this->addOption('section', null, InputOption::VALUE_REQUIRED, 'Числовой ID целевой колонки');
        }
    }

    protected function fetch(InputInterface $input): array
    {
        $argument = in_array($this->action, ['tasks:subtask-place', 'tasks:edit'], true) ? 'task-id' : 'parent-id';
        $taskId = $this->positiveId($input->getArgument($argument), 'Укажите числовой ID задачи.');
        $path = '/tasks/'.$taskId;
        if (in_array($this->action, ['tasks:subtask-link', 'tasks:subtask-detach'], true)) {
            $childId = $this->positiveId($input->getArgument('child-id'), 'Укажите числовой ID подзадачи.');
            $path .= '/subtasks/'.$childId;
        }

        $data = match ($this->action) {
            'tasks:subtask-create' => $this->api->request('POST', $path.'/subtasks', 201, $this->fields($input)),
            'tasks:subtask-find' => $this->api->request('GET', $path.'/subtask-candidates?query='.rawurlencode($input->getArgument('query'))),
            'tasks:subtask-link' => $this->api->request('PUT', $path),
            'tasks:subtask-detach' => $this->api->request('DELETE', $path, 200, $this->target($input)),
            'tasks:subtask-place' => $this->api->request('POST', $path.'/placements', 200, $this->target($input)),
            'tasks:edit' => $this->api->request('PATCH', $path, 200, $this->fields($input)),
        };

        if ('tasks:subtask-find' === $this->action) {
            if (!is_array($data)) {
                throw new RuntimeException('API вернул JSON в неожиданном формате.');
            }
            return array_map(static fn (object $item): array => [
                'id' => $item->id, 'name' => $item->name, 'placement' => (array) $item->placement,
            ], $data);
        }
        if (!is_int($data->id ?? null) || $data->id < 1) {
            throw new RuntimeException('API вернул JSON в неожиданном формате.');
        }

        return (array) $data;
    }

    protected function format(array $data): string
    {
        if ('tasks:subtask-find' === $this->action) {
            return $data ? implode(PHP_EOL, array_map(static fn (array $candidate): string =>
                sprintf('%s · %s · %s / %s', $candidate['placement']['key'] ?? 'ID '.$candidate['id'],
                    $candidate['name'], $candidate['placement']['projectName'], $candidate['placement']['sectionName']), $data))
                : 'Нет задач, которые можно привязать.';
        }
        $label = match ($this->action) {
            'tasks:subtask-create' => 'Создана подзадача',
            'tasks:subtask-link' => 'Подзадача привязана',
            'tasks:subtask-detach' => 'Подзадача отсоединена',
            'tasks:subtask-place' => 'Подзадача добавлена на доску',
            'tasks:edit' => 'Задача обновлена',
        };

        return $label.' (ID '.$data['id'].')';
    }

    private function fields(InputInterface $input): array
    {
        $fields = array_filter([
            'name' => 'tasks:subtask-create' === $this->action ? $input->getArgument('name') : $input->getOption('name'),
            'description' => $input->getOption('description'),
        ], static fn (?string $value): bool => null !== $value);
        if ([] === $fields) {
            throw new InvalidArgumentException('Передайте --name или --description.');
        }

        return $fields;
    }

    private function target(InputInterface $input): ?array
    {
        $project = $input->getOption('project');
        $section = $input->getOption('section');
        if (null === $project && null === $section && 'tasks:subtask-detach' === $this->action) {
            return null;
        }
        if (null === $project || null === $section) {
            throw new InvalidArgumentException('Укажите --project и --section.');
        }

        return [
            'projectId' => $this->positiveId($project, 'Укажите числовой ID проекта.'),
            'sectionId' => $this->positiveId($section, 'Укажите числовой ID колонки.'),
        ];
    }
}
