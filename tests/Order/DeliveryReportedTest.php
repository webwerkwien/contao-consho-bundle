<?php declare(strict_types=1);

namespace Webwerkwien\ContaoConshoBundle\Tests\Order;

use Contao\CoreBundle\Framework\ContaoFramework;
use Contao\Versions;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use PHPUnit\Framework\TestCase;
use Webwerkwien\ContaoConshoBundle\Tests\Withdrawal\WithdrawalSchema;
use Psr\Log\LoggerInterface;
use Symfony\Component\DependencyInjection\ServiceLocator;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Webwerkwien\ContaoConshoBundle\Document\DeferredArchive;
use Webwerkwien\ContaoConshoBundle\Document\DeliveryNoteIssuer;
use Webwerkwien\ContaoConshoBundle\Document\DocumentArchiverInterface;
use Webwerkwien\ContaoConshoBundle\Document\DocumentIssuerInterface;
use Webwerkwien\ContaoConshoBundle\Document\DocumentRepositoryInterface;
use Webwerkwien\ContaoConshoBundle\Document\DocumentTrigger;
use Webwerkwien\ContaoConshoBundle\Notification\OrderEventMail;
use Webwerkwien\ContaoConshoBundle\Notification\OrderPageLink;
use Webwerkwien\ContaoConshoBundle\Order\DeliveryReported;
use Webwerkwien\ContaoConshoBundle\Order\DeliveryStateCalculator;
use Webwerkwien\ContaoConshoBundle\Order\OrderBalanceReader;
use Webwerkwien\ContaoConshoBundle\Order\OrderEvent;
use Webwerkwien\ContaoConshoBundle\Order\OrderStatusAdvancer;
use Webwerkwien\ContaoConshoBundle\Order\PaymentChangeRepositoryInterface;
use Webwerkwien\ContaoConshoBundle\Order\PaymentStateCalculator;
use Webwerkwien\ContaoConshoBundle\Payment\PaymentHandlerInterface;
use Webwerkwien\ContaoConshoBundle\Payment\PaymentHandlers;
use Webwerkwien\ContaoConshoBundle\Payment\PaymentMethod;
use Webwerkwien\ContaoConshoBundle\Payment\PaymentMethodLookupInterface;
use Webwerkwien\ContaoConshoBundle\Pricing\MoneyFormatter;
use Webwerkwien\ContaoConshoBundle\Stock\StockAllocation;
use Webwerkwien\ContaoConshoBundle\Tests\Change\TrackedWritesFactory;
use Webwerkwien\ContaoConshoBundle\Tests\Dca\DcaSchema;

/**
 * "Report as shipped" (D-1, Spec D 5.4, decisions Z2, Z4, A2).
 */
final class DeliveryReportedTest extends TestCase
{
    private const ORDER = 7;

    private Connection $connection;

    private DocumentTrigger $trigger = DocumentTrigger::OnShipment;

    /** @var list<int> */
    private array $issued = [];

    /** @var list<OrderEvent> */
    private array $advanced = [];

    /** @var list<array{array<string, mixed>, int|null}> */
    private array $mails = [];

    /** @var list<int> */
    private array $archived = [];

    /** @var list<array<string, mixed>> */
    private array $replacementMails = [];

    /** @var list<string> what Contao's Versions was asked, in order */
    private array $versions = [];

    /** Whether the stubbed mails leave. */
    private bool $mailLeaves = true;

    protected function setUp(): void
    {
        $this->connection = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
        WithdrawalSchema::create($this->connection);
        DcaSchema::create($this->connection, 'tl_consho_order');
        DcaSchema::create($this->connection, 'tl_consho_order_status');
        // From the DCA (WG-7), not a copy.
        DcaSchema::create($this->connection, 'tl_consho_payment');
        DcaSchema::create($this->connection, 'tl_consho_order_item');
        DcaSchema::create($this->connection, 'tl_consho_delivery');
        DcaSchema::create($this->connection, 'tl_consho_delivery_item');
        DcaSchema::create($this->connection, 'tl_consho_document');

        $this->connection->insert('tl_consho_order', ['id' => self::ORDER, 'shop' => 1, 'orderNumber' => 'WEB-00081', 'grandTotal' => '60', 'paymentMethod' => 3]);
        $this->connection->insert('tl_consho_order_item', ['id' => 1, 'pid' => self::ORDER, 'productName' => 'Wanderstock', 'quantity' => '2']);
        $this->connection->insert('tl_consho_order_item', ['id' => 2, 'pid' => self::ORDER, 'productName' => 'Rucksack', 'quantity' => '1']);
        $this->connection->insert('tl_consho_order_item', ['id' => 3, 'pid' => self::ORDER, 'productName' => 'Paket', 'quantity' => '1', 'lineType' => 'shipping']);
    }

