<?php declare(strict_types=1);

namespace Webwerkwien\ContaoConshoBundle\Tests\Stock;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use PHPUnit\Framework\TestCase;
use Webwerkwien\ContaoConshoBundle\Stock\StockRows;
use Webwerkwien\ContaoConshoBundle\Tests\Change\TrackedWritesFactory;
use Webwerkwien\ContaoConshoBundle\Tests\Dca\DcaSchema;

/**
 * Block G, G1: one stock row per article of a physical product with
 * "manage stock" — never deleted, only retired.
 */
class StockRowsTest extends TestCase
{
    private Connection $connection;

    protected function setUp(): void
    {
        $this->connection = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
        DcaSchema::create($this->connection, 'tl_consho_product');
        DcaSchema::create($this->connection, 'tl_consho_product_type');
        DcaSchema::create($this->connection, 'tl_consho_stock');
        $this->connection->insert('tl_consho_product_type', ['id' => 1, 'kind' => 'physical']);
        $this->connection->insert('tl_consho_product_type', ['id' => 2, 'kind' => 'digital']);
        $this->connection->insert('tl_consho_product', ['id' => 1, 'pid' => 0, 'productType' => 1, 'stockTracked' => 1]);
    }

    public function testEinProduktOhneVariantenIstSelbstDerArtikel(): void
    {
        $this->rows()->sync(1, 100);

        self::assertSame([[1, 1, 1]], $this->stock());
    }

    public function testMitVariantenHatJedeVarianteIhreZeile(): void
    {
        $this->connection->insert('tl_consho_product', ['id' => 2, 'pid' => 1]);
        $this->connection->insert('tl_consho_product', ['id' => 3, 'pid' => 1]);

        // From the variant just as from the main product.
        $this->rows()->sync(3, 100);

        self::assertSame([[2, 1, 1], [3, 1, 1]], $this->stock());
    }

    public function testKommenVariantenDazuWirdDasHauptproduktStillgelegt(): void
    {
        $this->rows()->sync(1, 100);
        $this->connection->insert('tl_consho_product', ['id' => 2, 'pid' => 1]);

        $this->rows()->sync(2, 101);

        self::assertSame([[1, 1, 0], [2, 1, 1]], $this->stock());
    }

    public function testAbgeschaltetBleibtDieZeileUndIhrBestand(): void
    {
        $this->rows()->sync(1, 100);
        $this->connection->update('tl_consho_stock', ['quantity' => '7.0000'], ['article' => 1]);
        $this->connection->update('tl_consho_product', ['stockTracked' => 0], ['id' => 1]);
        $this->rows()->sync(1, 101);

        self::assertSame([[1, 1, 0]], $this->stock());
        self::assertNull($this->rows()->activeRow(1));

        // Switched on again: the same row, the same stock.
        $this->connection->update('tl_consho_product', ['stockTracked' => 1], ['id' => 1]);
        $this->rows()->sync(1, 101);

        self::assertSame('7', rtrim(rtrim((string) $this->rows()->activeRow(1)['quantity'], '0'), '.'));
        self::assertSame(1, (int) $this->connection->fetchOne('SELECT COUNT(*) FROM tl_consho_stock'));
    }

    public function testZweimalInDerselbenSekundeLegtKeineZweiteZeileAn(): void
    {
        $this->rows()->sync(1, 100);
        $this->rows()->sync(1, 100);

        self::assertSame([[1, 1, 1]], $this->stock());
    }

    public function testDigitaleWareFuehrtKeinenBestand(): void
    {
        $this->connection->update('tl_consho_product', ['productType' => 2], ['id' => 1]);

        $this->rows()->sync(1, 100);

        self::assertSame([], $this->stock());
    }

    public function testOhneTypKoerperlich(): void
    {
        $this->connection->update('tl_consho_product', ['productType' => 0], ['id' => 1]);

        $this->rows()->sync(1, 100);

        self::assertSame([[1, 1, 1]], $this->stock());
    }

    public function testGeloeschtWirdStillgelegtSamtVarianten(): void
    {
        $this->connection->insert('tl_consho_product', ['id' => 2, 'pid' => 1]);
        $this->rows()->sync(1, 100);

        $this->rows()->deactivate(1, 101);

        self::assertSame([[2, 1, 0]], $this->stock());
    }

    /** Contao calls before it deletes: the variant is still in the table. */
    public function testWithoutItsLastVariantTheMainProductIsTheArticle(): void
    {
        $this->connection->insert('tl_consho_product', ['id' => 2, 'pid' => 1]);
        $this->connection->insert('tl_consho_product', ['id' => 3, 'pid' => 1]);
        $this->rows()->sync(1, 100);

        $this->rows()->deactivate(3, 101);
        self::assertSame([[2, 1, 1], [3, 1, 0]], $this->stock());
        $this->connection->delete('tl_consho_product', ['id' => 3]);

        $this->rows()->deactivate(2, 102);
        self::assertSame([[1, 1, 1], [2, 1, 0], [3, 1, 0]], $this->stock());

        // Brought back from the undo bin: the variant is the article again.
        $this->rows()->sync(2, 103);
        self::assertSame([[1, 1, 0], [2, 1, 1], [3, 1, 0]], $this->stock());
    }

