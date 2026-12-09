<?php

namespace AppBundle\Command;

use AppBundle\Service\BreakoutRunner;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Command\LockableTrait;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * Run the breakout of one dictionary now and record it in the run history.
 * Used by the dashboard's Run button and by breakout-webhook.php.
 */
class BreakoutRunCommand extends Command {

    use LockableTrait;

    protected static $defaultName = 'csweb:breakout-run';

    public function __construct(private BreakoutRunner $runner) {
        parent::__construct();
    }

    protected function configure(): void {
        $this->setDescription('Run the breakout of one dictionary and record it in the run history');
        $this->addArgument('dictionary', InputArgument::REQUIRED, 'Dictionary name');
        $this->addOption('source', null, InputOption::VALUE_REQUIRED, 'schedule, manual or api', 'manual');
        $this->addOption('json', null, InputOption::VALUE_NONE, 'Print the result as JSON');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int {
        $dict = strtoupper((string) $input->getArgument('dictionary'));
        if (!preg_match('/^[A-Z0-9_]{1,64}$/', $dict)) {
            $output->writeln('<error>Invalid dictionary name.</error>');
            return 2;
        }
        // One run per dictionary at a time.
        if (!$this->lock('csweb-breakout-run-' . $dict)) {
            $msg = "A breakout of $dict is already running.";
            $output->writeln($input->getOption('json') ? json_encode(['busy' => true, 'message' => $msg]) : $msg);
            return 3;
        }
        try {
            $r = $this->runner->run($dict, (string) $input->getOption('source'));
        } finally {
            $this->release();
        }
        if ($input->getOption('json')) {
            $output->writeln(json_encode($r, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE));
        } else {
            $output->writeln(sprintf('%s: %s — %s (%.1f s)', $dict, $r['status'], $r['summary'], $r['duration_ms'] / 1000));
        }
        return $r['exit_code'];
    }
}
