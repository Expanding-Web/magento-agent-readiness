<?php

declare(strict_types=1);

namespace ExpandingWeb\AgentReadiness\Model;

use ExpandingWeb\AgentReadiness\Model\Scanner\DomainBlocked;
use ExpandingWeb\AgentReadiness\Model\Scanner\DomainUnreachable;
use ExpandingWeb\AgentReadiness\Model\Scanner\SampleProductUrl;
use ExpandingWeb\AgentReadiness\Model\Scanner\ScanHttpFactory;
use ExpandingWeb\AgentReadiness\Model\Scanner\ScannerFactory;

/**
 * Runs one readiness self-scan — the eight ported public checks against the
 * store's own base URL — and persists the outcome.
 */
class ScanRunner
{
    /**
     * Constructor.
     *
     * @param Config $config
     * @param ScanRepository $scans
     * @param ScanHttpFactory $httpFactory
     * @param ScannerFactory $scannerFactory
     * @param SampleProductUrl $sampleProduct
     */
    public function __construct(
        private readonly Config $config,
        private readonly ScanRepository $scans,
        private readonly ScanHttpFactory $httpFactory,
        private readonly ScannerFactory $scannerFactory,
        private readonly SampleProductUrl $sampleProduct
    ) {
    }

    /**
     * Run.
     *
     * @return array{passed:int,applicable:int}|array{error:string}
     */
    public function run(): array
    {
        $http = $this->httpFactory->create(['verifySsl' => $this->config->verifySsl()]);
        $scanner = $this->scannerFactory->create(['http' => $http]);
        $base = $this->config->scanBaseUrl();

        try {
            $scan = $scanner->run($base, $this->sampleProduct->find());
        } catch (DomainBlocked | DomainUnreachable $e) {
            $this->scans->saveError($e->getMessage());

            return ['error' => $e->getMessage()];
        }

        $this->scans->saveResult($scan);

        return ['passed' => $scan['passed'], 'applicable' => $scan['applicable']];
    }
}
