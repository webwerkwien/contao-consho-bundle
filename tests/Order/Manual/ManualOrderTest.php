<?php declare(strict_types=1);

namespace Webwerkwien\ContaoConshoBundle\Tests\Order\Manual;

use Contao\CoreBundle\Intl\Countries;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use PHPUnit\Framework\TestCase;
use Symfony\Component\DependencyInjection\ServiceLocator;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorage;
use Webwerkwien\ContaoConshoBundle\Address\Address;
use Webwerkwien\ContaoConshoBundle\Address\AddressNormalizer;
use Webwerkwien\ContaoConshoBundle\Address\PhoneNormalizer;
use Webwerkwien\ContaoConshoBundle\Cart\CartAgeLimit;
use Webwerkwien\ContaoConshoBundle\Cart\CartPricer;
use Webwerkwien\ContaoConshoBundle\Cart\CartToken;
use Webwerkwien\ContaoConshoBundle\Cart\DbalCartRepository;
use Webwerkwien\ContaoConshoBundle\Checkout\AgeGate;
use Webwerkwien\ContaoConshoBundle\Checkout\CheckoutCalculator;
use Webwerkwien\ContaoConshoBundle\Checkout\CheckoutState;
use Webwerkwien\ContaoConshoBundle\Checkout\ShippingTaxSplitter;
use Webwerkwien\ContaoConshoBundle\Notification\OrderPageLink;
use Webwerkwien\ContaoConshoBundle\Order\AfterPurchase;
use Webwerkwien\ContaoConshoBundle\Order\Manual\ManualOrder;
use Webwerkwien\ContaoConshoBundle\Order\Manual\ManualOrderArticlesInterface;
use Webwerkwien\ContaoConshoBundle\Order\Manual\ManualOrderRefused;
use Webwerkwien\ContaoConshoBundle\Order\Manual\ManualOrderRequest;
use Webwerkwien\ContaoConshoBundle\Order\OrderOrigin;
use Webwerkwien\ContaoConshoBundle\Order\PlacedOrder;
use Webwerkwien\ContaoConshoBundle\Order\PurchaseHandlerInterface;
use Webwerkwien\ContaoConshoBundle\Payment\PaymentHandlerInterface;
use Webwerkwien\ContaoConshoBundle\Payment\PaymentHandlers;
use Webwerkwien\ContaoConshoBundle\Payment\PaymentMethod;
use Webwerkwien\ContaoConshoBundle\Payment\PaymentMethodRepositoryInterface;
use Webwerkwien\ContaoConshoBundle\Payment\PaymentStarter;
use Webwerkwien\ContaoConshoBundle\Payment\PrepaymentHandler;
use Webwerkwien\ContaoConshoBundle\Pricing\ArticleTreeInterface;
use Webwerkwien\ContaoConshoBundle\Pricing\CartLinePrice;
use Webwerkwien\ContaoConshoBundle\Pricing\CartLinePriceSource;
use Webwerkwien\ContaoConshoBundle\Pricing\GrossCalculator;
use Webwerkwien\ContaoConshoBundle\Pricing\PriceAudienceResolver;
use Webwerkwien\ContaoConshoBundle\Shipping\ArticleShippingDataInterface;
use Webwerkwien\ContaoConshoBundle\Shipping\FlatRateShipping;
use Webwerkwien\ContaoConshoBundle\Shipping\ShippingMethod;
use Webwerkwien\ContaoConshoBundle\Shipping\ShippingMethodRepositoryInterface;
use Webwerkwien\ContaoConshoBundle\Shipping\ShippingMethodTypes;
use Webwerkwien\ContaoConshoBundle\Shipping\ShippingTaxMode;
use Webwerkwien\ContaoConshoBundle\Shop\ShopCurrencies;
use Webwerkwien\ContaoConshoBundle\Tax\CountryProvider;
use Webwerkwien\ContaoConshoBundle\Tax\TaxRateRepositoryInterface;
use Webwerkwien\ContaoConshoBundle\Tax\TaxResolver;
use Webwerkwien\ContaoConshoBundle\Tests\Dca\DcaSchema;
use Webwerkwien\ContaoConshoBundle\Tests\Order\RecordingConfirmations;
use Webwerkwien\ContaoConshoBundle\Translation\ShopLanguages;

