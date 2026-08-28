<?php

declare(strict_types=1);

namespace ExpandingWeb\AgentReadiness\Model\Scanner;

use Magento\Catalog\Model\Product\Attribute\Source\Status;
use Magento\Catalog\Model\Product\Visibility;
use Magento\Catalog\Model\ResourceModel\Product\CollectionFactory;
use Magento\Store\Model\StoreManagerInterface;

/**
 * Names one visible, enabled product's URL for FEED-01 and SCHEMA-01 to
 * sample — or null when the catalog has none.
 *
 * The public scanner has to guess a product URL from the sitemap and the
 * homepage links, where a category page ending in .html is indistinguishable
 * from a product page. Inside the store we know the catalog, so we pass the
 * truth instead of letting the heuristic speak for the merchant.
 */
class SampleProductUrl
{
    /**
     * Constructor.
     *
     * @param CollectionFactory $collectionFactory
     * @param StoreManagerInterface $storeManager
     */
    public function __construct(
        private readonly CollectionFactory $collectionFactory,
        private readonly StoreManagerInterface $storeManager
    ) {
    }

    /**
     * Find.
     *
     * @return ?string
     */
    public function find(): ?string
    {
        $collection = $this->collectionFactory->create()
            ->setStore($this->storeManager->getDefaultStoreView())
            ->addAttributeToFilter('status', Status::STATUS_ENABLED)
            ->setVisibility([Visibility::VISIBILITY_IN_CATALOG, Visibility::VISIBILITY_BOTH])
            ->addUrlRewrite()
            ->setPageSize(1);

        $product = $collection->getFirstItem();

        return $product->getId() ? $product->getProductUrl() : null;
    }
}
