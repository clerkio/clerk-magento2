<?php

namespace Clerk\Clerk\Observer;

use Clerk\Clerk\Model\StockChangeTracker;
use Magento\Framework\Event\Observer;
use Magento\Framework\Event\ObserverInterface;

/**
 * Note the stored stock before a stock item is saved; StockItemSaveCommitAfterObserver compares against it.
 */
class StockItemSaveBeforeObserver implements ObserverInterface
{
    /**
     * @var StockChangeTracker
     */
    protected $stockChangeTracker;

    public function __construct(
        StockChangeTracker $stockChangeTracker
    ) {
        $this->stockChangeTracker = $stockChangeTracker;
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

        $this->stockChangeTracker->remember($item);
    }
}
