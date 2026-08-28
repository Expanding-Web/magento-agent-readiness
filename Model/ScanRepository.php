<?php

declare(strict_types=1);

namespace ExpandingWeb\AgentReadiness\Model;

use Magento\Framework\App\ResourceConnection;

/**
 * Persistence for readiness-scan runs. Deliberately thin — a scan is an
 * append-only fact (score, per-check verdicts as JSON, or a scan-level
 * error), read back as the latest row and, later, as a history series.
 */
class ScanRepository
{
    private const TABLE = 'expw_readiness_scan';

    /** How many scan rows to keep. */
    private const KEEP_SCANS = 400;

    /**
     * Constructor.
     *
     * @param ResourceConnection $resource
     */
    public function __construct(private readonly ResourceConnection $resource)
    {
    }

    /**
     * Save result.
     *
     * @param array{results:list<array>,passed:int,applicable:int} $scan
     */
    public function saveResult(array $scan): void
    {
        $connection = $this->resource->getConnection();
        $connection->insert($this->resource->getTableName(self::TABLE), [
            'passed' => $scan['passed'],
            'applicable' => $scan['applicable'],
            'results' => json_encode($scan['results'], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE),
            'error' => null,
        ]);
    }

    /**
     * Save error.
     *
     * @param string $message
     */
    public function saveError(string $message): void
    {
        $connection = $this->resource->getConnection();
        $connection->insert($this->resource->getTableName(self::TABLE), [
            'passed' => 0,
            'applicable' => 0,
            'results' => null,
            'error' => mb_substr($message, 0, 1024),
        ]);
    }

    /**
     * Latest.
     *
     * @return array{scan_id:int,created_at:string,passed:int,applicable:int,results:?list<array>,error:?string}|null
     */
    public function latest(): ?array
    {
        $connection = $this->resource->getConnection();
        $select = $connection->select()
            ->from($this->resource->getTableName(self::TABLE))
            ->order('scan_id DESC')
            ->limit(1);
        $row = $connection->fetchRow($select);
        if ($row === false || $row === null) {
            return null;
        }

        $row['results'] = $row['results'] !== null ? json_decode((string)$row['results'], true) : null;

        return $row;
    }

    /**
     * The latest $limit successful scans, oldest first — the score-history series.
     *
     * Rows carry decoded results so regressions can be diffed.
     *
     * @param int $limit
     * @return list<array{scan_id:int,created_at:string,passed:int,applicable:int,results:?list<array>}>
     */
    public function history(int $limit = 90): array
    {
        $connection = $this->resource->getConnection();
        $select = $connection->select()
            ->from($this->resource->getTableName(self::TABLE))
            ->where('error IS NULL')
            ->order('scan_id DESC')
            ->limit($limit);

        $rows = array_reverse($connection->fetchAll($select));
        foreach ($rows as &$row) {
            $row['results'] = $row['results'] !== null ? json_decode((string)$row['results'], true) : null;
        }

        return $rows;
    }

    /**
     * Keep the newest KEEP_SCANS rows; drop the rest.
     */
    public function prune(): void
    {
        $connection = $this->resource->getConnection();
        $table = $this->resource->getTableName(self::TABLE);
        $threshold = $connection->fetchOne(
            $connection->select()
                ->from($table, 'scan_id')
                ->order('scan_id DESC')
                ->limit(1, self::KEEP_SCANS - 1)
        );
        if ($threshold) {
            $connection->delete($table, ['scan_id < ?' => (int)$threshold]);
        }
    }
}
