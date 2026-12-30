<?php declare(strict_types=1);

namespace Webwerkwien\ContaoConshoBundle\Tests\Order;

use Doctrine\DBAL\Connection;
use PHPUnit\Framework\TestCase;
use Webwerkwien\ContaoConshoBundle\Order\DbalOrderStatusRepository;
use Webwerkwien\ContaoConshoBundle\Order\DbalPaymentChangeRepository;
use Webwerkwien\ContaoConshoBundle\Order\DeliveryContents;
use Webwerkwien\ContaoConshoBundle\Order\DeliveryReport;
use Webwerkwien\ContaoConshoBundle\Order\DeliveryReported;
use Webwerkwien\ContaoConshoBundle\Order\DeliveryStateCalculator;
use Webwerkwien\ContaoConshoBundle\Order\ExternalShipment;
use Webwerkwien\ContaoConshoBundle\Order\ExternalShipmentRefusal;
use Webwerkwien\ContaoConshoBundle\Order\ExternalShipmentRefused;
use Webwerkwien\ContaoConshoBundle\Order\OrderBalanceReader;
use Webwerkwien\ContaoConshoBundle\Order\PaymentStateCalculator;
use Webwerkwien\ContaoConshoBundle\Payment\CashOnDeliveryHandler;
use Webwerkwien\ContaoConshoBundle\Payment\InvoicePaymentHandler;
use Webwerkwien\ContaoConshoBundle\Payment\PrepaymentHandler;
use Webwerkwien\ContaoConshoBundle\Tests\Change\TrackedWritesFactory;
use Webwerkwien\ContaoConshoBundle\Tests\Dca\DcaSchema;
use Webwerkwien\ContaoConshoBundle\Tests\Dca\SqliteWithoutRowLocks;
use Webwerkwien\ContaoConshoBundle\Tests\Withdrawal\WithdrawalSchema;

/**
 * A shipment reported from outside (block RA). What the report itself does —
 * invoice, status, mail — is in DeliveryReportedTest.
 */
final class ExternalShipmentTest extends TestCase
{
    private const NOW = 1700000000;

    private Connection $connection;

    /** What the report answers; null: it reports. */
    private DeliveryReport|null $refusal = null;

    protected function setUp(): void
    {
        $this->connection = SqliteWithoutRowLocks::connection();
        WithdrawalSchema::create($this->connection);

        foreach (['order', 'order_status', 'order_item', 'payment', 'payment_method', 'delivery', 'delivery_item', 'document'] as $table) {
            DcaSchema::create($this->connection, 'tl_consho_'.$table);
        }

        foreach ([1 => PrepaymentHandler::getType(), 2 => InvoicePaymentHandler::getType(), 3 => CashOnDeliveryHandler::getType(), 4 => 'paypal'] as $id => $type) {
            $this->connection->insert('tl_consho_payment_method', ['id' => $id, 'type' => $type]);
        }

        // Paid by prepayment: three ropes, a course (digital), the parcel.
        $this->connection->insert('tl_consho_order', ['id' => 5, 'shop' => 1, 'orderNumber' => 'WEB-5', 'createdAt' => self::NOW - 5 * 86400, 'grandTotal' => '60.00', 'paymentMethod' => 1]);
        $this->connection->insert('tl_consho_order_item', ['id' => 1, 'pid' => 5, 'lineType' => 'product', 'kind' => 'physical', 'quantity' => '3.0000']);
        $this->connection->insert('tl_consho_order_item', ['id' => 2, 'pid' => 5, 'lineType' => 'product', 'kind' => 'digital', 'quantity' => '1.0000']);
        $this->connection->insert('tl_consho_order_item', ['id' => 3, 'pid' => 5, 'lineType' => 'shipping', 'kind' => '', 'quantity' => '1.0000']);
        $this->connection->insert('tl_consho_payment', ['id' => 1, 'pid' => 5, 'tstamp' => 1, 'amount' => '60.00']);
    }