/**
 * An order taken by phone: quoted from a basket of its own, placed through
 * the checkout's purchase, confirmed, and refused wherever the customer would
 * have to do something at the screen.
 */
class ManualOrderTest extends TestCase
{
    private const SHOP = 1;
    private const ROOT = 3;
    private const ARTICLE = 5;
    private const DIGITAL = 6;
    private const AGE_LIMITED = 7;
    private const VOUCHER = 8;

    private Connection $connection;

    private RecordingPurchases $purchases;

    private RecordingConfirmations $confirmations;

    private int $paymentStarts = 0;

    protected function setUp(): void
    {
        $this->connection = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);

        foreach (['tl_consho_shop', 'tl_consho_cart', 'tl_consho_cart_item', 'tl_consho_product', 'tl_consho_order'] as $table) {
            DcaSchema::create($this->connection, $table);
        }

        $this->connection->executeStatement('CREATE TABLE tl_page (id INTEGER PRIMARY KEY, type VARCHAR(32), language VARCHAR(8), consho_shop INTEGER, consho_currency VARCHAR(3))');
        $this->connection->insert('tl_page', ['id' => self::ROOT, 'type' => 'root', 'language' => 'de', 'consho_shop' => self::SHOP, 'consho_currency' => 'EUR']);

        $this->connection->insert('tl_consho_shop', [
            'id' => self::SHOP,
            'title' => 'Laden',
            'fallbackLanguage' => 'de',
            'country' => 'AT',
            'currencies' => serialize(['EUR']),
            'deliveryCountries' => serialize(['AT']),
            'guestCheckout' => 1,
        ]);

        foreach ([self::ARTICLE, self::DIGITAL, self::VOUCHER] as $id) {
            $this->connection->insert('tl_consho_product', ['id' => $id, 'pid' => 0, 'minimumAge' => 0]);
        }

        $this->connection->insert('tl_consho_product', ['id' => self::AGE_LIMITED, 'pid' => 0, 'minimumAge' => 18]);

