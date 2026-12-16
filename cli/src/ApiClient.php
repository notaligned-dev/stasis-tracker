<?php

declare(strict_types=1);

namespace Stasis\Cli;

use InvalidArgumentException;
use JsonException;
use RuntimeException;

final class ApiClient
{
    public function request(string $method, string $path, int $expectedStatus = 200, ?array $data = null): mixed
    {
        $apiUrl = getenv('STASIS_API_URL');
        if (false === $apiUrl || !$this->isApiUrl($apiUrl)) {
            throw new InvalidArgumentException('Укажите HTTP(S) адрес API в STASIS_API_URL, например http://127.0.0.1:8080/api.');
        }

        $token = getenv('STASIS_TOKEN');
        if (false === $token || 1 !== preg_match('/\A[0-9a-f]{64}\z/', $token)) {
            throw new InvalidArgumentException('Укажите действующий персональный токен в STASIS_TOKEN.');
        }

        $headers = ['Accept: application/json', 'Authorization: Bearer '.$token];
        $options = [
            CURLOPT_URL => rtrim($apiUrl, '/').$path,
            CURLOPT_CUSTOMREQUEST => $method,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_CONNECTTIMEOUT => 3,
            CURLOPT_TIMEOUT => 10,
        ];
        if (null !== $data) {
            try {
                $options[CURLOPT_POSTFIELDS] = json_encode($data, JSON_THROW_ON_ERROR);
            } catch (JsonException) {
                throw new InvalidArgumentException('Передайте текстовые поля в UTF-8.');
            }
            $headers[] = 'Content-Type: application/json';
        }
        $options[CURLOPT_HTTPHEADER] = $headers;

        $request = curl_init();
        if (false === $request || !curl_setopt_array($request, $options) || false === ($body = curl_exec($request))) {
            throw new RuntimeException('Не удалось получить ответ API. Проверьте адрес и доступность сервера.');
        }

        $status = curl_getinfo($request, CURLINFO_RESPONSE_CODE);
        if ($expectedStatus !== $status) {
            $failure = json_decode($body);
            $message = match ($failure->error ?? null) {
                'project_code_taken' => 'Этот код проекта уже занят.',
                'invalid_project_code' => 'Код должен начинаться с латинской буквы и содержать до 8 латинских букв или цифр.',
                'project_section_name_taken' => 'У вас уже есть раздел с таким названием.',
                'invalid_project_section' => 'Проверьте название или ID раздела проектов.',
                'project_section_not_found' => 'Раздел проектов недоступен для этого действия.',
                'invalid_comment' => 'Передайте непустой текст комментария.',
                'invalid_comment_source' => 'Для --source укажите api или ai.',
                'invalid_board_selection' => 'Проверьте параметры поиска, фильтров и сортировки.',
                'saved_view_not_found' => 'Сохранённое представление недоступно.',
                'ambiguous_saved_view' => 'Найдено несколько представлений с этим именем. Укажите --saved-view-id.',
                'archive_required' => 'Это единственное размещение. Чтобы перенести задачу в архив, явно выполните tasks:archive <ID задачи>.',
                'subtask_placement_required' => 'Перед отсоединением внутренней подзадачи укажите --project и --section.',
                'subtask_unavailable' => 'Связь или действие недоступны. Проверьте текущее состояние задач.',
                'relation_unavailable' => 'Связь недоступна. Выберите другой тип или задачу.',
                'completion_blocked' => $this->completionError($failure->blockers ?? []),
                'invalid_relation' => 'Проверьте параметры связи.',
                'task_action_unavailable' => 'Не удалось выполнить действие. Проверьте текущее состояние задачи и попробуйте ещё раз.',
                default => sprintf('API вернул HTTP %d.', $status),
            };
            throw new RuntimeException($message);
        }

        try {
            return json_decode($body, flags: JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            throw new RuntimeException('API вернул JSON в неожиданном формате.');
        }
    }

    private function completionError(mixed $blockers): string
    {
        $references = [];
        foreach (is_array($blockers) ? $blockers : [] as $task) {
            if (is_int($task->id ?? null) && is_string($task->name ?? null)) {
                $references[] = ($task->key ?? 'ID '.$task->id).' '.$task->name;
            }
        }

        return 'Сначала должны быть выполнены зависимости.'.($references ? ' '.implode(', ', $references) : '');
    }

    private function isApiUrl(string $url): bool
    {
        if (false === filter_var($url, FILTER_VALIDATE_URL)) {
            return false;
        }

        $parts = parse_url($url);

        return in_array(strtolower($parts['scheme'] ?? ''), ['http', 'https'], true)
            && !isset($parts['user'])
            && !isset($parts['query']) && !isset($parts['fragment']);
    }
}