    public function testDieErsteMeldungStelltDieRechnungAusUndSagtWasImPaketIst(): void
    {
        $this->parcel(1, [1 => '2'], 'Post AT', 'CA1AT');

        $report = $this->reported()->report(1, 100);

        self::assertSame('reported', $report->outcome);
        self::assertTrue($report->mailSent);
        self::assertFalse($report->replacement);
        self::assertSame([self::ORDER], $this->issued);
        self::assertSame([OrderEvent::DeliveryReported], $this->advanced);

        [$delivery, $invoiceId] = $this->mails[0];
        self::assertSame(55, $invoiceId);
        // Outside any transaction the report archives by itself.
        self::assertSame([55], $this->archived);
        self::assertNull($report->toArchive);
        self::assertSame([['quantity' => '2', 'name' => 'Wanderstock']], $delivery['items']);
        self::assertSame('CA1AT', $delivery['trackingNumber']);
        self::assertFalse($delivery['complete'], 'der Rucksack fehlt noch');

        $row = $this->connection->fetchAssociative('SELECT reportedAt, lockedAt FROM tl_consho_delivery WHERE id = 1');
        self::assertSame([100, 100], [(int) $row['reportedAt'], (int) $row['lockedAt']]);
        // Reported, and the mail noted.
        self::assertSame(array_fill(0, 2, 'order '.self::ORDER.' change'), TrackedWritesFactory::entries($this->connection));
    }

    /**
     * F-4: the electronic release reports without a "shipped" mail — and
     * inside its own transaction, which DBAL turns into a savepoint.
     * Invoice and status change run as for a parcel.
     */
    public function testOhneMailInnerhalbEinerTransaktion(): void
    {
        $this->parcel(1, [1 => '2']);

        $this->connection->beginTransaction();
        $report = $this->reported()->report(1, 100, false);
        $this->connection->commit();

        self::assertSame('reported', $report->outcome);
        self::assertFalse($report->mailSent);
        self::assertSame([], $this->mails);
        self::assertSame([self::ORDER], $this->issued);
        self::assertSame([OrderEvent::DeliveryReported], $this->advanced);
        self::assertSame(100, (int) $this->connection->fetchOne('SELECT reportedAt FROM tl_consho_delivery WHERE id = 1'));

        // Abo-4: no PDF inside the caller's transaction —
        // a later rollback would free the number, the file would stay. The
        // caller archives after HIS commit.
        self::assertSame([], $this->archived);
        self::assertSame(55, $report->toArchive);

        // No mail due: 0, not the NULL that would raise DeliveryNotSent.
        self::assertSame('0', (string) $this->connection->fetchOne('SELECT notifiedAt FROM tl_consho_delivery WHERE id = 1'));
    }

    /**
     * notifiedAt says whether the customer was told: the time when the mail
     * left, NULL when it did not (DeliveryNotSent).
     */
    public function testDieMeldungHaeltFestObDieMailHinausging(): void
    {
        $this->parcel(1, [1 => '1']);
        $this->reported()->report(1, 100);

        $this->mailLeaves = false;
        $this->parcel(2, [1 => '1']);
        $this->reported()->report(2, 200);

        self::assertSame(100, (int) $this->connection->fetchOne('SELECT notifiedAt FROM tl_consho_delivery WHERE id = 1'));
        self::assertNull($this->connection->fetchOne('SELECT notifiedAt FROM tl_consho_delivery WHERE id = 2'));
    }

