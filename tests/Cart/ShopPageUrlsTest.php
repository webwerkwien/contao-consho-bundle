<?php declare(strict_types=1);

namespace Webwerkwien\ContaoConshoBundle\Tests\Cart;

use Contao\CoreBundle\Framework\Adapter;
use Contao\CoreBundle\Framework\ContaoFramework;
use Contao\CoreBundle\Routing\ContentUrlGenerator;
use Contao\PageModel;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\UriSigner;
use Symfony\Component\Routing\Exception\RouteNotFoundException;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Doctrine\DBAL\DriverManager;
use Webwerkwien\ContaoConshoBundle\Cart\ShopPageUrls;
use Webwerkwien\ContaoConshoBundle\Customer\StartPointPage;
use Webwerkwien\ContaoConshoBundle\Tests\Dca\DcaSchema;
use Webwerkwien\ContaoConshoBundle\Shop\ShopResolver;

/**
 * The one place that reads the page fields on the root page.
 *
 * Checked above all are the paths on which there is **no** address: the
 * "add to cart" route and the mini cart fall back on it, and an
 * exception instead of a `null` would take down the page the visitor
 * is looking at.
 */
class ShopPageUrlsTest extends TestCase
{
    private const ROOT = 5;

    private const CART_PAGE = 8;

    public function testDieAdresseDerEingestelltenWarenkorbseite(): void
    {
        $urls = $this->createMock(ContentUrlGenerator::class);
        $urls->method('generate')->willReturn('https://example.com/warenkorb.html');

        $cartPage = $this->cartPageUrl($this->framework($this->createMock(PageModel::class)), $urls);

        self::assertSame('https://example.com/warenkorb.html', $cartPage->ofRoot($this->root(self::CART_PAGE)));
    }

    public function testOhneEingestellteSeiteGibtEsKeineAdresse(): void
    {
        // And the database is not even asked: an installation without a
        // cart page must not search for it on every request.
        $framework = $this->createMock(ContaoFramework::class);
        $framework->expects(self::never())->method('getAdapter');

        $cartPage = $this->cartPageUrl($framework, $this->createMock(ContentUrlGenerator::class));

        self::assertNull($cartPage->ofRoot($this->root(0)));
    }

    public function testEineGeloeschteWarenkorbseiteGibtKeineAdresse(): void
    {
        $cartPage = $this->cartPageUrl($this->framework(null), $this->createMock(ContentUrlGenerator::class));

        self::assertNull($cartPage->ofRoot($this->root(self::CART_PAGE)));
    }

    public function testEineSeiteOhneRouteGibtKeineAdresse(): void
    {
        // ContentUrlGenerator throws for a page without a route — an
        // unpublished cart page, a page in a tree without a
        // root page. That must not take the calling page down with it.
        $urls = $this->createMock(ContentUrlGenerator::class);
        $urls->method('generate')->willThrowException(new RouteNotFoundException());

        $cartPage = $this->cartPageUrl($this->framework($this->createMock(PageModel::class)), $urls);

        self::assertNull($cartPage->ofRoot($this->root(self::CART_PAGE)));
    }

    public function testEineUnterseiteFindetDieWarenkorbseiteUeberIhrenStartpunkt(): void
    {
        $root = $this->root(self::CART_PAGE);

        $pages = $this->createMock(Adapter::class);
        $pages->method('__call')->willReturnCallback(
            /**
             * @param list<mixed> $arguments
             */
            fn (string $method, array $arguments): PageModel|null => match (true) {
                'findByPk' === $method && self::ROOT === $arguments[0] => $root,
                'findById' === $method && self::CART_PAGE === $arguments[0] => $this->createMock(PageModel::class),
                default => null,
            },
        );

        $framework = $this->createMock(ContaoFramework::class);
        $framework->method('getAdapter')->willReturn($pages);

        $urls = $this->createMock(ContentUrlGenerator::class);
        $urls->method('generate')->willReturn('https://example.com/warenkorb.html');

        $subpage = $this->createMock(PageModel::class);
        $subpage->method('__get')->willReturnMap([['id', 12], ['rootId', self::ROOT]]);
        $subpage->method('row')->willReturn(['id' => 12]);

        self::assertSame('https://example.com/warenkorb.html', $this->cartPageUrl($framework, $urls)->ofPage($subpage));
    }

