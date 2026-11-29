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
