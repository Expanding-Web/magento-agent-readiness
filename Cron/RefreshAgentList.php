<?php

declare(strict_types=1);

namespace ExpandingWeb\AgentReadiness\Cron;

use ExpandingWeb\AgentReadiness\Model\Config;
use ExpandingWeb\AgentReadiness\Model\Tracking\AgentListProvider;
use Psr\Log\LoggerInterface;

/**
 * Daily refresh of the agent user-agent token list. Opt-in: the module's
 * default promise is that nothing but the store's own URLs is ever
 * requested, so without the "Refresh Agent List Daily" setting this cron
 * does nothing and detection runs on the compiled-in list.
 */
class RefreshAgentList
{
    /**
     * Constructor.
     *
     * @param Config $config
     * @param AgentListProvider $provider
     * @param LoggerInterface $log
     */
    public function __construct(
        private readonly Config $config,
        private readonly AgentListProvider $provider,
        private readonly LoggerInterface $log
    ) {
    }

    /**
     * Execute.
     */
    public function execute(): void
    {
        if (!$this->config->isAgentListRefreshEnabled() || !$this->config->isTrackingEnabled()) {
            return;
        }
        try {
            if (!$this->provider->refresh()) {
                $this->log->info(
                    'AgentReadiness agent-UA list refresh skipped — service unavailable, keeping current list'
                );
            }
        } catch (\Throwable $e) {
            $this->log->error('AgentReadiness agent-UA list refresh failed: ' . $e->getMessage());
        }
    }
}