    public function testDieCheckoutSeiteWirdAusDemselbenStartpunktGelesen(): void
    {
        // The same rule, another field — the reason why the class is no
        // longer called CartPageUrl.
        $urls = $this->createMock(ContentUrlGenerator::class);
        $urls->method('generate')->willReturn('https://example.com/kasse.html');

        self::assertSame(
            'https://example.com/kasse.html',
            $this->cartPageUrl($this->frameworkWithRoot(), $urls)->checkoutOfPage($this->subpage()),
        );
    }

    public function testOhneCheckoutSeiteKommtNullUndKeinFehler(): void
    {
        // ⚠️ Since C-1c rootOf() answers `null` for a root page that
        // asks about itself — which is why this test, too, goes through a
        // subpage. Exactly that assumption had once produced the HTTP 400.
        $urls = $this->createMock(ContentUrlGenerator::class);
        $urls->expects(self::never())->method('generate');

        self::assertNull($this->cartPageUrl($this->frameworkWithRoot(0), $urls)->checkoutOfPage($this->subpage()));
    }

    /**
     * "Continue shopping" in an empty basket (Nachlese KK-5): the page picked
     * on the element, else the start of the site — also where the picked page
     * is unpublished, so the link never leads to a 404.
     */
    public function testWeiterEinkaufenFuehrtZurGewaehltenSeite(): void
    {
        self::assertSame('https://example.com/produkte.html', $this->continueUrls(published: true)->continueOfPage($this->subpage(), 20));
    }

    public function testWeiterEinkaufenOhneAuswahlFuehrtZurStartseite(): void
    {
        self::assertSame('https://example.com/', $this->continueUrls(published: true)->continueOfPage($this->subpage(), 0));
    }

    public function testWeiterEinkaufenZuEinerUnveroeffentlichtenSeiteFuehrtZurStartseite(): void
    {
        self::assertSame('https://example.com/', $this->continueUrls(published: false)->continueOfPage($this->subpage(), 20));
    }

    /**
     * Contao creates no root route for a start point without URL prefix that
     * disables the language redirect: then the content URL generator is
     * asked after all.
     */
    public function testWeiterEinkaufenOhneStartpunktRouteFragtDenGenerator(): void
    {
        $urls = $this->continueUrls(published: true, rootRoute: false, generatorKnowsRoot: true);

        self::assertSame('https://example.com/start.html', $urls->continueOfPage($this->subpage(), 0));
    }

    /**
     * Neither way to the start: no link rather than an error on the basket.
     */
    public function testWeiterEinkaufenOhneJedenWegGibtNull(): void
    {
        self::assertNull($this->continueUrls(published: true, rootRoute: false)->continueOfPage($this->subpage(), 0));
    }

    /**
     * The content URL generator, as measured on a real installation: asked
     * for a root page it forwards to the first regular page and throws where
     * that page needs parameters — so by default it fails for the root here.
     */
    private function continueUrls(bool $published, bool $rootRoute = true, bool $generatorKnowsRoot = false): ShopPageUrls
    {
        $root = $this->root(0);

        $picked = $this->createMock(PageModel::class);
        $picked->method('__get')->willReturnMap([['id', 20], ['published', $published]]);

        $pages = $this->createMock(Adapter::class);
        $pages->method('__call')->willReturnCallback(
            fn (string $method, array $arguments): PageModel|null => match (true) {
                \in_array($method, ['findByPk', 'findById'], true) && self::ROOT === $arguments[0] => $root,
                'findById' === $method && 20 === $arguments[0] => $picked,
                default => null,
            },
        );

        $framework = $this->createMock(ContaoFramework::class);
        $framework->method('getAdapter')->willReturn($pages);

        $urls = $this->createMock(ContentUrlGenerator::class);
        $urls->method('generate')->willReturnCallback(
            static function (PageModel $page) use ($picked, $generatorKnowsRoot): string {
                if ($page === $picked) {
                    return 'https://example.com/produkte.html';
                }

                if ($generatorKnowsRoot) {
                    return 'https://example.com/start.html';
                }

                throw new RouteNotFoundException('Unable to generate route for page ID 123.');
            },
        );

        $router = $this->createMock(UrlGeneratorInterface::class);
        $router->method('generate')->willReturnCallback(
            static function (string $name, array $parameters, int $type) use ($rootRoute): string {
                self::assertSame('tl_page.'.self::ROOT.'.root', $name);
                self::assertSame(UrlGeneratorInterface::ABSOLUTE_URL, $type);

                return $rootRoute ? 'https://example.com/' : throw new RouteNotFoundException();
            },
        );

        return new ShopPageUrls($framework, new ShopResolver($framework), $urls, null, null, $router);
    }

