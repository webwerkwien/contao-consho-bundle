<?php declare(strict_types=1);

namespace Webwerkwien\ContaoConshoBundle\Tests\Seo;

use Contao\CoreBundle\Framework\Adapter;
use Contao\CoreBundle\Framework\ContaoFramework;
use Contao\CoreBundle\InsertTag\OutputType;
use Contao\CoreBundle\InsertTag\ResolvedInsertTag;
use Contao\CoreBundle\InsertTag\ResolvedParameters;
use Contao\CoreBundle\Routing\ContentUrlGenerator;
use Contao\CoreBundle\Routing\PageFinder;
use Contao\PageModel;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Routing\Exception\RouteNotFoundException;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Webwerkwien\ContaoConshoBundle\Catalog\DbalCatalogSchedule;
use Webwerkwien\ContaoConshoBundle\Catalog\VisibilityCriteria;
use Webwerkwien\ContaoConshoBundle\Seo\ProductLinkInsertTag;
use Webwerkwien\ContaoConshoBundle\Seo\ProductLinkTarget;
use Webwerkwien\ContaoConshoBundle\Seo\ProductPageRepositoryInterface;
use Webwerkwien\ContaoConshoBundle\Seo\ProductUrlGenerator;
use Webwerkwien\ContaoConshoBundle\Shop\ShopResolver;
use Webwerkwien\ContaoConshoBundle\Tests\Dca\DcaSchema;
use Webwerkwien\ContaoConshoBundle\Translation\ShopLanguages;

/**
 * {{consho_product_url::<id>}} and {{consho_product_link::<id>[::<text>]}}:
 * a product address in any text, built by ProductUrlGenerator for the start
 * point of the page the tag stands on.
 */
final class ProductLinkInsertTagTest extends TestCase
{
    private const ROOT = 3;

    private const DETAIL_PAGE = 5;

    private const SHOP = 7;

    private Connection $connection;

    protected function setUp(): void
    {
        $this->connection = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);

        foreach (['tl_consho_product', 'tl_consho_product_shop', 'tl_consho_translation', 'tl_consho_shop', 'tl_consho_price'] as $table) {
            DcaSchema::create($this->connection, $table);
        }

        DcaSchema::createCore($this->connection, 'tl_page');

