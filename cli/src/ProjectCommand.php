<?php

declare(strict_types=1);

namespace Stasis\Cli;

use InvalidArgumentException;
use RuntimeException;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;

final class ProjectCommand extends ApiCommand
{
    public const ACTIONS = [
        'list' => 'Показать доступные проекты',
        'create' => 'Создать проект',
        'show' => 'Открыть проект по ID',
        'update' => 'Изменить название или описание проекта',
    ];

    private const COLLECTION = '/projects';

    public function __construct(private string $action, ApiClient $api)
    {
        parent::__construct('projects:'.$action, $api);
        $this->setDescription(self::ACTIONS[$action]);

        if ('show' === $action || 'update' === $action) {
            $this->addArgument('id', InputArgument::REQUIRED, 'Числовой ID проекта');
        }
        if ('create' === $action) {
            $this->addArgument('name', InputArgument::REQUIRED, 'Название проекта');
        }
        if ('update' === $action) {
            $this->addOption('name', null, InputOption::VALUE_REQUIRED, 'Новое название проекта');
        }
        if ('create' === $action || 'update' === $action) {
            $this->addOption('description', null, InputOption::VALUE_REQUIRED, 'Описание проекта');
        }
    }

    protected function fetch(InputInterface $input): array
    {
        if ('list' === $this->action) {
            $data = $this->api->request('GET', self::COLLECTION);
            if (!is_array($data)) {
                throw new RuntimeException('API вернул JSON в неожиданном формате.');
            }

            return array_map($this->project(...), $data);
        }

        if ('create' === $this->action) {
            $data = $this->api->request('POST', self::COLLECTION, 201, $this->fields($input));

            return $this->project($data);
        }

        $id = filter_var($input->getArgument('id'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 2147483647]]);
        if (false === $id) {
            throw new InvalidArgumentException('Укажите корректный числовой ID проекта.');
        }

        $path = self::COLLECTION.'/'.$id;
        $data = 'update' === $this->action
            ? $this->api->request('PATCH', $path, 200, $this->fields($input))
            : $this->api->request('GET', $path);

        return $this->project($data);
    }

    protected function format(array $data): string
    {
        $title = static fn (array $project): string => sprintf('%s (ID %d)', $project['name'], $project['id']);
        if ('list' === $this->action) {
            return [] === $data ? 'Нет доступных проектов.' : implode(PHP_EOL, array_map($title, $data));
        }

        return '' === $data['description'] ? $title($data) : $title($data).PHP_EOL.$data['description'];
    }

    private function fields(InputInterface $input): array
    {
        $fields = array_filter([
            'name' => 'create' === $this->action ? $input->getArgument('name') : $input->getOption('name'),
            'description' => $input->getOption('description'),
        ], static fn (?string $field): bool => null !== $field);

        if ([] === $fields) {
            throw new InvalidArgumentException('Передайте --name или --description.');
        }

        return $fields;
    }

    private function project(mixed $data): array
    {
        if (!is_int($data->id ?? null) || $data->id <= 0
            || !is_string($data->name ?? null) || !is_string($data->description ?? null)
            || !is_int($data->ownerId ?? null) || $data->ownerId <= 0) {
            throw new RuntimeException('API вернул JSON в неожиданном формате.');
        }

        return ['id' => $data->id, 'name' => $data->name, 'description' => $data->description, 'ownerId' => $data->ownerId];
    }
}
