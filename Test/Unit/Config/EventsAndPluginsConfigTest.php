<?php

namespace Clerk\Clerk\Test\Unit\Config;

use Clerk\Clerk\Observer\StockItemSaveBeforeObserver;
use Clerk\Clerk\Observer\StockItemSaveCommitAfterObserver;
use Clerk\Clerk\Plugin\Inventory\SourceItemsSyncPlugin;
use PHPUnit\Framework\TestCase;

class EventsAndPluginsConfigTest extends TestCase
{
    public function testStockObserverListensAfterCommit(): void
    {
        $xpath = $this->load('etc/events.xml');

        $observers = $xpath->query('//event[@name="cataloginventory_stock_item_save_commit_after"]/observer/@instance');
        $this->assertSame(1, $observers->length);
        $this->assertSame(StockItemSaveCommitAfterObserver::class, $observers->item(0)->nodeValue);
        $before = $xpath->query('//event[@name="cataloginventory_stock_item_save_before"]/observer/@instance');
        $this->assertSame(1, $before->length);
        $this->assertSame(StockItemSaveBeforeObserver::class, $before->item(0)->nodeValue);
        $this->assertSame(
            0,
            $xpath->query('//event[@name="cataloginventory_stock_item_save_after"]')->length,
            'the in-transaction save event would push before commit'
        );
    }

    public function testInventoryPluginRunsAfterMagentosLegacySync(): void
    {
        $xpath = $this->load('etc/di.xml');

        foreach (['Magento\InventoryApi\Api\SourceItemsSaveInterface', 'Magento\InventoryApi\Api\SourceItemsDeleteInterface'] as $type) {
            $plugins = $xpath->query('//type[@name="' . $type . '"]/plugin');
            $this->assertSame(1, $plugins->length, $type);
            $plugin = $plugins->item(0);
            $this->assertSame(SourceItemsSyncPlugin::class, $plugin->getAttribute('type'), $type);
            // Magento's own legacy-stock plugins have no sortOrder, which sorts first; after-plugins run in ascending order.
            $this->assertTrue((int)$plugin->getAttribute('sortOrder') > 0, $type);
        }
    }

    private function load(string $file): \DOMXPath
    {
        $dom = new \DOMDocument();
        $this->assertTrue($dom->load(dirname(__DIR__, 3) . '/' . $file), $file . ' is well-formed');
        return new \DOMXPath($dom);
    }
}
