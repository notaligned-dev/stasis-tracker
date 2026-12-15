<?php

declare(strict_types=1);

namespace Stasis\Cli;

use InvalidArgumentException;
use RuntimeException;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\ConsoleOutputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Question\ConfirmationQuestion;

final class TaskDeleteCommand extends Command
{
    public function __construct(private ApiClient $api)
    {
        parent::__construct('tasks:delete');
        $this->setDescription('Навсегда удалить архивную задачу со всех досок')
            ->addArgument('reference', InputArgument::REQUIRED, 'Числовой ID задачи или ключ размещения')
            ->addOption('yes', null, InputOption::VALUE_NONE, 'Явно подтвердить необратимое удаление')
            ->addOption('json', null, InputOption::VALUE_NONE, 'Вывести результат в JSON');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $error = $output instanceof ConsoleOutputInterface ? $output->getErrorOutput() : $output;
        $yes = $input->getOption('yes');
        if (!$yes && !$input->isInteractive()) {
            $error->writeln('Для удаления без диалога явно укажите --yes.');

            return self::INVALID;
        }

        try {
            $reference = $input->getArgument('reference');
            if (1 !== preg_match('/\A(?:[a-z][a-z0-9]{0,7}-)?[1-9][0-9]*\z/i', $reference)) {
                throw new InvalidArgumentException('Укажите числовой ID задачи или ключ размещения.');
            }
            $task = $this->api->request('GET', '/tasks/'.rawurlencode($reference));
            $confirmation = $task->deleteConfirmation ?? null;
            if (!isset($task->archivedAt) || !is_string($confirmation) || 1 !== preg_match('/\A[0-9a-f]{64}\z/', $confirmation)) {
                throw new RuntimeException('Удаление задачи недоступно.');
            }
            if (!is_int($task->id ?? null) || $task->id < 1 || !is_string($task->name ?? null)) {
                throw new RuntimeException('API вернул JSON в неожиданном формате.');
            }
            foreach ($task->deleteSubtasks ?? [] as $child) {
                if (!is_int($child->id ?? null) || $child->id < 1 || !is_string($child->name ?? null)) {
                    throw new RuntimeException('API вернул JSON в неожиданном формате.');
                }
                $name = preg_replace('/[\p{Cc}\p{Cf}]/u', ' ', $child->name);
                $error->writeln('Будет удалена внутренняя подзадача «'.$name.'» (ID '.$child->id.').', OutputInterface::OUTPUT_RAW);
            }
            if (!empty($task->deleteSubtasks)) {
                $error->writeln('Чтобы сохранить подзадачу, восстановите родителя и добавьте подзадачу на доску.');
            }
            if (!$yes) {
                $name = preg_replace('/[\p{Cc}\p{Cf}]/u', ' ', $task->name);
                $error->writeln('Задача «'.$name.'» (ID '.$task->id.').', OutputInterface::OUTPUT_RAW);
                $error->writeln('Задача исчезнет со всех досок и из их архивов вместе с полями, комментариями и историей.');
                $question = new ConfirmationQuestion('Удалить навсегда? [y/N] ', false, '/\A(?:y|yes|д|да)\z/iu');
                if (!$this->getHelper('question')->ask($input, $error, $question)) {
                    $error->writeln('Удаление отменено.');

                    return self::FAILURE;
                }
            }

            $result = $this->api->request('DELETE', '/tasks/'.$task->id, 200, ['confirmation' => $confirmation]);
            if (($result->id ?? null) !== $task->id) {
                throw new RuntimeException('API вернул JSON в неожиданном формате.');
            }
        } catch (InvalidArgumentException $exception) {
            $error->writeln($exception->getMessage(), OutputInterface::OUTPUT_RAW);

            return self::INVALID;
        } catch (RuntimeException $exception) {
            $error->writeln($exception->getMessage(), OutputInterface::OUTPUT_RAW);

            return self::FAILURE;
        }
        $output->writeln($input->getOption('json')
            ? json_encode($result, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR)
            : 'Задача удалена навсегда (ID '.$result->id.').', OutputInterface::OUTPUT_RAW);

        return self::SUCCESS;
    }
}