    /**
     * Contao's login module follows `?redirect=` only when the address is
     * signed by its URI signer (ModuleLogin) — a check against the same
     * signer, not a look at the string.
     */
    public function testDieAnmeldeseiteMitSigniertemRueckweg(): void
    {
        $signer = new UriSigner('geheim');
        // Two parameters: unencoded, the second would become the login page's own.
        $back = 'https://example.com/produkt/modul.html?variant=4&plan=9';

        $login = $this->loginPageUrls($signer)->loginOfPage($this->subpage(), $back);

        self::assertIsString($login);
        self::assertStringStartsWith('https://example.com/anmelden.html?', $login);
        self::assertTrue($signer->check($login), 'signiert');
        parse_str((string) parse_url($login, PHP_URL_QUERY), $query);
        self::assertSame($back, $query['redirect'] ?? null);
        self::assertFalse((new UriSigner('anders'))->check($login), 'mit einem anderen Schlüssel nicht');
    }

    public function testDieAnmeldeseiteOhneRueckwegOderOhneSigniererBleibtSchlicht(): void
    {
        self::assertSame('https://example.com/anmelden.html', $this->loginPageUrls(new UriSigner('geheim'))->loginOfPage($this->subpage()));
        self::assertSame('https://example.com/anmelden.html', $this->loginPageUrls(null)->loginOfPage($this->subpage(), 'https://example.com/x.html'));
    }

    public function testOhneAnmeldeseiteKeineAdresse(): void
    {
        self::assertNull($this->loginPageUrls(new UriSigner('geheim'), 0)->loginOfPage($this->subpage(), 'https://example.com/x.html'));
    }

    public function testEineUnveroeffentlichteAnmeldeseiteWirdNichtVerlinkt(): void
    {
        self::assertNull($this->loginPageUrls(new UriSigner('geheim'), published: false)->loginOfPage($this->subpage(), 'https://example.com/x.html'));
        self::assertNull($this->loginPageUrls(null, published: false)->loginOfPage($this->subpage()));
    }

    /**
     * Wired as in the container, the link asks StartPointPage — the note's
     * own test — not only the page's published flag: an expired page is not
     * linked although it is published.
     */
    public function testMitDerStartpunktPruefungZaehltDasZeitfenster(): void
    {
        $connection = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
        DcaSchema::createCore($connection, 'tl_page');
        $connection->insert('tl_page', ['id' => self::ROOT, 'pid' => 0, 'type' => 'root', 'published' => 1, 'consho_loginPage' => 9]);
        $connection->insert('tl_page', ['id' => 9, 'pid' => self::ROOT, 'type' => 'regular', 'published' => 1]);

        $urls = $this->loginPageUrls(null, startPointPages: new StartPointPage($connection));
        self::assertSame('https://example.com/anmelden.html', $urls->loginOfPage($this->subpage()));

        $connection->update('tl_page', ['stop' => (string) (time() - 60)], ['id' => 9]);
        self::assertNull($urls->loginOfPage($this->subpage()), 'abgelaufen, obwohl veröffentlicht');
    }

