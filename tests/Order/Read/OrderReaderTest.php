<?php declare(strict_types=1);

namespace Webwerkwien\ContaoConshoBundle\Tests\Order\Read;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use PHPUnit\Framework\TestCase;
use Webwerkwien\ContaoConshoBundle\Order\DeliveryStateCalculator;
use Webwerkwien\ContaoConshoBundle\Order\OrderBalanceReader;
use Webwerkwien\ContaoConshoBundle\Order\PaymentStateCalculator;
use Webwerkwien\ContaoConshoBundle\Order\Read\OrderReader;
use Webwerkwien\ContaoConshoBundle\Privacy\OrderAnonymizer;
use Webwerkwien\ContaoConshoBundle\Tests\Dca\DcaSchema;
use Webwerkwien\ContaoConshoBundle\Tests\Withdrawal\WithdrawalSchema;

final class OrderReaderTest extends TestCase
{
    /** 2023-11-14T22:13:20Z */
    private const NOW = 1700000000;

    private Connection $connection;

    protected function setUp(): void
    {
        $this->connection = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
        WithdrawalSchema::create($this->connection);

        foreach (['order', 'order_status', 'order_item', 'payment', 'delivery', 'delivery_item', 'document', 'withdrawal', 'withdrawal_item', 'complaint', 'complaint_item'] as $table) {
            DcaSchema::create($this->connection, 'tl_consho_'.$table);
        }

        $this->connection->insert('tl_consho_order_status', ['id' => 2, 'title' => 'Bezahlt &amp; offen', 'isPaid' => 1]);
        $this->connection->insert('tl_consho_order', [
            'id' => 5, 'tstamp' => self::NOW, 'shop' => 1, 'orderNumber' => 'WEB-5', 'orderStatus' => 2, 'createdAt' => self::NOW, 'member' => 7,
            'currency' => 'EUR', 'netTotal' => '20.0000', 'taxTotal' => '4.0000', 'grandTotal' => '24.0000', 'billingCountry' => 'AT', 'shippingCountry' => 'DE',
        ] + array_combine(OrderAnonymizer::ORDER_FIELDS, array_map(static fn (string $field): string => 'P-'.$field, OrderAnonymizer::ORDER_FIELDS)));
        $this->connection->insert('tl_consho_order_item', [
            'id' => 1, 'pid' => 5, 'sorting' => 1, 'lineType' => 'product', 'kind' => 'physical', 'product' => 30, 'sku' => 'A-1', 'productName' => 'Seil &amp; Haken',
            'quantity' => '3.0000', 'unitPrice' => '6.6667', 'lineTotal' => '20.0000', 'taxAmount' => '4.0000', 'taxRate' => '20.0000', 'taxCountry' => 'AT',
        ]);
        $this->connection->insert('tl_consho_payment', ['id' => 9, 'pid' => 5, 'tstamp' => self::NOW, 'receivedAt' => self::NOW, 'amount' => '24.0000', 'method' => 'prepayment', 'reference' => 'P-reference']);
        $this->connection->insert('tl_consho_delivery', ['id' => 4, 'pid' => 5, 'tstamp' => self::NOW, 'shippedAt' => self::NOW, 'reportedAt' => self::NOW, 'carrier' => 'Post', 'trackingNumber' => 'P-tracking']);
        $this->connection->insert('tl_consho_delivery_item', ['pid' => 4, 'orderItem' => 1, 'quantity' => '1.0000']);
        $this->connection->insert('tl_consho_withdrawal', ['id' => 11, 'pid' => 5, 'tstamp' => self::NOW, 'number' => 'W-1', 'name' => 'P-name', 'email' => 'P-mail', 'message' => 'P-message', 'part' => 'P-part', 'reason' => 'P-reason', 'state' => 'received']);
        $this->connection->insert('tl_consho_withdrawal_item', ['pid' => 11, 'orderItem' => 1, 'quantity' => '1.0000']);
        $this->connection->insert('tl_consho_complaint', ['id' => 12, 'pid' => 5, 'tstamp' => self::NOW, 'number' => 'B-1', 'note' => 'P-note', 'rejectReason' => 'P-reject', 'state' => 'open']);
        $this->connection->insert('tl_consho_complaint_item', ['pid' => 12, 'orderItem' => 1, 'quantity' => '1.0000', 'defect' => 'P-defect']);
        $this->connection->insert('tl_consho_document', ['id' => 13, 'pid' => 5, 'tstamp' => self::NOW, 'type' => 'invoice', 'documentNumber' => 'R-1', 'issuedAt' => self::NOW, 'payload' => '{"order":{"lastname":"P-payload"}}']);
    }

