<?php

namespace Clerk\Clerk\Test\Unit\Plugin;

use Clerk\Clerk\Model\DeferredProductSync;
use Clerk\Clerk\Model\LegacyStockSnapshot;
use Clerk\Clerk\Model\StockChangeTracker;
use Clerk\Clerk\Plugin\CatalogInventory\StockItemRepositorySyncPlugin;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

class StockItemRepositorySyncPluginTest extends TestCase
{
    private const STORED_2_IN_STOCK = ['qty' => '2.0000', 'is_in_stock' => '1', 'manage_stock' => '1', 'use_config_manage_stock' => '1'];

    public function testRestockQueuesTheProductForAllStores(): void
    {
        // StoreFeeder: PUT /V1/products/VI017/stockItems/1 with qty 2, the product itself is never saved.
        [$plugin, $deferred] = $this->plugin([7 => ['qty' => '0.0000', 'is_in_stock' => '0'] + self::STORED_2_IN_STOCK]);

        $this->save($plugin, $this->stockItem(7, 126074, ['qty' => 2, 'is_in_stock' => 1]));

        $this->assertSame([[[126074], 0]], $deferred->added);
    }

    public function testQuantityChangeAloneIsEnough(): void
    {
        [$plugin, $deferred] = $this->plugin([7 => self::STORED_2_IN_STOCK]);

        $this->save($plugin, $this->stockItem(7, 10, ['qty' => 3]));

        $this->assertSame([[[10], 0]], $deferred->added);
    }

    public function testUnchangedStockQueuesNothing(): void
    {
        // A full-catalogue resend: the database hands back strings, the API sends numbers.
        [$plugin, $deferred] = $this->plugin([7 => self::STORED_2_IN_STOCK]);

        $this->save($plugin, $this->stockItem(7, 10, ['qty' => 2, 'is_in_stock' => true, 'manage_stock' => 1, 'use_config_manage_stock' => true]));

        $this->assertSame([], $deferred->added);
    }

    public function testTurningOffManageStockCountsAsChanged(): void
    {
        // Qty 0 and out of stock, but no longer managed: the product becomes salable.
        $stored = ['qty' => '0.0000', 'is_in_stock' => '0', 'manage_stock' => '1', 'use_config_manage_stock' => '1'];
        [$plugin, $deferred] = $this->plugin([7 => $stored]);

        $this->save($plugin, $this->stockItem(7, 10, ['qty' => 0, 'is_in_stock' => 0, 'manage_stock' => 0, 'use_config_manage_stock' => 0]));

        $this->assertSame([[[10], 0]], $deferred->added);
    }

    public function testNewStockItemCountsAsChanged(): void
    {
        [$plugin, $deferred, $snapshot] = $this->plugin([]);

        $this->save($plugin, $this->stockItem(null, 10, ['qty' => 4, 'is_in_stock' => 1]));

        $this->assertSame([[[10], 0]], $deferred->added);
        $this->assertSame([], $snapshot->asked, 'nothing to read for a stock item that does not exist yet');
    }

    public function testSaveWithoutBeforeCountsAsChanged(): void
    {
        [$plugin, $deferred] = $this->plugin([7 => self::STORED_2_IN_STOCK]);
        $item = $this->stockItem(7, 10, []);

        $this->assertSame($item, $plugin->afterSave(new \stdClass(), $item, $item));

        $this->assertSame([[[10], 0]], $deferred->added);
    }

    public function testFailedSnapshotIsLoggedAndCountsAsChanged(): void
    {
        $logger = $this->logger();
        [$plugin, $deferred] = $this->plugin([], new \RuntimeException('db gone'), $logger);

        $this->save($plugin, $this->stockItem(7, 10, []));

        $this->assertSame([[[10], 0]], $deferred->added);
        $this->assertSame(['Clerk could not read stock before a stock save: db gone'], $logger->errors);
    }

    public function testFailedSaveDoesNotQueue(): void
    {
        // The repository throws CouldNotSaveException, so afterSave never runs.
        [$plugin, $deferred] = $this->plugin([7 => self::STORED_2_IN_STOCK]);

        $this->assertNull($plugin->beforeSave(new \stdClass(), $this->stockItem(7, 10, ['qty' => 9])));

        $this->assertSame([], $deferred->added);
    }

    public function testStockItemWithoutProductIsIgnored(): void
    {
        [$plugin, $deferred, $snapshot] = $this->plugin([7 => self::STORED_2_IN_STOCK]);

        $this->save($plugin, $this->stockItem(7, null, ['qty' => 4]));

        $this->assertSame([], $deferred->added);
        $this->assertSame([], $snapshot->asked);
    }

    private function save(StockItemRepositorySyncPlugin $plugin, object $item): void
    {
        $subject = new \stdClass();
        $this->assertNull($plugin->beforeSave($subject, $item), 'arguments are left unchanged');
        $this->assertSame($item, $plugin->afterSave($subject, $item, $item));
    }

    private function plugin(array $rows, ?\Throwable $error = null, ?LoggerInterface $logger = null): array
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

        return [new StockItemRepositorySyncPlugin($tracker, $deferred), $deferred, $snapshot];
    }

    /**
     * A stock item as the stock registry loads it (every column), with $changes applied from the API payload.
     */
    private function stockItem($itemId, $productId, array $changes): object
    {
        $data = array_merge(
            ['qty' => '2.0000', 'is_in_stock' => '1', 'manage_stock' => '1', 'use_config_manage_stock' => '1'],
            $changes
        );
        return new class ($itemId, $productId, $data) {
            public function __construct(private $itemId, private $productId, private array $data)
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

            public function getData($key)
            {
                return $this->data[$key] ?? null;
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
