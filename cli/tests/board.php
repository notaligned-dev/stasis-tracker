<?php

declare(strict_types=1);

require __DIR__.'/http.php';

$token = bin2hex(random_bytes(32));
$task = ['id' => 42, 'name' => 'Первая задача', 'description' => 'Описание', 'sectionId' => 7, 'position' => 0];
$section = ['id' => 7, 'name' => 'Ревью'];
$board = ['projectId' => 5, 'sections' => [$section + ['tasks' => [$task]]]];

expectJson(request(['projects:board', '5'], $token, 'GET /api/projects/5/board HTTP/1.1', '200 OK', json_encode($board)), $board);
expectJson(request(['projects:sections:create', '5', 'Ревью'], $token, 'POST /api/projects/5/sections HTTP/1.1', '201 Created', json_encode($section), requestData: ['name' => 'Ревью']), $section);
$renamed = ['id' => 7, 'name' => 'Проверка'];
expectJson(request(['projects:sections:rename', '5', '7', 'Проверка'], $token, 'PATCH /api/projects/5/sections/7 HTTP/1.1', '200 OK', json_encode($renamed), requestData: ['name' => 'Проверка']), $renamed);
expectJson(request(['tasks:create', '5', '7', $task['name'], '--description='.$task['description']], $token, 'POST /api/projects/5/tasks HTTP/1.1', '201 Created', json_encode($task), requestData: ['sectionId' => 7, 'name' => $task['name'], 'description' => $task['description']]), $task);
expectJson(request(['tasks:show', '5', '42'], $token, 'GET /api/projects/5/tasks/42 HTTP/1.1', '200 OK', json_encode($task)), $task);
$global = ['id' => 42, 'name' => $task['name'], 'description' => $task['description'], 'placements' => [
    ['projectId' => 5, 'projectName' => 'Системный анализ', 'sectionId' => 7, 'sectionName' => 'Ревью', 'position' => 0, 'key' => 'SA-42'],
    ['projectId' => 9, 'projectName' => 'Без кода', 'sectionId' => 11, 'sectionName' => 'В работе', 'position' => 2],
]];
foreach (['42', 'sa-42'] as $reference) {
    expectJson(request(['tasks:show', $reference], $token, 'GET /api/tasks/'.$reference.' HTTP/1.1', '200 OK', json_encode($global)), $global);
}
$projectReadOnly = $global + ['readOnly' => true];
$projectReadOnly['placements'][0]['projectArchived'] = true;
expectJson(request(['tasks:show', '42'], $token, 'GET /api/tasks/42 HTTP/1.1', '200 OK',
    json_encode($projectReadOnly, JSON_THROW_ON_ERROR)), $projectReadOnly);
$hidden = request(['tasks:show', 'UX-42'], $token, 'GET /api/tasks/UX-42 HTTP/1.1', '404 Not Found', '{"error":"task_not_found"}');
$missing = request(['tasks:show', '9999'], $token, 'GET /api/tasks/9999 HTTP/1.1', '404 Not Found', '{"error":"task_not_found"}');
expectError($hidden, '404', $token);
check($hidden === $missing, 'Hidden and missing tasks must return the same diagnostic.');
$malformed = request(['tasks:show', '42'], $token, 'GET /api/tasks/42 HTTP/1.1', '200 OK', '{"id":42,"name":"Task","description":"","placements":[{"projectId":5}]}');
expectError($malformed, 'JSON', $token);
$cleared = array_replace($task, ['description' => '']);
expectJson(request(['tasks:update', '5', '42', '--description='], $token, 'PATCH /api/projects/5/tasks/42 HTTP/1.1', '200 OK', json_encode($cleared), requestData: ['description' => '']), $cleared);

$placement = array_replace($task, ['sectionId' => 11, 'position' => 2]);
expectJson(request(['tasks:place', '5', '42', '9', '11'], $token, 'POST /api/projects/5/tasks/42/placements HTTP/1.1', '201 Created', json_encode($placement), requestData: ['targetProjectId' => 9, 'sectionId' => 11]), $placement);
expectJson(request(['tasks:unplace', '9', '42'], $token, 'DELETE /api/projects/9/tasks/42/placement HTTP/1.1', '200 OK', '{"id":42}'), ['id' => 42]);

expectJson(request(['tasks:move', '5', '42', '11'], $token, 'PATCH /api/projects/5/tasks/42/placement HTTP/1.1', '200 OK', json_encode($placement), requestData: ['sectionId' => 11]), $placement);
expectJson(request(['tasks:move', '5', '42', '11', '--before=46'], $token, 'PATCH /api/projects/5/tasks/42/placement HTTP/1.1', '200 OK', json_encode($placement), requestData: ['sectionId' => 11, 'beforeTaskId' => 46]), $placement);
[$status, $stdout, $stderr] = request(['tasks:move', '5', '42', '11', '--before=46'], $token, 'PATCH /api/projects/5/tasks/42/placement HTTP/1.1', '404 Not Found', '{"error":"anchor_not_found"}', requestData: ['sectionId' => 11, 'beforeTaskId' => 46]);
check(0 !== $status && '' === $stdout && str_contains($stderr, '404'), 'A missing anchor must fail on stderr.');

[$status, $stdout, $stderr] = request(['tasks:place', '5', '42', '9', '11'], $token, 'POST /api/projects/5/tasks/42/placements HTTP/1.1', '404 Not Found', '{"error":"project_not_found"}');
check(0 !== $status && '' === $stdout && str_contains($stderr, '404'), 'A hidden project must fail on stderr.');

[$status, $stdout, $stderr] = request(
    ['tasks:create', '5', '7', 'Недоступная колонка'],
    $token,
    'POST /api/projects/5/tasks HTTP/1.1',
    '404 Not Found',
    '{"error":"section_not_found"}',
);
check(0 !== $status && '' === $stdout && str_contains($stderr, '404'), 'A missing section must fail on stderr.');
[$status, $stdout, $stderr] = request(['tasks:show', '5', '42'], $token, 'GET /api/projects/5/tasks/42 HTTP/1.1', '200 OK', '{"id":42}');
check(0 !== $status && '' === $stdout && '' !== $stderr, 'An invalid API response must fail on stderr.');

fwrite(STDOUT, 'Board CLI checks passed.'.PHP_EOL);
