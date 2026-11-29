<?php

declare(strict_types=1);

require __DIR__.'/http.php';

$token = bin2hex(random_bytes(32));
$pipes = [];
$arguments = ['whoami', '--json', '--no-interaction'];
$process = startCli($arguments, null, $token, $pipes);
expectError(readResult($process, $pipes), 'STASIS_API_URL', $token);
$process = startCli($arguments, 'http://127.0.0.1/api', null, $pipes);
expectError(readResult($process, $pipes), 'STASIS_TOKEN', $token);
$process = startCli($arguments, 'file:///tmp/api', $token, $pipes);
expectError(readResult($process, $pipes), 'STASIS_API_URL', $token);
$process = startCli($arguments, 'http://127.0.0.1/api', $token."\r\nX-Injected: 1", $pipes);
expectError(readResult($process, $pipes), 'STASIS_TOKEN', $token);

$whoami = fn (?string $status, string $body = '', string $headers = '') => request(['whoami'], $token, 'GET /api/auth/me HTTP/1.1', $status, $body, $headers);
expectJson($whoami('200 OK', '{"login":"agent","id":42,"extra":null}'), ['id' => 42, 'login' => 'agent']);
expectError($whoami('401 Unauthorized', $token), 'HTTP 401', $token);
expectError($whoami('200 OK', '{"id":"42","login":"'.$token.'"}'), 'JSON', $token);
expectError($whoami('200 OK', $token), 'JSON', $token);
expectError($whoami('302 Found', headers: "Location: /redirected\r\n"), 'HTTP 302', $token);
expectError($whoami(null), 'API', $token);

fwrite(STDOUT, 'whoami checks passed.'.PHP_EOL);
