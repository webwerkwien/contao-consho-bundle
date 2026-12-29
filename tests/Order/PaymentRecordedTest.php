<?php declare(strict_types=1);

namespace Webwerkwien\ContaoConshoBundle\Tests\Order;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use PHPUnit\Framework\TestCase;
use Webwerkwien\ContaoConshoBundle\Tests\Withdrawal\WithdrawalSchema;
use Psr\Log\LoggerInterface;
use Symfony\Component\DependencyInjection\ServiceLocator;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Webwerkwien\ContaoConshoBundle\Document\DocumentArchiverInterface;
use Webwerkwien\ContaoConshoBundle\Document\DocumentIssuerInterface;
use Webwerkwien\ContaoConshoBundle\Document\DocumentType;
use Webwerkwien\ContaoConshoBundle\Notification\OrderEventMail;
use Webwerkwien\ContaoConshoBundle\Notification\OrderPageLink;
use Webwerkwien\ContaoConshoBundle\Order\DeliveryStateCalculator;
use Webwerkwien\ContaoConshoBundle\Order\OrderBalanceReader;
use Webwerkwien\ContaoConshoBundle\Order\OrderEvent;
use Webwerkwien\ContaoConshoBundle\Order\OrderStatusAdvancer;
use Webwerkwien\ContaoConshoBundle\Order\PaymentChangeRepositoryInterface;
use Webwerkwien\ContaoConshoBundle\Order\PaymentRecorded;
use Webwerkwien\ContaoConshoBundle\Order\PaymentStateCalculator;
use Webwerkwien\ContaoConshoBundle\Payment\PaymentHandlers;
use Webwerkwien\ContaoConshoBundle\Payment\PaymentMethod;
use Webwerkwien\ContaoConshoBundle\Payment\PaymentMethodLookupInterface;
use Webwerkwien\ContaoConshoBundle\Payment\PrepaymentHandler;
use Webwerkwien\ContaoConshoBundle\Payment\TestPaymentHandler;
use Webwerkwien\ContaoConshoBundle\Subscription\SubscriptionDelinquencyRun;
use Webwerkwien\ContaoConshoBundle\Tests\Change\TrackedWritesFactory;
use Webwerkwien\ContaoConshoBundle\Tests\Dca\DcaSchema;

/**
 * The consequences of a recorded payment (D-1, Spec D 5.4, decisions Z1, Z3, A2).
 *
 * The balance comes from the real reader against SQLite; only the lock
 * (FOR UPDATE, which SQLite does not know) and the side effects outside
 * are doubles.
 */
final class PaymentRecordedTest extends TestCase
{
    private const ORDER = 7;

    private const ONLINE = 4;

    private const PREPAYMENT = 5;

    private Connection $connection;

    /** @var list<int> */
    private array $issued = [];

    /** @var list<int> */
    private array $archived = [];

    /** @var list<OrderEvent> */
    private array $advanced = [];

    /** @var list<array{int, int|null, string, bool}> */
    private array $mails = [];

    private string|null $orderPage = 'https://shop.test/bestellung?consho_order=abc';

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

