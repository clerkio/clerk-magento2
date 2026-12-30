<?php

namespace Clerk\Clerk\Test\Unit\Model;

use Clerk\Clerk\Model\Api;
use Clerk\Clerk\Model\Config;
use Clerk\Clerk\Model\ProductRealtimeSynchronizer;
use Clerk\Clerk\Test\Unit\AfterResponseSent;
use Magento\Catalog\Model\Product\Attribute\Source\Status;
use PHPUnit\Framework\TestCase;
use ReflectionClass;

class ProductRealtimeSynchronizerTest extends TestCase
{
    private const NOT_VISIBLE = 1;
    private const VISIBLE_BOTH = 4;

    public function testLastUnitSoldIsRemovedEvenWhenTheStockIndexIsStale(): void
    {
        // "Update by Schedule": the index still says salable, the stock item says out of stock.
        [$sync, $api] = $this->synchronizer([10 => $this->product(10, true)], [10 => false]);

        $sync->syncProductIds([10], 1);

        $this->assertSame([['remove', 10]], $api->calls);
    }

    public function testRestockedProductIsAddedEvenWhenTheStockIndexIsStale(): void
    {
        [$sync, $api] = $this->synchronizer([10 => $this->product(10, false)], [10 => true]);

        $sync->syncProduct($this->product(10, false), 1);

        $this->assertSame([['add', 10]], $api->calls);
    }

    public function testProductWithoutManagedStockFallsBackToSalability(): void
    {
        [$sync, $api] = $this->synchronizer([10 => $this->product(10, false)]);

        $sync->syncProductIds([10], 1);

        $this->assertSame([['remove', 10]], $api->calls);
    }

    public function testStockCacheIsClearedBeforeEveryLoad(): void
    {
        [$sync, , , $log] = $this->synchronizer([10 => $this->product(10, true)], [10 => true]);

        $sync->syncProduct($this->product(10, true), 1);

        $this->assertSame(
            ['clear stock item 10', 'clear stock status 10', 'load 10 store 1 forced', 'clear stock item 10'],
            $log->entries
        );
    }

    public function testEditingAHiddenChildStillResyncsItsParent(): void
    {
        [$sync, $api] = $this->synchronizer(
            [
                11 => $this->product(11, true, self::NOT_VISIBLE),
                20 => $this->product(20, true, self::VISIBLE_BOTH, Status::STATUS_ENABLED, 'configurable'),
            ],
            [11 => true],
            [11 => [20]]
        );

        $sync->syncProductIds([11], 1);

        $this->assertSame([['add', 20]], $api->calls);
    }

    public function testDisabledChildIsRemovedAndItsParentResynced(): void
    {
        [$sync, $api] = $this->synchronizer(
            [
                11 => $this->product(11, true, self::VISIBLE_BOTH, Status::STATUS_DISABLED),
                20 => $this->product(20, true, self::VISIBLE_BOTH, Status::STATUS_ENABLED, 'configurable'),
            ],
            [11 => true],
            [11 => [20]]
        );

        $sync->syncProductIds([11], 1);

        // Adds are batched and sent at the end of the sync, removes go out at once.
        $this->assertSame([['remove', 11], ['add', 20]], $api->calls);
    }

    public function testConfigurableWhoseLastChildSoldOutIsRemovedEvenWhenTheIndexIsStale(): void
    {
        [$sync, $api] = $this->synchronizer(
            [
                11 => $this->product(11, true, self::NOT_VISIBLE),
                12 => $this->product(12, false, self::NOT_VISIBLE),
                20 => $this->product(20, true, self::VISIBLE_BOTH, Status::STATUS_ENABLED, 'configurable'),
            ],
            [11 => false, 12 => false, 20 => true],
            [11 => [20], 12 => [20]]
        );

        $sync->syncProductIds([11], 1);

        $this->assertSame([['remove', 20]], $api->calls);
    }

