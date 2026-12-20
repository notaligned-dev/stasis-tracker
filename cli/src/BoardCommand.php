<?php

declare(strict_types=1);

namespace Stasis\Cli;

use InvalidArgumentException;
use RuntimeException;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;

final class BoardCommand extends ApiCommand
{
    public const ACTIONS = [
        'projects:board' => 'Показать доску проекта с ID колонок и задач',
        'projects:archived-tasks' => 'Показать архивные задачи проекта',
        'projects:sections:create' => 'Создать колонку',
        'projects:sections:rename' => 'Переименовать колонку',
        'tasks:create' => 'Добавить задачу в колонку проекта',
        'tasks:show' => 'Посмотреть задачу по ID, ключу или на конкретной доске',
        'tasks:update' => 'Изменить название или описание задачи',
        'tasks:place' => 'Разместить существующую задачу в другом проекте',
        'tasks:move' => 'Переместить карточку на доске проекта',
        'tasks:unplace' => 'Убрать размещение задачи с доски проекта',
        'tasks:archive' => 'Перенести задачу целиком в архив',
        'tasks:complete' => 'Отметить задачу выполненной',
        'tasks:reopen' => 'Вернуть задачу в работу',
        'tasks:restore' => 'Вернуть архивную задачу в прежние колонки',
    ];

    public function __construct(private string $action, ApiClient $api)
    {
        parent::__construct($action, $api);
        $this->setDescription(self::ACTIONS[$action]);
        if (in_array($action, ['tasks:archive', 'tasks:restore', 'tasks:complete', 'tasks:reopen'], true)) {
            $this->addArgument('task-id', InputArgument::REQUIRED, 'Числовой ID задачи');

            return;
        }
        if ('tasks:show' === $action) {
            $this->addArgument('reference', InputArgument::REQUIRED, 'Числовой ID задачи, ключ размещения или ID проекта при двух аргументах');
            $this->addArgument('task-id', InputArgument::OPTIONAL, 'Числовой ID задачи на выбранной доске');
            $this->setHelp("Чтение по ID или ключу\n  php cli/stasis tasks:show SA-13 --json\n\nЧтение с выбранной доски\n  php cli/stasis tasks:show 4 13 --json");
            return;
        }
        $this->addArgument('project-id', InputArgument::REQUIRED, 'Числовой ID проекта');

        if ('projects:board' === $action) {
            $this->addOption('query', null, InputOption::VALUE_REQUIRED, 'Название, описание, числовой ID или ключ задачи');
            $this->addOption('layout', null, InputOption::VALUE_REQUIRED, 'Режим: board или list');
            $this->addOption('sort', null, InputOption::VALUE_REQUIRED, 'manual, id-asc, name-asc, deadline-asc или deadline-desc');
            $this->addOption('filter', null, InputOption::VALUE_REQUIRED | InputOption::VALUE_IS_ARRAY,
                'Условие поле:оператор:значение, например section:is:2, field_7:lte:3 или field_8:is:me');
            $this->addOption('saved-view', null, InputOption::VALUE_REQUIRED, 'Открыть доступное сохранённое представление по имени');
            $this->addOption('saved-view-id', null, InputOption::VALUE_REQUIRED, 'Открыть представление по ID при совпадающих именах');
        }
        if (in_array($action, ['projects:sections:rename', 'tasks:create'], true)) {
            $this->addArgument('section-id', InputArgument::REQUIRED, 'Числовой ID колонки');
        }
        if (in_array($action, ['tasks:update', 'tasks:place', 'tasks:move', 'tasks:unplace'], true)) {
            $this->addArgument('task-id', InputArgument::REQUIRED, 'Числовой ID задачи');
        }
        if ('tasks:place' === $action) {
            $this->addArgument('target-project-id', InputArgument::REQUIRED, 'Числовой ID целевого проекта');
            $this->addArgument('section-id', InputArgument::REQUIRED, 'Числовой ID колонки в целевом проекте');
        }
        if ('tasks:move' === $action) {
            $this->addArgument('section-id', InputArgument::REQUIRED, 'Числовой ID колонки на этой доске');
            $this->addOption('before', null, InputOption::VALUE_REQUIRED, 'ID карточки, перед которой нужно вставить задачу. Без параметра задача помещается в конец колонки.');
        }
        if (in_array($action, ['projects:sections:create', 'projects:sections:rename', 'tasks:create'], true)) {
            $this->addArgument('name', InputArgument::REQUIRED, 'Название');
        }
        if ('tasks:update' === $action) {
            $this->addOption('name', null, InputOption::VALUE_REQUIRED, 'Новое название задачи');
        }
        if (in_array($action, ['tasks:create', 'tasks:update'], true)) {
            $this->addOption('description', null, InputOption::VALUE_REQUIRED, 'Описание задачи');
        }
    }

