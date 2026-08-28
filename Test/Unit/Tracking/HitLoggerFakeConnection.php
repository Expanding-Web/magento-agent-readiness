<?php

declare(strict_types=1);

namespace ExpandingWeb\AgentReadiness\Test\Unit\Tracking;

class HitLoggerFakeConnection
{
    /** @var ?HitLoggerFakeSelect Test double state for lastSelect. */
    public ?HitLoggerFakeSelect $lastSelect = null;

    /** @param list<array<string, mixed>> $rows */
    public function __construct(private readonly array $rows)
    {
    }

    public function select(): HitLoggerFakeSelect
    {
        return $this->lastSelect = new HitLoggerFakeSelect();
    }

    /** @return list<array<string, mixed>> */
    public function fetchAll(HitLoggerFakeSelect $select): array
    {
        return $this->rows;
    }
}
