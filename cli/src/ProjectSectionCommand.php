<?php

declare(strict_types=1);

namespace Stasis\Cli;

use RuntimeException;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;

final class ProjectSectionCommand extends ApiCommand
{
    public const ACTIONS = [
        'list' => 'Показать доступные разделы проектов',
        'create' => 'Создать раздел проектов',
    ];

    private const COLLECTION = '/project-sections';

    public function __construct(private string $action, ApiClient $api)
    {
        parent::__construct('project-sections:'.$action, $api);
        $this->setDescription(self::ACTIONS[$action]);
        if ('create' === $action) {
            $this->addArgument('name', InputArgument::REQUIRED, 'Название раздела');
        }
    }

    protected function fetch(InputInterface $input): array
    {
        if ('create' === $this->action) {
            return $this->section($this->api->request('POST', self::COLLECTION, 201, ['name' => $input->getArgument('name')]));
        }
        $data = $this->api->request('GET', self::COLLECTION);
        if (!is_array($data)) {
            throw new RuntimeException('API вернул JSON в неожиданном формате.');
        }

        return array_map($this->section(...), $data);
    }

    protected function format(array $data): string
    {
        $title = static fn (array $section): string => sprintf('%s (ID %d)', $section['name'], $section['id']);
        if ('create' === $this->action) {
            return $title($data);
        }

        return [] === $data ? 'Нет доступных разделов проектов.' : implode(PHP_EOL, array_map($title, $data));
    }

    private function section(mixed $data): array
    {
        if (!is_int($data->id ?? null) || $data->id <= 0 || !is_string($data->name ?? null)
            || !is_int($data->ownerId ?? null) || $data->ownerId <= 0) {
            throw new RuntimeException('API вернул JSON в неожиданном формате.');
        }

        return ['id' => $data->id, 'name' => $data->name, 'ownerId' => $data->ownerId];
    }
}
