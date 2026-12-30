<?php declare(strict_types=1);

namespace Webwerkwien\ContaoConshoBundle\Tests\Catalog\Read;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use PHPUnit\Framework\TestCase;
use Webwerkwien\ContaoConshoBundle\Catalog\Read\ProductReader;
use Webwerkwien\ContaoConshoBundle\Tests\Dca\DcaSchema;
use Webwerkwien\ContaoConshoBundle\Translation\ShopLanguages;

final class ProductReaderTest extends TestCase
{
    private const NOW = 1700000000;

    private Connection $connection;

    protected function setUp(): void
    {
        $this->connection = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);

        foreach (['product', 'product_shop', 'product_type', 'product_option', 'property_option', 'property_group', 'price', 'translation', 'shop', 'tax_class'] as $table) {
            DcaSchema::create($this->connection, 'tl_consho_'.$table);
        }

        $this->connection->executeStatement("CREATE TABLE tl_page (id INTEGER PRIMARY KEY, type TEXT, language TEXT, consho_shop INTEGER, consho_currency TEXT DEFAULT 'EUR')");
        $this->connection->insert('tl_page', ['type' => 'root', 'language' => 'de', 'consho_shop' => 1]);
        $this->connection->insert('tl_page', ['type' => 'root', 'language' => 'en', 'consho_shop' => 1]);
        $this->connection->insert('tl_consho_shop', ['id' => 1, 'tstamp' => self::NOW]);
        $this->connection->insert('tl_consho_product_type', ['id' => 4, 'title' => 'Ware']);

        // 10 with the variants 11 and 12 (12 only in shop 2), 20 alone and unpublished, 30 in shop 2, 40 never saved.
        foreach ([10 => 0, 11 => 10, 12 => 10, 20 => 0, 30 => 0, 40 => 0] as $id => $main) {
            $this->connection->insert('tl_consho_product', ['id' => $id, 'pid' => $main, 'tstamp' => 40 === $id ? 0 : self::NOW, 'sorting' => $id, 'title' => 'Seil &amp; '.$id, 'sku' => 'S-'.$id, 'productType' => 4, 'published' => 20 === $id ? 0 : 1]);
        }

