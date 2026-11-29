<?php

declare(strict_types=1);

namespace Stasis\Cli;

use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\ConsoleOutputInterface;
use Symfony\Component\Console\Output\OutputInterface;

final class WhoAmICommand extends Command
{
    public function __construct()
    {
        parent::__construct('whoami');
    }

    protected function configure(): void
    {
        $this->setDescription('Узнать, от чьего имени работает CLI')
            ->addOption('json', null, InputOption::VALUE_NONE, 'Вывести числовой ID и логин в JSON');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $error = $output instanceof ConsoleOutputInterface ? $output->getErrorOutput() : $output;

        $apiUrl = getenv('STASIS_API_URL');
        if (false === $apiUrl || !$this->isApiUrl($apiUrl)) {
            $error->writeln('Укажите HTTP(S) адрес API в STASIS_API_URL, например http://127.0.0.1:8080/api.');

            return self::INVALID;
        }

        $token = getenv('STASIS_TOKEN');
        if (false === $token || 1 !== preg_match('/\A[0-9a-f]{64}\z/', $token)) {
            $error->writeln('Укажите действующий персональный токен в STASIS_TOKEN.');

            return self::INVALID;
        }

        $request = curl_init();
        $options = [
            CURLOPT_URL => rtrim($apiUrl, '/').'/auth/me',
            CURLOPT_HTTPHEADER => ['Accept: application/json', 'Authorization: Bearer '.$token],
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_CONNECTTIMEOUT => 3,
            CURLOPT_TIMEOUT => 10,
        ];
        if (false === $request || !curl_setopt_array($request, $options) || false === ($body = curl_exec($request))) {
            $error->writeln('Не удалось получить ответ API. Проверьте адрес и доступность сервера.');

            return self::FAILURE;
        }

        $status = curl_getinfo($request, CURLINFO_RESPONSE_CODE);
        if (200 !== $status) {
            $error->writeln(sprintf('API вернул HTTP %d.', $status));

            return self::FAILURE;
        }

        $data = json_decode($body, true);
        if (!is_int($data['id'] ?? null) || $data['id'] <= 0 || !is_string($data['login'] ?? null)) {
            $error->writeln('API вернул JSON в неожиданном формате.');

            return self::FAILURE;
        }

        $user = ['id' => $data['id'], 'login' => $data['login']];
        $output->writeln($input->getOption('json')
            ? json_encode($user, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR)
            : sprintf('%s (ID %d)', $user['login'], $user['id']), OutputInterface::OUTPUT_RAW);

        return self::SUCCESS;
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
