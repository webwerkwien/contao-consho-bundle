<?php declare(strict_types=1);

namespace Webwerkwien\ContaoConshoBundle\Tests\Order;

use Contao\CoreBundle\Framework\ContaoFramework;
use Contao\Versions;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use PHPUnit\Framework\TestCase;
use Psr\Log\AbstractLogger;
use Webwerkwien\ContaoConshoBundle\Order\OrderEmailCorrection;
use Webwerkwien\ContaoConshoBundle\Tests\Change\TrackedWritesFactory;
use Webwerkwien\ContaoConshoBundle\Tests\Dca\DcaSchema;
use Webwerkwien\ContaoConshoBundle\Token\DbalTokenRepository;
use Webwerkwien\ContaoConshoBundle\Token\TokenGenerator;
use Webwerkwien\ContaoConshoBundle\Token\TokenPurpose;
use Webwerkwien\ContaoConshoBundle\Token\TokenValidator;

/**
 * A mistyped address is put right even after the invoice — and whoever got
 * the mails sent to the old one no longer gets into the order.
 */
final class OrderEmailCorrectionTest extends TestCase
{
    private const NOW = 1_790_000_000;

    private Connection $connection;

    /** @var list<string> */
    private array $log = [];

    protected function setUp(): void
    {
        $this->connection = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);

        foreach (['tl_consho_order', 'tl_consho_order_token', 'tl_consho_document', 'tl_consho_cart_rule_redemption'] as $table) {
            DcaSchema::create($this->connection, $table);
        }

