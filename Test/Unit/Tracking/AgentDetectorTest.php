<?php

declare(strict_types=1);

namespace ExpandingWeb\AgentReadiness\Test\Unit\Tracking;

use ExpandingWeb\AgentReadiness\Model\Tracking\AgentDetector;
use PHPUnit\Framework\TestCase;

class AgentDetectorTest extends TestCase
{
    /**
     * Subject under test.
     *
     * @var AgentDetector
     */
    private AgentDetector $detector;

    /**
     * Set up.
     */
    protected function setUp(): void
    {
        $this->detector = new AgentDetector();
    }

    /**
     * Test crawler user agents are attributed.
     */
    public function testCrawlerUserAgentsAreAttributed(): void
    {
        $cases = [
            'Mozilla/5.0 AppleWebKit/537.36 (KHTML, like Gecko);'
                . ' compatible; GPTBot/1.2; +https://openai.com/gptbot' => 'GPTBot',
            'Mozilla/5.0 (compatible; ClaudeBot/1.0; +claudebot@anthropic.com)' => 'ClaudeBot',
            'Mozilla/5.0 (compatible; PerplexityBot/1.0; +https://perplexity.ai/perplexitybot)' => 'PerplexityBot',
            'Mozilla/5.0 (compatible; OAI-SearchBot/1.0; +https://openai.com/searchbot)' => 'OAI-SearchBot',
        ];
        foreach ($cases as $ua => $expected) {
            $this->assertSame($expected, $this->detector->detect($ua), $ua);
        }
    }

    /**
     * Test user triggered fetchers are attributed to their own names.
     */
    public function testUserTriggeredFetchersAreAttributedToTheirOwnNames(): void
    {
        $this->assertSame(
            'ChatGPT-User',
            $this->detector->detect(
                'Mozilla/5.0 AppleWebKit/537.36; compatible; ChatGPT-User/1.0; +https://openai.com/bot'
            )
        );
        $this->assertSame(
            'Claude-User',
            $this->detector->detect('Mozilla/5.0 (compatible; Claude-User/1.0; +Claude-User@anthropic.com)')
        );
    }

    /**
     * Test ordinary browsers and empty user agents are not.
     */
    public function testOrdinaryBrowsersAndEmptyUserAgentsAreNot(): void
    {
        $this->assertNull($this->detector->detect(
            'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36'
            . ' (KHTML, like Gecko) Chrome/126.0.0.0 Safari/537.36'
        ));
        $this->assertNull($this->detector->detect(''));
        $this->assertNull($this->detector->detect(null));
    }

    /**
     * Test matching is case insensitive.
     */
    public function testMatchingIsCaseInsensitive(): void
    {
        $this->assertSame('GPTBot', $this->detector->detect('gptbot/1.2'));
        $this->assertSame('Bingbot', $this->detector->detect('Mozilla/5.0 (compatible; BingBot/2.0)'));
    }
}
