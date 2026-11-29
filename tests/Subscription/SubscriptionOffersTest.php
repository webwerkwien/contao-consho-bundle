<?php declare(strict_types=1);

namespace Webwerkwien\ContaoConshoBundle\Tests\Subscription;

use Doctrine\DBAL\DriverManager;
use PHPUnit\Framework\TestCase;
use Webwerkwien\ContaoConshoBundle\Subscription\RenewalKind;
use Webwerkwien\ContaoConshoBundle\Subscription\SaleModes;
use Webwerkwien\ContaoConshoBundle\Subscription\SaleModeSettings;
use Webwerkwien\ContaoConshoBundle\Subscription\SubscriptionOffers;
use Webwerkwien\ContaoConshoBundle\Subscription\SubscriptionRule;
use Webwerkwien\ContaoConshoBundle\Subscription\SubscriptionRules;
use Webwerkwien\ContaoConshoBundle\Tests\Dca\DcaSchema;

/**
 * Rules: 5 monthly subscription (open-ended), 9 yearly subscription only for group 3,
 * 11 yearly subscription "same term", 12 quarterly subscription.
 */
class SubscriptionOffersTest extends TestCase
{
    public function testNurEinmalkauf(): void
    {
        $offers = $this->offers(new SaleModeSettings(true, []));

        self::assertSame([0 => null], $offers->offered(1, []));
    }

    public function testEinmalkaufZuerstDannDieReihenfolgeDesBetreibers(): void
    {
        $offers = $this->offers(new SaleModeSettings(true, [12, 5]));

        self::assertSame([0, 12, 5], array_keys($offers->offered(1, [])));
    }

    public function testKundengruppenDerRegel(): void
    {
        $offers = $this->offers(new SaleModeSettings(false, [5, 9]));

        self::assertSame([5], array_keys($offers->offered(1, [4])));
        self::assertSame([5, 9], array_keys($offers->offered(1, [3, 4])));
    }

    /**
     * Variant A: "full minimum term" is no longer reserved for
     * business customers — an open rule is open to everyone; the
     * customer groups restrict it (rule 9 here for group 3).
     */
    public function testGleicheLaufzeitEntscheidenNurDieGruppen(): void
    {
        $offers = $this->offers(new SaleModeSettings(false, [11, 5]));

        self::assertSame([11, 5], array_keys($offers->offered(1, [])));

        $rules = $this->rules();
        $rules[11] = new SubscriptionRule(11, 'Jahresabo B2B', 1, 'year', 0, RenewalKind::SameTerm, 14, 30, 14, [3]);
        self::assertSame([5], array_keys($this->offers(new SaleModeSettings(false, [11, 5]), $rules)->offered(1, [4])));
        self::assertSame([11, 5], array_keys($this->offers(new SaleModeSettings(false, [11, 5]), $rules)->offered(1, [3])));
    }

    public function testAllows(): void
    {
        $offers = $this->offers(new SaleModeSettings(false, [5]));

        self::assertTrue($offers->allows(1, 5, []));
        // Not sold as a one-off purchase, and a rule the product does not have.
        self::assertFalse($offers->allows(1, 0, []));
        self::assertFalse($offers->allows(1, 7, []));
        self::assertFalse($offers->allows(1, -1, []));
    }

    /**
     * Sold, but not to these groups: every plan limited to others, no
     * one-time sale. The product page says so instead of a buy button.
     */
    public function testGeschlossenNurWennAlleModelleAnderenGruppenGehoeren(): void
    {
        $offers = $this->offers(new SaleModeSettings(false, [9]));

        self::assertTrue($offers->closedTo(1, []), 'Gast');
        self::assertTrue($offers->closedTo(1, [4]), 'andere Gruppe');
        self::assertFalse($offers->closedTo(1, [3]), 'die Gruppe der Regel');

        self::assertFalse($this->offers(new SaleModeSettings(true, [9]))->closedTo(1, []), 'Einmalkauf steht allen offen');
        self::assertFalse($this->offers(new SaleModeSettings(false, [9, 5]))->closedTo(1, []), 'ein offenes Modell daneben');
    }

    /**
     * Every plan the article is sold with, whoever looks — what a closed
     * product page names with its price. No one-time entry, no deleted rule.
     */
    public function testSoldNenntJedesModellUnabhaengigVonDerGruppe(): void
    {
        $offers = $this->offers(new SaleModeSettings(false, [9, 77, 5]));

        self::assertSame([9, 5], array_keys($offers->sold(1)));
        self::assertSame([9], array_keys($this->offers(new SaleModeSettings(true, [9]))->sold(1)), 'ohne Einmalkauf');
        self::assertSame([], $this->offers(new SaleModeSettings(true, []))->sold(1));
    }

