<?php

declare(strict_types=1);

require __DIR__.'/http.php';

$token = bin2hex(random_bytes(32));
$project = '/api/projects/42/task-fields';
$task = '/api/tasks/13/fields';
$definition = ['key' => 'field_17', 'name' => 'Ревьюер', 'type' => 'text'];
$deadline = ['key' => 'deadline', 'name' => 'Срок', 'type' => 'date', 'value' => '2028-02-29'];

expectJson(request(['projects:fields', '42'], $token, "GET $project HTTP/1.1", '200 OK', json_encode([$definition])), [$definition]);
expectJson(request(['projects:field-create', '42', 'text', 'Ревьюер'], $token, "POST $project HTTP/1.1", '201 Created', json_encode($definition),
    requestData: ['name' => 'Ревьюер', 'type' => 'text']), $definition);
$renamed = array_replace($definition, ['name' => 'Проверяющий']);
expectJson(request(['projects:field-rename', '42', 'field_17', 'Проверяющий'], $token, "PATCH $project/field_17 HTTP/1.1", '200 OK', json_encode($renamed),
    requestData: ['name' => 'Проверяющий']), $renamed);
expectJson(request(['tasks:fields', '13'], $token, "GET $task HTTP/1.1", '200 OK', json_encode([$deadline])), [$deadline]);
$filled = [$deadline, $renamed + ['value' => 'Анна Волкова']];
expectJson(request(['tasks:field-set', '13', 'field_17', 'Анна Волкова'], $token, "PATCH $task/field_17 HTTP/1.1", '200 OK', json_encode($filled),
    requestData: ['value' => 'Анна Волкова']), $filled);
$cleared = [$deadline, $renamed + ['value' => null]];
expectJson(request(['tasks:field-set', '13', 'field_17', '--clear'], $token, "PATCH $task/field_17 HTTP/1.1", '200 OK', json_encode($cleared),
    requestData: ['value' => null]), $cleared);
expectError(request(['tasks:field-set', '13', 'deadline', '2028-02-30'], $token, "PATCH $task/deadline HTTP/1.1", '422 Unprocessable Entity', '{"error":"invalid_field_value"}',
    requestData: ['value' => '2028-02-30']), '422', $token);

$choice = ['key' => 'field_18', 'name' => 'Приоритет', 'type' => 'choice',
    'options' => [['id' => '0011223344556677', 'label' => 'Обычный']]];
expectJson(request(['projects:field-create', '42', 'choice', 'Приоритет', '--option=Обычный'], $token,
    "POST $project HTTP/1.1", '201 Created', json_encode($choice),
    requestData: ['name' => 'Приоритет', 'type' => 'choice', 'options' => [['label' => 'Обычный']]]), $choice);
$choice['options'][0]['label'] = 'Срочный';
expectJson(request(['projects:field-rename', '42', 'field_18', 'Приоритет', '--option=0011223344556677:Срочный'], $token,
    "PATCH $project/field_18 HTTP/1.1", '200 OK', json_encode($choice),
    requestData: ['name' => 'Приоритет', 'options' => $choice['options']]), $choice);
$duration = ['key' => 'field_19', 'name' => 'Оценка времени', 'type' => 'duration', 'value' => '90'];
expectJson(request(['tasks:field-set', '13', 'field_19', '1:30'], $token, "PATCH $task/field_19 HTTP/1.1", '200 OK',
    json_encode([$duration]), requestData: ['value' => '1:30']), [$duration]);
$protected = ['key' => 'field_20', 'name' => 'Исполнитель', 'type' => 'member', 'value' => null, 'unavailable' => true];
expectJson(request(['tasks:fields', '13'], $token, "GET $task HTTP/1.1", '200 OK', json_encode([$protected])), [$protected]);

fwrite(STDOUT, 'Task fields CLI checks passed.'.PHP_EOL);
