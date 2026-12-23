<?php

namespace Clerk\Clerk\Plugin\Inventory;

use Clerk\Clerk\Model\DeferredProductSync;
use Clerk\Clerk\Model\LegacyStockSnapshot;
use Psr\Log\LoggerInterface;

/**
 * Sync products whose stock changed through Multi-Source Inventory (POST /V1/inventory/source-items, the admin
 * Sources grid, unassigning a source).
 *
 * MSI copies the default source into the legacy stock row with plain SQL, so no stock item or product save event
 * fires. Registered on SourceItemsSaveInterface and SourceItemsDeleteInterface with a high sortOrder, so
 * afterExecute runs after MSI's own legacy-stock plugins and reads the quantity Clerk's feed will send.
 *
 * Subjects are untyped on purpose: shops without MSI never load this class.
 */
class SourceItemsSyncPlugin
{
    /**
     * @var LegacyStockSnapshot
     */
    protected $legacyStockSnapshot;

    /**
     * @var DeferredProductSync
     */
    protected $deferredProductSync;

    /**
     * @var LoggerInterface
     */
    protected $logger;

    /**
     * Stored rows from before each running save, keyed by its SKU list (a stack, as saves can nest).
     *
     * @var array
     */
    protected $before = [];

    public function __construct(
        LegacyStockSnapshot $legacyStockSnapshot,
        DeferredProductSync $deferredProductSync,
        LoggerInterface $logger
    ) {
        $this->legacyStockSnapshot = $legacyStockSnapshot;
        $this->deferredProductSync = $deferredProductSync;
        $this->logger = $logger;
    }

    /**
     * @param object $subject
     * @param array $sourceItems
     * @return null
     * @SuppressWarnings(PHPMD.UnusedFormalParameter)
     */
    public function beforeExecute($subject, array $sourceItems)
    {
        $skus = $this->getSkus($sourceItems);
        $rows = null;
        try {
            $rows = $this->legacyStockSnapshot->get($skus);
        } catch (\Throwable $e) {
            // This runs inside the merchant's stock save, so it must never throw.
            $this->logger->error('Clerk could not read stock before a stock save: ' . $e->getMessage());
        }
        $this->before[$this->key($skus)][] = $rows;

        // Arguments unchanged.
        return null;
    }

    /**
     * @param object $subject
     * @param mixed $result
     * @param array $sourceItems
     * @return mixed
     * @SuppressWarnings(PHPMD.UnusedFormalParameter)
     */
    public function afterExecute($subject, $result, array $sourceItems)
    {
        $skus = $this->getSkus($sourceItems);
        $key = $this->key($skus);
        $before = isset($this->before[$key]) ? array_pop($this->before[$key]) : null;
        if (empty($this->before[$key])) {
            unset($this->before[$key]);
        }

        try {
            $productIds = [];
            foreach ($this->legacyStockSnapshot->get($skus) as $sku => $row) {
                $previous = is_array($before) ? ($before[$sku] ?? null) : null;
                if (!LegacyStockSnapshot::isSame($previous, ['qty' => $row['qty'], 'is_in_stock' => $row['is_in_stock']])) {
                    $productIds[] = (int)$row['product_id'];
                }
            }
            if ($productIds) {
                // Stock is global, so every store the product is in (store 0).
                $this->deferredProductSync->add($productIds, 0);
            }
        } catch (\Throwable $e) {
            $this->logger->error('Clerk could not queue a stock change: ' . $e->getMessage());
        }

        return $result;
    }

    /**
     * @param array $sourceItems
     * @return string[]
     */
    protected function getSkus(array $sourceItems)
    {
        $skus = [];
        foreach ($sourceItems as $sourceItem) {
            if (is_object($sourceItem) && method_exists($sourceItem, 'getSku') && (string)$sourceItem->getSku() !== '') {
                $skus[] = (string)$sourceItem->getSku();
            }
        }
        return array_values(array_unique($skus));
    }

    /**
     * @param string[] $skus
     * @return string
     */
    protected function key(array $skus)
    {
        return implode("\n", $skus);
    }
}
