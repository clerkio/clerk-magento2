<?php

namespace Clerk\Clerk\Test\Unit\Observer;

use Clerk\Clerk\Model\DeferredProductSync;
use Clerk\Clerk\Observer\SalesOrderCreditmemoSaveAfterObserver;
use Magento\Framework\Event\Observer;
use PHPUnit\Framework\TestCase;
use ReflectionClass;

class SalesOrderCreditmemoSaveAfterObserverTest extends TestCase
{
    public function testRefundedStockIsQueuedForEveryStoreViewAndTheReturnForTheOrdersStore(): void
    {
        $deferred = new class extends DeferredProductSync {
            public array $added = [];

            public function __construct()
            {
            }

            public function add(array $productIds, $storeId)
            {
                $this->added[] = [$productIds, $storeId];
            }
        };
        $api = new class {
            public array $returns = [];

            public function returnProduct($orderIncrementId, $productId, $quantity, $storeId)
            {
                $this->returns[] = [$orderIncrementId, $productId, $quantity, $storeId];
            }
        };
        $order = new class {
            public function getIncrementId()
            {
                return '100001';
            }

            public function getStore()
            {
                return new class {
                    public function getId()
                    {
                        return 3;
                    }
                };
            }
        };
        $repository = new class ($order) {
            public function __construct(private object $order)
            {
            }

            public function get($id)
            {
                return $this->order;
            }
        };
        $config = new class {
            public function getValue($path, $scope = null, $scopeId = null)
            {
                return '1';
            }
        };
        $item = fn ($productId, $qty) => new class ($productId, $qty) {
            public function __construct(private $productId, private $qty)
            {
            }

            public function getProductId()
            {
                return $this->productId;
            }

            public function getQty()
            {
                return $this->qty;
            }
        };
        $creditmemo = new class ([$item(10, 1), $item(11, 2)]) {
            public function __construct(private array $items)
            {
            }

            public function getOrderId()
            {
                return 7;
            }

            public function getAllItems()
            {
                return $this->items;
            }
        };
        $event = new class ($creditmemo) {
            public function __construct(private object $creditmemo)
            {
            }

            public function getCreditmemo()
            {
                return $this->creditmemo;
            }
        };

        $observer = (new ReflectionClass(SalesOrderCreditmemoSaveAfterObserver::class))->newInstanceWithoutConstructor();
        foreach (['orderRepository' => $repository, 'scopeConfig' => $config, 'api' => $api, 'deferredProductSync' => $deferred] as $name => $value) {
            $property = new \ReflectionProperty(SalesOrderCreditmemoSaveAfterObserver::class, $name);
            $property->setAccessible(true);
            $property->setValue($observer, $value);
        }

        $observer->execute(new Observer($event));

        // The restock is shared stock: every store view (store 0). The return belongs to the order's store.
        $this->assertSame([[[10, 11], 0]], $deferred->added);
        $this->assertSame([['100001', 10, 1, 3], ['100001', 11, 2, 3]], $api->returns);
    }
}