        $this->connection->insert('tl_consho_shop', ['id' => self::SHOP, 'fallbackLanguage' => 'de']);
        $this->product(10, title: 'Kräuterbitter', alias: 'kraeuterbitter');
    }

    public function testLinkWithTheProductNameInTheLanguageOfThePage(): void
    {
        $result = $this->tag()->__invoke($this->insertTag('consho_product_link', '10'));

        self::assertSame('<a href="/de/produkt/kraeuterbitter">Kräuterbitter</a>', $result->getValue());
        self::assertSame(OutputType::html, $result->getOutputType());
        self::assertSame(
            ['contao.db.tl_page.3', 'contao.db.tl_consho_product.10', 'contao.db.tl_page.5'],
            $result->getCacheTags(),
            'start point, product and detail page',
        );
    }

    public function testTheAddressOnly(): void
    {
        $result = $this->tag()->__invoke($this->insertTag('consho_product_url', '10'));

        self::assertSame('/de/produkt/kraeuterbitter', $result->getValue());
        self::assertSame(OutputType::url, $result->getOutputType());
    }

    /** The same tag on an English page: the translated alias and name. */
    public function testOnAPageInAnotherLanguageTheTranslation(): void
    {
        $this->connection->insert('tl_consho_translation', [
            'pid' => 10,
            'ptable' => 'tl_consho_product',
            'language' => 'en',
            'alias' => 'herbal-bitters',
            'title' => 'Herbal Bitters',
        ]);

        $result = $this->tag(language: 'en')->__invoke($this->insertTag('consho_product_link', '10'));

        self::assertSame('<a href="/en/produkt/herbal-bitters">Herbal Bitters</a>', $result->getValue());
    }

    public function testAnOwnTextIsEscaped(): void
    {
        self::assertSame(
            '<a href="/de/produkt/kraeuterbitter">Im Shop &lt;jetzt&gt; →</a>',
            $this->tag()->__invoke($this->insertTag('consho_product_link', '10', 'Im Shop <jetzt> →'))->getValue(),
        );
    }

    /** A variant has no address of its own: its main product's, preselected. */
    public function testAVariantLeadsToItsMainProductPreselected(): void
    {
        $this->product(11, pid: 10, title: 'Variante', alias: '');

        $result = $this->tag()->__invoke($this->insertTag('consho_product_link', '11'));

        self::assertSame('<a href="/de/produkt/kraeuterbitter?variant=11">Kräuterbitter</a>', $result->getValue());
        self::assertSame(['contao.db.tl_page.3', 'contao.db.tl_consho_product.10', 'contao.db.tl_page.5'], $result->getCacheTags());
    }

    /** Never a link to nowhere — and the tags stay, so publishing it shows the link. */
    public function testEmptyForAProductThatCannotBeShownHere(): void
    {
        $this->product(20, title: 'Entwurf', alias: 'entwurf', published: false);
        $this->product(21, title: 'Fremd', alias: 'fremd', shop: 8);
        $this->product(12, pid: 10, title: 'Variante aus', alias: '', published: false);
        // A second, visible variant keeps the main product visible (rule 3), so
        // the variant itself is what is checked.
        $this->product(13, pid: 10, title: 'Variante an', alias: '');
        self::assertNotSame('', $this->tag()->__invoke($this->insertTag('consho_product_url', '10'))->getValue(), 'main product still visible');

        foreach (['20' => 'unpublished', '21' => 'other shop', '12' => 'unpublished variant'] as $id => $case) {
            foreach (['consho_product_link', 'consho_product_url'] as $name) {
                self::assertSame('', $this->tag()->__invoke($this->insertTag($name, (string) $id))->getValue(), $case);
            }
        }

        self::assertSame(
            ['contao.db.tl_page.3', 'contao.db.tl_consho_product.20', 'contao.db.tl_page.5'],
            $this->tag()->__invoke($this->insertTag('consho_product_link', '20'))->getCacheTags(),
        );
    }

    /**
     * A start date ahead changes the answer without anybody saving: the empty
     * result lives until then, and a visible one until its stop.
     */
    public function testTheResultExpiresAtTheNextStartOrStop(): void
    {
        $tomorrow = time() + 86_400;
        $this->product(30, title: 'Ab morgen', alias: 'ab-morgen', start: (string) $tomorrow);
        $this->product(31, title: 'Bis morgen', alias: 'bis-morgen', stop: (string) $tomorrow);

        $later = $this->tag()->__invoke($this->insertTag('consho_product_link', '30'));
        $ending = $this->tag()->__invoke($this->insertTag('consho_product_url', '31'));

        self::assertSame('', $later->getValue());
        self::assertSame($tomorrow, $later->getExpiresAt()?->getTimestamp());
        self::assertSame('/de/produkt/bis-morgen', $ending->getValue());
        self::assertSame($tomorrow, $ending->getExpiresAt()?->getTimestamp());
        self::assertNull($this->tag()->__invoke($this->insertTag('consho_product_url', '10'))->getExpiresAt(), 'nothing scheduled');
    }

    public function testEmptyWithoutAShopPageOrAProduct(): void
    {
        foreach (['consho_product_link', 'consho_product_url'] as $name) {
            self::assertSame('', $this->tag(page: false)->__invoke($this->insertTag($name, '10'))->getValue(), 'no current page');
            self::assertSame('', $this->tag(shop: false)->__invoke($this->insertTag($name, '10'))->getValue(), 'page outside a shop');
            self::assertSame('', $this->tag()->__invoke($this->insertTag($name))->getValue(), 'no id');
            self::assertSame('', $this->tag()->__invoke($this->insertTag($name, 'abc'))->getValue(), 'not a number');
            self::assertSame('', $this->tag()->__invoke($this->insertTag($name, '999'))->getValue(), 'unknown id');
            self::assertSame('', $this->tag(detailPage: false)->__invoke($this->insertTag($name, '10'))->getValue(), 'no detail page');
            self::assertSame('', $this->tag(routable: false)->__invoke($this->insertTag($name, '10'))->getValue(), 'route missing');
        }
    }

    private function insertTag(string $name, string ...$parameters): ResolvedInsertTag
    {
        return new ResolvedInsertTag($name, new ResolvedParameters(array_values($parameters)), []);
    }

    private function product(int $id, int $pid = 0, string $title = '', string $alias = '', bool $published = true, int $shop = self::SHOP, string $start = '', string $stop = ''): void
    {
        $this->connection->insert('tl_consho_product', [
            'id' => $id,
            'pid' => $pid,
            'title' => $title,
            'alias' => $alias,
            'published' => $published ? 1 : 0,
            'start' => $start,
            'stop' => $stop,
        ]);

        if (0 === $pid || self::SHOP !== $shop) {
            $this->connection->insert('tl_consho_product_shop', ['pid' => $id, 'shop' => $shop]);
        }
    }

    private function tag(bool $page = true, bool $shop = true, string $language = 'de', bool $detailPage = true, bool $routable = true): ProductLinkInsertTag
    {
        $root = $this->createMock(PageModel::class);
        $root->method('__get')->willReturnMap([['type', 'root'], ['id', self::ROOT], ['language', $language]]);
        $root->method('row')->willReturn(['id' => self::ROOT, 'consho_shop' => $shop ? self::SHOP : 0]);

        $detail = $this->createMock(PageModel::class);
        $detail->method('row')->willReturn(['conshoPathTemplate' => '{alias}']);

        $pagesById = [self::ROOT => $root, self::DETAIL_PAGE => $detail];

        $adapter = $this->createMock(Adapter::class);
        $adapter->method('__call')->willReturnCallback(static fn (string $method, array $arguments): PageModel|null => \in_array($method, ['findById', 'findByPk'], true) ? ($pagesById[$arguments[0]] ?? null) : null);

        $framework = $this->createMock(ContaoFramework::class);
        $framework->method('getAdapter')->willReturnMap([[PageModel::class, $adapter]]);

        $repository = $this->createMock(ProductPageRepositoryInterface::class);
        $repository->method('findForRootPage')->willReturn($detailPage ? self::DETAIL_PAGE : null);
        $repository->method('urlValues')->willReturnCallback(fn (int $productId, string $lang, string $fallback): array => [
            'alias' => (string) $this->connection->fetchOne(
                "SELECT COALESCE(NULLIF(t.alias, ''), p.alias) FROM tl_consho_product p LEFT JOIN tl_consho_translation t ON t.pid = p.id AND t.ptable = 'tl_consho_product' AND t.language = ? WHERE p.id = ?",
                [$lang === $fallback ? '-' : $lang, $productId],
            ),
            'sku' => '',
            'manufacturer' => '',
            'type' => '',
        ]);

        $urls = $this->createMock(ContentUrlGenerator::class);

        if ($routable) {
            $urls->method('generate')->willReturnCallback(static function (PageModel $target, array $values, int $referenceType) use ($language): string {
                self::assertSame(UrlGeneratorInterface::ABSOLUTE_PATH, $referenceType);

                return '/'.$language.'/produkt/'.$values['alias'].(isset($values['variant']) ? '?variant='.$values['variant'] : '');
            });
        } else {
            $urls->method('generate')->willThrowException(new RouteNotFoundException());
        }

        $finder = $this->createMock(PageFinder::class);
        $finder->method('getCurrentPage')->willReturn($page ? $root : null);

        $resolver = new ShopResolver($framework);
        $languages = new ShopLanguages($this->connection);

        return new ProductLinkInsertTag(
            $finder,
            $resolver,
            $languages,
            new ProductLinkTarget($this->connection, new VisibilityCriteria()),
            new ProductUrlGenerator($urls, $repository, $framework, $resolver, $languages),
            $repository,
            new DbalCatalogSchedule($this->connection),
        );
    }
}
