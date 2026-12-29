<?php declare(strict_types=1);

namespace Webwerkwien\ContaoConshoBundle\Tests\Withdrawal;

use Doctrine\DBAL\Connection;
use PHPUnit\Framework\TestCase;
use Psr\Log\AbstractLogger;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use Symfony\Component\RateLimiter\RateLimiterFactory;
use Symfony\Component\RateLimiter\Storage\InMemoryStorage;
use Webwerkwien\ContaoConshoBundle\Notification\OrderEventMail;
use Webwerkwien\ContaoConshoBundle\Notification\OrderPageLink;
use Webwerkwien\ContaoConshoBundle\Order\DeliveryStateCalculator;
use Webwerkwien\ContaoConshoBundle\Order\OrderBalanceReader;
use Webwerkwien\ContaoConshoBundle\Order\PaymentStateCalculator;
use Webwerkwien\ContaoConshoBundle\Tests\Change\TrackedWritesFactory;
use Webwerkwien\ContaoConshoBundle\Withdrawal\DbalWithdrawalRepository;
use Webwerkwien\ContaoConshoBundle\Withdrawal\WithdrawalDeclaration;
use Webwerkwien\ContaoConshoBundle\Withdrawal\WithdrawalOutcome;
use Webwerkwien\ContaoConshoBundle\Withdrawal\WithdrawalRecorder;
use Webwerkwien\ContaoConshoBundle\Withdrawal\WithdrawalSource;
use Webwerkwien\ContaoConshoBundle\Withdrawal\WithdrawalWindowReader;
use Webwerkwien\ContaoConshoBundle\Tests\Dca\DcaSchema;
use Webwerkwien\ContaoConshoBundle\Tests\Dca\SqliteWithoutRowLocks;

/**
 * Record a withdrawal, then confirm it (Spec D 6.1, step 4). Real balances
 * and a real window on SQLite; the mail is a spy, its content is covered in
 * OrderEventMailTest.
 *
 * Schema as the DCA has it (a test schema must use the production column
 * names): tl_consho_withdrawal with (`pid`, `number`) unique, `part` and
 * `message` nullable.
 */
final class WithdrawalRecorderTest extends TestCase
{
    private const ORDER = 7;

    private const NOW = 1_790_000_000;

    private Connection $connection;

    /** @var list<array{orderId: int, withdrawal: array<string, mixed>, viewUrl: string, operatorCopy: bool}> */
    private array $mails = [];

    /** @var list<array{shopId: int, email: string, language: string, withdrawal: array<string, mixed>}> */
    private array $unassignedMails = [];

    private bool $mailWorks = true;

    private string|null $link = 'https://shop.test/bestellung?consho_order=abc';

    protected function setUp(): void
    {
        // The remainder is read under the order's lock; SQLite drops the clause.
        $this->connection = SqliteWithoutRowLocks::connection();
        SqliteWithoutRowLocks::$locked = [];
        DcaSchema::create($this->connection, 'tl_consho_shop');
        DcaSchema::create($this->connection, 'tl_consho_order');
        DcaSchema::create($this->connection, 'tl_consho_order_status');
        // From the DCA (WG-7), not a copy.
        DcaSchema::create($this->connection, 'tl_consho_payment');
        DcaSchema::create($this->connection, 'tl_consho_order_item');
        DcaSchema::create($this->connection, 'tl_consho_delivery');
        DcaSchema::create($this->connection, 'tl_consho_delivery_item');
        WithdrawalSchema::create($this->connection);

        $this->connection->insert('tl_consho_shop', ['id' => 1]);
        $this->connection->insert('tl_consho_order', ['id' => self::ORDER, 'shop' => 1, 'orderNumber' => 'WEB-00073', 'email' => 'kundin@example.org', 'grandTotal' => '30.0000']);
        $this->connection->insert('tl_consho_order_item', ['id' => 1, 'pid' => self::ORDER, 'productName' => 'Wanderstock', 'quantity' => '2.0000']);
        $this->connection->insert('tl_consho_order_item', ['id' => 2, 'pid' => self::ORDER, 'productName' => 'Kräutersalz', 'quantity' => '1.0000']);
        $this->connection->insert('tl_consho_order_item', ['id' => 3, 'pid' => self::ORDER, 'productName' => 'Versand', 'quantity' => '1.0000', 'lineType' => 'shipping']);
    }