        $this->purchases = new RecordingPurchases($this->connection);
        $this->confirmations = new RecordingConfirmations();
    }

    public function testDasAngebotNenntDieSummeUndLegtEinenEigenenWarenkorbAn(): void
    {
        $quote = $this->orders()->quote($this->request(), 1_757_000_000);

        self::assertSame('EUR', $quote->currency);
        self::assertSame([['sku' => 'SB-250', 'quantity' => '2', 'gross' => '120.00']], $quote->lines);
        self::assertSame('Paket', $quote->shippingTitle);
        self::assertSame('Vorkasse', $quote->paymentTitle);
        self::assertSame('126.00', $quote->grossTotal);

        $cart = $this->connection->fetchAssociative('SELECT tokenHash, member, shop, state FROM tl_consho_cart WHERE id = ?', [$quote->cartId]);
        self::assertSame(['tokenHash' => null, 'member' => 0, 'shop' => self::SHOP, 'state' => 'open'], $cart);
    }

    public function testAngebotenWerdenNurZahlungsartenOhneAnbieter(): void
    {
        $quote = $this->orders()->quote($this->request(), 1_757_000_000);

        self::assertSame([['id' => 9, 'title' => 'Vorkasse']], $quote->paymentOptions);
    }

    public function testDieBestellungLaeuftUeberDenKaufDerKasse(): void
    {
        $orders = $this->orders();
        $quote = $orders->quote($this->request(), 1_757_000_000);

        $placed = $orders->place(self::SHOP, $quote->cartId, '126.00', 'de', '', 1_757_000_100);

        self::assertCount(1, $this->purchases->calls);
        $call = $this->purchases->calls[0];
        self::assertSame($quote->cartId, $call['cartId']);
        self::assertSame(self::ROOT, $call['rootId']);
        self::assertSame(0, $call['memberId'], 'eine Gastbestellung');
        self::assertSame('{"via":"connect"}', $call['origin']?->toJson());

        self::assertSame('B-00001', $placed->orderNumber);
        self::assertSame('126.00', $placed->grandTotal);
        self::assertFalse($placed->wasAlreadyPlaced);
        self::assertTrue($placed->confirmationSent);
    }

    public function testDieBestaetigungGehtHinausUndDieZahlungWirdEroeffnet(): void
    {
        $orders = $this->orders();
        $quote = $orders->quote($this->request(), 1_757_000_000);
        $placed = $orders->place(self::SHOP, $quote->cartId, '126.00', 'de', '', 1_757_000_100);

        self::assertSame([[$placed->orderId, self::ROOT, 'https://example.org/bestellung?consho_order=mail', 1_757_000_100]], $this->confirmations->calls);
        self::assertSame(1, $this->paymentStarts);
    }

    public function testEinZweiterAufrufLiefertDieselbeBestellung(): void
    {
        $orders = $this->orders();
        $quote = $orders->quote($this->request(), 1_757_000_000);
        $first = $orders->place(self::SHOP, $quote->cartId, '126.00', 'de', '', 1_757_000_100);

        $second = $orders->place(self::SHOP, $quote->cartId, '126.00', 'de', '', 1_757_000_200);

        self::assertSame($first->orderId, $second->orderId);
        self::assertSame('B-00001', $second->orderNumber);
        self::assertTrue($second->wasAlreadyPlaced);
        self::assertCount(1, $this->purchases->calls);
        self::assertCount(1, $this->confirmations->calls, 'keine zweite Mail');
        self::assertSame(1, $this->paymentStarts);
    }

    public function testWarDerKaufSchonGelaufenGehtNichtsZweimalHinaus(): void
    {
        // Two place() calls at the same moment: the second one's purchase
        // finds the basket converted and answers with the first one's order.
        $orders = $this->orders();
        $quote = $orders->quote($this->request(), 1_757_000_000);
        $this->purchases->answersAlreadyPlaced = true;

        $placed = $orders->place(self::SHOP, $quote->cartId, '126.00', 'de', '', 1_757_000_100);

        self::assertTrue($placed->wasAlreadyPlaced);
        self::assertFalse($placed->confirmationSent);
        self::assertSame([], $this->confirmations->calls);
        self::assertSame(0, $this->paymentStarts);
    }

    public function testEineGeaenderteSummeWirdAbgelehnt(): void
    {
        $orders = $this->orders();
        $quote = $orders->quote($this->request(), 1_757_000_000);

        $this->expectException(ManualOrderRefused::class);
        $this->expectExceptionMessage('The order now comes to 126.00 EUR, not 120.00. Tell the customer and confirm the new total.');

        $orders->place(self::SHOP, $quote->cartId, '120.00', 'de', '', 1_757_000_100);
    }

    public function testDieSummeDarfAnders_geschriebenSein(): void
    {
        $orders = $this->orders();
        $quote = $orders->quote($this->request(), 1_757_000_000);

        self::assertSame('B-00001', $orders->place(self::SHOP, $quote->cartId, '126', 'de', '', 1_757_000_100)->orderNumber);
    }

    public function testKeinBetragWirdAbgelehnt(): void
    {
        $orders = $this->orders();
        $quote = $orders->quote($this->request(), 1_757_000_000);

        $this->expectException(ManualOrderRefused::class);
        $this->expectExceptionMessage('"126,00" is no amount. Give the total of the quote, e.g. 126.00.');

        $orders->place(self::SHOP, $quote->cartId, '126,00', 'de', '', 1_757_000_100);
    }

    public function testDerWarenkorbEinesKundenWirdNichtBestellt(): void
    {
        $repository = new DbalCartRepository($this->connection);
        $cartId = $repository->create(CartToken::hash(str_repeat('t', 64)), 0, self::SHOP, 1_000);

        $this->expectException(ManualOrderRefused::class);
        $this->expectExceptionMessage('is a customer\'s basket, not one of a quote. Ask for a quote first; it names the basket.');

        $this->orders()->place(self::SHOP, $cartId, '126.00', 'de', '', 1_757_000_100);
    }

    public function testEinWarenkorbEinesAnderenShopsWirdNichtBestellt(): void
    {
        $orders = $this->orders();
        $quote = $orders->quote($this->request(), 1_757_000_000);

        $this->expectException(ManualOrderRefused::class);
        $this->expectExceptionMessage(\sprintf('Basket %d belongs to another shop. Give the shop of the quote.', $quote->cartId));

        $orders->place(self::SHOP + 1, $quote->cartId, '126.00', 'de', '', 1_757_000_100);
    }

    public function testEinUmgewandelterWarenkorbDerKasseWirdNichtBeantwortet(): void
    {
        $this->connection->insert('tl_consho_order', ['id' => 40, 'shop' => self::SHOP, 'orderNumber' => 'B-00040', 'grandTotal' => '10.0000', 'currency' => 'EUR']);
        $repository = new DbalCartRepository($this->connection);
        $cartId = $repository->create(CartToken::hash(str_repeat('t', 64)), 0, self::SHOP, 1_000);
        $repository->markConverted($cartId, 40, 1_001);

        $this->expectException(ManualOrderRefused::class);
        $this->expectExceptionMessage('is a customer\'s basket, not one of a quote. Ask for a quote first; it names the basket.');

        $this->orders()->place(self::SHOP, $cartId, '10.00', 'de', '', 1_757_000_100);
    }

    public function testEinUnbekannterWarenkorbNenntDenWeg(): void
    {
        $this->expectException(ManualOrderRefused::class);
        $this->expectExceptionMessage('There is no basket 99. Ask for a quote first; it names the basket.');

        $this->orders()->place(self::SHOP, 99, '126.00', 'de', '', 1_757_000_100);
    }

    public function testWasDieKasseBemaengeltWirdInWortenGenannt(): void
    {
        $billing = new Address(firstname: 'Erika', lastname: 'Muster', street: 'Hauptstraße 5', postal: '10115', city: 'Berlin', country: 'DE', email: 'erika@example.org');

        $this->expectException(ManualOrderRefused::class);
        $this->expectExceptionMessage('The order cannot be placed: the shop does not deliver to this country.');

        $this->orders()->quote(new ManualOrderRequest(self::SHOP, 'de', [['sku' => 'SB-250', 'quantity' => '2']], $billing, shippingMethod: 4, paymentMethod: 9), 1_757_000_000);
    }

    public function testOhneGastbestellungKeineTelefonbestellung(): void
    {
        $this->connection->update('tl_consho_shop', ['guestCheckout' => 0], ['id' => self::SHOP]);

        $this->expectException(ManualOrderRefused::class);
        $this->expectExceptionMessage('Shop 1 takes no orders without an account (guest checkout is off), so none by phone either.');

        $this->orders()->quote($this->request(), 1_757_000_000);
    }

    public function testEinUnbekannterShopNenntDieVorhandenen(): void
    {
        $this->expectException(ManualOrderRefused::class);
        $this->expectExceptionMessage('There is no shop 9. Shops: 1 (Laden).');

        $this->orders()->quote(new ManualOrderRequest(9, 'de', [['sku' => 'SB-250', 'quantity' => '1']], $this->billing()), 1_757_000_000);
    }

    public function testEineSpracheOhneBestellseiteNenntDieVorhandenen(): void
    {
        $this->expectException(ManualOrderRefused::class);
        $this->expectExceptionMessage('Shop 1 has no start point with an order page in "fr". Languages: de.');

        $this->orders()->quote(new ManualOrderRequest(self::SHOP, 'fr', [['sku' => 'SB-250', 'quantity' => '1']], $this->billing(), shippingMethod: 4, paymentMethod: 9), 1_757_000_000);
    }

    public function testEineFremdeWaehrungNenntDieVorhandenen(): void
    {
        $this->expectException(ManualOrderRefused::class);
        $this->expectExceptionMessage('Shop 1 does not take "CHF". Currencies: EUR.');

        $this->orders()->quote(new ManualOrderRequest(self::SHOP, 'de', [['sku' => 'SB-250', 'quantity' => '1']], $this->billing(), shippingMethod: 4, paymentMethod: 9, currency: 'chf'), 1_757_000_000);
    }

    public function testOhneProduktKeinAngebot(): void
    {
        $this->expectException(ManualOrderRefused::class);
        $this->expectExceptionMessage('An order needs at least one product: give its SKU and quantity.');

        $this->orders()->quote(new ManualOrderRequest(self::SHOP, 'de', [], $this->billing()), 1_757_000_000);
    }

    public function testOhneEmailKeineBestaetigungAlsoKeinAngebot(): void
    {
        $this->expectException(ManualOrderRefused::class);
        $this->expectExceptionMessage('The billing address needs an e-mail address: the confirmation goes there.');

        $this->orders()->quote(new ManualOrderRequest(self::SHOP, 'de', [['sku' => 'SB-250', 'quantity' => '1']], new Address(firstname: 'Erika', lastname: 'Muster', street: 'Hauptstraße 5', postal: '1100', city: 'Wien', country: 'AT'), shippingMethod: 4, paymentMethod: 9), 1_757_000_000);
    }

    public function testDigitaleInhalteWerdenAbgelehnt(): void
    {
        $this->expectException(ManualOrderRefused::class);
        $this->expectExceptionMessage('Digital content cannot be ordered by phone: the right of withdrawal lapses only with the customer\'s own consent, given in the shop.');

        $this->orders()->quote($this->request('DIGI'), 1_757_000_000);
    }

    public function testGutscheineWerdenAbgelehnt(): void
    {
        $this->expectException(ManualOrderRefused::class);
        $this->expectExceptionMessage('Vouchers cannot be ordered by phone. The customer buys them in the shop.');

        $this->orders()->quote($this->request('GUT'), 1_757_000_000);
    }

    public function testEineAltersgrenzeWirdAbgelehnt(): void
    {
        $this->expectException(ManualOrderRefused::class);
        $this->expectExceptionMessage('A product has an age limit of 18. Its buyer confirms the date of birth in the shop.');

        $this->orders()->quote($this->request('AB18'), 1_757_000_000);
    }

    public function testEineZahlungsartMitAnbieterWirdAbgelehnt(): void
    {
        $this->expectException(ManualOrderRefused::class);
        $this->expectExceptionMessage('"Karte" pays through a provider, and nobody is at the screen to be sent there. Payment methods: 9 (Vorkasse).');

        $this->orders()->quote($this->request(paymentMethod: 10), 1_757_000_000);
    }

    public function testDieZahlungsartWirdAuchBeimBestellenGeprueft(): void
    {
        $orders = $this->orders();
        $quote = $orders->quote($this->request(), 1_757_000_000);
        $repository = new DbalCartRepository($this->connection);
        $data = $repository->checkoutDataOf($quote->cartId);
        $repository->saveCheckoutData($quote->cartId, new \Webwerkwien\ContaoConshoBundle\Checkout\CheckoutData($data->billing, $data->shipping, false, 4, 10), 1_757_000_050);

        $this->expectException(ManualOrderRefused::class);
        $this->expectExceptionMessage('pays through a provider');

        $orders->place(self::SHOP, $quote->cartId, '126.00', 'de', '', 1_757_000_100);
    }

    private function request(string $sku = 'SB-250', int $paymentMethod = 9): ManualOrderRequest
    {
        return new ManualOrderRequest(self::SHOP, 'de', [['sku' => $sku, 'quantity' => '2']], $this->billing(), shippingMethod: 4, paymentMethod: $paymentMethod);
    }

    private function billing(): Address
    {
        return new Address(firstname: 'Erika', lastname: 'Muster', street: 'Hauptstraße 5', postal: '1100', city: 'Wien', country: 'AT', email: 'Erika@Example.org');
    }

    private function orders(): ManualOrder
    {
        $links = $this->createMock(OrderPageLink::class);
        $links->method('rootWithOrderPage')->willReturnCallback(static fn (int $shopId, string $language): int|null => self::SHOP === $shopId && 'de' === $language ? self::ROOT : null);
        $links->method('forMail')->willReturn('https://example.org/bestellung?consho_order=mail');

        $payments = $this->createMock(PaymentStarter::class);
        $payments->method('start')->willReturnCallback(function (): null {
            ++$this->paymentStarts;

            return null;
        });

        return new ManualOrder(
            $this->connection,
            new DbalCartRepository($this->connection),
            new FakeArticles(['SB-250' => self::ARTICLE, 'DIGI' => self::DIGITAL, 'AB18' => self::AGE_LIMITED, 'GUT' => self::VOUCHER]),
            $this->calculator(),
            new CartAgeLimit($this->connection),
            new ShopLanguages($this->connection),
            new ShopCurrencies($this->connection),
            new PriceAudienceResolver(new TokenStorage(), $this->connection),
            new AddressNormalizer($this->countries(), new PhoneNormalizer()),
            new FakePaymentMethods(),
            $this->purchases,
            $links,
            new AfterPurchase($this->confirmations),
            $payments,
        );
    }

    private function calculator(): CheckoutCalculator
    {
        $prices = new class implements CartLinePriceSource {
            public function forCartLine(int $articleId, int $mainProductId, string $currency, string $quantity, int $now, array $customerGroups = [], int $subscriptionRule = 0): CartLinePrice
            {
                return new CartLinePrice('50.0000', 1);
            }
        };

        $tree = $this->createMock(ArticleTreeInterface::class);
        $tree->method('articlesOf')->willReturnCallback(static fn (array $ids): array => array_combine($ids, $ids));

        $shipping = new class implements ShippingMethodRepositoryInterface {
            public function forShop(int $shopId, string $currency, string $language = '', string $fallback = ''): array
            {
                return [new ShippingMethod(4, 'flat_rate', 'Paket', ShippingTaxMode::Fixed, 1, ['net' => '5.0000'])];
            }
        };

        $provider = $this->createStub(PaymentHandlerInterface::class);
        $provider->method('isAvailable')->willReturn(true);

        $articles = new class([self::DIGITAL => 'digital', self::VOUCHER => 'voucher']) implements ArticleShippingDataInterface {
            /**
             * @param array<int, string> $kinds
             */
            public function __construct(private readonly array $kinds)
            {
            }

            public function of(array $articleIds): array
            {
                $data = [];

                foreach ($articleIds as $id) {
                    $data[$id] = ['weight' => '0.0000', 'length' => '0.0000', 'width' => '0.0000', 'height' => '0.0000', 'kind' => $this->kinds[$id] ?? 'physical'];
                }

                return $data;
            }
        };

        $gross = $this->grossCalculator();

        return new CheckoutCalculator(
            new CartPricer($tree, $prices, $gross, null, $articles),
            $shipping,
            new ShippingMethodTypes(new ServiceLocator(['flat_rate' => static fn (): FlatRateShipping => new FlatRateShipping()])),
            new FakePaymentMethods(),
            new PaymentHandlers(new ServiceLocator([
                'prepayment' => static fn (): PaymentHandlerInterface => new PrepaymentHandler(),
                'provider' => static fn (): PaymentHandlerInterface => $provider,
            ])),
            new ShippingTaxSplitter(),
            $gross,
            new AgeGate(),
            $articles,
        );
    }

    private function grossCalculator(): GrossCalculator
    {
        $rates = new class implements TaxRateRepositoryInterface {
            public function findRate(int $taxClassId, string $countryCode, int $timestamp): string|null
            {
                return 'AT' === $countryCode ? '20.0000' : null;
            }

            public function findConfiguredCountries(int $taxClassId, int $timestamp): array
            {
                return ['AT'];
            }

            public function findTaxClassIdsUsedByShop(int $shopId): array
            {
                return [1];
            }

            public function findClassesWithBoundaryIn(int $after, int $until): array
            {
                return [];
            }
        };

        return new GrossCalculator(new TaxResolver($rates, $this->countries()));
    }

    private function countries(): CountryProvider
    {
        $countries = $this->createMock(Countries::class);
        $countries->method('getCountryCodes')->willReturn(['AT', 'DE']);
        $countries->method('getCountries')->willReturn(['AT' => 'Österreich', 'DE' => 'Deutschland']);

        return new CountryProvider($countries);
    }
}

