<?php declare(strict_types=1);

namespace Webwerkwien\ContaoConshoBundle\Tests\Subscription;

use Contao\CoreBundle\Filesystem\VirtualFilesystemInterface;
use Contao\CoreBundle\Intl\Countries;
use Doctrine\DBAL\Configuration;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Driver;
use Doctrine\DBAL\Driver\Connection as DriverConnection;
use Doctrine\DBAL\Driver\Middleware;
use Doctrine\DBAL\Driver\Middleware\AbstractConnectionMiddleware;
use Doctrine\DBAL\Driver\Middleware\AbstractDriverMiddleware;
use Doctrine\DBAL\Driver\Result as DriverResult;
use Doctrine\DBAL\Driver\Statement as DriverStatement;
use Doctrine\DBAL\DriverManager;
use PHPUnit\Framework\TestCase;
use Psr\Log\AbstractLogger;
use Psr\Log\NullLogger;
use Symfony\Component\DependencyInjection\ServiceLocator;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Webwerkwien\ContaoConshoBundle\Document\DbalDocumentRepository;
use Webwerkwien\ContaoConshoBundle\Document\DbalDocumentSource;
use Webwerkwien\ContaoConshoBundle\Document\DocumentArchiverInterface;
use Webwerkwien\ContaoConshoBundle\Document\DocumentIssuer;
use Webwerkwien\ContaoConshoBundle\Document\DocumentPayloadBuilder;
use Webwerkwien\ContaoConshoBundle\Notification\OrderEventMail;
use Webwerkwien\ContaoConshoBundle\Notification\OrderPageLink;
use Webwerkwien\ContaoConshoBundle\Order\DbalOrderStatusRepository;
use Webwerkwien\ContaoConshoBundle\Order\DbalOrderWriter;
use Webwerkwien\ContaoConshoBundle\Order\DbalPaymentChangeRepository;
use Webwerkwien\ContaoConshoBundle\Order\DeliveryContents;
use Webwerkwien\ContaoConshoBundle\Order\DeliveryReported;
use Webwerkwien\ContaoConshoBundle\Order\DeliveryStateCalculator;
use Webwerkwien\ContaoConshoBundle\Order\NumberRangeAllocator;
use Webwerkwien\ContaoConshoBundle\Order\OrderBalanceReader;
use Webwerkwien\ContaoConshoBundle\Order\OrderFactory;
use Webwerkwien\ContaoConshoBundle\Order\OrderProductRepositoryInterface;
use Webwerkwien\ContaoConshoBundle\Order\OrderStatusAdvancer;
use Webwerkwien\ContaoConshoBundle\Order\OrderStatusWriterInterface;
use Webwerkwien\ContaoConshoBundle\Order\PaymentRecorded;
use Webwerkwien\ContaoConshoBundle\Order\PaymentStateCalculator;
use Webwerkwien\ContaoConshoBundle\Order\StatusFlags;
use Webwerkwien\ContaoConshoBundle\Payment\ChargeResult;
use Webwerkwien\ContaoConshoBundle\Payment\DbalPaymentAttemptRepository;
use Webwerkwien\ContaoConshoBundle\Payment\DbalPaymentMethodRepository;
use Webwerkwien\ContaoConshoBundle\Payment\InvoicePaymentHandler;
use Webwerkwien\ContaoConshoBundle\Payment\NotificationProcessor;
use Webwerkwien\ContaoConshoBundle\Payment\NotificationResult;
use Webwerkwien\ContaoConshoBundle\Payment\PaymentHandlerInterface;
use Webwerkwien\ContaoConshoBundle\Payment\PaymentHandlers;
use Webwerkwien\ContaoConshoBundle\Payment\PrepaymentHandler;
use Webwerkwien\ContaoConshoBundle\Pricing\CartLinePriceSource;
use Webwerkwien\ContaoConshoBundle\Pricing\MoneyFormatter;
use Webwerkwien\ContaoConshoBundle\Subscription\DbalSubscriptionLock;
use Webwerkwien\ContaoConshoBundle\Subscription\SubscriptionBiller;
use Webwerkwien\ContaoConshoBundle\Subscription\SubscriptionBillingMethod;
use Webwerkwien\ContaoConshoBundle\Subscription\SubscriptionBillingRun;
use Webwerkwien\ContaoConshoBundle\Subscription\SubscriptionCalendar;
use Webwerkwien\ContaoConshoBundle\Subscription\SubscriptionChargeFallback;
use Webwerkwien\ContaoConshoBundle\Subscription\SubscriptionCharger;
use Webwerkwien\ContaoConshoBundle\Subscription\SubscriptionMandates;
use Webwerkwien\ContaoConshoBundle\Tax\CountryProvider;
use Webwerkwien\ContaoConshoBundle\Tax\TaxRateRepositoryInterface;
use Webwerkwien\ContaoConshoBundle\Tax\TaxResolver;
use Webwerkwien\ContaoConshoBundle\Tests\Change\TrackedWritesFactory;
use Webwerkwien\ContaoConshoBundle\Tests\Dca\DcaSchema;
use Webwerkwien\ContaoConshoBundle\Tests\Payment\FakePollingRecurringHandler;
use Webwerkwien\ContaoConshoBundle\Tests\Payment\FakeRecurringHandler;
use Webwerkwien\ContaoConshoBundle\Translation\ShopLanguages;
use Webwerkwien\ContaoConshoBundle\Translation\TranslationStorage;

/**
 * Abo-4b (P94–P97, P99) with real building blocks: real biller, real
 * follow-up order, real payment attempt, real payment row, real
 * invoice, real fallback "on invoice". Doubled are only the
 * payment module (FakeRecurringHandler), mail, order page and archive.
 *
 * FOR UPDATE as in SubscriptionBillingEndToEndTest: a DBAL middleware
 * strips the two words. All tables from the DCAs.
 */
final class SubscriptionChargeEndToEndTest extends TestCase
{
    private const ZONE = 'Europe/Vienna';

    private Connection $connection;

    private string $zone;

    private FakeRecurringHandler $card;

    /** Set: the module can be asked about an attempt. */
    private FakePollingRecurringHandler|null $polling = null;