    public function testGanzeBestellungWirdGespeichertUndBestaetigt(): void
    {
        $result = $this->recorder()->record(new WithdrawalDeclaration(self::ORDER, WithdrawalSource::OrderPage, 'Erika Muster'), self::NOW);

        self::assertSame(WithdrawalOutcome::Recorded, $result->outcome);
        self::assertSame('WEB-00073-W1', $result->number);
        self::assertTrue($result->confirmed);

        $row = $this->connection->fetchAssociative('SELECT * FROM tl_consho_withdrawal');

        self::assertIsArray($row);
        self::assertSame(self::NOW, (int) $row['receivedAt']);
        self::assertSame('all', $row['scope']);
        self::assertSame('orderPage', $row['source']);
        self::assertSame('kundin@example.org', $row['email'], 'die Adresse der Bestellung');
        self::assertNotNull($row['confirmationSentAt']);
        self::assertNull($row['part']);

        self::assertSame(self::NOW, $this->mails[0]['withdrawal']['receivedAt']);
        self::assertSame('https://shop.test/bestellung?consho_order=abc', $this->mails[0]['viewUrl']);
    }

    public function testPositionenMitMengen(): void
    {
        $result = $this->recorder()->record(new WithdrawalDeclaration(self::ORDER, WithdrawalSource::OrderPage, 'Erika Muster', [1 => '1']), self::NOW);

        self::assertSame(WithdrawalOutcome::Recorded, $result->outcome);
        self::assertSame('items', $this->connection->fetchOne('SELECT scope FROM tl_consho_withdrawal'));
        self::assertSame([['quantity' => '1', 'name' => 'Wanderstock']], $this->mails[0]['withdrawal']['items']);
        self::assertSame(1, (int) $this->connection->fetchOne('SELECT COUNT(*) FROM tl_consho_withdrawal_item'));
    }

    /**
     * Abo-8, P77: A subscription line can only be withdrawn as a whole. The
     * form only offers it as a whole; a part can only come from a tampered form.
     */
    public function testEineAboZeileNurGanz(): void
    {
        $this->connection->update('tl_consho_order_item', ['subscriptionRule' => 3], ['id' => 1]);

        self::assertSame(WithdrawalOutcome::InvalidItems, $this->recorder()->record(new WithdrawalDeclaration(self::ORDER, WithdrawalSource::OrderPage, 'E', [1 => '1']), self::NOW)->outcome);
        self::assertSame(WithdrawalOutcome::Recorded, $this->recorder()->record(new WithdrawalDeclaration(self::ORDER, WithdrawalSource::OrderPage, 'E', [1 => '2']), self::NOW)->outcome);
    }

    /** Declared, with its lines and its confirmation: a change of the order. */
    public function testAWithdrawalChangesItsOrder(): void
    {
        $this->mailWorks = false;
        $this->recorder()->record(new WithdrawalDeclaration(self::ORDER, WithdrawalSource::OrderPage, 'E', [1 => '1']), self::NOW);
        $recorded = TrackedWritesFactory::entries($this->connection);
        self::assertSame(['order '.self::ORDER.' change'], array_values(array_unique($recorded)));

        $this->mailWorks = true;
        $this->recorder()->record(new WithdrawalDeclaration(self::ORDER, WithdrawalSource::OrderPage, 'E', [1 => '1']), self::NOW);
        self::assertCount(2 * \count($recorded) + 1, TrackedWritesFactory::entries($this->connection), 'the confirmation sent is one more');
    }

    /** Without an order there is nothing it changes yet. */
    public function testAWithdrawalWithoutAnOrderIsNotLogged(): void
    {
        $this->recorder()->recordUnassigned(1, 'de', 'X', 'a@example.net', 'E', '', '', self::NOW);

        self::assertSame([], TrackedWritesFactory::entries($this->connection));
    }

