<?php

declare(strict_types=1);

namespace ExpandingWeb\AgentReadiness\Test\Unit\Tracking;

use ExpandingWeb\AgentReadiness\Model\Config;
use ExpandingWeb\AgentReadiness\Model\Tracking\AgentDetector;
use ExpandingWeb\AgentReadiness\Model\Tracking\HitLogger;
use ExpandingWeb\AgentReadiness\Observer\TrackAgentRequest;
use Magento\Framework\App\Request\Http as HttpRequest;
use Magento\Framework\Event\Observer;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

/**
 * A URL-rewritten storefront request (product, category, CMS page) fires
 * controller_action_predispatch twice: once for the rewrite router's forward,
 * once for the real action. Measured on Magento 2.4.8 before the fix: every
 * product-page hit by an agent was counted as two.
 */
class TrackAgentRequestTest extends TestCase
{
    /**
     * Test a forwarded request is counted once.
     */
    public function testForwardedRequestIsCountedOnce(): void
    {
        $observer = $this->observer($this->exactly(1));

        $observer->execute(new Observer());
        $observer->execute(new Observer());
    }

    /**
     * Test the reset hook lets the next request count again.
     */
    public function testResetStateCountsTheNextRequest(): void
    {
        $observer = $this->observer($this->exactly(2));

        $observer->execute(new Observer());
        $observer->_resetState();
        $observer->execute(new Observer());
    }

    /**
     * Build the observer with a logger expecting the given number of records.
     *
     * @param \PHPUnit\Framework\MockObject\Rule\InvocationOrder $times
     * @return TrackAgentRequest
     */
    private function observer($times): TrackAgentRequest
    {
        $config = $this->createMock(Config::class);
        $config->method('isTrackingEnabled')->willReturn(true);
        $request = $this->createMock(HttpRequest::class);
        $request->method('getHeader')->willReturn('Mozilla/5.0 (compatible; GPTBot/1.2; +https://openai.com/gptbot)');
        $hits = $this->createMock(HitLogger::class);
        $hits->expects($times)->method('record')->with('GPTBot');

        return new TrackAgentRequest(
            $config,
            new AgentDetector(),
            $hits,
            $request,
            $this->createMock(LoggerInterface::class)
        );
    }
}