    /** Row ids start at 60, so that an id taken for an article shows. */
    public function testTheChangeLogHasTheArticlesThatChanged(): void
    {
        $this->connection->insert('tl_consho_stock', ['id' => 60, 'article' => 99]);
        $this->connection->insert('tl_consho_product', ['id' => 2, 'pid' => 1]);
        $this->connection->insert('tl_consho_product', ['id' => 3, 'pid' => 1]);

        $this->rows()->sync(1, 100);
        self::assertSame(['stock 2 change', 'stock 3 change'], $this->logged());

        // A variant gone and a supplier: 3 retired, both with the new name.
        $this->connection->delete('tl_consho_product', ['id' => 3]);
        $this->connection->update('tl_consho_product', ['supplier' => 'Example Ltd'], ['id' => 1]);
        $this->rows()->sync(1, 101);
        self::assertSame(['stock 2 change', 'stock 2 change', 'stock 3 change', 'stock 3 change'], $this->logged());
        self::assertSame(['Example Ltd', 'Example Ltd'], $this->connection->fetchFirstColumn('SELECT supplier FROM tl_consho_stock WHERE main = 1'));
        self::assertSame([[2, 1, 1], [3, 1, 0], [99, 0, 0]], $this->stock());

        // 3 is retired already, whatever comes next.
        $this->rows()->sync(1, 102);
        self::assertSame(['stock 2 change'], $this->logged());
        $this->rows()->deactivate(1, 103);
        self::assertSame(['stock 2 change'], $this->logged());
    }

    /** Product 1 had one variant, 2, and is an article itself again. */
    public function testTheMainProductAVariantLeavesIsSyncedToo(): void
    {
        $this->connection->insert('tl_consho_product', ['id' => 2, 'pid' => 1]);
        $this->connection->insert('tl_consho_product', ['id' => 5, 'pid' => 0, 'productType' => 1, 'stockTracked' => 1]);
        $this->rows()->sync(1, 100);
        $this->rows()->sync(5, 100);
        self::assertSame([[2, 1, 1], [5, 5, 1]], $this->stock());
        $this->logged();

        $this->connection->update('tl_consho_product', ['pid' => 5], ['id' => 2]);
        $this->rows()->sync(2, 101);

        self::assertSame([[1, 1, 1], [2, 5, 1], [5, 5, 0]], $this->stock());
        self::assertEqualsCanonicalizing(['stock 1 change', 'stock 2 change', 'stock 5 change'], array_values(array_unique($this->logged())));
    }

    /** Nothing activates its row there, so nothing used to touch it. */
    public function testAVariantMovedToAProductWithoutStockIsRetired(): void
    {
        $this->connection->insert('tl_consho_product', ['id' => 2, 'pid' => 1]);
        $this->connection->insert('tl_consho_product', ['id' => 5, 'pid' => 0, 'productType' => 1, 'stockTracked' => 0]);
        $this->rows()->sync(1, 100);

        $this->connection->update('tl_consho_product', ['pid' => 5], ['id' => 2]);
        $this->rows()->sync(2, 101);

        self::assertSame([[1, 1, 1], [2, 5, 0]], $this->stock());
    }

    public function testAVariantMadeAProductWithoutStockIsRetired(): void
    {
        $this->connection->insert('tl_consho_product', ['id' => 2, 'pid' => 1, 'stockTracked' => 0]);
        $this->rows()->sync(1, 100);

        $this->connection->update('tl_consho_product', ['pid' => 0], ['id' => 2]);
        $this->rows()->sync(2, 101);

        self::assertSame([[1, 1, 1], [2, 2, 0]], $this->stock());
    }

    public function testAProductMadeAVariantTakesItsRowAlong(): void
    {
        $this->connection->insert('tl_consho_product', ['id' => 5, 'pid' => 0, 'productType' => 1, 'stockTracked' => 1]);
        $this->rows()->sync(5, 100);

        $this->connection->update('tl_consho_product', ['pid' => 1], ['id' => 5]);
        $this->rows()->sync(5, 101);

        self::assertSame([[5, 1, 1]], $this->stock());
    }

    /**
     * @return list<string> what was logged since the last time
     */
    private function logged(): array
    {
        $entries = TrackedWritesFactory::entries($this->connection);
        $this->connection->executeStatement('DELETE FROM tl_consho_change');

        return $entries;
    }

    private function rows(): StockRows
    {
        return new StockRows($this->connection, TrackedWritesFactory::create($this->connection));
    }

    /**
     * @return list<array{int, int, int}>
     */
    private function stock(): array
    {
        return array_map(
            static fn (array $row): array => [(int) $row['article'], (int) $row['main'], (int) $row['active']],
            $this->connection->fetchAllAssociative('SELECT article, main, active FROM tl_consho_stock ORDER BY article'),
        );
    }
}