    public function testTeilAlsFreitext(): void
    {
        $this->recorder()->record(new WithdrawalDeclaration(self::ORDER, WithdrawalSource::Form, 'Erika Muster', [], '  nur das Salz  '), self::NOW);

        $row = $this->connection->fetchAssociative('SELECT scope, part, source FROM tl_consho_withdrawal');

        self::assertSame(['scope' => 'part', 'part' => 'nur das Salz', 'source' => 'form'], $row);
    }

    public function testAuchZugeordnetWerdenTeilUndNachrichtGekuerzt(): void
    {
        $long = str_repeat('ä', WithdrawalRecorder::UNASSIGNED_TEXT_LIMIT + 50);

        $this->recorder()->record(new WithdrawalDeclaration(self::ORDER, WithdrawalSource::OrderPage, 'E', [], $long, $long), self::NOW);

        $row = $this->connection->fetchAssociative('SELECT part, message FROM tl_consho_withdrawal');

        self::assertIsArray($row);
        self::assertSame(WithdrawalRecorder::UNASSIGNED_TEXT_LIMIT, mb_strlen((string) $row['part']));
        self::assertSame(WithdrawalRecorder::UNASSIGNED_TEXT_LIMIT, mb_strlen((string) $row['message']));
    }

    public function testZweiterWiderrufBekommtDieNaechsteNummer(): void
    {
        $this->recorder()->record(new WithdrawalDeclaration(self::ORDER, WithdrawalSource::OrderPage, 'E', [1 => '1']), self::NOW);
        $second = $this->recorder()->record(new WithdrawalDeclaration(self::ORDER, WithdrawalSource::OrderPage, 'E', [1 => '1']), self::NOW);

        self::assertSame('WEB-00073-W2', $second->number);
    }

    /**
     * The number "-Wn+1" is already taken (a simultaneous withdrawal): the
     * unique key rejects it, the next one applies.
     */
    public function testBelegteNummerWirdUebersprungen(): void
    {
        $this->connection->insert('tl_consho_withdrawal', ['pid' => self::ORDER, 'number' => 'WEB-00073-W2']);

        self::assertSame('WEB-00073-W3', $this->recorder()->record(new WithdrawalDeclaration(self::ORDER, WithdrawalSource::OrderPage, 'E'), self::NOW)->number);
    }

    /**
     * Order numbers are only unique per shop: the same number in another shop
     * must not block the withdrawal.
     */
    public function testGleicheBestellnummerEinesAnderenShops(): void
    {
        $this->connection->insert('tl_consho_withdrawal', ['pid' => 99, 'number' => 'WEB-00073-W1']);

        self::assertSame('WEB-00073-W1', $this->recorder()->record(new WithdrawalDeclaration(self::ORDER, WithdrawalSource::OrderPage, 'E'), self::NOW)->number);
    }

    /**
     * Nachlese: Two simultaneous withdrawals of the same remaining quantity both
     * went through. The remaining quantity is now read under the order's lock
     * — SQLite has no lock, so the test shows THAT it is taken, and before
     * the check.
     */
    public function testRestmengeUnterDerSperreDerBestellung(): void
    {
        $this->recorder()->record(new WithdrawalDeclaration(self::ORDER, WithdrawalSource::OrderPage, 'E', [1 => '1']), self::NOW);

        self::assertSame(['SELECT id FROM tl_consho_order WHERE id = ? FOR UPDATE'], SqliteWithoutRowLocks::takeLocked());
    }

    public function testAbgewiesenOhneOffeneTransaktion(): void
    {
        $this->recorder()->record(new WithdrawalDeclaration(self::ORDER, WithdrawalSource::OrderPage, 'E', [99 => '1']), self::NOW);

        self::assertFalse($this->connection->isTransactionActive());
    }

