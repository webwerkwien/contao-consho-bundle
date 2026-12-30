<?php declare(strict_types=1);

namespace Webwerkwien\ContaoConshoBundle\Tests\Stock;

use Brick\Math\BigDecimal;
use Doctrine\DBAL\Connection;
use PHPUnit\Framework\TestCase;
use Webwerkwien\ContaoConshoBundle\Stock\ExternalStock;
use Webwerkwien\ContaoConshoBundle\Stock\ExternalStockRefusal;
use Webwerkwien\ContaoConshoBundle\Stock\ExternalStockRefused;
use Webwerkwien\ContaoConshoBundle\Stock\StockBooking;
use Webwerkwien\ContaoConshoBundle\Stock\StockReason;
use Webwerkwien\ContaoConshoBundle\Stock\StockRows;
use Webwerkwien\ContaoConshoBundle\Tests\Change\TrackedWritesFactory;
use Webwerkwien\ContaoConshoBundle\Tests\Dca\DcaSchema;
use Webwerkwien\ContaoConshoBundle\Tests\Dca\SqliteWithoutRowLocks;

final class ExternalStockTest extends TestCase
{
    private Connection $connection;

    protected function setUp(): void
    {
        $this->connection = SqliteWithoutRowLocks::connection();

        foreach (['tl_consho_product', 'tl_consho_product_type', 'tl_consho_stock', 'tl_consho_stock_movement'] as $table) {
            DcaSchema::create($this->connection, $table);
        }

        $this->connection->insert('tl_consho_product_type', ['id' => 1, 'kind' => 'physical']);
        $this->connection->insert('tl_consho_product', ['id' => 1, 'pid' => 0, 'productType' => 1, 'stockTracked' => 1]);
        $this->connection->insert('tl_consho_product', ['id' => 2, 'pid' => 0, 'productType' => 1, 'stockTracked' => 1]);
    }

    public function testEineAenderungNenntBestandUndBewegung(): void
    {
        $first = $this->stock()->adjust(1, BigDecimal::of('10'), 100);
        $second = $this->stock()->adjust(1, BigDecimal::of('-2.5'), 200);

        self::assertSame(['10.0000', '7.5000'], [$first->quantity, $second->quantity]);
        self::assertSame($first->movement + 1, $second->movement);
        self::assertSame(['external', 0], [
            $this->connection->fetchOne('SELECT reason FROM tl_consho_stock_movement WHERE id = ?', [$second->movement]),
            (int) $this->connection->fetchOne('SELECT user FROM tl_consho_stock_movement WHERE id = ?', [$second->movement]),
        ]);
        self::assertEquals([1 => $second], $this->stock()->figures([1, 2, 99]));
    }

    /**
     * 10 in stock, the other system reads it; the shop sells 3; the other
     * system reports 12 counted from what it had read: 9 are there, not 12.
     */
    public function testEineZaehlungBringtVerkaeufeSeitherNichtZurueck(): void
    {
        $known = $this->stock()->adjust(1, BigDecimal::of('10'), 100);
        $this->sell(1, 3);

        $figure = $this->stock()->counted(1, BigDecimal::of('12'), $known->movement, 300);

        self::assertSame('9.0000', $figure->quantity);
        self::assertSame('2.0000', StockBooking::scaled($this->connection->fetchOne('SELECT delta FROM tl_consho_stock_movement WHERE id = ?', [$figure->movement])));
    }

    public function testEineZaehlungVorJederBewegung(): void
    {
        self::assertSame('5.0000', $this->stock()->counted(1, BigDecimal::of('5'), 0, 100)->quantity);
    }

    /**
     * A system that keeps naming the movement it read first: its own bookings
     * are in its count already, only the shop's sale is not.
     */
    public function testEigeneBuchungenZaehlenNichtAlsSeither(): void
    {
        $this->stock()->counted(1, BigDecimal::of('5'), 0, 100);
        $this->sell(1, 1);

        self::assertSame('4.0000', $this->stock()->counted(1, BigDecimal::of('5'), 0, 200)->quantity);

        $this->stock()->adjust(1, BigDecimal::of('3'), 300);
        self::assertSame('7.0000', $this->stock()->counted(1, BigDecimal::of('8'), 0, 400)->quantity);
    }

