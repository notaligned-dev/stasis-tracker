<?php

declare(strict_types=1);

namespace Stasis\Cli;

use InvalidArgumentException;
use JsonException;
use RuntimeException;

final class ApiClient
{
    public function request(string $method, string $path, int $expectedStatus = 200, ?array $data = null): mixed
    {
        $apiUrl = getenv('STASIS_API_URL');
        if (false === $apiUrl || !$this->isApiUrl($apiUrl)) {
            throw new InvalidArgumentException('Укажите HTTP(S) адрес API в STASIS_API_URL, например http://127.0.0.1:8080/api.');
        }

        $token = getenv('STASIS_TOKEN');
        if (false === $token || 1 !== preg_match('/\A[0-9a-f]{64}\z/', $token)) {
            throw new InvalidArgumentException('Укажите действующий персональный токен в STASIS_TOKEN.');
        }

        $headers = ['Accept: application/json', 'Authorization: Bearer '.$token];
        $options = [
            CURLOPT_URL => rtrim($apiUrl, '/').$path,
            CURLOPT_CUSTOMREQUEST => $method,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_CONNECTTIMEOUT => 3,
            CURLOPT_TIMEOUT => 10,
        ];
        if (null !== $data) {
            try {
                $options[CURLOPT_POSTFIELDS] = json_encode($data, JSON_THROW_ON_ERROR);
            } catch (JsonException) {
                throw new InvalidArgumentException('Передайте название и описание в UTF-8.');
            }
            $headers[] = 'Content-Type: application/json';
        }
        $options[CURLOPT_HTTPHEADER] = $headers;

        $request = curl_init();
        if (false === $request || !curl_setopt_array($request, $options) || false === ($body = curl_exec($request))) {
            throw new RuntimeException('Не удалось получить ответ API. Проверьте адрес и доступность сервера.');
        }

        $status = curl_getinfo($request, CURLINFO_RESPONSE_CODE);
        if ($expectedStatus !== $status) {
            throw new RuntimeException(sprintf('API вернул HTTP %d.', $status));
        }

        try {
            return json_decode($body, flags: JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            throw new RuntimeException('API вернул JSON в неожиданном формате.');
        }
    }

    private function isApiUrl(string $url): bool
    {
        if (false === filter_var($url, FILTER_VALIDATE_URL)) {
            return false;
        }

        $parts = parse_url($url);

        return in_array(strtolower($parts['scheme'] ?? ''), ['http', 'https'], true)
            && !isset($parts['user'])
            && !isset($parts['query']) && !isset($parts['fragment']);
    }
}
