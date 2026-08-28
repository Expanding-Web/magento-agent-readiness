<?php

declare(strict_types=1);

namespace ExpandingWeb\AgentReadiness\Test\Unit\ViewModel;

use ExpandingWeb\AgentReadiness\Model\ScanRepository;
use ExpandingWeb\AgentReadiness\Model\Tracking\HitLogger;
use ExpandingWeb\AgentReadiness\ViewModel\Dashboard;
use PHPUnit\Framework\TestCase;
use ReflectionClass;

class DashboardMetricsTest extends TestCase
{
    public function testScorePercentReturnsNullForMissingErroredOrNonApplicableScans(): void
    {
        foreach ([null, ['error' => 'boom', 'applicable' => 9], ['passed' => 0, 'applicable' => 0]] as $scan) {
            $dashboard = $this->dashboardWithScan($scan);
            $this->assertNull($dashboard->scorePercent());
            $this->assertSame('warn', $dashboard->scoreLevel());
        }
    }

    public function testScorePercentRoundsAndScoreLevelUsesDashboardThresholds(): void
    {
        $this->assertSame(78, $this->dashboardWithScan(['passed' => 7, 'applicable' => 9])->scorePercent());
        $this->assertSame('warn', $this->dashboardWithScan(['passed' => 7, 'applicable' => 9])->scoreLevel());
        $this->assertSame('good', $this->dashboardWithScan(['passed' => 9, 'applicable' => 9])->scoreLevel());
        $this->assertSame('bad', $this->dashboardWithScan(['passed' => 6, 'applicable' => 9])->scoreLevel());
    }

    public function testTrafficCardsCompareEqualThirtyDayWindowsWithoutInflatedDelta(): void
    {
        $hits = $this->createMock(HitLogger::class);
        $hits->method('totals')->willReturnMap([
            [90, null, ['GPTBot' => 600]],
            [30, null, ['GPTBot' => 300]],
            [7, null, ['GPTBot' => 70]],
        ]);
        $hits->expects($this->once())->method('totalsBetween')->with(60, 30)->willReturn(['GPTBot' => 300]);
        $hits->method('dailySeries')->with(Dashboard::SPARK_DAYS)->willReturn([
            'days' => [],
            'agents' => ['GPTBot' => [0, 0, 0, 0, 0, 0, 0, 0, 0, 0, 0, 0, 10, 20]],
        ]);
        $dashboard = $this->dashboard(['hits' => $hits]);

        $cards = $dashboard->trafficCards();

        $this->assertCount(1, $cards);
        $this->assertSame('GPTBot', $cards[0]['agent']);
        $this->assertSame(300, $cards[0]['total30']);
        $this->assertSame(70, $cards[0]['total7']);
        $this->assertSame(600, $cards[0]['total90']);
        $this->assertSame(
            0,
            $cards[0]['delta_pct'],
            'equal adjacent 30-day windows should render 0%, not a systematic positive badge'
        );
        $this->assertSame([0, 0, 0, 0, 0, 0, 0, 0, 0, 0, 0, 0, 10, 20], $cards[0]['spark']);
    }

    private function dashboardWithScan(?array $scan): Dashboard
    {
        $scans = $this->createMock(ScanRepository::class);
        $scans->method('latest')->willReturn($scan);

        return $this->dashboard(['scans' => $scans]);
    }

    /** @param array<string, object> $deps */
    private function dashboard(array $deps = []): Dashboard
    {
        /** @var Dashboard $dashboard */
        $dashboard = (new ReflectionClass(Dashboard::class))->newInstanceWithoutConstructor();
        foreach ($deps as $property => $value) {
            $this->set($dashboard, $property, $value);
        }

        return $dashboard;
    }

    private function set(Dashboard $dashboard, string $property, mixed $value): void
    {
        $ref = new ReflectionClass(Dashboard::class);
        $prop = $ref->getProperty($property);
        $prop->setValue($dashboard, $value);
    }
}
