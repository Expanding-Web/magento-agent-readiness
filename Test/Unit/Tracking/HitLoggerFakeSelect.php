<?php

declare(strict_types=1);

namespace ExpandingWeb\AgentReadiness\Test\Unit\Tracking;

use Magento\Framework\DB\Select;

/**
 * Records the query HitLogger builds. Extends the real Select so it satisfies
 * type hints, without calling the parent constructor, which needs an adapter.
 */
class HitLoggerFakeSelect extends Select
{
    /**
     * Constructor: deliberately skips the parent, which requires a DB adapter.
     */
    public function __construct()
    {
    }

    /** @var list<array{0:string,1:string}> */
    public array $wheres = [];

    /**
     * Ignore the table and columns; only the filters matter here.
     *
     * @param string|array $name Table.
     * @param array|string $cols Columns.
     * @param string|null $schema Schema.
     * @return $this
     */
    public function from($name, $cols = '*', $schema = null)
    {
        return $this;
    }

    /**
     * Record the filter.
     *
     * @param string $cond Condition.
     * @param mixed $value Bound value.
     * @param mixed $type Ignored.
     * @return $this
     */
    public function where($cond, $value = null, $type = null)
    {
        $this->wheres[] = [$cond, $value];
        return $this;
    }

    /**
     * Grouping does not affect what these tests assert.
     *
     * @param array|string $spec Group spec.
     * @return $this
     */
    public function group($spec)
    {
        return $this;
    }

    /**
     * Ordering does not affect what these tests assert.
     *
     * @param array|string $spec Order spec.
     * @return $this
     */
    public function order($spec)
    {
        return $this;
    }
}