    /**
     * "Benachrichtigung erneut senden": the same mail as at the report, with
     * the invoice a shipment issues — the first mail failed, so the customer
     * never got it. Nothing else changes.
     */
    public function testErneutSendenSchicktDieselbeMailMitRechnung(): void
    {
        $this->parcel(1, [1 => '2', 2 => '1'], 'Post AT', 'CA1AT');
        $this->mailLeaves = false;
        $this->reported()->report(1, 100);

        $this->mailLeaves = true;
        $sent = $this->reported()->resendNotification(1, 300);

        self::assertTrue($sent);
        self::assertCount(2, $this->mails);
        [$delivery, $invoiceId] = $this->mails[1];
        self::assertSame(55, $invoiceId);
        self::assertSame('CA1AT', $delivery['trackingNumber']);
        self::assertSame([['quantity' => '2', 'name' => 'Wanderstock'], ['quantity' => '1', 'name' => 'Rucksack']], $delivery['items']);
        self::assertTrue($delivery['complete']);
        self::assertSame([self::ORDER], $this->issued, 'keine zweite Rechnung');
        self::assertSame([OrderEvent::DeliveryReported], $this->advanced, 'kein zweiter Statuswechsel');

        $row = $this->connection->fetchAssociative('SELECT reportedAt, notifiedAt FROM tl_consho_delivery WHERE id = 1');
        self::assertSame([100, 300], [(int) $row['reportedAt'], (int) $row['notifiedAt']]);
    }

    public function testErneutSendenOhneRechnungBeiVorkasse(): void
    {
        $this->trigger = DocumentTrigger::OnOrder;
        $this->parcel(1, [1 => '2']);
        $this->connection->update('tl_consho_delivery', ['reportedAt' => 100], ['id' => 1]);
        $this->issued = [self::ORDER];

        $this->reported()->resendNotification(1, 300);

        self::assertNull($this->mails[0][1], 'die Rechnung kam mit der Bestellung, nicht mit dem Paket');
    }

    /**
     * The invoice came with the first parcel; the second parcel's mail had
     * none, and its resent mail has none either.
     */
    public function testErneutSendenDerZweitenSendungOhneRechnung(): void
    {
        $this->parcel(1, [1 => '2']);
        $this->reported()->report(1, 100);
        $this->parcel(2, [2 => '1']);
        $this->reported()->report(2, 200);

        $this->reported()->resendNotification(2, 300);
        $this->reported()->resendNotification(1, 300);

        self::assertNull($this->mails[2][1], 'zweite Sendung');
        self::assertSame(55, $this->mails[3][1], 'erste Sendung');
    }

    /** A cancelled invoice is not sent again — the cancellation replaced it. */
    public function testErneutSendenOhneStornierteRechnung(): void
    {
        $this->parcel(1, [1 => '2']);
        $this->reported()->report(1, 100);
        $this->connection->insert('tl_consho_document', ['pid' => self::ORDER, 'type' => 'cancellation', 'relatedDocument' => 55]);

        $this->reported()->resendNotification(1, 300);

        self::assertNull($this->mails[1][1]);
    }

    public function testErneutSendenScheitertUndBleibtOffen(): void
    {
        $this->parcel(1, [1 => '2']);
        $this->mailLeaves = false;
        $this->reported()->report(1, 100);

        self::assertFalse($this->reported()->resendNotification(1, 300));
        self::assertNull($this->connection->fetchOne('SELECT notifiedAt FROM tl_consho_delivery WHERE id = 1'));
    }

    /**
     * Nothing to send: a draft, or an electronic release, whose notice is the
     * release mail.
     */
    public function testErneutSendenNurFuerEinGemeldetesPaket(): void
    {
        $this->parcel(1, [1 => '2']);
        self::assertNull($this->reported()->resendNotification(1, 300), 'Entwurf');

        $this->connection->insert('tl_consho_order_item', ['id' => 5, 'pid' => self::ORDER, 'productName' => 'E-Book', 'quantity' => '1', 'kind' => 'digital']);
        $this->parcel(2, [5 => '1']);
        $this->connection->update('tl_consho_delivery', ['reportedAt' => 100, 'notifiedAt' => 0], ['id' => 2]);
        self::assertNull($this->reported()->resendNotification(2, 300), 'Freischaltung');

        self::assertSame([], $this->mails);
    }

