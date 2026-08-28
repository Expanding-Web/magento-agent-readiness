<?php

declare(strict_types=1);

namespace ExpandingWeb\AgentReadiness\Model\Scanner;

/**
 * Nothing at the base URL answered at all — a scan-level failure with
 * direction, not six identical check failures.
 */
class DomainUnreachable extends \RuntimeException
{
}