        foreach ([1, 2] as $id) {
            $this->connection->insert('tl_consho_order', ['id' => $id, 'orderNumber' => 'WEB-'.$id, 'email' => 'kundn@example.org', 'emailConfirmedAt' => 5, 'tstamp' => 1]);
        }
    }

    public function testBerichtigtAuchNachDerRechnungUndNimmtDieBestaetigungZurueck(): void
    {
        $this->connection->insert('tl_consho_document', ['pid' => 1, 'type' => 'invoice', 'documentNumber' => 'R-1', 'payload' => '{"order":{"email":"kundn@example.org"}}']);

        self::assertNull($this->correction()->correct(1, ' Kundin@Example.org ', 'Tippfehler', self::NOW));

        self::assertSame(['email' => 'kundin@example.org', 'emailConfirmedAt' => null, 'tstamp' => self::NOW], $this->order(1));
        self::assertSame('{"order":{"email":"kundn@example.org"}}', $this->connection->fetchOne('SELECT payload FROM tl_consho_document'), 'der Beleg bleibt, wie er ausgestellt wurde');
        self::assertSame(['email' => 'kundn@example.org', 'emailConfirmedAt' => 5, 'tstamp' => 1], $this->order(2), 'nur diese Bestellung');
        self::assertSame(['order 1 change'], TrackedWritesFactory::entries($this->connection));
    }

    public function testDieAltenLinksOeffnenNichtsMehr(): void
    {
        $repository = new DbalTokenRepository($this->connection);
        $tokens = new TokenGenerator($repository);
        $validator = new TokenValidator($repository);
        $mailed = $tokens->issue(1, TokenPurpose::ViewOrder, null, true);
        $browser = $tokens->issue(1, TokenPurpose::ViewOrder);
        $other = $tokens->issue(2, TokenPurpose::ViewOrder, null, true);

        self::assertSame(1, $validator->validate($mailed, TokenPurpose::ViewOrder), 'vorher gültig');

        $this->correction()->correct(1, 'kundin@example.org', 'Tippfehler', self::NOW);

        self::assertNull($validator->validate($mailed, TokenPurpose::ViewOrder));
        self::assertNull($validator->validate($browser, TokenPurpose::ViewOrder));
        self::assertSame(2, $validator->validate($other, TokenPurpose::ViewOrder), 'die Links anderer Bestellungen bleiben');
    }

    /** The limit per customer counts a guest by the address. */
    public function testDerRabattcodeZaehltFuerDieNeueAdresse(): void
    {
        $this->connection->insert('tl_consho_cart_rule_redemption', ['rule' => 1, 'orderId' => 1, 'email' => 'kundn@example.org']);
        $this->connection->insert('tl_consho_cart_rule_redemption', ['rule' => 1, 'orderId' => 2, 'email' => 'kundn@example.org']);

        $this->correction()->correct(1, 'kundin@example.org', 'Tippfehler', self::NOW);

        self::assertSame(['kundin@example.org', 'kundn@example.org'], $this->connection->fetchFirstColumn('SELECT email FROM tl_consho_cart_rule_redemption ORDER BY orderId'));
    }

    /**
     * @return iterable<string, array{0: string, 1: string, 2: string}>
     */
    public static function abgelehnt(): iterable
    {
        yield 'leer' => ['', 'Tippfehler', 'invalid'];
        yield 'keine Adresse' => ['kundin@', 'Tippfehler', 'invalid'];
        yield 'Insert-Tag' => ['{{date}}@example.org', 'Tippfehler', 'invalid'];
        yield 'dieselbe Adresse' => ['KUNDN@example.org', 'Tippfehler', 'unchanged'];
        yield 'ohne Grund' => ['kundin@example.org', " \n ", 'noReason'];
    }

    /**
     * @dataProvider abgelehnt
     */
    public function testAblehnungenAendernNichts(string $email, string $reason, string $expected): void
    {
        (new TokenGenerator(new DbalTokenRepository($this->connection)))->issue(1, TokenPurpose::ViewOrder);

        self::assertSame($expected, $this->correction()->correct(1, $email, $reason, self::NOW));
        self::assertSame(['email' => 'kundn@example.org', 'emailConfirmedAt' => 5, 'tstamp' => 1], $this->order(1));
        self::assertSame(1, (int) $this->connection->fetchOne('SELECT COUNT(*) FROM tl_consho_order_token'));
        self::assertSame([], $this->log);
        self::assertSame([], TrackedWritesFactory::entries($this->connection));
    }

    public function testEineAnonymisierteBestellungBekommtKeineAdresse(): void
    {
        $this->connection->update('tl_consho_order', ['email' => '', 'anonymizedAt' => 9], ['id' => 1]);

        self::assertSame('notCorrectable', $this->correction()->correct(1, 'kundin@example.org', 'Tippfehler', self::NOW));
        self::assertSame('notCorrectable', $this->correction()->correct(99, 'kundin@example.org', 'Tippfehler', self::NOW));
        self::assertSame('', $this->order(1)['email']);
    }

    /** The log outlives an anonymised order, so it names no address. */
    public function testDasProtokollNenntGrundUndBenutzerAberKeineAdresse(): void
    {
        $this->correction()->correct(1, 'kundin@example.org', "Kundin\nrief an", self::NOW, 'k.jones');

        self::assertSame(['E-mail address of order WEB-1 corrected by k.jones: Kundin rief an'], $this->log);
    }

    public function testDieVersionTraegtDenBenutzer(): void
    {
        $calls = [];
        $versions = $this->createMock(Versions::class);

        foreach (['setUsername', 'setUserId', 'initialize', 'create'] as $method) {
            $versions->method($method)->willReturnCallback(function (mixed ...$args) use (&$calls, $method): void {
                $calls[] = [$method, $args[0] ?? null, $this->order(1)['email']];
            });
        }

        $framework = $this->createMock(ContaoFramework::class);
        $framework->method('createInstance')->with(Versions::class, ['tl_consho_order', 1])->willReturn($versions);

        (new OrderEmailCorrection($this->connection, TrackedWritesFactory::create($this->connection), framework: $framework))->correct(1, 'kundin@example.org', 'Tippfehler', self::NOW, 'k.jones', 4);

        self::assertSame(['setUsername', 'k.jones', 'kundn@example.org'], $calls[0]);
        self::assertSame(['setUserId', 4, 'kundn@example.org'], $calls[1]);
        self::assertSame(['initialize', null, 'kundn@example.org'], $calls[2], 'die alte Adresse zuerst');
        self::assertSame(['create', 'kundin@example.org'], [$calls[3][0], $calls[3][2]]);
    }

    /**
     * @return array{email: string, emailConfirmedAt: int|null, tstamp: int}
     */
    private function order(int $id): array
    {
        $row = $this->connection->fetchAssociative('SELECT email, emailConfirmedAt, tstamp FROM tl_consho_order WHERE id = ?', [$id]) ?: [];

        return ['email' => (string) $row['email'], 'emailConfirmedAt' => null === $row['emailConfirmedAt'] ? null : (int) $row['emailConfirmedAt'], 'tstamp' => (int) $row['tstamp']];
    }

    private function correction(): OrderEmailCorrection
    {
        return new OrderEmailCorrection($this->connection, TrackedWritesFactory::create($this->connection), new class(function (string $line): void { $this->log[] = $line; }) extends AbstractLogger {
            public function __construct(private readonly \Closure $write)
            {
            }

            public function log($level, string|\Stringable $message, array $context = []): void
            {
                ($this->write)((string) $message);
            }
        });
    }
}
