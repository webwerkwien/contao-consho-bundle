<?php declare(strict_types=1);

namespace Webwerkwien\ContaoConshoBundle\Tests\Stock;

use Brick\Math\BigDecimal;
use Contao\DataContainer;
use Doctrine\DBAL\Connection;
use PHPUnit\Framework\TestCase;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Webwerkwien\ContaoConshoBundle\EventListener\DataContainer\StockFieldsListener;
use Webwerkwien\ContaoConshoBundle\Stock\ExternalStock;
use Webwerkwien\ContaoConshoBundle\Stock\ManualStock;
use Webwerkwien\ContaoConshoBundle\Stock\PurchaseLists;
use Webwerkwien\ContaoConshoBundle\Stock\ShopLeadsStock;
use Webwerkwien\ContaoConshoBundle\Stock\StockBooking;
use Webwerkwien\ContaoConshoBundle\Stock\StockLeaderInterface;
use Webwerkwien\ContaoConshoBundle\Stock\StockLedElsewhere;
use Webwerkwien\ContaoConshoBundle\Stock\StockReason;
use Webwerkwien\ContaoConshoBundle\Stock\StockRows;
use Webwerkwien\ContaoConshoBundle\Tests\Change\TrackedWritesFactory;
use Webwerkwien\ContaoConshoBundle\Tests\Dca\DcaSchema;
use Webwerkwien\ContaoConshoBundle\Tests\Dca\SqliteWithoutRowLocks;

/**
 * Another system keeps the stock (block RA, StockLeaderInterface): what the
 * operator would do in both places is refused here, what the shop causes is
 * not.
 */
final class StockLedElsewhereTest extends TestCase
{
    private Connection $connection;

    protected function setUp(): void
    {
        $this->connection = SqliteWithoutRowLocks::connection();

        foreach (['tl_consho_product', 'tl_consho_product_type', 'tl_consho_stock', 'tl_consho_stock_movement', 'tl_consho_purchase_list', 'tl_consho_purchase_item'] as $table) {
            DcaSchema::create($this->connection, $table);
        }

        $this->connection->insert('tl_consho_product_type', ['id' => 1, 'kind' => 'physical']);
        $this->connection->insert('tl_consho_product', ['id' => 1, 'title' => 'Rope', 'productType' => 1, 'stockTracked' => 1, 'stockTarget' => '10.0000']);
        $this->rows()->sync(1, 100);

        $GLOBALS['TL_LANG'] = [];
        require __DIR__.'/../../contao/dca/tl_consho_product.php';
        $GLOBALS['TL_LANG']['tl_consho_product']['stockQuantity'] = ['Bestand', 'Hilfe'];
        $GLOBALS['TL_LANG']['tl_consho_product']['stockLedElsewhere'] = 'Den Bestand führt „%s“.';
    }

    protected function tearDown(): void
    {
        unset($GLOBALS['TL_DCA'], $GLOBALS['TL_LANG']);
    }

    public function testVonHandWirdNichtGebucht(): void
    {
        $stock = new ManualStock($this->rows(), $this->booking(), $this->leader());

        self::assertSame('0.0000', $stock->adjust(1, BigDecimal::zero(), 7, 200), 'nothing to book is no refusal');

        try {
            $stock->adjust(1, BigDecimal::of('5'), 7, 200);
            self::fail('Booked by hand.');
        } catch (StockLedElsewhere $refused) {
            self::assertSame('WAWI <1>', $refused->ledBy);
        }

        self::assertSame('0.0000', $this->quantity());
    }

    public function testDerWareneingangIstGesperrtAberDieListeLaesstSichAbschliessen(): void
    {
        $lists = new PurchaseLists($this->connection, $this->booking(), $this->leader());
        $listId = $lists->create([1 => '5'], 7, 1000);
        $item = (int) $lists->items($listId)[0]['id'];

        self::assertSame('ledElsewhere', $lists->receive($listId, [$item => '5'], [], 7, 2000));
        self::assertSame('0.0000', $this->quantity());
        self::assertSame('open', $this->connection->fetchOne('SELECT state FROM tl_consho_purchase_list WHERE id = ?', [$listId]));

        self::assertNull($lists->receive($listId, [$item => '0'], [$item => true], 7, 2001));
        self::assertSame('done', $this->connection->fetchOne('SELECT state FROM tl_consho_purchase_list WHERE id = ?', [$listId]));
    }

    public function testDasAndereSystemUndDerShopBuchenWeiter(): void
    {
        (new ExternalStock($this->connection, $this->rows(), $this->booking()))->adjust(1, BigDecimal::of('5'), 200);
        $this->booking()->take((int) $this->connection->fetchOne('SELECT id FROM tl_consho_stock'), BigDecimal::one(), false, StockReason::Order, 300, 7);

        self::assertSame('4.0000', $this->quantity());
    }

    public function testDieMaskeZeigtDenBestandNurAnUndNenntDasSystem(): void
    {
        foreach (['edit', 'editAll'] as $act) {
            unset($GLOBALS['TL_DCA']['tl_consho_product']['fields']['stockQuantity']['eval']['readonly']);
            $this->listener($act)->onLoad($this->dc());

            self::assertTrue($GLOBALS['TL_DCA']['tl_consho_product']['fields']['stockQuantity']['eval']['readonly'] ?? false, $act);
        }

        self::assertSame(['Bestand', 'Den Bestand führt „WAWI &lt;1&gt;“.'], $GLOBALS['TL_DCA']['tl_consho_product']['fields']['stockQuantity']['label']);
    }

    public function testFuehrtDerShopBleibtDasFeldOffen(): void
    {
        $this->listener('edit', new ShopLeadsStock())->onLoad($this->dc());

        self::assertArrayNotHasKey('readonly', $GLOBALS['TL_DCA']['tl_consho_product']['fields']['stockQuantity']['eval']);
    }

    public function testDasSpeichernSagtWerDenBestandFuehrt(): void
    {
        $this->expectExceptionObject(new \RuntimeException('Den Bestand führt „WAWI &lt;1&gt;“.'));

        $this->listener('edit')->saveQuantity('5', $this->dc());
    }

    private function listener(string $act, StockLeaderInterface|null $leader = null): StockFieldsListener
    {
        $leader ??= $this->leader();
        $requests = new RequestStack();
        $requests->push(new Request(['act' => $act], ['stockOpened' => '0']));

        return new StockFieldsListener($this->connection, TrackedWritesFactory::create($this->connection), $requests, $this->rows(), new ManualStock($this->rows(), $this->booking(), $leader), $this->createStub(Security::class), $leader);
    }

    private function leader(): StockLeaderInterface
    {
        return new class implements StockLeaderInterface {
            public function ledBy(): string
            {
                return 'WAWI <1>';
            }
        };
    }

    private function dc(): DataContainer
    {
        $dc = $this->createStub(DataContainer::class);
        $dc->method('__get')->willReturnCallback(static fn (string $key): mixed => ['id' => 1, 'inputName' => 'stockQuantity'][$key] ?? null);

        return $dc;
    }

    private function rows(): StockRows
    {
        return new StockRows($this->connection, TrackedWritesFactory::create($this->connection));
    }

    private function booking(): StockBooking
    {
        return new StockBooking($this->connection, TrackedWritesFactory::create($this->connection));
    }

    private function quantity(): string
    {
        return StockBooking::scaled($this->connection->fetchOne('SELECT quantity FROM tl_consho_stock WHERE article = 1'));
    }
}
