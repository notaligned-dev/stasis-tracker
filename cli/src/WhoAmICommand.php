<?php

declare(strict_types=1);

namespace Stasis\Cli;

use RuntimeException;
use Symfony\Component\Console\Input\InputInterface;

final class WhoAmICommand extends ApiCommand
{
    public function __construct(ApiClient $api)
    {
        parent::__construct('whoami', $api);
        $this->setDescription('Узнать, от чьего имени работает CLI');
    }

    protected function fetch(InputInterface $input): array
    {
        $data = $this->api->request('GET', '/auth/me');
        if (!is_int($data->id ?? null) || $data->id <= 0 || !is_string($data->login ?? null)) {
            throw new RuntimeException('API вернул JSON в неожиданном формате.');
        }

        return ['id' => $data->id, 'login' => $data->login];
    }

    protected function format(array $data): string
    {
        return sprintf('%s (ID %d)', $data['login'], $data['id']);
    }
}
