<?php declare(strict_types=1);

namespace Webwerkwien\ContaoConshoBundle\Tests\Order;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use PHPUnit\Framework\TestCase;
use Webwerkwien\ContaoConshoBundle\Order\DeliveryStateCalculator;
use Webwerkwien\ContaoConshoBundle\Order\OrderAddressLock;
use Webwerkwien\ContaoConshoBundle\Order\OrderAddressRefusal;
use Webwerkwien\ContaoConshoBundle\Order\OrderBalanceReader;
use Webwerkwien\ContaoConshoBundle\Order\PaymentStateCalculator;
use Webwerkwien\ContaoConshoBundle\Tests\Dca\DcaSchema;
use Webwerkwien\ContaoConshoBundle\Tests\Withdrawal\WithdrawalSchema;

/**
 * What another system may correct on an order (block RA). The mask's side of
 * the same rule is in OrderAddressLockListenerTest.
 */
final class OrderAddressLockTest extends TestCase
{
    private const FIELDS = ['billingStreet', 'shippingStreet'];

    private Connection $connection;

    protected function setUp(): void
    {
        $this->connection = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
        WithdrawalSchema::create($this->connection);

        foreach (['tl_consho_document', 'tl_consho_delivery', 'tl_consho_order', 'tl_consho_order_status', 'tl_consho_order_item', 'tl_consho_payment', 'tl_consho_delivery_item'] as $table) {
            DcaSchema::create($this->connection, $table);
        }

        $this->connection->insert('tl_consho_order', ['id' => 5, 'orderNumber' => 'WEB-5', 'orderStatus' => 0, 'grandTotal' => '10.00']);
        $this->connection->insert('tl_consho_order_item', ['id' => 1, 'pid' => 5, 'lineType' => 'product', 'kind' => 'physical', 'quantity' => '1.0000']);
    }

    public function testOhneBelegSindBeideAdressenOffen(): void
    {
        self::assertSame([], $this->refusals([...OrderAddressLock::CUSTOMER_FIELDS, ...OrderAddressLock::SHIPPING_FIELDS]));
    }

    public function testLandEMailUndAllesAndereSindFest(): void
    {
        $fields = [...OrderAddressLock::FIXED_FIELDS, OrderAddressLock::REMAINDER_FIELD, 'grandTotal', 'orderStatus'];

        self::assertSame(array_fill_keys($fields, OrderAddressRefusal::FieldFixed), $this->refusals($fields));
    }

    public function testDieRechnungSperrtNurDenKunden(): void
    {
        $this->connection->insert('tl_consho_document', ['pid' => 5, 'type' => 'invoice', 'documentNumber' => 'R-1']);

        self::assertSame(['billingStreet' => OrderAddressRefusal::Invoiced], $this->refusals(self::FIELDS));
    }

    public function testDieLieferungSperrtNurDieLieferadresse(): void
    {
        $this->connection->insert('tl_consho_delivery', ['pid' => 5]);

        self::assertSame(['shippingStreet' => OrderAddressRefusal::Delivered], $this->refusals(self::FIELDS));
    }

    public function testOhneWareGibtEsKeineLieferadresse(): void
    {
        $this->connection->update('tl_consho_order_item', ['kind' => 'digital'], ['id' => 1]);

        self::assertSame(['shippingStreet' => OrderAddressRefusal::NoParcel], $this->refusals(self::FIELDS));
    }

    public function testEinSperrenderStatusSperrtBeides(): void
    {
        $this->connection->insert('tl_consho_order_status', ['id' => 3, 'title' => 'In Klärung', 'locksChanges' => 1]);
        $this->connection->update('tl_consho_order', ['orderStatus' => 3], ['id' => 5]);

        self::assertSame(array_fill_keys(self::FIELDS, OrderAddressRefusal::StatusHeld), $this->refusals(self::FIELDS));
    }

    /**
     * The other system still has the data; an order the shop has emptied, or
     * is about to, must not get them back.
     */
    public function testNachDemAnonymisierenUndMitLoeschwunschKommtNichtsMehrHerein(): void
    {
        $this->connection->update('tl_consho_order', ['erasureRequestedAt' => 1700000000], ['id' => 5]);
        self::assertSame(array_fill_keys(self::FIELDS, OrderAddressRefusal::ErasureRequested), $this->refusals(self::FIELDS));

        $this->connection->update('tl_consho_order', ['anonymizedAt' => 1700000000], ['id' => 5]);
        self::assertSame(array_fill_keys(self::FIELDS, OrderAddressRefusal::Anonymized), $this->refusals(self::FIELDS));
    }

    /**
     * @param list<string> $fields
     *
     * @return array<string, OrderAddressRefusal>
     */
    private function refusals(array $fields): array
    {
        $balances = new OrderBalanceReader($this->connection, new PaymentStateCalculator(), new DeliveryStateCalculator());

        return (new OrderAddressLock($this->connection, $balances))->refusalsFromOutside(5, $fields);
    }
}
