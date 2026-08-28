<?php

declare(strict_types=1);

namespace ExpandingWeb\AgentReadiness\Test\Unit\Config;

use ExpandingWeb\AgentReadiness\Model\Config;
use PHPUnit\Framework\TestCase;

/**
 * The dashboard's one outbound link must stay neutral: no UTM or campaign
 * identifiers, no query string at all — nothing about the merchant's store.
 */
class SuiteLinkTest extends TestCase
{
    public function testSuiteLinkCarriesNoQueryStringOrFragment(): void
    {
        $parts = parse_url(Config::SUITE_URL);

        $this->assertSame('https', $parts['scheme'] ?? '');
        $this->assertSame('expandingweb.com', $parts['host'] ?? '');
        $this->assertArrayNotHasKey('query', $parts, 'Admin links must not carry parameters');
        $this->assertArrayNotHasKey('fragment', $parts);
        $this->assertStringNotContainsString('utm_', Config::SUITE_URL);
    }
}
