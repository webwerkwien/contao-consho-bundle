<?php declare(strict_types=1);

namespace Webwerkwien\ContaoConshoBundle\Tests\Customer;

use Contao\CoreBundle\Framework\Adapter;
use Contao\CoreBundle\Framework\ContaoFramework;
use Contao\CoreBundle\Routing\ContentUrlGenerator;
use Contao\Module;
use Contao\ModuleModel;
use Contao\PageModel;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Bridge\Twig\Extension\TranslationExtension;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\Mailer\Transport\TransportInterface;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Twig\Environment;
use Twig\Loader\FilesystemLoader;
use Webwerkwien\ContaoConshoBundle\Cart\ShopPageUrls;
use Webwerkwien\ContaoConshoBundle\Shop\ShopResolver;
use Webwerkwien\ContaoConshoBundle\Customer\RegistrationActivation;
use Webwerkwien\ContaoConshoBundle\Customer\RegistrationMail;
use Webwerkwien\ContaoConshoBundle\Mail\MailTransportFactoryInterface;
use Webwerkwien\ContaoConshoBundle\Notification\MailRenderer;
use Webwerkwien\ContaoConshoBundle\Notification\RecipientResolver;
use Webwerkwien\ContaoConshoBundle\Tests\Dca\DcaSchema;
use Webwerkwien\ContaoConshoBundle\Tests\Notification\ContaoLikeTranslator;
use Webwerkwien\ContaoConshoBundle\Tests\Notification\FakeConfirmationSource;
use Webwerkwien\ContaoConshoBundle\Tests\Notification\SpyTransport;

require_once __DIR__.'/../Notification/OrderConfirmationTest.php';

/**
 * A registration activated at once: Contao's notice to the administrator is
 * muted, and the operator hears of the account only where the module asks —
 * with name, company, e-mail, groups, status and a link, nothing else.
 */
final class RegistrationMailTest extends TestCase
{
    private Connection $connection;

    private SpyTransport $transport;

    private FakeConfirmationSource $source;

    protected function setUp(): void
    {
        $this->connection = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
        DcaSchema::createCore($this->connection, 'tl_member');
        DcaSchema::createCore($this->connection, 'tl_member_group');
        DcaSchema::createCore($this->connection, 'tl_page');
        DcaSchema::create($this->connection, 'tl_consho_shop');

        $this->connection->insert('tl_consho_shop', ['id' => 1, 'title' => 'Webshop', 'customerGroup' => 7]);
        $this->connection->insert('tl_page', ['id' => 1, 'type' => 'root', 'title' => 'Shop', 'consho_shop' => 1]);
        $this->connection->insert('tl_member_group', ['id' => 3, 'name' => 'Newsletter']);
        $this->connection->insert('tl_member_group', ['id' => 7, 'name' => 'Kunden &amp; Partner']);
        $this->connection->insert('tl_member', [
            'id' => 5, 'username' => 'eva@example.org', 'firstname' => 'Eva', 'lastname' => 'Example', 'company' => 'Example GmbH',
            'email' => 'eva@example.org', 'street' => 'Geheimweg 1', 'phone' => '0123', 'disable' => 1, '"groups"' => serialize(['3']),
        ]);

        $this->transport = new SpyTransport();
        $this->source = new FakeConfirmationSource();
        $GLOBALS['TL_ADMIN_EMAIL'] = 'admin@example.org';
    }

    protected function tearDown(): void
    {
        unset($GLOBALS['TL_ADMIN_EMAIL']);
    }

    public function testMitBenachrichtigungNurDasNoetigsteUndDerStandNachDerFreischaltung(): void
    {
        $this->activation()('5', ['groups' => serialize(['3']), 'disable' => 1], $this->module(true, true));

        self::assertCount(2, $this->transport->sent(), 'Bestätigung an den Kunden und Mitteilung an den Betreiber');
        $mail = $this->transport->sent()[1];
        $html = (string) $mail->getHtmlBody();

        self::assertSame('Neues Kundenkonto: eva@example.org', $mail->getSubject());
        self::assertSame('office@web.example.net', $mail->getTo()[0]->getAddress());
        self::assertStringContainsString('Eva Example', $html);
        self::assertStringContainsString('Example GmbH', $html);
        self::assertStringContainsString('Kunden &amp; Partner, Newsletter', $html, 'mit der Kundengruppe, die eben dazukam');
        self::assertStringContainsString('freigeschaltet', $html);
        self::assertStringNotContainsString('nicht freigeschaltet', $html);
        self::assertStringContainsString('https://shop.test/contao?do=member&amp;act=edit&amp;id=5', $html);
        self::assertStringNotContainsString('Geheimweg', $html, 'keine weiteren Daten');
        self::assertStringNotContainsString('0123', $html);
        self::assertArrayNotHasKey('TL_ADMIN_EMAIL', $GLOBALS, 'die Mail von Contao entfällt');
    }

