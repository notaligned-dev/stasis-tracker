<?php

declare(strict_types=1);

namespace Stasis\Cli;

use InvalidArgumentException;
use RuntimeException;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;

final class ProjectSectionCommand extends ApiCommand
{
    public const ACTIONS = [
        'list' => 'Показать доступные разделы проектов',
        'create' => 'Создать раздел проектов',
        'rename' => 'Переименовать свой раздел проектов',
        'delete' => 'Удалить свой раздел, сохранив проекты в группе «Без раздела»',
    ];

    private const COLLECTION = '/project-sections';

    public function __construct(private string $action, ApiClient $api)
    {
        parent::__construct('project-sections:'.$action, $api);
        $this->setDescription(self::ACTIONS[$action]);
        if (in_array($action, ['rename', 'delete'], true)) {
            $this->addArgument('id', InputArgument::REQUIRED, 'Числовой ID раздела из project-sections:list');
        }
        if (in_array($action, ['create', 'rename'], true)) {
            $this->addArgument('name', InputArgument::REQUIRED, 'Название раздела');
        }
        if ('delete' === $action) {
            $this->addOption('yes', null, InputOption::VALUE_NONE, 'Явно подтвердить удаление раздела');
        }
    }

    protected function fetch(InputInterface $input): array
    {
        if ('create' === $this->action) {
            return $this->section($this->api->request('POST', self::COLLECTION, 201, ['name' => $input->getArgument('name')]));
        }
        if ('list' !== $this->action) {
            $id = $this->positiveId($input->getArgument('id'), 'Укажите корректный числовой ID раздела.');
            $path = self::COLLECTION.'/'.$id;

            return 'rename' === $this->action
                ? $this->section($this->api->request('PATCH', $path, data: ['name' => $input->getArgument('name')]))
                : $this->deleteSection($path, $id, $input);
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
        if ('delete' === $this->action) {
            return sprintf('Раздел с ID %d удалён. Его проекты доступны в группе «Без раздела».', $data['id']);
        }
        if ('list' !== $this->action) {
            return $title($data);
        }

        return [] === $data ? 'Нет доступных разделов проектов.' : implode(PHP_EOL, array_map($title, $data));
    }

    private function deleteSection(string $path, int $id, InputInterface $input): array
    {
        if (!$input->getOption('yes')) {
            throw new InvalidArgumentException('Для подтверждения удаления раздела укажите --yes.');
        }
        $data = $this->api->request('DELETE', $path);
        if ($id !== ($data->id ?? null)) {
            throw new RuntimeException('API вернул JSON в неожиданном формате.');
        }

        return ['id' => $id];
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
