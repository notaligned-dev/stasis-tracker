<?php

declare(strict_types=1);

require __DIR__.'/http.php';

$token = bin2hex(random_bytes(32));
$parent = ['id' => 42, 'name' => 'Подготовить форму', 'placements' => []];
$child = ['id' => 71, 'name' => 'Проверить отправку', 'description' => 'Описание', 'placements' => []];
$input = ['name' => $child['name'], 'description' => $child['description']];

expectJson(request(['tasks:subtask-create', '42', $child['name'], '--description=Описание'], $token,
    'POST /api/tasks/42/subtasks HTTP/1.1', '201 Created', json_encode($child), requestData: $input), $child);
expectJson(request(['tasks:show', '71'], $token, 'GET /api/tasks/71 HTTP/1.1', '200 OK',
    json_encode($child + ['parent' => $parent])), $child + ['parent' => $parent]);
expectJson(request(['tasks:subtask-find', '42', 'UX-71'], $token,
    'GET /api/tasks/42/subtask-candidates?query=UX-71 HTTP/1.1', '200 OK', '[]'), []);
expectJson(request(['tasks:subtask-link', '42', '71'], $token, 'PUT /api/tasks/42/subtasks/71 HTTP/1.1',
    '200 OK', '{"id":71}'), ['id' => 71]);
expectJson(request(['tasks:edit', '71', '--description='], $token, 'PATCH /api/tasks/71 HTTP/1.1', '200 OK',
    '{"id":71,"description":""}', requestData: ['description' => '']), ['id' => 71, 'description' => '']);
$target = ['projectId' => 5, 'sectionId' => 7];
expectJson(request(['tasks:subtask-place', '71', '--project=5', '--section=7'], $token,
    'POST /api/tasks/71/placements HTTP/1.1', '200 OK', '{"id":71}', requestData: $target), ['id' => 71]);
expectJson(request(['tasks:subtask-detach', '42', '71', '--project=5', '--section=7'], $token,
    'DELETE /api/tasks/42/subtasks/71 HTTP/1.1', '200 OK', '{"id":71}', requestData: $target), ['id' => 71]);
expectError(request(['tasks:subtask-detach', '42', '71'], $token, 'DELETE /api/tasks/42/subtasks/71 HTTP/1.1',
    '409 Conflict', '{"error":"subtask_placement_required"}'), '--project и --section', $token);

fwrite(STDOUT, 'Subtask CLI checks passed.'.PHP_EOL);