    public function testOhneBenachrichtigungNurDieBestaetigungAnDenKunden(): void
    {
        $this->activation()('5', ['groups' => serialize(['3'])], $this->module(true, false));

        self::assertCount(1, $this->transport->sent());
        self::assertSame('eva@example.org', $this->transport->sent()[0]->getTo()[0]->getAddress());
        self::assertArrayNotHasKey('TL_ADMIN_EMAIL', $GLOBALS, 'auch nicht von Contao');
    }

    /**
     * The customer hears of the account: the username, where to sign in,
     * whom to write to if it was not them, where to close it.
     */
    public function testDieBestaetigungNenntBenutzernameKontaktUndSchliessen(): void
    {
        $this->connection->update('tl_page', ['language' => 'de', 'published' => 1, 'consho_loginPage' => 11, 'consho_closeAccountPage' => 12], ['id' => 1]);
        $this->closeAccountPage();
        $this->connection->insert('tl_page', ['id' => 11, 'pid' => 1, 'type' => 'regular', 'title' => 'Anmeldung', 'published' => 1]);

        $this->activation()('5', ['groups' => serialize(['3'])], $this->module(true, false));

        $mail = $this->transport->sent()[0];
        $html = (string) $mail->getHtmlBody();

        self::assertSame('Ihr Kundenkonto ist eingerichtet', $mail->getSubject());
        self::assertStringContainsString('Guten Tag Eva Example,', $html);
        self::assertStringContainsString('<strong>eva@example.org</strong>', $html);
        self::assertStringContainsString('href="https://shop.test/seite-11"', $html, 'zum Konto');
        self::assertStringContainsString('href="https://shop.test/seite-12"', $html, 'Konto schließen');
        self::assertStringContainsString('mailto:shop@web.example.net', $html, 'die Kontaktadresse');
        self::assertStringNotContainsString('Geheimweg', $html);
    }

    /**
     * The login page is linked only where a guest can open it — the same test
     * as on the product page and in the checkout.
     *
     * @param array<string, int|string> $page
     * @param array<string, int|string> $parent
     */
    #[DataProvider('anmeldeseiten')]
    public function testDieAnmeldeseiteNurWennEinGastSieOeffnenKann(array $page, array $parent, bool $linked): void
    {
        $this->connection->update('tl_page', ['language' => 'de', 'published' => 1, 'consho_loginPage' => 11], ['id' => 1]);
        $this->connection->insert('tl_page', [...['id' => 14, 'pid' => 1, 'type' => 'regular', 'title' => 'Service', 'published' => 1], ...$parent]);
        $this->connection->insert('tl_page', [...['id' => 11, 'pid' => 14, 'type' => 'regular', 'title' => 'Anmeldung', 'published' => 1], ...$page]);

        $this->activation()('5', ['groups' => serialize(['3'])], $this->module(true, false));
        $html = (string) $this->transport->sent()[0]->getHtmlBody();

        self::assertSame($linked, str_contains($html, 'href="https://shop.test/seite-11"'));
        self::assertSame($linked, str_contains($html, 'Zu Ihrem Konto'), 'auch kein Text ohne Link');
        self::assertStringContainsString('<strong>eva@example.org</strong>', $html, 'die Mail geht trotzdem hinaus');
    }

    /**
     * @return iterable<string, array{array<string, int|string>, array<string, int|string>, bool}>
     */
    public static function anmeldeseiten(): iterable
    {
        yield 'offen' => [[], [], true];
        yield 'unveröffentlicht' => [['published' => 0], [], false];
        yield 'abgelaufen' => [['stop' => '1000'], [], false];
        yield 'geschützt' => [['protected' => 1], [], false];
        yield 'Seite darüber unveröffentlicht' => [[], ['published' => 0], true];
        yield 'Seite darüber geschützt' => [[], ['protected' => 1], false];
    }

    /**
     * The page itself offline: the link would lead nowhere, so there is none.
     * A page above it offline changes nothing, Contao opens the page.
     */
    public function testDerLinkZumSchliessenNurWennDieSeiteSelbstOffenIst(): void
    {
        $this->connection->update('tl_page', ['language' => 'de', 'published' => 1, 'consho_closeAccountPage' => 12], ['id' => 1]);
        $this->closeAccountPage();
        $this->connection->update('tl_page', ['published' => 0], ['id' => 10]);

        $this->activation()('5', ['groups' => serialize(['3'])], $this->module(true, false));
        $html = (string) $this->transport->sent()[0]->getHtmlBody();

        self::assertStringContainsString('seite-12', $html, 'nur die Seite darüber ist offline');

        $this->connection->update('tl_page', ['published' => 0], ['id' => 12]);
        $this->activation()('5', ['groups' => serialize(['3'])], $this->module(true, false));
        $html = (string) $this->transport->sent()[1]->getHtmlBody();

        self::assertStringNotContainsString('seite-12', $html);
        self::assertStringContainsString('mailto:shop@web.example.net', $html);
    }

