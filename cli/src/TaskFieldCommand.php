<?php

declare(strict_types=1);

namespace Stasis\Cli;

use InvalidArgumentException;
use RuntimeException;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;

final class TaskFieldCommand extends ApiCommand
{
    private const TYPES = ['text', 'date', 'number', 'member', 'choice', 'duration'];

    public const ACTIONS = [
        'projects:fields' => 'Показать определения полей задач проекта',
        'projects:field-create' => 'Создать поле задач в проекте',
        'projects:field-rename' => 'Переименовать поле задач в проекте',
        'tasks:fields' => 'Показать поля и значения задачи',
        'tasks:field-set' => 'Изменить или очистить значение поля задачи',
    ];

    public function __construct(private string $action, ApiClient $api)
    {
        parent::__construct($action, $api);
    }

    protected function configure(): void
    {
        $this->setDescription(self::ACTIONS[$this->action]);
        $this->addArgument('id', InputArgument::REQUIRED, $this->isProjectCommand() ? 'ID проекта' : 'Глобальный ID задачи');
        if (in_array($this->action, ['projects:field-rename', 'tasks:field-set'], true)) {
            $this->addArgument('key', InputArgument::REQUIRED, 'Постоянный ключ поля');
        }
        if ('projects:field-create' === $this->action) {
            $this->addArgument('type', InputArgument::REQUIRED, 'Тип поля: text, date, number, member, choice, duration');
        }
        if (in_array($this->action, ['projects:field-create', 'projects:field-rename'], true)) {
            $this->addArgument('name', InputArgument::REQUIRED, 'Название поля');
            $this->addOption('option', null, InputOption::VALUE_REQUIRED | InputOption::VALUE_IS_ARRAY,
                'Вариант списка: название или id:название для сохранения существующего варианта.');
        }
        if ('tasks:field-set' === $this->action) {
            $this->addArgument('value', InputArgument::OPTIONAL, 'Дата ГГГГ-ММ-ДД, участник по ID, вариант по ID, длительность например 1ч 30м');
            $this->addOption('clear', null, InputOption::VALUE_NONE, 'Очистить значение');
        }
    }

    protected function fetch(InputInterface $input): array
    {
        $id = $this->positiveId($input->getArgument('id'), 'Укажите числовой ID.');
        $path = $this->isProjectCommand() ? '/projects/'.$id.'/task-fields' : '/tasks/'.$id.'/fields';
        $fieldPath = $input->hasArgument('key') ? $path.'/'.$this->key($input->getArgument('key')) : $path;
        $data = match ($this->action) {
            'projects:fields', 'tasks:fields' => $this->api->request('GET', $path),
            'projects:field-create' => $this->api->request('POST', $path, 201, [
                'name' => $input->getArgument('name'), 'type' => $input->getArgument('type'),
            ] + $this->options($input)),
            'projects:field-rename' => $this->api->request('PATCH', $fieldPath, 200, ['name' => $input->getArgument('name')] + $this->options($input)),
            'tasks:field-set' => $this->api->request('PATCH', $fieldPath, 200, ['value' => $this->value($input)]),
        };
        if ($this->isSingleResult()) {
            return $this->field($data);
        }
        if (!is_array($data)) {
            throw new RuntimeException('API вернул JSON полей в неожиданном формате.');
        }

        return array_map($this->field(...), $data);
    }

    protected function format(array $data): string
    {
        $fields = $this->isSingleResult() ? [$data] : $data;
        if ([] === $fields) {
            return 'Полей пока нет.';
        }
        $lines = [];
        foreach ($fields as $field) {
            $label = $field['label'] ?? $field['value'] ?? 'Пусто';
            if ($field['unavailable'] ?? false) {
                $label = 'Недоступно';
            } elseif ($field['formerMember'] ?? false) {
                $label .= ' (Больше не в проекте)';
            } elseif ('duration' === $field['type'] && isset($field['value'])) {
                $label .= ' мин';
            }
            $value = $this->isProjectCommand() ? '' : ' · '.$label;
            $lines[] = $field['key'].' · '.$field['name'].' · '.$field['type'].$value;
            if ($this->isProjectCommand()) {
                foreach ($field['options'] ?? [] as $option) {
                    $lines[] = '  '.$option['id'].' · '.$option['label'].(!empty($option['retired']) ? ' (Снят)' : '');
                }
            }
        }

        return implode(PHP_EOL, $lines);
    }

    private function isProjectCommand(): bool
    {
        return str_starts_with($this->action, 'projects:');
    }

    private function isSingleResult(): bool
    {
        return in_array($this->action, ['projects:field-create', 'projects:field-rename'], true);
    }

    private function field(mixed $raw): array
    {
        if (!$raw instanceof \stdClass || !is_string($raw->key ?? null) || !is_string($raw->name ?? null)
            || !in_array($raw->type ?? null, self::TYPES, true)) {
            throw new RuntimeException('API вернул JSON полей в неожиданном формате.');
        }
        $field = ['key' => $raw->key, 'name' => $raw->name, 'type' => $raw->type];
        if (!$this->isProjectCommand()) {
            if (!property_exists($raw, 'value') || (null !== $raw->value && !is_string($raw->value))) {
                throw new RuntimeException('API вернул JSON полей в неожиданном формате.');
            }
            $field['value'] = $raw->value;
        }

        return $field + array_intersect_key(get_object_vars($raw), array_flip(['options', 'label', 'projectId', 'formerMember', 'unavailable']));
    }

    private function options(InputInterface $input): array
    {
        $values = $input->getOption('option');
        if (!$values) {
            return [];
        }

        return ['options' => array_map(static function (string $value): array {
            if (1 === preg_match('/\A([a-f0-9]{16}):(.*)\z/s', $value, $parts)) {
                return ['id' => $parts[1], 'label' => $parts[2]];
            }

            return ['label' => $value];
        }, $values)];
    }

    private function key(string $key): string
    {
        if (1 !== preg_match('/\A(?:deadline|field_[1-9][0-9]{0,9})\z/', $key)) {
            throw new InvalidArgumentException('Укажите постоянный ключ поля из списка полей.');
        }

        return $key;
    }

    private function value(InputInterface $input): ?string
    {
        $value = $input->getArgument('value');
        if ($input->getOption('clear') === (null !== $value)) {
            throw new InvalidArgumentException('Укажите значение или параметр --clear.');
        }

        return $value;
    }
}
