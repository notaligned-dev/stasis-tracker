<?php

declare(strict_types=1);

const STASIS = __DIR__.'/../stasis';

function check(bool $passed, string $message): void
{
    if (!$passed) {
        fwrite(STDERR, $message.PHP_EOL);
        exit(1);
    }
}

function startWhoami(?string $url, ?string $token, array &$pipes): mixed
{
    $env = getenv();
    unset($env['STASIS_API_URL'], $env['STASIS_TOKEN']);
    if (null !== $url) {
        $env['STASIS_API_URL'] = $url;
    }
    if (null !== $token) {
        $env['STASIS_TOKEN'] = $token;
    }

    $process = proc_open(
        [PHP_BINARY, STASIS, 'whoami', '--json', '--no-interaction'],
        [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
        $pipes,
        null,
        $env,
    );
    check(is_resource($process), 'Could not start stasis.');
    fclose($pipes[0]);

    return $process;
}

function readResult($process, array $pipes): array
{
    $stdout = stream_get_contents($pipes[1]);
    $stderr = stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);

    return [proc_close($process), $stdout, $stderr];
}

function expectError(array $result, string $diagnostic, string $token): void
{
    [$exitCode, $stdout, $stderr] = $result;
    check($exitCode !== 0, 'Expected an error exit code.');
    check($stdout === '', 'An error wrote to stdout.');
    check(!str_contains($stderr, $token), 'An error disclosed the test token.');
    check(str_contains($stderr, $diagnostic), 'Expected a diagnostic containing '.$diagnostic.'.');
}

function request(string $token, ?string $responseStatus, string $body = '', string $extraHeaders = ''): array
{
    $listener = stream_socket_server('tcp://127.0.0.1:0');
    check(is_resource($listener), 'Could not listen for an HTTP request.');
    $url = 'http://'.stream_socket_get_name($listener, false).'/api';
    $pipes = [];
    $process = startWhoami($url, $token, $pipes);
    $client = @stream_socket_accept($listener, 5);
    check(is_resource($client), 'stasis did not connect to the configured address.');
    stream_set_timeout($client, 5);
    check(rtrim((string) fgets($client)) === 'GET /api/auth/me HTTP/1.1', 'Unexpected request target.');
    $headers = [];
    while (false !== ($line = fgets($client)) && '' !== trim($line)) {
        $headers[] = trim($line);
    }
    check(in_array('Authorization: Bearer '.$token, $headers, true), 'Missing bearer authentication.');

    if (null !== $responseStatus) {
        fwrite($client, "HTTP/1.1 $responseStatus\r\nContent-Length: ".strlen($body)."\r\nConnection: close\r\n$extraHeaders\r\n$body");
    }
    fclose($client);
    $result = readResult($process, $pipes);
    if ('302 Found' === $responseStatus) {
        check(!is_resource(@stream_socket_accept($listener, 0)), 'stasis followed an HTTP redirect.');
    }
    fclose($listener);

    return $result;
}

$token = bin2hex(random_bytes(32));
$pipes = [];
$process = startWhoami(null, $token, $pipes);
expectError(readResult($process, $pipes), 'STASIS_API_URL', $token);
$process = startWhoami('http://127.0.0.1/api', null, $pipes);
expectError(readResult($process, $pipes), 'STASIS_TOKEN', $token);
$process = startWhoami('file:///tmp/api', $token, $pipes);
expectError(readResult($process, $pipes), 'STASIS_API_URL', $token);
$process = startWhoami('http://127.0.0.1/api', $token."\r\nX-Injected: 1", $pipes);
expectError(readResult($process, $pipes), 'STASIS_TOKEN', $token);

[$exitCode, $stdout, $stderr] = request($token, '200 OK', '{"login":"agent","id":42,"extra":null}');
check($exitCode === 0, 'whoami failed for a valid response.');
check($stderr === '', 'whoami wrote a diagnostic on success.');
check(json_decode($stdout, true) === ['id' => 42, 'login' => 'agent'], 'Unexpected whoami JSON.');

expectError(request($token, '401 Unauthorized', $token), 'HTTP 401', $token);
expectError(request($token, '200 OK', '{"id":"42","login":"'.$token.'"}'), 'JSON', $token);
expectError(request($token, '200 OK', $token), 'JSON', $token);
expectError(request($token, '302 Found', extraHeaders: "Location: /redirected\r\n"), 'HTTP 302', $token);
expectError(request($token, null), 'API', $token);

fwrite(STDOUT, 'whoami checks passed.'.PHP_EOL);