    public function testErneutSendenEinerErsatzlieferungMitIhrerMail(): void
    {
        $this->shippedAndComplained(['1' => '1']);
        $this->parcel(2, [1 => '1'], 'Post AT', 'RE1AT', 4);
        $this->reported()->report(2, 200);

        self::assertTrue($this->reported()->resendNotification(2, 300));
        self::assertCount(2, $this->replacementMails);
        self::assertSame($this->replacementMails[0], $this->replacementMails[1]);
        self::assertSame([], $this->mails, 'nicht die Versandmail');
        self::assertSame(300, (int) $this->connection->fetchOne('SELECT notifiedAt FROM tl_consho_delivery WHERE id = 2'));
    }

    /**
     * Abo-4: the branch WITH a mail also hands the invoice back to a caller in
     * a transaction — otherwise it would go through there silently without a
     * PDF.
     */
    public function testMitMailInnerhalbEinerTransaktionAuchZurueckgegeben(): void
    {
        $this->parcel(1, [1 => '2']);

        $this->connection->beginTransaction();
        $report = $this->reported()->report(1, 100);
        $this->connection->commit();

        self::assertTrue($report->mailSent);
        self::assertSame([], $this->archived);
        self::assertSame(55, $report->toArchive);
    }

    public function testDieZweiteSendungSchliesstAbOhneZweiteRechnung(): void
    {
        $this->parcel(1, [1 => '2']);
        $this->reported()->report(1, 100);

        $this->parcel(2, [2 => '1']);
        $this->reported()->report(2, 200);

        self::assertCount(1, $this->issued);
        self::assertNull($this->mails[1][1]);
        self::assertTrue($this->mails[1][0]['complete']);
    }

    public function testBeiVorkasseEntstehtBeimVersandKeineRechnung(): void
    {
        $this->trigger = DocumentTrigger::OnOrder;
        $this->parcel(1, [1 => '2']);

        $this->reported()->report(1, 100);

        self::assertSame([], $this->issued);
        self::assertCount(1, $this->mails);
    }

    public function testMehrAlsOffenIstWirdNichtGemeldet(): void
    {
        $this->parcel(1, [1 => '3']);

        $report = $this->reported()->report(1, 100);

        self::assertSame('tooMuch', $report->outcome);
        self::assertSame(['Wanderstock'], $report->tooMuch);
        self::assertNull($this->connection->fetchOne('SELECT reportedAt FROM tl_consho_delivery WHERE id = 1'));
        self::assertSame([], $this->mails);
    }

    /**
     * Spec D, open points (1): the report wrote no version of the delivery,
     * only the order got one. Now as there: Contao's Versions with the name
     * "Consho", the state before and after.
     */
    public function testDieMeldungSchreibtEineVersionDerLieferung(): void
    {
        $this->parcel(1, [1 => '1']);

        $this->reported()->report(1, 100);

        self::assertSame(['user:Consho', 'initialize:', 'create:100'], $this->versions, 'initialize vor, create nach dem Schreiben');
    }

    public function testEineAbgelehnteMeldungSchreibtKeineVersion(): void
    {
        $this->parcel(1, [1 => '3']);

        $this->reported()->report(1, 100);

        self::assertSame([], array_values(array_filter($this->versions, static fn (string $call): bool => str_starts_with($call, 'create:'))));
    }

    public function testEineLeereLieferungWirdNichtGemeldet(): void
    {
        $this->parcel(1, [1 => '0']);

        self::assertSame('empty', $this->reported()->report(1, 100)->outcome);
    }