    public function testConfigurableWithARestockedChildIsAddedEvenWhenTheIndexIsStale(): void
    {
        [$sync, $api] = $this->synchronizer(
            [
                11 => $this->product(11, false, self::NOT_VISIBLE),
                12 => $this->product(12, false, self::NOT_VISIBLE),
                20 => $this->product(20, false, self::VISIBLE_BOTH, Status::STATUS_ENABLED, 'configurable'),
            ],
            [11 => true, 12 => false, 20 => false],
            [11 => [20], 12 => [20]]
        );

        $sync->syncProduct($this->product(11, false, self::NOT_VISIBLE), 1);

        $this->assertSame([['add', 20]], $api->calls);
    }

    public function testParentInTheSameOrderIsSentOnce(): void
    {
        [$sync, $api] = $this->synchronizer(
            [
                11 => $this->product(11, true),
                20 => $this->product(20, true, self::VISIBLE_BOTH, Status::STATUS_ENABLED, 'configurable'),
            ],
            [11 => true],
            [11 => [20]]
        );

        $sync->syncProductIds([20, 11], 1);

        $this->assertSame([['add', 20], ['add', 11]], $api->calls);
    }

    public function testStoreZeroSyncsEveryActiveStoreOfTheProduct(): void
    {
        // A stock change is global: Clerk needs it in every active store view, never in the admin store.
        [$sync, $api, , $log] = $this->synchronizer(
            [10 => $this->product(10, true, self::VISIBLE_BOTH, Status::STATUS_ENABLED, 'simple', [1, 2, 3])],
            [10 => true],
            [],
            [3]
        );

        $sync->syncProductIds([10], 0);

        $this->assertSame([['add', 10, 1], ['add', 10, 2]], $api->storeCalls);
        $this->assertSame([], array_values(array_filter($log->entries, fn ($e) => str_contains($e, 'store 0 forced'))));
    }

    public function testStoreWithRealTimeUpdatesOffIsSkipped(): void
    {
        [$sync, $api] = $this->synchronizer(
            [10 => $this->product(10, true, self::VISIBLE_BOTH, Status::STATUS_ENABLED, 'simple', [1, 2])],
            [10 => true],
            [],
            [],
            [2]
        );

        $sync->syncProductIds([10], 0);

        $this->assertSame([['add', 10, 1]], $api->storeCalls);
    }

    public function testParentOfSeveralRestockedChildrenIsSentOncePerStore(): void
    {
        [$sync, $api] = $this->synchronizer(
            [
                11 => $this->product(11, true, self::NOT_VISIBLE, Status::STATUS_ENABLED, 'simple', [1, 2]),
                12 => $this->product(12, true, self::NOT_VISIBLE, Status::STATUS_ENABLED, 'simple', [1, 2]),
                20 => $this->product(20, true, self::VISIBLE_BOTH, Status::STATUS_ENABLED, 'configurable', [1, 2]),
            ],
            [11 => true, 12 => true],
            [11 => [20], 12 => [20]]
        );

        $sync->syncProductIds([11, 12], 0);

        $this->assertSame([['add', 20, 1], ['add', 20, 2]], $api->storeCalls);
    }

    public function testManyProductsAreSentInBatches(): void
    {
        $products = [];
        $stock = [];
        for ($id = 1; $id <= 120; $id++) {
            $products[$id] = $this->product($id, true);
            $stock[$id] = true;
        }
        [$sync, $api] = $this->synchronizer($products, $stock);

        $sync->syncProductIds(array_keys($products), 1);

        $this->assertSame([50, 50, 20], array_map('count', $api->batches));
        $this->assertSame(range(1, 120), array_merge(...$api->batches));
    }