    /**
     * Not sold at all is another case: nothing to sign in for. A product with
     * neither sale mode, or only rules that were deleted since.
     */
    public function testNichtVerkauftIstNichtGeschlossen(): void
    {
        self::assertFalse($this->offers(new SaleModeSettings(false, []))->closedTo(1, []));
        self::assertFalse($this->offers(new SaleModeSettings(false, [77]))->closedTo(1, []));
    }

    /**
     * The same against the schema, not the doubles above: SaleModes reads the
     * main product and its type, SubscriptionRules the stored groups.
     */
    public function testGeschlossenGegenDasSchema(): void
    {
        $connection = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);

        foreach (['tl_consho_product', 'tl_consho_product_type', 'tl_consho_subscription_rule'] as $table) {
            DcaSchema::create($connection, $table);
        }

        $connection->insert('tl_consho_product_type', ['id' => 1, 'title' => 'Lizenz', 'kind' => 'digital']);
        $connection->insert('tl_consho_subscription_rule', ['id' => 9, 'title' => 'Jahresabo B2B', 'termLength' => 1, 'termUnit' => 'year', 'billingInterval' => 12, 'renewal' => 'sameTerm', $connection->quoteIdentifier('groups') => serialize(['3'])]);
        $connection->insert('tl_consho_subscription_rule', ['id' => 5, 'title' => 'Monatsabo', 'termLength' => 1, 'termUnit' => 'month', 'billingInterval' => 1, 'renewal' => 'indefinite']);
        $connection->insert('tl_consho_product', ['id' => 1, 'title' => 'Modul', 'alias' => 'modul', 'productType' => 1, 'saleOnce' => 0, 'saleSubscription' => 1, 'subscriptionRules' => serialize(['9'])]);
        $connection->insert('tl_consho_product', ['id' => 2, 'title' => 'Offen', 'alias' => 'offen', 'productType' => 1, 'saleOnce' => 0, 'saleSubscription' => 1, 'subscriptionRules' => serialize(['9', '5'])]);

        $offers = new SubscriptionOffers(new SaleModes($connection), new SubscriptionRules($connection));

        self::assertTrue($offers->closedTo(1, []));
        self::assertFalse($offers->closedTo(1, [3]));
        self::assertFalse($offers->closedTo(2, []));
    }

    /**
     * @param array<int, SubscriptionRule>|null $rules
     */
    private function offers(SaleModeSettings $settings, array|null $rules = null): SubscriptionOffers
    {
        $connection = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
        $all = $rules ?? $this->rules();

        $saleModes = new class($connection, $settings) extends SaleModes {
            public function __construct(\Doctrine\DBAL\Connection $connection, private readonly SaleModeSettings $settings)
            {
                parent::__construct($connection);
            }

            public function of(int $articleId): SaleModeSettings
            {
                return $this->settings;
            }
        };

        $ruleReader = new class($connection, $all) extends SubscriptionRules {
            /**
             * @param array<int, SubscriptionRule> $all
             */
            public function __construct(\Doctrine\DBAL\Connection $connection, private readonly array $all)
            {
                parent::__construct($connection);
            }

            public function byIds(array $ids): array
            {
                $found = [];

                foreach ($ids as $id) {
                    if (isset($this->all[$id])) {
                        $found[$id] = $this->all[$id];
                    }
                }

                return $found;
            }
        };

        return new SubscriptionOffers($saleModes, $ruleReader);
    }

    /**
     * @return array<int, SubscriptionRule>
     */
    private function rules(): array
    {
        return [
            5 => new SubscriptionRule(5, 'Monatsabo', 1, 'year', 1, RenewalKind::Indefinite, 14, 30, 14, []),
            9 => new SubscriptionRule(9, 'Jahresabo Gruppe 3', 1, 'year', 0, RenewalKind::Ends, 14, 30, 14, [3]),
            11 => new SubscriptionRule(11, 'Jahresabo B2B', 1, 'year', 0, RenewalKind::SameTerm, 30, 60, 14, []),
            12 => new SubscriptionRule(12, 'Vierteljahr', 1, 'year', 3, RenewalKind::Ends, 14, 30, 14, []),
        ];
    }
}
