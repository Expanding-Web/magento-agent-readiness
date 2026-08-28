<?php

declare(strict_types=1);

namespace ExpandingWeb\AgentReadiness\Model\Scanner;

/**
 * The store's edge refused the scanner's user agent — the checks cannot run,
 * and that refusal is itself the finding (WAF/bot-management blocking AI
 * agents is the most common real-world cause of AI invisibility).
 */
class DomainBlocked extends \RuntimeException
{
}
