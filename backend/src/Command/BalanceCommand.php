<?php

declare(strict_types=1);

namespace App\Command;

use App\Service\Billing\BillingService;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * oracul:balance <tg_id>            — shows the balance and spending
 * oracul:balance <tg_id> <usd>      — adds money (negative amount takes it away)
 */
#[AsCommand(name: 'oracul:balance', description: 'Show or top up the balance of an Oracul user')]
final class BalanceCommand extends Command
{
    public function __construct(
        private readonly BillingService $billing,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this
            ->addArgument('tg_id', InputArgument::REQUIRED, 'Telegram user id')
            ->addArgument('amount', InputArgument::OPTIONAL, 'USD to add (negative to take away)')
            ->addOption('note', null, InputOption::VALUE_REQUIRED, 'Note stored with the top-up', 'console');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $tgId = (int) $input->getArgument('tg_id');
        if ($tgId === 0) {
            $output->writeln('<error>tg_id is required</error>');
            return Command::INVALID;
        }

        $amount = $input->getArgument('amount');
        if ($amount !== null) {
            $amount = str_replace(',', '.', (string) $amount);
            if (!is_numeric($amount)) {
                $output->writeln('<error>amount must be a number</error>');
                return Command::INVALID;
            }
            try {
                $balance = $this->billing->topUp($tgId, (float) $amount, (string) $input->getOption('note'));
            } catch (\InvalidArgumentException $e) {
                $output->writeln('<error>' . $e->getMessage() . '</error>');
                return Command::FAILURE;
            }
            $output->writeln(sprintf('<info>Balance of %d: %s</info>', $tgId, BillingService::money($balance)));

            return Command::SUCCESS;
        }

        $s = $this->billing->summary($tgId);
        $output->writeln(sprintf('Balance: %s%s', BillingService::money((float) $s['balance_usd']), $s['is_admin'] ? ' (admin, never blocked)' : ''));
        foreach (['today', 'month', 'all'] as $period) {
            $output->writeln(sprintf('%-6s %s', $period, BillingService::money((float) $s[$period]['usd'])));
            foreach ($s[$period]['by_model'] as $row) {
                $output->writeln(sprintf('         %-7s %-28s %s  in %d / out %d / units %s', $row['kind'], $row['name'], BillingService::money((float) $row['usd']), $row['tokens_in'], $row['tokens_out'], $row['units']));
            }
        }

        return Command::SUCCESS;
    }
}
