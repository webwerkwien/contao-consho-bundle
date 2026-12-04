<?php declare(strict_types=1);

namespace Webwerkwien\ContaoConshoBundle\Tests\EventListener;

use Contao\CoreBundle\Framework\Adapter;
use Contao\CoreBundle\Framework\ContaoFramework;
use Contao\CoreBundle\Routing\ContentUrlGenerator;
use Contao\PageModel;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Terminal42\ChangeLanguage\Event\ChangelanguageNavigationEvent;
use Terminal42\ChangeLanguage\Navigation\NavigationItem;
use Terminal42\ChangeLanguage\Navigation\UrlParameterBag;
use Webwerkwien\ContaoConshoBundle\Catalog\VisibilityCriteria;
use Webwerkwien\ContaoConshoBundle\Controller\Page\ProductPageController;
use Webwerkwien\ContaoConshoBundle\EventListener\ChangeLanguageListener;
use Webwerkwien\ContaoConshoBundle\Seo\ProductAddressLookup;
use Webwerkwien\ContaoConshoBundle\Seo\ProductPageRepositoryInterface;
use Webwerkwien\ContaoConshoBundle\Seo\ProductUrlGenerator;
use Webwerkwien\ContaoConshoBundle\Shop\ShopResolver;
use Webwerkwien\ContaoConshoBundle\Tests\Dca\DcaSchema;
use Webwerkwien\ContaoConshoBundle\Translation\ShopLanguages;

/**
 * Shop 1 with default language de; product 10 in shop 1. Start point 22 is
 * the English one, its product page 168 sits below the shop page 170.
 */
class ChangeLanguageListenerTest extends TestCase
{
    private const ADDRESS = 'https://example.org/en/product/bitters';

    /** @var list<array{PageModel, bool, bool}> */
    private array $targets = [];

    /** @var list<string> */
    private array $redirects = [];

    /** @var array<string, mixed> */
    private array $routeValues = [];

    /**
     * Shared, and filled by event(): the listener is built before the event
     * in every test (callee before arguments).
     */
    private RequestStack $requests;

    protected function setUp(): void
    {
        $this->requests = new RequestStack();
        $this->targets = [];
        $this->redirects = [];
        $this->routeValues = [];
    }

    public function testVerweistAufDasselbeProduktInDerAnderenSprache(): void
    {
        $this->listener(translatedInto: 'en')($this->event($this->productRequest()));

        self::assertSame([self::ADDRESS], $this->redirects);
        self::assertCount(1, $this->targets);
        self::assertTrue($this->targets[0][1], 'the product itself is a direct fallback');
        self::assertFalse($this->targets[0][2]);
    }

    public function testNimmtDieVorgewaehlteVarianteMit(): void
    {
        $this->listener(translatedInto: 'en')($this->event($this->productRequest(variant: '7')));

        self::assertSame('7', $this->routeValues[ProductUrlGenerator::VARIANT_PARAMETER] ?? null);
    }

    public function testOhneVarianteBleibtDieAdresseOhneVariante(): void
    {
        $this->listener(translatedInto: 'en')($this->event($this->productRequest()));

        self::assertArrayNotHasKey(ProductUrlGenerator::VARIANT_PARAMETER, $this->routeValues);
    }

    public function testDerAktiveEintragBleibtDerAktive(): void
    {
        $this->listener(translatedInto: 'en')($this->event($this->productRequest(), current: true));

        self::assertCount(1, $this->targets);
        self::assertTrue($this->targets[0][2]);
    }

    public function testOhneUebersetzungFuehrtDerLinkAufDieShopSeite(): void
    {
        /*
         * The product page there would answer 404 for this alias. The module's
         * own fallback was the start page; the shop page above the product
         * page is the nearer thing, and "no direct fallback" says it is not
         * the same content.
         */
        $shopPage = $this->pageModel(['id' => 170, 'pid' => 22, 'type' => 'regular']);

        $this->listener(translatedInto: null, parent: $shopPage)($this->event($this->productRequest()));

        self::assertSame([], $this->redirects);
        self::assertCount(1, $this->targets);
        self::assertSame($shopPage, $this->targets[0][0]);
        self::assertFalse($this->targets[0][1]);
    }