    public function testLegtDieLieferungAnUndMeldetSieEinmal(): void
    {
        $shipment = $this->shipment();
        $id = $shipment->create(5, [1 => '2'], ' Post & Co ', 'TR-1', self::NOW - 3600, self::NOW);

        self::assertSame([5, self::NOW - 3600, 'Post & Co', 'TR-1', null, 0], $this->delivery($id));
        self::assertSame([1 => '2'], array_map(static fn ($v): string => (string) (int) $v, $this->connection->fetchAllKeyValue('SELECT orderItem, quantity FROM tl_consho_delivery_item WHERE pid = ?', [$id])));

        self::assertSame('reported', $shipment->report($id, self::NOW)->outcome);
        // Interrupted and called again with the id the caller kept.
        self::assertSame('alreadyReported', $shipment->report($id, self::NOW)->outcome);
        self::assertSame(1, (int) $this->connection->fetchOne('SELECT COUNT(*) FROM tl_consho_delivery'));
    }

    public function testOhnePositionenGehtAllesOffeneMitOhneDigitales(): void
    {
        $id = $this->shipment()->create(5, null, '', '', null, self::NOW);

        self::assertSame([1], array_map('intval', $this->connection->fetchFirstColumn('SELECT orderItem FROM tl_consho_delivery_item WHERE pid = ?', [$id])));
        self::assertSame(self::NOW, $this->delivery($id)[1]);
        // Now it sits in a draft: there is something open, but nothing free.
        $this->assertRefused(ExternalShipmentRefusal::Planned, null);

        $this->shipment()->report($id, self::NOW);
        $this->assertRefused(ExternalShipmentRefusal::NothingToShip, null);
    }

    /**
     * @return iterable<string, array{ExternalShipmentRefusal, callable(Connection): mixed}>
     */
    public static function sperren(): iterable
    {
        yield 'storniert' => [ExternalShipmentRefusal::Cancelled, static fn (Connection $c) => $c->update('tl_consho_order', ['cancelledAt' => 1], ['id' => 5])];
        yield 'anonymisiert' => [ExternalShipmentRefusal::Anonymized, static fn (Connection $c) => $c->update('tl_consho_order', ['anonymizedAt' => 1], ['id' => 5])];
        yield 'Status sperrt' => [ExternalShipmentRefusal::StatusHeld, static function (Connection $c): void {
            $c->insert('tl_consho_order_status', ['id' => 9, 'title' => 'In Klärung', 'locksChanges' => 1]);
            $c->update('tl_consho_order', ['orderStatus' => 9], ['id' => 5]);
        }];
        yield 'Widerruf offen' => [ExternalShipmentRefusal::WithdrawalOpen, static fn (Connection $c) => $c->insert('tl_consho_withdrawal', ['pid' => 5, 'state' => 'received'])];
        yield 'nichts bezahlt' => [ExternalShipmentRefusal::Unpaid, static fn (Connection $c) => $c->delete('tl_consho_payment', ['id' => 1])];
        yield 'zu wenig bezahlt' => [ExternalShipmentRefusal::Unpaid, static fn (Connection $c) => $c->update('tl_consho_payment', ['amount' => '59.99'], ['id' => 1])];
        yield 'PayPal offen' => [ExternalShipmentRefusal::Unpaid, static function (Connection $c): void {
            $c->delete('tl_consho_payment', ['id' => 1]);
            $c->update('tl_consho_order', ['paymentMethod' => 4], ['id' => 5]);
        }];
        yield 'Zahlungsart gelöscht' => [ExternalShipmentRefusal::Unpaid, static function (Connection $c): void {
            $c->delete('tl_consho_payment', ['id' => 1]);
            $c->update('tl_consho_order', ['paymentMethod' => 77], ['id' => 5]);
        }];
    }

    /**
     * @dataProvider sperren
     */
    public function testGesperrteBestellungenWerdenAbgelehnt(ExternalShipmentRefusal $refusal, callable $change): void
    {
        $change($this->connection);

        $this->assertRefused($refusal, [1 => '1']);
    }

    /**
     * @testWith [2]
     *           [3]
     */
    public function testRechnungUndNachnahmeGehenUnbezahltHinaus(int $method): void
    {
        $this->connection->delete('tl_consho_payment', ['id' => 1]);
        $this->connection->update('tl_consho_order', ['paymentMethod' => $method], ['id' => 5]);

        self::assertGreaterThan(0, $this->shipment()->create(5, [1 => '1'], '', '', null, self::NOW));
    }

