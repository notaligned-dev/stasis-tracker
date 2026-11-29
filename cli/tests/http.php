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

function startCli(array $arguments, ?string $url, ?string $token, array &$pipes): mixed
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
        [PHP_BINARY, STASIS, ...$arguments],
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

function request(
    array $arguments,
    string $token,
    string $requestLine,
    ?string $responseStatus,
    string $body = '',
    string $extraHeaders = '',
    ?array $requestData = null,
): array
{
    $listener = stream_socket_server('tcp://127.0.0.1:0');
    check(is_resource($listener), 'Could not listen for an HTTP request.');
    $url = 'http://'.stream_socket_get_name($listener, false).'/api';
    $pipes = [];
    $process = startCli([...$arguments, '--json', '--no-interaction'], $url, $token, $pipes);
    $client = @stream_socket_accept($listener, 5);
    check(is_resource($client), 'stasis did not connect to the configured address.');
    stream_set_timeout($client, 5);
    check(rtrim((string) fgets($client)) === $requestLine, 'Unexpected request target.');
    $headers = [];
    while (false !== ($line = fgets($client)) && '' !== trim($line)) {
        $headers[] = trim($line);
    }
    check(in_array('Authorization: Bearer '.$token, $headers, true), 'Missing bearer authentication.');

    if (null !== $requestData) {
        check(in_array('Content-Type: application/json', $headers, true), 'Missing JSON content type.');
        $length = 0;
        foreach ($headers as $header) {
            if (str_starts_with(strtolower($header), 'content-length:')) {
                $length = (int) substr($header, strlen('content-length:'));
            }
        }
        check($length > 0, 'Missing JSON request body.');
        check(json_decode(stream_get_contents($client, $length), true) === $requestData, 'Unexpected JSON request body.');
    }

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

function expectJson(array $result, array $expected): void
{
    [$exitCode, $stdout, $stderr] = $result;
    check($exitCode === 0, 'Command failed for a valid response.');
    check($stderr === '', 'Command wrote a diagnostic on success.');
    check(json_decode($stdout, true) === $expected, 'Unexpected JSON output.');
}
