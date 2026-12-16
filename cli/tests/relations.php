<?php

declare(strict_types=1);

require __DIR__.'/http.php';

$token = bin2hex(random_bytes(32));
$task = ['id' => 244, 'name' => 'Согласовать текст', 'placements' => []];
$relation = ['id' => '19', 'type' => 'related', 'task' => $task];

expectJson(request(['tasks:relation-find', '142', 'ID 244'], $token,
    'GET /api/tasks/142/relations/candidates?query=ID%20244 HTTP/1.1', '200 OK', json_encode([$task])), [$task]);
expectJson(request(['tasks:relation-add', '142', '244', 'related'], $token,
    'POST /api/tasks/142/relations HTTP/1.1', '201 Created', json_encode($relation),
    requestData: ['taskId' => 244, 'type' => 'related']), $relation);
expectJson(request(['tasks:relations', '142'], $token,
    'GET /api/tasks/142/relations HTTP/1.1', '200 OK', json_encode([$relation])), [$relation]);
expectJson(request(['tasks:relation-remove', '244', '19'], $token,
    'DELETE /api/tasks/244/relations/19 HTTP/1.1', '200 OK', '{"id":"19"}'), ['id' => '19']);
expectError(request(['tasks:relation-add', '142', '244', 'blocks'], $token,
    'POST /api/tasks/142/relations HTTP/1.1', '409 Conflict', '{"error":"relation_unavailable"}',
    requestData: ['taskId' => 244, 'type' => 'blocks']), 'Связь недоступна.', $token);

fwrite(STDOUT, 'Relation CLI checks passed.'.PHP_EOL);
