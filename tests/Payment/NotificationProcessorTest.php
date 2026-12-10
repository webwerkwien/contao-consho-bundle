<?php declare(strict_types=1);

namespace Webwerkwien\ContaoConshoBundle\Tests\Payment;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use Symfony\Component\DependencyInjection\ServiceLocator;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Webwerkwien\ContaoConshoBundle\Order\PaymentRecorded;
use Webwerkwien\ContaoConshoBundle\Payment\Aftermath\ProviderEventBooker;
use Webwerkwien\ContaoConshoBundle\Payment\ProviderEvent;
use Webwerkwien\ContaoConshoBundle\Payment\AttemptState;
use Webwerkwien\ContaoConshoBundle\Payment\NotificationProcessor;
use Webwerkwien\ContaoConshoBundle\Payment\NotificationResult;
use Webwerkwien\ContaoConshoBundle\Payment\PaymentAttempt;
use Webwerkwien\ContaoConshoBundle\Payment\PaymentHandlerInterface;
use Webwerkwien\ContaoConshoBundle\Payment\PaymentHandlers;
use Webwerkwien\ContaoConshoBundle\Payment\PaymentMethod;
use Webwerkwien\ContaoConshoBundle\Payment\PaymentMethodLookupInterface;
use Webwerkwien\ContaoConshoBundle\Payment\TestPaymentHandler;
use Webwerkwien\ContaoConshoBundle\Subscription\SubscriptionMandates;

/**
 * 7.4 and section 12 with the real test provider: twice → one payment,
 * wrong signature → nothing, unknown → 404, a payment after cancellation
 * is booked (Z3).
 */
class NotificationProcessorTest extends TestCase
{
    private const TOKEN = 'aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa';

    private const SECRET = 'geheim-geheim-geheim';

    private InMemoryPaymentAttempts $attempts;

    private Connection $connection;

    /** @var list<array{int, bool}> order id and online flag of every PaymentRecorded call */
    private array $handled = [];

    private \Throwable|null $consequencesFail = null;

    protected function setUp(): void
    {
        $this->attempts = new InMemoryPaymentAttempts();
        $this->attempts->add(new PaymentAttempt(3, 1, 7, 'test', AttemptState::Open, '13.9000', 'EUR', 'TEST-SESSION-3', '', ''), self::TOKEN);
        $this->connection = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
    }

    public function testEineBezahltMeldungBuchtGenauEinmal(): void
    {
        $processor = $this->processor();

        self::assertSame(200, $processor->process(self::TOKEN, $this->paid(), 100));
        self::assertSame(200, $processor->process(self::TOKEN, $this->paid(), 101));

        self::assertCount(1, $this->attempts->payments);
        self::assertSame(['attempt' => 3, 'amount' => '13.9000', 'reference' => 'T-1', 'method' => 'Test'], $this->attempts->payments[0]);
        self::assertSame(AttemptState::Succeeded, $this->attempts->attempts[3]->state);
        self::assertSame('TEST-SESSION-3', $this->attempts->attempts[3]->providerReference, 'die Referenz für weitere Meldungen bleibt');
        self::assertSame(2, $this->attempts->locks, 'jede Meldung sperrt, bevor sie entscheidet');
        self::assertFalse($this->connection->isTransactionActive());
    }

    /**
     * How the customer paid within the method goes onto the payment row,
     * as the provider's code; a code that is none is dropped.
     */
    public function testDieTatsaechlicheMethodeKommtAufDieZahlung(): void
    {
        $request = $this->signed(['attempt' => 3, 'for' => 'TEST-SESSION-3', 'event' => 'paid', 'amount' => '13.90', 'currency' => 'EUR', 'reference' => 'T-1', 'instrument' => 'CreditCard']);

        self::assertSame(200, $this->processor()->process(self::TOKEN, $request, 100));

        self::assertSame('creditcard', $this->attempts->payments[0]['instrument'] ?? null);
        self::assertSame('', NotificationResult::paid('1', 'EUR', 'x', 'x', '', 'kredit karte')->instrument, 'kein Code: nichts statt eines verstümmelten');
    }

