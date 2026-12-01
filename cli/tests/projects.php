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

$section = ['id' => 3, 'name' => 'Студия', 'ownerId' => 7];
$sectionBody = json_encode($section, JSON_THROW_ON_ERROR);
expectJson(request(['project-sections:list'], $token, 'GET /api/project-sections HTTP/1.1', '200 OK', "[$sectionBody]"), [$section]);
expectJson(request(['project-sections:create', 'Студия'], $token, 'POST /api/project-sections HTTP/1.1', '201 Created', $sectionBody, requestData: ['name' => 'Студия']), $section);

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

fwrite(STDOUT, 'project command checks passed.'.PHP_EOL);
