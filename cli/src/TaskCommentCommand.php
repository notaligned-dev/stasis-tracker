<?php

declare(strict_types=1);

namespace Stasis\Cli;

use InvalidArgumentException;
use RuntimeException;
use stdClass;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;

final class TaskCommentCommand extends ApiCommand
{
    public const ACTIONS = [
        'tasks:comments' => 'Прочитать обсуждение по глобальному ID задачи',
        'tasks:comment' => 'Добавить комментарий по глобальному ID задачи',
    ];

    public function __construct(private string $action, ApiClient $api)
    {
        parent::__construct($action, $api);
        $this->setDescription(self::ACTIONS[$action]);
        $this->addArgument('task-id', InputArgument::REQUIRED, 'Глобальный числовой ID задачи');
        if ('tasks:comment' === $action) {
            $this->addArgument('text', InputArgument::REQUIRED, 'Текст комментария');
            $this->addOption('source', null, InputOption::VALUE_REQUIRED, 'Источник api (по умолчанию) или ai для агента');
            $this->setHelp('php cli/stasis tasks:comment 13 "Проверка завершена" --source=ai --json');
        } else {
            $this->setHelp('php cli/stasis tasks:comments 13 --json');
        }
    }

    protected function fetch(InputInterface $input): array
    {
        $taskId = $this->positiveId((string) $input->getArgument('task-id'), 'Передайте глобальный числовой ID задачи.');
        $path = '/tasks/'.$taskId.'/comments';
        if ('tasks:comments' === $this->action) {
            $response = $this->api->request('GET', $path);
            if (!is_array($response)) {
                throw new RuntimeException('API вернул JSON обсуждения в неожиданном формате.');
            }

            return array_map($this->comment(...), $response);
        }

        $text = (string) $input->getArgument('text');
        if (str_contains($text, "\0") || 1 !== preg_match('/[^\s\p{Z}]/u', $text)) {
            throw new InvalidArgumentException('Комментарий не должен быть пустым и должен быть текстом в UTF-8.');
        }
        $payload = ['text' => $text];
        if (null !== $source = $input->getOption('source')) {
            if (!in_array($source, ['api', 'ai'], true)) {
                throw new InvalidArgumentException('Для --source укажите api или ai.');
            }
            $payload['source'] = $source;
        }

        return $this->comment($this->api->request('POST', $path, 201, $payload));
    }

    protected function format(array $data): string
    {
        if ('tasks:comment' === $this->action) {
            return $this->formatComment($data);
        }

        return [] === $data ? 'Комментариев пока нет.' : implode(PHP_EOL.PHP_EOL, array_map($this->formatComment(...), $data));
    }

    private function comment(mixed $raw): array
    {
        $author = $raw instanceof stdClass ? ($raw->author ?? null) : null;
        if (!$raw instanceof stdClass || !is_int($raw->id ?? null) || !$author instanceof stdClass
            || !is_int($author->id ?? null) || !is_string($author->login ?? null)
            || !is_string($raw->createdAt ?? null) || !is_string($raw->text ?? null)
            || !in_array($raw->source ?? null, ['web', 'api', 'ai'], true)) {
            throw new RuntimeException('API вернул JSON комментария в неожиданном формате.');
        }

        return [
            'id' => $raw->id,
            'author' => ['id' => $author->id, 'login' => $author->login],
            'createdAt' => $raw->createdAt,
            'text' => $raw->text,
            'source' => $raw->source,
        ];
    }

    private function formatComment(array $comment): string
    {
        return sprintf('%s · %s [%s]%s%s', $comment['createdAt'], $comment['author']['login'],
            $comment['source'], PHP_EOL, $comment['text']);
    }
}
