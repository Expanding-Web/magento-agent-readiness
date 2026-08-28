<?php

declare(strict_types=1);

namespace ExpandingWeb\AgentReadiness\Test\Unit\Tracking;

use Magento\Framework\DB\Select;

/**
 * Records the where() calls HitLogger::scope() makes, so the scoping rules can
 * be asserted without a database.
 */
class HitLoggerScopeSelect extends Select
{
    /** @var list<array{0: string, 1: mixed}> Recorded where() calls. */
    public array $calls = [];

    /**
     * Constructor: deliberately does not call the parent, which needs an adapter.
     */
    public function __construct()
    {
    }

    /**
     * Record the condition instead of building SQL.
     *
     * @param string $cond Condition with a placeholder.
     * @param mixed $value Bound value.
     * @param mixed $type Ignored.
     * @return $this
     */
    public function where($cond, $value = null, $type = null)
    {
        $this->calls[] = [$cond, $value];

        return $this;
    }
}
