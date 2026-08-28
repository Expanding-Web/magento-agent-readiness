<?php

declare(strict_types=1);

namespace ExpandingWeb\AgentReadiness\Test\Unit\ViewModel;

use ExpandingWeb\AgentReadiness\ViewModel\Dashboard;
use PHPUnit\Framework\TestCase;
use ReflectionClass;

class DashboardPresentationTest extends TestCase
{
    /**
     * Subject under test.
     *
     * @var Dashboard
     */
    private Dashboard $dashboard;

    /**
     * Set up.
     */
    protected function setUp(): void
    {
        /** @var Dashboard $dashboard */
        $dashboard = (new ReflectionClass(Dashboard::class))->newInstanceWithoutConstructor();
        $this->dashboard = $dashboard;
    }

    /**
     * Test known check uses human summary severity and folded technical detail.
     */
    public function testKnownCheckUsesHumanSummarySeverityAndFoldedTechnicalDetail(): void
    {
        $presentation = $this->dashboard->checkPresentation([
            'id' => 'UCP-01',
            'name' => '/.well-known/ucp profile conforming to UCP 2026-04-08',
            'status' => 'fail',
            'verdict' => '/.well-known/ucp does not conform to UCP 2026-04-08 — missing "ucp" object.',
        ]);

        $this->assertSame('/.well-known/ucp profile conforming to UCP', (string)$presentation['name']);
        $this->assertSame('UCP-01', $presentation['id']);
        $this->assertSame('warning', $presentation['severity']);
        $this->assertSame('Profile missing or invalid', (string)$presentation['verdict']);
        $this->assertSame(
            '/.well-known/ucp does not conform to UCP 2026-04-08 — missing "ucp" object.',
            $presentation['detail']
        );
    }

    /**
     * Test critical check gets short fail verdict.
     */
    public function testCriticalCheckGetsShortFailVerdict(): void
    {
        $presentation = $this->dashboard->checkPresentation([
            'id' => 'MCP-01',
            'name' => 'Advertised MCP endpoint reachable',
            'status' => 'fail',
            'verdict' => 'The endpoint answered but exposes no tools.',
        ]);

        $this->assertSame('critical', $presentation['severity']);
        $this->assertSame('Agent tool endpoint unreachable', (string)$presentation['verdict']);
    }

    /**
     * Test not-applicable and unknown states stay readable.
     */
    public function testNotApplicableAndUnknownStatesStayReadable(): void
    {
        $na = $this->dashboard->checkPresentation([
            'id' => 'AGENT-01',
            'name' => 'AI agent user-agents served at the edge',
            'status' => 'na',
            'verdict' => 'The homepage did not answer with 200 for the scanner, so there is no baseline.',
        ]);
        $unknown = $this->dashboard->checkPresentation([
            'id' => 'CUSTOM-01',
            'name' => 'Future extension check',
            'status' => 'warning',
            'verdict' => 'Long future implementation detail.',
        ]);

        $this->assertSame('Edge behaviour not assessed', (string)$na['verdict']);
        $this->assertSame('critical', $na['severity']);
        $this->assertSame('Review recommended', (string)$unknown['verdict']);
        $this->assertSame('info', $unknown['severity']);
    }

    public function testKnownCheckLabelsAreReturnedAsTranslatablePhrases(): void
    {
        $presentation = $this->dashboard->checkPresentation([
            'id' => 'CRAWL-01',
            'name' => 'Stored English scanner name',
            'status' => 'pass',
            'verdict' => 'Long technical scanner detail.',
        ]);

        $this->assertSame('Crawl limits on search and faceted URLs', (string)$presentation['name']);
        $this->assertSame('Crawl space is bounded', (string)$presentation['verdict']);
    }

    /**
     * Every check the scanner ships has a short verdict for every status it can produce.
     */
    public function testEveryShippedCheckHasAShortVerdictForEveryStatus(): void
    {
        foreach (\ExpandingWeb\AgentReadiness\Model\Scanner\Scanner::CHECKS as $check) {
            foreach (['pass', 'fail', 'na'] as $status) {
                $presentation = $this->dashboard->checkPresentation(['id' => $check['id'], 'status' => $status]);
                $this->assertNotContains(
                    (string)$presentation['verdict'],
                    ['Looks good', 'Needs attention', 'Not applicable', 'Not assessed yet'],
                    $check['id'] . ':' . $status . ' falls back to the generic verdict'
                );
                $this->assertNotSame(
                    $check['id'],
                    (string)$presentation['name'],
                    $check['id'] . ' has no plain-language name'
                );
            }
        }
    }
}