    /**
     * If the lock and the early exit were both passed after all: the unique
     * key refuses the second row, and the answer stays 200.
     */
    public function testDerEindeutigeSchluesselHaeltAuchOhneFruehausstieg(): void
    {
        $this->attempts->payments[] = ['attempt' => 3, 'amount' => '13.9000', 'reference' => 'T-1', 'method' => 'Test'];

        self::assertSame(200, $this->processor()->process(self::TOKEN, $this->paid(), 100));
        self::assertCount(1, $this->attempts->payments);
        self::assertSame(AttemptState::Open, $this->attempts->attempts[3]->state, 'zurückgerollt');
        self::assertFalse($this->connection->isTransactionActive());
    }

    public function testNachEinemAbbruchWirdAngekommenesGeldTrotzdemGebucht(): void
    {
        $this->attempts->setState(3, AttemptState::Cancelled, 50);

        self::assertSame(200, $this->processor()->process(self::TOKEN, $this->paid(), 100));

        self::assertCount(1, $this->attempts->payments);
        self::assertSame(AttemptState::Succeeded, $this->attempts->attempts[3]->state);
    }

    public function testEinAndererBetragWirdGebuchtUndProtokolliert(): void
    {
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects(self::once())->method('warning')->with(self::stringContains('5.0000 received, 13.9000 expected'));

        self::assertSame(200, $this->processor($logger)->process(self::TOKEN, $this->paid('5.00'), 100));
        self::assertSame('5.0000', $this->attempts->payments[0]['amount']);
    }

    public function testEineFalscheUnterschriftSchreibtNichts(): void
    {
        $request = $this->paid();
        $request->headers->set(TestPaymentHandler::SIGNATURE_HEADER, str_repeat('0', 64));

        self::assertSame(400, $this->processor()->process(self::TOKEN, $request, 100));
        self::assertSame([], $this->attempts->payments);
        self::assertSame(0, $this->attempts->locks);
        self::assertSame(AttemptState::Open, $this->attempts->attempts[3]->state);
    }

    /**
     * A-6: a genuine message — the module's checks all passed — about another
     * payment of the same provider, or in another currency, pays nothing. The
     * core checks it for every module, not each module for itself.
     */
    public function testEineEchteMeldungUeberEtwasAnderesSchreibtNichts(): void
    {
        $handler = $this->createStub(PaymentHandlerInterface::class);
        $handler->method('handleNotification')->willReturnOnConsecutiveCalls(
            NotificationResult::paid('13.90', 'EUR', 'cs_other', 'ch_1'),
            NotificationResult::paid('13.90', 'CHF', 'cs_1', 'ch_1'),
            NotificationResult::failed('cs_other'),
        );
        $processor = $this->moduleProcessor($handler, $this->createStub(SubscriptionMandates::class));

        self::assertSame(400, $processor->process(self::TOKEN, new Request(), 100), 'andere Referenz');
        self::assertSame(400, $processor->process(self::TOKEN, new Request(), 101), 'andere Währung');
        self::assertSame(400, $processor->process(self::TOKEN, new Request(), 102), 'auch ein Fehlschlag nur für den eigenen Versuch');

        self::assertSame([], $this->attempts->payments);
        self::assertSame(3, $this->attempts->locks, 'geprüft an der gesperrten Zeile');
        self::assertSame(AttemptState::Open, $this->attempts->attempts[3]->state);
    }

    /**
     * Checked against the locked row: the reference written between reading
     * and locking counts.
     */
    public function testEsZaehltDieReferenzDerGesperrtenZeile(): void
    {
        $handler = $this->createStub(PaymentHandlerInterface::class);
        $handler->method('handleNotification')->willReturn(NotificationResult::paid('13.90', 'EUR', 'cs_late', 'ch_1'));
        $processor = $this->moduleProcessor($handler, $this->createStub(SubscriptionMandates::class));
        $this->attempts->attempts[3] = new PaymentAttempt(3, 1, 7, 'card', AttemptState::Open, '13.9000', 'EUR', '', '', '');
        $this->attempts->onLock = function (): void {
            $this->attempts->attempts[3] = new PaymentAttempt(3, 1, 7, 'card', AttemptState::Pending, '13.9000', 'EUR', 'cs_late', '', '');
        };

        self::assertSame(200, $processor->process(self::TOKEN, new Request(), 100));
        self::assertCount(1, $this->attempts->payments);
    }

