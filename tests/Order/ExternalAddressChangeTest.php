<?php declare(strict_types=1);

namespace Webwerkwien\ContaoConshoBundle\Tests\Order;

use Contao\Versions;
use Doctrine\DBAL\Connection;
use PHPUnit\Framework\TestCase;
use Webwerkwien\ContaoConshoBundle\Change\OutsideVersion;
use Webwerkwien\ContaoConshoBundle\Change\TrackedWrites;
use Webwerkwien\ContaoConshoBundle\Order\DeliveryStateCalculator;
use Webwerkwien\ContaoConshoBundle\Order\ExternalAddressChange;
use Webwerkwien\ContaoConshoBundle\Order\ExternalAddressRefused;
use Webwerkwien\ContaoConshoBundle\Order\OrderAddressLock;
use Webwerkwien\ContaoConshoBundle\Order\OrderBalanceReader;
use Webwerkwien\ContaoConshoBundle\Order\PaymentStateCalculator;
use Webwerkwien\ContaoConshoBundle\Tests\Change\TrackedWritesFactory;
use Webwerkwien\ContaoConshoBundle\Tests\Dca\DcaSchema;
use Webwerkwien\ContaoConshoBundle\Tests\Dca\SqliteWithoutRowLocks;
use Webwerkwien\ContaoConshoBundle\Tests\Withdrawal\WithdrawalSchema;

/** An order's address corrected by another system (block RA). */
final class ExternalAddressChangeTest extends TestCase
{
    private Connection $connection;
    private int $versions = 0;

    protected function setUp(): void
    {
        $this->connection = SqliteWithoutRowLocks::connection();
        WithdrawalSchema::create($this->connection);

        foreach (['tl_consho_document', 'tl_consho_delivery', 'tl_consho_order', 'tl_consho_order_status', 'tl_consho_order_item', 'tl_consho_payment', 'tl_consho_delivery_item'] as $table) {
            DcaSchema::create($this->connection, $table);
        }

        $this->connection->insert('tl_consho_order', ['id' => 5, 'orderNumber' => 'WEB-5', 'grandTotal' => '10.00', 'billingStreet' => 'Alt 1', 'shippingStreet' => 'Alt 2', 'tstamp' => 1]);
        $this->connection->insert('tl_consho_order_item', ['id' => 1, 'pid' => 5, 'lineType' => 'product', 'kind' => 'physical', 'quantity' => '1.0000']);
    }

    public function testNurWasAndersIstWirdGeschrieben(): void
    {
        $writes = TrackedWritesFactory::create($this->connection);

        self::assertSame(['shippingStreet'], $this->change(['billingStreet' => 'Alt 1', 'shippingStreet' => ' Neu 2 '], $writes));
        self::assertSame(['Alt 1', 'Neu 2', 200], $this->order());
        self::assertSame(['order 5 change'], TrackedWritesFactory::entries($this->connection));
        self::assertSame(1, $this->versions);

        self::assertSame([], $this->change(['shippingStreet' => 'Neu 2'], $writes));
        self::assertSame(['order 5 change'], TrackedWritesFactory::entries($this->connection));
        self::assertSame(1, $this->versions, 'nothing changed, no version');
    }

    public function testEinAbgelehntesFeldHaeltAllesAuf(): void
    {
        $this->connection->insert('tl_consho_document', ['pid' => 5, 'type' => 'invoice', 'documentNumber' => 'R-1']);

        self::assertSame('billingStreet: invoiced', $this->refused(['billingStreet' => 'Neu 1', 'shippingStreet' => 'Neu 2']));
        self::assertSame('billingStreet: invoiced', $this->refused(['billingStreet' => '{{date}}']), 'the lock is the reason, whatever the text');
        self::assertSame('email: fieldFixed', $this->refused(['email' => 'x@example.org', 'shippingStreet' => 'Neu 2']));
    }

    public function testUngueltigerText(): void
    {
        foreach (['{{date}}', "Zwei\nZeilen", str_repeat('x', 256)] as $text) {
            self::assertSame('shippingStreet: invalidText', $this->refused(['shippingStreet' => $text]));
        }

        foreach (['billingPostal' => 32, 'shippingState' => 64, 'phone' => 64, 'shippingPhone' => 64, 'company' => 255] as $column => $length) {
            self::assertSame($column.': invalidText', $this->refused([$column => str_repeat('x', $length + 1)]));
            self::assertSame([$column], $this->change([$column => str_repeat('ä', $length)], TrackedWritesFactory::create($this->connection)));
            $this->connection->update('tl_consho_order', ['tstamp' => 1], ['id' => 5]);
        }
    }

    /**
     * @param array<string, string> $fields
     *
     * @return list<string>
     */
    private function change(array $fields, TrackedWrites $writes): array
    {
        $version = $this->createMock(Versions::class);
        $version->method('create')->willReturnCallback(function (): void { ++$this->versions; });
        $versions = $this->createMock(OutsideVersion::class);
        $versions->method('before')->with('tl_consho_order', 5, 'consho_order', 'API: ERP')->willReturn($version);

        $lock = new OrderAddressLock($this->connection, new OrderBalanceReader($this->connection, new PaymentStateCalculator(), new DeliveryStateCalculator()));

        return (new ExternalAddressChange($this->connection, $writes, $lock, $versions))->change(5, $fields, 'API: ERP', 200);
    }

    /**
     * @param array<string, string> $fields
     */
    private function refused(array $fields): string
    {
        $before = $this->order();
        $versions = $this->versions;

        try {
            $this->change($fields, TrackedWritesFactory::create($this->connection));
        } catch (ExternalAddressRefused $refused) {
            self::assertSame([$before, $versions], [$this->order(), $this->versions]);

            return $refused->getMessage();
        }

        self::fail('Not refused.');
    }

    /**
     * @return array{string, string, int}
     */
    private function order(): array
    {
        $row = $this->connection->fetchNumeric('SELECT billingStreet, shippingStreet, tstamp FROM tl_consho_order WHERE id = 5') ?: ['', '', 0];

        return [(string) $row[0], (string) $row[1], (int) $row[2]];
    }
}
