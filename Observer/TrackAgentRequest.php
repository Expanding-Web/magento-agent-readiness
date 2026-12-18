<?php

declare(strict_types=1);

namespace ExpandingWeb\AgentReadiness\Observer;

use ExpandingWeb\AgentReadiness\Model\Config;
use ExpandingWeb\AgentReadiness\Model\Tracking\AgentDetector;
use ExpandingWeb\AgentReadiness\Model\Tracking\HitLogger;
use Magento\Framework\App\RequestInterface;
use Magento\Framework\Event\Observer;
use Magento\Framework\Event\ObserverInterface;
use Psr\Log\LoggerInterface;

/**
 * Counts storefront requests made by known AI agent user-agents as daily
 * aggregates. One upsert per matched request, nothing on the fast path for
 * everyone else, and no exception may ever reach the shopper.
 *
 * Runs on controller_action_predispatch, i.e. only for requests that reach
 * PHP: a page served from Varnish or the built-in full-page cache never
 * arrives here, so the counts are a floor of agent traffic, not a total.
 *
 * The event fires once per dispatched action, and a request routed through a
 * URL rewrite (every SEO product, category and CMS URL) dispatches twice: the
 * rewrite router forwards to the real action. The observer is shared, so a
 * flag holds the count to one per HTTP request.
 */
class TrackAgentRequest implements ObserverInterface
{
    /**
     * Whether this HTTP request has already been looked at.
     *
     * @var bool
     */
    private bool $seen = false;

    /**
     * Constructor.
     *
     * @param Config $config
     * @param AgentDetector $detector
     * @param HitLogger $logger
     * @param RequestInterface $request
     * @param LoggerInterface $log
     */
    public function __construct(
        private readonly Config $config,
        private readonly AgentDetector $detector,
        private readonly HitLogger $logger,
        private readonly RequestInterface $request,
        private readonly LoggerInterface $log
    ) {
    }

    /**
     * Execute.
     *
     * @param Observer $observer
     */
    public function execute(Observer $observer): void
    {
        if ($this->seen) {
            return;
        }
        $this->seen = true;
        try {
            if (!$this->config->isTrackingEnabled()) {
                return;
            }
            $agent = $this->detector->detect($this->request->getHeader('User-Agent') ?: null);
            if ($agent !== null) {
                $this->logger->record($agent);
            }
        } catch (\Throwable $e) {
            $this->log->warning('AgentReadiness tracking failed: ' . $e->getMessage());
        }
    }

    /**
     * Forget the per-request flag (application servers that reuse objects across requests call this).
     *
     * @return void
     */
    public function _resetState(): void
    {
        $this->seen = false;
    }
}