        foreach ([[10, 1], [10, 2], [12, 2], [20, 1], [30, 2], [40, 1]] as [$product, $shop]) {
            $this->connection->insert('tl_consho_product_shop', ['pid' => $product, 'shop' => $shop]);
        }
    }

    public function testWasAusDenProduktenGewordenIst(): void
    {
        self::assertSame([
            10 => ['variantOf' => null, 'inShop' => true],
            11 => ['variantOf' => 10, 'inShop' => true],
            12 => ['variantOf' => 10, 'inShop' => false],
            30 => ['variantOf' => null, 'inShop' => false],
        ], $this->reader()->states([1], [10, 11, 12, 30, 40, 99]));
        self::assertTrue($this->reader()->states([2], [12])[12]['inShop']);
        self::assertSame([true, true], array_column($this->reader()->states([1, 2], [12, 30]), 'inShop'));
        self::assertFalse($this->reader()->states([], [10])[10]['inShop']);
        self::assertSame([], $this->reader()->states([1], []));
    }

    /** A variant without an assignment of its own goes with its main product, and one with it never beyond. */
    public function testDieVarianteVerlaesstDenShopMitDemHauptprodukt(): void
    {
        $this->connection->delete('tl_consho_product_shop', ['pid' => 10, 'shop' => 2]);

        self::assertFalse($this->reader()->states([2], [11])[11]['inShop']);
        self::assertFalse($this->reader()->states([2], [12])[12]['inShop']);
        // One shop has the main product, the other only the assignment of the variant: neither carries it.
        self::assertFalse($this->reader()->states([1, 2], [12])[12]['inShop']);
    }

    public function testDieListenSeitenweise(): void
    {
        self::assertSame([10, 20], $this->reader()->ids(1, 0, 10));
        self::assertSame([10], $this->reader()->ids(1, 0, 1));
        self::assertSame([20], $this->reader()->ids(1, 10, 10));
        // What goes into a basket: the variant instead of its main product.
        // Whichever shop carries it, or none: the stock is one.
        $this->connection->delete('tl_consho_product_shop', ['pid' => 30]);
        self::assertSame([11, 12, 20, 30], $this->reader()->articles(0, 10));
        self::assertSame([12, 20], $this->reader()->articles(11, 2));
    }

    public function testDerRueckstandStehtAmHauptprodukt(): void
    {
        $this->connection->update('tl_consho_product', ['stockBackorder' => 1], ['id' => 10]);

        self::assertTrue($this->reader()->read(1, 10)['backorder']);
        self::assertFalse($this->reader()->read(1, 20)['backorder']);
    }

    public function testDasProduktMitVariantenPreisenUndSprachen(): void
    {
        $this->connection->update('tl_consho_product', ['weight' => '1.5000', 'gtin' => '4006381333931', 'start' => (string) self::NOW], ['id' => 10]);
        $this->connection->insert('tl_consho_translation', ['ptable' => 'tl_consho_product', 'pid' => 10, 'language' => 'en', 'title' => 'Rope &amp; 10']);
        $this->connection->insert('tl_consho_translation', ['ptable' => 'tl_consho_product', 'pid' => 10, 'language' => 'fr', 'title' => 'Corde']);
        $this->connection->insert('tl_consho_translation', ['ptable' => 'tl_consho_property_group', 'pid' => 10, 'language' => 'en', 'title' => 'Somebody']);
        $this->connection->insert('tl_consho_price', ['id' => 1, 'pid' => 10, 'tstamp' => self::NOW, 'currency' => 'EUR', 'net' => '10.9167', 'inputMode' => 'gross', 'inputCountry' => 'AT']);
        $this->connection->insert('tl_consho_price', ['id' => 2, 'pid' => 10, 'tstamp' => 0, 'currency' => 'EUR', 'net' => '1.0000']);
        $this->connection->insert('tl_consho_price', ['id' => 3, 'pid' => 11, 'tstamp' => self::NOW, 'currency' => 'EUR', 'net' => '9.0000', 'customerGroup' => 5, 'minQuantity' => '10.0000', 'validFrom' => self::NOW, 'validTo' => self::NOW + 60]);
        $this->connection->insert('tl_consho_property_group', ['id' => 1, 'title' => 'Farbe']);
        $this->connection->insert('tl_consho_property_option', ['id' => 7, 'pid' => 1, 'title' => 'Rot']);
        $this->connection->insert('tl_consho_product_option', ['pid' => 11, 'optionId' => 7]);

        $this->connection->insert('tl_consho_tax_class', ['id' => 6, 'title' => 'Normal &amp; voll']);
        $this->connection->update('tl_consho_product', ['taxClass' => 6], ['id' => 10]);

        $product = $this->reader()->read(1, 10);
        self::assertNotNull($product);
        self::assertSame(['de' => 'Seil & 10', 'en' => 'Rope & 10'], $product['title']);
        self::assertSame(['4006381333931', '1.5', null, '2023-11-14T22:13:20Z', null, 'physical'], [$product['gtin'], $product['weight'], $product['length'], $product['publishedFrom'], $product['publishedUntil'], $product['kind']]);
        self::assertSame([[
            'id' => 1, 'currency' => 'EUR', 'net' => '10.9167', 'enteredAs' => 'gross', 'enteredCountry' => 'AT', 'customerGroup' => null, 'minimumQuantity' => '1', 'validFrom' => null, 'validUntil' => null, 'subscriptionRule' => null,
        ]], $product['prices']);
        self::assertSame([['id' => 6, 'title' => 'Normal & voll'], null], [$product['taxClass'], $product['variants'][0]['taxClass']]);
        self::assertSame([11], array_column($product['variants'], 'id'), 'only the variants of this shop');
        self::assertSame([['property' => 'Farbe', 'value' => 'Rot']], $product['variants'][0]['options']);
        self::assertSame([null, '9.00', 5, '10', '2023-11-14T22:14:20Z'], [$product['variants'][0]['weight'], $product['variants'][0]['prices'][0]['net'], $product['variants'][0]['prices'][0]['customerGroup'], $product['variants'][0]['prices'][0]['minimumQuantity'], $product['variants'][0]['prices'][0]['validUntil']]);
    }

    public function testNurHauptprodukteDiesesShops(): void
    {
        self::assertNotNull($this->reader()->read(1, 20), 'unpublished counts');
        self::assertNull($this->reader()->read(1, 11), 'a variant is read with its main product');
        self::assertNull($this->reader()->read(1, 30));
        // Its variant is saved, the main product is not.
        $this->connection->insert('tl_consho_product', ['id' => 41, 'pid' => 40, 'tstamp' => self::NOW, 'title' => 'V', 'productType' => 4]);
        self::assertNull($this->reader()->read(1, 40));
        self::assertNull($this->reader()->read(1, 99));
    }

    private function reader(): ProductReader
    {
        return new ProductReader($this->connection, new ShopLanguages($this->connection));
    }
}