    /**
     * An attempt that never set anything up at the provider (no reference)
     * takes no notification — but while it is live, a charge may be answered
     * before charge() has returned: the provider is asked to send again.
     */
    public function testEinVersuchOhneReferenzNimmtKeineMeldung(): void
    {
        $handler = $this->createStub(PaymentHandlerInterface::class);
        $handler->method('handleNotification')->willReturn(NotificationResult::paid('13.90', 'EUR', 'cs_1', 'ch_1'));
        $processor = $this->moduleProcessor($handler, $this->createStub(SubscriptionMandates::class));

        foreach ([AttemptState::Open, AttemptState::Pending] as $state) {
            $this->attempts->attempts[3] = new PaymentAttempt(3, 1, 7, 'card', $state, '13.9000', 'EUR', '', '', '');
            self::assertSame(503, $processor->process(self::TOKEN, new Request(), 100), $state->value.': noch einmal senden');
        }

        foreach ([AttemptState::Failed, AttemptState::Cancelled] as $state) {
            $this->attempts->attempts[3] = new PaymentAttempt(3, 1, 7, 'card', $state, '13.9000', 'EUR', '', '', '');
            self::assertSame(400, $processor->process(self::TOKEN, new Request(), 100), $state->value);
        }

        self::assertSame([], $this->attempts->payments);
    }

    /**
     * A charge without a reference: while open, charge() may still be
     * running — send again. Once it is no longer open, its outcome was
     * unknown (charge() threw) and no reference will come: the one the
     * handler vouches for is taken.
     */
    #[DataProvider('abbuchungOhneReferenz')]
    public function testEineAbbuchungOhneReferenzUebernimmtSie(AttemptState $state, int $status, int $payments): void
    {
        $handler = $this->createStub(PaymentHandlerInterface::class);
        $handler->method('handleNotification')->willReturn(NotificationResult::paid('13.90', 'EUR', 'ch_1', 'ch_1'));
        $processor = $this->moduleProcessor($handler, $this->createStub(SubscriptionMandates::class));
        $this->attempts->attempts[3] = new PaymentAttempt(3, 1, 7, 'card', $state, '13.9000', 'EUR', '', '', '', charge: true);

        self::assertSame($status, $processor->process(self::TOKEN, new Request(), 100));
        self::assertCount($payments, $this->attempts->payments);
    }

    /**
     * @return iterable<string, array{AttemptState, int, int}>
     */
    public static function abbuchungOhneReferenz(): iterable
    {
        yield 'offen: charge() läuft noch, noch einmal senden' => [AttemptState::Open, 503, 0];
        yield 'ausstehend nach einer Ausnahme' => [AttemptState::Pending, 200, 1];
        yield 'nach dem Rückfall auf Rechnung' => [AttemptState::Cancelled, 200, 1];
    }

    public function testDieWaehrungZaehltOhneUnterschiedDerSchreibweise(): void
    {
        self::assertSame(200, $this->processor()->process(self::TOKEN, $this->paid(currency: 'eur'), 100));
        self::assertCount(1, $this->attempts->payments);
    }

    public function testUnbekannterVersuchOderAbgeschalteterAnbieterSind404(): void
    {
        self::assertSame(404, $this->processor()->process(str_repeat('b', 64), $this->paid(), 100));
        self::assertSame(404, $this->processor(testPayment: null)->process(self::TOKEN, $this->paid(), 100));
        self::assertSame([], $this->attempts->payments);
    }

    public function testFehlgeschlagenNurFuerOffeneVersucheUndOhneZahlung(): void
    {
        self::assertSame(200, $this->processor()->process(self::TOKEN, $this->signed(['attempt' => 3, 'for' => 'TEST-SESSION-3', 'event' => 'failed']), 100));
        self::assertSame(AttemptState::Failed, $this->attempts->attempts[3]->state);

        $this->attempts->setState(3, AttemptState::Succeeded, 101);
        self::assertSame(200, $this->processor()->process(self::TOKEN, $this->signed(['attempt' => 3, 'for' => 'TEST-SESSION-3', 'event' => 'failed']), 102));
        self::assertSame(AttemptState::Succeeded, $this->attempts->attempts[3]->state, 'bezahlt bleibt bezahlt');
        self::assertSame([], $this->attempts->payments);
    }