final class FakeArticles implements ManualOrderArticlesInterface
{
    /**
     * @param array<string, int> $ids
     */
    public function __construct(private readonly array $ids)
    {
    }

    public function resolve(int $shopId, string $sku, string $quantity, string $language, string $fallback, int $now): array
    {
        if (!isset($this->ids[$sku])) {
            throw new ManualOrderRefused(\sprintf('There is no product with the SKU "%s".', $sku));
        }

        return ['id' => $this->ids[$sku], 'quantity' => number_format((float) $quantity, 4, '.', '')];
    }
}

final class FakePaymentMethods implements PaymentMethodRepositoryInterface
{
    public function forShop(int $shopId, string $language = '', string $fallback = ''): array
    {
        return [new PaymentMethod(9, 'prepayment', 'Vorkasse', []), new PaymentMethod(10, 'provider', 'Karte', [])];
    }
}

/**
 * Places as the checkout's purchase would: one order with the next number,
 * the basket converted — and records what it was asked.
 */
final class RecordingPurchases implements PurchaseHandlerInterface
{
    /** @var list<array{cartId: int, rootId: int, memberId: int, origin: OrderOrigin|null}> */
    public array $calls = [];

    public bool $answersAlreadyPlaced = false;

    public function __construct(private readonly Connection $connection)
    {
    }

    public function place(
        int $cartId,
        int $rootId,
        int $shopId,
        string $shopCountry,
        string $language,
        string $fallbackLanguage,
        int $memberId,
        array $customerGroups,
        CheckoutState $state,
        int $now,
        string $shopVatId = '',
        bool $businessCustomer = false,
        bool $pricesNet = false,
        OrderOrigin|null $origin = null,
    ): PlacedOrder {
        $this->calls[] = ['cartId' => $cartId, 'rootId' => $rootId, 'memberId' => $memberId, 'origin' => $origin];

        $this->connection->insert('tl_consho_order', [
            'shop' => $shopId,
            'orderNumber' => \sprintf('B-%05d', \count($this->calls)),
            'grandTotal' => $state->grossTotal,
            'currency' => $state->currency,
            'origin' => $origin?->toJson(),
        ]);
        $orderId = (int) $this->connection->lastInsertId();
        (new DbalCartRepository($this->connection))->markConverted($cartId, $orderId, $now);

        return new PlacedOrder($orderId, str_repeat('v', 64), $this->answersAlreadyPlaced, str_repeat('m', 64));
    }
}