    public function testMehrAlsUebrigIstUngueltig(): void
    {
        $this->recorder()->record(new WithdrawalDeclaration(self::ORDER, WithdrawalSource::OrderPage, 'E', [1 => '2']), self::NOW);

        $result = $this->recorder()->record(new WithdrawalDeclaration(self::ORDER, WithdrawalSource::OrderPage, 'E', [1 => '1']), self::NOW);

        self::assertSame(WithdrawalOutcome::InvalidItems, $result->outcome);
        self::assertSame(1, (int) $this->connection->fetchOne('SELECT COUNT(*) FROM tl_consho_withdrawal'));
    }

    /**
     * @return iterable<string, array{array<int, string>}>
     */
    public static function tamperedItems(): iterable
    {
        yield 'Versandzeile' => [[3 => '1']];
        yield 'fremde Position' => [[99 => '1']];
        yield 'null' => [[1 => '0']];
        yield 'negativ' => [[1 => '-1']];
        yield 'kein Betrag' => [[1 => 'x']];
        yield 'mehr als bestellt' => [[2 => '1.5']];
    }

    /**
     * @param array<int, string> $items
     *
     * @dataProvider tamperedItems
     */
    public function testManipuliertePositionenWerdenAbgewiesen(array $items): void
    {
        $result = $this->recorder()->record(new WithdrawalDeclaration(self::ORDER, WithdrawalSource::OrderPage, 'E', $items), self::NOW);

        self::assertSame(WithdrawalOutcome::InvalidItems, $result->outcome);
        self::assertSame([], $this->mails);
    }

    /**
     * WA, B1: The window counts from shipping, the period from receipt. What
     * comes in after it is stored, confirmed and flagged — no longer rejected.
     * Until then: Closed, nothing stored.
     */
    public function testNachFensterendeGespeichertUndMarkiert(): void
    {
        $this->shipEverything(self::NOW - 40 * 86400);

        $result = $this->recorder()->record(new WithdrawalDeclaration(self::ORDER, WithdrawalSource::OrderPage, 'E'), self::NOW);

        self::assertSame(WithdrawalOutcome::Recorded, $result->outcome);
        self::assertTrue($result->afterWindow);
        self::assertTrue($result->confirmed);
        self::assertSame(1, (int) $this->connection->fetchOne('SELECT afterWindow FROM tl_consho_withdrawal'));
    }

    public function testImFensterNichtMarkiert(): void
    {
        $this->shipEverything(self::NOW - 3 * 86400);

        $result = $this->recorder()->record(new WithdrawalDeclaration(self::ORDER, WithdrawalSource::OrderPage, 'E'), self::NOW);

        self::assertFalse($result->afterWindow);
        self::assertSame(0, (int) $this->connection->fetchOne('SELECT afterWindow FROM tl_consho_withdrawal'));
        self::assertSame(1, (int) $this->connection->fetchOne('SELECT shop FROM tl_consho_withdrawal'), 'der Shop der Bestellung');
        self::assertSame('WEB-00073', $this->connection->fetchOne('SELECT orderReference FROM tl_consho_withdrawal'));
    }

    /**
     * B1: Only the closing by time becomes a flag. Without the withdrawal
     * function (period 0) it remains a rejection — nothing has expired there.
     */
    public function testOhneWiderrufsfunktionWeiterAbgelehnt(): void
    {
        $this->connection->update('tl_consho_shop', ['withdrawalDays' => 0], ['id' => 1]);

        $result = $this->recorder()->record(new WithdrawalDeclaration(self::ORDER, WithdrawalSource::OrderPage, 'E'), self::NOW);

        self::assertSame(WithdrawalOutcome::Closed, $result->outcome);
        self::assertSame(0, (int) $this->connection->fetchOne('SELECT COUNT(*) FROM tl_consho_withdrawal'));
    }