    /**
     * The caller's question (ExternalShipment): asked with the locked order,
     * a refusal leaves nothing behind — and it is not asked about a delivery
     * already reported, or a repeated call would be refused for what the
     * first one did.
     */
    public function testDieFrageDesAufrufersKannDieMeldungAblehnen(): void
    {
        $this->parcel(1, [1 => '2']);
        $asked = [];

        try {
            $this->reported()->report(1, 100, true, function (array $order) use (&$asked): never {
                $asked[] = [(int) $order['id'], $this->connection->isTransactionActive()];

                throw new \RuntimeException('no');
            });
            self::fail('Reported.');
        } catch (\RuntimeException $e) {
            self::assertSame('no', $e->getMessage());
        }

        self::assertSame([[self::ORDER, true]], $asked);
        self::assertFalse($this->connection->isTransactionActive());
        self::assertSame([[], [], []], [$this->mails, $this->issued, $this->advanced]);
        self::assertNull($this->connection->fetchOne('SELECT reportedAt FROM tl_consho_delivery WHERE id = 1'));

        $this->reported()->report(1, 100);
        $outcome = $this->reported()->report(1, 101, true, static fn () => self::fail('Asked again.'))->outcome;
        self::assertSame('alreadyReported', $outcome);
    }

    public function testZweimalMeldenSchicktEineMail(): void
    {
        $this->parcel(1, [1 => '2']);

        $this->reported()->report(1, 100);

        self::assertSame('alreadyReported', $this->reported()->report(1, 101)->outcome);
        self::assertCount(1, $this->mails);
    }

    public function testEineStornierteBestellungHatNichtsZuVersenden(): void
    {
        $this->connection->update('tl_consho_order', ['cancelledAt' => 50], ['id' => self::ORDER]);
        $this->parcel(1, [1 => '1']);

        self::assertSame('tooMuch', $this->reported()->report(1, 100)->outcome);
        self::assertSame([], $this->issued);
    }

    /**
     * dev#2: the delivery note is created in the report, with what is open
     * AFTER this parcel, and archived after the commit.
     */
    public function testDieMeldungStelltDenLieferscheinAusMitDemRest(): void
    {
        $this->parcel(1, [1 => '2']);
        $notes = $this->createMock(DeliveryNoteIssuer::class);
        $notes->expects(self::once())->method('issue')
            ->willReturnCallback(function (int $deliveryId, array $openGoods): int {
                self::assertSame(1, $deliveryId);
                self::assertSame([2], array_keys(array_filter($openGoods, static fn (string $q): bool => (float) $q > 0)), 'der Rucksack folgt');
                self::assertTrue($this->connection->isTransactionActive(), 'in der Transaktion der Meldung');

                return 77;
            });

        $this->reported($notes)->report(1, 100);

        self::assertSame([55, 77], $this->archived, 'Rechnung und Lieferschein, nach dem Commit');
    }

    public function testEineAbgelehnteMeldungStelltKeinenLieferscheinAus(): void
    {
        $this->parcel(1, [1 => '3']);
        $notes = $this->createMock(DeliveryNoteIssuer::class);
        $notes->expects(self::never())->method('issue');

        self::assertSame('tooMuch', $this->reported($notes)->report(1, 100)->outcome);
    }

    /**
     * RK-5, S4–S6: a replacement delivery goes out without an invoice or a
     * status change, with its own mail, and resolves the complaint once it
     * replaces everything complained.
     */
    public function testEineErsatzlieferungOhneRechnungMitEigenerMailUndErledigtDieReklamation(): void
    {
        $this->shippedAndComplained(['1' => '1']);
        $this->parcel(2, [1 => '1'], 'Post AT', 'RE1AT', 4);

        $report = $this->reported()->report(2, 200);

        self::assertSame('reported', $report->outcome);
        self::assertTrue($report->mailSent);
        self::assertTrue($report->replacement, 'die Meldung nennt die Mail zur Ersatzlieferung');
        self::assertSame([], $this->issued, 'keine Rechnung');
        self::assertSame([], $this->advanced, 'kein Statuswechsel');
        self::assertSame([], $this->mails, 'nicht die Versandmail');
        self::assertSame([['carrier' => 'Post AT', 'trackingNumber' => 'RE1AT', 'items' => [['quantity' => '1', 'name' => 'Wanderstock']], 'complaint' => 'WEB-00081-R1']], $this->replacementMails);

        $complaint = $this->connection->fetchAssociative('SELECT state, resolvedAt FROM tl_consho_complaint WHERE id = 4');
        self::assertSame(['resolved', 200], [$complaint['state'], (int) $complaint['resolvedAt']]);
        self::assertSame(200, (int) $this->connection->fetchOne('SELECT reportedAt FROM tl_consho_delivery WHERE id = 2'));
    }