    /**
     * Whoever owns the address but did not register does not know the
     * password: the mail leads to "Lost password" first, which proves the
     * mailbox, then to closing. Only a page a stranger can open counts.
     */
    public function testWerDasPasswortNichtKenntSetztZuerstEinNeues(): void
    {
        $this->connection->update('tl_page', ['language' => 'de', 'published' => 1, 'consho_closeAccountPage' => 12, 'consho_passwordPage' => 13], ['id' => 1]);
        $this->closeAccountPage();
        $this->connection->insert('tl_page', ['id' => 13, 'pid' => 1, 'type' => 'regular', 'title' => 'Passwort vergessen', 'published' => 1]);

        $this->activation()('5', ['groups' => serialize(['3'])], $this->module(true, false));
        $html = (string) $this->transport->sent()[0]->getHtmlBody();

        self::assertStringContainsString('Sie kennen das Passwort nicht', $html);
        self::assertStringContainsString('href="https://shop.test/seite-13"', $html);

        // A protected page would not open for them: no link.
        $this->connection->update('tl_page', ['protected' => 1], ['id' => 13]);
        $this->activation()('5', ['groups' => serialize(['3'])], $this->module(true, false));

        self::assertStringNotContainsString('seite-13', (string) $this->transport->sent()[1]->getHtmlBody());
    }

    public function testOhneSeitenNurDieKontaktadresse(): void
    {
        $this->activation()('5', ['groups' => serialize(['3'])], $this->module(true, false));

        $html = (string) $this->transport->sent()[0]->getHtmlBody();

        self::assertStringNotContainsString('seite-', $html);
        self::assertStringContainsString('mailto:shop@web.example.net', $html);
    }

    public function testOhneSofortFreischaltenBleibtContaoZustaendig(): void
    {
        $this->activation()('5', ['groups' => serialize(['3'])], $this->module(false, true));

        self::assertSame([], $this->transport->sent());
        self::assertSame('admin@example.org', $GLOBALS['TL_ADMIN_EMAIL'] ?? null);
    }

    public function testOhneBetreiberadresseNurDerKunde(): void
    {
        $this->source->shopRow['operatorAddress'] = '';

        $this->activation()('5', ['groups' => serialize(['3'])], $this->module(true, true));

        self::assertCount(1, $this->transport->sent());
        self::assertSame('eva@example.org', $this->transport->sent()[0]->getTo()[0]->getAddress());
    }

    /**
     * As usual: protected, below the account page.
     */
    private function closeAccountPage(): void
    {
        $this->connection->insert('tl_page', ['id' => 10, 'pid' => 1, 'type' => 'regular', 'title' => 'Mein Konto', 'published' => 1, 'protected' => 1]);
        $this->connection->insert('tl_page', ['id' => 12, 'pid' => 10, 'type' => 'regular', 'title' => 'Konto schließen', 'published' => 1, 'protected' => 1]);
    }

    private function activation(): RegistrationActivation
    {
        $page = $this->createMock(PageModel::class);
        $page->method('__get')->willReturnMap([['type', 'regular'], ['rootId', 1], ['id', 9]]);

        $request = new Request();
        $request->attributes->set('pageModel', $page);
        $requests = new RequestStack();
        $requests->push($request);

        return new RegistrationActivation($this->connection, $requests, $this->mails());
    }

    private function mails(): RegistrationMail
    {
        $loader = new FilesystemLoader();
        $loader->addPath(__DIR__.'/../../contao/templates', 'Contao');

        $translator = new ContaoLikeTranslator();
        $twig = new Environment($loader, ['strict_variables' => true]);
        $twig->addExtension(new TranslationExtension($translator));

        $factory = new class($this->transport) implements MailTransportFactoryInterface {
            public function __construct(private readonly TransportInterface $transport)
            {
            }

            public function create(array $row): TransportInterface
            {
                return $this->transport;
            }
        };

        $router = $this->createStub(UrlGeneratorInterface::class);
        $router->method('generate')->willReturnCallback(static fn (string $route, array $parameters): string => 'https://shop.test/contao?'.http_build_query($parameters));

        // Every page id is a page; its address names the id.
        $adapter = $this->createMock(Adapter::class);
        $adapter->method('__call')->willReturnCallback(function (string $method, array $arguments): PageModel {
            $page = $this->createMock(PageModel::class);
            $page->method('__get')->willReturnMap([['id', $arguments[0]]]);

            return $page;
        });
        $framework = $this->createMock(ContaoFramework::class);
        $framework->method('getAdapter')->willReturn($adapter);
        $urls = $this->createStub(ContentUrlGenerator::class);
        $urls->method('generate')->willReturnCallback(static fn (PageModel $page): string => 'https://shop.test/seite-'.$page->id);
        $pages = new ShopPageUrls($framework, new ShopResolver($framework), $urls);

        return new RegistrationMail($this->connection, $this->source, new MailRenderer($twig, $translator), new RecipientResolver(), $factory, $router, pageUrls: $pages);
    }

    private function module(bool $atOnce, bool $notify): Module
    {
        $model = $this->createMock(ModuleModel::class);
        $model->method('row')->willReturn(['type' => 'registration', 'consho_activateAtOnce' => $atOnce ? '1' : '', 'consho_notifyOperator' => $notify ? '1' : '']);

        $module = $this->createMock(Module::class);
        $module->method('getModel')->willReturn($model);

        return $module;
    }
}