    /** @var \ArrayObject<int, list<mixed>> */
    private \ArrayObject $mails;

    /** @var \ArrayObject<int, string> */
    private \ArrayObject $log;

    /** @var \ArrayObject<int, string> */
    private \ArrayObject $general;

    public static function withoutRowLock(string $sql): string
    {
        return (string) preg_replace('/\s+FOR\s+UPDATE\s*$/i', '', $sql, 1);
    }

    protected function setUp(): void
    {
        $this->zone = date_default_timezone_get();
        date_default_timezone_set(self::ZONE);
        $this->card = new FakeRecurringHandler();
        $this->mails = new \ArrayObject();
        $this->log = new \ArrayObject();
        $this->general = new \ArrayObject();

        $configuration = (new Configuration())->setMiddlewares([new class implements Middleware {
            public function wrap(Driver $driver): Driver
            {
                return new class($driver) extends AbstractDriverMiddleware {
                    public function connect(array $params): DriverConnection
                    {
                        return new class(parent::connect($params)) extends AbstractConnectionMiddleware {
                            public function prepare(string $sql): DriverStatement
                            {
                                return parent::prepare(SubscriptionChargeEndToEndTest::withoutRowLock($sql));
                            }

                            public function query(string $sql): DriverResult
                            {
                                return parent::query(SubscriptionChargeEndToEndTest::withoutRowLock($sql));
                            }

                            public function exec(string $sql): int|string
                            {
                                return parent::exec(SubscriptionChargeEndToEndTest::withoutRowLock($sql));
                            }
                        };
                    }
                };
            }
        }]);

        $this->connection = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true], $configuration);

        foreach ([
            'tl_consho_shop', 'tl_consho_number_range', 'tl_consho_order_status', 'tl_consho_payment_method', 'tl_consho_translation',
            'tl_consho_order', 'tl_consho_order_item', 'tl_consho_payment', 'tl_consho_delivery', 'tl_consho_delivery_item',
            'tl_consho_document', 'tl_consho_subscription', 'tl_consho_entitlement', 'tl_consho_withdrawal', 'tl_consho_withdrawal_item', 'tl_consho_complaint', 'tl_consho_complaint_item', 'tl_consho_price_reduction',
            'tl_consho_payment_attempt', 'tl_consho_cancellation',
        ] as $table) {
            DcaSchema::create($this->connection, $table);
        }

        DcaSchema::createCore($this->connection, 'tl_page');
        $this->connection->executeStatement("CREATE TABLE tl_files (id INTEGER PRIMARY KEY, uuid BLOB NULL, type TEXT NOT NULL DEFAULT '', hash TEXT NOT NULL DEFAULT '')");
        $this->connection->executeStatement('CREATE TABLE tl_member (id INTEGER PRIMARY KEY, "groups" BLOB NULL)');

        $this->seed();
    }

    protected function tearDown(): void
    {
        date_default_timezone_set($this->zone);
    }

    /**
     * P94, P97: paid → payment row, invoice after the module's trigger
     * (on payment), "invoice for the subscription" with the charge date instead of
     * "payment received".
     */
    public function testBezahltBuchtDieZahlungUndSchicktDieAbgebuchteFassung(): void
    {
        $this->card->charge = ChargeResult::paid('8.33', 'ch_1');
        $now = $this->at('2026-02-28 11:00');

        $billed = $this->billingRun()->run($now);

        self::assertCount(1, $billed);
        self::assertTrue($billed[0]->charged);
        $orderId = $billed[0]->orderId;
        $order = $this->order($orderId);
        self::assertSame([8, 'Karte'], [(int) $order['paymentMethod'], $order['paymentMethodTitle']]);
        self::assertSame($now, (int) $order['paymentSettledAt']);

        // The module received mandate, attempt and view with the subscription line.
        self::assertCount(1, $this->card->charges);
        [$attempt, $view, $mandate] = $this->card->charges[0];
        self::assertSame('cus_1|pm_2', $mandate);
        self::assertTrue($attempt->charge);
        self::assertSame('8.3300', $attempt->amount);
        self::assertSame(['WEB-00090-1'], array_map(static fn ($l): string => $l->subscriptionNumber, $view->subscriptionLines));

        $row = $this->connection->fetchAssociative('SELECT state, charge, providerReference FROM tl_consho_payment_attempt WHERE pid = ?', [$orderId]);
        self::assertSame(['succeeded', 1, 'ch_1'], [$row['state'], (int) $row['charge'], $row['providerReference']]);
        self::assertSame(['8.33'], array_map(static fn ($a): string => number_format((float) $a, 2), $this->connection->fetchFirstColumn('SELECT amount FROM tl_consho_payment WHERE pid = ?', [$orderId])));

        self::assertSame('RE-00001', $this->connection->fetchOne("SELECT documentNumber FROM tl_consho_document WHERE pid = ? AND type = 'invoice'", [$orderId]), 'Rechnung bei Zahlung');
        self::assertSame([['subscriptionInvoice', $orderId, 'WEB-00090-1', $now]], $this->mails->getArrayCopy());
    }

    /**
     * ZP-6 (ZV8): a provider whose notifications name another object than
     * the payment (PayPal: the order, the capture) keeps both apart.
     */
    public function testBezahltMitEigenerKennungFuerDenVersuch(): void
    {
        $this->card->charge = ChargeResult::paid('8.33', 'CAPTURE-1', 'ORDER-1');

        $orderId = $this->billingRun()->run($this->at('2026-02-28 11:00'))[0]->orderId;

        self::assertSame('ORDER-1', $this->connection->fetchOne('SELECT providerReference FROM tl_consho_payment_attempt WHERE pid = ?', [$orderId]));
        self::assertSame('CAPTURE-1', $this->connection->fetchOne('SELECT reference FROM tl_consho_payment WHERE pid = ?', [$orderId]));
    }

    /**
     * P95: failed → immediately "on invoice", without a fee, invoice and
     * mail as before; the mandate stays.
     */
    public function testFehlgeschlagenGehtSofortAufRechnung(): void
    {
        $this->card->charge = ChargeResult::failed('Karte abgelaufen');
        $now = $this->at('2026-02-28 11:00');

        $orderId = $this->billingRun()->run($now)[0]->orderId;

        $order = $this->order($orderId);
        self::assertSame([6, 'Auf Rechnung'], [(int) $order['paymentMethod'], $order['paymentMethodTitle']]);
        self::assertNull($order['paymentChangedAt'], 'der eine Wechsel bleibt dem Kunden');
        self::assertNull($order['paymentSettledAt']);
        self::assertGreaterThan($now, (int) $order['paymentDueAt'], 'Zahlungsziel aus der neuen Rechnung');
        self::assertEqualsWithDelta(8.33, (float) $order['grandTotal'], 0.001, 'ohne Gebühr');
        self::assertSame('failed', $this->connection->fetchOne('SELECT state FROM tl_consho_payment_attempt WHERE pid = ?', [$orderId]));
        self::assertSame('RE-00001', $this->connection->fetchOne("SELECT documentNumber FROM tl_consho_document WHERE pid = ? AND type = 'invoice'", [$orderId]));
        self::assertSame([['subscriptionInvoice', $orderId, 'WEB-00090-1', 0, 'failed']], $this->mails->getArrayCopy());
        self::assertSame(['cus_1|pm_2', 8], [$this->subscription()['mandate'], (int) $this->subscription()['mandateMethod']], 'das Mandat bleibt');
        self::assertContains('Charging follow-up order WEB-00091 failed: Karte abgelaufen.', $this->log->getArrayCopy());
        // Planned, not an error: info in the general channel.
        self::assertSame(['[info] Follow-up order WEB-00091 could not be charged and went "on account".'], $this->general->getArrayCopy());
        self::assertNotContains('Follow-up order WEB-00091 could not be charged and went "on account".', $this->log->getArrayCopy());

        // The next period is charged again.
        $this->card->charge = ChargeResult::paid('8.33', 'ch_2');
        $next = $this->billingRun()->run($this->at('2026-03-31 11:00'));
        self::assertSame(8, (int) $this->order($next[0]->orderId)['paymentMethod']);
        self::assertCount(2, $this->card->charges);
    }

    /**
     * The provider says the mandate itself is gone — the customer cancelled
     * it there: the order goes "on account" as in P95, and the mandate is
     * dropped, so the next period is billed "on account" without a charge
     * that can only fail again.
     */
    public function testEinBeimAnbieterGeloeschtesMandatWirdVerworfen(): void
    {
        $this->card->charge = ChargeResult::failed('Vereinbarung gekündigt', mandateGone: true);

        $orderId = $this->billingRun()->run($this->at('2026-02-28 11:00'))[0]->orderId;

        self::assertSame(6, (int) $this->order($orderId)['paymentMethod']);
        self::assertSame(['', 0], [$this->subscription()['mandate'], (int) $this->subscription()['mandateMethod']], 'das Mandat ist verworfen');
        self::assertContains('Charging follow-up order WEB-00091 failed: Vereinbarung gekündigt.', $this->log->getArrayCopy());
        self::assertContains('Subscription WEB-00090-1: the payment method reports its mandate gone at the provider; follow-up orders go "on account".', $this->log->getArrayCopy());

        $next = $this->billingRun()->run($this->at('2026-03-31 11:00'));
        self::assertSame(6, (int) $this->order($next[0]->orderId)['paymentMethod'], 'gleich auf Rechnung');
        self::assertCount(1, $this->card->charges, 'kein zweiter Versuch');
    }

    /**
     * The order goes "on account" before the mandate is dropped: a database
     * error there must not leave it waiting with its method.
     */
    public function testEinFehlerBeimVerwerfenHaeltDieBestellungNichtAuf(): void
    {
        $this->card->charge = ChargeResult::failed('Vereinbarung gekündigt', mandateGone: true);
        $mandates = $this->createMock(SubscriptionMandates::class);
        $mandates->method('drop')->willThrowException(new \RuntimeException('Datenbank weg'));

        $orderId = $this->billingRun($mandates)->run($this->at('2026-02-28 11:00'))[0]->orderId;

        self::assertSame(6, (int) $this->order($orderId)['paymentMethod'], 'auf Rechnung trotz Fehler');
        self::assertContains('Follow-up order WEB-00091: the mandate its payment method reports gone could not be dropped: Datenbank weg', $this->log->getArrayCopy());
    }

    /**
     * A module that throws has not said the charge failed: a timeout may
     * come after the provider took the money. The order stays with its
     * method, the attempt waits for the notification without a mail, and
     * only P96 puts it "on account" after 7 days. Before, the order went
     * "on account" at once and the customer could pay twice.
     */
    public function testEinWerfendesModulLaesstDenAusgangOffen(): void
    {
        $this->card->charge = new \RuntimeException('Anbieter nicht erreichbar');
        $now = $this->at('2026-02-28 11:00');

        $orderId = $this->billingRun()->run($now)[0]->orderId;

        self::assertSame(8, (int) $this->order($orderId)['paymentMethod'], 'nicht auf Rechnung');
        self::assertSame('pending', $this->connection->fetchOne('SELECT state FROM tl_consho_payment_attempt WHERE pid = ?', [$orderId]));
        self::assertFalse($this->connection->fetchOne("SELECT 1 FROM tl_consho_document WHERE pid = ? AND type = 'invoice'", [$orderId]));
        self::assertSame([], $this->mails->getArrayCopy(), 'keine Mail: ob abgebucht wird, weiß niemand');
        self::assertNull($this->charger()->charge($orderId, $now + 60), 'kein zweiter Versuch');
        self::assertCount(1, $this->card->charges);

        // The provider took the money after all: its notification books it.
        $this->card->notification = NotificationResult::paid('8.33', 'EUR', 'ch_1', 'ch_1');
        self::assertSame(200, $this->processor()->process($this->tokenOf($orderId), new Request(), $now + 600));

        self::assertSame($now + 600, (int) $this->order($orderId)['paymentSettledAt']);
        self::assertSame(8, (int) $this->order($orderId)['paymentMethod']);
    }

    /**
     * Without a notification, the thrown charge goes "on account" like a
     * pending one: after 7 days (P96).
     */
    public function testEinWerfendesModulOhneMeldungNachSiebenTagenAufRechnung(): void
    {
        $this->card->charge = new \RuntimeException('Anbieter nicht erreichbar');
        $orderId = $this->billingRun()->run($this->at('2026-02-28 11:00'))[0]->orderId;
        $createdAt = (int) $this->order($orderId)['createdAt'];

        self::assertSame([$orderId], $this->fallback()->lapse($createdAt + 7 * 86_400));
        self::assertSame(6, (int) $this->order($orderId)['paymentMethod']);

        // Money that arrives after all is booked (Z3), though the attempt
        // never learned its reference; the order then reads overpaid.
        $this->card->notification = NotificationResult::paid('8.33', 'EUR', 'ch_1', 'ch_1');
        self::assertSame(200, $this->processor()->process($this->tokenOf($orderId), new Request(), $createdAt + 8 * 86_400));
        self::assertSame('ch_1', $this->connection->fetchOne('SELECT providerReference FROM tl_consho_payment_attempt WHERE pid = ?', [$orderId]));
        self::assertSame(1, (int) $this->connection->fetchOne('SELECT COUNT(*) FROM tl_consho_payment WHERE pid = ?', [$orderId]));

        // From now on, the reference holds: another payment is refused.
        $this->card->notification = NotificationResult::paid('8.33', 'EUR', 'ch_9', 'ch_9');
        self::assertSame(400, $this->processor()->process($this->tokenOf($orderId), new Request(), $createdAt + 8 * 86_400 + 60));
    }

    /**
     * P94, P97: pending → no invoice, no mail; the provider's report
     * books and sends the charged version.
     */
    public function testAusstehendWartetAufDieMeldung(): void
    {
        $this->card->charge = ChargeResult::pending('sepa_1');
        $now = $this->at('2026-02-28 11:00');

        $orderId = $this->billingRun()->run($now)[0]->orderId;

        self::assertSame('pending', $this->connection->fetchOne('SELECT state FROM tl_consho_payment_attempt WHERE pid = ?', [$orderId]));
        self::assertFalse($this->connection->fetchOne("SELECT 1 FROM tl_consho_document WHERE pid = ? AND type = 'invoice'", [$orderId]));
        // E7: the customer learns that a charge is coming — with the period; the invoice follows with the payment.
        self::assertSame([['subscriptionChargePending', $orderId, 'WEB-00090-1', true]], $this->mails->getArrayCopy());

        // A second run does not charge again: the attempt is already there.
        self::assertNull($this->charger()->charge($orderId, $now + 60));
        self::assertCount(1, $this->mails, 'und schreibt auch nicht noch einmal');
        self::assertSame([], $this->charger()->chargeOutstanding($now + 60));
        self::assertCount(1, $this->card->charges);

        // Three days later the provider reports: paid.
        $this->card->notification = NotificationResult::paid('8.33', 'EUR', 'sepa_1', 'sepa_1');
        $paidAt = $now + 3 * 86_400;
        self::assertSame(200, $this->processor()->process($this->tokenOf($orderId), new Request(), $paidAt));

        self::assertSame($paidAt, (int) $this->order($orderId)['paymentSettledAt']);
        self::assertSame('RE-00001', $this->connection->fetchOne("SELECT documentNumber FROM tl_consho_document WHERE pid = ? AND type = 'invoice'", [$orderId]));
        self::assertSame([['subscriptionChargePending', $orderId, 'WEB-00090-1', true], ['subscriptionInvoice', $orderId, 'WEB-00090-1', $paidAt]], $this->mails->getArrayCopy());
    }

    /**
     * P95 via the report as well: a pending direct debit that the
     * provider later reports as failed.
     */
    public function testEineSpaeterFehlgeschlageneLastschriftGehtAufRechnung(): void
    {
        $this->card->charge = ChargeResult::pending('sepa_1');
        $now = $this->at('2026-02-28 11:00');
        $orderId = $this->billingRun()->run($now)[0]->orderId;

        $this->card->notification = NotificationResult::failed('sepa_1');
        self::assertSame(200, $this->processor()->process($this->tokenOf($orderId), new Request(), $now + 86_400));

        self::assertSame(6, (int) $this->order($orderId)['paymentMethod']);
        self::assertSame([['subscriptionChargePending', $orderId, 'WEB-00090-1', true], ['subscriptionInvoice', $orderId, 'WEB-00090-1', 0, 'failed']], $this->mails->getArrayCopy());
    }

    /**
     * A module that can be asked is asked before the order lapses: still
     * cleared, the order waits; paid meanwhile, it is booked. A module that
     * cannot be reached does not hold it back.
     */
    public function testNachSiebenTagenWirdEinAbfragbaresModulGefragt(): void
    {
        $this->polling = new FakePollingRecurringHandler($this->card);
        $this->card->charge = ChargeResult::pending('sepa_1');
        $orderId = $this->billingRun()->run($this->at('2026-02-28 11:00'))[0]->orderId;
        $createdAt = (int) $this->order($orderId)['createdAt'];
        $attemptId = (int) $this->connection->fetchOne('SELECT id FROM tl_consho_payment_attempt WHERE pid = ?', [$orderId]);

        $this->polling->poll = NotificationResult::pending('sepa_1');
        self::assertSame([], $this->fallback()->lapse($createdAt + 7 * 86_400));
        self::assertSame([$attemptId], $this->polling->polled);
        self::assertSame(8, (int) $this->order($orderId)['paymentMethod'], 'still cleared: not "on account"');
        self::assertSame('pending', $this->connection->fetchOne('SELECT state FROM tl_consho_payment_attempt WHERE id = ?', [$attemptId]));

        $this->polling->poll = new \RuntimeException('Anbieter nicht erreichbar');
        self::assertSame([$orderId], $this->fallback()->lapse($createdAt + 8 * 86_400));
        self::assertSame(6, (int) $this->order($orderId)['paymentMethod']);
        self::assertStringContainsString('Asking the provider about pending charge '.$attemptId.' failed', implode("\n", $this->log->getArrayCopy()));
    }

    public function testNachSiebenTagenBezahltGefundenWirdGebucht(): void
    {
        $this->polling = new FakePollingRecurringHandler($this->card);
        $this->card->charge = ChargeResult::pending('sepa_1');
        $orderId = $this->billingRun()->run($this->at('2026-02-28 11:00'))[0]->orderId;
        $createdAt = (int) $this->order($orderId)['createdAt'];

        $this->polling->poll = NotificationResult::paid('8.33', 'EUR', 'sepa_1', 'sepa_1');
        self::assertSame([], $this->fallback()->lapse($createdAt + 7 * 86_400));
        self::assertSame(8, (int) $this->order($orderId)['paymentMethod']);
        self::assertSame('succeeded', $this->connection->fetchOne('SELECT state FROM tl_consho_payment_attempt WHERE pid = ?', [$orderId]));
        self::assertSame(1, (int) $this->connection->fetchOne('SELECT COUNT(*) FROM tl_consho_payment WHERE pid = ?', [$orderId]));
        self::assertSame([], $this->fallback()->lapse($createdAt + 8 * 86_400), 'paid: nothing to lapse');
    }

    /**
     * Refused when asked: "on account" once, as after a notification saying
     * so — not a second time by the lapse that asked.
     */
    public function testNachSiebenTagenAbgelehntGefundenEinmalAufRechnung(): void
    {
        $this->polling = new FakePollingRecurringHandler($this->card);
        $this->card->charge = ChargeResult::pending('sepa_1');
        $orderId = $this->billingRun()->run($this->at('2026-02-28 11:00'))[0]->orderId;
        $createdAt = (int) $this->order($orderId)['createdAt'];

        $this->polling->poll = NotificationResult::failed('sepa_1');
        self::assertSame([$orderId], $this->fallback()->lapse($createdAt + 7 * 86_400), 'counted, though the refusal put it there');

        self::assertSame(6, (int) $this->order($orderId)['paymentMethod']);
        self::assertSame('failed', $this->connection->fetchOne('SELECT state FROM tl_consho_payment_attempt WHERE pid = ?', [$orderId]));
        self::assertSame([['subscriptionChargePending', $orderId, 'WEB-00090-1', true], ['subscriptionInvoice', $orderId, 'WEB-00090-1', 0, 'failed']], $this->mails->getArrayCopy());
        self::assertSame([], $this->fallback()->lapse($createdAt + 8 * 86_400));
    }

    /**
     * P96: pending for longer than 7 days → like P95, in the hourly run. Not
     * before, and the aborted attempt is reported to the module.
     */
    public function testNachSiebenTagenOhneAntwortAufRechnung(): void
    {
        $this->card->charge = ChargeResult::pending('sepa_1');
        $now = $this->at('2026-02-28 11:00');
        $orderId = $this->billingRun()->run($now)[0]->orderId;
        $createdAt = (int) $this->order($orderId)['createdAt'];

        self::assertSame([], $this->fallback()->lapse($createdAt + 7 * 86_400 - 1));
        self::assertSame(8, (int) $this->order($orderId)['paymentMethod']);

        self::assertSame([$orderId], $this->fallback()->lapse($createdAt + 7 * 86_400));
        self::assertSame(6, (int) $this->order($orderId)['paymentMethod']);
        self::assertSame('cancelled', $this->connection->fetchOne('SELECT state FROM tl_consho_payment_attempt WHERE pid = ?', [$orderId]));
        self::assertCount(1, $this->card->cancelled);
        self::assertSame([['subscriptionChargePending', $orderId, 'WEB-00090-1', true], ['subscriptionInvoice', $orderId, 'WEB-00090-1', 0, 'failed']], $this->mails->getArrayCopy());

        // A second run finds nothing more.
        self::assertSame([], $this->fallback()->lapse($createdAt + 8 * 86_400));
    }

    /**
     * P96 asks the ORDER: one whose charge never began also goes
     * on invoice after 7 days — before that the run catches up on the charge.
     */
    public function testEineNieBegonneneAbbuchungWirdNachgeholt(): void
    {
        $now = $this->at('2026-02-28 11:00');
        // The run dies between commit and charge: billed without a charger.
        $billed = $this->biller()->billDue(1, $now);
        self::assertNotNull($billed);
        self::assertTrue($billed->charged);
        self::assertFalse($this->connection->fetchOne('SELECT 1 FROM tl_consho_payment_attempt WHERE pid = ?', [$billed->orderId]));

        $this->card->charge = ChargeResult::paid('8.33', 'ch_1');
        self::assertSame([$billed->orderId], $this->charger()->chargeOutstanding($now + 3_600));
        self::assertNotNull($this->order($billed->orderId)['paymentSettledAt']);

        // Nothing twice.
        self::assertSame([], $this->charger()->chargeOutstanding($now + 7_200));
        self::assertNull($this->charger()->charge($billed->orderId, $now + 7_200));
        self::assertCount(1, $this->card->charges);
    }

    /**
     * Whoever is paying in the browser right now is not switched; a
     * paid or cancelled order is not either.
     */
    public function testDerRueckfallLaesstBezahltesUndKundenzahlungenInRuhe(): void
    {
        $this->card->charge = ChargeResult::pending('sepa_1');
        $now = $this->at('2026-02-28 11:00');
        $orderId = $this->billingRun()->run($now)[0]->orderId;
        $later = (int) $this->order($orderId)['createdAt'] + 8 * 86_400;

        $this->connection->insert('tl_consho_payment_attempt', ['pid' => $orderId, 'method' => 8, 'methodType' => 'card', 'state' => 'open', 'tokenHash' => str_repeat('f', 64), 'createdAt' => $later - 60, 'charge' => 0]);
        self::assertSame([], $this->fallback()->lapse($later), 'der Kunde zahlt gerade');

        $this->connection->delete('tl_consho_payment_attempt', ['tokenHash' => str_repeat('f', 64)]);
        $this->connection->insert('tl_consho_payment', ['pid' => $orderId, 'amount' => '1.0000', 'tstamp' => $later]);
        self::assertSame([], $this->fallback()->lapse($later), 'angezahlt');
        self::assertSame(8, (int) $this->order($orderId)['paymentMethod']);
    }

    /**
     * If the operator has already recorded a payment, the run does not
     * catch up on the charge — the full amount would overpay.
     */
    public function testNachholenNichtWennSchonGezahltWurde(): void
    {
        $now = $this->at('2026-02-28 11:00');
        $billed = $this->biller()->billDue(1, $now);
        self::assertNotNull($billed);
        $this->connection->insert('tl_consho_payment', ['pid' => $billed->orderId, 'amount' => '3.0000', 'tstamp' => $now]);

        $this->card->charge = ChargeResult::paid('8.33', 'ch_1');
        self::assertSame([], $this->charger()->chargeOutstanding($now + 3_600));
        self::assertNull($this->charger()->charge($billed->orderId, $now + 3_600), 'auch direkt nicht');
        self::assertSame([], $this->card->charges);

        $this->connection->delete('tl_consho_payment', ['pid' => $billed->orderId]);
        $this->connection->update('tl_consho_order', ['cancelledAt' => $now], ['id' => $billed->orderId]);
        self::assertSame([], $this->charger()->chargeOutstanding($now + 3_600), 'storniert');
        self::assertNull($this->charger()->charge($billed->orderId, $now + 3_600));
        self::assertSame([], $this->card->charges);
    }

    /**
     * If the money of a direct debit arrives only after the fallback,
     * it is booked (Z3) — but with "payment received", not with
     * "charged via on invoice".
     */
    public function testSpaetesGeldNachDemRueckfallIstZahlungErhalten(): void
    {
        $this->card->charge = ChargeResult::pending('sepa_1');
        $now = $this->at('2026-02-28 11:00');
        $orderId = $this->billingRun()->run($now)[0]->orderId;
        $lapsedAt = (int) $this->order($orderId)['createdAt'] + 7 * 86_400;
        self::assertSame([$orderId], $this->fallback()->lapse($lapsedAt));

        $this->card->notification = NotificationResult::paid('8.33', 'EUR', 'sepa_1', 'sepa_1');
        self::assertSame(200, $this->processor()->process($this->tokenOf($orderId), new Request(), $lapsedAt + 86_400));

        self::assertSame(
            [['subscriptionChargePending', $orderId, 'WEB-00090-1', true], ['subscriptionInvoice', $orderId, 'WEB-00090-1', 0, 'failed'], ['paymentReceived', $orderId]],
            $this->mails->getArrayCopy(),
        );
    }

    /**
     * Without "on invoice" in the shop the hourly run repeats
     * no warning — the finding from P24 says it. Cancelled orders
     * it does not even look for.
     */
    public function testDerRueckfallLaufWiederholtSichNichtImLog(): void
    {
        $this->card->charge = ChargeResult::pending('sepa_1');
        $now = $this->at('2026-02-28 11:00');
        $orderId = $this->billingRun()->run($now)[0]->orderId;
        $later = (int) $this->order($orderId)['createdAt'] + 8 * 86_400;
        $this->connection->update('tl_consho_payment_method', ['published' => 0], ['id' => 6]);
        $this->log->exchangeArray([]);

        self::assertSame([], $this->fallback()->lapse($later));
        self::assertSame([], $this->fallback()->lapse($later + 3_600));
        self::assertSame([], $this->log->getArrayCopy());

        $this->connection->update('tl_consho_payment_method', ['published' => 1], ['id' => 6]);
        $this->connection->update('tl_consho_order', ['cancelledAt' => $later], ['id' => $orderId]);
        self::assertSame([], $this->fallback()->lapse($later + 7_200), 'storniert');
        self::assertSame(8, (int) $this->order($orderId)['paymentMethod']);
    }

    /**
     * P99: the mandate's payment method is no longer published → "on
     * invoice", one log line, nothing charged.
     */
    public function testEineNichtMehrVerfuegbareZahlungsartRechnetAufRechnungAb(): void
    {
        $this->connection->update('tl_consho_payment_method', ['published' => 0], ['id' => 8]);

        $billed = $this->billingRun()->run($this->at('2026-02-28 11:00'));

        self::assertFalse($billed[0]->charged);
        self::assertSame(6, (int) $this->order($billed[0]->orderId)['paymentMethod']);
        self::assertSame([], $this->card->charges);
        self::assertContains('Subscription WEB-00090-1 was billed "on account": the payment method 8 of its mandate is not available any more.', $this->log->getArrayCopy());
        self::assertSame([['subscriptionInvoice', $billed[0]->orderId, 'WEB-00090-1', 0]], $this->mails->getArrayCopy());
    }

    public function testOhneMandatWieBisher(): void
    {
        $this->connection->update('tl_consho_subscription', ['mandate' => ''], ['id' => 1]);

        $billed = $this->billingRun()->run($this->at('2026-02-28 11:00'));

        self::assertFalse($billed[0]->charged);
        self::assertSame(6, (int) $this->order($billed[0]->orderId)['paymentMethod']);
        self::assertSame([], $this->log->getArrayCopy(), 'kein Mandat ist kein Befund');
    }

    // ── Building blocks ─────────────────────────────────────────────────────

    private function billingRun(?SubscriptionMandates $mandates = null): SubscriptionBillingRun
    {
        return new SubscriptionBillingRun($this->connection, $this->biller(), $this->links(), $this->mail(), $this->logger(), $this->charger($mandates));
    }

    private function charger(?SubscriptionMandates $mandates = null): SubscriptionCharger
    {
        $router = $this->createStub(UrlGeneratorInterface::class);
        $router->method('generate')->willReturnCallback(static fn (string $name, array $p): string => 'https://shop.test/'.$name.'/'.$p['token']);

        return new SubscriptionCharger(
            $this->connection,
            new DbalPaymentChangeRepository($this->connection, TrackedWritesFactory::create($this->connection)),
            new DbalPaymentMethodRepository($this->connection),
            $this->handlers(),
            new DbalPaymentAttemptRepository($this->connection, TrackedWritesFactory::create($this->connection)),
            $router,
            $mandates ?? new SubscriptionMandates($this->connection),
            $this->paymentRecorded(),
            $this->fallback(),
            $this->logger(),
        );
    }

    private function fallback(): SubscriptionChargeFallback
    {
        $methods = new DbalPaymentMethodRepository($this->connection);

        return new SubscriptionChargeFallback(
            $this->connection,
            new DbalPaymentChangeRepository($this->connection, TrackedWritesFactory::create($this->connection)),
            new SubscriptionBillingMethod($methods, $this->handlers(), $this->logger()),
            $methods,
            $this->handlers(),
            new DbalDocumentRepository($this->connection, TrackedWritesFactory::create($this->connection)),
            $this->issuer(),
            $this->createStub(DocumentArchiverInterface::class),
            $this->links(),
            $this->mail(),
            $this->logger(),
            $this->generalLogger(),
            fn (): NotificationProcessor => $this->processor(),
        );
    }

    /**
     * The general channel, with the level: "[info] …".
     */
    private function generalLogger(): AbstractLogger
    {
        return new class($this->general) extends AbstractLogger {
            /**
             * @param \ArrayObject<int, string> $log
             */
            public function __construct(private readonly \ArrayObject $log)
            {
            }

            public function log($level, \Stringable|string $message, array $context = []): void
            {
                $this->log->append('['.$level.'] '.$message);
            }
        };
    }

    private function processor(): NotificationProcessor
    {
        return new NotificationProcessor(
            $this->connection,
            new DbalPaymentAttemptRepository($this->connection, TrackedWritesFactory::create($this->connection)),
            new DbalPaymentMethodRepository($this->connection),
            $this->handlers(),
            $this->paymentRecorded(),
            $this->logger(),
            new SubscriptionMandates($this->connection),
            $this->fallback(),
        );
    }

    private function paymentRecorded(): PaymentRecorded
    {
        return new PaymentRecorded(
            $this->connection,
            TrackedWritesFactory::create($this->connection),
            new DbalPaymentChangeRepository($this->connection, TrackedWritesFactory::create($this->connection)),
            $this->balances(),
            new DbalPaymentMethodRepository($this->connection),
            $this->handlers(),
            $this->issuer(),
            $this->createStub(DocumentArchiverInterface::class),
            $this->statuses(),
            $this->links(),
            $this->mail(),
            new NullLogger(),
        );
    }

    private function biller(): SubscriptionBiller
    {
        $methods = new DbalPaymentMethodRepository($this->connection);

        $rates = $this->createStub(TaxRateRepositoryInterface::class);
        $rates->method('findRate')->willReturn('20.0000');
        $countries = $this->createStub(Countries::class);
        $countries->method('getCountryCodes')->willReturn(['AT', 'DE']);

        $factory = new OrderFactory(
            new NumberRangeAllocator($this->connection),
            $this->createStub(CartLinePriceSource::class),
            new TaxResolver($rates, new CountryProvider($countries)),
            $this->createStub(OrderProductRepositoryInterface::class),
            new DbalOrderWriter($this->connection, TrackedWritesFactory::create($this->connection)),
        );

        $deliveries = new DeliveryReported(
            $this->connection,
            TrackedWritesFactory::create($this->connection),
            new DbalPaymentChangeRepository($this->connection, TrackedWritesFactory::create($this->connection)),
            $this->balances(),
            $methods,
            $this->handlers(),
            $this->issuer(),
            $this->createStub(DocumentArchiverInterface::class),
            $this->statuses(),
            $this->createStub(OrderPageLink::class),
            $this->createStub(OrderEventMail::class),
            new MoneyFormatter(),
        );

        return new SubscriptionBiller(
            $this->connection,
            new DbalSubscriptionLock($this->connection),
            $factory,
            new SubscriptionBillingMethod($methods, $this->handlers(), $this->logger()),
            $deliveries,
            new DeliveryContents($this->connection, TrackedWritesFactory::create($this->connection), $this->balances()),
            new SubscriptionCalendar(self::ZONE),
            $this->createStub(DocumentArchiverInterface::class),
        );
    }

    private function handlers(): PaymentHandlers
    {
        $card = $this->polling ?? $this->card;

        return new PaymentHandlers(new ServiceLocator([
            PrepaymentHandler::getType() => static fn (): PaymentHandlerInterface => new PrepaymentHandler(),
            InvoicePaymentHandler::getType() => static fn (): PaymentHandlerInterface => new InvoicePaymentHandler(),
            FakeRecurringHandler::TYPE => static fn (): PaymentHandlerInterface => $card,
        ]));
    }

    private function mail(): OrderEventMail
    {
        $mails = $this->mails;
        $mail = $this->createMock(OrderEventMail::class);
        $mail->method('subscriptionInvoice')->willReturnCallback(static function (int $orderId, string $number, int $from, int $until, string $url, int $chargedAt = 0, bool $chargeFailed = false) use ($mails): bool {
            // "failed" only where it is set: the fallback (P95/P96) says so.
            $mails->append([...['subscriptionInvoice', $orderId, $number, $chargedAt], ...($chargeFailed ? ['failed'] : [])]);

            return true;
        });
        $mail->method('paymentReceived')->willReturnCallback(static function (int $orderId) use ($mails): bool {
            $mails->append(['paymentReceived', $orderId]);

            return true;
        });
        $mail->method('subscriptionChargePending')->willReturnCallback(static function (int $orderId, string $number, int $from, int $until) use ($mails): bool {
            $mails->append(['subscriptionChargePending', $orderId, $number, $from > 0 && $until > $from]);

            return true;
        });

        return $mail;
    }

    private function links(): OrderPageLink
    {
        $links = $this->createStub(OrderPageLink::class);
        $links->method('forMail')->willReturn('https://shop.test/bestellung');

        return $links;
    }

    private function logger(): AbstractLogger
    {
        return new class($this->log) extends AbstractLogger {
            /**
             * @param \ArrayObject<int, string> $log
             */
            public function __construct(private readonly \ArrayObject $log)
            {
            }

            public function log($level, \Stringable|string $message, array $context = []): void
            {
                $this->log->append((string) $message);
            }
        };
    }

    private function issuer(): DocumentIssuer
    {
        return new DocumentIssuer(
            new DbalDocumentRepository($this->connection, TrackedWritesFactory::create($this->connection)),
            new NumberRangeAllocator($this->connection),
            new DocumentPayloadBuilder(),
            new DbalDocumentSource($this->connection, new TranslationStorage($this->connection, TrackedWritesFactory::create($this->connection)), new ShopLanguages($this->connection), $this->createStub(VirtualFilesystemInterface::class), $this->balances()),
        );
    }

    private function statuses(): OrderStatusAdvancer
    {
        $writer = new class($this->connection) implements OrderStatusWriterInterface {
            public function __construct(private readonly Connection $connection)
            {
            }

            public function write(int $orderId, StatusFlags $status, int $now): void
            {
                $this->connection->update('tl_consho_order', ['orderStatus' => $status->id, 'tstamp' => $now], ['id' => $orderId]);
            }
        };

        return new OrderStatusAdvancer($this->connection, new DbalOrderStatusRepository($this->connection), $this->balances(), $writer);
    }

    private function balances(): OrderBalanceReader
    {
        return new OrderBalanceReader($this->connection, new PaymentStateCalculator(), new DeliveryStateCalculator());
    }

    /**
     * The notify token of the order's attempt is stored hashed — a charge
     * test sets one it knows.
     */
    private function tokenOf(int $orderId): string
    {
        $token = str_repeat('e', 64);
        $this->connection->update('tl_consho_payment_attempt', ['tokenHash' => hash('sha256', $token)], ['pid' => $orderId]);

        return $token;
    }

    /**
     * @return array<string, mixed>
     */
    private function order(int $orderId): array
    {
        $row = $this->connection->fetchAssociative('SELECT * FROM tl_consho_order WHERE id = ?', [$orderId]);
        self::assertIsArray($row);

        return $row;
    }

    /**
     * @return array<string, mixed>
     */
    private function subscription(): array
    {
        $row = $this->connection->fetchAssociative('SELECT * FROM tl_consho_subscription WHERE id = 1');
        self::assertIsArray($row);

        return $row;
    }

    private function seed(): void
    {
        $c = $this->connection;

        $c->insert('tl_consho_shop', ['id' => 1, 'title' => 'Testshop', 'country' => 'AT', 'vatId' => 'ATU12345678', 'fallbackLanguage' => 'de', 'paymentMethods' => serialize(['2', '6', '8']), 'invoiceCompany' => 'Muster', 'invoiceCountry' => 'AT']);
        $c->insert('tl_consho_number_range', ['pid' => 1, 'type' => 'order', 'prefix' => 'WEB-', 'padding' => 5, 'current' => 90]);
        $c->insert('tl_consho_number_range', ['pid' => 1, 'type' => 'invoice', 'prefix' => 'RE-', 'padding' => 5, 'current' => 0]);
        $c->insert('tl_consho_number_range', ['pid' => 1, 'type' => 'cancellation', 'prefix' => 'ST-', 'padding' => 5, 'current' => 0]);
        $c->insert('tl_consho_payment_method', ['id' => 2, 'type' => 'prepayment', 'title' => 'Vorkasse', 'published' => 1]);
        $c->insert('tl_consho_payment_method', ['id' => 6, 'type' => 'invoice', 'title' => 'Auf Rechnung', 'published' => 1, 'jsonData' => json_encode(['dueDays' => 14], JSON_THROW_ON_ERROR)]);
        $c->insert('tl_consho_payment_method', ['id' => 8, 'type' => FakeRecurringHandler::TYPE, 'title' => 'Karte', 'published' => 1]);

        $start = $this->at('2026-01-31 10:15');

        $c->insert('tl_consho_order', [
            'id' => 90, 'orderNumber' => 'WEB-00090', 'shop' => 1, 'member' => 7, 'language' => 'de', 'currency' => 'EUR', 'createdAt' => $start,
            'firstname' => 'John', 'lastname' => 'Muster', 'email' => 'kunde@example.org', 'company' => 'Muster GmbH',
            'billingStreet' => 'Hauptstraße 1', 'billingPostal' => '1100', 'billingCity' => 'Wien', 'billingCountry' => 'AT',
            'shippingCountry' => 'DE', 'vatId' => 'DE123456789', 'businessCustomer' => 1, 'paymentMethod' => 8, 'paymentMethodTitle' => 'Karte',
        ]);
        $c->insert('tl_consho_order_item', ['id' => 2, 'pid' => 90, 'lineType' => 'product', 'product' => 4, 'productName' => 'E-Book Kräuterkunde', 'sku' => 'EB-001', 'kind' => 'digital', 'quantity' => '2.0000', 'lineTotal' => '8.3300']);

        $c->insert('tl_consho_subscription', [
            'id' => 1, 'subscriptionNumber' => 'WEB-00090-1', 'shop' => 1, 'member' => 7, 'product' => 4, 'firstOrder' => 90, 'orderItem' => 2,
            'rule' => 1, 'ruleTitle' => 'Monatsabo', 'termLength' => 1, 'termUnit' => 'year', 'billingInterval' => 1, 'renewal' => 'indefinite',
            'quantity' => '2.0000', 'unitNet' => '4.1667', 'taxClass' => 3, 'currency' => 'EUR', 'reverseCharge' => 1, 'businessCustomer' => 1,
            'kind' => 'digital', 'terms' => 'Monatsabo, 1 Jahr',
            'startedAt' => $start, 'minimumEndsAt' => $this->at('2027-01-31 10:15'),
            'periodFrom' => $start, 'periodUntil' => $this->at('2026-02-28 10:15'), 'nextBillingAt' => $this->at('2026-02-28 10:15'),
            'mandate' => 'cus_1|pm_2', 'mandateMethod' => 8,
        ]);
        $c->insert('tl_consho_entitlement', ['id' => 30, 'pid' => 90, 'orderItem' => 2, 'subscription' => 1, 'validUntil' => $this->at('2026-02-28 10:15')]);
    }

    private function at(string $local): int
    {
        return (new \DateTimeImmutable($local, new \DateTimeZone(self::ZONE)))->getTimestamp();
    }
}
