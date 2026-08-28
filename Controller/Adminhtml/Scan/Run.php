<?php

declare(strict_types=1);

namespace ExpandingWeb\AgentReadiness\Controller\Adminhtml\Scan;

use ExpandingWeb\AgentReadiness\Model\ScanRunner;
use Magento\Backend\App\Action;
use Magento\Backend\App\Action\Context;
use Magento\Framework\App\Action\HttpPostActionInterface;
use Magento\Framework\Controller\Result\Redirect;

/**
 * "Run scan now" — synchronous by design: the scan's own wall-clock budget
 * is 60 seconds (Scanner::BUDGET_SECONDS), which an admin POST can afford as
 * long as PHP-FPM's request timeout clears it — the user guide says so where
 * the merchant tunes timeouts.
 */
class Run extends Action implements HttpPostActionInterface
{
    public const ADMIN_RESOURCE = 'ExpandingWeb_AgentReadiness::scan';

    /**
     * Constructor.
     *
     * @param Context $context
     * @param ScanRunner $runner
     */
    public function __construct(
        Context $context,
        private readonly ScanRunner $runner
    ) {
        parent::__construct($context);
    }

    /**
     * Execute.
     *
     * @return Redirect
     */
    public function execute(): Redirect
    {
        try {
            $outcome = $this->runner->run();
            if (isset($outcome['error'])) {
                $this->messageManager->addWarningMessage(
                    (string)__('Scan could not run: %1', $outcome['error'])
                );
            } else {
                $this->messageManager->addSuccessMessage(
                    (string)__('Scan complete: %1 of %2 checks passed.', $outcome['passed'], $outcome['applicable'])
                );
            }
        } catch (\Throwable $e) {
            $this->messageManager->addErrorMessage((string)__('Scan failed: %1', $e->getMessage()));
        }

        return $this->resultRedirectFactory->create()->setPath('expw_readiness/dashboard/index');
    }
}