    /**
     * Recorded by hand (by mail, letter, phone): with the moment the operator
     * states, the way it came, and stored even where the shop's own function
     * would refuse — the operator decides. No mail unless asked for.
     */
    public function testVonHandErfasstAuchOhneWiderrufsfunktionUndOhneMail(): void
    {
        $this->connection->update('tl_consho_shop', ['withdrawalDays' => 0], ['id' => 1]);
        $receivedAt = self::NOW - 2 * 86400;

        $result = $this->recorder()->recordByHand(new WithdrawalDeclaration(self::ORDER, WithdrawalSource::Letter, 'Erika Muster', [2 => '1'], '', 'Brief vom 5.'), $receivedAt, false);

        self::assertSame(WithdrawalOutcome::Recorded, $result->outcome);
        self::assertSame('WEB-00073-W1', $result->number);
        self::assertFalse($result->confirmed);
        self::assertSame([], $this->mails);

        $row = $this->connection->fetchAssociative('SELECT * FROM tl_consho_withdrawal');

        self::assertIsArray($row);
        self::assertSame($receivedAt, (int) $row['receivedAt']);
        self::assertSame('letter', $row['source']);
        self::assertSame('items', $row['scope']);
        self::assertSame('Brief vom 5.', $row['message']);
        self::assertNull($row['confirmationSentAt']);
        self::assertSame(['2' => '1'], array_map(strval(...), $this->connection->fetchAllKeyValue('SELECT orderItem, quantity + 0 FROM tl_consho_withdrawal_item')));
    }

    public function testVonHandErfasstMitBestaetigungOhneBetreiberkopie(): void
    {
        $this->shipEverything(self::NOW - 40 * 86400);

        $result = $this->recorder()->recordByHand(new WithdrawalDeclaration(self::ORDER, WithdrawalSource::Email, 'E'), self::NOW - 3600, true);

        self::assertTrue($result->confirmed);
        self::assertTrue($result->afterWindow, 'gemessen am Eingang, nicht am Erfassen');
        self::assertCount(1, $this->mails);
        self::assertFalse($this->mails[0]['operatorCopy']);
        self::assertSame(self::NOW - 3600, $this->mails[0]['withdrawal']['receivedAt']);
        self::assertNotNull($this->connection->fetchOne('SELECT confirmationSentAt FROM tl_consho_withdrawal'));
    }

    public function testVonHandErfasstNieMehrAlsUebrig(): void
    {
        $result = $this->recorder()->recordByHand(new WithdrawalDeclaration(self::ORDER, WithdrawalSource::Oral, 'E', [2 => '2']), self::NOW, false);

        self::assertSame(WithdrawalOutcome::InvalidItems, $result->outcome);
        self::assertSame(0, (int) $this->connection->fetchOne('SELECT COUNT(*) FROM tl_consho_withdrawal'));
    }

    /**
     * WA, A1–A3: If no order matches, it is stored anyway — without an order,
     * with the shop, the order number typed in and the address entered; the
     * confirmation goes to that address.
     */
    public function testNichtZugeordnetWirdGespeichertUndAnDieEingegebeneAdresseBestaetigt(): void
    {
        $result = $this->recorder()->recordUnassigned(1, 'de', ' WEB-0007 ', ' jemand@example.net ', 'Erika Muster', '', 'bitte rasch', self::NOW);

        self::assertSame(WithdrawalOutcome::Recorded, $result->outcome);
        self::assertSame('W-00001', $result->number);
        self::assertTrue($result->confirmed);

        $row = $this->connection->fetchAssociative('SELECT * FROM tl_consho_withdrawal');

        self::assertIsArray($row);
        self::assertSame(
            ['pid' => 0, 'shop' => 1, 'number' => 'W-00001', 'orderReference' => 'WEB-0007', 'email' => 'jemand@example.net', 'scope' => 'all', 'source' => 'form', 'state' => 'received'],
            ['pid' => (int) $row['pid'], 'shop' => (int) $row['shop'], 'number' => $row['number'], 'orderReference' => $row['orderReference'], 'email' => $row['email'], 'scope' => $row['scope'], 'source' => $row['source'], 'state' => $row['state']],
        );
        self::assertNotNull($row['confirmationSentAt']);

        self::assertSame([], $this->mails, 'keine Mail über eine Bestellung');
        self::assertSame(1, $this->unassignedMails[0]['shopId']);
        self::assertSame('jemand@example.net', $this->unassignedMails[0]['email']);
        self::assertSame('WEB-0007', $this->unassignedMails[0]['withdrawal']['orderReference']);
    }

