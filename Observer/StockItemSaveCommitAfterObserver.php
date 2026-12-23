<?php

namespace Clerk\Clerk\Observer;

use Clerk\Clerk\Model\DeferredProductSync;
use Clerk\Clerk\Model\StockChangeTracker;
use Magento\Framework\Event\Observer;
use Magento\Framework\Event\ObserverInterface;

/**
 * Sync a product when only its stock is saved: integrations (StoreFeeder, ERPs) and the
 * /V1/products/{sku}/stockItems API never save the product itself, so the product save observer never runs.
 *
 * Listens after commit, so Clerk is never called inside the stock save's transaction or for a rolled-back save.
 */
class StockItemSaveCommitAfterObserver implements ObserverInterface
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
     * @param Observer $observer
     * @return void
     */
    public function execute(Observer $observer)
    {
        $item = $observer->getEvent()->getItem();
        if (!$item || !$item->getProductId()) {
            return;
        }

        // A full-catalogue resend saves every stock item; only real changes are worth a request to Clerk.
        if (!$this->stockChangeTracker->hasChanged($item)) {
            return;
        }

        // Stock is global, so every store the product is in (store 0); deferred so the integration's call stays fast.
        $this->deferredProductSync->add([(int)$item->getProductId()], 0);
    }
}
