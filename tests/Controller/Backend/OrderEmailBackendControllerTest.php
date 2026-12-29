<?php declare(strict_types=1);

namespace Webwerkwien\ContaoConshoBundle\Tests\Controller\Backend;

use Contao\CoreBundle\Exception\RedirectResponseException;
use Contao\CoreBundle\Framework\Adapter;
use Contao\CoreBundle\Framework\ContaoFramework;
use Contao\CoreBundle\Security\ContaoCorePermissions;
use Contao\DataContainer;
use Contao\Message;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use PHPUnit\Framework\TestCase;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Twig\Environment;
use Twig\Loader\FilesystemLoader;
use Webwerkwien\ContaoConshoBundle\Controller\Backend\OrderEmailBackendController;
use Webwerkwien\ContaoConshoBundle\Notification\OrderConfirmationInterface;
use Webwerkwien\ContaoConshoBundle\Notification\OrderConfirmationSourceInterface;
use Webwerkwien\ContaoConshoBundle\Notification\OrderPageLink;
use Webwerkwien\ContaoConshoBundle\Order\OrderEmailCorrection;
use Webwerkwien\ContaoConshoBundle\Tests\Change\TrackedWritesFactory;
use Webwerkwien\ContaoConshoBundle\Tests\Dca\DcaSchema;

/**
 * The page "E-Mail berichtigen" (correct email) — real template, real
 * OrderEmailCorrection.
 */
final class OrderEmailBackendControllerTest extends TestCase
{
    private const FIELD = ContaoCorePermissions::USER_CAN_EDIT_FIELD_OF_TABLE;

    private const TABLE = ContaoCorePermissions::DC_PREFIX.'tl_consho_order';

    private Connection $connection;

    /** @var list<array{string, string}> */
    private array $messages = [];

    /** @var list<array{int, int, string, bool, string}> order, root, link, operator copy, address stored at that moment */
    private array $sent = [];

    private bool $delivers = true;

    private string|null $link = 'https://example.org/bestellung?consho_order=neu';

    protected function setUp(): void
    {
        $this->connection = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);

        foreach (['tl_consho_order', 'tl_consho_order_token', 'tl_consho_cart_rule_redemption', 'tl_consho_voucher'] as $table) {
            DcaSchema::create($this->connection, $table);
        }

        $this->connection->insert('tl_consho_order', ['id' => 1, 'orderNumber' => 'WEB-1', 'shop' => 1, 'language' => 'de', 'email' => 'kundn@example.org']);