    public function testStimmtDieZaehlungWirdNichtsGebucht(): void
    {
        $known = $this->stock()->adjust(1, BigDecimal::of('10'), 100);
        $changes = (int) $this->connection->fetchOne('SELECT COUNT(*) FROM tl_consho_change');

        self::assertEquals($known, $this->stock()->counted(1, BigDecimal::of('10'), $known->movement, 200));
        self::assertEquals($known, $this->stock()->adjust(1, BigDecimal::zero(), 200));
        self::assertSame(1, (int) $this->connection->fetchOne('SELECT COUNT(*) FROM tl_consho_stock_movement'));
        self::assertSame($changes, (int) $this->connection->fetchOne('SELECT COUNT(*) FROM tl_consho_change'), 'and nothing reported');
    }

    /** An article selling without stock: three are owed, and the count of the shelf stays zero. */
    public function testEineZaehlungBeiNegativemBestand(): void
    {
        $this->sell(1, 3);
        $known = $this->stock()->figures([1])[1];

        self::assertSame('-3.0000', $known->quantity);
        self::assertSame('0.0000', $this->stock()->counted(1, BigDecimal::zero(), $known->movement, 100)->quantity);
    }

    public function testEineFremdeOderUnbekannteBewegungWirdAbgelehnt(): void
    {
        $this->stock()->adjust(1, BigDecimal::of('10'), 100);
        $other = $this->stock()->adjust(2, BigDecimal::of('4'), 100);

        foreach ([$other->movement, 999, -1] as $movement) {
            $this->assertRefused(ExternalStockRefusal::UnknownMovement, fn () => $this->stock()->counted(1, BigDecimal::of('5'), $movement, 200));
        }

        self::assertSame('10.0000', $this->stock()->figures([1])[1]->quantity);
    }

    public function testArtikelOhneBestandWerdenAbgelehnt(): void
    {
        $this->connection->update('tl_consho_product', ['stockTracked' => 0], ['id' => 1]);
        $this->connection->insert('tl_consho_product', ['id' => 3, 'pid' => 2, 'title' => 'Variant']);

        foreach (['not tracked' => 1, 'has variants' => 2, 'unknown' => 99] as $article) {
            $this->assertRefused(ExternalStockRefusal::NoStock, fn () => $this->stock()->adjust($article, BigDecimal::one(), 100));
            $this->assertRefused(ExternalStockRefusal::NoStock, fn () => $this->stock()->counted($article, BigDecimal::one(), 0, 100));
        }

        self::assertSame('1.0000', $this->stock()->adjust(3, BigDecimal::one(), 100)->quantity);
    }

    public function testUnmoeglicheMengenWerdenAbgelehntStattGerundet(): void
    {
        $this->stock()->adjust(1, BigDecimal::of('999999'), 100);

        foreach (['0.00001', '1', '-1000000'] as $delta) {
            $this->assertRefused(ExternalStockRefusal::InvalidQuantity, fn () => $this->stock()->adjust(1, BigDecimal::of($delta), 200));
        }

        $this->assertRefused(ExternalStockRefusal::InvalidQuantity, fn () => $this->stock()->counted(2, BigDecimal::of('-1'), 0, 200));
        self::assertSame('999999.5000', $this->stock()->adjust(1, BigDecimal::of('0.50000'), 200)->quantity);
    }

    /** The lock itself only holds on MySQL; here, that it is asked for. */
    public function testBestandUndBewegungenWerdenGesperrtGelesen(): void
    {
        SqliteWithoutRowLocks::takeLocked();
        $this->stock()->counted(1, BigDecimal::of('5'), 0, 100);

        $tables = array_map(static fn (string $sql): string => (string) preg_replace('/^.* FROM (\w+) .*$/s', '$1', $sql), SqliteWithoutRowLocks::takeLocked());
        self::assertSame(['tl_consho_stock', 'tl_consho_stock_movement', 'tl_consho_stock_movement'], $tables);
    }

    private function assertRefused(ExternalStockRefusal $refusal, callable $call): void
    {
        try {
            $call();
        } catch (ExternalStockRefused $refused) {
            self::assertSame($refusal, $refused->refusal);

            return;
        }

        self::fail('Not refused: '.$refusal->value);
    }

    private function sell(int $article, int $quantity): void
    {
        $writes = TrackedWritesFactory::create($this->connection);
        (new StockRows($this->connection, $writes))->sync($article, 150);
        $id = (int) $this->connection->fetchOne('SELECT id FROM tl_consho_stock WHERE article = ?', [$article]);
        (new StockBooking($this->connection, $writes))->take($id, BigDecimal::of($quantity), true, StockReason::Order, 150, 7);
    }

    private function stock(): ExternalStock
    {
        $writes = TrackedWritesFactory::create($this->connection);

        return new ExternalStock($this->connection, new StockRows($this->connection, $writes), new StockBooking($this->connection, $writes));
    }
}
