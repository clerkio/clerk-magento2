<?php

namespace Clerk\Clerk\Plugin\CatalogInventory;

use Clerk\Clerk\Model\DeferredProductSync;
use Clerk\Clerk\Model\StockChangeTracker;

/**
 * Sync a product when only its stock is saved: integrations such as StoreFeeder call
 * PUT /V1/products/{sku}/stockItems/{id} (also its async bulk version), which never saves the product, so the
 * product save observer never runs.
 *
 * A plugin on the repository rather than the stock item save events: with Multi-Source Inventory, Magento wraps the
 * stock item save in its own transaction and commits it directly on the connection, so
 * cataloginventory_stock_item_save_commit_after never fires. When the repository's save returns, that is committed.
 */
class StockItemRepositorySyncPlugin
{
    /**
     * @var StockChangeTracker
     */
    protected $stockChangeTracker;

    /**
     * @var DeferredProductSync
     */
    protected $deferredProductSync;

    public function __construct(
        StockChangeTracker $stockChangeTracker,
        DeferredProductSync $deferredProductSync
    ) {
        $this->stockChangeTracker = $stockChangeTracker;
        $this->deferredProductSync = $deferredProductSync;
    }

    /**
     * @param object $subject
     * @param object $stockItem
     * @return null
     * @SuppressWarnings(PHPMD.UnusedFormalParameter)
     */
    public function beforeSave($subject, $stockItem)
    {
        if ($stockItem && $stockItem->getProductId()) {
            $this->stockChangeTracker->remember($stockItem);
        }

        // Arguments unchanged.
        return null;
    }

    /**
     * @param object $subject
     * @param object $result the saved stock item
     * @param object $stockItem
     * @return object
     * @SuppressWarnings(PHPMD.UnusedFormalParameter)
     */
    public function afterSave($subject, $result, $stockItem)
    {
        if (!$stockItem || !$stockItem->getProductId()) {
            return $result;
        }

        // A full-catalogue resend saves every stock item; only real changes are worth a request to Clerk.
        if ($this->stockChangeTracker->hasChanged($stockItem)) {
            // Stock is global, so every store the product is in (store 0); deferred so the integration's call stays fast.
            $this->deferredProductSync->add([(int)$stockItem->getProductId()], 0);
        }

        return $result;
    }
}
