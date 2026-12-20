<?php

declare(strict_types=1);

require __DIR__.'/http.php';

$token = bin2hex(random_bytes(32));
$collection = '/api/projects';
$detail = $collection.'/42';
$project = ['id' => 42, 'name' => 'Проект', 'description' => 'Описание', 'ownerId' => 7];
$body = json_encode($project + ['extra' => null], JSON_THROW_ON_ERROR);

expectJson(request(['projects:list'], $token, "GET $collection HTTP/1.1", '200 OK', '[]'), []);
expectJson(request(['projects:list'], $token, "GET $collection HTTP/1.1", '200 OK', "[$body]"), [$project]);
expectJson(request(['projects:create', 'Проект', '--description=Описание'], $token, "POST $collection HTTP/1.1", '201 Created', $body, requestData: ['name' => 'Проект', 'description' => 'Описание']), $project);
expectJson(request(['projects:show', '42'], $token, "GET $detail HTTP/1.1", '200 OK', $body), $project);
$archived = $project + ['archivedAt' => '2026-12-20T08:30:00+00:00'];
$archiveBody = json_encode($archived, JSON_THROW_ON_ERROR);
expectJson(request(['projects:archived'], $token, "GET $collection/archive HTTP/1.1", '200 OK', "[$archiveBody]"), [$archived]);
expectJson(request(['projects:archive', '42', '--yes'], $token, "POST $detail/archive HTTP/1.1", '200 OK', $archiveBody), $archived);
expectJson(request(['projects:restore', '42', '--yes'], $token, "DELETE $detail/archive HTTP/1.1", '200 OK', $body), $project);

$section = ['id' => 3, 'name' => 'Студия', 'ownerId' => 7];
$sectionBody = json_encode($section, JSON_THROW_ON_ERROR);
expectJson(request(['project-sections:list'], $token, 'GET /api/project-sections HTTP/1.1', '200 OK', "[$sectionBody]"), [$section]);
expectJson(request(['project-sections:create', 'Студия'], $token, 'POST /api/project-sections HTTP/1.1', '201 Created', $sectionBody, requestData: ['name' => 'Студия']), $section);
$renamed = array_replace($section, ['name' => 'Лаборатория']);
expectJson(request(
    ['project-sections:rename', '3', 'Лаборатория'],
    $token,
    'PATCH /api/project-sections/3 HTTP/1.1',
    '200 OK',
    json_encode($renamed, JSON_THROW_ON_ERROR),
    requestData: ['name' => 'Лаборатория'],
), $renamed);
expectJson(request(['project-sections:delete', '3', '--yes'], $token, 'DELETE /api/project-sections/3 HTTP/1.1', '200 OK', '{"id":3}'), ['id' => 3]);
expectError(request(
    ['project-sections:delete', '3', '--yes'],
    $token,
    'DELETE /api/project-sections/3 HTTP/1.1',
    '404 Not Found',
    '{"error":"project_section_not_found"}',
), 'Раздел проектов недоступен', $token);

$organized = $project + ['code' => 'SA', 'projectSectionId' => 3];
expectJson(request(
    ['projects:update', '42', '--code=sa', '--project-section=3'],
    $token,
    "PATCH $detail HTTP/1.1",
    '200 OK',
    json_encode($organized, JSON_THROW_ON_ERROR),
    requestData: ['code' => 'sa', 'projectSectionId' => 3],
), $organized);
expectJson(request(
    ['projects:update', '42', '--code=', '--project-section=none'],
    $token,
    "PATCH $detail HTTP/1.1",
    '200 OK',
    $body,
    requestData: ['code' => null, 'projectSectionId' => null],
), $project);
expectError(request(
    ['projects:update', '42', '--code=sa'],
    $token,
    "PATCH $detail HTTP/1.1",
    '409 Conflict',
    '{"error":"project_code_taken"}',
    requestData: ['code' => 'sa'],
), 'Этот код проекта уже занят.', $token);

$updated = array_replace($project, ['description' => '']);
expectJson(request(
    ['projects:update', '42', '--description='],
    $token,
    "PATCH $detail HTTP/1.1",
    '200 OK',
    json_encode($updated, JSON_THROW_ON_ERROR),
    requestData: ['description' => ''],
), $updated);

expectError(request(['projects:show', '42'], $token, "GET $detail HTTP/1.1", '404 Not Found', $token), 'HTTP 404', $token);
expectError(request(['projects:list'], $token, "GET $collection HTTP/1.1", '200 OK', '{}'), 'JSON', $token);

$pipes = [];
$process = startCli(['projects:show', '0', '--json', '--no-interaction'], null, $token, $pipes);
expectError(readResult($process, $pipes), 'ID', $token);
$process = startCli(['projects:update', '42', '--json', '--no-interaction'], null, $token, $pipes);
expectError(readResult($process, $pipes), '--name', $token);
$process = startCli(['project-sections:delete', '3', '--json', '--no-interaction'], null, $token, $pipes);
expectError(readResult($process, $pipes), '--yes', $token);
foreach (['archive', 'restore'] as $action) {
    $process = startCli(['projects:'.$action, '42', '--json', '--no-interaction'], null, $token, $pipes);
    expectError(readResult($process, $pipes), '--yes', $token);
}

fwrite(STDOUT, 'project command checks passed.'.PHP_EOL);
