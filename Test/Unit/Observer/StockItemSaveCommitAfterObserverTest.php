<?php

namespace Clerk\Clerk\Test\Unit\Observer;

use Clerk\Clerk\Model\DeferredProductSync;
use Clerk\Clerk\Model\LegacyStockSnapshot;
use Clerk\Clerk\Model\StockChangeTracker;
use Clerk\Clerk\Observer\StockItemSaveBeforeObserver;
use Clerk\Clerk\Observer\StockItemSaveCommitAfterObserver;
use Magento\Framework\Event\Observer;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

class StockItemSaveCommitAfterObserverTest extends TestCase
{
    public function testRestockQueuesTheProductForAllStores(): void
    {
        // StoreFeeder: PUT /V1/products/VI017/stockItems/1 with qty 2, the product itself is never saved.
        [$before, $after, $deferred] = $this->observers([7 => ['qty' => '0.0000', 'is_in_stock' => '0']]);
        $item = $this->stockItem(7, 126074, 2, 1);

        $before->execute($this->event($item));
        $after->execute($this->event($item));

        $this->assertSame([[[126074], 0]], $deferred->added);
    }

    public function testQuantityChangeAloneIsEnough(): void
    {
        [$before, $after, $deferred] = $this->observers([7 => ['qty' => '5.0000', 'is_in_stock' => '1']]);
        $item = $this->stockItem(7, 10, 3, 1);

        $before->execute($this->event($item));
        $after->execute($this->event($item));

        $this->assertSame([[[10], 0]], $deferred->added);
    }

    public function testUnchangedStockQueuesNothing(): void
    {
        // A full-catalogue resend: the database hands back strings, the API sends numbers.
        [$before, $after, $deferred] = $this->observers([7 => ['qty' => '2.0000', 'is_in_stock' => '1']]);
        $item = $this->stockItem(7, 10, 2, true);

        $before->execute($this->event($item));
        $after->execute($this->event($item));

        $this->assertSame([], $deferred->added);
    }

    public function testNewStockItemCountsAsChanged(): void
    {
        [$before, $after, $deferred, $snapshot] = $this->observers([]);
        $item = $this->stockItem(null, 10, 4, 1);

        $before->execute($this->event($item));
        $after->execute($this->event($item));

        $this->assertSame([[[10], 0]], $deferred->added);
        $this->assertSame([], $snapshot->asked, 'nothing to read for a stock item that does not exist yet');
    }

    public function testSaveWithoutBeforeEventCountsAsChanged(): void
    {
        [, $after, $deferred] = $this->observers([7 => ['qty' => '2.0000', 'is_in_stock' => '1']]);

        $after->execute($this->event($this->stockItem(7, 10, 2, 1)));

        $this->assertSame([[[10], 0]], $deferred->added);
    }

    public function testFailedSnapshotIsLoggedAndCountsAsChanged(): void
    {
        $logger = $this->logger();
        [$before, $after, $deferred] = $this->observers([], new \RuntimeException('db gone'), $logger);
        $item = $this->stockItem(7, 10, 2, 1);

        $before->execute($this->event($item));
        $after->execute($this->event($item));

        $this->assertSame([[[10], 0]], $deferred->added);
        $this->assertSame(['Clerk could not read stock before a stock save: db gone'], $logger->errors);
    }

    public function testStockItemWithoutProductIsIgnored(): void
    {
        [$before, $after, $deferred] = $this->observers([]);

        $before->execute($this->event($this->stockItem(7, null, 4, 1)));
        $after->execute($this->event($this->stockItem(7, null, 4, 1)));
        $after->execute(new Observer(new class {
            public function getItem()
            {
                return null;
            }
        }));

        $this->assertSame([], $deferred->added);
    }

    private function observers(array $rows, ?\Throwable $error = null, ?LoggerInterface $logger = null): array
    {
        $snapshot = new class ($rows, $error) extends LegacyStockSnapshot {
            public array $asked = [];

            public function __construct(private array $rows, private ?\Throwable $error)
            {
            }

            public function getItem($itemId)
            {
                $this->asked[] = $itemId;
                if ($this->error) {
                    throw $this->error;
                }
                return $this->rows[$itemId] ?? null;
            }
        };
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
        $tracker = new StockChangeTracker($snapshot, $logger ?? $this->logger());

        return [
            new StockItemSaveBeforeObserver($tracker),
            new StockItemSaveCommitAfterObserver($tracker, $deferred),
            $deferred,
            $snapshot,
        ];
    }

    private function event(object $item): Observer
    {
        return new Observer(new class ($item) {
            public function __construct(private object $item)
            {
            }

            public function getItem(): object
            {
                return $this->item;
            }
        });
    }

    private function stockItem($itemId, $productId, $qty, $inStock): object
    {
        return new class ($itemId, $productId, $qty, $inStock) {
            public function __construct(private $itemId, private $productId, private $qty, private $inStock)
            {
            }

            public function getItemId()
            {
                return $this->itemId;
            }

            public function getProductId()
            {
                return $this->productId;
            }

            public function getQty()
            {
                return $this->qty;
            }

            public function getIsInStock()
            {
                return $this->inStock;
            }
        };
    }

    private function logger(): LoggerInterface
    {
        return new class implements LoggerInterface {
            public array $errors = [];

            public function error($message, array $context = [])
            {
                $this->errors[] = $message;
            }
        };
    }
}