    public function testOhneVerknuepfteProduktseiteBleibtDieWahlDesModuls(): void
    {
        $this->listener(translatedInto: null)($this->event($this->productRequest(), linked: false));

        self::assertSame([], $this->targets);
    }

    public function testEineProduktseiteDirektUnterDemStartpunktHatKeineShopSeite(): void
    {
        $root = $this->pageModel(['id' => 22, 'pid' => 0, 'type' => 'root']);

        $event = $this->event($this->productRequest());
        $this->listener(translatedInto: null, parent: $root)($event);

        self::assertSame([], $this->targets);
        self::assertFalse($event->isSkipped());
    }

    public function testOhneShopSeiteUndMitProduktseiteAlsErsterSeiteFaelltDieSpracheWeg(): void
    {
        /*
         * The module would fall back to the first page below the start point,
         * a product page, and fail a second time without catching it.
         */
        $root = $this->pageModel(['id' => 22, 'pid' => 0, 'type' => 'root']);
        $first = $this->pageModel(['id' => 168, 'pid' => 22, 'type' => ProductPageController::TYPE]);

        $event = $this->event($this->productRequest());
        $this->listener(translatedInto: null, parent: $root, firstPage: $first)($event);

        self::assertSame([], $this->targets);
        self::assertTrue($event->isSkipped());
    }

    public function testOhneVerknuepfungUndMitProduktseiteAlsErsterSeiteFaelltDieSpracheWeg(): void
    {
        $first = $this->pageModel(['id' => 168, 'pid' => 22, 'type' => ProductPageController::TYPE]);

        $event = $this->event($this->productRequest(), linked: false);
        $this->listener(translatedInto: null, firstPage: $first)($event);

        self::assertSame([], $this->targets);
        self::assertTrue($event->isSkipped());
    }

    public function testMitGewoehnlicherSeiteUnterDemStartpunktBleibtDieSpracheStehen(): void
    {
        /*
         * The module takes the first `regular` page, even if a product page is
         * sorted before it.
         */
        $product = $this->pageModel(['id' => 168, 'pid' => 22, 'type' => ProductPageController::TYPE]);
        $regular = $this->pageModel(['id' => 169, 'pid' => 22, 'type' => 'regular']);

        $event = $this->event($this->productRequest(), linked: false);
        $this->listener(translatedInto: null, firstPage: $product, firstRegular: $regular)($event);

        self::assertSame([], $this->targets);
        self::assertFalse($event->isSkipped());
    }

    public function testMitAndererErsterSeiteBleibtDieSpracheStehen(): void
    {
        $first = $this->pageModel(['id' => 169, 'pid' => 22, 'type' => 'forward']);

        $event = $this->event($this->productRequest(), linked: false);
        $this->listener(translatedInto: null, firstPage: $first)($event);

        self::assertSame([], $this->targets);
        self::assertFalse($event->isSkipped());
    }

    public function testEineProduktseiteAlsElternseiteIstKeineShopSeite(): void
    {
        $outer = $this->pageModel(['id' => 170, 'pid' => 22, 'type' => ProductPageController::TYPE]);
        $regular = $this->pageModel(['id' => 169, 'pid' => 22, 'type' => 'regular']);

        $event = $this->event($this->productRequest());
        $this->listener(translatedInto: null, parent: $outer, firstRegular: $regular)($event);

        self::assertSame([], $this->targets);
        self::assertFalse($event->isSkipped());
    }

    public function testEineWeiterleitungAufEineProduktseiteIstKeineShopSeite(): void
    {
        $forward = $this->pageModel(['id' => 170, 'pid' => 22, 'type' => 'forward', 'jumpTo' => 171]);
        $product = $this->pageModel(['id' => 171, 'pid' => 22, 'type' => ProductPageController::TYPE]);

        $event = $this->event($this->productRequest());
        $this->listener(translatedInto: null, parent: $forward, firstPage: $forward, byId: [171 => $product])($event);

        self::assertSame([], $this->targets);
        self::assertTrue($event->isSkipped());
    }