    public function testEinEntschiedenerWiderrufSperrtNicht(): void
    {
        $this->connection->insert('tl_consho_withdrawal', ['pid' => 5, 'state' => 'rejected']);

        self::assertGreaterThan(0, $this->shipment()->create(5, [1 => '1'], '', '', null, self::NOW));
    }

    public function testPositionenUndMengenWerdenGeprueft(): void
    {
        $this->assertRefused(ExternalShipmentRefusal::NothingToShip, []);

        foreach ([2, 3, 99] as $item) {
            $this->assertRefused(ExternalShipmentRefusal::NotGoods, [$item => '1'], [$item]);
        }

        foreach (['0', '-1', 'x', '', '0.00001'] as $quantity) {
            $this->assertRefused(ExternalShipmentRefusal::InvalidQuantity, [1 => $quantity], [1]);
        }

        $this->assertRefused(ExternalShipmentRefusal::TooMuch, [1 => '3.5'], [1]);

        // Two are in a delivery the operator prepared.
        $this->connection->insert('tl_consho_delivery', ['id' => 40, 'pid' => 5]);
        $this->connection->insert('tl_consho_delivery_item', ['pid' => 40, 'orderItem' => 1, 'quantity' => '2.0000']);
        $this->assertRefused(ExternalShipmentRefusal::Planned, [1 => '2'], [1]);
        self::assertGreaterThan(40, $this->shipment()->create(5, [1 => '1.0'], '', '', null, self::NOW));
    }

    public function testDatumUndTexte(): void
    {
        $refused = function (ExternalShipmentRefusal $refusal, string $carrier, string $tracking, int|null $at): void {
            try {
                $this->shipment()->create(5, [1 => '1'], $carrier, $tracking, $at, self::NOW);
                self::fail('Not refused.');
            } catch (ExternalShipmentRefused $e) {
                self::assertSame($refusal, $e->refusal);
            }
        };

        $refused(ExternalShipmentRefusal::InvalidDate, '', '', self::NOW + 2 * 86400);
        $refused(ExternalShipmentRefusal::InvalidDate, '', '', self::NOW - 7 * 86400);
        $refused(ExternalShipmentRefusal::InvalidText, str_repeat('ü', 65), '', null);
        $refused(ExternalShipmentRefusal::InvalidText, '', str_repeat('1', 129), null);
        $refused(ExternalShipmentRefusal::InvalidText, '{{date}}', '', null);
        $refused(ExternalShipmentRefusal::InvalidText, '', '{{date}}', null);
        $refused(ExternalShipmentRefusal::InvalidText, "Post\nX", '', null);
        $refused(ExternalShipmentRefusal::InvalidText, '', "1\0002", null);
        self::assertGreaterThan(0, $this->shipment()->create(5, [1 => '1'], str_repeat('ü', 64), str_repeat('1', 128), null, self::NOW));
    }

    public function testUnbekannteBestellung(): void
    {
        $this->expectExceptionObject(new ExternalShipmentRefused(ExternalShipmentRefusal::UnknownOrder));

        $this->shipment()->create(77, null, '', '', null, self::NOW);
    }

    /**
     * Allowed at create(), and then cancelled, withdrawn, paid back …: the
     * second step may come hours later.
     *
     * @dataProvider sperren
     */
    public function testZwischenDenSchrittenGesperrtGehtNichtsHinaus(ExternalShipmentRefusal $refusal, callable $change): void
    {
        $id = $this->shipment()->create(5, [1 => '1'], '', '', null, self::NOW);
        $change($this->connection);

        try {
            $this->shipment()->report($id, self::NOW);
            self::fail('Reported.');
        } catch (ExternalShipmentRefused $refused) {
            self::assertSame($refusal, $refused->refusal);
        }

        self::assertSame(0, (int) $this->connection->fetchOne('SELECT COUNT(*) FROM tl_consho_delivery'));
        self::assertSame(0, (int) $this->connection->fetchOne('SELECT COUNT(*) FROM tl_consho_delivery_item'));
    }

