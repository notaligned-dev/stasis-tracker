<?php

declare(strict_types=1);

require __DIR__.'/http.php';

$token = bin2hex(random_bytes(32));
$path = '/api/tasks/13/comments';
$comment = [
    'id' => 1,
    'author' => ['id' => 7, 'login' => 'board-owner'],
    'createdAt' => '2026-12-02T10:24:00.000000+00:00',
    'text' => 'Проверил постоянную ссылку.',
    'source' => 'api',
];

expectJson(request(['tasks:comments', '13'], $token, "GET $path HTTP/1.1", '200 OK', '[]'), []);
expectJson(request(['tasks:comments', '13'], $token, "GET $path HTTP/1.1", '200 OK', json_encode([$comment])), [$comment]);
expectJson(request(['tasks:comment', '13', $comment['text']], $token, "POST $path HTTP/1.1", '201 Created', json_encode($comment),
    requestData: ['text' => $comment['text']]), $comment);

$agent = array_replace($comment, ['id' => 2, 'source' => 'ai']);
expectJson(request(['tasks:comment', '13', $agent['text'], '--source=ai'], $token, "POST $path HTTP/1.1", '201 Created', json_encode($agent),
    requestData: ['text' => $agent['text'], 'source' => 'ai']), $agent);

expectError(request(['tasks:comments', '13'], $token, "GET $path HTTP/1.1", '404 Not Found', '{"error":"task_not_found"}'), '404', $token);
expectError(request(['tasks:comment', '13', $comment['text']], $token, "POST $path HTTP/1.1", '404 Not Found', '{"error":"task_not_found"}',
    requestData: ['text' => $comment['text']]), '404', $token);
expectError(request(['tasks:comments', '13'], $token, "GET $path HTTP/1.1", '200 OK', '[{"text":"incomplete"}]'), 'JSON', $token);
foreach ([
    [['tasks:comment', '13', '   '], 'пустым'],
    [['tasks:comment', '13', 'Текст', '--source=web'], 'api'],
    [['tasks:comments', 'UX-13'], 'ID'],
] as [$args, $diagnostic]) {
    $pipes = [];
    $process = startCli([...$args, '--json', '--no-interaction'], null, $token, $pipes);
    expectError(readResult($process, $pipes), $diagnostic, $token);
}
fwrite(STDOUT, 'Task comments CLI checks passed.'.PHP_EOL);