        $this->connection->insert('tl_consho_order', ['id' => self::ORDER, 'shop' => 1, 'orderNumber' => 'WEB-00080', 'grandTotal' => '40', 'paymentMethod' => self::ONLINE]);
        $this->connection->insert('tl_consho_order_item', ['id' => 1, 'pid' => self::ORDER, 'quantity' => '1']);
    }

    public function testDieVolleOnlineZahlungStelltDieRechnungAusUndSchicktDieMail(): void
    {
        $this->pay('40');

        $this->recorded()->handle(self::ORDER, true, 100);

        self::assertSame([self::ORDER], $this->issued);
        self::assertSame([55], $this->archived);
        self::assertSame([OrderEvent::PaymentSettled], $this->advanced);
        self::assertSame([[self::ORDER, 55, (string) $this->orderPage, true]], $this->mails);
        self::assertSame(100, (int) $this->connection->fetchOne('SELECT paymentSettledAt FROM tl_consho_order'));
        self::assertSame(100, (int) $this->connection->fetchOne('SELECT lockedAt FROM tl_consho_payment'));
    }

    /** The day it was settled and the locked payment; a part payment has neither. */
    public function testDieBegleichendeZahlungAendertDieBestellung(): void
    {
        $this->pay('10');
        $this->recorded()->handle(self::ORDER, false, 90);
        self::assertSame([], TrackedWritesFactory::entries($this->connection));

        $this->pay('30');
        $this->recorded()->handle(self::ORDER, true, 100);
        // Settled already: nothing more.
        $this->recorded()->handle(self::ORDER, true, 110);
        self::assertSame(['order '.self::ORDER.' change', 'order '.self::ORDER.' change'], TrackedWritesFactory::entries($this->connection));
    }

    /** Locked earlier, by its invoice: it keeps that date. */
    public function testEineSchonGesperrteZahlungBehaeltIhrDatum(): void
    {
        $this->connection->insert('tl_consho_payment', ['pid' => self::ORDER, 'amount' => '10', 'method' => 'Bar', 'lockedAt' => 50]);
        $this->pay('30');

        $this->recorded()->handle(self::ORDER, true, 100);

        self::assertSame([50, 100], array_map('intval', $this->connection->fetchFirstColumn('SELECT lockedAt FROM tl_consho_payment ORDER BY id')));
    }

    public function testEineTeilzahlungHatKeineFolgenUndBleibtBearbeitbar(): void
    {
        $this->pay('10');

        $this->recorded()->handle(self::ORDER, false, 100);

        self::assertSame([], $this->issued);
        self::assertSame([], $this->mails);
        self::assertNull($this->connection->fetchOne('SELECT lockedAt FROM tl_consho_payment'));
    }

    public function testNachDerErledigungFeuertNichtsNochEinmal(): void
    {
        $this->pay('40');
        $this->recorded()->handle(self::ORDER, true, 100);

        // Refund and new payment: no second "payment received".
        $this->pay('-40');
        $this->pay('40');
        $this->recorded()->handle(self::ORDER, false, 200);

        self::assertCount(1, $this->mails);
        self::assertCount(1, $this->issued);
    }

    /**
     * Spec 9: paid again after a chargeback — "Zahlung erhalten" once more,
     * once per chargeback; the sale keeps its date, no second invoice.
     */
    public function testNachgezahltNachRueckbuchungKommtZahlungErhaltenNochEinmal(): void
    {
        DcaSchema::create($this->connection, 'tl_consho_provider_event');
        $this->pay('40');
        $this->recorded()->handle(self::ORDER, true, 100);

        $this->connection->insert('tl_consho_payment', ['pid' => self::ORDER, 'amount' => '-40', 'method' => 'chargeback', 'payoutReference' => 'chb_1']);
        $this->connection->insert('tl_consho_provider_event', ['pid' => self::ORDER, 'kind' => 'chargeback', 'reference' => 'chb_1', 'amount' => '40', 'state' => 'open']);

        // Something else changes the balance before the money is back: nothing.
        $this->recorded()->handle(self::ORDER, false, 150);
        self::assertCount(1, $this->mails);

        $this->pay('40');
        $this->recorded()->handle(self::ORDER, true, 200);
        $this->recorded()->handle(self::ORDER, false, 300);

        self::assertCount(2, $this->mails, 'einmal je Rückbuchung');
        self::assertCount(3, TrackedWritesFactory::entries($this->connection), 'settled and locked, and the later payments locked');
        self::assertSame([self::ORDER, null, (string) $this->orderPage, true], $this->mails[1]);
        self::assertCount(1, $this->issued, 'keine zweite Rechnung');
        self::assertSame([OrderEvent::PaymentSettled], $this->advanced);
        self::assertSame(100, (int) $this->connection->fetchOne('SELECT paymentSettledAt FROM tl_consho_order'));
        self::assertSame('settled', $this->connection->fetchOne('SELECT state FROM tl_consho_provider_event'));
        self::assertSame(0, (int) $this->connection->fetchOne('SELECT COUNT(*) FROM tl_consho_payment WHERE lockedAt IS NULL'));
    }

    /**
     * Paid twice, then one payment charged back: settled again, but no money
     * came — an edit of any row must not announce it.
     */
    public function testOhneNeuesGeldNachDerRueckbuchungKeinZahlungErhalten(): void
    {
        DcaSchema::create($this->connection, 'tl_consho_provider_event');
        $this->pay('40');
        $this->recorded()->handle(self::ORDER, true, 100);
        $this->pay('40');

        $this->connection->insert('tl_consho_payment', ['pid' => self::ORDER, 'amount' => '-40', 'method' => 'chargeback', 'payoutReference' => 'chb_1']);
        $this->connection->insert('tl_consho_provider_event', ['pid' => self::ORDER, 'kind' => 'chargeback', 'reference' => 'chb_1', 'amount' => '40', 'state' => 'open']);

        $this->recorded()->handle(self::ORDER, false, 200);

        self::assertCount(1, $this->mails);
        self::assertSame('open', $this->connection->fetchOne('SELECT state FROM tl_consho_provider_event'));
    }

    public function testEineAufgehobeneRueckbuchungSchicktKeinZahlungErhalten(): void
    {
        DcaSchema::create($this->connection, 'tl_consho_provider_event');
        $this->pay('40');
        $this->recorded()->handle(self::ORDER, true, 100);

        $this->connection->insert('tl_consho_payment', ['pid' => self::ORDER, 'amount' => '-40', 'method' => 'chargeback', 'payoutReference' => 'chb_1']);
        $this->connection->insert('tl_consho_payment', ['pid' => self::ORDER, 'amount' => '40', 'method' => 'chargebackReversal', 'payoutReference' => 'chb_1']);
        $this->connection->insert('tl_consho_provider_event', ['pid' => self::ORDER, 'kind' => 'chargeback', 'reference' => 'chb_1', 'amount' => '40', 'state' => 'open', 'reversedAt' => 150]);

        $this->recorded()->handle(self::ORDER, false, 200);

        self::assertCount(1, $this->mails);
    }

    public function testBeiVorkasseGibtEsDieRechnungSchonUndDieMailKommtOhneAnhang(): void
    {
        $this->connection->update('tl_consho_order', ['paymentMethod' => self::PREPAYMENT], ['id' => self::ORDER]);
        $this->pay('40');

        $this->recorded()->handle(self::ORDER, false, 100);

        self::assertSame([], $this->issued);
        self::assertSame([[self::ORDER, null, (string) $this->orderPage, false]], $this->mails);
    }

    public function testEineStornierteBestellungSchicktKeinZahlungErhalten(): void
    {
        $this->connection->update('tl_consho_order', ['cancelledAt' => 50], ['id' => self::ORDER]);

        $this->recorded()->handle(self::ORDER, false, 100);

        self::assertSame([], $this->mails);
        self::assertSame([], $this->advanced);
    }

    public function testOhneBestellseiteKeineMailAberDieRechnungEntsteht(): void
    {
        $this->orderPage = null;
        $this->pay('40');

        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects(self::once())->method('warning')->with(self::stringContains('WEB-00080'));

        $this->recorded($logger)->handle(self::ORDER, true, 100);

        self::assertSame([self::ORDER], $this->issued);
        self::assertSame([], $this->mails);
    }

    /**
     * Abo-5 (P35): the payment that settles the order wakes a dormant
     * subscription at once — a partial payment does not even ask.
     */
    public function testDieBegleichendeZahlungFragtNachDenAbos(): void
    {
        $subscriptions = $this->createMock(SubscriptionDelinquencyRun::class);
        $subscriptions->method('afterPayment')->willReturnCallback(function (int $orderId, int $now): array {
            $this->asked[] = [$orderId, $now];

            return [];
        });

        $this->pay('10');
        $this->recorded(subscriptions: $subscriptions)->handle(self::ORDER, false, 100);
        self::assertSame([], $this->asked, 'Teilzahlung');

        $this->pay('30');
        $this->recorded(subscriptions: $subscriptions)->handle(self::ORDER, false, 200);
        self::assertSame([[self::ORDER, 200]], $this->asked);
    }

    /**
     * Abo-5: "active again" came one second before "payment received".
     * First the payment, then the subscription — and without an order page the
     * subscription all the same.
     */
    public function testErstDieZahlungsmailDannDasAbo(): void
    {
        $subscriptions = $this->createMock(SubscriptionDelinquencyRun::class);
        $subscriptions->method('afterPayment')->willReturnCallback(function (int $orderId): array {
            $this->asked[] = [$orderId, \count($this->mails)];

            return [];
        });

        $this->pay('40');
        $this->recorded(subscriptions: $subscriptions)->handle(self::ORDER, false, 100);

        self::assertSame([[self::ORDER, 1]], $this->asked, 'die Zahlungsmail war schon draußen');
    }

    public function testOhneBestellseiteWerdenDieAbosTrotzdemGefragt(): void
    {
        $this->orderPage = null;
        $subscriptions = $this->createMock(SubscriptionDelinquencyRun::class);
        $subscriptions->expects(self::once())->method('afterPayment')->willReturn([]);

        $this->pay('40');
        $this->recorded(subscriptions: $subscriptions)->handle(self::ORDER, false, 100);
    }

    public function testEinFehlerBeiDenAbosHaeltDieZahlungNichtAuf(): void
    {
        $subscriptions = $this->createMock(SubscriptionDelinquencyRun::class);
        $subscriptions->method('afterPayment')->willThrowException(new \RuntimeException('db gone'));

        $this->pay('40');
        $this->recorded(subscriptions: $subscriptions)->handle(self::ORDER, true, 100);

        self::assertCount(1, $this->mails, '„Zahlung erhalten" geht trotzdem');
    }

    /** @var list<array{int, int}> order and time of each afterPayment() */
    private array $asked = [];

    private function pay(string $amount): void
    {
        $this->connection->insert('tl_consho_payment', ['pid' => self::ORDER, 'amount' => $amount]);
    }

    private function recorded(LoggerInterface|null $logger = null, SubscriptionDelinquencyRun|null $subscriptions = null): PaymentRecorded
    {
        $orders = $this->createStub(PaymentChangeRepositoryInterface::class);
        $orders->method('lockOrder')->willReturnCallback(function (int $id): array|null {
            $row = $this->connection->fetchAssociative('SELECT * FROM tl_consho_order WHERE id = ?', [$id]);

            return false === $row ? null : array_map(static fn ($v): string => (string) $v, $row);
        });

        $orders->method('chargebackAmounts')->willReturnCallback(fn (int $id): array => array_map('strval', $this->connection->fetchFirstColumn(
            "SELECT amount FROM tl_consho_payment WHERE pid = ? AND method IN ('chargeback', 'chargebackReversal')",
            [$id],
        )));

        $methods = $this->createStub(PaymentMethodLookupInterface::class);
        $methods->method('byId')->willReturnCallback(static fn (int $id): PaymentMethod => match ($id) {
            self::ONLINE => new PaymentMethod(self::ONLINE, 'test', 'Testzahlung', []),
            default => new PaymentMethod(self::PREPAYMENT, 'prepayment', 'Vorkasse', []),
        });

        $test = new TestPaymentHandler($this->createStub(UrlGeneratorInterface::class));
        $prepayment = new PrepaymentHandler();
        $handlers = new PaymentHandlers(new ServiceLocator(['test' => static fn () => $test, 'prepayment' => static fn () => $prepayment]), '1');

        $documents = $this->createStub(DocumentIssuerInterface::class);
        $documents->method('hasDocument')->willReturnCallback(fn (int $orderId, DocumentType $type): bool => [] !== $this->issued);
        $documents->method('issueOnce')->willReturnCallback(function (int $orderId): int {
            $this->issued[] = $orderId;

            return 55;
        });

        $archiver = $this->createStub(DocumentArchiverInterface::class);
        $archiver->method('archive')->willReturnCallback(function (int $id): void {
            $this->archived[] = $id;
        });

        $statuses = $this->createStub(OrderStatusAdvancer::class);
        $statuses->method('advance')->willReturnCallback(function (int $orderId, OrderEvent $event): null {
            $this->advanced[] = $event;

            return null;
        });

        $links = $this->createStub(OrderPageLink::class);
        $links->method('forMail')->willReturnCallback(fn (): string|null => $this->orderPage);

        $mail = $this->createStub(OrderEventMail::class);
        $mail->method('paymentReceived')->willReturnCallback(function (int $orderId, int|null $invoiceId, string $viewUrl, bool $copyOperator): bool {
            $this->mails[] = [$orderId, $invoiceId, $viewUrl, $copyOperator];

            return true;
        });

        return new PaymentRecorded(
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
            $logger ?? $this->createStub(LoggerInterface::class),
            null,
            $subscriptions,
        );
    }
}
