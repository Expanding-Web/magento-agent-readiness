<?php

declare(strict_types=1);

namespace ExpandingWeb\AgentReadiness\Cron;

use ExpandingWeb\AgentReadiness\Model\Config;
use ExpandingWeb\AgentReadiness\Model\ScanRepository;
use ExpandingWeb\AgentReadiness\Model\Tracking\HitLogger;
use Psr\Log\LoggerInterface;

class Prune
{
    /**
     * Constructor.
     *
     * @param Config $config
     * @param HitLogger $hits
     * @param ScanRepository $scans
     * @param LoggerInterface $log
     */
    public function __construct(
        private readonly Config $config,
        private readonly HitLogger $hits,
        private readonly ScanRepository $scans,
        private readonly LoggerInterface $log
    ) {
    }

    /**
     * Execute.
     */
    public function execute(): void
    {
        try {
            $this->hits->prune($this->config->retentionDays());
            $this->scans->prune();
        } catch (\Throwable $e) {
            $this->log->error('AgentReadiness prune failed: ' . $e->getMessage());
        }
    }
}
