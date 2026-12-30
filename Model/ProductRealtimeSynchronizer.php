<?php

namespace Clerk\Clerk\Model;

use Clerk\Clerk\Model\Adapter\Product as ProductAdapter;
use Magento\Catalog\Api\Data\ProductInterface;
use Magento\Catalog\Api\ProductRepositoryInterface;
use Magento\Catalog\Model\Product as ProductModel;
use Magento\Catalog\Model\Product\Attribute\Source\Status;
use Magento\CatalogInventory\Api\StockRegistryInterface;
use Magento\CatalogInventory\Model\StockRegistryStorage;
use Magento\ConfigurableProduct\Model\ResourceModel\Product\Type\Configurable as ProductModelConfigurable;
use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Framework\Exception\NoSuchEntityException;
use Magento\GroupedProduct\Model\Product\Type\Grouped as ProductModelGrouped;
use Magento\Store\Model\App\Emulation;
use Magento\Store\Model\ScopeInterface;
use Magento\Store\Model\StoreManagerInterface;

class ProductRealtimeSynchronizer
{
    /**
     * Most products sent to Clerk in one product/add request.
     */
    const BATCH_SIZE = 50;

    /**
     * Product data waiting to be sent, keyed by store ID.
     *
     * @var array
     */
    protected $batch = [];

    /**
     * @var ProductModelGrouped
     */
    protected $_productModelGrouped;

    /**
     * @var ProductModelConfigurable
     */
    protected $_productModelConfigurable;

    /**
     * @var ScopeConfigInterface
     */
    protected $scopeConfig;

    /**
     * @var Emulation
     */
    protected $emulation;

    /**
     * @var StoreManagerInterface
     */
    protected $storeManager;

    /**
     * @var Api
     */
    protected $api;

    /**
     * @var ProductAdapter
     */
    protected $productAdapter;

    /**
     * @var ProductRepositoryInterface
     */
    protected $productRepository;

    /**
     * @var StockRegistryStorage
     */
    protected $stockRegistryStorage;

    /**
     * @var StockRegistryInterface
     */
    protected $stockRegistry;

    /**
     * Products already sent in the current sync, keyed by store and product ID.
     *
     * @var array
     */
    protected $pushed = [];

    public function __construct(
        ScopeConfigInterface $scopeConfig,
        Emulation $emulation,
        StoreManagerInterface $storeManager,
        Api $api,
        ProductAdapter $productAdapter,
        ProductModelConfigurable $productModelConfigurable,
        ProductModelGrouped $productModelGrouped,
        ProductRepositoryInterface $productRepository,
        StockRegistryStorage $stockRegistryStorage,
        StockRegistryInterface $stockRegistry
    ) {
        $this->scopeConfig = $scopeConfig;
        $this->emulation = $emulation;
        $this->storeManager = $storeManager;
        $this->api = $api;
        $this->productAdapter = $productAdapter;
        $this->_productModelConfigurable = $productModelConfigurable;
        $this->_productModelGrouped = $productModelGrouped;
        $this->productRepository = $productRepository;
        $this->stockRegistryStorage = $stockRegistryStorage;
        $this->stockRegistry = $stockRegistry;
    }

    /**
     * Sync a product to Clerk. Store ID 0 updates every store the product is assigned to.
     *
     * @param ProductModel|ProductInterface $product
     * @param int|string $storeId
     * @return void
     */
    public function syncProduct($product, $storeId = 0)
    {
        if (!$product || !$product->getId()) {
            return;
        }
        $this->pushed = [];

        try {
            if ($storeId == 0) {
                $this->syncInAllStores($product);
                return;
            }

            if ($this->isRealtimeEnabled($storeId)) {
                try {
                    $this->syncProductForStore($this->loadProduct($product->getId(), $storeId), $storeId);
                } catch (NoSuchEntityException $e) {
                }
            }
        } finally {
            $this->sendBatches();
        }
    }