    public function testNichtZugeordnetMitTeilUndGekuerztemText(): void
    {
        $this->recorder()->recordUnassigned(1, 'de', 'X', 'a@example.net', 'E', str_repeat('ä', WithdrawalRecorder::UNASSIGNED_TEXT_LIMIT + 50), '', self::NOW);

        $row = $this->connection->fetchAssociative('SELECT scope, part FROM tl_consho_withdrawal');

        self::assertIsArray($row);
        self::assertSame('part', $row['scope']);
        self::assertSame(WithdrawalRecorder::UNASSIGNED_TEXT_LIMIT, mb_strlen((string) $row['part']));
    }

    /**
     * A3: If the limit is used up, it is stored anyway — only the mail is
     * skipped, as with a failed mail server.
     */
    public function testUeberDerObergrenzeGespeichertAberNichtBestaetigt(): void
    {
        $limits = new RateLimiterFactory(['id' => 'test', 'policy' => 'fixed_window', 'limit' => 1, 'interval' => '1 hour'], new InMemoryStorage());
        $recorder = $this->recorder($limits);

        self::assertTrue($recorder->recordUnassigned(1, 'de', 'X', 'a@example.net', 'E', '', '', self::NOW)->confirmed);

        $second = $recorder->recordUnassigned(1, 'de', 'Y', 'b@example.net', 'E', '', '', self::NOW);

        self::assertSame(WithdrawalOutcome::Recorded, $second->outcome);
        self::assertFalse($second->confirmed);
        self::assertSame(2, (int) $this->connection->fetchOne('SELECT COUNT(*) FROM tl_consho_withdrawal'));
        self::assertCount(1, $this->unassignedMails);
    }

    /**
     * A3: Limited per address, not for all together — otherwise a stranger
     * with their attempts would block someone else's confirmation.
     */
    public function testDieObergrenzeJeAdresseZaehltJedeAdresseFuerSich(): void
    {
        $limits = new RateLimiterFactory(['id' => 'test', 'policy' => 'fixed_window', 'limit' => 1, 'interval' => '1 hour'], new InMemoryStorage());
        $recorder = $this->recorder(perAddress: $limits);

        self::assertTrue($recorder->recordUnassigned(1, 'de', 'X', 'a@example.net', 'E', '', '', self::NOW)->confirmed);
        self::assertFalse($recorder->recordUnassigned(1, 'de', 'X', 'A@Example.net', 'E', '', '', self::NOW)->confirmed, 'dieselbe Adresse, andere Schreibung');
        self::assertTrue($recorder->recordUnassigned(1, 'de', 'X', 'b@example.net', 'E', '', '', self::NOW)->confirmed);
    }

    private function shipEverything(int $at): void
    {
        $this->connection->insert('tl_consho_delivery', ['id' => 1, 'pid' => self::ORDER, 'shippedAt' => $at, 'reportedAt' => $at]);
        $this->connection->insert('tl_consho_delivery_item', ['pid' => 1, 'orderItem' => 1, 'quantity' => '2']);
        $this->connection->insert('tl_consho_delivery_item', ['pid' => 1, 'orderItem' => 2, 'quantity' => '1']);
    }

    public function testUnbekannteBestellung(): void
    {
        self::assertSame(WithdrawalOutcome::UnknownOrder, $this->recorder()->record(new WithdrawalDeclaration(99, WithdrawalSource::Form, 'E'), self::NOW)->outcome);
    }

    /**
     * The withdrawal is valid on receipt — a failed mail server changes nothing
     * about that, only `confirmationSentAt` stays empty.
     */
    public function testOhneMailBleibtDerWiderrufStehen(): void
    {
        $this->mailWorks = false;

        $result = $this->recorder()->record(new WithdrawalDeclaration(self::ORDER, WithdrawalSource::OrderPage, 'E'), self::NOW);

        self::assertSame(WithdrawalOutcome::Recorded, $result->outcome);
        self::assertFalse($result->confirmed);
        self::assertNull($this->connection->fetchOne('SELECT confirmationSentAt FROM tl_consho_withdrawal'));
    }

