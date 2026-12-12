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

fwrite(STDOUT, 'Task fields CLI checks passed.'.PHP_EOL);