    public function testEineWeiterleitungAufEineGewoehnlicheSeiteIstEineShopSeite(): void
    {
        $forward = $this->pageModel(['id' => 170, 'pid' => 22, 'type' => 'forward', 'jumpTo' => 171]);
        $regular = $this->pageModel(['id' => 171, 'pid' => 22, 'type' => 'regular']);

        $this->listener(translatedInto: null, parent: $forward, byId: [171 => $regular])($this->event($this->productRequest()));

        self::assertCount(1, $this->targets);
        self::assertSame($forward, $this->targets[0][0]);
    }

    public function testEineWeiterleitungOhneZielBleibtBeiGewoehnlichenSeiten(): void
    {
        // Without a jump-to page Contao forwards to the first regular page,
        // which is never a product page.
        $forward = $this->pageModel(['id' => 170, 'pid' => 22, 'type' => 'forward']);

        $this->listener(translatedInto: null, parent: $forward)($this->event($this->productRequest()));

        self::assertCount(1, $this->targets);
        self::assertSame($forward, $this->targets[0][0]);
    }

    public function testEinKreisAusWeiterleitungenLaesstDieSpracheWeg(): void
    {
        $forward = $this->pageModel(['id' => 170, 'pid' => 22, 'type' => 'forward', 'jumpTo' => 170]);

        $event = $this->event($this->productRequest(), linked: false);
        $this->listener(translatedInto: null, firstPage: $forward, byId: [170 => $forward])($event);

        self::assertSame([], $this->targets);
        self::assertTrue($event->isSkipped());
    }

    public function testEineUebersetzteProduktseiteFaelltNieWeg(): void
    {
        $first = $this->pageModel(['id' => 168, 'pid' => 22, 'type' => ProductPageController::TYPE]);

        $event = $this->event($this->productRequest());
        $this->listener(translatedInto: 'en', firstPage: $first)($event);

        self::assertFalse($event->isSkipped());
        self::assertCount(1, $this->targets);
    }

    public function testAufAnderenSeitenGreiftEsNicht(): void
    {
        $this->listener(translatedInto: 'en')($this->event(Request::create('https://example.org/de/shop')));

        self::assertSame([], $this->targets);
    }

    public function testEinStartpunktOhneShopBleibtUnberuehrt(): void
    {
        $shopPage = $this->pageModel(['id' => 170, 'pid' => 22, 'type' => 'regular']);

        $this->listener(translatedInto: 'en', parent: $shopPage)($this->event($this->productRequest(), shop: 0));

        self::assertSame([], $this->targets);
    }

    public function testEineVerknuepfteSeiteAndererArtBleibtUnberuehrt(): void
    {
        /*
         * Only a linked PRODUCT page has the shop page above it. Anything else
         * the module found is its own choice, and its parent may be anything.
         */
        $shopPage = $this->pageModel(['id' => 170, 'pid' => 22, 'type' => 'regular']);

        $this->listener(translatedInto: null, parent: $shopPage)($this->event($this->productRequest(), targetType: 'regular'));

        self::assertSame([], $this->targets);
    }

    public function testOhneProduktseiteUnterDemStartpunktBleibtDieWahlDesModuls(): void
    {
        $this->listener(translatedInto: 'en', productPage: false)($this->event($this->productRequest()));

        self::assertSame([], $this->targets);
    }

