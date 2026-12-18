<?php

declare(strict_types=1);

namespace App\Command;

use App\Engine\JobRunner;
use App\Repository\JobQueue;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * Cron safety net (no daemons): returns stuck jobs to the queue and works it for ~55 s.
 * The Docker image runs it in a loop (start.sh). On a plain server add a cron entry, e.g.:
 *   * * * * * cd /path/to/oracul/backend && php bin/console oracul:tick
 */
#[AsCommand(name: 'oracul:tick', description: 'Work the Oracul job queue for up to ~55 seconds (cron each minute)')]
final class TickCommand extends Command
{
    public function __construct(
        private readonly JobRunner $runner,
        private readonly JobQueue $jobs,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->addOption('budget', null, InputOption::VALUE_REQUIRED, 'Seconds to keep claiming jobs', '55');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $reset = $this->jobs->resetStale();
        if (random_int(1, 60) === 1) {
            $this->jobs->purgeOld();
        }

        $budget = max(1.0, (float) $input->getOption('budget'));
        $done = $this->runner->work($budget, 2.0);

        if ($output->isVerbose() || $reset > 0) {
            $output->writeln(sprintf('stale reset: %d, jobs processed: %s', $reset, $done < 0 ? 'all workers busy' : (string) $done));
        }

        return Command::SUCCESS;
    }
}