    public function testEineUnwichtigeMeldungSperrtNichts(): void
    {
        self::assertSame(200, $this->processor()->process(self::TOKEN, $this->signed(['attempt' => 3, 'event' => 'refund.created']), 100));
        self::assertSame(0, $this->attempts->locks);
    }

    /**
     * D-1: invoice, status and mail run after the booking — once, even when
     * the provider sends the notification twice.
     */
    public function testDieFolgenLaufenGenauEinmalNachDerBuchung(): void
    {
        $processor = $this->processor();

        $processor->process(self::TOKEN, $this->paid(), 100);
        $processor->process(self::TOKEN, $this->paid(), 101);

        self::assertSame([[1, true]], $this->handled);
    }

    public function testOhneBuchungGibtEsKeineFolgen(): void
    {
        $this->processor()->process(self::TOKEN, $this->signed(['attempt' => 3, 'for' => 'TEST-SESSION-3', 'event' => 'failed']), 100);

        self::assertSame([], $this->handled);
    }

    /**
     * The money is booked. A 500 now would make the provider resend a payment
     * that is long in.
     */
    public function testScheiternDieFolgenBleibtEs200(): void
    {
        $this->consequencesFail = new \RuntimeException('Mailserver weg');
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects(self::once())->method('error')->with(self::stringContains('The consequences of the payment of attempt 3 failed: Mailserver weg'));

        self::assertSame(200, $this->processor($logger)->process(self::TOKEN, $this->paid(), 100));
        self::assertCount(1, $this->attempts->payments);
    }

    /**
     * P93: the mandate from the payment notification goes to the subscription —
     * with the attempt's payment method, in the same transaction as the money.
     */
    public function testDasMandatEinesFolgezahlungsModulsKommtAnsAbo(): void
    {
        $handler = new FakeRecurringHandler();
        $handler->notification = NotificationResult::paid('13.90', 'EUR', 'cs_1', 'ch_1', ' cus_1|pm_2 ');

        $mandates = $this->createMock(SubscriptionMandates::class);
        $mandates->expects(self::once())->method('record')
            ->willReturnCallback(function (int $orderId, int $methodId, string $mandate, int $now): int {
                self::assertSame([1, 7, 'cus_1|pm_2', 100], [$orderId, $methodId, $mandate, $now]);
                self::assertTrue($this->connection->isTransactionActive(), 'mit dem Geld, nicht danach');

                return 1;
            });

        self::assertSame(200, $this->moduleProcessor($handler, $mandates)->process(self::TOKEN, new Request(), 100));
        self::assertCount(1, $this->attempts->payments);
    }

    public function testEinModulOhneFolgezahlungenHinterlegtKeinMandat(): void
    {
        $handler = $this->createStub(PaymentHandlerInterface::class);
        $handler->method('handleNotification')->willReturn(NotificationResult::paid('13.90', 'EUR', 'cs_1', 'ch_1', 'cus_1'));

        $mandates = $this->createMock(SubscriptionMandates::class);
        $mandates->expects(self::never())->method('record');

        self::assertSame(200, $this->moduleProcessor($handler, $mandates)->process(self::TOKEN, new Request(), 100));
        self::assertCount(1, $this->attempts->payments);
    }

    public function testFehlgeschlagenHinterlegtKeinMandat(): void
    {
        $handler = new FakeRecurringHandler();
        $handler->notification = NotificationResult::failed('cs_1');

        $mandates = $this->createMock(SubscriptionMandates::class);
        $mandates->expects(self::never())->method('record');

        self::assertSame(200, $this->moduleProcessor($handler, $mandates)->process(self::TOKEN, new Request(), 100));
    }