    public function testDieBestellungMitAllemWasDazugehoert(): void
    {
        $order = $this->read(true);

        self::assertSame('WEB-5', $order['number']);
        self::assertSame('2023-11-14T22:13:20Z', $order['createdAt']);
        self::assertSame(['id' => 2, 'title' => 'Bezahlt & offen', 'paid' => true, 'shipped' => false, 'cancelled' => false, 'completed' => false, 'locked' => false], $order['status']);
        self::assertSame('24.00', $order['grandTotal']);
        self::assertSame(['claim' => '24.00', 'paid' => '24.00', 'outstanding' => '0.00', 'paymentState' => 'paid', 'deliveryState' => 'partial'], $order['balance']);
        self::assertSame([
            'id' => 1, 'type' => 'product', 'kind' => 'physical', 'article' => 30, 'sku' => 'A-1', 'name' => 'Seil & Haken', 'quantity' => '3', 'open' => '2',
            'unitPrice' => '6.6667', 'lineTotal' => '20.00', 'taxAmount' => '4.00', 'taxRate' => '20', 'taxCountry' => 'AT', 'performedAt' => null,
        ], $order['items'][0]);
        self::assertSame([['item' => 1, 'quantity' => '1']], $order['deliveries'][0]['items']);
        self::assertSame('P-tracking', $order['deliveries'][0]['trackingNumber']);
        self::assertSame('P-reference', $order['payments'][0]['reference']);
        self::assertSame(['W-1', 'received', '1'], [$order['withdrawals'][0]['number'], $order['withdrawals'][0]['state'], $order['withdrawals'][0]['items'][0]['quantity']]);
        self::assertSame(['B-1', 'open', '1'], [$order['complaints'][0]['number'], $order['complaints'][0]['state'], $order['complaints'][0]['items'][0]['quantity']]);
        self::assertSame(['invoice', 'R-1'], [$order['documents'][0]['type'], $order['documents'][0]['number']]);
        self::assertSame([7, 'P-email', 'P-billingStreet', 'P-shippingStreet'], [$order['customer']['id'], $order['customer']['email'], $order['customer']['billing']['street'], $order['customer']['shipping']['street']]);
    }

    /**
     * A personal column added to the order later has to be placed here
     * deliberately, not to slip out or be forgotten.
     */
    public function testJedesPersonenfeldIstZugeordnet(): void
    {
        $known = [...array_values(OrderReader::CUSTOMER_FIELDS), ...array_values(OrderReader::BILLING_FIELDS), ...array_values(OrderReader::SHIPPING_FIELDS), ...OrderReader::WITHHELD_FIELDS];
        $personal = OrderAnonymizer::ORDER_FIELDS;
        sort($known);
        sort($personal);

        self::assertSame($personal, $known);
    }

    /** Every personal value in the fixture starts with "P-". */
    public function testOhneFreigabeFehltJedePersonenangabe(): void
    {
        $order = $this->read(false);

        self::assertSame(OrderReader::NOT_GRANTED, $order['customerData']);
        self::assertStringNotContainsString('P-', (string) json_encode($order));
        self::assertArrayNotHasKey('customer', $order);
        self::assertArrayNotHasKey('trackingNumber', $order['deliveries'][0]);
        self::assertArrayNotHasKey('reference', $order['payments'][0]);
    }

    /** Absent, not empty: an empty name would overwrite the one the other system holds. */
    public function testNachDemAnonymisierenFehlenDieAngabenAuchMitFreigabe(): void
    {
        $this->connection->update('tl_consho_order', ['anonymizedAt' => self::NOW], ['id' => 5]);

        $order = $this->read(true);

        self::assertSame(OrderReader::ANONYMIZED, $order['customerData']);
        self::assertSame('2023-11-14T22:13:20Z', $order['anonymizedAt']);
        self::assertStringNotContainsString('P-', (string) json_encode($order));
        self::assertArrayNotHasKey('customer', $order);
        self::assertArrayNotHasKey('trackingNumber', $order['deliveries'][0]);
        self::assertArrayNotHasKey('reference', $order['payments'][0]);
    }

    public function testEinLoeschwunschWirdGenanntUndDieDatenSindNochDa(): void
    {
        $this->connection->update('tl_consho_order', ['erasureRequestedAt' => self::NOW], ['id' => 5]);

        $order = $this->read(true);

        self::assertSame('2023-11-14T22:13:20Z', $order['erasureRequestedAt']);
        self::assertSame(OrderReader::GRANTED, $order['customerData']);
    }

