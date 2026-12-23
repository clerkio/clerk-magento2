<?php

namespace Clerk\Clerk\Model;

use Psr\Log\LoggerInterface;

/**
 * Remembers a stock item's stored quantity before it is saved, so the save can be compared once committed.
 *
 * Stock items loaded through the stock registry carry no original data, so the row is read before the save.
 */
class StockChangeTracker
{
    /**
     * @var LegacyStockSnapshot
     */
    protected $legacyStockSnapshot;

    /**
     * @var LoggerInterface
     */
    protected $logger;

    /**
     * Stored row per stock item object being saved; null when there was none or it could not be read.
     *
     * @var array
     */
    protected $before = [];

    public function __construct(
        LegacyStockSnapshot $legacyStockSnapshot,
        LoggerInterface $logger
    ) {
        $this->legacyStockSnapshot = $legacyStockSnapshot;
        $this->logger = $logger;
    }

    /**
     * @param object $item stock item about to be saved
     * @return void
     */
    public function remember($item)
    {
        $row = null;
        if ($item->getItemId()) {
            try {
                $row = $this->legacyStockSnapshot->getItem($item->getItemId());
            } catch (\Throwable $e) {
                // This runs inside the merchant's stock save, so it must never throw.
                $this->logger->error('Clerk could not read stock before a stock save: ' . $e->getMessage());
            }
        }
        $this->before[spl_object_id($item)] = $row;
    }

    /**
     * Whether the saved quantity or in-stock flag differs from what was stored. Unknown counts as changed.
     *
     * @param object $item stock item that was saved
     * @return bool
     */
    public function hasChanged($item)
    {
        $key = spl_object_id($item);
        $row = $this->before[$key] ?? null;
        unset($this->before[$key]);

        $values = [];
        foreach (LegacyStockSnapshot::ITEM_FIELDS as $field) {
            // Raw data: getManageStock() resolves the config default and would hide a change of the flag itself.
            $values[$field] = $item->getData($field);
        }
        return !LegacyStockSnapshot::isSame($row, $values);
    }
}