    /**
     * Sync products by ID. Store ID 0 (a stock change) updates every store each product is assigned to.
     *
     * @param int[] $productIds
     * @param int|string $storeId
     * @return void
     */
    public function syncProductIds(array $productIds, $storeId)
    {
        $productIds = array_unique(array_filter($productIds));
        $this->pushed = [];
        if ($storeId != 0 && !$this->isRealtimeEnabled($storeId)) {
            return;
        }

        // One product or store that fails must not cost the others their update; the first error is rethrown at
        // the end so the caller still logs it.
        $error = null;
        foreach ($productIds as $productId) {
            try {
                if ($storeId == 0) {
                    // Only read for its store assignments; each store loads its own fresh copy.
                    $this->syncInAllStores($this->productRepository->getById($productId));
                    continue;
                }
                $this->syncProductForStore($this->loadProduct($productId, $storeId), $storeId);
            } catch (NoSuchEntityException $e) {
            } catch (\Throwable $e) {
                $error = $error ?: $e;
            }
        }

        try {
            $this->sendBatches();
        } catch (\Throwable $e) {
            $error = $error ?: $e;
        }
        if ($error) {
            throw $error;
        }
    }

    /**
     * @param ProductModel|ProductInterface $product
     * @return void
     * @throws \Throwable the first store's error, after every other store was synced
     */
    protected function syncInAllStores($product)
    {
        $error = null;
        foreach ($product->getStoreIds() as $productStoreId) {
            try {
                if (!$this->storeManager->getStore($productStoreId)->isActive()) {
                    continue;
                }
                // Checked before loading: a store view with Real-Time Updates off should cost nothing.
                if (!$this->isRealtimeEnabled($productStoreId)) {
                    continue;
                }
                $this->syncProductForStore($this->loadProduct($product->getId(), $productStoreId), $productStoreId);
            } catch (NoSuchEntityException $e) {
            } catch (\Throwable $e) {
                $error = $error ?: $e;
            }
        }
        if ($error) {
            throw $error;
        }
    }

    /**
     * @param int|string $storeId
     * @return bool
     */
    protected function isRealtimeEnabled($storeId)
    {
        return (bool)$this->scopeConfig->getValue(
            Config::XML_PATH_PRODUCT_SYNCHRONIZATION_REAL_TIME_ENABLED,
            ScopeInterface::SCOPE_STORE,
            $storeId
        );
    }

    /**
     * Send every product collected for a store, in requests of at most BATCH_SIZE products.
     *
     * @param int|string $storeId
     * @return void
     */
    protected function sendBatch($storeId)
    {
        $products = $this->batch[$storeId] ?? [];
        unset($this->batch[$storeId]);
        if ($products) {
            $this->api->addProducts($products, $storeId);
        }
    }

    /**
     * Send every store's batch, also when an earlier store's request failed.
     *
     * @return void
     * @throws \Throwable the first store's error, after every other store was sent
     */
    protected function sendBatches()
    {
        $error = null;
        foreach (array_keys($this->batch) as $storeId) {
            try {
                $this->sendBatch($storeId);
            } catch (\Throwable $e) {
                $error = $error ?: $e;
            }
        }
        if ($error) {
            throw $error;
        }
    }

    /**
     * @param ProductModel|ProductInterface $product
     * @param int|string $storeId
     * @return void
     */
    protected function syncProductForStore($product, $storeId)
    {
        $this->emulation->startEnvironmentEmulation($storeId);
        try {
            if (!$this->isRealtimeEnabled($storeId)) {
                return;
            }

            if (!$product->getId()) {
                return;
            }

            // Parents first: a hidden, disabled or sold-out child still changes its parent's price and stock.
            foreach ($this->getParentIds($product) as $parentId) {
                try {
                    $this->pushProduct($this->loadProduct($parentId, $storeId), $storeId);
                } catch (NoSuchEntityException $e) {
                }
            }

            $this->pushProduct($product, $storeId);
        } finally {
            $this->emulation->stopEnvironmentEmulation();
        }
    }