    /** What customer and operator wrote, the date of birth and the VIES name stay in the shop. */
    public function testFreitexteUndGeburtsdatumGehenNieHinaus(): void
    {
        $answer = (string) json_encode($this->read(true));

        foreach (['name', 'mail', 'message', 'part', 'reason', 'note', 'reject', 'defect', 'payload', 'dateOfBirth', 'vatIdName'] as $value) {
            self::assertStringNotContainsString('"P-'.$value.'"', $answer);
        }
    }

    public function testNieGespeicherteEntwuerfeFehlen(): void
    {
        foreach (['payment', 'delivery', 'withdrawal', 'complaint'] as $table) {
            $this->connection->insert('tl_consho_'.$table, ['id' => 99, 'pid' => 5, 'tstamp' => 0]);
        }

        $order = $this->read(true);

        self::assertSame([[9], [4], [11], [12]], array_map(
            static fn (string $kind): array => array_column($order[$kind], 'id'),
            ['payments', 'deliveries', 'withdrawals', 'complaints'],
        ));
    }

    public function testNurEineUebernommeneBestellungNenntIhreHerkunft(): void
    {
        self::assertNull($this->read(true)['import']);

        $this->connection->update('tl_consho_order', ['origin' => '{"via":"import","source":"oldshop","reference":"4711","invoiceNumber":"A-9","invoiceFile":"files/a.pdf"}'], ['id' => 5]);
        self::assertSame(['source' => 'oldshop', 'reference' => '4711', 'invoiceNumber' => 'A-9'], $this->read(true)['import']);

        $this->connection->update('tl_consho_order', ['origin' => '{"via":"connect"}'], ['id' => 5]);
        self::assertNull($this->read(true)['import']);
    }

    public function testDieListeGiltFuerEinenShopUndGehtDerReiheNach(): void
    {
        $this->connection->insert('tl_consho_order', ['id' => 6, 'shop' => 2, 'orderNumber' => 'WEB-5']);
        $this->connection->insert('tl_consho_order', ['id' => 8, 'shop' => 1, 'orderNumber' => 'WEB-8']);
        $this->connection->insert('tl_consho_order', ['id' => 9, 'shop' => 1, 'orderNumber' => 'WEB-9']);
        $reader = $this->reader();

        self::assertSame([5, 8], $reader->ids([1], 0, 2));
        self::assertSame([9], $reader->ids([1], 8, 2));
        self::assertSame([5, 6, 8], $reader->ids([1, 2], 0, 3));
        self::assertSame([], $reader->ids([], 0, 3));
        self::assertSame([5], $reader->idsOfNumber([1], 'WEB-5', 0, 9));
        self::assertSame([[5], [6]], [$reader->idsOfNumber([1, 2], 'WEB-5', 0, 1), $reader->idsOfNumber([1, 2], 'WEB-5', 5, 1)]);
        self::assertSame([5, 6], $reader->idsOfNumber([1, 2], 'WEB-5', 0, 9), 'a number is unique within a shop only');
        self::assertSame([], $reader->idsOfNumber([2], 'WEB-8', 0, 9));
        self::assertNull($reader->read(77, true));
    }

    /**
     * MySQL hands back "3.0000", SQLite 3 — normalised here directly.
     *
     * @dataProvider zahlen
     */
    public function testBetraegeUndMengen(mixed $value, string $amount, string $quantity): void
    {
        self::assertSame([$amount, $quantity], [OrderReader::amount($value), OrderReader::quantity($value)]);
    }

    /**
     * @return iterable<string, array{0: mixed, 1: string, 2: string}>
     */
    public static function zahlen(): iterable
    {
        yield 'ganz' => ['3.0000', '3.00', '3'];
        yield 'hundert' => ['100.0000', '100.00', '100'];
        yield 'zwei Stellen' => ['16.9000', '16.90', '16.9'];
        yield 'vier Stellen' => ['14.0833', '14.0833', '14.0833'];
        yield 'negativ' => ['-3.5000', '-3.50', '-3.5'];
        yield 'SQLite' => [3, '3.00', '3'];
        yield 'leer' => ['', '0.00', '0'];
    }

    /**
     * @return array<string, mixed>
     */
    private function read(bool $customerData): array
    {
        return $this->reader()->read(5, $customerData) ?? self::fail('The order is missing.');
    }

    private function reader(): OrderReader
    {
        return new OrderReader($this->connection, new OrderBalanceReader($this->connection, new PaymentStateCalculator(), new DeliveryStateCalculator()));
    }
}