    /** Written as a plain decimal, whatever number BigDecimal reads. */
    public function testMengenWerdenAlsDezimalzahlGespeichert(): void
    {
        $id = $this->shipment()->create(5, [1 => '3/2'], '', '', null, self::NOW);

        self::assertSame('1.5', (string) $this->connection->fetchOne('SELECT quantity FROM tl_consho_delivery_item WHERE pid = ?', [$id]));
    }

    /** Refused by the report itself: the quantities must not stay taken. */
    public function testLehntDieMeldungAbVerschwindetDerEntwurf(): void
    {
        $id = $this->shipment()->create(5, [1 => '3'], '', '', null, self::NOW);
        $this->refusal = DeliveryReport::tooMuch(['Seil']);

        self::assertSame('tooMuch', $this->shipment()->report($id, self::NOW)->outcome);
        self::assertSame([0, 0], [
            (int) $this->connection->fetchOne('SELECT COUNT(*) FROM tl_consho_delivery'),
            (int) $this->connection->fetchOne('SELECT COUNT(*) FROM tl_consho_delivery_item'),
        ]);
    }

    /** The answer was a refusal, but by then somebody reported it in the back end. */
    public function testEineInzwischenGemeldeteLieferungBleibt(): void
    {
        $id = $this->shipment()->create(5, [1 => '3'], '', '', null, self::NOW);
        $this->connection->update('tl_consho_delivery', ['reportedAt' => self::NOW], ['id' => $id]);
        $this->refusal = DeliveryReport::tooMuch(['Seil']);

        $this->shipment()->report($id, self::NOW);

        self::assertSame(1, (int) $this->connection->fetchOne('SELECT COUNT(*) FROM tl_consho_delivery'));
    }

    /**
     * @param array<int, string>|null $items
     * @param list<int>               $named
     */
    private function assertRefused(ExternalShipmentRefusal $refusal, array|null $items, array $named = []): void
    {
        $before = (int) $this->connection->fetchOne('SELECT COUNT(*) FROM tl_consho_delivery');

        try {
            $this->shipment()->create(5, $items, '', '', null, self::NOW);
        } catch (ExternalShipmentRefused $refused) {
            self::assertSame([$refusal, $named], [$refused->refusal, $refused->items]);
            self::assertSame($before, (int) $this->connection->fetchOne('SELECT COUNT(*) FROM tl_consho_delivery'));

            return;
        }

        self::fail('Not refused: '.$refusal->value);
    }

    /**
     * @return array{int, int, string, string, int|null, int}
     */
    private function delivery(int $id): array
    {
        $row = $this->connection->fetchAssociative('SELECT * FROM tl_consho_delivery WHERE id = ?', [$id]);
        self::assertIsArray($row);

        return [(int) $row['pid'], (int) $row['shippedAt'], (string) $row['carrier'], (string) $row['trackingNumber'], null === $row['reportedAt'] ? null : (int) $row['reportedAt'], (int) $row['complaint']];
    }

    private function shipment(): ExternalShipment
    {
        $writes = TrackedWritesFactory::create($this->connection);
        $balances = new OrderBalanceReader($this->connection, new PaymentStateCalculator(), new DeliveryStateCalculator());

        $reported = $this->createStub(DeliveryReported::class);
        $reported->method('report')->willReturnCallback(function (int $id, int $now, bool $mail, \Closure $check): DeliveryReport {
            // As the real one (DeliveryReportedTest): not for a reported delivery.
            if (false !== $this->connection->fetchOne('SELECT id FROM tl_consho_delivery WHERE id = ? AND reportedAt IS NULL', [$id])) {
                $check(array_map(strval(...), $this->connection->fetchAssociative('SELECT * FROM tl_consho_order WHERE id = 5') ?: []));
            }

            if (null !== $this->refusal) {
                return $this->refusal;
            }

            return 1 === (int) $this->connection->executeStatement('UPDATE tl_consho_delivery SET reportedAt = ? WHERE id = ? AND reportedAt IS NULL', [$now, $id])
                ? DeliveryReport::reported(true)
                : DeliveryReport::alreadyReported();
        });

        return new ExternalShipment($this->connection, $writes, new DbalPaymentChangeRepository($this->connection, $writes), $balances, new DbalOrderStatusRepository($this->connection), new DeliveryContents($this->connection, $writes, $balances), $reported);
    }
}
