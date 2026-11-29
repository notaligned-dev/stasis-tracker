<?php

declare(strict_types=1);

namespace Stasis\Cli;

use InvalidArgumentException;
use RuntimeException;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\ConsoleOutputInterface;
use Symfony\Component\Console\Output\OutputInterface;

abstract class ApiCommand extends Command
{
    public function __construct(string $name, protected ApiClient $api)
    {
        parent::__construct($name);
        $this->addOption('json', null, InputOption::VALUE_NONE, 'Вывести результат в JSON');
    }

    abstract protected function fetch(InputInterface $input): array;

    abstract protected function format(array $data): string;

    protected function positiveId(string $value, string $diagnostic): int
    {
        $id = filter_var($value, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 2147483647]]);
        if (false === $id) {
            throw new InvalidArgumentException($diagnostic);
        }

        return $id;
    }

    final protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $error = $output instanceof ConsoleOutputInterface ? $output->getErrorOutput() : $output;
        try {
            $data = $this->fetch($input);
        } catch (InvalidArgumentException $exception) {
            $error->writeln($exception->getMessage(), OutputInterface::OUTPUT_RAW);

            return self::INVALID;
        } catch (RuntimeException $exception) {
            $error->writeln($exception->getMessage(), OutputInterface::OUTPUT_RAW);

            return self::FAILURE;
        }

        $output->writeln($input->getOption('json')
            ? json_encode($data, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR)
            : $this->format($data), OutputInterface::OUTPUT_RAW);

        return self::SUCCESS;
    }
}
