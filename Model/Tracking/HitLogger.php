<?php

declare(strict_types=1);

namespace ExpandingWeb\AgentReadiness\Model\Tracking;

use Magento\Framework\App\ResourceConnection;
use Magento\Framework\DB\Select;
use Magento\Framework\Stdlib\DateTime\TimezoneInterface;
use Magento\Store\Model\StoreManagerInterface;

/**
 * Records agent traffic as one daily aggregate row per (day, agent, store):
 * a single upsert on the tiny fraction of requests that carry an agent UA.
 * Never allowed to break the request path — callers swallow failures.
 *
 * "Day" means the store's configured timezone, not the server's — a server
 * on UTC in front of a Warsaw store would otherwise bucket every evening's
 * traffic into tomorrow and skew every dashboard window by the offset.
 */
class HitLogger
{
    private const TABLE = 'expw_readiness_daily';

    /** @var int Rows recorded by a request with no resolvable store. */
    public const UNATTRIBUTED_STORE_ID = 0;

    /**
     * Constructor.
     *
     * @param ResourceConnection $resource
     * @param TimezoneInterface $timezone
     * @param StoreManagerInterface $storeManager
     */
    public function __construct(
        private readonly ResourceConnection $resource,
        private readonly TimezoneInterface $timezone,
        private readonly StoreManagerInterface $storeManager
    ) {
    }

    /**
     * Count one request by the named agent for today.
     *
     * @param string $agent
     */
    public function record(string $agent): void
    {
        $connection = $this->resource->getConnection();
        $connection->insertOnDuplicate(
            $this->resource->getTableName(self::TABLE),
            ['day' => $this->day(0), 'agent' => $agent, 'store_id' => $this->currentStoreId(), 'hits' => 1],
            ['hits' => new \Zend_Db_Expr('hits + 1')]
        );
    }

    /**
     * Requests per agent over the trailing $days days, busiest first.
     *
     * @param int $days Trailing window length in days.
     * @param ?array $storeIds Store views to count, null for installation-wide.
     * @return array<string,int>
     */
    public function totals(int $days, ?array $storeIds = null): array
    {
        $connection = $this->resource->getConnection();
        $select = $connection->select()
            ->from($this->resource->getTableName(self::TABLE), ['agent', 'total' => 'SUM(hits)'])
            ->where('day >= ?', $this->day($days - 1))
            ->group('agent')
            ->order('total DESC');
        $this->scope($select, $storeIds);

        $totals = [];
        foreach ($connection->fetchAll($select) as $row) {
            $totals[(string)$row['agent']] = (int)$row['total'];
        }

        return $totals;
    }

    /**
     * Requests per agent in a past window expressed as day counts, inclusive
     * of each named window's first calendar day. totalsBetween(60, 30) is the
     * 30 days immediately before totals(30), not a 31-day shifted comparison.
     *
     * @param int $fromDaysAgo Window start, days back.
     * @param int $toDaysAgo Window end, days back (exclusive).
     * @param ?array $storeIds Store views to count, null for installation-wide.
     * @return array<string,int>
     */
    public function totalsBetween(int $fromDaysAgo, int $toDaysAgo, ?array $storeIds = null): array
    {
        $connection = $this->resource->getConnection();
        $select = $connection->select()
            ->from($this->resource->getTableName(self::TABLE), ['agent', 'total' => 'SUM(hits)'])
            ->where('day >= ?', $this->day($fromDaysAgo - 1))
            ->where('day < ?', $this->day($toDaysAgo - 1))
            ->group('agent');
        $this->scope($select, $storeIds);

        $totals = [];
        foreach ($connection->fetchAll($select) as $row) {
            $totals[(string)$row['agent']] = (int)$row['total'];
        }

        return $totals;
    }

    /**
     * Zero-filled daily hit counts per agent, oldest first — sparkline feedstock.
     *
     * @param int $days Number of days in the series.
     * @param ?array $storeIds Store views to count, null for installation-wide.
     * @return array{days:list<string>,agents:array<string,list<int>>}
     */
    public function dailySeries(int $days, ?array $storeIds = null): array
    {
        $dayKeys = [];
        for ($i = $days - 1; $i >= 0; $i--) {
            $dayKeys[] = $this->day($i);
        }
        $index = array_flip($dayKeys);

        $connection = $this->resource->getConnection();
        $select = $connection->select()
            ->from($this->resource->getTableName(self::TABLE), ['day', 'agent', 'hits'])
            ->where('day >= ?', $this->day($days - 1));
        $this->scope($select, $storeIds);

        $agents = [];
        foreach ($connection->fetchAll($select) as $row) {
            $agent = (string)$row['agent'];
            $day = (string)$row['day'];
            if (!isset($index[$day])) {
                continue;
            }
            $agents[$agent] ??= array_fill(0, $days, 0);
            $agents[$agent][$index[$day]] += (int)$row['hits'];
        }

        return ['days' => $dayKeys, 'agents' => $agents];
    }

    /**
     * Delete aggregates older than the retention window.
     *
     * @param int $retentionDays Days of history to keep.
     */
    public function prune(int $retentionDays): void
    {
        $connection = $this->resource->getConnection();
        $connection->delete($this->resource->getTableName(self::TABLE), ['day < ?' => $this->day($retentionDays)]);
    }

    /**
     * Store view the current request belongs to, 0 when it cannot be resolved.
     *
     * @return int
     */
    private function currentStoreId(): int
    {
        try {
            return (int)$this->storeManager->getStore()->getId();
        } catch (\Throwable $noStore) {
            unset($noStore);

            return self::UNATTRIBUTED_STORE_ID;
        }
    }

    /**
     * Y-m-d of $daysAgo days back, in the store's configured timezone.
     *
     * @param int $daysAgo
     * @return string
     */
    private function day(int $daysAgo): string
    {
        $date = $this->timezone->date();
        if ($daysAgo > 0) {
            $date = $date->modify(sprintf('-%d days', $daysAgo));
        }

        return $date->format('Y-m-d');
    }

    /**
     * Narrow a select to a set of store views.
     *
     * Unattributed rows (store_id 0) are kept in scoped results so a request
     * that could not resolve its store still counts somewhere.
     *
     * @param Select $select Select to narrow.
     * @param ?array $storeIds Store view ids, null for installation-wide.
     */
    private function scope(Select $select, ?array $storeIds): void
    {
        if ($storeIds === null) {
            return;
        }
        $ids = array_values(array_unique(array_map('intval', $storeIds)));
        $ids[] = self::UNATTRIBUTED_STORE_ID;
        $select->where('store_id IN (?)', $ids);
    }
}