    /**
     * Spec 9, N1: a chargeback arrives on an attempt long succeeded — booked,
     * inside the transaction, and answered 200 like before.
     */
    public function testEreignisseZuEinemErfolgreichenVersuchWerdenGebucht(): void
    {
        $event = ProviderEvent::chargeback('chb_1', '13.90', 'EUR', '', 100);
        $handler = $this->createStub(PaymentHandlerInterface::class);
        $handler->method('handleNotification')->willReturn(NotificationResult::paid('13.90', 'EUR', 'cs_1', 'ch_1')->withEvents($event));

        $booker = $this->createMock(ProviderEventBooker::class);
        $booker->expects(self::exactly(2))->method('book')
            ->willReturnCallback(function (int $orderId, int $attemptId, array $events, int $now) use ($event): int {
                self::assertSame([1, 3, [$event]], [$orderId, $attemptId, $events]);
                self::assertTrue($this->connection->isTransactionActive(), 'unter der Sperre des Versuchs');

                return 1;
            });

        $processor = $this->moduleProcessor($handler, $this->createStub(SubscriptionMandates::class), $booker);

        // The first message books the money and the event, the second only the event.
        self::assertSame(200, $processor->process(self::TOKEN, new Request(), 100));
        self::assertSame(200, $processor->process(self::TOKEN, new Request(), 200));
        self::assertCount(1, $this->attempts->payments);
    }

    public function testEineMeldungUeberEtwasAnderesBuchtKeineEreignisse(): void
    {
        $handler = $this->createStub(PaymentHandlerInterface::class);
        $handler->method('handleNotification')->willReturn(NotificationResult::paid('13.90', 'EUR', 'cs_OTHER', 'ch_1')->withEvents(ProviderEvent::chargeback('chb_1', '13.90', 'EUR', '', 100)));

        $booker = $this->createMock(ProviderEventBooker::class);
        $booker->expects(self::never())->method('book');

        self::assertSame(400, $this->moduleProcessor($handler, $this->createStub(SubscriptionMandates::class), $booker)->process(self::TOKEN, new Request(), 100));
    }

    private function moduleProcessor(PaymentHandlerInterface $handler, SubscriptionMandates $mandates, ProviderEventBooker|null $booker = null): NotificationProcessor
    {
        $this->attempts = new InMemoryPaymentAttempts();
        $this->attempts->add(new PaymentAttempt(3, 1, 7, 'card', AttemptState::Open, '13.9000', 'EUR', 'cs_1', '', ''), self::TOKEN);

        $methods = $this->createMock(PaymentMethodLookupInterface::class);
        $methods->method('byId')->willReturn(new PaymentMethod(7, 'card', 'Karte', []));

        return new NotificationProcessor(
            $this->connection,
            $this->attempts,
            $methods,
            new PaymentHandlers(new ServiceLocator(['card' => static fn () => $handler])),
            $this->createStub(PaymentRecorded::class),
            $this->createStub(LoggerInterface::class),
            $mandates,
            null,
            $booker,
        );
    }

    private function paid(string $amount = '13.90', string $for = 'TEST-SESSION-3', string $currency = 'EUR'): Request
    {
        return $this->signed(['attempt' => 3, 'for' => $for, 'event' => 'paid', 'amount' => $amount, 'currency' => $currency, 'reference' => 'T-1']);
    }

    /**
     * @param array<string, int|string> $data
     */
    private function signed(array $data): Request
    {
        $body = json_encode($data, JSON_THROW_ON_ERROR);
        $request = new Request([], [], [], [], [], ['REQUEST_METHOD' => 'POST'], $body);
        $request->headers->set(TestPaymentHandler::SIGNATURE_HEADER, TestPaymentHandler::sign($body, self::SECRET));

        return $request;
    }

    private function processor(LoggerInterface|null $logger = null, string|null $testPayment = '1'): NotificationProcessor
    {
        $methods = $this->createMock(PaymentMethodLookupInterface::class);
        $methods->method('byId')->willReturn(new PaymentMethod(7, 'test', 'Test', ['testSecret' => self::SECRET]));

        $handler = new TestPaymentHandler($this->createMock(UrlGeneratorInterface::class));

        $recorded = $this->createMock(PaymentRecorded::class);
        $recorded->method('handle')->willReturnCallback(function (int $orderId, bool $online): void {
            $this->handled[] = [$orderId, $online];

            if (null !== $this->consequencesFail) {
                throw $this->consequencesFail;
            }
        });

        return new NotificationProcessor(
            $this->connection,
            $this->attempts,
            $methods,
            new PaymentHandlers(new ServiceLocator(['test' => static fn () => $handler]), $testPayment),
            $recorded,
            $logger ?? $this->createMock(LoggerInterface::class),
        );
    }
}
