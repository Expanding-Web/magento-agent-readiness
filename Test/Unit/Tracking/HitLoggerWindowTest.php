<?php

declare(strict_types=1);

namespace ExpandingWeb\AgentReadiness\Test\Unit\Tracking;

use ExpandingWeb\AgentReadiness\Model\Tracking\HitLogger;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\Stdlib\DateTime\TimezoneInterface;
use PHPUnit\Framework\TestCase;

class HitLoggerWindowTest extends TestCase
{
    public function testTotalsUsesExactlyThirtyCalendarDaysIncludingToday(): void
    {
        $connection = new HitLoggerFakeConnection([
            ['agent' => 'GPTBot', 'total' => 30],
        ]);
        $logger = $this->logger($connection);

        $this->assertSame(['GPTBot' => 30], $logger->totals(30));

        $this->assertSame([
            ['day >= ?', '2026-07-20'],
        ], $connection->lastSelect?->wheres);
    }

    public function testTotalsBetweenUsesAdjacentThirtyDayComparisonWindow(): void
    {
        $connection = new HitLoggerFakeConnection([
            ['agent' => 'GPTBot', 'total' => 30],
        ]);
        $logger = $this->logger($connection);

        $this->assertSame(['GPTBot' => 30], $logger->totalsBetween(60, 30));

        $this->assertSame([
            ['day >= ?', '2026-06-20'],
            ['day < ?', '2026-07-20'],
        ], $connection->lastSelect?->wheres);
    }

    public function testDailySeriesUsesTheSameThirtyDayLowerBoundAndIgnoresOutsideRows(): void
    {
        $connection = new HitLoggerFakeConnection([
            ['day' => '2026-07-19', 'agent' => 'GPTBot', 'hits' => 99],
            ['day' => '2026-07-20', 'agent' => 'GPTBot', 'hits' => 2],
            ['day' => '2026-08-18', 'agent' => 'GPTBot', 'hits' => 4],
        ]);
        $logger = $this->logger($connection);

        $series = $logger->dailySeries(30);

        $this->assertCount(30, $series['days']);
        $this->assertSame('2026-07-20', $series['days'][0]);
        $this->assertSame('2026-08-18', $series['days'][29]);
        $this->assertSame(2, $series['agents']['GPTBot'][0]);
        $this->assertSame(4, $series['agents']['GPTBot'][29]);
        $this->assertSame(
            6,
            array_sum($series['agents']['GPTBot']),
            '31st day must not inflate sparkline or delta badge inputs',
        );
        $this->assertSame([
            ['day >= ?', '2026-07-20'],
        ], $connection->lastSelect?->wheres);
    }

    private function logger(HitLoggerFakeConnection $connection): HitLogger
    {
        $resource = $this->createMock(ResourceConnection::class);
        $resource->method('getConnection')->willReturn($connection);
        $resource->method('getTableName')->willReturnArgument(0);

        $timezone = $this->createMock(TimezoneInterface::class);
        $timezone->method('date')->willReturn(new \DateTimeImmutable('2026-08-18 12:00:00', new \DateTimeZone('UTC')));

        $storeManager = $this->createMock(\Magento\Store\Model\StoreManagerInterface::class);

        return new HitLogger($resource, $timezone, $storeManager);
    }
}
