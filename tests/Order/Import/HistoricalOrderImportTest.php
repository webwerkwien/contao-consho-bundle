<?php declare(strict_types=1);

namespace Webwerkwien\ContaoConshoBundle\Tests\Order\Import;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use PHPUnit\Framework\TestCase;
use Webwerkwien\ContaoConshoBundle\Order\Import\HistoricalOrderImport;
use Webwerkwien\ContaoConshoBundle\Order\Import\HistoricalOrderRefused;
use Webwerkwien\ContaoConshoBundle\Order\Import\HistoricalOrderReport;
use Webwerkwien\ContaoConshoBundle\Order\OrderOrigin;
use Webwerkwien\ContaoConshoBundle\Shop\ShopCurrencies;
use Webwerkwien\ContaoConshoBundle\Cron\DigitalReleaseCron;
use Webwerkwien\ContaoConshoBundle\Digital\DigitalRelease;
use Webwerkwien\ContaoConshoBundle\Document\DbalDocumentRepository;
use Webwerkwien\ContaoConshoBundle\Document\DocumentIssuer;
use Webwerkwien\ContaoConshoBundle\Document\DocumentPayloadBuilder;
use Webwerkwien\ContaoConshoBundle\Document\DocumentSourceInterface;
use Webwerkwien\ContaoConshoBundle\Document\DocumentType;
use Webwerkwien\ContaoConshoBundle\Order\NumberAllocatorInterface;
use Webwerkwien\ContaoConshoBundle\Notification\DbalConfirmationIssueSource;
use Webwerkwien\ContaoConshoBundle\Order\DeliveryState;
use Webwerkwien\ContaoConshoBundle\Order\DeliveryStateCalculator;
use Webwerkwien\ContaoConshoBundle\Order\OrderBalanceReader;
use Webwerkwien\ContaoConshoBundle\Order\PaymentState;
use Webwerkwien\ContaoConshoBundle\Order\PaymentStateCalculator;
use Webwerkwien\ContaoConshoBundle\Tests\Change\TrackedWritesFactory;
use Webwerkwien\ContaoConshoBundle\Tests\Dca\DcaSchema;

/**
 * Orders from an old system, written as they were — against SQLite with the
 * tables built from the DCA.
 */
class HistoricalOrderImportTest extends TestCase
{
    private const SHOP = 1;
    private const NOW = 1_766_000_000; // December 2025
    private const STATUS = 4;

    private Connection $connection;

    protected function setUp(): void
    {
        $this->connection = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);

        foreach (['tl_consho_shop', 'tl_consho_order', 'tl_consho_order_item', 'tl_consho_payment', 'tl_consho_delivery', 'tl_consho_delivery_item', 'tl_consho_order_token', 'tl_consho_order_status', 'tl_consho_number_range', 'tl_consho_product', 'tl_consho_document', 'tl_consho_withdrawal', 'tl_consho_withdrawal_item', 'tl_consho_complaint', 'tl_consho_complaint_item', 'tl_consho_provider_event', 'tl_consho_price_reduction', 'tl_consho_payment_attempt', 'tl_consho_entitlement', 'tl_consho_order_legal'] as $table) {
            DcaSchema::create($this->connection, $table);
        }