    public function testProductWhoseDataCannotBeBuiltIsLeftOutOfTheBatch(): void
    {
        // The adapter logs and returns null when a product fails to build; Clerk would reject the whole batch.
        [$sync, $api] = $this->synchronizer([10 => $this->product(10, true), 11 => $this->product(11, true), 12 => $this->product(12, true)], [10 => true, 11 => true, 12 => true]);
        $this->setProperty($sync, 'productAdapter', new class {
            public function getInfoForItem($product, $scope, $scopeId)
            {
                return $product->getId() === 11 ? null : ['id' => $product->getId()];
            }
        });

        $sync->syncProductIds([10, 11, 12], 1);

        $this->assertSame([[10, 12]], $api->batches);
    }

    public function testSingleProductSaveStillSendsOneCall(): void
    {
        [$sync, $api] = $this->synchronizer([10 => $this->product(10, true, self::VISIBLE_BOTH, Status::STATUS_ENABLED, 'simple', [1, 2])], [10 => true]);

        $sync->syncProduct($this->product(10, true, self::VISIBLE_BOTH, Status::STATUS_ENABLED, 'simple', [1, 2]), 0);

        $this->assertSame([[10], [10]], $api->batches);
        $this->assertSame([['add', 10, 1], ['add', 10, 2]], $api->storeCalls);
    }

    public function testStockChangeAfterTheResponseReachesEveryStoreView(): void
    {
        // PHP-FPM: the stock sync runs after fastcgi_finish_request(), and every request to Clerk is logged.
        [$sync] = $this->synchronizer(
            [10 => $this->product(10, true, self::VISIBLE_BOTH, Status::STATUS_ENABLED, 'simple', [1, 2, 3])],
            [10 => true]
        );
        $api = new class (AfterResponseSent::clerkLogger()) extends Api {
            public array $requests = [];

            public function __construct($clerkLogger)
            {
                $this->clerk_logger = $clerkLogger;
                $this->scopeConfig = new class {
                    public function getValue($path, $scope = null, $scopeId = null)
                    {
                        return 'key-of-store-' . $scopeId;
                    }
                };
            }

            protected function post($endpoint, $params = [], $store_id = null)
            {
                $this->requests[] = [$endpoint, $store_id];
                return '{"status": "ok"}';
            }
        };
        $this->setProperty($sync, 'api', $api);

        AfterResponseSent::run(fn () => $sync->syncProductIds([10], 0));

        $this->assertSame([['product/add', 1], ['product/add', 2], ['product/add', 3]], $api->requests);
    }

    public function testAFailingStoreDoesNotStopTheOtherStores(): void
    {
        [$sync, $api] = $this->synchronizer(
            [10 => $this->product(10, true, self::VISIBLE_BOTH, Status::STATUS_ENABLED, 'simple', [1, 2, 3])],
            [10 => true]
        );
        $failing = new class ($api) {
            public function __construct(public object $inner)
            {
            }

            public function addProducts(array $products, $storeId)
            {
                $this->inner->addProducts($products, $storeId);
                if ($storeId == 1) {
                    throw new \RuntimeException('store 1 failed');
                }
            }

            public function removeProduct($productId, $storeId)
            {
                $this->inner->removeProduct($productId, $storeId);
            }
        };
        $this->setProperty($sync, 'api', $failing);

        $error = null;
        try {
            $sync->syncProductIds([10], 0);
        } catch (\RuntimeException $e) {
            $error = $e->getMessage();
        }

        $this->assertSame([['add', 10, 1], ['add', 10, 2], ['add', 10, 3]], $api->storeCalls);
        // Still reported, so the deferred sync logs it.
        $this->assertSame('store 1 failed', $error);
    }

