<?php

declare(strict_types=1);

require __DIR__.'/http.php';

$token = bin2hex(random_bytes(32));
$roster = '/api/projects/42/members';
$owner = ['id' => 7, 'login' => 'owner', 'role' => 'owner'];
$member = ['id' => 13, 'login' => 'участник', 'role' => 'member'];
$json = static fn (array $data): string => json_encode($data, JSON_THROW_ON_ERROR);

$pipes = [];
$process = startCli(['projects:members:add', '--help'], null, null, $pipes);
[$exit, $output, $error] = readResult($process, $pipes);
check($exit === 0 && str_contains($output, 'login') && $error === '', 'Missing help for adding by login.');

expectJson(request(['projects:members:list', '42'], $token, "GET $roster HTTP/1.1", '200 OK', $json([$owner, $member])), [$owner, $member]);
expectJson(request(
    ['projects:members:add', '42', $member['login']],
    $token,
    "POST $roster HTTP/1.1",
    '200 OK',
    $json($member),
    requestData: ['login' => $member['login']],
), $member);
expectJson(request(['projects:members:remove', '42', '13'], $token, "DELETE $roster/13 HTTP/1.1", '200 OK', '{"id":13}'), ['id' => 13]);
expectError(request(['projects:members:list', '42'], $token, "GET $roster HTTP/1.1", '404 Not Found'), 'HTTP 404', $token);
expectError(request(['projects:members:list', '42'], $token, "GET $roster HTTP/1.1", '200 OK', '[{"id":7,"login":"owner","role":"admin"}]'), 'JSON', $token);

$process = startCli(['projects:members:remove', '42', '0', '--json', '--no-interaction'], null, $token, $pipes);
expectError(readResult($process, $pipes), 'ID', $token);

fwrite(STDOUT, 'project member command checks passed.'.PHP_EOL);