        require __DIR__.'/../../../contao/languages/de/tl_consho_order.php';
    }

    protected function tearDown(): void
    {
        unset($GLOBALS['TL_LANG']);
    }

    public function testDieSeiteZeigtDieBisherigeAdresseUndSchlaegtDenVersandVor(): void
    {
        $html = $this->controller()($this->dc());

        self::assertStringContainsString('Derzeit steht in der Bestellung: kundn@example.org', $html);
        self::assertStringContainsString('name="REQUEST_TOKEN" value="tok"', $html);
        self::assertMatchesRegularExpression('/name="consho_send"[^>]* checked>/', $html);
        self::assertStringNotContainsString('Gutschein', $html);
        self::assertSame('Die E-Mail-Adresse der Bestellung WEB-1 berichtigen', $GLOBALS['TL_LANG']['tl_consho_order']['correctEmail'][1]);
    }

    /** @param array<string, mixed> $voucher */
    #[\PHPUnit\Framework\Attributes\DataProvider('vouchers')]
    public function testNurEinEinloesbarerGutscheinWirdGenannt(array $voucher, bool $named): void
    {
        $this->connection->insert('tl_consho_voucher', $voucher + ['orderId' => 1, 'code' => 'A', 'balance' => '25.0000', 'blocked' => 0]);

        self::assertSame($named, str_contains($this->controller()($this->dc()), 'Aus der Bestellung ist ein Gutschein entstanden'));
    }

    /** @return iterable<string, array{array<string, mixed>, bool}> */
    public static function vouchers(): iterable
    {
        yield 'unlimited' => [[], true];
        yield 'last day today' => [['validUntil' => strtotime('today')], true];
        yield 'expired yesterday' => [['validUntil' => strtotime('yesterday')], false];
        yield 'blocked' => [['blocked' => 1], false];
        yield 'spent' => [['balance' => '0.0000'], false];
        yield 'another order' => [['orderId' => 2], false];
    }

    public function testBerichtigenSendetDieBestaetigungAnDieNeueAdresse(): void
    {
        $this->post(['consho_email' => 'kundin@example.org', 'consho_reason' => 'Tippfehler', 'consho_send' => '1']);

        self::assertSame([[1, 3, (string) $this->link, false, 'kundin@example.org']], $this->sent);
        self::assertSame([
            ['addConfirmation', 'Die E-Mail-Adresse der Bestellung WEB-1 ist jetzt kundin@example.org.'],
            ['addConfirmation', 'Die Bestätigung der Bestellung WEB-1 ging erneut an kundin@example.org.'],
        ], $this->messages);
    }

    public function testOhneHakenGehtKeineMail(): void
    {
        $this->post(['consho_email' => 'kundin@example.org', 'consho_reason' => 'Tippfehler']);

        self::assertSame([], $this->sent);
        self::assertSame('kundin@example.org', $this->email());
        self::assertCount(1, $this->messages);
    }

    public function testEinGescheiterterVersandLaesstDieBerichtigungStehen(): void
    {
        $this->delivers = false;
        $this->post(['consho_email' => 'kundin@example.org', 'consho_reason' => 'Tippfehler', 'consho_send' => '1']);

        self::assertSame('kundin@example.org', $this->email());
        self::assertSame('addError', $this->messages[1][0]);
        self::assertStringContainsString('konnte nicht gesendet werden', $this->messages[1][1]);
    }

    public function testOhneBestellseiteGehtKeineMailInsLeere(): void
    {
        $this->link = null;
        $this->post(['consho_email' => 'kundin@example.org', 'consho_reason' => 'Tippfehler', 'consho_send' => '1']);

        self::assertSame([], $this->sent);
        self::assertStringContainsString('hat keine Bestellseite', $this->messages[1][1]);
    }

    public function testEineAblehnungSendetNichts(): void
    {
        $this->post(['consho_email' => 'kundin@', 'consho_reason' => 'Tippfehler', 'consho_send' => '1']);

        self::assertSame([], $this->sent);
        self::assertSame('kundn@example.org', $this->email());
        self::assertSame([['addError', 'Bitte eine gültige E-Mail-Adresse eingeben.']], $this->messages);
    }

    /** Contao prints messages as HTML, and a quoted local part may hold markup. */
    public function testDieAdresseWirdInDerMeldungEscaped(): void
    {
        $this->post(['consho_email' => '"<b>x</b>"@example.org', 'consho_reason' => 'Tippfehler']);

        self::assertSame('"<b>x</b>"@example.org', $this->email());
        self::assertStringNotContainsString('<b>', $this->messages[0][1]);
    }

    public function testAnonymisiertZeigtStattDesFormularsDenGrund(): void
    {
        $this->connection->update('tl_consho_order', ['anonymizedAt' => 9, 'email' => ''], ['id' => 1]);

        $html = $this->controller()($this->dc());

        self::assertStringNotContainsString('<form', $html);
        self::assertStringContainsString('anonymisiert', $html);
    }

    /**
     * @return iterable<string, array{0: list<string>}>
     */
    public static function fehlendeRechte(): iterable
    {
        yield 'keines' => [[]];
        yield 'nur die Bestellung' => [[self::TABLE]];
        yield 'nur das Feld' => [[self::FIELD]];
    }

    /**
     * @param list<string> $granted
     *
     * @dataProvider fehlendeRechte
     */
    public function testOhneBeideRechteNichts(array $granted): void
    {
        $this->expectException(AccessDeniedHttpException::class);

        $this->controller(null, $granted)($this->dc());
    }

    private function email(): string
    {
        return (string) $this->connection->fetchOne('SELECT email FROM tl_consho_order WHERE id = 1');
    }

    /**
     * @param array<string, string> $data
     */
    private function post(array $data): void
    {
        try {
            $this->controller(Request::create('/contao?do=consho_order&key=correctEmail&id=1', 'POST', $data))($this->dc());
            self::fail('POST leitet um');
        } catch (RedirectResponseException) {
        }
    }

    /**
     * @param list<string> $granted
     */
    private function controller(Request|null $request = null, array $granted = [self::TABLE, self::FIELD]): OrderEmailBackendController
    {
        $requests = new RequestStack();
        $requests->push($request ?? Request::create('/contao?do=consho_order&key=correctEmail&id=1'));

        $security = $this->createMock(Security::class);
        $security->method('isGranted')->willReturnCallback(static fn (mixed $attribute, mixed $subject = null): bool => \in_array($attribute, $granted, true) && (self::FIELD !== $attribute || 'tl_consho_order::email' === $subject));

        $confirmations = $this->createMock(OrderConfirmationInterface::class);
        $confirmations->method('send')->willReturnCallback(function (int $id, int $root, string $url, int $now, bool $copy = true): bool {
            $this->sent[] = [$id, $root, $url, $copy, $this->email()];

            return $this->delivers;
        });
        $source = $this->createMock(OrderConfirmationSourceInterface::class);
        $source->method('rootOf')->willReturn(3);
        $links = $this->createMock(OrderPageLink::class);
        $links->method('forMail')->willReturn($this->link);

        $messages = &$this->messages;
        $message = $this->createMock(Adapter::class);
        $message->method('__call')->willReturnCallback(static function (string $name, array $args) use (&$messages): string {
            if ('generate' !== $name) {
                $messages[] = [$name, (string) $args[0]];
            }

            return '';
        });
        $system = $this->createMock(Adapter::class);
        $system->method('__call')->willReturn('/contao?do=consho_order');

        $framework = $this->createMock(ContaoFramework::class);
        $framework->method('getAdapter')->willReturnCallback(static fn (string $class): Adapter => Message::class === $class ? $message : $system);

        $loader = new FilesystemLoader();
        $loader->addPath(__DIR__.'/../../../contao/templates', 'Contao');
        $twig = new Environment($loader, ['strict_variables' => true]);
        $twig->addGlobal('contao', ['request_token' => 'tok']);

        return new OrderEmailBackendController($this->connection, $security, $framework, $requests, $twig, new OrderEmailCorrection($this->connection, TrackedWritesFactory::create($this->connection)), $confirmations, $source, $links);
    }

    private function dc(): DataContainer
    {
        $dc = $this->createMock(DataContainer::class);
        $dc->method('__get')->willReturnCallback(static fn (string $key): mixed => match ($key) {
            'id' => 1,
            'table' => 'tl_consho_order',
            default => null,
        });

        return $dc;
    }
}
