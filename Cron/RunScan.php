<?php

declare(strict_types=1);

namespace ExpandingWeb\AgentReadiness\Cron;

use ExpandingWeb\AgentReadiness\Model\Config;
use ExpandingWeb\AgentReadiness\Model\ScanRunner;
use Psr\Log\LoggerInterface;

class RunScan
{
    /**
     * Constructor.
     *
     * @param Config $config
     * @param ScanRunner $runner
     * @param LoggerInterface $log
     */
    public function __construct(
        private readonly Config $config,
        private readonly ScanRunner $runner,
        private readonly LoggerInterface $log
    ) {
    }

    /**
     * Execute.
     */
    public function execute(): void
    {
        if (!$this->config->isCronScanEnabled()) {
            return;
        }
        try {
            $outcome = $this->runner->run();
            $this->log->info(isset($outcome['error'])
                ? 'AgentReadiness daily scan: ' . $outcome['error']
                : sprintf(
                    'AgentReadiness daily scan: %d/%d checks passed',
                    $outcome['passed'],
                    $outcome['applicable']
                ));
        } catch (\Throwable $e) {
            $this->log->error('AgentReadiness daily scan failed: ' . $e->getMessage());
        }
    }
}
