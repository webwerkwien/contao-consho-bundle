<?php declare(strict_types=1);

namespace Webwerkwien\ContaoConshoBundle\Tests\Order\Manual;

use Doctrine\DBAL\DriverManager;
use PHPUnit\Framework\TestCase;
use Webwerkwien\ContaoConshoBundle\Cart\PurchaseCheck;
use Webwerkwien\ContaoConshoBundle\Catalog\VisibilityCriteria;
use Webwerkwien\ContaoConshoBundle\Order\Manual\DbalManualOrderArticles;
use Webwerkwien\ContaoConshoBundle\Order\Manual\ManualOrderRefused;
use Webwerkwien\ContaoConshoBundle\Stock\Availability;
use Webwerkwien\ContaoConshoBundle\Stock\StockRows;
use Webwerkwien\ContaoConshoBundle\Tests\Catalog\CatalogSchema;
use Webwerkwien\ContaoConshoBundle\Tests\Change\TrackedWritesFactory;

/**
 * The SKU an operator names, checked as "add to basket" checks it — against
 * the shared catalogue schema, with the real visibility rules.
 */
class DbalManualOrderArticlesTest extends TestCase
{
    use CatalogSchema;

    private const NOW = 1_700_000_000;
    private const SHOP = 1;

    protected function setUp(): void
    {
        $this->createCatalogSchema(DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]));
    }

    public function testDieSkuFuehrtZumArtikelUndDieMengeAufSeineStufen(): void
    {
        $this->product(1, 'SB-250', minPurchase: '2.0000', steps: '2.0000');

        self::assertSame(['id' => 1, 'quantity' => '4.0000'], $this->articles()->resolve(self::SHOP, ' SB-250 ', '3', '', '', self::NOW));
    }

    public function testEineUnbekannteSkuWirdAbgelehnt(): void
    {
        $this->expectException(ManualOrderRefused::class);
        $this->expectExceptionMessage('There is no product with the SKU "XY". Look it up in the product list.');

        $this->articles()->resolve(self::SHOP, 'XY', '1', '', '', self::NOW);
    }

    public function testDieGleicheSkuZweimalImShopWirdNichtErraten(): void
    {
        $this->product(1, 'SB-250');
        $this->product(2, 'SB-250');

        $this->expectException(ManualOrderRefused::class);
        $this->expectExceptionMessage('The SKU "SB-250" belongs to more than one product of this shop (ids 1, 2). Give every product its own SKU.');

        $this->articles()->resolve(self::SHOP, 'SB-250', '1', '', '', self::NOW);
    }

    public function testDieGleicheSkuInEinemAnderenShopStoertNicht(): void
    {
        $this->product(1, 'SB-250', shop: 2);
        $this->product(2, 'SB-250');

        self::assertSame(2, $this->articles()->resolve(self::SHOP, 'SB-250', '1', '', '', self::NOW)['id']);
    }

    public function testEinNichtVeroeffentlichtesProduktWirdAbgelehnt(): void
    {
        $this->product(1, 'SB-250', published: false);

        $this->expectException(ManualOrderRefused::class);
        $this->expectExceptionMessage('"SB-250" cannot be bought in this shop: it is not published there, or not in this language.');

        $this->articles()->resolve(self::SHOP, 'SB-250', '1', '', '', self::NOW);
    }

    public function testEinProduktMitVariantenVerlangtDieVariante(): void
    {
        $this->product(1, 'JACKE');
        $this->insertProduct(['id' => 2, 'pid' => 1, 'sku' => 'JACKE-M', 'published' => 1]);

        $this->expectException(ManualOrderRefused::class);
        $this->expectExceptionMessage('"JACKE" is a product with variants. Name the SKU of a variant.');

        $this->articles()->resolve(self::SHOP, 'JACKE', '1', '', '', self::NOW);
    }

    public function testEineUngueltigeMengeWirdAbgelehnt(): void
    {
        $this->product(1, 'SB-250');

        $this->expectException(ManualOrderRefused::class);
        $this->expectExceptionMessage('0 is no quantity "SB-250" can be bought in. Mind its minimum purchase and steps.');

        $this->articles()->resolve(self::SHOP, 'SB-250', '0', '', '', self::NOW);
    }

    public function testAusverkauftWirdAbgelehnt(): void
    {
        $this->product(1, 'SB-250');
        $this->catalogConnection->update('tl_consho_product', ['stockTracked' => 1], ['id' => 1]);
        (new StockRows($this->catalogConnection, TrackedWritesFactory::create($this->catalogConnection)))->sync(1, 1_000);

        $this->expectException(ManualOrderRefused::class);
        $this->expectExceptionMessage('The product "SB-250" is sold out.');

        $this->articles()->resolve(self::SHOP, 'SB-250', '1', '', '', self::NOW);
    }

    private function product(int $id, string $sku, int $shop = self::SHOP, bool $published = true, string $minPurchase = '1.0000', string $steps = '1.0000'): void
    {
        $this->insertProduct(['id' => $id, 'sku' => $sku, 'published' => $published ? 1 : 0, 'minPurchase' => $minPurchase, 'purchaseSteps' => $steps]);
        $this->insertProductShop(['pid' => $id, 'shop' => $shop]);
    }

    private function articles(): DbalManualOrderArticles
    {
        return new DbalManualOrderArticles(
            $this->catalogConnection,
            new PurchaseCheck($this->catalogConnection, new VisibilityCriteria()),
            new Availability($this->catalogConnection),
        );
    }
}
