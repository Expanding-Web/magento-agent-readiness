<?php

declare(strict_types=1);

namespace ExpandingWeb\AgentReadiness\Model;

use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Framework\UrlInterface;
use Magento\Store\Model\StoreManagerInterface;

/**
 * All module configuration in one place.
 */
class Config
{
    /** The one version string: composer.json and the scanner User-Agent both quote it. */
    public const VERSION = '1.0.1';

    /**
     * Where the paid companion of this module lives: its Adobe Commerce
     * Marketplace listing. Marketplace rules forbid directing users to buy
     * anywhere but the Marketplace, so the link points there and nowhere else.
     * A static link — no UTM parameters, no campaign identifiers, no store
     * host, no scan results — so the admin panel carries nothing about the
     * merchant anywhere.
     */
    public const SUITE_URL = 'https://commercemarketplace.adobe.com/expandingwebcom-module-agentic-suite.html';

    /**
     * Constructor.
     *
     * @param ScopeConfigInterface $scopeConfig
     * @param StoreManagerInterface $storeManager
     */
    public function __construct(
        private readonly ScopeConfigInterface $scopeConfig,
        private readonly StoreManagerInterface $storeManager
    ) {
    }

    /**
     * Is agent-traffic counting enabled.
     *
     * @return bool
     */
    public function isTrackingEnabled(): bool
    {
        return $this->scopeConfig->isSetFlag('expw_readiness/general/tracking_enabled');
    }

    /**
     * How many days of daily aggregates to keep.
     *
     * @return int
     */
    public function retentionDays(): int
    {
        $days = (int)$this->scopeConfig->getValue('expw_readiness/general/retention_days');

        return $days > 0 ? $days : 400;
    }

    /**
     * Is the daily cron scan enabled.
     *
     * @return bool
     */
    public function isCronScanEnabled(): bool
    {
        return $this->scopeConfig->isSetFlag('expw_readiness/scanner/cron_enabled');
    }

    /**
     * Verify the store's TLS certificate during the self-scan.
     *
     * @return bool
     */
    public function verifySsl(): bool
    {
        return $this->scopeConfig->isSetFlag('expw_readiness/scanner/verify_ssl');
    }

    /**
     * The URL the self-scan targets: the default store view's frontend base URL.
     *
     * @return string
     */
    public function scanBaseUrl(): string
    {
        return $this->storeManager->getDefaultStoreView()
            ->getBaseUrl(UrlInterface::URL_TYPE_WEB);
    }
}