    public function testOhneBestellseiteGehtDieBestaetigungTrotzdem(): void
    {
        $this->link = null;

        self::assertTrue($this->recorder()->record(new WithdrawalDeclaration(self::ORDER, WithdrawalSource::Form, 'E'), self::NOW)->confirmed);
        self::assertSame('', $this->mails[0]['viewUrl']);
    }

    /**
     * WA: a flood to ONE address does not use up the shop's quota, and the
     * limit is a warning, not an error.
     */
    public function testDieAdresseZuerstUndDieGrenzeAlsWarnung(): void
    {
        $perShop = new RateLimiterFactory(['id' => 'shop', 'policy' => 'fixed_window', 'limit' => 2, 'interval' => '1 hour'], new InMemoryStorage());
        $perAddress = new RateLimiterFactory(['id' => 'address', 'policy' => 'fixed_window', 'limit' => 1, 'interval' => '1 hour'], new InMemoryStorage());
        $logger = new class extends AbstractLogger {
            /** @var list<string> */
            public array $levels = [];

            public function log($level, \Stringable|string $message, array $context = []): void
            {
                $this->levels[] = (string) $level;
            }
        };
        $recorder = $this->recorder($perShop, $perAddress, $logger);

        self::assertTrue($recorder->recordUnassigned(1, 'de', 'X', 'a@example.net', 'E', '', '', self::NOW)->confirmed);
        self::assertFalse($recorder->recordUnassigned(1, 'de', 'X', 'a@example.net', 'E', '', '', self::NOW)->confirmed);
        self::assertTrue($recorder->recordUnassigned(1, 'de', 'X', 'b@example.net', 'E', '', '', self::NOW)->confirmed, 'die zweite Mail des Shops ist noch frei');
        self::assertSame(['warning'], $logger->levels);

        $this->mailWorks = false;
        $recorder->recordUnassigned(1, 'de', 'X', 'c@example.net', 'E', '', '', self::NOW);

        self::assertSame(['warning', 'warning'], $logger->levels, 'Shop-Grenze erreicht');

        $this->recorder(logger: $logger)->recordUnassigned(1, 'de', 'X', 'd@example.net', 'E', '', '', self::NOW);

        self::assertSame(['warning', 'warning', 'error'], $logger->levels, 'die Mail scheiterte wirklich');
    }

    private function recorder(RateLimiterFactory|null $perShop = null, RateLimiterFactory|null $perAddress = null, LoggerInterface|null $logger = null): WithdrawalRecorder
    {
        $mail = $this->createMock(OrderEventMail::class);
        $mail->method('withdrawalReceived')->willReturnCallback(function (int $orderId, array $withdrawal, string $viewUrl, bool $operatorCopy = true): bool {
            $this->mails[] = ['orderId' => $orderId, 'withdrawal' => $withdrawal, 'viewUrl' => $viewUrl, 'operatorCopy' => $operatorCopy];

            return $this->mailWorks;
        });
        $mail->method('withdrawalReceivedUnassigned')->willReturnCallback(function (int $shopId, string $email, string $language, array $withdrawal): bool {
            $this->unassignedMails[] = ['shopId' => $shopId, 'email' => $email, 'language' => $language, 'withdrawal' => $withdrawal];

            return $this->mailWorks;
        });

        $links = $this->createStub(OrderPageLink::class);
        $links->method('forMail')->willReturnCallback(fn (): string|null => $this->link);

        return new WithdrawalRecorder(
            $this->connection,
            TrackedWritesFactory::create($this->connection),
            new WithdrawalWindowReader($this->connection, new OrderBalanceReader($this->connection, new PaymentStateCalculator(), new DeliveryStateCalculator())),
            new DbalWithdrawalRepository($this->connection),
            $mail,
            $links,
            logger: $logger ?? new NullLogger(),
            perShop: $perShop,
            perAddress: $perAddress,
        );
    }
}