    public function testEinTeilersatzLaesstDieReklamationOffen(): void
    {
        $this->shippedAndComplained(['1' => '2']);
        $this->parcel(2, [1 => '1'], complaint: 4);

        self::assertSame('reported', $this->reported()->report(2, 200)->outcome);
        self::assertSame('inProgress', $this->connection->fetchOne('SELECT state FROM tl_consho_complaint WHERE id = 4'));
    }

    public function testMehrAlsReklamiertWirdNichtGemeldet(): void
    {
        $this->shippedAndComplained(['1' => '1']);
        $this->parcel(2, [1 => '2'], complaint: 4);

        $report = $this->reported()->report(2, 200);

        self::assertSame('tooMuchForComplaint', $report->outcome);
        self::assertSame(['Wanderstock'], $report->tooMuch);
        self::assertNull($this->connection->fetchOne('SELECT reportedAt FROM tl_consho_delivery WHERE id = 2'));
    }

    public function testOhneAustauschWirdNichtGemeldet(): void
    {
        $this->shippedAndComplained(['1' => '1']);
        $this->connection->update('tl_consho_complaint', ['remedy' => 'rescission'], ['id' => 4]);
        $this->parcel(2, [1 => '1'], complaint: 4);

        self::assertSame('notReplacement', $this->reported()->report(2, 200)->outcome);
        self::assertSame([], $this->replacementMails);
    }

    /**
     * S4: short stock without backorder refuses the report and rolls back
     * whatever was booked before.
     */
    public function testOhneBestandWirdNichtsGemeldetUndNichtsGebucht(): void
    {
        $this->shippedAndComplained(['1' => '1']);
        $this->parcel(2, [1 => '1'], complaint: 4);

        $stock = $this->createMock(StockAllocation::class);
        $stock->expects(self::once())->method('bookReplacement')
            ->willReturnCallback(function (int $orderId, int $deliveryId): array {
                self::assertSame([self::ORDER, 2], [$orderId, $deliveryId]);
                $this->connection->update('tl_consho_delivery_item', ['stockBooked' => '1'], ['pid' => 2]);

                return [1];
            });

        $report = $this->reported(null, $stock)->report(2, 200);

        self::assertSame('outOfStock', $report->outcome);
        self::assertSame(['Wanderstock'], $report->tooMuch);
        self::assertSame([], TrackedWritesFactory::entries($this->connection), 'nothing happened');
        self::assertNull($this->connection->fetchOne('SELECT reportedAt FROM tl_consho_delivery WHERE id = 2'));
        self::assertSame(0.0, (float) $this->connection->fetchOne('SELECT stockBooked FROM tl_consho_delivery_item WHERE pid = 2'), 'zurückgerollt');
        self::assertSame('inProgress', $this->connection->fetchOne('SELECT state FROM tl_consho_complaint WHERE id = 4'));
    }

    /**
     * The order fully shipped in delivery 9, and complaint 4 decided as a
     * replacement for the given quantities.
     *
     * @param array<int, string> $complained order item id => quantity
     */
    private function shippedAndComplained(array $complained): void
    {
        $this->parcel(9, [1 => '2', 2 => '1']);
        $this->connection->update('tl_consho_delivery', ['reportedAt' => 50, 'lockedAt' => 50], ['id' => 9]);
        $this->connection->insert('tl_consho_complaint', ['id' => 4, 'pid' => self::ORDER, 'number' => 'WEB-00081-R1', 'remedy' => 'replacement', 'state' => 'inProgress']);

        foreach ($complained as $item => $quantity) {
            $this->connection->insert('tl_consho_complaint_item', ['pid' => 4, 'orderItem' => $item, 'quantity' => $quantity, 'replacementQuantity' => $quantity]);
        }
    }

    /**
     * @param array<int, string> $items
     */
    private function parcel(int $id, array $items, string $carrier = '', string $tracking = '', int $complaint = 0): void
    {
        $this->connection->insert('tl_consho_delivery', ['id' => $id, 'pid' => self::ORDER, 'carrier' => $carrier, 'trackingNumber' => $tracking, 'complaint' => $complaint]);

        foreach ($items as $item => $quantity) {
            $this->connection->insert('tl_consho_delivery_item', ['pid' => $id, 'orderItem' => $item, 'quantity' => $quantity]);
        }
    }