    protected function fetch(InputInterface $input): array
    {
        if ('tasks:show' === $this->action) {
            return $this->showTask($input);
        }
        if (in_array($this->action, ['tasks:archive', 'tasks:restore'], true)) {
            $taskId = $this->argumentId($input, 'task-id', 'задачи');

            return $this->taskReference($this->api->request('tasks:archive' === $this->action ? 'POST' : 'DELETE',
                '/tasks/'.$taskId.'/archive'), $taskId);
        }
        if (in_array($this->action, ['tasks:complete', 'tasks:reopen'], true)) {
            $taskId = $this->argumentId($input, 'task-id', 'задачи');
            $completed = 'tasks:complete' === $this->action;
            $data = $this->api->request('PUT', '/tasks/'.$taskId.'/completion', 200, ['completed' => $completed]);
            if (($data->completed ?? null) !== $completed) {
                throw new RuntimeException('API вернул JSON в неожиданном формате.');
            }

            return $this->taskReference($data, $taskId) + ['completed' => $completed];
        }
        $path = '/projects/'.$this->argumentId($input, 'project-id', 'проекта');
        $sections = $path.'/sections';
        $tasks = $path.'/tasks';

        return match ($this->action) {
            'projects:board' => $this->board($this->api->request('GET', $path.'/board'.$this->boardQuery($input))),
            'projects:archived-tasks' => $this->archivedTasks($this->api->request('GET', $path.'/archived-tasks')),
            'projects:sections:create' => $this->section($this->api->request(
                'POST', $sections, 201, ['name' => $input->getArgument('name')],
            )),
            'projects:sections:rename' => $this->section($this->api->request(
                'PATCH', $sections.'/'.$this->argumentId($input, 'section-id', 'колонки'), 200, ['name' => $input->getArgument('name')],
            )),
            'tasks:create' => $this->task($this->api->request(
                'POST', $tasks, 201, ['sectionId' => $this->argumentId($input, 'section-id', 'колонки')] + $this->taskFields($input),
            )),
            'tasks:update' => $this->task($this->api->request(
                'PATCH', $tasks.'/'.$this->argumentId($input, 'task-id', 'задачи'), 200, $this->taskFields($input),
            )),
            'tasks:place' => $this->task($this->api->request('POST', $tasks.'/'.$this->argumentId($input, 'task-id', 'задачи').'/placements', 201, [
                'targetProjectId' => $this->argumentId($input, 'target-project-id', 'целевого проекта'),
                'sectionId' => $this->argumentId($input, 'section-id', 'колонки'),
            ])),
            'tasks:move' => $this->moveTask($tasks, $input),
            'tasks:unplace' => $this->removePlacement($tasks, $this->argumentId($input, 'task-id', 'задачи')),
        };
    }

    protected function format(array $data): string
    {
        if (in_array($this->action, ['tasks:complete', 'tasks:reopen'], true)) {
            return ($data['completed'] ? 'Задача выполнена' : 'Задача возвращена в работу').' (ID '.$data['id'].')';
        }
        if ('tasks:unplace' === $this->action) {
            return 'Размещение задачи убрано (ID '.$data['id'].')';
        }
        if (in_array($this->action, ['tasks:archive', 'tasks:restore'], true)) {
            $label = 'tasks:archive' === $this->action ? 'Задача архивирована' : 'Задача восстановлена';

            return $label.' (ID '.$data['id'].')';
        }
        $title = static fn (array $item): string => sprintf('%s (%s)', $item['name'], $item['key'] ?? 'ID '.$item['id']).(!empty($item['completed']) ? ' · Выполнена' : '');
        if ('projects:archived-tasks' === $this->action) {
            return implode(PHP_EOL, ['Архив задач проекта «'.$data['projectName'].'»', ...array_map(
                static fn (array $task): string => $title($task).' / '.$task['sectionName'].' / '.$task['archivedAt'], $data['tasks'],
            )]);
        }
        if ('projects:board' === $this->action) {
            if ('list' === ($data['layout'] ?? null)) {
                $tasks = array_column(array_merge(...array_column($data['sections'], 'tasks')), null, 'id');

                return implode(PHP_EOL, ['Список задач проекта (ID '.$data['projectId'].')',
                    ...array_map(fn (int $id): string => $title($tasks[$id]), $data['taskOrder'])]);
            }
            $lines = ['Доска проекта (ID '.$data['projectId'].')'];
            foreach ($data['sections'] as $section) {
                $lines[] = $title($section);
                foreach ($section['tasks'] as $task) {
                    $lines[] = '  '.$title($task);
                }
            }

            return implode(PHP_EOL, $lines);
        }

        $lines = [$title($data)];
        if (isset($data['archivedAt'])) {
            $lines[] = 'В архиве с '.$data['archivedAt'];
        }
        if ($data['readOnly'] ?? false) {
            $lines[] = 'Проект в архиве. Доступно только чтение.';
        }
        if (isset($data['sectionId'])) {
            $lines[] = 'Колонка (ID '.$data['sectionId'].')';
        }
        if ('' !== ($data['description'] ?? '')) {
            $lines[] = $data['description'];
        }
        if (isset($data['placements'])) {
            $lines[] = 'Размещения';
            foreach ($data['placements'] as $placement) {
                $lines[] = sprintf('  %s (ID %d) / %s (ID %d, позиция %d)%s%s', $placement['projectName'], $placement['projectId'],
                    $placement['sectionName'], $placement['sectionId'], $placement['position'],
                    isset($placement['key']) ? ' · '.$placement['key'] : '',
                    !empty($placement['projectArchived']) ? ' · Проект в архиве' : '');
            }
        }

        if (isset($data['parent'])) {
            $lines[] = 'Родитель: '.$title($data['parent']);
        }
        if (isset($data['subtasks'])) {
            $lines[] = 'Подзадачи';
            foreach ($data['subtasks'] as $child) {
                $lines[] = '  '.$title($child);
            }
        }

        return implode(PHP_EOL, $lines);
    }