    /**
     * Add the product to Clerk, or remove it when it should no longer be in the feed.
     *
     * @param ProductModel|ProductInterface $product
     * @param int|string $storeId
     * @return void
     */
    protected function pushProduct($product, $storeId)
    {
        // An order holds both the configurable and its child, and the child pushes its parent too.
        $key = $storeId . ':' . $product->getId();
        if (isset($this->pushed[$key])) {
            return;
        }
        $this->pushed[$key] = true;

        if ($product->getStatus() == Status::STATUS_DISABLED) {
            $this->api->removeProduct($product->getId(), $storeId);
            return;
        }

        $visibility = $this->scopeConfig->getValue(
            Config::XML_PATH_PRODUCT_SYNCHRONIZATION_VISIBILITY,
            ScopeInterface::SCOPE_STORE,
            $storeId
        );
        if ('any' != $visibility && $product->getVisibility() != $visibility) {
            return;
        }

        if ($this->scopeConfig->getValue(
            Config::XML_PATH_PRODUCT_SYNCHRONIZATION_SALABLE_ONLY,
            ScopeInterface::SCOPE_STORE,
            $storeId
        )) {
            if (!$this->isSalable($product)) {
                // The feed leaves unsalable products out, so a sold-out product must leave Clerk too.
                $this->api->removeProduct($product->getId(), $storeId);
                return;
            }
        }

        // Built now, inside the store's emulation; sent in batches so a bulk stock update is a few requests, not hundreds.
        $info = $this->productAdapter->getInfoForItem($product, 'store', $storeId);
        if (!is_array($info) || !isset($info['id'])) {
            // The adapter logged why; sending it would make Clerk reject the whole batch.
            return;
        }
        $this->batch[$storeId][] = $info;
        if (count($this->batch[$storeId]) >= self::BATCH_SIZE) {
            $this->sendBatch($storeId);
        }
    }

    /**
     * Load the product as it is now, not as it was earlier in this request.
     *
     * Both the product and its stock status are cached per request, so after an order or save they are stale.
     *
     * @param int|string $productId
     * @param int|string $storeId
     * @return ProductModel|ProductInterface
     * @throws NoSuchEntityException
     */
    protected function loadProduct($productId, $storeId)
    {
        $this->stockRegistryStorage->removeStockItem($productId);
        $this->stockRegistryStorage->removeStockStatus($productId);
        return $this->productRepository->getById($productId, false, $storeId, true);
    }

    /**
     * Salability from live stock items: with "Update by Schedule" the stock index lags until cron runs.
     *
     * @param ProductModel|ProductInterface $product
     * @return bool
     */
    protected function isSalable($product)
    {
        if ($product->getTypeId() === 'configurable') {
            $childIds = [];
            foreach ($this->_productModelConfigurable->getChildrenIds($product->getId()) as $group) {
                $childIds = array_merge($childIds, array_values($group));
            }
            if ($childIds) {
                // Salable while any child is; a child without managed stock counts as in stock.
                foreach ($childIds as $childId) {
                    if ($this->getLiveStockStatus($childId) !== false) {
                        return true;
                    }
                }
                return false;
            }
        } elseif (!$product->getTypeInstance()->isComposite($product)) {
            $inStock = $this->getLiveStockStatus($product->getId());
            if ($inStock !== null) {
                return $inStock;
            }
        }
        return (bool)$product->isSalable();
    }

    /**
     * @param int|string $productId
     * @return bool|null null when the product does not manage stock
     */
    protected function getLiveStockStatus($productId)
    {
        $this->stockRegistryStorage->removeStockItem($productId);
        $stockItem = $this->stockRegistry->getStockItem($productId);
        if ($stockItem && $stockItem->getItemId() && $stockItem->getManageStock()) {
            return (bool)$stockItem->getIsInStock();
        }
        return null;
    }

    /**
     * @param ProductModel|ProductInterface $product
     * @return int[]
     */
    protected function getParentIds($product)
    {
        return array_unique(array_merge(
            $this->_productModelConfigurable->getParentIdsByChild($product->getId()),
            $this->_productModelGrouped->getParentIdsByChild($product->getId())
        ));
    }
}
