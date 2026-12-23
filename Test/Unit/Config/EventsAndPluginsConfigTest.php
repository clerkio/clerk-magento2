<?php

namespace Clerk\Clerk\Test\Unit\Config;

use Clerk\Clerk\Plugin\CatalogInventory\StockItemRepositorySyncPlugin;
use Clerk\Clerk\Plugin\Inventory\SourceItemsSyncPlugin;
use PHPUnit\Framework\TestCase;

class EventsAndPluginsConfigTest extends TestCase
{
    public function testStockItemSavesAreCaughtOnTheRepository(): void
    {
        $xpath = $this->load('etc/di.xml');

        $plugins = $xpath->query('//type[@name="Magento\CatalogInventory\Api\StockItemRepositoryInterface"]/plugin');
        $this->assertSame(1, $plugins->length);
        $this->assertSame(StockItemRepositorySyncPlugin::class, $plugins->item(0)->getAttribute('type'));

        // With MSI the stock item save runs inside MSI's own transaction, so these events never fire after commit.
        $events = $this->load('etc/events.xml');
        $this->assertSame(0, $events->query('//event[starts-with(@name, "cataloginventory_stock_item_save")]')->length);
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