    private function argumentId(InputInterface $input, string $argument, string $entity): int
    {
        return $this->positiveId($input->getArgument($argument), 'Укажите корректный числовой ID '.$entity.'.');
    }

    private function showTask(InputInterface $input): array
    {
        $reference = $input->getArgument('reference');
        if (null !== $input->getArgument('task-id')) {
            $projectId = $this->argumentId($input, 'reference', 'проекта');
            $taskId = $this->argumentId($input, 'task-id', 'задачи');

            return $this->task($this->api->request('GET', '/projects/'.$projectId.'/tasks/'.$taskId));
        }
        $data = $this->api->request('GET', '/tasks/'.rawurlencode($reference));
        $identity = $this->section($data);
        if (!is_string($data->description ?? null) || !is_array($data->placements ?? null)) {
            throw new RuntimeException('API вернул JSON в неожиданном формате.');
        }
        $placements = [];
        foreach ($data->placements as $placement) {
            if (!is_int($placement->projectId ?? null) || $placement->projectId <= 0 || !is_string($placement->projectName ?? null)
                || !is_string($placement->sectionName ?? null)) {
                throw new RuntimeException('API вернул JSON в неожиданном формате.');
            }
            $placements[] = ['projectId' => $placement->projectId, 'projectName' => $placement->projectName]
                + $this->placementFields($placement, $placement->sectionName);
        }

        return $identity + ['description' => $data->description, 'placements' => $placements]
            + (!empty($data->completed) ? ['completed' => true] : [])
            + (is_string($data->archivedAt ?? null) ? ['archivedAt' => $data->archivedAt] : [])
            + (true === ($data->readOnly ?? null) ? ['readOnly' => true] : [])
            + (isset($data->parent) ? ['parent' => $this->relatedTask($data->parent)] : [])
            + (isset($data->subtasks) ? ['subtasks' => array_map($this->relatedTask(...), $data->subtasks)] : []);
    }

    private function relatedTask(object $item): array
    {
        return $this->section($item) + ['placements' => array_map(static fn (object $p): array => (array) $p, $item->placements)]
            + (!empty($item->completed) ? ['completed' => true] : [])
            + (true === ($item->readOnly ?? null) ? ['readOnly' => true] : [])
            + (isset($item->archivedAt) ? ['archivedAt' => $item->archivedAt] : []);
    }

    private function removePlacement(string $tasksPath, int $taskId): array
    {
        return $this->taskReference($this->api->request('DELETE', $tasksPath.'/'.$taskId.'/placement'), $taskId);
    }

    private function taskReference(mixed $data, int $taskId): array
    {
        if ($taskId !== ($data->id ?? null)) {
            throw new RuntimeException('API вернул JSON в неожиданном формате.');
        }

        return ['id' => $taskId];
    }

    private function archivedTasks(mixed $data): array
    {
        if (!is_string($data->projectName ?? null) || !is_array($data->tasks ?? null)) {
            throw new RuntimeException('API вернул JSON архива в неожиданном формате.');
        }
        $tasks = [];
        foreach ($data->tasks as $task) {
            if (!is_string($task->sectionName ?? null) || !is_string($task->archivedAt ?? null)
                || (isset($task->key) && !is_string($task->key))) {
                throw new RuntimeException('API вернул JSON архива в неожиданном формате.');
            }
            $tasks[] = $this->section($task) + ['sectionName' => $task->sectionName, 'archivedAt' => $task->archivedAt]
                + (isset($task->key) ? ['key' => $task->key] : []);
        }

        return ['projectName' => $data->projectName, 'tasks' => $tasks];
    }

