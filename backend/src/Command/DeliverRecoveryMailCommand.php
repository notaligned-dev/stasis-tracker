<?php

namespace App\Command;

use App\Account\AccountAccess;
use Doctrine\DBAL\Exception;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

#[AsCommand(name: 'stasis:mail:deliver-recovery', description: 'Обработать очередь ссылок восстановления')]
final class DeliverRecoveryMailCommand extends Command
{
    public function __construct(private AccountAccess $access)
    {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->addOption('watch', null, InputOption::VALUE_NONE, 'Постоянно проверять очередь');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $watch = $input->getOption('watch');
        $nextCleanup = 0;
        do {
            try {
                if (time() >= $nextCleanup) {
                    $this->access->discardExpiredData();
                    $nextCleanup = time() + 60;
                }
                $delivered = $this->access->deliverNextRecovery();
            } catch (Exception) {
                $output->writeln('Очередь восстановления недоступна.');
                $delivered = false;
            }
            if (false === $delivered) {
                $output->writeln('Обработка письма восстановления завершилась ошибкой.');
                if (!$watch) {
                    return Command::FAILURE;
                }
            }
            if ($watch && true !== $delivered) {
                sleep(2);
            }
        } while ($watch || true === $delivered);

        return Command::SUCCESS;
    }
}

