<?php declare(strict_types=1);

namespace Webwerkwien\ContaoConshoBundle\Tests\Customer;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use PHPUnit\Framework\TestCase;
use Webwerkwien\ContaoConshoBundle\Config\ConfigurationFinding;
use Webwerkwien\ContaoConshoBundle\Customer\LoginLinkIssueSource;
use Webwerkwien\ContaoConshoBundle\Customer\StartPointPage;
use Webwerkwien\ContaoConshoBundle\Setup\SetupStep;
use Webwerkwien\ContaoConshoBundle\Subscription\SaleModes;
use Webwerkwien\ContaoConshoBundle\Subscription\SubscriptionOffers;
use Webwerkwien\ContaoConshoBundle\Subscription\SubscriptionRules;
use Webwerkwien\ContaoConshoBundle\Tests\Dca\DcaSchema;

/**
 * A shop in which buying needs an account — no guest checkout, or a product
 * closed to visitors who are not logged in — and start points without a login
 * page: a note, one per shop. Real offers against the schema, no mock: the
 * question "closed to guests" is the product page's own.
 */
final class LoginLinkIssueSourceTest extends TestCase
{
    private Connection $connection;

    protected function setUp(): void
    {
        $this->connection = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
        DcaSchema::createCore($this->connection, 'tl_page');

        foreach (['tl_consho_shop', 'tl_consho_product', 'tl_consho_product_shop', 'tl_consho_product_type', 'tl_consho_subscription_rule'] as $table) {
            DcaSchema::create($this->connection, $table);
        }

        $this->connection->insert('tl_consho_shop', ['id' => 1, 'title' => 'Webshop', 'guestCheckout' => 1]);
        $this->connection->insert('tl_page', ['id' => 1, 'type' => 'root', 'title' => 'Shop DE', 'published' => 1, 'consho_shop' => 1]);
        $this->connection->insert('tl_page', ['id' => 2, 'type' => 'rootfallback', 'title' => 'Shop EN', 'published' => 1, 'consho_shop' => 1]);
        $this->connection->insert('tl_page', ['id' => 30, 'pid' => 1, 'type' => 'regular', 'title' => 'Anmelden', 'published' => 1]);

        $this->connection->insert('tl_consho_product_type', ['id' => 1, 'title' => 'Lizenz', 'kind' => 'digital']);
        $this->connection->insert('tl_consho_subscription_rule', ['id' => 9, 'title' => 'Jahresabo B2B', 'termLength' => 1, 'termUnit' => 'year', 'billingInterval' => 12, 'renewal' => 'sameTerm', $this->connection->quoteIdentifier('groups') => serialize(['3'])]);
        $this->connection->insert('tl_consho_subscription_rule', ['id' => 5, 'title' => 'Monatsabo', 'termLength' => 1, 'termUnit' => 'month', 'billingInterval' => 1, 'renewal' => 'indefinite']);
    }

    public function testGastbestellungUndOffeneProdukteBrauchenKeineAnmeldung(): void
    {
        $this->product(1, ['9', '5']);

        self::assertSame([], $this->source()->issues());
    }

    public function testOhneGastbestellungWerdenDieStartpunkteGenannt(): void
    {
        $this->connection->update('tl_consho_shop', ['guestCheckout' => 0], ['id' => 1]);

        $issues = $this->source()->issues();

        self::assertCount(1, $issues);
        self::assertSame(ConfigurationFinding::LoginLinkMissing, $issues[0]->finding);
        self::assertFalse($issues[0]->finding->isWarning(), 'ein Hinweis');
        self::assertSame(['page'], $issues[0]->finding->fixedIn());
        self::assertNull(SetupStep::of($issues[0]->finding), 'die Einrichtung nennt nur Warnungen');
        self::assertSame(['shop' => 'Webshop', 'roots' => 'Shop DE, Shop EN'], $issues[0]->context);
        self::assertSame(1, $issues[0]->shopId);
    }

    public function testEinProduktNurFuerKundengruppenBrauchtDieAnmeldung(): void
    {
        $this->product(1, ['9']);

        self::assertSame('Shop DE, Shop EN', $this->roots());

        $this->connection->update('tl_consho_product', ['published' => 0], ['id' => 1]);
        self::assertSame([], $this->source()->issues(), 'ein unveröffentlichtes zählt nicht');

        $this->connection->update('tl_consho_product', ['published' => 1, 'saleOnce' => 1], ['id' => 1]);
        self::assertSame([], $this->source()->issues(), 'mit Einmalkauf kauft der Gast');

        $this->connection->update('tl_consho_product', ['saleOnce' => 0], ['id' => 1]);
        $this->connection->insert('tl_consho_shop', ['id' => 2, 'title' => 'Zweiter Shop', 'guestCheckout' => 1]);
        $this->connection->update('tl_consho_product_shop', ['shop' => 2], ['pid' => 1]);
        self::assertSame([], $this->source()->issues(), 'in einem anderen Shop');
    }

