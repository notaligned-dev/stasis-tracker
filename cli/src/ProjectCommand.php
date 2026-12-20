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
        'update' => 'Изменить свойства проекта',
        'archived' => 'Показать доступные архивные проекты',
        'archive' => 'Архивировать свой проект',
        'restore' => 'Восстановить свой проект из архива',
    ];

    private const COLLECTION = '/projects';

    public function __construct(private string $action, ApiClient $api)
    {
        parent::__construct('projects:'.$action, $api);
        $this->setDescription(self::ACTIONS[$action]);

        if (in_array($action, ['show', 'update', 'archive', 'restore'], true)) {
            $this->addArgument('id', InputArgument::REQUIRED, 'Числовой ID проекта');
        }
        if (in_array($action, ['archive', 'restore'], true)) {
            $this->addOption('yes', null, InputOption::VALUE_NONE, 'Явно подтвердить действие');
        }
        if ('create' === $action) {
            $this->addArgument('name', InputArgument::REQUIRED, 'Название проекта');
        }
        if ('update' === $action) {
            $this->addOption('name', null, InputOption::VALUE_REQUIRED, 'Новое название проекта');
        }
        if ('create' === $action || 'update' === $action) {
            $this->addOption('description', null, InputOption::VALUE_REQUIRED, 'Описание проекта');
            $this->addOption('code', null, InputOption::VALUE_REQUIRED, 'Короткий код проекта. Пустое значение очищает код.');
            $this->addOption('project-section', null, InputOption::VALUE_REQUIRED, 'ID раздела проектов. Значение none убирает проект из раздела.');
        }
    }

    protected function fetch(InputInterface $input): array
    {
        if (in_array($this->action, ['list', 'archived'], true)) {
            $data = $this->api->request('GET', 'archived' === $this->action ? self::COLLECTION.'/archive' : self::COLLECTION);
            if (!is_array($data)) {
                throw new RuntimeException('API вернул JSON в неожиданном формате.');
            }

            return array_map($this->project(...), $data);
        }

        if ('create' === $this->action) {
            $data = $this->api->request('POST', self::COLLECTION, 201, $this->fields($input));

            return $this->project($data);
        }

        $id = $this->positiveId($input->getArgument('id'), 'Укажите корректный числовой ID проекта.');
        $path = self::COLLECTION.'/'.$id;
        $data = match ($this->action) {
            'archive', 'restore' => $this->changeArchive($input, $path),
            'update' => $this->api->request('PATCH', $path, 200, $this->fields($input)),
            default => $this->api->request('GET', $path),
        };

        return $this->project($data);
    }

    protected function format(array $data): string
    {
        $title = static fn (array $project): string => sprintf(
            '%s (ID %d%s)%s%s',
            $project['name'],
            $project['id'],
            isset($project['code']) ? ', '.$project['code'] : '',
            isset($project['projectSectionId']) ? ' · Раздел (ID '.$project['projectSectionId'].')' : '',
            isset($project['archivedAt']) ? ' · В архиве' : '',
        );
        if (in_array($this->action, ['list', 'archived'], true)) {
            return [] === $data ? ('archived' === $this->action ? 'В архиве нет доступных проектов.' : 'Нет доступных проектов.')
                : implode(PHP_EOL, array_map($title, $data));
        }

        return '' === $data['description'] ? $title($data) : $title($data).PHP_EOL.$data['description'];
    }

    private function changeArchive(InputInterface $input, string $path): mixed
    {
        if (!$input->getOption('yes')) {
            throw new InvalidArgumentException('Для подтверждения действия укажите --yes.');
        }

        return $this->api->request('archive' === $this->action ? 'POST' : 'DELETE', $path.'/archive');
    }

    private function fields(InputInterface $input): array
    {
        $fields = array_filter([
            'name' => 'create' === $this->action ? $input->getArgument('name') : $input->getOption('name'),
            'description' => $input->getOption('description'),
        ], static fn (?string $field): bool => null !== $field);
        $code = $input->getOption('code');
        if (null !== $code) {
            $fields['code'] = '' === $code ? null : $code;
        }
        $section = $input->getOption('project-section');
        if (null !== $section) {
            $fields['projectSectionId'] = 'none' === $section ? null
                : $this->positiveId($section, 'Укажите числовой ID раздела проектов или none.');
        }

        if ([] === $fields) {
            throw new InvalidArgumentException('Передайте --name, --description, --code или --project-section.');
        }

        return $fields;
    }

    private function project(mixed $data): array
    {
        if (!is_int($data->id ?? null) || $data->id <= 0
            || !is_string($data->name ?? null) || !is_string($data->description ?? null)
            || !is_int($data->ownerId ?? null) || $data->ownerId <= 0
            || (isset($data->code) && !is_string($data->code))
            || (isset($data->archivedAt) && !is_string($data->archivedAt))
            || (isset($data->projectSectionId) && (!is_int($data->projectSectionId) || $data->projectSectionId <= 0))) {
            throw new RuntimeException('API вернул JSON в неожиданном формате.');
        }

        return ['id' => $data->id, 'name' => $data->name, 'description' => $data->description, 'ownerId' => $data->ownerId]
            + array_intersect_key(get_object_vars($data), ['code' => null, 'projectSectionId' => null, 'archivedAt' => null]);
    }
}