        $this->connection->insert('tl_consho_shop', ['id' => self::SHOP, 'title' => 'Laden', 'fallbackLanguage' => 'de', 'currencies' => serialize(['EUR']), 'retentionYears' => 7]);
        $this->connection->insert('tl_consho_order_status', ['id' => self::STATUS, 'pid' => self::SHOP, 'title' => 'Erledigt']);
        $this->connection->insert('tl_consho_number_range', ['pid' => self::SHOP, 'type' => 'order', 'prefix' => 'B-', 'current' => 100]);
        $this->connection->insert('tl_consho_product', ['id' => 30, 'pid' => 0, 'sku' => 'SB-250']);
    }

    public function testEineAbgeschlosseneBestellungWirdMitZahlungUndLieferungUebernommen(): void
    {
        $report = $this->import([$this->order()]);

        self::assertSame(1, $report->added);
        self::assertSame([], $report->refused);

        $order = $this->connection->fetchAssociative('SELECT * FROM tl_consho_order');
        self::assertIsArray($order);
        self::assertSame('A-10045', $order['orderNumber']);
        self::assertSame(1_709_284_500, (int) $order['createdAt']);
        self::assertSame('EUR', $order['currency']);
        self::assertSame('27.4', rtrim(rtrim((string) $order['grandTotal'], '0'), '.'));
        self::assertSame(self::STATUS, (int) $order['orderStatus']);
        self::assertSame('erika@example.org', $order['email']);
        self::assertSame('AT', $order['billingCountry']);
        self::assertSame(14, (int) $order['withdrawalDays']);
        self::assertSame(1_709_370_900, (int) $order['paymentSettledAt']);
        self::assertNull($order['cancelledAt']);
        self::assertSame(self::NOW, (int) $order['tstamp']);
        self::assertSame('{"via":"import","source":"xtcommerce","reference":"10045","invoiceNumber":"R-2024-17","status":"versendet","importedAt":'.self::NOW.'}', $order['origin']);

        $items = $this->connection->fetchAllAssociative('SELECT lineType, product, productName, kind, stockBooked FROM tl_consho_order_item ORDER BY sorting');
        self::assertSame(['product', 'product', 'shipping'], array_column($items, 'lineType'));
        self::assertSame([30, 0, 0], array_map('intval', array_column($items, 'product')), 'nur eine eindeutige SKU trifft ein Produkt');
        self::assertSame(['physical', 'digital', ''], array_column($items, 'kind'));

        $payment = $this->connection->fetchAssociative('SELECT receivedAt, amount, lockedAt, attempt FROM tl_consho_payment');
        self::assertIsArray($payment);
        self::assertSame(1_709_370_900, (int) $payment['receivedAt']);
        self::assertSame(self::NOW, (int) $payment['lockedAt']);
        self::assertNull($payment['attempt']);

        // The parcel on the shipping date, the download on the payment date —
        // as DigitalRelease reports it after payment.
        $deliveries = $this->connection->fetchAllAssociative(
            'SELECT d.shippedAt, d.reportedAt, d.notifiedAt, d.lockedAt, i.productName
               FROM tl_consho_delivery d
               JOIN tl_consho_delivery_item di ON di.pid = d.id
               JOIN tl_consho_order_item i ON i.id = di.orderItem
              ORDER BY d.id',
        );
        self::assertCount(2, $deliveries);
        self::assertSame(['Wanderstock', 1_709_457_300, 1_709_457_300], [$deliveries[0]['productName'], (int) $deliveries[0]['shippedAt'], (int) $deliveries[0]['reportedAt']]);
        self::assertSame(['Tourenbuch (PDF)', 1_709_370_900, 1_709_370_900], [$deliveries[1]['productName'], (int) $deliveries[1]['shippedAt'], (int) $deliveries[1]['reportedAt']]);

        foreach ($deliveries as $delivery) {
            // 0, not NULL: NULL would read as a failed notification.
            self::assertNotNull($delivery['notifiedAt']);
            self::assertSame(0, (int) $delivery['notifiedAt']);
            self::assertSame(self::NOW, (int) $delivery['lockedAt']);
        }
    }

    public function testEineAbgeschlosseneBestellungIstAusDerSichtDesSaldosErledigt(): void
    {
        $order = json_decode($this->order(), true, flags: \JSON_THROW_ON_ERROR);
        $order['items'][] = ['name' => 'Führung', 'kind' => 'service', 'quantity' => 1, 'unitPrice' => '10.00', 'taxRate' => '20', 'lineTotal' => '12.00'];
        $order['items'][] = ['name' => 'Gutschein', 'kind' => 'voucher', 'quantity' => 1, 'unitPrice' => '20.00', 'taxRate' => '0', 'lineTotal' => '20.00'];
        $order['netTotal'] = '52.83';
        $order['taxTotal'] = '6.57';
        $order['grandTotal'] = '59.40';
        $report = $this->import([json_encode($order, \JSON_THROW_ON_ERROR)]);
        self::assertSame([], $report->refused);

        $balance = (new OrderBalanceReader($this->connection, new PaymentStateCalculator(), new DeliveryStateCalculator()))->of((int) $this->connection->fetchOne('SELECT id FROM tl_consho_order'));

        self::assertNotNull($balance);
        self::assertSame([], $balance->openGoods);
        self::assertSame(DeliveryState::Complete, $balance->deliveryState);
        self::assertSame(PaymentState::Paid, $balance->paymentState);
        self::assertSame(1_709_457_300, (int) $this->connection->fetchOne("SELECT performedAt FROM tl_consho_order_item WHERE productName = 'Führung'"));
    }

    /**
     * The hourly release selects every order with a non-physical line no
     * reported delivery covers. A completed import is not among them, so it
     * is not looked at again every hour. What a selected order is given is DigitalRelease's
     * decision and not covered here.
     */
    public function testDerFreischaltLaufGreiftKeineAbgeschlosseneAltbestellungAuf(): void
    {
        $order = json_decode($this->order(), true, flags: \JSON_THROW_ON_ERROR);
        $order['items'][] = ['name' => 'Führung', 'kind' => 'service', 'quantity' => 1, 'unitPrice' => '10.00', 'taxRate' => '20', 'lineTotal' => '12.00'];
        $order['items'][] = ['name' => 'Gutschein', 'kind' => 'voucher', 'quantity' => 1, 'unitPrice' => '20.00', 'taxRate' => '0', 'lineTotal' => '20.00'];
        $order['netTotal'] = '52.83';
        $order['taxTotal'] = '6.57';
        $order['grandTotal'] = '59.40';
        DcaSchema::create($this->connection, 'tl_consho_withdrawal_item');
        DcaSchema::create($this->connection, 'tl_consho_complaint_item');
        $this->import([json_encode($order, \JSON_THROW_ON_ERROR)]);

        // One of the shop's own that waits, so that the run has something to find.
        $this->connection->insert('tl_consho_order', ['id' => 900, 'shop' => self::SHOP, 'orderNumber' => 'B-0001']);
        $this->connection->insert('tl_consho_order_item', ['pid' => 900, 'lineType' => 'product', 'kind' => 'digital', 'quantity' => '1']);

        $taken = [];
        $releases = $this->createMock(DigitalRelease::class);
        $releases->method('releaseDue')->willReturnCallback(static function (int $orderId) use (&$taken): int {
            $taken[] = $orderId;

            return 0;
        });

        (new DigitalReleaseCron($this->connection, $releases))();

        self::assertSame([900], $taken);
    }

    public function testEineErbrachteLeistungMachtDieBestellungUnersetzbar(): void
    {
        $this->import([$this->order()]);
        $this->connection->executeStatement("UPDATE tl_consho_order_item SET performedAt = ?, tstamp = ? WHERE productName = 'Wanderstock'", [self::NOW + 30, self::NOW + 30]);

        $report = $this->import([$this->order()], replace: true, now: self::NOW + 60);

        self::assertSame([['reference' => '10045', 'reason' => 'Order A-10045 cannot be replaced: a line was changed in Consho since the import.']], $report->refused);
    }

    public function testEineMehrdeutigeSkuVerweistAufKeinProdukt(): void
    {
        $this->connection->insert('tl_consho_product', ['id' => 31, 'pid' => 0, 'sku' => 'SB-250']);

        $this->import([$this->order()]);

        self::assertSame(0, (int) $this->connection->fetchOne("SELECT product FROM tl_consho_order_item WHERE sku = 'SB-250'"));
    }

    public function testImportierteBestellungenGeltenNichtAlsUnbestaetigt(): void
    {
        DcaSchema::create($this->connection, 'tl_consho_mail_transport');
        $this->import([$this->order(), $this->order(['reference' => '10046', 'orderNumber' => 'A-10046', 'state' => 'cancelled'])]);

        self::assertSame([], (new DbalConfirmationIssueSource($this->connection))->issues());
    }

    /**
     * What everything that issues an invoice asks first.
     */
    public function testEineAlteRechnungZaehltAlsRechnung(): void
    {
        $this->import([
            $this->order(['orderNumber' => 'nummer']),
            $this->order(['orderNumber' => 'datei', 'invoiceNumber' => '', 'invoiceFile' => 'files/alt/r.pdf']),
            $this->order(['orderNumber' => 'keine', 'invoiceNumber' => '']),
        ]);
        $issuer = new DocumentIssuer(new DbalDocumentRepository($this->connection, TrackedWritesFactory::create($this->connection)), $this->createStub(NumberAllocatorInterface::class), new DocumentPayloadBuilder(), $this->createStub(DocumentSourceInterface::class));
        $has = fn (string $number, DocumentType $type): bool => $issuer->hasDocument((int) $this->connection->fetchOne('SELECT id FROM tl_consho_order WHERE orderNumber = ?', [$number]), $type);

        self::assertTrue($has('nummer', DocumentType::Invoice));
        self::assertTrue($has('datei', DocumentType::Invoice));
        self::assertFalse($has('keine', DocumentType::Invoice));
        self::assertFalse($has('nummer', DocumentType::DeliveryNote), 'nur die Rechnung');
    }

    /**
     * Refused whatever else its line holds, and named with its reference.
     */
    public function testEineOffeneBestellungWirdNichtUebernommen(): void
    {
        $report = $this->import([$this->order(['state' => 'open']), '{"reference":"7","orderNumber":"A-7","state":"open"}', '{"reference":"8","state":"open"}']);

        $reason = 'The order is still open. Finish or cancel it in the previous shop, then import it with a later run.';
        self::assertSame([
            ['reference' => '10045', 'reason' => $reason],
            ['reference' => '7', 'reason' => $reason],
            ['reference' => '8', 'reason' => $reason.' It names no "orderNumber", so whether the shop would issue its number is not checked.'],
        ], $report->refused);
        self::assertSame(0, (int) $this->connection->fetchOne('SELECT COUNT(*) FROM tl_consho_order'));
        self::assertNull($report->orderCounter, 'A- is no prefix of the shop');
    }

    public function testDieNummerEinerOffenenBestellungDarfDerShopNichtVergeben(): void
    {
        $report = $this->import([
            $this->order(['reference' => 'hoch', 'orderNumber' => 'b-0107', 'state' => 'open']),
            $this->order(['reference' => 'fertig', 'orderNumber' => 'B-0103']),
            $this->order(['reference' => 'schon', 'orderNumber' => 'B-0100', 'state' => 'open']),
        ], write: false);

        self::assertSame(['prefix' => 'B-', 'current' => 100, 'raiseTo' => 107], $report->orderCounter);
        self::assertSame('The order is still open. Finish or cancel it in the previous shop, then import it with a later run. Until then the shop would issue b-0107 itself: raise its order counter to at least 107.', $report->refused[0]['reason']);
        self::assertStringEndsWith('import it with a later run.', $report->refused[2]['reason'], 'am Zaehler schon vorbei');

        // Raised as told, the shop goes on above it and the rest is taken.
        $this->connection->update('tl_consho_number_range', ['current' => 107], ['pid' => self::SHOP]);
        $report = $this->import([$this->order(['reference' => 'fertig', 'orderNumber' => 'B-0103']), $this->order(['reference' => 'hoch', 'orderNumber' => 'B-0107'])]);
        self::assertSame([2, [], null], [$report->added, $report->refused, $report->orderCounter]);
    }

    public function testDieNummerEinerOffenenBestellungIstSchonVergeben(): void
    {
        $this->connection->insert('tl_consho_order', ['shop' => self::SHOP, 'orderNumber' => 'B-0099']);
        $this->connection->insert('tl_consho_order', ['shop' => self::SHOP, 'orderNumber' => 'B-0097', 'origin' => OrderOrigin::connect()->toJson()]);
        $this->import([$this->order(['orderNumber' => 'B-0098'])]);

        $report = $this->import([$this->order(['orderNumber' => 'B-0099', 'state' => 'open']), $this->order(['orderNumber' => 'B-0098', 'state' => 'open']), $this->order(['orderNumber' => 'B-0097', 'state' => 'open'])]);

        self::assertStringEndsWith(' Shop 1 already has an order B-0099 of its own: give the old order another number then.', $report->refused[0]['reason']);
        self::assertStringEndsWith('import it with a later run.', $report->refused[1]['reason'], 'die eigene, frueher importierte');
        self::assertStringContainsString('already has an order B-0097 of its own', $report->refused[2]['reason'], 'am Telefon aufgenommen');
    }

    /**
     * The way a move runs: open first, finished in the old shop, then taken
     * by the same command.
     */
    public function testEinSpaetererLaufHoltDieInzwischenAbgeschlossene(): void
    {
        $this->import([$this->order(), $this->order(['reference' => '10046', 'orderNumber' => 'A-10046', 'state' => 'open'])]);

        $report = $this->import([$this->order(), $this->order(['reference' => '10046', 'orderNumber' => 'A-10046'])], now: self::NOW + 60);

        self::assertSame([1, 1, []], [$report->added, $report->unchanged, $report->refused]);
    }

    public function testEineStornierteBestellungTraegtNurDasStorno(): void
    {
        $this->import([$this->order(['state' => 'cancelled', 'cancelledAt' => '2024-03-02T09:00:00+01:00'])]);

        self::assertSame(1_709_366_400, (int) $this->connection->fetchOne('SELECT cancelledAt FROM tl_consho_order'));
        self::assertNull($this->connection->fetchOne('SELECT paymentSettledAt FROM tl_consho_order'));
        self::assertSame(0, (int) $this->connection->fetchOne('SELECT COUNT(*) FROM tl_consho_payment'));
    }

    public function testOhneWriteWirdNurGezaehlt(): void
    {
        $report = $this->import([$this->order()], write: false);

        self::assertFalse($report->written);
        self::assertSame(1, $report->added);
        self::assertSame(0, (int) $this->connection->fetchOne('SELECT COUNT(*) FROM tl_consho_order'));
    }

    public function testEinZweiterLaufLaesstDieBestellungUnveraendert(): void
    {
        $this->import([$this->order()]);

        $report = $this->import([$this->order(['grandTotal' => '27.40'])], now: self::NOW + 60);

        self::assertSame(0, $report->added);
        self::assertSame(1, $report->unchanged);
        self::assertSame(1, (int) $this->connection->fetchOne('SELECT COUNT(*) FROM tl_consho_order'));
    }

    public function testUnveraendertAuchWennDerShopDenStatusNichtMehrHat(): void
    {
        $this->import([$this->order(['status' => self::STATUS])]);
        $this->connection->executeStatement('DELETE FROM tl_consho_order_status');

        $report = $this->import([$this->order(['status' => self::STATUS])], now: self::NOW + 60);

        self::assertSame([], $report->refused);
        self::assertSame(1, $report->unchanged);
    }

    public function testReplaceErsetztEineUnberuehrteBestellung(): void
    {
        $this->import([$this->order()]);

        $report = $this->import([$this->order(['customer' => null, 'billing' => $this->billing(['city' => 'Graz'])])], replace: true, now: self::NOW + 60);

        self::assertSame(1, $report->replaced);
        self::assertSame('Graz', $this->connection->fetchOne('SELECT billingCity FROM tl_consho_order'));
        self::assertSame(1, (int) $this->connection->fetchOne('SELECT COUNT(*) FROM tl_consho_order'));
        self::assertSame(3, (int) $this->connection->fetchOne('SELECT COUNT(*) FROM tl_consho_order_item'));
        self::assertSame(1, (int) $this->connection->fetchOne('SELECT COUNT(*) FROM tl_consho_payment'));
        self::assertSame(2, (int) $this->connection->fetchOne('SELECT COUNT(*) FROM tl_consho_delivery_item'));
    }

    public function testReplaceLaesstEineBestellungStehenAnDerConshoGearbeitetHat(): void
    {
        $this->import([$this->order()]);
        $orderId = (int) $this->connection->fetchOne('SELECT id FROM tl_consho_order');
        $this->connection->insert('tl_consho_payment', ['pid' => $orderId, 'tstamp' => self::NOW + 30, 'amount' => '10.0000']);

        $report = $this->import([$this->order()], replace: true, now: self::NOW + 60);

        self::assertSame([['reference' => '10045', 'reason' => 'Order A-10045 cannot be replaced: a payment was added in Consho since the import.']], $report->refused);
        self::assertSame(0, $report->replaced);
    }

    public function testEineGeaenderteBestellungGiltAlsBeruehrt(): void
    {
        $this->import([$this->order()]);
        $this->connection->executeStatement('UPDATE tl_consho_order SET orderStatus = ?, tstamp = ?', [self::STATUS, self::NOW + 30]);

        $report = $this->import([$this->order()], replace: true, now: self::NOW + 60);

        self::assertSame([['reference' => '10045', 'reason' => 'Order A-10045 cannot be replaced: it was changed in Consho since the import.']], $report->refused);
    }

    public function testEineGeaenderteLieferpositionGiltAlsBeruehrt(): void
    {
        $this->import([$this->order()]);
        $this->connection->executeStatement('UPDATE tl_consho_delivery_item SET quantity = 2, tstamp = ?', [self::NOW + 30]);

        $report = $this->import([$this->order()], replace: true, now: self::NOW + 60);

        self::assertSame([['reference' => '10045', 'reason' => 'Order A-10045 cannot be replaced: a delivery was changed in Consho since the import.']], $report->refused);
    }

    public function testEinBelegMachtDieBestellungUnersetzbar(): void
    {
        $this->import([$this->order()]);
        $this->connection->insert('tl_consho_document', ['pid' => (int) $this->connection->fetchOne('SELECT id FROM tl_consho_order')]);

        $report = $this->import([$this->order()], replace: true, now: self::NOW + 60);

        self::assertSame([['reference' => '10045', 'reason' => 'Order A-10045 cannot be replaced: it has rows in tl_consho_document since the import.']], $report->refused);
    }

    public function testEinNachtraeglichesStornoMachtSieUnersetzbar(): void
    {
        $this->import([$this->order()]);
        $this->connection->executeStatement('UPDATE tl_consho_order SET cancelledAt = ?', [self::NOW + 30]);

        $report = $this->import([$this->order()], replace: true, now: self::NOW + 60);

        self::assertSame([['reference' => '10045', 'reason' => 'Order A-10045 cannot be replaced: it was cancelled or paid in Consho since the import.']], $report->refused);
    }

    public function testEineFremdeBestellungMitDerNummerWirdNichtAngetastet(): void
    {
        $this->connection->insert('tl_consho_order', ['shop' => self::SHOP, 'orderNumber' => 'A-10045']);

        $report = $this->import([$this->order()]);

        self::assertSame([['reference' => '10045', 'reason' => 'Shop 1 already has an order A-10045 that was not imported. Give the old order another number.']], $report->refused);
    }

    public function testEineNummerImKreisDesShopsUeberDemZaehlerWirdAbgelehnt(): void
    {
        $report = $this->import([$this->order(['orderNumber' => 'b-0101'])]);

        self::assertSame([['reference' => '10045', 'reason' => 'b-0101 has the prefix "B-" of the shop\'s order numbers and lies above their counter (100): the shop would issue it again. Raise the counter to at least 101 first, or import with another prefix.']], $report->refused);
    }

    public function testEineNummerImKreisUnterDemZaehlerIstErlaubt(): void
    {
        self::assertSame(1, $this->import([$this->order(['orderNumber' => 'B-0100'])])->added);
    }

    public function testAbgelaufeneAufbewahrungWirdUebersprungen(): void
    {
        // 2017 + 7 years ends on 31.12.2024 — before NOW.
        $report = $this->import([$this->order(['createdAt' => '2017-06-01T10:00:00+02:00', 'paidAt' => null, 'shippedAt' => null])]);

        self::assertSame(1, $report->expired);
        self::assertSame(0, (int) $this->connection->fetchOne('SELECT COUNT(*) FROM tl_consho_order'));
    }

    public function testEineFremdeWaehrungWirdAbgelehnt(): void
    {
        $report = $this->import([$this->order(['currency' => 'chf'])]);

        self::assertSame([['reference' => '10045', 'reason' => 'Shop 1 does not take CHF. Currencies: EUR.']], $report->refused);
    }

    public function testEinStatusEinesAnderenShopsWirdAbgelehnt(): void
    {
        $report = $this->import([$this->order(['status' => 9])]);

        self::assertSame([['reference' => '10045', 'reason' => 'Status 9 is not one of shop 1. Statuses: 4 (Erledigt).']], $report->refused);
    }

    public function testDieSelbeNummerZweimalInDerDatei(): void
    {
        $report = $this->import([$this->order(), $this->order(['reference' => '10046'])]);

        self::assertSame(1, $report->added);
        self::assertSame([['reference' => '10046', 'reason' => 'The order number A-10045 appears twice in the file (line 1).']], $report->refused);
    }

    public function testKaputteZeilenWerdenGemeldetDieAnderenLaufenWeiter(): void
    {
        $report = $this->import(['{kein json', '', json_encode(['orderNumber' => 'X']), $this->order(['orderNumber' => 'A-10046'])]);

        self::assertSame(1, $report->added);
        self::assertSame([['reference' => 'line 1', 'reason' => 'The line is no valid JSON.'], ['reference' => 'line 3', 'reason' => '"reference" is missing.']], $report->refused);
    }

    public function testEinFehlerInEinerBestellungNimmtNichtsMit(): void
    {
        // The second line's member does not exist; the first stays written.
        $this->connection->executeStatement('CREATE TABLE tl_member (id INTEGER PRIMARY KEY)');
        $report = $this->import([$this->order(), $this->order(['reference' => '2', 'orderNumber' => 'A-2', 'member' => 77])]);

        self::assertSame(1, $report->added);
        self::assertSame([['reference' => '2', 'reason' => 'There is no member 77. Leave "member" out to import it as a guest order.']], $report->refused);
        self::assertSame(1, (int) $this->connection->fetchOne('SELECT COUNT(*) FROM tl_consho_order'));
    }

    public function testEinDatenbankfehlerNimmtDieGanzeBestellungZurueckUndNenntKeineWerte(): void
    {
        // The last insert of the order fails: the order, its lines, its
        // payment and its delivery go with it.
        $this->connection->executeStatement('DROP TABLE tl_consho_delivery_item');

        $report = $this->import([$this->order()]);

        self::assertSame([['reference' => '10045', 'reason' => 'The database refused the order — a value longer than its field? Details are in the system log.']], $report->refused);
        self::assertSame(0, $report->added);
        self::assertSame([], $this->logged());

        foreach (['tl_consho_order', 'tl_consho_order_item', 'tl_consho_payment', 'tl_consho_delivery'] as $table) {
            self::assertSame(0, (int) $this->connection->fetchOne(\sprintf('SELECT COUNT(*) FROM %s', $table)), $table);
        }
    }

    public function testOhneQuelleKeinImport(): void
    {
        $this->expectException(HistoricalOrderRefused::class);
        $this->expectExceptionMessage('Name the old system as the source, e.g. "xtcommerce": it is how a rollback finds these orders.');

        $this->importer()->import(self::SHOP, ' ', [], true, false, self::NOW);
    }

    public function testEinUnbekannterShopNenntDieVorhandenen(): void
    {
        $this->expectException(HistoricalOrderRefused::class);
        $this->expectExceptionMessage('There is no shop 7. Shops: 1 (Laden).');

        $this->importer()->import(7, 'xtcommerce', [], true, false, self::NOW);
    }

    public function testRollbackEntferntDieImportiertenBestellungenDieserQuelle(): void
    {
        $this->import([$this->order(), $this->order(['reference' => '10046', 'orderNumber' => 'A-10046'])]);
        $this->import([$this->order(['reference' => '9', 'orderNumber' => 'S-9'])], source: 'shopware5');
        $this->connection->insert('tl_consho_order_token', ['pid' => (int) $this->connection->fetchOne("SELECT id FROM tl_consho_order WHERE orderNumber = 'A-10045'")]);

        $report = $this->importer()->rollback(self::SHOP, 'xtcommerce', true, self::NOW + 60);

        self::assertSame(2, $report->removed);
        self::assertSame(['S-9'], $this->connection->fetchFirstColumn('SELECT orderNumber FROM tl_consho_order'));

        foreach (['tl_consho_order_item' => 3, 'tl_consho_payment' => 1, 'tl_consho_delivery' => 2, 'tl_consho_delivery_item' => 2, 'tl_consho_order_token' => 0] as $table => $left) {
            self::assertSame($left, (int) $this->connection->fetchOne(\sprintf('SELECT COUNT(*) FROM %s', $table)), $table);
        }
    }

    /** Imported it is a change, replaced or rolled back it is gone. */
    public function testDerImportStehtImAenderungsprotokoll(): void
    {
        $this->import([$this->order()], write: false);
        self::assertSame([], $this->logged());

        $this->import([$this->order()]);
        $first = (int) $this->connection->fetchOne('SELECT id FROM tl_consho_order');
        self::assertSame(['order '.$first.' change'], array_values(array_unique($this->logged())));
        self::assertCount($this->rows(), $this->logged(), 'one for each row');

        // SQLite gives a freed id away again, MySQL does not.
        $this->connection->insert('tl_consho_order', ['id' => 500, 'shop' => self::SHOP, 'orderNumber' => 'B-0001']);
        $this->connection->executeStatement('DELETE FROM tl_consho_change');
        $this->import([$this->order()], replace: true, now: self::NOW + 60);
        $second = (int) $this->connection->fetchOne("SELECT id FROM tl_consho_order WHERE orderNumber = 'A-10045'");
        $entries = $this->logged();
        self::assertNotSame($first, $second);
        self::assertSame(['order '.$first.' change', 'order '.$first.' delete', 'order '.$second.' change'], array_values(array_unique($entries)), 'gone comes last of the old order');

        $this->connection->executeStatement('DELETE FROM tl_consho_change');
        $this->importer()->rollback(self::SHOP, 'xtcommerce', true, self::NOW + 120);
        $entries = $this->logged();
        self::assertSame('order '.$second.' delete', end($entries));
        self::assertCount(1, array_keys($entries, 'order '.$second.' delete', true));
    }

    public function testRollbackLaesstBearbeiteteStehenUndNenntSie(): void
    {
        $this->import([$this->order()]);
        $this->connection->insert('tl_consho_withdrawal', ['pid' => (int) $this->connection->fetchOne('SELECT id FROM tl_consho_order')]);

        $report = $this->importer()->rollback(self::SHOP, 'xtcommerce', true, self::NOW + 60);

        self::assertSame(0, $report->removed);
        self::assertSame([['reference' => '10045', 'reason' => 'Order A-10045 stays: it has rows in tl_consho_withdrawal since the import.']], $report->refused);
        self::assertSame(1, (int) $this->connection->fetchOne('SELECT COUNT(*) FROM tl_consho_order'));
    }

    public function testRollbackOhneWriteZaehltNur(): void
    {
        $this->import([$this->order()]);

        self::assertSame(1, $this->importer()->rollback(self::SHOP, 'xtcommerce', false, self::NOW + 60)->removed);
        self::assertSame(1, (int) $this->connection->fetchOne('SELECT COUNT(*) FROM tl_consho_order'));
    }

    public function testRollbackFasstKeineConnectBestellungAn(): void
    {
        $this->connection->insert('tl_consho_order', ['shop' => self::SHOP, 'orderNumber' => 'B-0001', 'origin' => OrderOrigin::connect()->toJson()]);

        self::assertSame(0, $this->importer()->rollback(self::SHOP, 'xtcommerce', true, self::NOW)->removed);
        self::assertSame(1, (int) $this->connection->fetchOne('SELECT COUNT(*) FROM tl_consho_order'));
    }

    /**
     * @param list<string> $lines
     */
    private function import(array $lines, bool $write = true, bool $replace = false, int $now = self::NOW, string $source = 'xtcommerce'): HistoricalOrderReport
    {
        return $this->importer()->import(self::SHOP, $source, $lines, $write, $replace, $now);
    }

    /**
     * @return list<string>
     */
    private function logged(): array
    {
        return TrackedWritesFactory::entries($this->connection);
    }

    private function rows(): int
    {
        return array_sum(array_map(fn (string $table): int => (int) $this->connection->fetchOne('SELECT COUNT(*) FROM '.$table), ['tl_consho_order', 'tl_consho_order_item', 'tl_consho_payment', 'tl_consho_delivery', 'tl_consho_delivery_item']));
    }

    private function importer(): HistoricalOrderImport
    {
        return new HistoricalOrderImport($this->connection, TrackedWritesFactory::create($this->connection), new ShopCurrencies($this->connection));
    }

    /**
     * @param array<string, mixed> $overrides
     */
    private function order(array $overrides = []): string
    {
        return json_encode(array_merge([
            'reference' => '10045',
            'orderNumber' => 'A-10045',
            'createdAt' => '2024-03-01T10:15:00+01:00',
            'state' => 'completed',
            'paidAt' => '2024-03-02T10:15:00+01:00',
            'shippedAt' => '2024-03-03T10:15:00+01:00',
            'language' => 'de',
            'currency' => 'EUR',
            'status' => self::STATUS,
            'oldStatus' => 'versendet',
            'invoiceNumber' => 'R-2024-17',
            'customerType' => 'consumer',
            'withdrawalDays' => 14,
            'withdrawalGraceDays' => 0,
            'billing' => $this->billing(),
            'shippingMethod' => 'Paket',
            'paymentMethod' => 'Vorkasse',
            'netTotal' => '22.84',
            'taxTotal' => '4.56',
            'grandTotal' => '27.40',
            'items' => [
                ['name' => 'Wanderstock', 'sku' => 'SB-250', 'quantity' => 1, 'unitPrice' => '15.00', 'taxRate' => '20', 'lineTotal' => '18.00'],
                ['name' => 'Tourenbuch (PDF)', 'sku' => 'TB-PDF', 'kind' => 'digital', 'quantity' => 1, 'unitPrice' => '4.00', 'taxRate' => '10', 'lineTotal' => '4.40'],
                ['type' => 'shipping', 'name' => 'Paket', 'unitPrice' => '4.1667', 'taxRate' => '20', 'lineTotal' => '5.00'],
            ],
        ], $overrides), JSON_THROW_ON_ERROR);
    }

    /**
     * @param array<string, string> $overrides
     *
     * @return array<string, string>
     */
    private function billing(array $overrides = []): array
    {
        return array_merge(['firstname' => 'Erika', 'lastname' => 'Muster', 'street' => 'Hauptstraße 5', 'postal' => '1100', 'city' => 'Wien', 'country' => 'at', 'email' => 'Erika@Example.org'], $overrides);
    }
}