    /**
     * A large catalogue must not cost a query per product: without a rule
     * limited to groups, and for a product with a one-time sale, the product
     * page's question is not asked at all.
     */
    public function testNurProdukteOhneEinmalkaufUndNurMitGruppenregelnWerdenGefragt(): void
    {
        $this->product(1, ['9']);
        $this->connection->update('tl_consho_product', ['saleOnce' => 1], ['id' => 1]);

        $offers = $this->createMock(SubscriptionOffers::class);
        $offers->expects(self::never())->method('closedTo');
        $source = new LoginLinkIssueSource($this->connection, $offers, new StartPointPage($this->connection));

        self::assertSame([], $source->issues(), 'Einmalkauf');

        $this->connection->update('tl_consho_product', ['saleOnce' => 0], ['id' => 1]);
        $this->connection->update('tl_consho_subscription_rule', [$this->connection->quoteIdentifier('groups') => serialize([])], ['id' => 9]);

        self::assertSame([], $source->issues(), 'keine Regel mit Kundengruppen');
    }

    public function testEineGeaenderteRegelGiltBeiDerNaechstenPruefung(): void
    {
        $this->product(1, ['9']);
        $this->connection->update('tl_consho_subscription_rule', [$this->connection->quoteIdentifier('groups') => null], ['id' => 9]);
        $source = $this->source();

        self::assertCount(0, $source->issues());

        $this->connection->update('tl_consho_subscription_rule', [$this->connection->quoteIdentifier('groups') => serialize(['3'])], ['id' => 9]);

        self::assertCount(1, $source->issues(), 'derselbe Dienst, eine Prüfung später');
    }

    public function testEineVeroeffentlichteAnmeldeseiteGenuegt(): void
    {
        $this->connection->update('tl_consho_shop', ['guestCheckout' => 0], ['id' => 1]);
        $this->connection->update('tl_page', ['consho_loginPage' => 30], ['id' => 1]);

        self::assertSame('Shop EN', $this->roots());

        $this->connection->update('tl_page', ['published' => 0], ['id' => 30]);
        self::assertSame('Shop DE, Shop EN', $this->roots(), 'eine unveröffentlichte zählt nicht');

        $this->connection->update('tl_page', ['published' => 1], ['id' => 30]);
        $this->connection->insert('tl_page', ['id' => 32, 'pid' => 2, 'type' => 'regular', 'title' => 'Log in', 'published' => 1]);
        $this->connection->update('tl_page', ['consho_loginPage' => 32], ['id' => 2]);
        self::assertSame([], $this->source()->issues());
    }

    /**
     * The link's own test (StartPointPage): a page a guest cannot open counts
     * as missing — expired, protected on the way up, or under another start
     * point.
     */
    public function testNurEineFuerGaesteErreichbareAnmeldeseiteZaehlt(): void
    {
        $this->connection->update('tl_consho_shop', ['guestCheckout' => 0], ['id' => 1]);
        $this->connection->update('tl_page', ['consho_loginPage' => 30], ['id' => 1]);
        self::assertSame('Shop EN', $this->roots());

        $this->connection->update('tl_page', ['stop' => (string) (time() - 60)], ['id' => 30]);
        self::assertSame('Shop DE, Shop EN', $this->roots(), 'abgelaufen');

        $this->connection->update('tl_page', ['stop' => ''], ['id' => 30]);
        $this->connection->insert('tl_page', ['id' => 31, 'pid' => 1, 'type' => 'regular', 'title' => 'Konto', 'published' => 1, 'protected' => 1]);
        $this->connection->update('tl_page', ['pid' => 31], ['id' => 30]);
        self::assertSame('Shop DE, Shop EN', $this->roots(), 'geschützt über den Vorfahren');

        $this->connection->update('tl_page', ['pid' => 1], ['id' => 30]);
        $this->connection->update('tl_page', ['consho_loginPage' => 30], ['id' => 2]);
        self::assertSame('Shop EN', $this->roots(), 'unter einem fremden Startpunkt');
    }

    public function testUnveroeffentlichteStartpunkteZaehlenNicht(): void
    {
        $this->connection->update('tl_consho_shop', ['guestCheckout' => 0], ['id' => 1]);
        $this->connection->update('tl_page', ['published' => 0], ['id' => 2]);

        self::assertSame('Shop DE', $this->roots());
    }

    /**
     * @param list<string> $rules
     */
    private function product(int $id, array $rules): void
    {
        $this->connection->insert('tl_consho_product', ['id' => $id, 'pid' => 0, 'title' => 'Modul', 'alias' => 'modul-'.$id, 'productType' => 1, 'published' => 1, 'saleOnce' => 0, 'saleSubscription' => 1, 'subscriptionRules' => serialize($rules)]);
        $this->connection->insert('tl_consho_product_shop', ['pid' => $id, 'shop' => 1]);
    }

    private function roots(): string
    {
        return (string) ($this->source()->issues()[0]->context['roots'] ?? '');
    }

    private function source(): LoginLinkIssueSource
    {
        return new LoginLinkIssueSource($this->connection, new SubscriptionOffers(new SaleModes($this->connection), new SubscriptionRules($this->connection)), new StartPointPage($this->connection));
    }
}