    /**
     * @param array<int, PageModel> $byId
     */
    private function listener(string|null $translatedInto, PageModel|null $parent = null, bool $productPage = true, PageModel|null $firstPage = null, PageModel|null $firstRegular = null, array $byId = []): ChangeLanguageListener
    {
        $catalogue = $this->catalogue($translatedInto);

        $urls = $this->createMock(ContentUrlGenerator::class);
        $urls->method('generate')->willReturnCallback(function (object $page, array $values): string {
            $this->routeValues = $values;

            return self::ADDRESS;
        });

        $repository = $this->createMock(ProductPageRepositoryInterface::class);

        $repository->method('findForRootPage')->willReturn($productPage ? 168 : null);
        $repository->method('urlValues')->willReturn([]);

        $generatorPages = $this->createMock(Adapter::class);
        $generatorPages->method('__call')->willReturn($this->pageModel(['id' => 22, 'type' => 'root', 'language' => 'en']));

        $generatorFramework = $this->createMock(ContaoFramework::class);
        $generatorFramework->method('getAdapter')->willReturn($generatorPages);

        $listenerPages = $this->createMock(Adapter::class);
        $listenerPages->method('__call')->willReturnCallback(
            static fn (string $method, array $arguments): PageModel|null => match (true) {
                'findPublishedById' === $method && 170 === $arguments[0] => $parent,
                // As in Contao: the first only ever finds type `regular`, the
                // second any routable type.
                'findFirstPublishedRegularByPid' === $method && 22 === $arguments[0] => $firstRegular,
                'findFirstPublishedByPid' === $method && 22 === $arguments[0] => $firstPage,
                'findById' === $method => $byId[$arguments[0]] ?? null,
                default => null,
            },
        );

        $listenerFramework = $this->createMock(ContaoFramework::class);
        $listenerFramework->method('getAdapter')->willReturn($listenerPages);

        return new ChangeLanguageListener(
            $this->requests,
            $listenerFramework,
            new ShopResolver($this->createMock(ContaoFramework::class)),
            new ShopLanguages($catalogue),
            new ProductAddressLookup($catalogue, new VisibilityCriteria()),
            new ProductUrlGenerator(
                $urls,
                $repository,
                $generatorFramework,
                new ShopResolver($this->createMock(ContaoFramework::class)),
                new ShopLanguages($catalogue),
            ),
            function (PageModel $like, string $address): PageModel {
                $this->redirects[] = $address;

                return $like;
            },
        );
    }

    private function productRequest(string|null $variant = null): Request
    {
        $request = Request::create('https://example.org/de/produkt/schwedenbitter', 'GET', null === $variant ? [] : ['variant' => $variant]);
        $request->attributes->set(ProductPageController::PRODUCT_ATTRIBUTE, 10);

        return $request;
    }

    private function event(Request $request, bool $current = false, bool $linked = true, int $shop = 1, string $targetType = ProductPageController::TYPE): ChangelanguageNavigationEvent
    {
        $this->requests->push($request);

        $root = $this->pageModel(['id' => 22, 'pid' => 0, 'type' => 'root', 'language' => 'en', 'consho_shop' => $shop]);
        $target = $linked ? $this->pageModel(['id' => 168, 'pid' => 170, 'type' => $targetType, 'language' => 'en']) : null;

        $item = $this->createMock(NavigationItem::class);
        $item->method('getRootPage')->willReturn($root);
        $item->method('getTargetPage')->willReturn($target);
        $item->method('isCurrentPage')->willReturn($current);
        $item->method('setTargetPage')->willReturnCallback(function (PageModel $page, bool $direct, bool $isCurrent = false): void {
            $this->targets[] = [$page, $direct, $isCurrent];
        });

        return new ChangelanguageNavigationEvent($item, new UrlParameterBag());
    }

    /**
     * @param array<string, int|string> $row
     */
    private function pageModel(array $row): PageModel
    {
        $page = $this->createMock(PageModel::class);
        $page->method('__get')->willReturnCallback(static fn (string $key): int|string|null => $row[$key] ?? null);
        $page->method('row')->willReturn($row);

        return $page;
    }

    /**
     * A real catalogue over an in-memory database, as in the redirect
     * listener's test: visibility is asked in the start point's language.
     */
    private function catalogue(string|null $translatedInto): Connection
    {
        $connection = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);

        DcaSchema::create($connection, 'tl_consho_product');
        DcaSchema::create($connection, 'tl_consho_product_shop');
        DcaSchema::create($connection, 'tl_consho_translation');
        DcaSchema::createCore($connection, 'tl_page');
        DcaSchema::create($connection, 'tl_consho_shop');

        $connection->insert('tl_consho_shop', ['id' => 1, 'fallbackLanguage' => 'de']);
        $connection->insert('tl_consho_product', ['id' => 10, 'published' => 1]);
        $connection->insert('tl_consho_product_shop', ['pid' => 10, 'shop' => 1]);

        if (null !== $translatedInto) {
            $connection->insert('tl_consho_translation', ['pid' => 10, 'ptable' => 'tl_consho_product', 'language' => $translatedInto, 'alias' => 'bitters']);
        }

        return $connection;
    }
}