    public function testAFailingProductDoesNotStopTheOtherProducts(): void
    {
        [$sync, $api] = $this->synchronizer(
            [
                10 => $this->product(10, true, self::VISIBLE_BOTH, Status::STATUS_DISABLED),
                11 => $this->product(11, true),
            ],
            [11 => true]
        );
        $failing = new class ($api) {
            public function __construct(public object $inner)
            {
            }

            public function addProducts(array $products, $storeId)
            {
                $this->inner->addProducts($products, $storeId);
            }

            public function removeProduct($productId, $storeId)
            {
                $this->inner->removeProduct($productId, $storeId);
                throw new \RuntimeException('remove failed');
            }
        };
        $this->setProperty($sync, 'api', $failing);

        $error = null;
        try {
            $sync->syncProductIds([10, 11], 1);
        } catch (\RuntimeException $e) {
            $error = $e->getMessage();
        }

        $this->assertSame([['remove', 10], ['add', 11]], $api->calls);
        $this->assertSame('remove failed', $error);
    }

    public function testStoreWithRealTimeUpdatesOffDoesNotLoadTheProduct(): void
    {
        [$sync, , , $log] = $this->synchronizer(
            [10 => $this->product(10, true, self::VISIBLE_BOTH, Status::STATUS_ENABLED, 'simple', [1, 2])],
            [10 => true],
            [],
            [],
            [1, 2]
        );

        $sync->syncProductIds([10], 0);
        $sync->syncProductIds([10], 2);

        $this->assertSame(['load 10 store '], array_values(array_filter($log->entries, fn ($e) => str_starts_with($e, 'load'))));
    }

    /**
     * @param array<int, object> $products
     * @param array<int, bool> $stock product ID => is_in_stock of a managed stock item; missing = no managed stock
     * @param array<int, int[]> $parents child ID => configurable parent IDs
     * @param int[] $inactiveStores
     * @param int[] $realtimeOffStores
     */
    private function synchronizer(
        array $products,
        array $stock = [],
        array $parents = [],
        array $inactiveStores = [],
        array $realtimeOffStores = []
    ): array {
        $log = new class {
            public array $entries = [];
        };
        $api = new class {
            public array $calls = [];
            public array $storeCalls = [];
            public array $batches = [];

            public function addProducts(array $products, $storeId)
            {
                $this->batches[] = array_map(fn ($p) => $p['id'], $products);
                foreach ($products as $params) {
                    $this->calls[] = ['add', $params['id']];
                    $this->storeCalls[] = ['add', $params['id'], $storeId];
                }
            }

            public function removeProduct($productId, $storeId)
            {
                $this->calls[] = ['remove', $productId];
                $this->storeCalls[] = ['remove', $productId, $storeId];
            }
        };
        $repository = new class ($products, $log) {
            public function __construct(private array $products, private object $log)
            {
            }

            public function getById($id, $editMode = false, $storeId = null, $forceReload = false)
            {
                $this->log->entries[] = "load $id store $storeId" . ($forceReload ? ' forced' : '');
                return $this->products[$id];
            }
        };
        $storage = new class ($log) {
            public function __construct(private object $log)
            {
            }

            public function removeStockItem($productId, $scopeId = null)
            {
                $this->log->entries[] = "clear stock item $productId";
            }

            public function removeStockStatus($productId, $scopeId = null)
            {
                $this->log->entries[] = "clear stock status $productId";
            }
        };
        $registry = new class ($stock) {
            public function __construct(private array $stock)
            {
            }

            public function getStockItem($productId, $scopeId = null)
            {
                $managed = array_key_exists($productId, $this->stock);
                return new class ($managed, $this->stock[$productId] ?? false) {
                    public function __construct(private bool $managed, private bool $inStock)
                    {
                    }

                    public function getItemId()
                    {
                        return $this->managed ? 1 : null;
                    }

                    public function getManageStock()
                    {
                        return $this->managed;
                    }

                    public function getIsInStock()
                    {
                        return $this->inStock;
                    }
                };
            }
        };
        $config = new class ($realtimeOffStores) {
            public function __construct(private array $realtimeOffStores)
            {
            }

            public function getValue($path, $scope = null, $scopeId = null)
            {
                return [
                    Config::XML_PATH_PRODUCT_SYNCHRONIZATION_REAL_TIME_ENABLED => in_array($scopeId, $this->realtimeOffStores) ? '0' : '1',
                    Config::XML_PATH_PRODUCT_SYNCHRONIZATION_VISIBILITY => '4',
                    Config::XML_PATH_PRODUCT_SYNCHRONIZATION_SALABLE_ONLY => '1',
                ][$path] ?? null;
            }
        };
        $configurable = new class ($parents) {
            public function __construct(private array $parents)
            {
            }

            public function getParentIdsByChild($childId)
            {
                return $this->parents[$childId] ?? [];
            }

            public function getChildrenIds($parentId, $required = true)
            {
                $children = [];
                foreach ($this->parents as $childId => $parentIds) {
                    if (in_array($parentId, $parentIds, true)) {
                        $children[$childId] = $childId;
                    }
                }
                return [0 => $children];
            }
        };
        $grouped = new class {
            public function getParentIdsByChild($childId)
            {
                return [];
            }
        };
        $adapter = new class {
            public function getInfoForItem($product, $scope, $scopeId)
            {
                return ['id' => $product->getId()];
            }
        };
        $emulation = new class {
            public function startEnvironmentEmulation($storeId)
            {
            }

            public function stopEnvironmentEmulation()
            {
            }
        };

        $storeManager = new class ($inactiveStores) {
            public function __construct(private array $inactiveStores)
            {
            }

            public function getStore($storeId)
            {
                return new class (!in_array($storeId, $this->inactiveStores)) {
                    public function __construct(private bool $active)
                    {
                    }

                    public function isActive()
                    {
                        return $this->active;
                    }
                };
            }
        };

        $sync = (new ReflectionClass(ProductRealtimeSynchronizer::class))->newInstanceWithoutConstructor();
        $this->setProperty($sync, 'storeManager', $storeManager);
        $this->setProperty($sync, 'api', $api);
        $this->setProperty($sync, 'productRepository', $repository);
        $this->setProperty($sync, 'stockRegistryStorage', $storage);
        $this->setProperty($sync, 'stockRegistry', $registry);
        $this->setProperty($sync, 'scopeConfig', $config);
        $this->setProperty($sync, '_productModelConfigurable', $configurable);
        $this->setProperty($sync, '_productModelGrouped', $grouped);
        $this->setProperty($sync, 'productAdapter', $adapter);
        $this->setProperty($sync, 'emulation', $emulation);

        return [$sync, $api, $repository, $log];
    }