    /**
     * The check as Contao's login module makes it (ModuleLogin::generate()):
     * not on the URL as built, but rebuilt from the request — scheme and host,
     * base URL, path info, and the raw query string. With a login page that
     * already carries a parameter.
     */
    public function testDieSignaturHaeltDiePruefungDesLoginModulsAus(): void
    {
        $signer = new UriSigner('geheim');
        $back = 'https://example.com/produkt/modul.html?variant=4&plan=9';

        $login = $this->loginPageUrls($signer, loginUrl: 'https://example.com/anmelden.html?lang=de')->loginOfPage($this->subpage(), $back);
        self::assertIsString($login);

        $request = Request::create($login);
        $rebuilt = $request->getSchemeAndHttpHost().$request->getBaseUrl().$request->getPathInfo()
            .(null !== ($qs = $request->server->get('QUERY_STRING')) ? '?'.$qs : '');

        self::assertTrue($signer->check($rebuilt));
        self::assertSame($back, $request->query->get('redirect'));
        self::assertSame('de', $request->query->get('lang'), 'der eigene Parameter der Seite bleibt');
    }

    private function loginPageUrls(UriSigner|null $signer, int $loginPageId = 9, bool $published = true, string $loginUrl = 'https://example.com/anmelden.html', StartPointPage|null $startPointPages = null): ShopPageUrls
    {
        $root = $this->createMock(PageModel::class);
        $root->method('__get')->willReturnMap([['id', self::ROOT], ['rootId', self::ROOT]]);
        $root->method('row')->willReturn(['id' => self::ROOT, 'consho_cartPage' => 7, 'consho_loginPage' => $loginPageId]);

        $loginPage = $this->createMock(PageModel::class);
        $loginPage->method('__get')->willReturnMap([['id', 9], ['published', $published]]);
        $pages = $this->createMock(Adapter::class);
        $pages->method('__call')->willReturnCallback(
            static fn (string $method, array $arguments): PageModel|null => match (true) {
                'findByPk' === $method && self::ROOT === $arguments[0] => $root,
                'findById' === $method && 9 === $arguments[0] => $loginPage,
                default => null,
            },
        );

        $framework = $this->createMock(ContaoFramework::class);
        $framework->method('getAdapter')->willReturn($pages);

        $urls = $this->createMock(ContentUrlGenerator::class);
        $urls->method('generate')->willReturnCallback(static fn (object $page): string => $page === $loginPage ? $loginUrl : 'https://example.com/anders.html');

        return new ShopPageUrls($framework, new ShopResolver($framework), $urls, $signer, $startPointPages);
    }

    private function subpage(): PageModel
    {
        $subpage = $this->createMock(PageModel::class);
        $subpage->method('__get')->willReturnMap([['id', 12], ['rootId', self::ROOT]]);
        $subpage->method('row')->willReturn(['id' => 12]);

        return $subpage;
    }

    private function frameworkWithRoot(int $checkoutPageId = 9): ContaoFramework
    {
        $root = $this->root(cartPageId: 7, checkoutPageId: $checkoutPageId);

        $pages = $this->createMock(Adapter::class);
        $pages->method('__call')->willReturnCallback(
            fn (string $method, array $arguments): PageModel|null => match (true) {
                'findByPk' === $method && self::ROOT === $arguments[0] => $root,
                'findById' === $method && 9 === $arguments[0] => $this->createMock(PageModel::class),
                default => null,
            },
        );

        $framework = $this->createMock(ContaoFramework::class);
        $framework->method('getAdapter')->willReturn($pages);

        return $framework;
    }

    private function cartPageUrl(ContaoFramework $framework, ContentUrlGenerator $urls): ShopPageUrls
    {
        return new ShopPageUrls($framework, new ShopResolver($framework), $urls);
    }

    private function root(int $cartPageId, int $checkoutPageId = 0): PageModel
    {
        $root = $this->createMock(PageModel::class);
        $root->method('__get')->willReturnMap([['id', self::ROOT], ['rootId', self::ROOT]]);
        $root->method('row')->willReturn([
            'id' => self::ROOT,
            'consho_cartPage' => $cartPageId,
            'consho_checkoutPage' => $checkoutPageId,
        ]);

        return $root;
    }

    private function framework(PageModel|null $found): ContaoFramework
    {
        $pages = $this->createMock(Adapter::class);
        $pages->method('__call')->willReturn($found);

        $framework = $this->createMock(ContaoFramework::class);
        $framework->method('getAdapter')->willReturn($pages);

        return $framework;
    }
}
