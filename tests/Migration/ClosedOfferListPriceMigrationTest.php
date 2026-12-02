<?php declare(strict_types=1);

namespace Webwerkwien\ContaoConshoBundle\Tests\Migration;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use PHPUnit\Framework\TestCase;
use Webwerkwien\ContaoConshoBundle\Catalog\ProjectionState;
use Webwerkwien\ContaoConshoBundle\Catalog\VisibilityCriteria;
use Webwerkwien\ContaoConshoBundle\Catalog\VisibilityProjector;
use Webwerkwien\ContaoConshoBundle\Catalog\VisibilityRows;
use Webwerkwien\ContaoConshoBundle\Migration\ClosedOfferListPriceMigration;
use Webwerkwien\ContaoConshoBundle\Pricing\ArticlePriceResolver;
use Webwerkwien\ContaoConshoBundle\Pricing\BasePriceCalculator;
use Webwerkwien\ContaoConshoBundle\Pricing\DbalArticleTaxClasses;
use Webwerkwien\ContaoConshoBundle\Pricing\DbalArticleTree;
use Webwerkwien\ContaoConshoBundle\Pricing\DbalMarketRepository;
use Webwerkwien\ContaoConshoBundle\Pricing\DbalPriceRepository;
use Webwerkwien\ContaoConshoBundle\Pricing\ListPriceProjector;
use Webwerkwien\ContaoConshoBundle\Pricing\PriceCalculator;
use Webwerkwien\ContaoConshoBundle\Subscription\SaleModes;
use Webwerkwien\ContaoConshoBundle\Subscription\SubscriptionOffers;
use Webwerkwien\ContaoConshoBundle\Subscription\SubscriptionRules;
use Webwerkwien\ContaoConshoBundle\Tests\Catalog\CatalogSchema;
use Webwerkwien\ContaoConshoBundle\Tests\Dca\DcaSchema;
use Webwerkwien\ContaoConshoBundle\Tests\Pricing\SqliteProjectionWriter;
use Webwerkwien\ContaoConshoBundle\Tests\Tax\TaxFixture;
use Webwerkwien\ContaoConshoBundle\Translation\ShopLanguages;

/**
 * P91 as changed: a closed offer gets its list price only once something
 * refreshes it. Without this migration the listings of a shop selling to
 * businesses only would stay empty until each product is saved.
 */
class ClosedOfferListPriceMigrationTest extends TestCase
{
    use CatalogSchema;
    use TaxFixture;

    private Connection $connection;

    protected function setUp(): void
    {
        $this->connection = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
        $this->createCatalogSchema($this->connection);
        $this->createRootPageTable($this->connection);
        DcaSchema::create($this->connection, 'tl_consho_subscription_rule');

        $this->insertRootPage(1, 'de', 1);
        $this->insertShop(['id' => 1, 'fallbackLanguage' => 'de', 'country' => 'AT']);
        $this->connection->insert('tl_consho_subscription_rule', ['id' => 3, 'title' => 'Firmen', 'billingInterval' => 12, 'renewal' => 'ends', $this->connection->quoteIdentifier('groups') => serialize(['7'])]);
    }

    public function testBeforeTheSchemaUpdateItDoesNotRun(): void
    {
        $this->connection->executeStatement('DROP TABLE tl_consho_subscription_rule');

        self::assertFalse($this->migration()->shouldRun());
    }

    public function testAClosedOfferIsProjectedOnce(): void
    {
        // No type at all counts as physical, and a physical article is never a subscription (SaleModes).
        $this->insertProductType(['id' => 1, 'kind' => 'service']);
        $this->insertProduct(['id' => 1, 'pid' => 0, 'published' => 1, 'productType' => 1, 'saleOnce' => 0, 'saleSubscription' => 1, 'subscriptionRules' => serialize(['3'])]);
        $this->insertProductShop(['pid' => 1, 'shop' => 1]);
        $this->insertPrice(['pid' => 1, 'net' => '100.0000', 'subscriptionRule' => 3]);

        $migration = $this->migration();

        self::assertTrue($migration->shouldRun());
        self::assertTrue($migration->run()->isSuccessful());

        self::assertSame(
            [['subscriptionRule' => 3, 'gross' => '120.0000']],
            array_map(
                static fn (array $row): array => ['subscriptionRule' => (int) $row['subscriptionRule'], 'gross' => \sprintf('%.4F', $row['gross'])],
                $this->connection->fetchAllAssociative('SELECT subscriptionRule, gross FROM tl_consho_product_list_price'),
            ),
        );
        self::assertSame(1, (int) $this->connection->fetchOne('SELECT COUNT(*) FROM tl_consho_product_visibility WHERE main = 1 AND variant = 0'), 'listed, not only priced');
        self::assertFalse($migration->shouldRun());
    }

    public function testAPhysicalProductIsNotTouched(): void
    {
        // Ticked for subscriptions, but physical: SaleModes sells it once only.
        $this->insertProductType(['id' => 2, 'kind' => 'physical']);
        $this->insertProduct(['id' => 2, 'pid' => 0, 'published' => 1, 'productType' => 2, 'saleOnce' => 0, 'saleSubscription' => 1, 'subscriptionRules' => serialize(['3'])]);

        self::assertStringContainsString('0 subscription-only product(s)', (string) $this->migration()->run()->getMessage());
    }

    public function testAShopWithoutClosedOffersDoesNotKeepTheMigrationPending(): void
    {
        $migration = $this->migration();
        $migration->run();

        self::assertSame(0, (int) $this->connection->fetchOne('SELECT COUNT(*) FROM tl_consho_product_list_price'));
        self::assertFalse($migration->shouldRun(), 'the marker counts, not the result');
    }

    private function migration(): ClosedOfferListPriceMigration
    {
        $prices = new DbalPriceRepository($this->connection);
        $offers = new SubscriptionOffers(new SaleModes($this->connection), new SubscriptionRules($this->connection));
        $resolver = new ArticlePriceResolver(new PriceCalculator($prices), $prices, new BasePriceCalculator(), $this->grossCalculator(), new DbalArticleTaxClasses($this->connection), $offers);
        $state = new ProjectionState($this->connection);

        return new ClosedOfferListPriceMigration(
            $this->connection,
            new ListPriceProjector($prices, $resolver, new SqliteProjectionWriter($this->connection), new DbalArticleTree($this->connection), new DbalMarketRepository($this->connection)),
            new VisibilityProjector($this->connection, new VisibilityRows(new VisibilityCriteria()), new ShopLanguages($this->connection), $state),
            $state,
        );
    }
}
