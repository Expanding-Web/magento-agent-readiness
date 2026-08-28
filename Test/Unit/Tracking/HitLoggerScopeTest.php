<?php

declare(strict_types=1);

namespace ExpandingWeb\AgentReadiness\Test\Unit\Tracking;

use ExpandingWeb\AgentReadiness\Model\Tracking\HitLogger;
use PHPUnit\Framework\TestCase;
use ReflectionMethod;

/**
 * Traffic used to be counted installation-wide with no way to ask which
 * storefront it belonged to, so a merchant with five websites saw one number —
 * and revenue exposure multiplied it by one website's basket. These tests pin
 * the scoping rules the fix introduced.
 */
class HitLoggerScopeTest extends TestCase
{
    /**
     * Collect the WHERE fragments the scope helper adds to a select.
     *
     * @param ?array $storeIds Store views to scope to, null for installation-wide.
     * @return list<array{0: string, 1: mixed}> where() calls, as (condition, value).
     */
    private function scopeCalls(?array $storeIds): array
    {
        $select = new HitLoggerScopeSelect();
        $logger = (new \ReflectionClass(HitLogger::class))->newInstanceWithoutConstructor();
        $method = new ReflectionMethod(HitLogger::class, 'scope');
        $method->invoke($logger, $select, $storeIds);

        return $select->calls;
    }

    public function testInstallationWideAsksForNoStoreFilter(): void
    {
        $this->assertSame([], $this->scopeCalls(null), 'A null scope must not narrow the query at all.');
    }

    public function testScopingToOneStoreStillCountsUnattributedRows(): void
    {
        $calls = $this->scopeCalls([3]);

        $this->assertCount(1, $calls);
        $this->assertSame('store_id IN (?)', $calls[0][0]);
        $this->assertSame(
            [3, HitLogger::UNATTRIBUTED_STORE_ID],
            $calls[0][1],
            'Rows written before the column existed carry store_id 0; dropping them would make a '
            . "merchant's history appear to vanish on upgrade."
        );
    }

    public function testStoreIdsAreDeduplicatedAndCastToInt(): void
    {
        $calls = $this->scopeCalls(['2', 2, '5']);

        $this->assertSame([2, 5, HitLogger::UNATTRIBUTED_STORE_ID], $calls[0][1]);
    }
}
