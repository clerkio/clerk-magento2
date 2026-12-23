<?php

namespace Clerk\Clerk\Model;

use Magento\Framework\App\ResourceConnection;

/**
 * Reads the default stock row (cataloginventory_stock_item, website 0) that Clerk's product feed reads stock from.
 *
 * Used to tell a real stock change from a save that resends the same quantity.
 */
class LegacyStockSnapshot
{
    /**
     * @var ResourceConnection
     */
    protected $resourceConnection;

    public function __construct(
        ResourceConnection $resourceConnection
    ) {
        $this->resourceConnection = $resourceConnection;
    }

    /**
     * Product ID, quantity and in-stock flag per SKU. Products without a stock row get null qty and is_in_stock;
     * unknown SKUs are left out.
     *
     * @param string[] $skus
     * @return array<string, array{product_id: int, qty: mixed, is_in_stock: mixed}>
     */
    public function get(array $skus)
    {
        $skus = array_values(array_unique(array_filter(array_map('strval', $skus), 'strlen')));
        if (!$skus) {
            return [];
        }

        $connection = $this->resourceConnection->getConnection();
        $select = $connection->select()
            ->from(['e' => $this->resourceConnection->getTableName('catalog_product_entity')], ['sku', 'entity_id'])
            ->joinLeft(
                ['s' => $this->resourceConnection->getTableName('cataloginventory_stock_item')],
                's.product_id = e.entity_id AND s.website_id = 0',
                ['qty', 'is_in_stock']
            )
            ->where('e.sku IN (?)', $skus);

        $rows = [];
        foreach ($connection->fetchAll($select) as $row) {
            $rows[(string)$row['sku']] = [
                'product_id' => (int)$row['entity_id'],
                'qty' => $row['qty'],
                'is_in_stock' => $row['is_in_stock'],
            ];
        }
        return $rows;
    }

    /**
     * Quantity and in-stock flag of one stock row, or null when it does not exist.
     *
     * @param int|string $itemId
     * @return array{qty: mixed, is_in_stock: mixed}|null
     */
    public function getItem($itemId)
    {
        $connection = $this->resourceConnection->getConnection();
        $row = $connection->fetchRow(
            $connection->select()
                ->from($this->resourceConnection->getTableName('cataloginventory_stock_item'), ['qty', 'is_in_stock'])
                ->where('item_id = ?', (int)$itemId)
        );
        return $row ?: null;
    }

    /**
     * Whether a stored row already holds this quantity and in-stock flag. A missing row or value is never the same.
     *
     * @param array|null $row
     * @param mixed $qty
     * @param mixed $isInStock
     * @return bool
     */
    public static function isSame($row, $qty, $isInStock)
    {
        if (!$row || $row['qty'] === null || $row['is_in_stock'] === null) {
            return false;
        }
        return (float)$row['qty'] === (float)$qty && (bool)(int)$row['is_in_stock'] === (bool)(int)$isInStock;
    }
}
