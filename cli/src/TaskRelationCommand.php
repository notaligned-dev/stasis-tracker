<?php

declare(strict_types=1);

namespace Stasis\Cli;

use InvalidArgumentException;
use RuntimeException;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;

final class TaskRelationCommand extends ApiCommand
{
    public const ACTIONS = [
        'tasks:relations' => 'Показать связи задачи',
        'tasks:relation-find' => 'Найти доступную связанную задачу по названию, ключу или ID',
        'tasks:relation-add' => 'Добавить связь между задачами',
        'tasks:relation-remove' => 'Снять связь с указанной стороны',
    ];

    private const TYPES = ['blocks' => 'Блокирует', 'waits_for' => 'Ждёт', 'related' => 'Связана с'];

    public function __construct(private string $action, ApiClient $api)
    {
        parent::__construct($action, $api);
        $this->setDescription(self::ACTIONS[$action]);
        $this->addArgument('task-id', InputArgument::REQUIRED, 'Глобальный ID открытой задачи');
        if ('tasks:relation-find' === $action) {
            $this->addArgument('query', InputArgument::REQUIRED, 'Название, ключ или ID задачи');
        }
        if ('tasks:relation-add' === $action) {
            $this->addArgument('target-id', InputArgument::REQUIRED, 'Глобальный ID другой задачи');
            $this->addArgument('type', InputArgument::REQUIRED, 'blocks, waits_for или related от лица открытой задачи');
        }
        if ('tasks:relation-remove' === $action) {
            $this->addArgument('relation-id', InputArgument::REQUIRED, 'ID связи из tasks:relations');
        }
    }

    protected function fetch(InputInterface $input): array
    {
        $taskId = $this->positiveId($input->getArgument('task-id'), 'Укажите числовой ID задачи.');
        $path = '/tasks/'.$taskId.'/relations';

        if ('tasks:relation-add' === $this->action) {
            $type = $input->getArgument('type');
            if (!isset(self::TYPES[$type])) {
                throw new InvalidArgumentException('Тип связи: blocks, waits_for или related.');
            }
            $data = $this->api->request('POST', $path, 201, [
                'taskId' => $this->positiveId($input->getArgument('target-id'), 'Укажите числовой ID другой задачи.'),
                'type' => $type,
            ]);
        } elseif ('tasks:relation-remove' === $this->action) {
            $id = $input->getArgument('relation-id');
            if (1 !== preg_match('/\A[1-9][0-9]{0,18}\z/', $id)) {
                throw new InvalidArgumentException('Укажите числовой ID связи.');
            }
            $data = $this->api->request('DELETE', $path.'/'.$id);
        } else {
            if ('tasks:relation-find' === $this->action) {
                $path .= '/candidates?query='.rawurlencode($input->getArgument('query'));
            }
            $items = $this->api->request('GET', $path);
            if (!is_array($items)) {
                throw new RuntimeException('API вернул JSON в неожиданном формате.');
            }

            return array_map(static fn (object $item): array => (array) $item, $items);
        }
        if (!is_string($data->id ?? null)) {
            throw new RuntimeException('API вернул JSON в неожиданном формате.');
        }

        return (array) $data;
    }

    protected function format(array $data): string
    {
        return match ($this->action) {
            'tasks:relation-add' => $this->formatRelation($data),
            'tasks:relation-remove' => 'Связь снята (ID '.$data['id'].')',
            'tasks:relations' => $data ? implode(PHP_EOL, array_map($this->formatRelation(...), $data)) : 'Связей пока нет.',
            'tasks:relation-find' => $data ? implode(PHP_EOL, array_map($this->formatTask(...), $data)) : 'Совпадений нет.',
        };
    }

    private function formatRelation(array $relation): string
    {
        return self::TYPES[$relation['type']].' '.$this->formatTask((array) $relation['task']).' (связь '.$relation['id'].')';
    }

    private function formatTask(array $task): string
    {
        $key = 'ID '.$task['id'];
        foreach ($task['placements'] as $placement) {
            if (isset($placement->key)) {
                $key = $placement->key;
                break;
            }
        }

        return $key.' '.$task['name'];
    }
}