    /**
     * @param bool $salable what Product::isSalable() returns, i.e. the stock index
     */
    private function product(
        int $id,
        bool $salable,
        int $visibility = self::VISIBLE_BOTH,
        int $status = Status::STATUS_ENABLED,
        string $type = 'simple',
        array $storeIds = [1]
    ): object {
        return new class ($id, $salable, $visibility, $status, $type, $storeIds) {
            public function __construct(
                private int $id,
                private bool $salable,
                private int $visibility,
                private int $status,
                private string $type,
                private array $storeIds
            ) {
            }

            public function getId()
            {
                return $this->id;
            }

            public function getStoreIds()
            {
                return $this->storeIds;
            }

            public function getTypeId()
            {
                return $this->type;
            }

            public function isSalable()
            {
                return $this->salable;
            }

            public function getVisibility()
            {
                return $this->visibility;
            }

            public function getStatus()
            {
                return $this->status;
            }

            public function getTypeInstance()
            {
                $composite = $this->type !== 'simple';
                return new class ($composite) {
                    public function __construct(private bool $composite)
                    {
                    }

                    public function isComposite($product)
                    {
                        return $this->composite;
                    }
                };
            }
        };
    }

    private function setProperty(object $object, string $property, mixed $value): void
    {
        $prop = (new ReflectionClass($object))->getProperty($property);
        $prop->setAccessible(true);
        $prop->setValue($object, $value);
    }
}