    private function reported(DeliveryNoteIssuer|null $notes = null, StockAllocation|null $stock = null): DeliveryReported
    {
        $orders = $this->createStub(PaymentChangeRepositoryInterface::class);
        $orders->method('lockOrder')->willReturnCallback(function (int $id): array|null {
            $row = $this->connection->fetchAssociative('SELECT * FROM tl_consho_order WHERE id = ?', [$id]);

            return false === $row ? null : array_map(static fn ($v): string => (string) $v, $row);
        });

        $methods = $this->createStub(PaymentMethodLookupInterface::class);
        $methods->method('byId')->willReturn(new PaymentMethod(3, 'fake', 'Nachnahme', []));

        $handler = $this->createStub(PaymentHandlerInterface::class);
        $handler->method('documentTrigger')->willReturnCallback(fn (): DocumentTrigger => $this->trigger);
        $handlers = new PaymentHandlers(new ServiceLocator(['fake' => static fn () => $handler]), '1');

        $documents = $this->createStub(DocumentIssuerInterface::class);
        $documents->method('hasDocument')->willReturnCallback(fn (): bool => [] !== $this->issued);
        $documents->method('issueOnce')->willReturnCallback(function (int $orderId): int {
            $this->issued[] = $orderId;

            return 55;
        });

        $statuses = $this->createStub(OrderStatusAdvancer::class);
        $statuses->method('advance')->willReturnCallback(function (int $orderId, OrderEvent $event): null {
            $this->advanced[] = $event;

            return null;
        });

        $archiver = $this->createStub(DocumentArchiverInterface::class);
        $archiver->method('archive')->willReturnCallback(function (int $id): void {
            $this->archived[] = $id;
        });

        $links = $this->createStub(OrderPageLink::class);
        $links->method('forMail')->willReturn('https://shop.test/x');

        $mail = $this->createStub(OrderEventMail::class);
        $mail->method('shipped')->willReturnCallback(function (int $orderId, array $delivery, int|null $invoiceId): bool {
            $this->mails[] = [$delivery, $invoiceId];

            return $this->mailLeaves;
        });
        $mail->method('replacementShipped')->willReturnCallback(function (int $orderId, array $delivery): bool {
            $this->replacementMails[] = $delivery;

            return $this->mailLeaves;
        });

        // The invoice the report issued, as the repository finds it.
        $documentRows = $this->createStub(DocumentRepositoryInterface::class);
        $documentRows->method('findIdByOrderAndType')->willReturnCallback(fn (): int|null => [] === $this->issued ? null : 55);

        return new DeliveryReported(
            $this->connection,
            TrackedWritesFactory::create($this->connection),
            $orders,
            new OrderBalanceReader($this->connection, new PaymentStateCalculator(), new DeliveryStateCalculator()),
            $methods,
            $handlers,
            $documents,
            $archiver,
            $statuses,
            $links,
            $mail,
            new MoneyFormatter(),
            $this->createStub(LoggerInterface::class),
            $this->framework(),
            $this->createStub(UrlGeneratorInterface::class),
            $notes,
            new DeferredArchive($this->connection, static fn () => $archiver),
            $stock,
            $documentRows,
        );
    }

    private function framework(): ContaoFramework
    {
        $reportedAt = fn (): string => (string) $this->connection->fetchOne('SELECT reportedAt FROM tl_consho_delivery WHERE id = 1');

        $versions = $this->createStub(Versions::class);
        $versions->method('setUsername')->willReturnCallback(function (string $name): void {
            $this->versions[] = 'user:'.$name;
        });
        $versions->method('initialize')->willReturnCallback(function () use ($reportedAt): void {
            $this->versions[] = 'initialize:'.$reportedAt();
        });
        $versions->method('create')->willReturnCallback(function () use ($reportedAt): void {
            $this->versions[] = 'create:'.$reportedAt();
        });

        $framework = $this->createStub(ContaoFramework::class);
        $framework->method('createInstance')->willReturn($versions);

        return $framework;
    }
}