    private function moveTask(string $tasksPath, InputInterface $input): array
    {
        $taskId = $this->argumentId($input, 'task-id', 'задачи');
        $fields = ['sectionId' => $this->argumentId($input, 'section-id', 'колонки')];
        if (null !== $before = $input->getOption('before')) {
            $fields['beforeTaskId'] = $this->positiveId($before, 'Укажите корректный числовой ID соседней карточки.');
        }

        return $this->task($this->api->request('PATCH', $tasksPath.'/'.$taskId.'/placement', 200, $fields));
    }

    private function taskFields(InputInterface $input): array
    {
        $fields = array_filter([
            'name' => 'tasks:create' === $this->action ? $input->getArgument('name') : $input->getOption('name'),
            'description' => $input->getOption('description'),
        ], static fn (?string $field): bool => null !== $field);
        if ([] === $fields) {
            throw new InvalidArgumentException('Передайте --name или --description.');
        }

        return $fields;
    }

    private function boardQuery(InputInterface $input): string
    {
        $params = array_filter([
            'query' => $input->getOption('query'), 'layout' => $input->getOption('layout'), 'sort' => $input->getOption('sort'),
            'savedView' => $input->getOption('saved-view'), 'savedViewId' => $input->getOption('saved-view-id'),
        ], fn ($value): bool => null !== $value);
        $filters = [];
        foreach ($input->getOption('filter') as $filter) {
            $parts = explode(':', $filter, 3);
            if (count($parts) !== 3) {
                throw new InvalidArgumentException('Укажите --filter=поле:оператор:значение.');
            }
            [$field, $op, $value] = $parts;
            if ('section' === $field) {
                $value = $this->positiveId($value, 'Укажите числовой ID колонки.');
            }
            $filters[] = ['field' => $field, 'op' => $op, 'value' => $value];
        }
        if ($filters) {
            $params['filters'] = json_encode($filters, JSON_THROW_ON_ERROR);
        }

        return [] === $params ? '' : '?'.http_build_query($params, '', '&', PHP_QUERY_RFC3986);
    }

    private function board(mixed $data): array
    {
        if (!is_int($data->projectId ?? null) || $data->projectId <= 0 || !is_array($data->sections ?? null)) {
            throw new RuntimeException('API вернул JSON в неожиданном формате.');
        }

        $sections = [];
        foreach ($data->sections as $section) {
            if (!is_array($section->tasks ?? null)) {
                throw new RuntimeException('API вернул JSON в неожиданном формате.');
            }
            $sections[] = $this->section($section) + ['tasks' => array_map($this->task(...), $section->tasks)];
        }

        $board = ['projectId' => $data->projectId, 'sections' => $sections];
        if (isset($data->taskOrder)) {
            if (!is_array($data->taskOrder) || !in_array($data->layout ?? null, ['board', 'list'], true)) {
                throw new RuntimeException('API вернул порядок задач в неожиданном формате.');
            }
            $board += ['taskOrder' => $data->taskOrder, 'layout' => $data->layout];
        }

        return $board;
    }

    private function section(mixed $data): array
    {
        if (!is_int($data->id ?? null) || $data->id <= 0 || !is_string($data->name ?? null)) {
            throw new RuntimeException('API вернул JSON в неожиданном формате.');
        }

        return ['id' => $data->id, 'name' => $data->name];
    }

    private function task(mixed $data): array
    {
        $identity = $this->section($data);
        if (!is_string($data->description ?? null)) {
            throw new RuntimeException('API вернул JSON в неожиданном формате.');
        }

        return $identity + ['description' => $data->description] + $this->placementFields($data)
            + (!empty($data->completed) ? ['completed' => true] : []);
    }

    private function placementFields(object $data, ?string $sectionName = null): array
    {
        if (!is_int($data->sectionId ?? null) || $data->sectionId <= 0
            || !is_int($data->position ?? null) || $data->position < 0 || (isset($data->key) && !is_string($data->key))) {
            throw new RuntimeException('API вернул JSON в неожиданном формате.');
        }
        $placement = ['sectionId' => $data->sectionId];
        if (null !== $sectionName) {
            $placement['sectionName'] = $sectionName;
        }
        $placement['position'] = $data->position;
        if (isset($data->key)) {
            $placement['key'] = $data->key;
        }
        if (true === ($data->projectArchived ?? null)) {
            $placement['projectArchived'] = true;
        }

        return $placement;
    }
}
