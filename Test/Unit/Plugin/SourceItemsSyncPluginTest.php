<?php

namespace Clerk\Clerk\Test\Unit\Plugin;

use Clerk\Clerk\Model\DeferredProductSync;
use Clerk\Clerk\Model\LegacyStockSnapshot;
use Clerk\Clerk\Plugin\Inventory\SourceItemsSyncPlugin;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

class SourceItemsSyncPluginTest extends TestCase
{
    public function testSaveQueuesOnlyChangedProducts(): void
    {
        // POST /V1/inventory/source-items with three SKUs; only VI017 really changes.
        $snapshot = $this->snapshot([
            ['VI017' => $this->row(126074, 0, 0), 'AB1' => $this->row(11, 5, 1), 'AB2' => $this->row(12, 3, 1)],
            ['VI017' => $this->row(126074, 2, 1), 'AB1' => $this->row(11, 5, 1), 'AB2' => $this->row(12, 3, 1)],
        ]);
        $deferred = $this->deferred();
        $plugin = $this->plugin($snapshot, $deferred);
        $items = [$this->sourceItem('VI017'), $this->sourceItem('AB1'), $this->sourceItem('AB2')];

        $this->runPlugin($plugin, $items);

        $this->assertSame([['VI017', 'AB1', 'AB2'], ['VI017', 'AB1', 'AB2']], $snapshot->asked);
        $this->assertSame([[[126074], 0]], $deferred->added);
    }

    public function testNothingChangedQueuesNothing(): void
    {
        $rows = ['AB1' => $this->row(11, 5, 1)];
        $deferred = $this->deferred();

        $this->runPlugin($this->plugin($this->snapshot([$rows, $rows]), $deferred), [$this->sourceItem('AB1')]);

        $this->assertSame([], $deferred->added);
    }

    public function testDeleteQueuesZeroedProducts(): void
    {
        // Unassigning the default source: Magento sets the legacy stock to 0 / out of stock.
        $deferred = $this->deferred();
        $plugin = $this->plugin($this->snapshot([
            ['AB1' => $this->row(11, 5, 1)],
            ['AB1' => $this->row(11, 0, 0)],
        ]), $deferred);

        $this->runPlugin($plugin, [$this->sourceItem('AB1')]);

        $this->assertSame([[[11], 0]], $deferred->added);
    }

    public function testProductThatGetsALegacyStockRowCountsAsChanged(): void
    {
        $deferred = $this->deferred();
        $plugin = $this->plugin($this->snapshot([
            ['NEW1' => $this->row(30, null, null)],
            ['NEW1' => $this->row(30, 7, 1)],
        ]), $deferred);

        $this->runPlugin($plugin, [$this->sourceItem('NEW1')]);

        $this->assertSame([[[30], 0]], $deferred->added);
    }

    public function testUnknownSkuIsIgnored(): void
    {
        $deferred = $this->deferred();
        $plugin = $this->plugin($this->snapshot([[], []]), $deferred);

        $this->runPlugin($plugin, [$this->sourceItem('NOPE')]);

        $this->assertSame([], $deferred->added);
    }

    public function testErrorsAreLoggedAndTheSaveGoesOn(): void
    {
        $snapshot = $this->snapshot([], new \RuntimeException('db gone'));
        $deferred = $this->deferred();
        $logger = $this->logger();
        $plugin = $this->plugin($snapshot, $deferred, $logger);
        $subject = new \stdClass();

        $this->assertNull($plugin->beforeExecute($subject, [$this->sourceItem('AB1')]), 'arguments are left unchanged');
        $this->assertSame('result', $plugin->afterExecute($subject, 'result', [$this->sourceItem('AB1')]));

        $this->assertSame([], $deferred->added);
        $this->assertSame(
            ['Clerk could not read stock before a stock save: db gone', 'Clerk could not queue a stock change: db gone'],
            $logger->errors
        );
    }

    public function testFailedSaveDoesNotLeakIntoTheNextOne(): void
    {
        // The first save throws inside Magento, so afterExecute never runs for it.
        $deferred = $this->deferred();
        $plugin = $this->plugin($this->snapshot([
            ['AB1' => $this->row(11, 5, 1)],
            ['AB2' => $this->row(12, 1, 1)],
            ['AB2' => $this->row(12, 0, 0)],
        ]), $deferred);
        $plugin->beforeExecute(new \stdClass(), [$this->sourceItem('AB1')]);

        $this->runPlugin($plugin, [$this->sourceItem('AB2')]);

        $this->assertSame([[[12], 0]], $deferred->added);
    }

    public function testNestedSavesEachCompareTheirOwnSnapshot(): void
    {
        $deferred = $this->deferred();
        $plugin = $this->plugin($this->snapshot([
            ['AB1' => $this->row(11, 5, 1)],
            ['AB2' => $this->row(12, 1, 1)],
            ['AB2' => $this->row(12, 0, 0)],
            ['AB1' => $this->row(11, 6, 1)],
        ]), $deferred);
        $subject = new \stdClass();
        $outer = [$this->sourceItem('AB1')];
        $inner = [$this->sourceItem('AB2')];

        $plugin->beforeExecute($subject, $outer);
        $plugin->beforeExecute($subject, $inner);
        $plugin->afterExecute($subject, null, $inner);
        $plugin->afterExecute($subject, null, $outer);

        $this->assertSame([[[12], 0], [[11], 0]], $deferred->added);
    }

    private function runPlugin(SourceItemsSyncPlugin $plugin, array $items): void
    {
        $subject = new \stdClass();
        $plugin->beforeExecute($subject, $items);
        $plugin->afterExecute($subject, null, $items);
    }

    private function plugin(LegacyStockSnapshot $snapshot, DeferredProductSync $deferred, ?LoggerInterface $logger = null): SourceItemsSyncPlugin
    {
        return new SourceItemsSyncPlugin($snapshot, $deferred, $logger ?? $this->logger());
    }

    private function row(int $id, $qty, $inStock): array
    {
        return [
            'product_id' => $id,
            'qty' => $qty === null ? null : number_format($qty, 4, '.', ''),
            'is_in_stock' => $inStock === null ? null : (string)$inStock,
        ];
    }

    private function sourceItem(string $sku): object
    {
        return new class ($sku) {
            public function __construct(private string $sku)
            {
            }

            public function getSku()
            {
                return $this->sku;
            }
        };
    }

    /**
     * @param array[] $answers one SKU => row map per call, in order
     */
    private function snapshot(array $answers, ?\Throwable $error = null): LegacyStockSnapshot
    {
        return new class ($answers, $error) extends LegacyStockSnapshot {
            public array $asked = [];

            public function __construct(private array $answers, private ?\Throwable $error)
            {
            }

            public function get(array $skus)
            {
                if ($this->error) {
                    throw $this->error;
                }
                $this->asked[] = $skus;
                return array_shift($this->answers) ?? [];
            }
        };
    }

    private function deferred(): DeferredProductSync
    {
        return new class extends DeferredProductSync {
            public array $added = [];

            public function __construct()
            {
            }

            public function add(array $productIds, $storeId)
            {
                $this->added[] = [$productIds, $storeId];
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
